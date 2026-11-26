# SPEC-01: Lọc cứng dị ứng (Allergy Hard-Filter), Khép kín vòng Implicit Feedback & Lưu Weather Context vào Đơn hàng

> **Trạng thái:** `DONE — Đã triển khai & kiểm thử (2026-11-25)`  
> **Mức ưu tiên:** `P0 — Bắt buộc`  
> **Liên kết backlog hiện có:** `PROFILE-01`, `CONTEXT-01` trong `AGENTS.md`  
> **Giá trị khi bảo vệ đồ án:** Bịt 3 lỗ hổng nghiệp vụ/AI dễ bị hội đồng hỏi vặn nhất: (1) khách dị ứng vẫn bị gợi ý món gây dị ứng, (2) vòng học sở thích ngầm từ đơn hàng bị đứt, (3) đơn hàng không có dữ liệu thời tiết thực để phân tích tương quan.

---

## 1. Hiện trạng & Vấn đề trong mã nguồn

Qua kiểm tra codebase hiện tại:

1. **Thiếu Hard-Filter dị ứng & Negative Feedback:**
   - Trong `backend/app/Services/RecommendationService.php`, bước pre-filter mới chỉ gọi `temperatureCandidates()` (lọc theo nhiệt độ `>= 28°C` hoặc `<= 20°C`).
   - Trường `user_preferences.allergy_notes` hiện chỉ được ghép dạng văn bản tự do vào `profile_text` trong `UserProfileTextService.php` (`"Dị ứng: sữa bò"`). Mô hình embedding ngữ nghĩa không xử lý tốt phủ định, dẫn đến vector hồ sơ có thể đạt độ tương đồng cao với món chứa đúng thành phần gây dị ứng (ví dụ `"sữa tươi"`).
   - Các món người dùng từng đánh giá thấp (`1–2 sao`) chưa bị giảm trọng số hoặc loại trừ mềm.
2. **Vòng lặp Implicit Feedback (FR1) chưa khép kín:**
   - `UserProfileTextService::sync()` hiện chỉ được gọi khi cập nhật sở thích (`PreferenceController`) và khi gửi đánh giá (`RatingController`).
   - Khi khách đặt hàng (`OrderController::store`) hoặc đơn hoàn tất (`OrderController::updateStatus` → `done`), `profile_text` và `profile_embedding` không được đồng bộ lại.
3. **Order `context_snapshot` thiếu dữ liệu thời tiết thật:**
   - Trong `OrderController::store()` (dòng 41–49), dù request có gửi `lat`/`lon`, hệ thống luôn ghi cứng `'weather' => null, 'temperature' => null`.
   - Điều này làm mất dữ liệu huấn luyện/thống kê cho câu hỏi nghiên cứu: *"Thời tiết ảnh hưởng thế nào đến hành vi chọn đồ uống?"*

---

## 2. Yêu cầu chức năng & Quy tắc nghiệp vụ

### 2.1. Lọc cứng dị ứng (Allergy Hard-Filter)
- **FR-01.1:** Chuẩn hóa danh sách nhóm chất gây dị ứng / hạn chế dinh dưỡng phổ biến trong ngành đồ uống (`allergen_tags`) cho cả `drinks` và `user_preferences`:
  - `dairy` (Sữa bò / chế phẩm sữa / kem phô mai)
  - `caffeine` (Cà phê / trà có caffeine)
  - `nuts` (Hạt / hạnh nhân / đậu phộng / hạt dẻ)
  - `soy` (Đậu nành)
  - `gluten` (Ngũ cốc chứa gluten / yến mạch không thuần / bánh quy)
  - `high_sugar` (Hạn chế đường / ăn kiêng đường)
- **FR-01.2:** Ngoài `allergen_tags` có cấu trúc, hệ thống vẫn hỗ trợ khớp từ khóa tiếng Việt/Anh từ `user_preferences.allergy_notes` (tách bằng dấu phẩy/chấm phẩy) với `drinks.ingredients`, `drinks.name` và `drinks.tags` (so khớp không phân biệt hoa thường, có chuẩn hóa dấu/từ đồng nghĩa cơ bản như `sữa` ↔ `milk`/`dairy`/`kem phô mai`, `cà phê` ↔ `coffee`/`caffeine`, `đậu phộng`/`lạc` ↔ `peanut`/`nuts`).
- **FR-01.3:** Bất kỳ món nào vi phạm dị ứng của người dùng **bắt buộc bị loại ở bước Pre-filter** (trước khi tính Cosine Similarity và trước khi gửi cho LLM).
- **FR-01.4:** Khi toàn bộ menu đều bị lọc hết vì quá nhiều điều kiện dị ứng, hệ thống **không được nới lỏng bỏ qua dị ứng** (an toàn là trên hết); thay vào đó trả về `recommendations: []` kèm `meta.strategy = 'allergy_filtered_empty'` và thông báo rõ để người dùng điều chỉnh bộ lọc.
- **FR-01.5:** Không gửi `allergy_notes` dạng văn bản tự do nhạy cảm sang OpenAI Embedding nếu chưa có cấu hình cho phép; dùng cấu trúc hóa + lọc cứng tại backend để vừa an toàn y tế vừa bảo vệ quyền riêng tư (giải quyết mục 12.2 trong `AGENTS.md`).

### 2.2. Xử lý tín hiệu tiêu cực (Negative Rating Penalty)
- **FR-01.6:** Món user từng đánh giá `1` hoặc `2` sao sẽ bị áp hệ số phạt (`negative_penalty`, mặc định `-0.35` cho 1 sao, `-0.20` cho 2 sao) ở bước chấm điểm ứng viên và ghi chú tránh lặp lại trong input gửi LLM.

### 2.3. Khép kín vòng Implicit Feedback sau đơn hàng
- **FR-01.7:** Khi đơn hàng của user đã đăng nhập chuyển sang trạng thái `done` (`OrderController::updateStatus`), hệ thống tự động đồng bộ `user_preferences` (tạo bản ghi mặc định nếu user chưa khai báo sở thích trước đó) và gọi `UserProfileTextService::sync()` sau khi DB transaction commit (`DB::afterCommit`).
- **FR-01.8:** Với đơn hàng bị `cancelled`, không tính vào lịch sử `recentDrinks` trong `UserProfileTextService::compose()` (hiện tại query đang lấy mọi đơn bất kể trạng thái `cancelled`).
- **FR-01.9:** Nếu `profile_text` không thay đổi (ví dụ khách đặt lại đúng món cũ đã nằm trong top 5 gần đây), **không** dispatch `UpdateUserProfileEmbeddingJob` để tiết kiệm chi phí OpenAI API (đúng FR6).

### 2.4. Ghi Weather Context thật vào đơn hàng
- **FR-01.10:** Trong `OrderController::store()`, tái dùng `WeatherService::getCurrentWeather($lat, $lon)` (đã có cache Redis 30 phút và timeout an toàn) để ghi `weather`, `temperature`, `weather_captured_at` vào `orders.context_snapshot`.
- **FR-01.11:** Nếu khách không gửi `lat/lon` hoặc Weather API lỗi/timeout, đơn hàng vẫn tạo thành công bình thường với `weather: null, temperature: null` (không bao giờ làm fail checkout).
- **FR-01.12:** Giờ trong `context_snapshot.hour` phải lấy theo timezone cấu hình `config('services.recommendation.timezone', 'Asia/Ho_Chi_Minh')` thay vì UTC mặc định của container.

---

## 3. Thiết kế Cơ sở dữ liệu & Enum

### 3.1. Enum mới
Tạo `backend/app/Enums/AllergenTag.php`:
- `Dairy = 'dairy'`
- `Caffeine = 'caffeine'`
- `Nuts = 'nuts'`
- `Soy = 'soy'`
- `Gluten = 'gluten'`

### 3.2. Migration mới
1. `add_allergens_to_drinks_table.php`:
   - Thêm cột `allergens` (`json`, nullable) vào bảng `drinks`.
   - Backfill tự động cho 50 món trong `DrinkSeeder` dựa trên cột `ingredients` và `tags`.
2. `add_avoid_allergens_to_user_preferences_table.php`:
   - Thêm cột `avoid_allergens` (`json`, nullable) vào bảng `user_preferences`.
3. Cập nhật `recommendation_logs` (chuẩn bị cho SPEC-07):
   - Lưu thêm metadata lọc dị ứng trong `context_snapshot.filter_summary` gồm: `total_available`, `removed_by_allergy`, `removed_by_temperature`, `remaining_candidates`.

---

## 4. Luồng xử lý & Kiến trúc Service

Tách riêng service `backend/app/Services/DrinkAllergyFilterService.php`:

```text
All Available Drinks (50 món)
        │
        ▼
[1] DrinkAllergyFilterService::filter($drinks, $preference)
    ├── Loại món có giao cắt giữa drink.allergens và preference.avoid_allergens
    └── Loại món khớp từ khóa trong preference.allergy_notes (qua bảng từ đồng nghĩa VI/EN)
        │  (Tuyệt đối không fallback nới lỏng bước này)
        ▼
[2] Temperature Pre-filter (nới lỏng nếu còn < 5 món, nhưng chỉ nới trong tập ĐÃ AN TOÀN dị ứng)
        │
        ▼
[3] Scoring (Semantic / Hybrid + Negative Rating Penalty)
        │
        ▼
[4] LLM Re-ranker (truyền danh sách ứng viên đã sạch dị ứng)
```

---

## 5. Hợp đồng API

1. **`GET/PUT /api/preferences`**
   - Bổ sung field `avoid_allergens`: `array<string>`, mỗi phần tử thuộc `AllergenTag`.
   - Giữ nguyên `allergy_notes` (`nullable|string|max:500`) để tương thích ngược.
2. **`GET/POST/PUT /api/admin/drinks`**
   - Bổ sung field `allergens`: `array<string>`, mỗi phần tử thuộc `AllergenTag`.
3. **`GET /api/drinks` & `GET /api/drinks/{drink}`**
   - `DrinkResource` trả thêm trường `allergens: string[]` để frontend hiển thị cảnh báo thành phần trên thẻ món/modal chi tiết.
4. **`GET /api/recommendations`**
   - `meta` bổ sung:
     ```json
     {
       "filter_summary": {
         "total_available": 50,
         "removed_by_allergy": 14,
         "removed_by_temperature": 6,
         "remaining_candidates": 30
       }
     }
     ```
5. **`POST /api/orders`**
   - Không đổi payload request; `OrderResource` trả `context_snapshot` đã có `weather`, `temperature` thực tế khi có `lat/lon`.

---

## 6. Thiết kế Giao diện (Frontend Vue 3)

- **`frontend/src/constants/drinkOptions.js`:** Thêm `ALLERGEN_OPTIONS` (label tiếng Việt + icon).
- **`PreferenceView.vue`:** Thêm nhóm checkbox chọn nhanh *"Thành phần cần tránh / Dị ứng"* (`avoid_allergens`) ngay phía trên ô ghi chú `allergy_notes`.
- **`AdminMenuView.vue`:** Thêm multi-select chọn `allergens` khi thêm/sửa món.
- **`DrinkDetailModal.vue`:** Hiển thị badge cảnh báo nhẹ nếu món chứa chất gây dị ứng (ví dụ *"Chứa sữa"*, *"Có caffeine"*).
- **`RecommendationBanner.vue`:** Hiển thị badge nhỏ minh bạch: *"Đã tự động loại trừ X món theo lưu ý dị ứng của bạn"* khi `removed_by_allergy > 0`.

---

## 7. Kế hoạch Kiểm thử & Acceptance Criteria

- **Unit Tests:**
  - `DrinkAllergyFilterServiceTest`: test lọc theo `avoid_allergens`, lọc theo `allergy_notes` tiếng Việt/Anh có dấu & không dấu, test khi toàn bộ món bị loại không bị nới lỏng.
- **Feature Tests:**
  - `RecommendationTest`: user dị ứng `dairy` không bao giờ nhận trà sữa/latte/kem phô mai kể cả ở chế độ `hybrid_llm` lẫn fallback; user đánh giá 1 sao bị hạ điểm.
  - `OrderTest`: đặt hàng có `lat/lon` lưu đúng `weather/temperature` (dùng `Http::fake`); Weather API lỗi vẫn tạo đơn HTTP 201 thành công.
  - `AdminOrderTest`: chuyển đơn sang `done` tự động sync `profile_text` và dispatch `UpdateUserProfileEmbeddingJob` đúng 1 lần khi text đổi; đơn `cancelled` không vào `profile_text`.
- **Acceptance Criteria:**
  - 100% test mới + 87 test cũ pass.
  - `pint --dirty` và frontend `npm run lint && npm run build` pass.

---

## 8. Quyết định đã chốt & Bằng chứng triển khai

1. **Thời điểm sync implicit profile:** Đã chốt đồng bộ khi đơn hàng chuyển sang trạng thái **`done`** trong `OrderController::updateStatus()` (sau `DB::afterCommit`), loại bỏ đơn `cancelled` khỏi lịch sử `profile_text`.
2. **Hiển thị cảnh báo dị ứng trên Menu chung (`HomeView`):** Đã thêm **nút gạt** *"Ẩn món gây dị ứng của tôi"* (lưu `localStorage`) kèm badge cảnh báo trên `DrinkCard` và hộp cảnh báo chi tiết trong `DrinkDetailModal`.
3. **Bằng chứng xác minh (2026-11-25):**
   - Full PHPUnit trong image Docker `drink-app-app` (PHP 8.3.37, SQLite in-memory): **103 tests, 463 assertions PASS** (0 failures, 0 skipped, thời gian chạy `3.02s`).
   - Laravel Pint (`--test`) trên toàn bộ file PHP thay đổi/tạo mới: **PASS**.
   - Frontend `oxlint` (**0 warnings / 0 errors** trên 40 file) + `eslint` + `vite build` (`docker compose build site`): **PASS**.
   - Đã deploy lên stack Docker đang chạy tại `https://drinks.hmmh.click` (7/7 service healthy), chạy migration 2 cột mới và backfill `allergens` cho **50/50 món** trong MySQL.

---

## 9. Bảng minh chứng bằng số liệu thực tế & Khung lập luận kiểm chứng

> Đo đạc trực tiếp ngày **2026-11-25** trên bộ test tự động (`PHPUnit 12.5.33` / `PHP 8.3.37`) và môi trường Docker đang chạy thực tế (`50 món` trong MySQL 8 + Redis 7 + OpenWeather + OpenStreetMap Nominatim + OpenAI `gpt-4o-mini`). Các thí nghiệm E2E có ghi dữ liệu mẫu đều chạy trong DB transaction và rollback ngay sau khi đo để không làm bẩn dữ liệu vận hành.

### 9.1. Minh chứng độ phủ kiểm thử tự động (Automated Test Suite)

| Nhóm kiểm thử (Test Suite) | Số test | Nội dung nghiệp vụ gợi ý & SPEC-01 được chứng minh | Kết quả |
|---|---:|---|---|
| `DrinkAllergyFilterServiceTest` (Unit) | 4 | Suy diễn `allergens` (gồm ngoại lệ sữa hạt/đậu đỏ không bị gắn nhầm `dairy`/`nuts`), lọc theo `avoid_allergens` + ghi chú tiếng Việt/Anh có dấu & không dấu, tách liên từ `"và"`, không nới lỏng khi toàn bộ món vi phạm | **PASS (4/4)** |
| `RecommendationTest` (Feature) | 12 | Phân quyền, context thời tiết + vị trí `Phường/Xã - Thành phố` (có fallback an toàn), validation tọa độ/ngữ cảnh, rate-limit theo user, giới hạn top-10 trước LLM structured rerank, lọc cứng dị ứng + `filter_summary`, trả rỗng `allergy_filtered_empty` khi lọc hết, phạt negative rating `1–2 sao`, ưu tiên món nóng ở `20°C` + prompt barista | **PASS (12/12)** |
| `PreferenceTest` (Feature) | 9 | Giá trị mặc định, quan hệ 1-1, idempotent không dispatch trùng `UpdateUserProfileEmbeddingJob` (FR6), `profile_text` lấy đơn `done` + rating `>= 4 sao`, validate `avoid_allergens`, loại bỏ `allergy_notes` khỏi `profile_text`, chặn mâu thuẫn tag độ ngọt/sữa với `sugar_level_default` (kể cả partial update) | **PASS (9/9)** |
| `OrderTest` & `AdminOrderTest` (Feature) | 24 | Lưu `weather`/`temperature`/`hour` (timezone `Asia/Ho_Chi_Minh`) thật vào `orders.context_snapshot`, vẫn tạo đơn `HTTP 201` khi Weather API lỗi; chuyển đơn sang `done` tự động sync implicit profile đúng 1 lần, bỏ qua đơn `cancelled` | **PASS (24/24)** |
| `DrinkTest`, `RatingTest`, `ReportTest` | 24 | Admin gắn/validate `allergens` cho món, đánh giá hợp lệ kích hoạt sync hồ sơ, báo cáo hiệu quả gợi ý (`recommendation-effectiveness`) đo conversion theo vị trí top 1–5 | **PASS (24/24)** |
| `EmbeddingJobTest`, `EmbeddingServiceTest`, `WeatherServiceTest` & nền tảng khác | 30 | Cosine similarity, xử lý vector lỗi, cache & fallback Weather API, auth/admin/notification/seeder | **PASS (30/30)** |
| **Tổng toàn hệ thống** | **103** | **463 assertions, 0 failures, 0 errors, 0 skipped — thời gian chạy `3.02s`** | **PASS 100%** |

### 9.2. Kiểm toán lọc cứng dị ứng trên 50 món thực tế (Zero-Leakage Audit)

Phân bố nhãn dị ứng tự động backfill trên `50/50` món khả dụng trong MySQL: `dairy = 32`, `caffeine = 41`, `nuts = 3`, `gluten = 3`, `soy = 0`, không chứa 5 nhóm dị ứng nào `= 2` (`Nước cam ép`, `Nước chanh dây`). Phân bố nhiệt độ: `cold = 46`, `both = 3`, `hot = 1`.

| Mã kịch bản | Điều kiện dị ứng đầu vào | Số món bị loại | Số món an toàn còn lại | Số món vi phạm lọt qua (Leakage) | Tỷ lệ chặn đúng (Recall) | Mẫu món an toàn trả về |
|---|---|---:|---:|---:|---:|---|
| `A1` | `avoid_allergens = ['dairy']` | 32 / 50 | 18 | **0** | **100%** | Americano, Trà đào cam sả, Trà vải hoa hồng |
| `A2` | `avoid_allergens = ['caffeine']` | 41 / 50 | 9 | **0** | **100%** | Nước cam ép, Nước chanh dây, Chocolate đá xay |
| `A3` | `avoid_allergens = ['dairy', 'caffeine']` | 48 / 50 | 2 | **0** | **100%** | Nước cam ép, Nước chanh dây |
| `A4` | `avoid_allergens = ['nuts', 'gluten']` | 5 / 50 | 45 | **0** | **100%** | Trà sữa trân châu đường đen, Trà sữa ô long, Matcha latte |
| `A5` | `allergy_notes = "dị ứng đào"` | 3 / 50 | 47 | **0** | **100%** | Không còn Trà đào cam sả & các món đào khác |
| `A6` | `allergy_notes = "dị ứng đào và dâu tây"` | 6 / 50 | 44 | **0** | **100%** | Loại đồng thời nhóm đào và dâu tây |
| `A7` (cực đoan) | `dairy` + `caffeine` + `"cam, chanh"` | 50 / 50 | 0 | **0** | **100%** | `recommendations: []`, `strategy: allergy_filtered_empty` |
| **Tổng hợp** | **7 kịch bản × 50 món = 350 lượt kiểm tra** | — | — | **0 / 350 (0.0%)** | **100.0%** | **Không có bất kỳ rò rỉ dị ứng nào** |

### 9.3. Số liệu đo đạc thực nghiệm End-to-End trên Docker Live

| Hạng mục đo đạc | Cấu hình thử nghiệm | Số liệu đo thực tế | Kết luận kiểm chứng |
|---|---|---|---|
| **Độ trễ lấy thời tiết (OpenWeather)** | Tọa độ Hà Nội `(20.99068, 105.80983)` | `2.9 ms` khi hit Redis cache (`20.01°C`, `cloudy`) | Không làm chậm checkout hoặc tải trang |
| **Độ trễ định vị Phường/Xã - Thành phố (Nominatim)** | Tọa độ `(20.99068, 105.80983)` & `(10.7769, 106.7009)` | Lần đầu (cold): `449–471 ms`; hit Redis cache 24h: **`0.1–0.2 ms`** → `"Phường Khương Đình - Hà Nội"` / `"Phường Sài Gòn - Thành phố Hồ Chí Minh"` | Chính xác địa giới hành chính Việt Nam, cache giảm >99.9% độ trễ |
| **Luồng gợi ý E2E kết hợp dị ứng kép** | `taste_tags = [less_sweet, refreshing, fresh]`, `avoid_allergens = [dairy]`, `allergy_notes = "dị ứng đào"`, `20.01°C`, `occasion = "học tập hoặc làm việc"` | `strategy = hybrid_llm`, `removed_by_allergy = 35/50`, `remaining_candidates = 15`, `leaked_in_top5 = 0/5`, độ trễ E2E `8.34 s` (chủ yếu do gọi OpenAI LLM) | Đảm bảo 0% lọt món sữa/đào; giải thích đầy đủ 5/5 món |
| **Nhận thức thời tiết lạnh (`20.01°C`) & giọng nhân viên quán** | Cùng phiên đo `20.01°C` tại Hà Nội | Top `#1` là **Americano (`both` — dùng nóng)**; `summary` dài `287 ký tự` theo giọng nhân viên quán; `mentions_mat_me_at_20c = false` (0 lần gọi 20°C là "mát mẻ") | Sát cảm nhận thời tiết Việt Nam, không còn lệch ngữ nghĩa |
| **Tác động phạt Negative Rating (`1 sao`)** | Đánh giá `1 sao` cho món `#1` (`Americano`), giữ nguyên bối cảnh | Điểm ứng viên `score` giảm tức thì từ **`0.20` → `0.00`** (áp dụng phạt `-0.35`, chặn sàn `0.0`) và bật cờ `low_rated = true` sang LLM; trong test có kiểm soát với nhiều món tương đương, món 1 sao bị đẩy xuống dưới món trung tính | Tín hiệu tiêu cực tác động định lượng, xác minh được bằng điểm số |
| **Chặn dữ liệu sở thích mâu thuẫn** | Gửi `less_sweet` + `100%`, `no_added_sugar` + `30%`, `sweet` + `0%`, hoặc cập nhật một phần tạo xung đột | **100% trả `HTTP 422`** ở Backend + UI tự động đồng bộ 2 chiều | Ngăn nhiễu đầu vào ngay trước khi tạo `profile_text` |

> **Ghi chú minh bạch kỹ thuật (Giới hạn đo đạc hiện tại):**
> 1. Tại thời điểm đo trên MySQL Docker hiện tại, cột `drinks.description_embedding` đang là `0/50` món (chưa chạy lệnh backfill embedding cho dữ liệu menu mới), nên tầng chấm điểm ứng viên đang vận hành ở nhánh `ruleScore + temperatureScoreAdjustment - negativeRatingPenalty` rồi chuyển Top-10 sang `hybrid_llm`. Khi chạy backfill embedding 1536 chiều cho 50 món, hệ thống sẽ tự động kích hoạt Cosine Similarity mà không cần sửa code.
> 2. Menu hiện tại có `46/50` món là `cold`, chỉ có `1` món `hot` và `3` món `both`; do đó khi khách đồng thời loại `dairy` (`32` món), số món nóng/pha nóng còn lại rất ít (1 món `Americano`). Đây là lý do thiết kế chọn cách **ưu tiên đẩy món nóng lên đầu + nhắc khách chọn ít đá/không đá cho các món `cold`** thay vì lọc rỗng danh sách.

### 9.4. Khung lập luận 4 tầng khi bảo vệ trước hội đồng

Khi được hỏi: *"Dựa vào đâu để em chứng minh luồng gợi ý này hoạt động đúng như thiết kế chứ không phải chạy ngẫu nhiên của AI?"*, có thể trả lời theo **4 lớp bằng chứng kiểm chứng được**:

1. **Tách bạch phần quyết định cứng (Deterministic) và phần linh hoạt (Probabilistic AI):**
   - Các ràng buộc an toàn và nghiệp vụ cốt lõi (**lọc dị ứng**, **chặn mâu thuẫn đường/khẩu vị**, **phạt điểm rating 1–2 sao**, **cộng điểm thời tiết lạnh/nóng**) được hiện thực hoàn toàn bằng code PHP xác định trước khi gọi LLM. AI (`gpt-4o-mini`) chỉ được phép chọn `drink_id` trong tập tối đa 10 ứng viên **đã sạch dị ứng** và sinh lời tư vấn theo JSON Schema nghiêm ngặt (`strict: true`).
2. **Kiểm chứng bằng bộ kiểm thử tự động lặp lại được (`103 tests / 463 assertions`):**
   - Mọi ca biên nhạy cảm (dị ứng tiếng Việt có/không dấu, xung đột toàn menu, đánh giá 1 sao, đơn hủy `cancelled` không vào hồ sơ, API thời tiết/định vị sập vẫn đặt đơn được) đều được mã hóa thành test tự động chạy sạch trong `3.02 giây`.
3. **Kiểm toán định lượng trên dữ liệu thực (`0 / 350` rò rỉ dị ứng):**
   - Thử nghiệm 7 kịch bản dị ứng từ đơn lẻ đến kết hợp cực đoan trên toàn bộ 50 món thật cho kết quả **0% leakage**, kèm `meta.filter_summary` hiển thị minh bạch số món đã loại ngay trên giao diện người dùng.
4. **Khả năng truy vết & đo lường hiệu quả thực tế (Auditability & Online Metrics):**
   - Mọi lượt gợi ý đều được ghi bất biến vào bảng `recommendation_logs` (lưu `context_snapshot`, `filter_summary`, `candidate_drink_ids`, `final_ranked_ids`, `llm_explanation`), và đơn hàng lưu `orders.context_snapshot` có `weather`/`temperature` thật. Nhờ đó, API `/api/admin/reports/recommendation-effectiveness` đo trực tiếp tỷ lệ chuyển đổi (conversion rate) từ gợi ý sang đơn hàng hoàn tất theo từng vị trí `#1–#5` trong cửa sổ thời gian thực.
