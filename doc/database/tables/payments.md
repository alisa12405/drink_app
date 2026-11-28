# Bảng `payments`

## Mục đích

Lưu thông tin giao dịch thanh toán gắn với từng đơn hàng (tiền mặt tại quầy, **Cổng thanh toán SePay PG** qua SDK `sepay/sepay-pg` hoặc chuyển khoản **VietQR SePay**), phục vụ đối soát IPN/webhook (`X-Secret-Key` / `Authorization: Apikey`), đối soát chủ động khi redirect về (`/api/orders/track/{trackingToken}/verify-payment`), hết hạn tự động 15 phút và nút giả lập Admin Sandbox (SPEC-06).

## Cấu trúc bảng

| Cột | Kiểu | Null | Default | Ràng buộc | Mô tả |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK | Khoá chính |
| `order_id` | BIGINT UNSIGNED | NO | | FK → `orders.id` (`cascadeOnDelete`) | Đơn hàng tương ứng |
| `provider` | VARCHAR(30) | NO | | | `cash` hoặc `sepay` |
| `transaction_code` | VARCHAR(100) | NO | | UNIQUE | Mã giao dịch / nội dung chuyển khoản (VD: `SD42A9F1C2`) |
| `provider_ref` | VARCHAR(100) | YES | NULL | | ID giao dịch hoặc `referenceCode` ngân hàng từ SePay |
| `amount` | DECIMAL(10,2) | NO | | | Số tiền thanh toán (VNĐ) |
| `status` | VARCHAR(30) | NO | | INDEX (`status`, `expires_at`) | `PaymentStatus`: `unpaid`, `pending_payment`, `paid`, `failed`, `expired`, `refunded` |
| `checkout_url` | TEXT | YES | NULL | | Endpoint checkout SePay PG (`https://pay-sandbox.sepay.vn/v1/checkout/init` khi dùng `gateway`) hoặc URL ảnh VietQR (`vietqr`) |
| `raw_webhook_payload` | JSON | YES | NULL | | Log webhook SePay đã lọc an toàn để đối soát |
| `expires_at` | TIMESTAMP | YES | NULL | | Hạn thanh toán online (15 phút) |
| `paid_at` | TIMESTAMP | YES | NULL | | Thời điểm ghi nhận thanh toán thành công |
| `created_at` | TIMESTAMP | YES | NULL | | |
| `updated_at` | TIMESTAMP | YES | NULL | | |

## Quy tắc xử lý an toàn

- Ở chế độ **Cổng thanh toán SePay PG** (`mode = 'gateway'` khi có `SEPAY_PG_MERCHANT_ID` và `SEPAY_PG_SECRET_KEY`): `PaymentResource` sinh `gateway_checkout` (`action_url` + `fields` có chữ ký `signature` HMAC-SHA256 từ `sepay/sepay-pg`); IPN `ORDER_PAID` tại `POST /api/payments/webhook/sepay` bắt buộc xác thực header `X-Secret-Key` bằng `hash_equals()`; endpoint `POST /api/orders/track/{trackingToken}/verify-payment` hỗ trợ đối soát lại qua `SePayClient::orders()->retrieve()`.
- Ở chế độ **VietQR ngân hàng** (`mode = 'vietqr'`): webhook `POST /api/payments/webhook/sepay` bắt buộc xác thực header `Authorization: Apikey <SEPAY_WEBHOOK_API_KEY>` bằng `hash_equals()`, chỉ xử lý giao dịch tiền vào (`transferType === 'in'`) và bỏ qua chuyển khoản cá nhân không chứa mã đơn.
- Khớp số tiền `abs(receivedAmount - amount) <= 0.01` và khoá dòng `lockForUpdate()` trong `DB::transaction()`.
- Không trả `raw_webhook_payload`, `SEPAY_PG_SECRET_KEY` hay `SEPAY_WEBHOOK_API_KEY` qua API (`PaymentResource`).
