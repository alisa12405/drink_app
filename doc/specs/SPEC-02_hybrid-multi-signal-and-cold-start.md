# SPEC-02: Thuật toán Gợi ý Hybrid Đa tín hiệu & Xử lý Cold-Start

> **Trạng thái:** `DONE — Đã triển khai & kiểm thử (2026-11-25)`  
> **Mức ưu tiên:** `P0 — Ăn điểm AI nhất`  
> **Phụ thuộc:** [SPEC-01](SPEC-01_allergy-hard-filter-and-feedback-loop.md)  
> **Giá trị khi bảo vệ đồ án:** Nâng cấp thuật toán từ Content-Based Embedding đơn thuần lên **Context-Aware Hybrid Recommender System** đa tín hiệu (Semantic + Collaborative Co-occurrence + Context Popularity + Personal Rating + Diversity), có công thức toán học tường minh và chiến lược Cold-Start rõ ràng cho báo cáo khóa luận.

---

## 1. Hiện trạng & Hạn chế thuật toán

Trong `backend/app/Services/RecommendationService.php` hiện tại:
- Nếu user có vector (`profile_embedding`), điểm ứng viên chỉ phụ thuộc duy nhất vào `cosineSimilarity(profileVector, drinkVector)`.
- Nếu user mới đăng ký chưa khai báo sở thích (Cold-Start), điểm fallback (`ruleScore`) hầu như bằng `0` (trừ `+0.1` cho tag `best_seller` và `+0.1` cho nhiệt độ), dẫn đến danh sách gần như sắp xếp theo `drink_id` tăng dần.
- Chưa khai thác **tín hiệu cộng đồng (Collaborative Filtering)**: món nào hay được mua cùng nhau, hoặc nhóm khách có gu tương tự đang chuộng món nào vào cùng khung giờ/thời tiết.
- Chưa kiểm soát **tính đa dạng (Diversity)**: top 10 ứng viên dễ bị dồn vào cùng 1 danh mục (ví dụ 8/10 món đều là Cà phê).

---

## 2. Mô hình Toán học & Chiến lược Hybrid

### 2.1. Phân loại trạng thái người dùng (User Maturity Tier)
Hệ thống tự động xác định trạng thái user ở thời điểm gợi ý để chọn bộ trọng số thích nghi (*Adaptive Weighting*):

| Tier | Điều kiện | Trọng tâm chiến lược |
|---|---|---|
| **Cold User** | Chưa có `profile_embedding` và `< 2` đơn hàng hoàn tất | Ưu tiên **Context Popularity** + **Explicit Tag Match** (nếu đã chọn) + **Global Rating** |
| **Warm User** | Có `profile_embedding` hoặc `2–4` đơn hàng | Kết hợp cân bằng **Semantic** + **Context Popularity** + **Co-occurrence** |
| **Active User** | Có `profile_embedding` và `>= 5` đơn hàng hoặc `>= 3` ratings | Ưu tiên mạnh **Semantic** + **Collaborative Co-occurrence** + **Personal Rating Signal** |

### 2.2. Công thức chấm điểm đa tín hiệu (Stage 2: Candidate Scoring)

Với mỗi món $d \in C$ (tập ứng viên đã qua lọc cứng dị ứng & ngữ cảnh từ SPEC-01), điểm tổng hợp $S(u, d, c) \in [0, 1]$ được tính theo:

$$S(u, d, c) = w_{\text{sem}} \cdot S_{\text{sem}}(u, d) + w_{\text{cf}} \cdot S_{\text{cf}}(u, d) + w_{\text{ctx}} \cdot S_{\text{ctx}}(d, c) + w_{\text{rat}} \cdot S_{\text{rat}}(u, d) - P_{\text{neg}}(u, d)$$

Trong đó từng thành phần được chuẩn hóa về $[0, 1]$:

1. **Semantic Score $S_{\text{sem}}(u, d)$:**
   - Cosine similarity giữa `user.profile_embedding` và `drink.description_embedding`, ánh xạ về $[0, 1]$: $\max(0, \text{cos}(v_u, v_d))$.
   - Nếu thiếu vector → fallback sang **Jaccard/Overlap Score** giữa `user.taste_tags` và `drink.tags`.

2. **Collaborative Co-occurrence Score $S_{\text{cf}}(u, d)$ (Item-Item CF nhẹ không cần ML server riêng):**
   - Xây dựng ma trận đồng xuất hiện (Item-Item Co-occurrence) từ `order_items` của các đơn `done` (tính theo từng user hoặc từng đơn hàng) dùng **Lift / Cosine Item-Item**:
     $$\text{sim}_{\text{item}}(i, j) = \frac{|U_i \cap U_j|}{\sqrt{|U_i| \cdot |U_j| + \alpha}}$$
     với $\alpha = 3$ (smoothing tránh nhiễu khi số lượt mua ít).
   - Với tập món $H_u$ mà user $u$ từng đặt (ưu tiên gần đây với trọng số suy giảm theo thời gian *time-decay* $e^{-\lambda \Delta t}$):
     $$S_{\text{cf}}(u, d) = \max_{i \in H_u} \text{sim}_{\text{item}}(i, d)$$
   - Bảng ma trận tương đồng được tính định kỳ bằng queued command (`drinks:compute-similarity`) và lưu vào Redis/MySQL nên truy vấn lúc runtime tốn `< 5ms`.

3. **Context-Aware Popularity Score $S_{\text{ctx}}(d, c)$:**
   - Phân nhóm ngữ cảnh thành các bucket rời rạc:
     - `time_slot`: `morning` (05–10h), `noon` (11–14h), `afternoon` (15–18h), `evening` (19–04h).
     - `temp_bucket`: `cold` (`<= 20°C`), `mild` (`21–27°C`), `hot` (`>= 28°C`), `unknown`.
   - Tính tỷ lệ đặt món $d$ trong bucket $(time\_slot, temp\_bucket)$ có áp dụng Laplace smoothing + độ khớp `temperature_type`.

4. **Rating & Quality Score $S_{\text{rat}}(u, d)$:**
   - Kết hợp điểm Bayesian Average toàn cục của món $d$:
     $$R_{\text{bayes}}(d) = \frac{v_d \cdot \bar{r}_d + m \cdot C_{\text{global}}}{v_d + m}$$
     (với $m = 5$, chuẩn hóa chia 5) và thưởng thêm `+0.25` nếu chính user $u$ từng chấm `>= 4` sao.

5. **Negative Penalty $P_{\text{neg}}(u, d)$:**
   - Phạt `-0.35` nếu user chấm 1 sao, `-0.20` nếu chấm 2 sao; phạt nhẹ `-0.10` nếu món vừa được đặt trong 24h gần nhất (tránh gợi ý lặp nhàm chán — *novelty penalty*, trừ khi user chỉ có rất ít món phù hợp).

### 2.3. Bộ trọng số mặc định (cấu hình được trong `config/recommendation.php`)

| Tier | $w_{\text{sem}}$ | $w_{\text{cf}}$ | $w_{\text{ctx}}$ | $w_{\text{rat}}$ |
|---|---:|---:|---:|---:|
| **Cold User** | 0.15 *(tag match)* | 0.00 | 0.55 | 0.30 |
| **Warm User** | 0.40 | 0.20 | 0.25 | 0.15 |
| **Active User** | 0.45 | 0.30 | 0.15 | 0.10 |

### 2.4. Đa dạng hóa danh sách ứng viên (MMR — Maximal Marginal Relevance)
Trước khi lấy **Top 10** gửi sang `RecommendationReranker` (LLM):
- Áp dụng **MMR** hoặc ràng buộc tối đa `3 món / cùng category` trong Top 10:
  $$\text{MMR}(d) = \lambda \cdot S(u, d, c) - (1 - \lambda) \cdot \max_{d_j \in \text{Selected}} \text{cos}(v_d, v_{d_j})$$
  (mặc định $\lambda = 0.80$).
- Mục tiêu: Đảm bảo Top 5 cuối cùng không bị trùng lặp kiểu 5 biến thể của cùng một món trà sữa.

---

## 3. Thiết kế Cơ sở dữ liệu & Cache

### 3.1. Bảng mới: `drink_similarities`
Lưu kết quả tính offline ma trận Item-Item Collaborative Filtering (chỉ lưu top 10 món tương đồng nhất cho mỗi món → tối đa ~500 dòng với menu 50 món):

| Cột | Kiểu | Mô tả |
|---|---|---|
| `id` | `bigint PK` | |
| `drink_id` | `foreignId` (FK `drinks`, cascade) | Món nguồn |
| `similar_drink_id` | `foreignId` (FK `drinks`, cascade) | Món tương đồng |
| `score` | `decimal(6,4)` | Điểm Cosine/Lift đồng xuất hiện $[0, 1]$ |
| `co_order_count` | `unsignedInteger` | Số user/đơn cùng mua |
| `computed_at` | `timestamp` | Thời điểm tính gần nhất |

Unique index: `(drink_id, similar_drink_id)`.

### 3.2. Cache Redis cho Context Popularity
- Key: `rec:context_popularity:{time_slot}:{temp_bucket}` (TTL 1 giờ), tự tính từ `orders` (`status = 'done'`) + `order_items`, fallback sang popular toàn cục nếu bucket có `< 10` đơn.

### 3.3. Nâng cấp `recommendation_logs`
- Bổ sung lưu `score_breakdown` (JSON) cho top 10 ứng viên để phục vụ **AI Pipeline Inspector (SPEC-07)** và **Offline Evaluation (SPEC-03)**.

---

## 4. Kiến trúc Service mới

Tổ chức lại thư mục `backend/app/Services/Recommendation/`:
- `HybridScoringService.php`: điều phối tính 4 tín hiệu + chọn bộ trọng số theo User Tier + tính tổng điểm và trả `score_breakdown`.
- `CollaborativeSignalService.php`: đọc `drink_similarities` + tính time-decay từ lịch sử mua của user.
- `ContextPopularityService.php`: tính & cache mức độ phổ biến theo `(time_slot, temp_bucket)`.
- `DiversityRanker.php`: áp dụng MMR / category cap để chọn Top 10 đa dạng.
- Console command `php artisan recommendations:compute-signals`: tính lại `drink_similarities` và warm cache `context_popularity` (chạy định kỳ qua Laravel Scheduler mỗi ngày hoặc gọi thủ công sau khi seed dữ liệu thực nghiệm).

---

## 5. Hợp đồng API (Bổ sung thêm tính năng "Thường được đặt cùng")

1. **`GET /api/recommendations` (nâng cấp response hiện có):**
   - Mỗi item trong `data` giữ nguyên `rank, drink, score, explanation`, bổ sung optional `score_breakdown`:
     ```json
     {
       "semantic": 0.812,
       "collaborative": 0.640,
       "context_popularity": 0.520,
       "rating": 0.780,
       "penalty": 0.0
     }
     ```
   - `meta` bổ sung `user_tier`: `cold | warm | active`.
2. **`GET /api/drinks/{drink}/related` (Public, mới):**
   - Trả về 4 món liên quan (ưu tiên Item-Item Collaborative từ `drink_similarities`, fallback sang Semantic Cosine giữa vector các món).
   - Hiển thị mục *"Khách cũng thường chọn thêm"* ngay trong `DrinkDetailModal.vue` và `CheckoutView.vue` (tăng giá trị đơn hàng & trình diễn trực quan Collaborative Filtering).

---

## 6. Giao diện (Frontend Vue 3)

- **`DrinkDetailModal.vue`:** Thêm khu vực *"Có thể bạn sẽ thích kèm"* gọi `GET /api/drinks/{drink}/related`.
- **`RecommendationBanner.vue`:** Hiển thị nhãn gọn giải thích nguồn gợi ý (ví dụ: *"Cá nhân hóa nâng cao"* cho Active User hoặc *"Phổ biến theo thời tiết hiện tại"* cho Cold User).

---

## 7. Kế hoạch Kiểm thử & Acceptance Criteria

- **Unit Tests:**
  - `HybridScoringServiceTest`: kiểm tra chọn đúng bộ trọng số cho Cold / Warm / Active user; tổng điểm nằm trong `[0, 1]`; phạt negative rating đúng.
  - `DiversityRankerTest`: với 10 ứng viên cùng category nhưng điểm cao hơn nhẹ, MMR/cap phải kéo được món khác category vào Top 10.
  - `CollaborativeSignalServiceTest`: tính đúng ma trận `drink_similarities` từ dữ liệu đơn hàng mẫu.
- **Feature Tests:**
  - `RecommendationTest`: Cold user không có preference vẫn nhận gợi ý theo context popularity hợp lý thay vì sắp xếp theo ID; `GET /api/drinks/{drink}/related` trả đúng món khả dụng và không chứa chính nó.
- **Acceptance Criteria:**
  - Command `php artisan recommendations:compute-signals` chạy idempotent, không lỗi khi DB trống.
  - Tài liệu hóa đầy đủ công thức & tham số trong `config/recommendation.php`.

---

## 8. Quyết định đã chốt & Bằng chứng triển khai

1. **Seeder dữ liệu tương tác (`SyntheticInteractionSeeder`):** **Có** — đã triển khai `backend/database/seeders/SyntheticInteractionSeeder.php` (chạy thủ công opt-in qua `php artisan db:seed --class=SyntheticInteractionSeeder`, không tự chạy khi boot production) tạo 24 khách hàng mẫu, 360 đơn `done` và 240 ratings có quy luật thời tiết/khung giờ/đồng xuất hiện rõ ràng.
2. **Hiển thị `score_breakdown`:** **Cho cả Customer & Admin** — API `GET /api/recommendations` trả kèm `score_breakdown` cho mọi người dùng đã đăng nhập; `DrinkDetailModal.vue` hiển thị trực quan 4 thanh tiến trình *"Vì sao gợi ý món này?"* (Khớp khẩu vị & ngữ nghĩa, Cộng đồng hay chọn cùng, Hợp thời tiết & khung giờ, Đánh giá & chất lượng món) kèm độ phù hợp tổng hợp và cảnh báo giảm điểm nếu có.
3. **Đồng bộ ngưỡng nhiệt độ lạnh:** `temp_bucket` cấu hình tại `config/recommendation.php` với `cold_max_temp = 22.0°C` và `hot_min_temp = 28.0°C` để nhất quán hoàn toàn với SPEC-01.

---

## 9. Bảng minh chứng kiểm thử bằng số liệu thực tế

> Đo đạc trực tiếp ngày **2026-11-25** trên bộ kiểm thử tự động (`PHPUnit 12.5.33` / `PHP 8.3.37`), môi trường thực nghiệm độc lập với `DrinkSeeder` (50 món) + `SyntheticInteractionSeeder` (360 đơn `done`, 240 ratings), và stack Docker live tại `https://drinks.hmmh.click`.

### 9.1. Kết quả kiểm thử tự động & chất lượng mã nguồn

| Hạng mục kiểm thử | Phạm vi bao phủ | Kết quả |
|---|---|---|
| `HybridScoringServiceTest` (Unit — 2 tests) | Phân loại tier `cold/warm/active`, bộ trọng số thích nghi, điểm nằm trong `[0, 1]`, thưởng rating `>=4★`, phạt `1–2★` và novelty 24h | **PASS (2/2)** |
| `DiversityRankerTest` (Unit — 1 test) | MMR ($\lambda = 0.80$) + cap `<= 3 món/category` kéo 4 danh mục khác vào Top-10 khi 10 món cà phê có điểm cao hơn nhẹ | **PASS (1/1)** |
| `CollaborativeSignalServiceTest` (Unit — 1 test) | Công thức $\text{sim}_{\text{item}}(i, j) = 3 / \sqrt{12} = 0.8660$, bỏ qua đơn `cancelled`, idempotent khi DB rỗng, time-decay 1 ngày > 30 ngày | **PASS (1/1)** |
| `ContextPopularityServiceTest` (Unit — 1 test) | Bucket hóa `time_slot` × `temp_bucket` (`<= 22°C` = `cold`), `warmCache()` 16 buckets, ưu tiên món phổ biến trong bucket | **PASS (1/1)** |
| `RecommendationTest` & `DrinkTest` (Feature — mở rộng) | Cold-start user nhận `meta.user_tier = cold` + `score_breakdown` + lưu `recommendation_logs.score_breakdown`; `recommendations:compute-signals` exit `0`; `GET /api/drinks/{id}/related` trả đúng 4 món khả dụng (collaborative & fallback) | **PASS** |
| **Toàn bộ PHPUnit Suite** | **111 tests, 593 assertions, 0 failures, 0 skipped (`3.19s`)** | **PASS 100%** |
| **Laravel Pint & Frontend Build** | Pint `--test` 22/22 file SPEC-02; `oxlint` (0 warnings / 0 errors) + `eslint` + `vite build` (`686ms`) | **PASS 100%** |

### 9.2. Số liệu thực nghiệm định lượng (50 món thật + 360 đơn + 240 ratings)

| Chỉ số đo đạc | Mục tiêu SPEC-02 | Kết quả đo thực tế | Đánh giá |
|---|---|---|---|
| Số cặp tương đồng lưu trong `drink_similarities` | `<= 500` cặp (Top-10/món × 50 món) | **470 cặp** (từ 360 đơn `done`) | Đạt |
| Thời gian truy vấn CF runtime (`scoresForUser`) | `< 5 ms` | **`2.22 ms`** | Đạt (< 50% ngưỡng) |
| Thời gian truy vấn `GET /api/drinks/{id}/related` | Nhanh, không chặn modal | **`0.60 ms`** (`source = collaborative`) | Đạt |
| Cold-Start User (`08:00`, `19.5°C`, 0 đơn, chưa có preference) | Không sắp xếp theo ID; chọn theo Context Popularity + Rating | `user_tier = cold`; Top-3: **Latte caramel (`0.6883`)**, **Matcha latte (`0.6315`)**, **Chocolate nóng (`0.5910`)** | Đạt |
| Active User (`08:00`, `19.5°C`, 15 đơn, 10 ratings) | Kích hoạt cả 4 tín hiệu (`sem`, `cf`, `ctx`, `rat`) | `user_tier = active`; `collaborative` đạt **`0.656 / 0.633 / 0.525`** cho Top-3 | Đạt |
| Đa dạng danh mục trong Top-10 (MMR $\lambda = 0.80$ + cap 3) | Không dồn >3 món/category | **6 danh mục khác nhau / Top-10**, tối đa **3 món / danh mục** (cả Cold & Active) | Đạt |
| Live Docker `GET /api/drinks/5/related` (`Americano`) | Trả 4 món liên quan hợp lý (kể cả fallback Semantic) | **`HTTP 200`**, `source = semantic`: Espresso đá, Cappuccino đá, Latte caramel, Latte hạnh nhân yến mạch | Đạt |
