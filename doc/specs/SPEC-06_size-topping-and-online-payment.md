# SPEC-06: Nghiệp vụ F&B Hoàn chỉnh — Size (S/M/L), Topping Phụ thu & Thanh toán Online (SePay Payment Gateway & VietQR)

> **Trạng thái:** `DONE — Đã triển khai với Size S (+0đ)/M (+5.000đ)/L (+10.000đ), Topping, Idempotency & SePay Payment Gateway (sepay/sepay-pg SDK + VietQR fallback); đã xác minh chuyển khoản thật thành công trên môi trường Live`  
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
- **FR-06.1:** Chuẩn hóa enum `DrinkSize` (`S`, `M`, `L`). Quy ước đã chốt: `drinks.price` là giá **Size S (`+0₫`)**, phụ thu mặc định **Size M (`+5.000₫`)** và **Size L (`+10.000₫`)** cấu hình qua `backend/config/menu.php` (`MENU_DEFAULT_SIZE_S`, `MENU_DEFAULT_SIZE_M`, `MENU_DEFAULT_SIZE_L`). Ngoài ra có Artisan command `php artisan menu:scale-prices {factor}` để scale đồng bộ mệnh giá menu/size/topping trong giao dịch khi thử nghiệm hoặc khôi phục giá.
- **FR-06.2:** Cho phép Admin cấu hình `size_options` (JSON) cho từng món (ví dụ Espresso nóng chỉ có `S/M`, hoặc đặt phụ thu riêng).
- **FR-06.3:** Khi tính tiền, backend **bắt buộc tự tính lại toàn bộ giá từ DB** qua `OrderPricingService` (không bao giờ tin giá gửi từ frontend), sau đó snapshot `size`, `size_surcharge`, `unit_price`, `toppings_snapshot`, `subtotal` vào `order_items`. Giữ mặc định cột `order_items.size = 'M'` để tương thích ngược với đơn hàng cũ.

### 2.2. Topping phụ thu
- **FR-06.4:** Admin quản lý danh mục Topping riêng (CRUD tên, giá, trạng thái còn hàng `is_available`, nhóm dị ứng `allergens` để đồng bộ với SPEC-01!).
- **FR-06.5:** Mỗi item trong giỏ hàng cho phép chọn tối đa `3` topping khác nhau.
- **FR-06.6:** Công thức tính giá một dòng `order_items`:
  $$\text{subtotal} = \left(\text{base\_price} + \text{size\_surcharge} + \sum \text{topping\_price}\right) \times \text{quantity}$$
- **FR-06.7:** Khi giá topping hoặc tên topping thay đổi về sau, lịch sử đơn cũ vẫn giữ nguyên nhờ `toppings_snapshot` (JSON) và bảng chi tiết.

### 2.3. Thanh toán Online (SePay) & Idempotency
- **FR-06.8:** Hỗ trợ 2 phương thức thanh toán khi checkout:
  - `cash` (Thanh toán tại quầy / Tiền mặt): đơn tạo ngay với `payment_status = 'unpaid'`, `status = 'pending'`. Khi Admin đánh dấu `done` hoặc bấm *"Đã thu tiền"*, chuyển `payment_status = 'paid'`.
  - `online_qr` (Thanh toán trực tuyến qua **SePay** với 2 chế độ tự động chọn theo cấu hình môi trường):
    - **`gateway` (ưu tiên, khi cấu hình `SEPAY_PG_MERCHANT_ID` & `SEPAY_PG_SECRET_KEY`):** dùng SDK chính thức `sepay/sepay-pg` (`SePayClient`, `CheckoutBuilder`) tạo form POST có chữ ký HMAC-SHA256 chuyển hướng sang `pay.sepay.vn` / `pay-sandbox.sepay.vn` với return URL `/track/{token}?payment=success|error|cancel`; nhận IPN `ORDER_PAID` tại `POST /api/payments/webhook/sepay` (xác thực header `X-Secret-Key` bằng `hash_equals()`) và hỗ trợ đối soát chủ động `POST /api/orders/track/{trackingToken}/verify-payment` qua `SePayClient::orders()->retrieve()`.
    - **`vietqr` / `demo` (dự phòng):** sinh ảnh VietQR (`https://qr.sepay.vn/img`) kèm Bank Webhook (`Authorization: Apikey`, `transferType === 'in'`), hoặc chế độ demo kèm nút giả lập Admin (`PAYMENT_SANDBOX_SIMULATE=true`).
    - Ở cả hai chế độ, đơn tạo với `payment_status = 'pending_payment'` và hạn **15 phút** (`expires_at`); backend đối chiếu khớp số tiền (`abs(received - amount) <= 0.01`), cập nhật trong `DB::transaction()` với `lockForUpdate()`, ghi thông báo & phát sự kiện WebSocket (`OrderCreated`, `OrderStatusUpdated`) lên KDS và màn hình theo dõi khách hàng.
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
| `provider` | `string(30)` | `cash`, `sepay` |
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
| POST | `/api/orders` | Public + Optional Auth | Bổ sung `payment_method`, `items[].size`, `items[].topping_ids[]`, header `Idempotency-Key`; trả thêm object `payment` (`mode: 'gateway'|'vietqr'|'demo'`, kèm `gateway_checkout` đã ký bằng `sepay/sepay-pg` hoặc ảnh VietQR) |
| POST | `/api/orders/track/{trackingToken}/verify-payment` | Public (20/phút) | Đối soát lại trạng thái đơn với API SePay PG (`SePayClient::orders()->retrieve()`) khi khách quay về với `?payment=success` |
| POST | `/api/payments/webhook/{provider}` | Public (`X-Secret-Key` / `Apikey`) | Nhận SePay PG IPN (`ORDER_PAID`) hoặc Bank Webhook (`transferType: in`), idempotent, cập nhật `payments` + `orders` |
| POST | `/api/admin/payments/{payment}/simulate-paid` | Admin (khi bật `PAYMENT_SANDBOX_SIMULATE=true`) | Giả lập IPN/webhook thành công kèm chữ ký thật khi demo trên Cổng Quản trị Local |
| PATCH | `/api/admin/orders/{order}/payment` | Admin | Đánh dấu đã thu tiền mặt (`cash` → `paid`) |

---

## 5. Thiết kế Giao diện (Frontend Vue 3)

- **`frontend/src/constants/drinkOptions.js`:** Thêm `SIZE_OPTIONS` (`S`, `M`, `L`) và `PAYMENT_METHOD_OPTIONS`.
- **`DrinkDetailModal.vue`:** Thêm bộ chọn Size (hiển thị phụ thu `(+5.000₫)`) + chọn Topping (tối đa 3), tự cập nhật tạm tính trực tiếp trên nút *"Thêm vào giỏ — XX.000₫"*.
- **`stores/cart.js`:** Cập nhật khóa phân biệt dòng giỏ hàng (`cartKey`) bao gồm `drink_id + size + sugar + ice + sorted(topping_ids) + note` để 2 ly cùng món khác size/topping không bị gộp nhầm.
- **`CheckoutView.vue`:**
  - Chọn phương thức thanh toán (*Thanh toán tại quầy* hoặc *Chuyển khoản QR*).
  - Nếu chọn QR: với chế độ `gateway`, hiển thị nút form POST đã ký **"Thanh toán ngay qua Cổng SePay"** chuyển hướng sang cổng thanh toán SePay; với chế độ `vietqr`, hiển thị ảnh VietQR + sao chép số tài khoản/nội dung chuyển khoản + đồng hồ đếm ngược 15:00 + tự động chuyển màn hình thành công khi nhận tín hiệu `paid` qua Echo/WebSocket.
- **`OrderTrackingView.vue`:** Tự động xử lý query `?payment=success|error|cancel` khi khách quay về từ cổng SePay (tự động gọi `ordersApi.verifyPayment(token)` khi redirect về với `success`), hiển thị banner trạng thái thanh toán và form POST thanh toán lại nếu đơn vẫn ở trạng thái `pending_payment`.
- **`AdminMenuView.vue`:** Thêm tab **"Quản lý Topping"** để Admin thêm/sửa/ẩn topping và cấu hình phụ thu Size cho từng món.

---

## 6. Kế hoạch Kiểm thử & Acceptance Criteria

- **Feature Tests:**
  - `ToppingManagementTest`: kiểm tra `ToppingSeeder` idempotent (8 topping kèm `AllergenTag`), public filter available và Admin CRUD topping.
  - `OrderPricingTest`: kiểm tra backend tự tính đúng `(base + size + toppings) * qty`, từ chối topping đã ẩn/xóa (422), từ chối chọn `> 3` topping (422), và `menu:scale-prices` scale đồng bộ giá đồ uống/size/topping.
  - `OrderIdempotencyTest`: gửi 2 request liên tiếp với cùng `Idempotency-Key` chỉ tạo đúng 1 order và trả cùng response; xung đột chủ sở hữu trả `409`.
  - `PaymentWebhookTest`: kiểm tra cả SePay PG SDK (`sepay/sepay-pg` checkout, IPN `X-Secret-Key`, `verify-payment`) lẫn VietQR (`Authorization: Apikey`, `transferType: in`), sai key trả `401`, số tiền lệch bị từ chối `422`, webhook gọi lần 2 vẫn idempotent không lỗi, Admin `simulate-paid`, `markCashPaid` và lọc đơn KDS.
  - `ExpireUnpaidOrdersTest`: command `orders:expire-unpaid` tự hủy đơn `pending_payment` quá 15 phút và không ảnh hưởng đơn `cash` hay đơn đã `paid`.
- **Kết quả kiểm thử & Acceptance Criteria (đã đạt):**
  - Cập nhật đồng bộ `doc/SPEC_smart-drink-recommendation-app.md` (xóa hoàn toàn task nợ `ORDER-01`).
  - Toàn bộ đơn hàng cũ trong DB không bị lỗi render khi `size = 'M'` và `toppings_snapshot = null`.
  - Full PHPUnit trên Docker image sạch: **165 tests / 1,717 assertions pass**; Laravel Pint `--test` pass; `site` & `admin-site` lint (`oxlint` + `eslint`) / Vite production build + `CLEAN_PUBLIC_BUNDLE` pass.
  - Nghiệm thu thực tế trên `https://drinks.hmmh.click` kết hợp `https://pay.sepay.vn`: chuyển khoản thật thành công và tài khoản đăng ký đã nhận được tiền.

---

## 7. Quyết định đã chốt & Kết quả nghiệm thu

1. **Quy ước giá Size:** Giữ `drinks.price` là **Size S (`+0₫`)**, mặc định **Size M (`+5.000₫`)**, **Size L (`+10.000₫`)** cấu hình qua `config/menu.php`; giữ mặc định cột `order_items.size = 'M'` để tương thích ngược dữ liệu đơn cũ.
2. **Cổng thanh toán Online:** Chọn **SePay** (thay cho VNPay do VNPay yêu cầu thủ tục doanh nghiệp phức tạp với tài khoản cá nhân), tích hợp SDK chính thức `sepay/sepay-pg` (Payment Gateway + IPN `X-Secret-Key` + Active Verify) kết hợp fallback VietQR/Bank Webhook (`Authorization: Apikey`), đã thử chuyển khoản thật nhận tiền thành công vào tài khoản đăng ký.
