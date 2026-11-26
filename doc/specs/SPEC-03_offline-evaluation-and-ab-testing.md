# SPEC-03: Khung Thực nghiệm Đánh giá Mô hình Offline & A/B Testing Trực tuyến

> **Trạng thái:** `DONE` *(Đã triển khai & kiểm chứng thực nghiệm ngày 2026-11-26)*  
> **Mức ưu tiên:** `P0 — Bắt buộc để đạt điểm xuất sắc phần Nghiên cứu & Thực nghiệm`  
> **Phụ thuộc:** [SPEC-01](SPEC-01_allergy-hard-filter-and-feedback-loop.md), [SPEC-02](SPEC-02_hybrid-multi-signal-and-cold-start.md)  
> **Giá trị khi bảo vệ đồ án:** Cung cấp bằng chứng khoa học định lượng trả lời câu hỏi kinh điển của hội đồng: *"Làm sao chứng minh hệ thống Hybrid + LLM Re-rank tốt hơn cách lọc thông thường hoặc Best-Seller?"*

---

## 1. Hiện trạng & Vấn đề

- Hiện tại hệ thống chỉ đo một chỉ số đơn giản là `conversion_rate` trong `ReportController::recommendationEffectiveness()` và chưa phân tách hiệu quả theo từng chiến lược (`popular_fallback`, `semantic_only`, `hybrid_llm`).
- Chưa có bộ công cụ đánh giá **Offline Evaluation** chuẩn học thuật (Precision@K, Recall@K, NDCG@K, MRR, Diversity, Coverage).
- Chưa ghi nhận `strategy`, `experiment_group`, `latency_ms`, `token_usage` vào `recommendation_logs`, nên không thể lập bảng so sánh chất lượng vs tốc độ vs chi phí API trong quyển báo cáo.

---

## 2. Thiết kế Khung Đánh giá Offline (Offline Evaluation Harness)

### 2.1. Phương pháp chia tập dữ liệu (Temporal Train/Test Split)
Để đánh giá trung thực không bị rò rỉ dữ liệu tương lai (*data leakage*):
- Sử dụng dữ liệu lịch sử đơn hàng `done` + `ratings` (từ dữ liệu thật hoặc tập dữ liệu chuẩn hóa *Benchmark Dataset* gồm tối thiểu 50 users, 50 drinks, 500–1000 interactions có gắn ngữ cảnh thời gian & nhiệt độ).
- Với mỗi user có $\ge 4$ đơn hàng:
  - **Tập Train (80% đơn cũ hơn):** dùng để xây `profile_text`, `profile_embedding`, `drink_similarities` và `context_popularity`.
  - **Tập Test (20% đơn mới nhất):** lấy `(context_snapshot, actual_purchased_drinks)` làm nhãn đúng (*Ground Truth*) để chấm điểm danh sách Top-K gợi ý của từng mô hình.

### 2.2. Các mô hình đối chứng (Baselines vs Proposed)
Hệ thống benchmark so sánh **5 chiến lược** trên cùng tập Test:

1. `M1 — Global Popularity`: Top 5 món bán chạy nhất toàn quán (Baseline thấp nhất).
2. `M2 — Rule-based Context`: Pre-filter nhiệt độ + khớp `taste_tags` (Rule thuần).
3. `M3 — Semantic Embedding Only`: Pre-filter + Cosine Similarity thuần (`text-embedding-3-small`).
4. `M4 — Hybrid Multi-Signal (No LLM)`: Pre-filter dị ứng/nhiệt độ + Công thức Hybrid SPEC-02 + MMR.
5. `M5 — Hybrid + LLM Re-rank (Proposed)`: M4 (Top 10) + `gpt-4o-mini` Structured Re-rank (Top 5).

*(Lưu ý: M5 có thể chạy trên mẫu ngẫu nhiên 30–50 phiên test để kiểm soát chi phí OpenAI < \$0.10 nhưng vẫn đủ ý nghĩa thống kê).*

### 2.3. Bộ chỉ số đánh giá (Metrics @ K = 5)
1. **Hit Rate@5 (HR@5):** Tỷ lệ lượt gợi ý có ít nhất 1 món khớp với đơn hàng thực tế.
2. **Precision@5 (P@5):** Tỷ lệ món đúng trong Top 5 gợi ý.
3. **Recall@5 (R@5):** Tỷ lệ món thực tế khách mua xuất hiện trong Top 5.
4. **NDCG@5 (Normalized Discounted Cumulative Gain):** Đo chất lượng thứ hạng — món đúng đứng vị trí #1 có điểm cao hơn nhiều vị trí #5.
5. **MRR (Mean Reciprocal Rank):** Trung bình nghịch đảo vị trí món đúng đầu tiên.
6. **Intra-List Diversity (ILD@5):** $1 - \text{avg\_cosine\_sim}$ giữa các cặp món trong Top 5 (càng cao càng đa dạng, tránh lặp món).
7. **Catalog Coverage:** Phần trăm số món trong menu 50 món từng được đưa vào Top 5 trên toàn tập test (tránh thiên vị chỉ gợi ý vài món phổ biến).
8. **Allergy Violation Rate:** Tỷ lệ vi phạm dị ứng (yêu cầu bắt buộc = `0.00%`).
9. **Efficiency Metrics:** Latency trung bình (p50, p95), tổng tokens tiêu thụ và chi phí ước tính trên 1.000 lượt gợi ý.

### 2.4. Artisan Command thực nghiệm
```bash
php artisan recommendations:evaluate \
  --models=popular,rule,semantic,hybrid,hybrid_llm \
  --k=5 \
  --llm-sample=30 \
  --export=storage/app/evaluations/eval_report.json
```
- Xuất kết quả dạng **bảng Markdown đẹp** ra terminal (dán thẳng vào chương Thực nghiệm của báo cáo khóa luận) + file JSON/CSV để vẽ biểu đồ.

---

## 3. Thiết kế A/B Testing Trực tuyến (Online Experimentation)

### 3.1. Cơ chế phân nhóm xác định (Deterministic Bucketing)
- Khi cờ `RECOMMENDATION_AB_ENABLED=true`, hệ thống gán cố định mỗi `user_id` vào 1 nhóm thực nghiệm bằng hàm băm ổn định (`crc32("exp_v1:" . $user->id) % 100`) để cùng một user luôn có trải nghiệm nhất quán:
  - Nhóm `control_rule` (ví dụ 20%): Rule-based + Context Popularity.
  - Nhóm `treatment_hybrid` (ví dụ 30%): Hybrid Multi-Signal không qua LLM.
  - Nhóm `treatment_hybrid_llm` (ví dụ 50%): Hybrid + LLM Re-rank (mặc định).
- Admin có thể bật/tắt A/B test hoặc ép chiến lược cho bản thân để demo so sánh trực tiếp ngay tại phòng bảo vệ.

### 3.2. Theo dõi tương tác chi tiết (Click-Through & Conversion Tracking)
- Bổ sung theo dõi sự kiện từ Frontend khi user thao tác trên danh sách gợi ý:
  - `impression`: đã hiển thị (tự ghi lúc tạo `recommendation_logs`).
  - `click`: bấm xem chi tiết món từ banner gợi ý.
  - `add_to_cart`: bấm thêm vào giỏ từ banner gợi ý.
  - `purchase`: đặt đơn thành công có món nằm trong `final_ranked_ids` (liên kết trực tiếp qua `recommendation_log_id` tùy chọn trên đơn hàng hoặc qua cửa sổ thời gian 24h).

---

## 4. Thiết kế Cơ sở dữ liệu

### 4.1. Mở rộng bảng `recommendation_logs`
Thêm migration `add_experiment_and_metrics_to_recommendation_logs_table.php`:

| Cột mới | Kiểu | Mô tả |
|---|---|---|
| `strategy` | `string(50)`, index | `popular`, `rule_based`, `semantic_only`, `hybrid`, `hybrid_llm`, `allergy_filtered_empty` |
| `experiment_variant` | `string(50)`, nullable, index | Nhóm A/B test (`control_rule`, `treatment_hybrid`, `treatment_hybrid_llm`) |
| `score_breakdown` | `json`, nullable | Chi tiết điểm thành phần của Top 10 ứng viên |
| `latency_ms` | `unsignedInteger`, nullable | Tổng thời gian xử lý (ms) |
| `llm_latency_ms` | `unsignedInteger`, nullable | Thời gian riêng của lệnh gọi OpenAI (ms) |
| `prompt_tokens` | `unsignedInteger`, nullable | Số token đầu vào LLM |
| `completion_tokens` | `unsignedInteger`, nullable | Số token đầu ra LLM |
| `estimated_cost_usd` | `decimal(10,6)`, nullable | Chi phí ước tính cho lượt gọi |

### 4.2. Bảng mới: `recommendation_events`
Theo dõi CTR và Add-to-Cart thực tế (không chỉ dừng ở Conversion 24h):

| Cột | Kiểu | Mô tả |
|---|---|---|
| `id` | `bigint PK` | |
| `recommendation_log_id` | `foreignId` (FK `recommendation_logs`, cascade) | Phiên gợi ý |
| `user_id` | `foreignId` (FK `users`, cascade) | Người dùng |
| `drink_id` | `foreignId` (FK `drinks`, cascade) | Món được tương tác |
| `event_type` | `string(30)` | `click`, `add_to_cart` |
| `rank_position` | `unsignedTinyInteger` | Vị trí món trong Top 5 (1–5) |
| `created_at` | `timestamp` | |

---

## 5. Hợp đồng API

1. **`POST /api/recommendations/{recommendationLog}/events` (Auth: Customer)**
   - Body: `{ "drink_id": 12, "event_type": "click" | "add_to_cart", "rank_position": 2 }`.
   - Kiểm tra `recommendationLog->user_id === $request->user()->id` và `drink_id` nằm trong `final_ranked_ids`.
   - Trả `201 Created` (hoặc `200` idempotent nếu đã ghi cùng sự kiện).
2. **`GET /api/admin/reports/ab-comparison` (Auth: Admin)**
   - Query: `from`, `to`, `window_hours` (có Form Request validation).
   - Trả bảng so sánh theo từng `strategy` / `experiment_variant`:
     - `impressions`, `ctr_percent`, `add_to_cart_rate`, `conversion_rate`, `avg_latency_ms`, `total_cost_usd`.
3. **`GET /api/recommendations` (bổ sung cho Admin demo):**
   - Cho phép Admin truyền optional query `?strategy_override=rule|semantic|hybrid|hybrid_llm` để so sánh trực tiếp các thuật toán ngay lúc bảo vệ (chỉ role `admin` mới có quyền override).

---

## 6. Thiết kế Giao diện (Frontend Vue 3)

- **`RecommendationBanner.vue`:**
  - Gửi sự kiện `click` khi user bấm mở `DrinkDetailModal` từ card gợi ý và `add_to_cart` khi bấm thêm giỏ từ banner (fire-and-forget, không block UX).
- **`AdminReportsView.vue` (phối hợp với SPEC-07):**
  - Thêm bảng/biểu đồ **So sánh hiệu quả A/B giữa các chiến lược gợi ý** (Impressions, CTR, Add-to-Cart, Conversion, Latency, Chi phí).

---

## 7. Kế hoạch Kiểm thử & Acceptance Criteria

- **Unit Tests:**
  - `RankingMetricsTest`: kiểm tra độ chính xác công thức `Precision@K`, `Recall@K`, `NDCG@K`, `MRR`, `ILD@K`, `Coverage` với các vector ground-truth biết trước.
  - `ExperimentBucketerTest`: kiểm tra phân nhóm deterministic cùng `user_id` luôn vào đúng 1 variant.
- **Feature Tests:**
  - `RecommendationEventTest`: kiểm tra ownership (không ghi đè event vào log của người khác), validation `event_type`, và thống kê `ab-comparison` trả số liệu chính xác.
  - `EvaluateCommandTest`: chạy `recommendations:evaluate` với fake HTTP/SQLite in-memory, xuất file JSON hợp lệ và `allergy_violation_rate === 0.0`.
- **Acceptance Criteria:**
  - Có ít nhất 1 báo cáo benchmark mẫu lưu trong `doc/experiments/` so sánh đủ 5 chiến lược trên tập dữ liệu kiểm thử.

---

## 8. Quyết định đã chốt

1. **Dữ liệu đánh giá Offline (Đã chốt = Có):** Bổ sung `EvaluationBenchmarkSeeder` (50 benchmark users thuộc 6 persona có quy luật hành vi & 2 persona dị ứng, 750 đơn hàng `done`, 450 ratings, tách biệt qua email benchmark) và hỗ trợ cờ `--source=all|real|benchmark` trong `recommendations:evaluate`.
2. **Định nghĩa Conversion chính thức (Đã chốt = Theo khuyến nghị):** Tách rõ **`order_conversion_rate`** (mọi đơn hàng chưa bị hủy: `status != 'cancelled'`) và **`completed_conversion_rate`** (chỉ các đơn đã hoàn tất: `status = 'done'`) trong cả `/api/admin/reports/ab-comparison` và `/api/admin/reports/recommendation-effectiveness`.

---

## 9. Bằng chứng Thực nghiệm & Kiểm thử (Empirical Defense Data)

### 9.1. Kết quả Benchmark Offline 5 Chiến lược (`K = 5`, Temporal Split 80/20, Zero Data Leakage)

Chạy thực tế ngày `2026-11-26` trên tập dữ liệu benchmark (`50` users, `600` đơn Train / `150` phiên Test, `50` món có đủ vector OpenAI `text-embedding-3-small`, `M5` chạy `gpt-4o-mini` thật trên mẫu ngẫu nhiên xác định `30` phiên với `seed=42`, báo cáo lưu tại [`offline_benchmark_report.md`](../experiments/offline_benchmark_report.md) và [`offline_benchmark_report.json`](../experiments/offline_benchmark_report.json)):

| Mô hình | Cases | HR@5 | P@5 | R@5 | NDCG@5 | MRR | ILD@5 | Coverage | Allergy Viol. | Latency p50/p95 | Est. Cost/1k |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| M1: Global Popularity | 150 | 0.2733 | 0.0627 | 0.1867 | 0.1271 | 0.1330 | 0.3877 | 10.00% | 30.00% | 1.00 / 1.17 ms | $0.0000 |
| M2: Rule-based Context | 150 | 0.3933 | 0.0987 | 0.3167 | 0.2174 | 0.2102 | 0.3800 | 34.00% | 30.00% | 1.03 / 1.28 ms | $0.0000 |
| M3: Semantic Only | 150 | 0.4200 | 0.0893 | 0.2767 | 0.1800 | 0.1876 | 0.2770 | 82.00% | 0.00% | 19.98 / 21.21 ms | $0.0000 |
| M4: Hybrid Multi-Signal | 150 | 0.4667 | 0.1213 | 0.3500 | 0.2547 | 0.2663 | 0.3651 | 92.00% | 0.00% | 1138.57 / 1265.07 ms | $0.0000 |
| M5: Hybrid + LLM Re-rank | 30* | 0.6333 | 0.1400 | 0.4500 | 0.3016 | 0.3061 | 0.3737 | 82.00% | 0.00% | 7063.91 / 8773.97 ms | $0.4346 |

**Nhận xét định lượng chính phục vụ bảo vệ đồ án:**
- **Chất lượng xếp hạng tăng tịnh tiến rõ rệt:** `M4 (Hybrid)` đạt `HR@5 = 0.4667` (+70.8% so với `M1`) và `NDCG@5 = 0.2547` (+100.4% so với `M1`, +41.5% so với `M3`); khi kết hợp tầng tái xếp hạng ngữ cảnh `M5 (Hybrid + LLM)` đạt `HR@5 = 0.6333` và `NDCG@5 = 0.3016` (+137.3% so với `M1`).
- **Độ đa dạng & Độ phủ thực đơn:** `M1 (Popular)` chỉ bao phủ `10.00%` menu (5/50 món) và `M3 (Semantic Only)` bị suy giảm độ đa dạng (`ILD@5 = 0.2770`) do gom các món cùng cụm. `M4` với MMR + Category Cap (`<= 3`) nâng `ILD@5` lên `0.3651` (+31.8% so với `M3`) và phủ tới `92.00%` thực đơn (`46/50` món).
- **An toàn dị ứng tuyệt đối:** `M1`/`M2` vi phạm dị ứng tới `30.00%` các phiên test (vì bỏ qua lớp lọc cứng), trong khi `M3`/`M4`/`M5` giữ vững **`0.00%`** vi phạm.
- **Chi phí thực tế:** `M5` gọi `gpt-4o-mini` thật trên 30 phiên tiêu thụ `36,776` prompt tokens + `12,535` completion tokens (tổng **`$0.013039`**, tương đương **`$0.4346` / 1.000 lượt gợi ý**), `0` lỗi API.

### 9.2. Kết quả Kiểm thử Tự động (2026-11-26)

- **Backend PHPUnit (SQLite in-memory):** `124 tests, 1,306 assertions — 0 failures` (gồm `RankingMetricsTest`, `ExperimentBucketerTest`, `RecommendationEventTest`, `EvaluateCommandTest`, `ReportTest` và toàn bộ suite SPEC-01/SPEC-02/Core).
- **Code Style (`Laravel Pint --test`):** `PASS` 23/23 file PHP thuộc SPEC-03.
- **Frontend (`oxlint` + `eslint` + `vite build`):** `PASS` (`0 warnings`, `0 errors` trên 40 file, bundle production build thành công).
