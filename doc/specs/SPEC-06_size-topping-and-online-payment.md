# SPEC-06: Nghiệp vụ F&B Hoàn chỉnh — Size (S/M/L), Topping Phụ thu & Thanh toán Online Sandbox (VietQR / VNPay / PayOS)

> **Trạng thái:** `DRAFT — Chờ duyệt`  
> **Mức ưu tiên:** `P1 — Hoàn thiện chuẩn sản phẩm thương mại`  
> **Liên kết backlog hiện có:** `ORDER-01` trong `AGENTS.md`  
> **Giá trị khi bảo vệ đồ án:** Giải quyết triệt để điểm lệch giữa SPEC và code về Size đồ uống, bổ sung hệ thống Topping linh hoạt đúng nghiệp vụ quán trà sữa/cafe thật, và thay "thanh toán giả lập" bằng luồng **Thanh toán Online Sandbox có Webhook + Idempotency + Xác thực chữ ký**, thể hiện tư duy thiết kế hệ thống giao dịch an toàn.

---

## 1. Hiện trạng & Vấn đề

1. **Thiếu Size & Topping (`ORDER-01`):**
   - `order_items` hiện chỉ lưu `sugar_level`, `ice_level`, `note`, `unit_price`, `subtotal`.
   - Trong thực tế quán đồ uống, Size (`S/M/L`) và Topping (Trân châu đen, Kem phô mai, Thạch dừa...) là yếu tố bắt buộc ảnh hưởng trực tiếp tới giá bán và công thức pha chế.
2. **Thanh toán mới ở mức giả lập:**
   - Khi khách bấm đặt hàng trong `CheckoutView.vue`, đơn lập tức tạo ở trạng thái `pending` mà không có khái niệm phương thức thanh toán (`cash` / `online`), trạng thái thanh toán (`unpaid` / `paid` / `failed` / `refunded`), hay cơ chế chống bấm đúp đặt trùng đơn (*idempotency*).

---

## 2. Yêu cầu chức năng & Quy tắc nghiệp vụ

### 2.1. Size đồ uống (S / M / L)
- **FR-06.1:** Chuẩn hóa enum `DrinkSize`:
  - `S` (Nhỏ — mặc định giá gốc `+0₫` hoặc quy ước `M` là giá gốc, `S: -5.000₫`, `L: +8.000₫` — xem mục 8 để chốt).
  - *Quy ước khuyến nghị (đơn giản, không bao giờ âm giá):* Giá trong `drinks.price` là giá **Size M (Tiêu chuẩn)**, hỗ trợ cấu hình phụ thu theo quán hoặc theo từng món:
    - `S`: `+0₫` (hoặc không áp dụng nếu món chỉ có 1 size) → khuyến nghị **`M` (+0₫)** là mặc định, **`L` (+8.000₫)**, **`XL` (+14.000₫)** hoặc **`S` (+0₫), `M` (+5.000₫), `L` (+10.000₫)**.
- **FR-06.2:** Cho phép Admin cấu hình `available_sizes` cho từng món (ví dụ Espresso nóng chỉ có `S/M`, Trà trái cây có `M/L`).
- **FR-06.3:** Khi tính tiền, backend **bắt buộc tự tính lại toàn bộ giá từ DB** (không bao giờ tin giá gửi từ frontend), sau đó snapshot `size`, `size_surcharge`, `unit_price`, `toppings_snapshot`, `subtotal` vào `order_items`.

### 2.2. Topping phụ thu
- **FR-06.4:** Admin quản lý danh mục Topping riêng (CRUD tên, giá, trạng thái còn hàng `is_available`, nhóm dị ứng `allergens` để đồng bộ với SPEC-01!).
- **FR-06.5:** Mỗi item trong giỏ hàng cho phép chọn tối đa `3` topping khác nhau.
- **FR-06.6:** Công thức tính giá một dòng `order_items`:
  $$\text{subtotal} = \left(\text{base\_price} + \text{size\_surcharge} + \sum \text{topping\_price}\right) \times \text{quantity}$$
- **FR-06.7:** Khi giá topping hoặc tên topping thay đổi về sau, lịch sử đơn cũ vẫn giữ nguyên nhờ `toppings_snapshot` (JSON) và bảng chi tiết.

### 2.3. Thanh toán Online Sandbox & Idempotency
- **FR-06.8:** Hỗ trợ 2 phương thức thanh toán khi checkout:
  - `cash` (Thanh toán tại quầy / Tiền mặt): đơn tạo ngay với `payment_status = 'unpaid'`, `status = 'pending'`. Khi Admin đánh dấu `done` hoặc bấm *"Đã thu tiền"*, chuyển `payment_status = 'paid'`.
  - `online_qr` (Thanh toán QR Online — tích hợp **PayOS Sandbox** hoặc **VNPay Sandbox** hoặc **Mock VietQR Gateway** chạy cục bộ cho môi trường offline):
    - Đơn tạo với `payment_status = 'pending_payment'`, sinh mã QR / payment URL có thời hạn **15 phút** (`expires_at`).
    - Sau khi thanh toán thành công, cổng thanh toán gọi **Webhook API** về backend → backend **xác thực chữ ký HMAC-SHA256**, kiểm tra số tiền khớp, cập nhật `payment_status = 'paid'` trong DB transaction (có `lockForUpdate()`) và phát sự kiện real-time (SPEC-05) để màn hình khách tự chuyển sang trang xác nhận thành công.
- **FR-06.9:** **Idempotency Key:** Header `Idempotency-Key` (UUID v4 do frontend tạo cho mỗi lần bấm đặt hàng) được lưu trong Redis/DB (TTL 10 phút) để chống tạo 2 đơn hàng giống nhau khi khách bấm đúp hoặc mạng lag gửi retry.
- **FR-06.10:** **Tự động hủy đơn quá hạn thanh toán:** Scheduled job (`orders:expire-unpaid`) chạy mỗi 5 phút hủy các đơn `online_qr` quá 15 phút chưa thanh toán (`payment_status = 'expired'`, `status = 'cancelled'`).

---

## 3. Thiết kế Cơ sở dữ liệu & Enum

### 3.1. Enum mới
- `backend/app/Enums/DrinkSize.php`: `S = 'S'`, `M = 'M'`, `L = 'L'`
- `backend/app/Enums/PaymentMethod.php`: `Cash = 'cash'`, `OnlineQr = 'online_qr'`
- `backend/app/Enums/PaymentStatus.php`: `Unpaid = 'unpaid'`, `PendingPayment = 'pending_payment'`, `Paid = 'paid'`, `Failed = 'failed'`, `Expired = 'expired'`, `Refunded = 'refunded'`

### 3.2. Bảng mới: `toppings`
| Cột | Kiểu | Mô tả |
|---|---|---|
| `id` | `bigint PK` | |
| `name` | `string(100)` | VD: Trân châu đen, Kem phô mai, Thạch vải |
| `price` | `decimal(10,2)` | VD: `8000.00`, `12000.00` |
| `allergens` | `json`, nullable | VD: `["dairy"]` cho Kem phô mai |
| `is_available` | `boolean`, default `true` | Trạng thái còn/hết |
| `created_at`, `updated_at`, `deleted_at` | `timestamp` | SoftDeletes |

### 3.3. Bảng mới: `payments`
| Cột | Kiểu | Mô tả |
|---|---|---|
| `id` | `bigint PK` | |
| `order_id` | `foreignId` (FK `orders`, cascade) | |
| `provider` | `string(30)` | `cash`, `payos`, `vnpay`, `mock_vietqr` |
| `transaction_code` | `string(100)`, unique | Mã tham chiếu giao dịch gửi sang cổng |
| `provider_ref` | `string(100)`, nullable | Mã giao dịch phía cổng thanh toán trả về |
| `amount` | `decimal(10,2)` | Số tiền yêu cầu thanh toán |
| `status` | `string(30)` | `PaymentStatus` |
| `checkout_url` | `text`, nullable | Link/QR payload |
| `raw_webhook_payload` | `json`, nullable | Log webhook đã làm sạch để đối soát |
| `expires_at` | `timestamp`, nullable | Hạn thanh toán (15 phút) |
| `paid_at` | `timestamp`, nullable | Thời điểm thanh toán thành công |
| `created_at`, `updated_at` | `timestamp` | |

### 3.4. Mở rộng `drinks`, `orders` và `order_items`
- `drinks`: thêm `size_options` (`json`, nullable — ví dụ `{"S": 0, "M": 5000, "L": 10000}`, nếu null dùng cấu hình mặc định trong `config/menu.php`).
- `orders`: thêm `payment_method` (`string(20)`, default `cash`), `payment_status` (`string(30)`, default `unpaid`), `idempotency_key` (`string(64)`, nullable, unique).
- `order_items`: thêm `size` (`string(5)`, default `'M'`), `size_surcharge` (`decimal(10,2)`, default `0`), `toppings_snapshot` (`json`, nullable — lưu `[{id, name, price}]`).

---

## 4. Hợp đồng API

| Method | Route | Quyền | Chức năng |
|---|---|---|---|
| GET | `/api/toppings` | Public | Danh sách topping đang còn hàng |
| GET/POST/PUT/DELETE | `/api/admin/toppings` | Admin | CRUD topping |
| POST | `/api/orders` | Public + Optional Auth | Bổ sung `payment_method`, `items[].size`, `items[].topping_ids[]`, header `Idempotency-Key`; trả thêm object `payment` (có `checkout_url` / `qr_code` nếu là `online_qr`) |
| POST | `/api/payments/webhook/{provider}` | Public (HMAC Verified) | Nhận callback từ cổng thanh toán, idempotent, cập nhật `payments` + `orders` |
| POST | `/api/payments/{payment}/simulate-paid` | Admin (chỉ bật khi `APP_ENV != production` hoặc `PAYMENT_SANDBOX_SIMULATE=true`) | Giả lập webhook thành công có ký HMAC thật khi demo offline mất mạng |
| PATCH | `/api/admin/orders/{order}/payment` | Admin | Đánh dấu đã thu tiền mặt (`cash` → `paid`) |

---

## 5. Thiết kế Giao diện (Frontend Vue 3)

- **`frontend/src/constants/drinkOptions.js`:** Thêm `SIZE_OPTIONS` (`S`, `M`, `L`) và `PAYMENT_METHOD_OPTIONS`.
- **`DrinkDetailModal.vue`:** Thêm bộ chọn Size (hiển thị phụ thu `(+5.000₫)`) + chọn Topping (tối đa 3), tự cập nhật tạm tính trực tiếp trên nút *"Thêm vào giỏ — XX.000₫"*.
- **`stores/cart.js`:** Cập nhật khóa phân biệt dòng giỏ hàng (`cartKey`) bao gồm `drink_id + size + sugar + ice + sorted(topping_ids) + note` để 2 ly cùng món khác size/topping không bị gộp nhầm.
- **`CheckoutView.vue`:**
  - Chọn phương thức thanh toán (*Thanh toán tại quầy* hoặc *Chuyển khoản QR*).
  - Nếu chọn QR: hiển thị màn hình mã QR + đồng hồ đếm ngược 15:00 + tự động chuyển màn hình thành công khi nhận tín hiệu `paid` (qua WebSocket hoặc polling nhẹ).
- **`AdminMenuView.vue`:** Thêm tab **"Quản lý Topping"** để Admin thêm/sửa/ẩn topping.

---

## 6. Kế hoạch Kiểm thử & Acceptance Criteria

- **Feature Tests:**
  - `OrderPricingTest`: kiểm tra backend tự tính đúng `(base + size + toppings) * qty`, từ chối topping đã ẩn/xóa (422), từ chối chọn `> 3` topping (422).
  - `OrderIdempotencyTest`: gửi 2 request liên tiếp với cùng `Idempotency-Key` chỉ tạo đúng 1 order và trả cùng response.
  - `PaymentWebhookTest`: webhook sai chữ ký HMAC trả `401/403`; webhook hợp lệ chuyển `paid` và gọi lần 2 vẫn idempotent không lỗi; số tiền lệch bị từ chối.
  - `ExpireUnpaidOrdersTest`: command tự hủy đơn `pending_payment` quá 15 phút và không ảnh hưởng đơn `cash` hay đơn đã `paid`.
- **Acceptance Criteria:**
  - Cập nhật đồng bộ `doc/SPEC_smart-drink-recommendation-app.md` (xóa hoàn toàn task nợ `ORDER-01`).
  - Toàn bộ đơn hàng cũ trong DB không bị lỗi render khi `size = 'M'` và `toppings_snapshot = null`.

---

## 7. Câu hỏi mở cần chốt trước khi lập trình

1. **Quy ước giá Size:** Giữ giá hiện tại của 50 món trong DB là **Size M (+0₫)** và thêm **Size S (-5.000₫)** / **Size L (+8.000₫)**, hay giữ giá DB là **Size S (+0₫)** và **M (+5.000₫)**, **L (+10.000₫)**? *(Khuyến nghị: S +0 / M +5k / L +10k hoặc M +0 / L +8k để đảm bảo giá không bao giờ bất hợp lý).*
2. **Cổng thanh toán Sandbox ưu tiên:** Chọn **PayOS** (dễ đăng ký miễn phí ở VN, tạo VietQR thật quét bằng app ngân hàng được luôn), **VNPay Sandbox** (quen thuộc với hội đồng đồ án VN), hay **Mock VietQR + Signed Webhook Simulator** (không phụ thuộc tài khoản ngoài, demo offline an toàn 100%)?
