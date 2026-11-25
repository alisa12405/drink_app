# SPEC-08: Tối ưu Hiệu năng, Chiến lược Mở rộng Vector (Caching / Vector DB) & Observability cho LLM

> **Trạng thái:** `DRAFT — Chờ duyệt`  
> **Mức ưu tiên:** `P2 — Điểm cộng Kỹ thuật Hệ thống & Kiến trúc Production`  
> **Liên kết backlog hiện có:** `PERF-01`, `OBS-01` trong `AGENTS.md`  
> **Phụ thuộc:** [SPEC-02](SPEC-02_hybrid-multi-signal-and-cold-start.md), [SPEC-03](SPEC-03_offline-evaluation-and-ab-testing.md)  
> **Giá trị khi bảo vệ đồ án:** Giải đáp thuyết phục các câu hỏi kiến trúc khó từ hội đồng: *"API gợi ý đang mất 4–5 giây làm sao cải thiện trải nghiệm?"*, *"Khi menu tăng từ 50 lên 10.000 món thì tính Cosine bằng PHP có bị nghẽn không?"*, và *"Làm sao kiểm soát chi phí OpenAI & theo dõi sự cố trên production?"*

---

## 1. Hiện trạng & Điểm nghẽn hiệu năng

1. **Độ trễ LLM cao khi gọi trực tiếp:**
   - Theo số liệu đo thực tế trong `AGENTS.md`, `GET /api/recommendations` mất khoảng `4.0–5.4 giây` khi gọi `gpt-4o-mini`. Nếu user bấm lại nhiều lần trong cùng điều kiện thời tiết + sở thích, hệ thống vẫn gọi OpenAI lại từ đầu (tốn cả thời gian lẫn chi phí token).
2. **Đọc & giải mã JSON embedding lặp lại từ MySQL:**
   - Mỗi lần gọi `RecommendationService::recommend()`, query `Drink::query()->available()->get()` kéo toàn bộ cột `description_embedding` (50 vector × 1536 float ≈ ~1.2 MB JSON) từ MySQL vào PHP rồi decode lại mỗi request.
3. **Thiếu Observability & Cost Guardrail:**
   - Khi OpenAI hoặc Weather API chậm/lỗi, log mới chỉ ghi warning rời rạc, chưa có `request_id` (Correlation ID), chưa đo phân vị latency (`p50/p95`), chưa có ngân sách cảnh báo chi phí LLM theo ngày (*Daily Budget Guardrail*).

---

## 2. Yêu cầu Chức năng & Thiết kế Kỹ thuật

### 2.1. Đa tầng Caching có Invalidation chặt chẽ (`PERF-01`)

1. **Tầng 1 — Redis Cache cho Drink Catalog & Embeddings:**
   - Key: `drinks:available:catalog:v1` (không gồm cột embedding nặng → phục vụ `GET /api/drinks` cực nhanh, TTL 15 phút).
   - Key: `drinks:available:vectors:v1` (chỉ lưu mảng `[drink_id => float[]]` đã chuẩn hóa L2-norm sẵn để tích vô hướng = cosine similarity, bỏ bước tính `sqrt(norm)` lặp lại!).
   - **Auto-invalidation:** Dùng Laravel Model Observer (`DrinkObserver`) hoặc gọi trong `DrinkController` + `UpdateDrinkEmbeddingJob` để xóa cả 2 key ngay khi Admin tạo/sửa/xóa/ẩn món hoặc job tính lại vector hoàn tất.

2. **Tầng 2 — Context-Aware Recommendation Response Cache (Semantic/Key Cache):**
   - Key: `rec:result:{user_id}:{profile_hash}:{time_slot}:{temp_bucket}:{occasion_hash}:{strategy}` (TTL **15 phút**).
   - Trong đó `profile_hash = md5($preference->updated_at . '|' . $lastOrderId . '|' . $lastRatingId)`.
   - Khi cache HIT: độ trễ giảm từ `~4.5s` xuống **`< 50ms`** và **chi phí OpenAI = \$0**!
   - Tự động invalidate nếu user cập nhật sở thích, đánh giá món, hoàn tất đơn hàng, hoặc menu thay đổi (`menu_version` counter trong Redis).
   - Hỗ trợ query `?refresh=true` (vẫn chịu rate-limit 5/phút) nếu user muốn ép AI sinh gợi ý mới.

3. **Tầng 3 — Kiến trúc trừu tượng hóa Vector Search (`VectorIndexInterface`):**
   - Tách logic tìm kiếm vector ra khỏi `RecommendationService` thông qua interface `App\Contracts\VectorIndexInterface`:
     - Driver mặc định (`php_redis`): đọc vector đã L2-normalize từ Redis, tính dot-product trong PHP (tối ưu cho `< 1.000` món, 0 hạ tầng thêm).
     - Driver mở rộng (`qdrant` — tùy chọn qua `VECTOR_DRIVER=qdrant`): minh họa sẵn adapter gọi Qdrant REST API (`POST /collections/drinks/points/search` hỗ trợ payload filter dị ứng/nhiệt độ trực tiếp ở tầng vector index HNSW).
   - Viết benchmark so sánh tốc độ truy vấn giữa `mysql_json` vs `php_redis` vs `qdrant` ở các mốc `50`, `1.000`, `10.000` món giả lập để đưa vào chương Kiến trúc mở rộng của báo cáo.

### 2.2. Cải thiện Cảm nhận Độ trễ (Progressive / Two-Stage UX)
- **Phương án ưu tiên (đơn giản, ổn định qua Nginx + Cloudflare):**
  - Tách 2 bước tải mượt mà hoặc giữ `GET /api/recommendations?mode=fast` trả về ngay Top 5 từ Hybrid Scoring trong `< 150ms` để hiển thị trước khung món, sau đó gọi bất đồng bộ nâng cấp giải thích & re-rank từ LLM (hoặc dùng **Server-Sent Events — SSE** stream `stage: filtering → scoring → reranking → done`).
  - *Xem mục 6 để chốt giữa Two-Stage API hay SSE Streaming.*

### 2.3. Observability, Structured Logging & LLM Cost Guardrail (`OBS-01`)
- **Correlation ID Middleware (`AssignRequestId`):** Gắn header `X-Request-Id` (UUID) cho mọi HTTP request và tự động gắn vào `Log::withContext(['request_id' => ...])` giúp truy vết xuyên suốt Controller → Service → External API → Queue Job.
- **Structured External Call Telemetry:** Ghi nhận cho mỗi lệnh gọi OpenAI/Weather: `provider`, `operation` (`embedding|rerank|barista_extract|weather`), `status_code`, `latency_ms`, `tokens_in`, `tokens_out`, `fallback_used`, **tuyệt đối không log API key hoặc PII**.
- **Daily LLM Cost Guardrail (Chống cháy ví API key):**
  - Cấu hình `OPENAI_DAILY_BUDGET_USD=1.00` (mặc định).
  - Mỗi lần gọi LLM thành công, cộng dồn chi phí ước tính vào key Redis `openai:daily_cost:YYYY-MM-DD`.
  - Khi vượt ngưỡng ngân sách ngày: hệ thống tự động chuyển sang chế độ **Hybrid No-LLM (SPEC-02)** (giữ nguyên độ chính xác cao mà không sập web), đồng thời ghi log `critical` + thông báo cho Admin trên Dashboard.
- **Healthcheck Endpoint mở rộng (`GET /api/health`):**
  - Kiểm tra kết nối `database`, `redis`, `queue_backlog`, và trạng thái circuit breaker của `openai`/`weather` (chỉ lộ chi tiết kỹ thuật khi có token admin hoặc internal network).

---

## 3. Thiết kế Cấu hình & Files chính

- `backend/config/recommendation.php`: tập trung toàn bộ cấu hình cache TTL, vector driver, budget guardrail, model pricing table (`gpt-4o-mini`, `text-embedding-3-small`).
- `backend/app/Contracts/VectorIndexInterface.php`
- `backend/app/Services/Vector/RedisNormalizedVectorIndex.php`
- `backend/app/Services/Vector/QdrantVectorIndex.php` *(optional profile trong `docker-compose.yml`)*
- `backend/app/Services/Telemetry/LlmBudgetGuard.php`
- `backend/app/Http/Middleware/AssignRequestId.php`

---

## 4. Hợp đồng API

1. **`GET /api/recommendations`**
   - Bổ sung query optional `refresh=1` (bỏ qua cache response).
   - Response header thêm `X-Request-Id`, `X-Cache: HIT | MISS`.
   - `meta` bổ sung `cache_hit: bool`, `latency_ms: int`.
2. **`GET /api/admin/system/health` (Auth: Admin)**
   - Trả trạng thái DB, Redis, số job chờ trên queue `embeddings`, số failed jobs, trạng thái circuit breaker OpenAI/Weather, và `openai_daily_cost_usd` / `daily_budget_usd`.

---

## 5. Kế hoạch Kiểm thử & Acceptance Criteria

- **Unit & Feature Tests:**
  - `VectorIndexTest`: kiểm tra L2-normalized dot-product cho kết quả bằng `cosineSimilarity` với sai số `< 1e-6`; kiểm tra invalidation cache khi sửa món.
  - `RecommendationCacheTest`: gọi 2 lần liên tiếp cùng context → lần 2 không gọi lại `Http::fake()` OpenAI và trả `meta.cache_hit = true`; cập nhật preference hoặc thêm rating làm mất hiệu lực cache cũ.
  - `LlmBudgetGuardTest`: khi chi phí ngày đạt ngưỡng, `RecommendationService` tự hạ cấp sang `hybrid` (không gọi OpenAI) và vẫn trả `200 OK`.
  - `RequestIdMiddlewareTest`: response luôn trả `X-Request-Id`.
- **Acceptance Criteria:**
  - Cache HIT phản hồi `< 80ms` cục bộ.
  - Không còn tình trạng kéo cột `description_embedding` khi khách chỉ gọi `GET /api/drinks` (xem menu thường).

---

## 6. Câu hỏi mở cần chốt trước khi lập trình

1. **Có triển khai container `qdrant` thật trong Docker Compose không?** Hay chỉ implement `VectorIndexInterface` + `RedisNormalizedVectorIndex` chạy production, còn `QdrantVectorIndex` để ở docker compose `profiles: ["vector-db"]` để bật khi benchmark? *(Khuyến nghị: để ở optional profile để không làm nặng RAM server production đang chạy 7 container).*
2. **Trải nghiệm chờ LLM:** Giữ 1 API call kèm cache 15 phút (lần 1 ~2.5–3s, các lần sau `< 50ms`) hay làm thêm SSE streaming progress?
