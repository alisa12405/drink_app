# SPEC-01: Lọc cứng dị ứng (Allergy Hard-Filter), Khép kín vòng Implicit Feedback & Lưu Weather Context vào Đơn hàng

> **Trạng thái:** `DRAFT — Chờ duyệt`  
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

## 8. Câu hỏi mở cần chốt trước khi lập trình

1. **Thời điểm sync implicit profile:** Chọn sync khi đơn chuyển sang `done` (chính xác hơn về hành vi thực sự đã uống) hay ngay khi `store` (cập nhật tức thời hơn khi demo)? *(Khuyến nghị: `done`, hoặc cấu hình được qua env cho môi trường demo).*
2. **Hiển thị cảnh báo dị ứng trên Menu chung:** Khi customer đã đăng nhập xem danh sách menu chính (`HomeView`), có muốn thêm nút gạt *"Ẩn món gây dị ứng của tôi"* hay chỉ hiện nhãn cảnh báo?
