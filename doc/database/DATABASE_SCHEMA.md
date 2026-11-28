# Database Schema Overview

> Tổng quan thiết kế database: tên bảng, mục đích, cấu trúc bảng, dữ liệu mẫu. Chi tiết đầy đủ (index, FK, business rule, ghi chú thiết kế) xem tại từng file trong [`tables/`](tables/). Bối cảnh nghiệp vụ: [`SPEC_smart-drink-recommendation-app.md`](../SPEC_smart-drink-recommendation-app.md).

## Mục lục

1. [users](#1-users)
2. [user_preferences](#2-user_preferences)
3. [drinks](#3-drinks)
4. [orders](#4-orders)
5. [order_items](#5-order_items)
6. [ratings](#6-ratings)
7. [recommendation_logs](#7-recommendation_logs)
8. [notifications](#8-notifications)
9. [drink_similarities](#9-drink_similarities)
10. [recommendation_events](#10-recommendation_events)
11. [dining_tables](#11-dining_tables)
12. [toppings](#12-toppings)
13. [payments](#13-payments)

---

## 1. `users`

**Mục đích**: Lưu tài khoản người dùng (Customer & Admin), phục vụ đăng ký/đăng nhập (UC-01) và phân quyền.

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `name` | VARCHAR(255) | NO | | Tên hiển thị |
| `email` | VARCHAR(255) | NO | | Email đăng nhập, UNIQUE |
| `email_verified_at` | TIMESTAMP | YES | NULL | Thời điểm xác thực email |
| `password` | VARCHAR(255) | NO | | Mật khẩu đã hash (bcrypt) |
| `role` | ENUM('customer','admin') | NO | 'customer' | Phân quyền Customer/Admin |
| `is_active` | BOOLEAN / TINYINT(1) | NO | true | Tài khoản đang hoạt động; tài khoản bị tắt không thể đăng nhập |
| `remember_token` | VARCHAR(100) | YES | NULL | Token "remember me" của Laravel |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | |

**Dữ liệu mẫu**:

```json
{
  "id": 1,
  "name": "Nguyễn Văn A",
  "email": "vana@example.com",
  "email_verified_at": "2026-08-20T10:00:00Z",
  "role": "customer",
  "created_at": "2026-08-20T10:00:00Z",
  "updated_at": "2026-08-20T10:00:00Z"
}
```

---

## 2. `user_preferences`

**Mục đích**: Lưu hồ sơ sở thích cá nhân hoá của user (explicit + tổng hợp implicit), là nguồn dữ liệu chính cho vector `profile_embedding` dùng trong Recommendation module (UC-02, FR1).

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `user_id` | BIGINT UNSIGNED (FK → users.id, UNIQUE) | NO | | 1 user – 1 hồ sơ |
| `taste_tags` | JSON | YES | NULL | VD: `["ngọt","có_caffeine"]` |
| `avoid_allergens` | JSON | YES | NULL | Danh sách nhóm dị ứng cần tránh (`AllergenTag`: `dairy`, `caffeine`, `nuts`, `soy`, `gluten`) |
| `sugar_level_default` | ENUM('0','30','50','70','100') | NO | '100' | % đường mặc định |
| `ice_level_default` | ENUM('no_ice','less_ice','normal_ice','extra_ice') | NO | 'normal_ice' | Mức đá mặc định |
| `allergy_notes` | TEXT | YES | NULL | Ghi chú dị ứng |
| `profile_text` | TEXT | YES | NULL | Đoạn text tổng hợp dùng để embed |
| `profile_embedding` | JSON | YES | NULL | Vector 1536 chiều (text-embedding-3-small) |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | |

**Dữ liệu mẫu**:

```json
{
  "id": 1,
  "user_id": 1,
  "taste_tags": ["ngọt", "có_caffeine", "trái_cây"],
  "sugar_level_default": "70",
  "ice_level_default": "normal_ice",
  "allergy_notes": "Dị ứng đậu phộng",
  "profile_text": "Khách hàng thích đồ uống ngọt vừa, có caffeine, hương trái cây. Từng đặt: Trà đào cam sả, Cà phê sữa đá. Đánh giá cao: Trà sữa trân châu (5 sao).",
  "profile_embedding": [0.0123, -0.0456, "...(1536 số thực)..."],
  "created_at": "2026-08-20T10:05:00Z",
  "updated_at": "2026-08-25T08:30:00Z"
}
```

---

## 3. `drinks`

**Mục đích**: Danh mục menu đồ uống, phục vụ xem menu (UC-03), Admin CRUD (UC-08), và là nguồn ứng viên cho Recommendation module.

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `name` | VARCHAR(255) | NO | | Tên món |
| `description` | TEXT | YES | NULL | Mô tả món |
| `ingredients` | TEXT | YES | NULL | Nguyên liệu (mô tả dạng text) |
| `category` | VARCHAR(100) | NO | | VD: "trà sữa", "cà phê", "nước ép" |
| `price` | DECIMAL(10,2) | NO | | Đơn giá gốc Size S (VNĐ) |
| `size_options` | JSON | YES | NULL | Phụ thu tuỳ biến theo size (VD: `{"S":0,"M":5000,"L":10000}`; `NULL` dùng mặc định `config/menu.php`) |
| `calories` | INT UNSIGNED | YES | NULL | Số calo |
| `temperature_type` | ENUM('hot','cold','both') | NO | 'both' | Loại nhiệt độ phục vụ |
| `tags` | JSON | YES | NULL | VD: `["best_seller","ít_ngọt"]` |
| `allergens` | JSON | YES | NULL | Mảng `AllergenTag` (`dairy`, `caffeine`, `nuts`, `soy`, `gluten`) phục vụ lọc cứng dị ứng |
| `image_url` | VARCHAR(255) | YES | NULL | Đường dẫn ảnh món |
| `image_path` | VARCHAR(255) | YES | NULL | File ảnh do Admin tải lên disk public |
| `is_available` | BOOLEAN | NO | true | Còn bán / đã ẩn khỏi menu |
| `description_embedding` | JSON | YES | NULL | Vector từ name+ingredients+tags |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | |
| `deleted_at` | TIMESTAMP | YES | NULL | Soft delete |

**Dữ liệu mẫu**:

```json
{
  "id": 12,
  "name": "Trà đào cam sả",
  "description": "Trà đen ủ lạnh kết hợp đào ngâm, cam tươi và sả thơm mát.",
  "ingredients": "Trà đen, đào ngâm, cam tươi, sả, đường",
  "category": "trà trái cây",
  "price": 45000.00,
  "calories": 180,
  "temperature_type": "cold",
  "tags": ["best_seller", "trái_cây", "giải_khát"],
  "image_url": "/images/drinks/tra-dao-cam-sa.jpg",
  "is_available": true,
  "description_embedding": [0.0211, -0.0187, "...(1536 số thực)..."],
  "created_at": "2026-08-15T09:00:00Z",
  "updated_at": "2026-08-24T14:20:00Z",
  "deleted_at": null
}
```

---

## 4. `orders`

**Mục đích**: Lưu đơn hàng của customer hoặc khách vãng lai, kèm snapshot ngữ cảnh lúc đặt (UC-05, UC-06, UC-09).

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `user_id` | BIGINT UNSIGNED (FK → users.id) | YES | NULL | Chủ đơn đăng nhập; `NULL` với khách vãng lai |
| `dining_table_id` | BIGINT UNSIGNED (FK → dining_tables.id) | YES | NULL | Bàn phục vụ (`nullOnDelete`) |
| `table_label` | VARCHAR(100) | YES | NULL | Snapshot tên bàn lúc đặt |
| `tracking_token` | VARCHAR(64) | YES | NULL | UNIQUE — token 32 ký tự theo dõi đơn live |
| `idempotency_key` | VARCHAR(64) | YES | NULL | UNIQUE — khoá chống đặt trùng đơn |
| `customer_name` | VARCHAR(100) | YES | NULL | Snapshot tên customer hoặc tên guest nhập lúc checkout |
| `status` | ENUM('pending','confirmed','done','cancelled') | NO | 'pending' | Trạng thái đơn |
| `payment_method` | VARCHAR(20) | NO | 'cash' | `PaymentMethod`: `cash`, `online_qr` |
| `payment_status` | VARCHAR(30) | NO | 'unpaid' | `PaymentStatus`: `unpaid`, `pending_payment`, `paid`, `failed`, `expired`, `refunded` |
| `total_price` | DECIMAL(10,2) | NO | | Tổng tiền = Σ(order_items.subtotal) |
| `context_snapshot` | JSON | YES | NULL | `{hour, weather, temperature, weather_captured_at, order_type, occasion, lat, lon}` lúc đặt |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | Thời điểm đổi trạng thái gần nhất |

**Dữ liệu mẫu**:

```json
{
  "id": 501,
  "user_id": 1,
  "status": "done",
  "total_price": 90000.00,
  "context_snapshot": {
    "hour": 15,
    "weather": "sunny",
    "temperature": 34.5,
    "occasion": "sau khi tập gym"
  },
  "created_at": "2026-08-25T15:10:00Z",
  "updated_at": "2026-08-25T15:40:00Z"
}
```

---

## 5. `order_items`

**Mục đích**: Chi tiết từng món trong 1 đơn hàng, kèm snapshot đơn giá tại thời điểm đặt.

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `order_id` | BIGINT UNSIGNED (FK → orders.id) | NO | | Đơn hàng chứa món này |
| `drink_id` | BIGINT UNSIGNED (FK → drinks.id) | NO | | Món được đặt |
| `quantity` | SMALLINT UNSIGNED | NO | 1 | Số lượng |
| `size` | VARCHAR(5) | NO | 'M' | `DrinkSize`: `S`, `M`, `L` |
| `size_surcharge` | DECIMAL(10,2) | NO | 0 | Phụ thu size snapshot tại thời điểm đặt |
| `sugar_level` | ENUM('0','30','50','70','100') | NO | '100' | % đường đã chọn |
| `ice_level` | ENUM('no_ice','less_ice','normal_ice','extra_ice') | NO | 'normal_ice' | Mức đá đã chọn |
| `toppings_snapshot` | JSON | YES | NULL | Snapshot topping đã chọn `[{id, name, price}]` |
| `note` | VARCHAR(255) | YES | NULL | Ghi chú thêm (VD: "ít đá hơn bình thường") |
| `unit_price` | DECIMAL(10,2) | NO | | Đơn giá món gốc snapshot tại thời điểm đặt |
| `subtotal` | DECIMAL(10,2) | NO | | `(unit_price + size_surcharge + Σtopping_price) * quantity` |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | |

**Dữ liệu mẫu**:

```json
{
  "id": 900,
  "order_id": 501,
  "drink_id": 12,
  "quantity": 2,
  "sugar_level": "70",
  "ice_level": "normal_ice",
  "note": null,
  "unit_price": 45000.00,
  "subtotal": 90000.00,
  "created_at": "2026-08-25T15:10:00Z",
  "updated_at": "2026-08-25T15:10:00Z"
}
```

---

## 6. `ratings`

**Mục đích**: Lưu đánh giá/feedback của user cho món đã uống (UC-07), làm input implicit cho hồ sơ sở thích.

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `user_id` | BIGINT UNSIGNED (FK → users.id) | NO | | Người đánh giá |
| `drink_id` | BIGINT UNSIGNED (FK → drinks.id) | NO | | Món được đánh giá |
| `order_id` | BIGINT UNSIGNED (FK → orders.id) | NO | | Đơn hàng liên quan |
| `rating` | TINYINT UNSIGNED | NO | | 1–5 sao |
| `comment` | TEXT | YES | NULL | Bình luận |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | |

Ràng buộc: UNIQUE `(user_id, order_id, drink_id)`.

**Dữ liệu mẫu**:

```json
{
  "id": 210,
  "user_id": 1,
  "drink_id": 12,
  "order_id": 501,
  "rating": 5,
  "comment": "Trà đào rất ngon, vị cam sả hài hoà, sẽ đặt lại!",
  "created_at": "2026-08-25T18:00:00Z",
  "updated_at": "2026-08-25T18:00:00Z"
}
```

---

## 7. `recommendation_logs`

**Mục đích**: Ghi log mỗi lượt gợi ý (context, danh sách gợi ý, món user thực sự chọn) để đánh giá chất lượng gợi ý sau này (FR8).

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `user_id` | BIGINT UNSIGNED (FK → users.id) | NO | | User nhận gợi ý |
| `strategy` | VARCHAR(50) | YES | NULL | Chiến lược sinh gợi ý (`popular`, `rule_based`, `semantic_only`, `hybrid`, `hybrid_llm`, `ai_barista_rag`, `ai_barista_fallback`, fallback...) |
| `experiment_variant` | VARCHAR(50) | YES | NULL | Nhóm A/B test (`control_rule`, `treatment_hybrid`, `treatment_hybrid_llm`, `admin_override`) |
| `query_text` | VARCHAR(300) | YES | NULL | Câu truy vấn tự nhiên AI Barista đã lọc PII (SPEC-04) |
| `extracted_constraints` | JSON | YES | NULL | JSON ràng buộc trích xuất ở Bước 1 AI Barista (SPEC-04) |
| `context_snapshot` | JSON | YES | NULL | Ngữ cảnh tại thời điểm gợi ý |
| `candidate_drink_ids` | JSON | YES | NULL | Top 10 ID sau pre-filter + scoring + MMR |
| `final_ranked_ids` | JSON | YES | NULL | Top 5 ID sau khi LLM re-rank |
| `score_breakdown` | JSON | YES | NULL | Điểm chi tiết 4 tín hiệu (`semantic`, `collaborative`, `context_popularity`, `rating`) và `penalty` cho Top 10 ứng viên (SPEC-02) |
| `llm_explanation` | TEXT | YES | NULL | Giải thích của LLM (có thể là văn bản tổng hợp hoặc chuỗi JSON `{drink_id: explanation}` nếu cần giải thích riêng từng món) |
| `latency_ms` | INT UNSIGNED | YES | NULL | Tổng thời gian xử lý pipeline (ms) |
| `llm_latency_ms` | INT UNSIGNED | YES | NULL | Thời gian phản hồi OpenAI riêng lẻ (ms) |
| `prompt_tokens` | INT UNSIGNED | YES | NULL | Số token đầu vào LLM |
| `completion_tokens` | INT UNSIGNED | YES | NULL | Số token đầu ra LLM |
| `estimated_cost_usd` | DECIMAL(10,6) | YES | NULL | Chi phí ước tính cho lượt gọi (USD) |
| `created_at` | TIMESTAMP | YES | NULL | Bảng log immutable, không có `updated_at` |

**Dữ liệu mẫu**:

```json
{
  "id": 3050,
  "user_id": 1,
  "context_snapshot": { "hour": 15, "weather": "sunny", "temperature": 34.5 },
  "candidate_drink_ids": [12, 7, 19, 3, 25, 8, 14, 21, 6, 30],
  "final_ranked_ids": [12, 19, 7, 25, 3],
  "llm_explanation": "{\"12\":\"Trời nóng, trà đào cam sả mát lạnh giải khát tốt.\",\"19\":\"Phù hợp sở thích trái cây và caffeine nhẹ của bạn.\"}",
  "created_at": "2026-08-25T15:08:30Z"
}
```


---

## 8. `notifications`

**Mục đích**: Lưu thông báo bền cho người dùng (Customer & Admin) trong database (NOTIFY-01, FR11). Admin nhận thông báo khi có đơn hàng mới; Customer nhận thông báo khi tạo đơn thành công và khi trạng thái đơn thay đổi.

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | CHAR(36) / UUID (PK) | NO | | Khóa chính dạng UUID |
| `type` | VARCHAR(255) | NO | | Tên class notification (VD: `App\Notifications\NewOrderNotification`) |
| `notifiable_type` | VARCHAR(255) | NO | | Model sở hữu thông báo (`App\Models\User`) |
| `notifiable_id` | BIGINT UNSIGNED | NO | | ID của user nhận thông báo |
| `data` | TEXT / JSON | NO | | Payload thông báo (VD: `{ "order_id": 1, "title": "...", "message": "..." }`) |
| `read_at` | TIMESTAMP | YES | NULL | Thời điểm đọc thông báo (NULL nếu chưa đọc) |
| `created_at` | TIMESTAMP | YES | NULL | Thời điểm phát sinh thông báo |
| `updated_at` | TIMESTAMP | YES | NULL | Thời điểm cập nhật trạng thái |

Ràng buộc & Index:
- PRIMARY KEY: `id` (UUID)
- INDEX: `(notifiable_type, notifiable_id)` (morphs index để truy vấn nhanh thông báo của user)

**Dữ liệu mẫu**:

```json
{
  "id": "9d1b2f4c-7a8e-4a9b-8c1d-1a2b3c4d5e6f",
  "type": "App\\Notifications\\NewOrderNotification",
  "notifiable_type": "App\\Models\\User",
  "notifiable_id": 2,
  "data": {
    "order_id": 105,
    "title": "Đơn hàng mới #105",
    "message": "Khách hàng Nguyễn Văn A vừa đặt đơn hàng với tổng tiền 88.000 đ.",
    "status": "pending"
  },
  "read_at": null,
  "created_at": "2026-10-01T08:30:00Z",
  "updated_at": "2026-10-01T08:30:00Z"
}
```

---

## 9. `drink_similarities`

**Mục đích**: Lưu ma trận đồng xuất hiện Item-Item Collaborative Filtering tính offline từ các đơn hàng hoàn tất (`orders.status = 'done'`) để phục vụ tín hiệu `S_cf` trong `HybridScoringService` và endpoint `GET /api/drinks/{drink}/related` (SPEC-02).

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `drink_id` | BIGINT UNSIGNED (FK → drinks.id, CASCADE) | NO | | Món nguồn |
| `similar_drink_id` | BIGINT UNSIGNED (FK → drinks.id, CASCADE) | NO | | Món tương đồng / hay đặt cùng |
| `score` | DECIMAL(6,4) | NO | | Điểm Cosine-Lift đồng xuất hiện $[0, 1]$ |
| `co_order_count` | INT UNSIGNED | NO | `0` | Số rổ khách hàng/đơn hàng mua cùng |
| `computed_at` | TIMESTAMP | YES | NULL | Thời điểm chạy `recommendations:compute-signals` gần nhất |

Ràng buộc & Index:
- `UNIQUE (drink_id, similar_drink_id)`
- `INDEX (drink_id, score)`

---

## 10. `recommendation_events`

**Mục đích**: Theo dõi tương tác thực tế (`click`, `add_to_cart`) của người dùng trên danh sách Top 5 gợi ý để tính CTR và Add-to-Cart Rate cho khung A/B Testing (SPEC-03).

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `recommendation_log_id` | BIGINT UNSIGNED (FK → recommendation_logs.id, CASCADE) | NO | | Phiên gợi ý |
| `user_id` | BIGINT UNSIGNED (FK → users.id, CASCADE) | NO | | Người dùng tương tác |
| `drink_id` | BIGINT UNSIGNED (FK → drinks.id, CASCADE) | NO | | Món được chọn |
| `event_type` | VARCHAR(30) | NO | | `click` hoặc `add_to_cart` |
| `rank_position` | TINYINT UNSIGNED | NO | | Vị trí món trong Top 5 (`1..5`) |
| `created_at` | TIMESTAMP | YES | NULL | Thời điểm tương tác (append-only) |

Ràng buộc & Index:
- `UNIQUE rec_events_idempotent_unique (recommendation_log_id, user_id, drink_id, event_type)`
- `INDEX rec_events_log_type_index (recommendation_log_id, event_type)`
- `INDEX (created_at)`

---

## 11. `dining_tables`

**Mục đích**: Quản lý bàn phục vụ tại quán và mã QR đặt món tại bàn (`?table=B01` — SPEC-05).

**Cấu trúc bảng**:

| Cột | Kiểu | Null | Default | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED (PK, AI) | NO | | Khoá chính |
| `code` | VARCHAR(20) | NO | | UNIQUE — mã bàn chữ in hoa (VD: `B01`, `B10`) |
| `name` | VARCHAR(100) | NO | | Tên hiển thị (VD: `Bàn 01 - Tầng 1`) |
| `capacity` | TINYINT UNSIGNED | NO | `4` | Số chỗ ngồi |
| `is_active` | BOOLEAN / TINYINT(1) | NO | `true` | Cho phép quét QR đặt món |
| `created_at` | TIMESTAMP | YES | NULL | |
| `updated_at` | TIMESTAMP | YES | NULL | |

Chi tiết xem tại [`tables/dining_tables.md`](tables/dining_tables.md).

---

## 12. `toppings`

**Mục đích**: Lưu danh mục topping phụ thu kèm nhóm dị ứng `AllergenTag` (SPEC-06). Chi tiết xem tại [`tables/toppings.md`](tables/toppings.md).

---

## 13. `payments`

**Mục đích**: Lưu giao dịch thanh toán tiền mặt và thanh toán trực tuyến qua **Cổng thanh toán SePay PG** (`sepay/sepay-pg` SDK, IPN `X-Secret-Key`, đối soát chủ động `verify-payment`) hoặc **VietQR SePay** (`Authorization: Apikey`) có hạn 15 phút (SPEC-06). Chi tiết xem tại [`tables/payments.md`](tables/payments.md).
