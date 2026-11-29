# SPEC-08: Tối ưu Hiệu năng, Chiến lược Mở rộng Vector (Caching / Vector DB) & Observability cho LLM

> **Trạng thái:** `DONE — Đã triển khai & xác minh (2026-11-29)`  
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

## 5. Kế hoạch Kiểm thử & Kết quả Thực nghiệm

- **Unit & Feature Tests (chạy trên image sạch `drink-app-app:latest`):**
  - `VectorIndexTest`: kiểm tra L2-normalized dot-product (`RedisNormalizedVectorIndex`) cho kết quả trùng khớp `cosineSimilarity` với sai số `< 1e-6`, fallback khi `VECTOR_DRIVER=qdrant` gặp lỗi và tự động invalidate cache khi `Drink` cập nhật qua `DrinkObserver`.
  - `RecommendationCacheTest`: gọi 2 lần liên tiếp cùng context → lần 2 HIT cache (`X-Cache: HIT`, `meta.cache_hit = true`) không gọi lại `Http::fake()` OpenAI; `?refresh=1`, cập nhật preference, thêm rating hoặc sửa món đều làm mất hiệu lực / làm mới cache.
  - `LlmBudgetGuardTest`: khi ước tính chi phí trong ngày vượt `OPENAI_DAILY_BUDGET_USD`, `RecommendationService` bỏ qua OpenAI re-rank và hạ cấp an toàn về `hybrid` vẫn trả `200 OK`.
  - `ObservabilityHealthTest` & `SurfaceIsolationTest`: mọi response `/api/*` luôn kèm header UUID `X-Request-Id`; `GET /api/health` public trả `200`; `GET /api/admin/system/health` trả `404` trên `APP_SURFACE=public`, `401` khi chưa đăng nhập và `200` trên `APP_SURFACE=admin` cho admin.
  - Full PHPUnit backend suite: **181 test / 1,911 assertion pass** (`OK (181 tests, 1911 assertions)`); Laravel Pint `--test` **32/32 file pass**.
- **Kết quả Benchmark Vector (`php artisan recommendations:benchmark-vector --sizes=50,1000,10000 --iterations=3`):**

| Quy mô danh mục | `mysql_json` (avg) | `php_redis` normalized dot-product (avg / p95) | Tốc độ cải thiện |
|---|---:|---:|---:|
| 50 món | `8.78 ms` | `0.73 ms` (`p95 0.74 ms`) | **11.96x** |
| 1,000 món | `165.93 ms` | `14.71 ms` (`p95 14.87 ms`) | **11.28x** |
| 10,000 món | `1,668.31 ms` | `156.37 ms` (`p95 173.92 ms`) | **10.67x** |

- **Triển khai & Kiểm thử Live:**
  - `docker compose build site admin-site`: pass (`oxlint` 0 warnings/errors + `eslint` + `vite build`, bundle public đạt `CLEAN_PUBLIC_BUNDLE`).
  - Stack production giữ nguyên **12/12 container** (service `qdrant` nằm dưới optional `profiles: ["vector-db"]`).
  - Live HTTP smoke check: `https://drinks.hmmh.click/api/health` (`200 OK` kèm `x-request-id`), `https://drinks.hmmh.click/api/admin/system/health` (`404`), `http://127.0.0.1:8088/api/health` (`200 OK` kèm `X-Request-Id`), `http://127.0.0.1:8088/api/admin/system/health` chưa đăng nhập (`401`).

---

## 6. Quyết định kiến trúc đã chốt

1. **Vector Index Abstraction (`VectorIndexInterface`):** Triển khai `RedisNormalizedVectorIndex` làm driver mặc định (`VECTOR_DRIVER=php_redis`) lưu unit vector chuẩn hoá L2 trên Redis + fallback `QdrantVectorIndex` (`VECTOR_DRIVER=qdrant`). Service `qdrant` trong `docker-compose.yml` được đặt dưới `profiles: ["vector-db"]` để không tăng RAM stack 12 container production nhưng sẵn sàng bật khi benchmark/scale lớn.
2. **Chiến lược giảm độ trễ LLM (Latency UX):** Giữ kiến trúc **1 HTTP call** chuẩn REST kết hợp **2 tầng Redis cache** (`DrinkCatalogCacheService` tách `description_embedding` khỏi menu + `RecommendationCacheService` TTL 15 phút theo user/context/menu version/preference/rating, trả header `X-Cache: HIT|MISS`) và hỗ trợ `?refresh=1` trên nút làm mới ở frontend, tối ưu cho PHP-FPM + Nginx + Cloudflare.
