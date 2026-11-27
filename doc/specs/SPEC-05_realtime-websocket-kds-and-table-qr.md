# SPEC-05: Real-time WebSocket (Laravel Reverb), Màn hình Pha chế (Barista KDS) & Đặt món qua QR tại bàn

> **Trạng thái:** `DRAFT — Chờ duyệt`  
> **Mức ưu tiên:** `P1 — Ăn điểm cao nhất khi Demo live trước hội đồng`  
> **Phụ thuộc:** Khuyến nghị triển khai sau [SPEC-04.5](SPEC-04.5_local-admin-surface-isolation.md) (cô lập cổng Quản trị & KDS chạy local); có thể kết hợp trực tiếp với [SPEC-06](SPEC-06_size-topping-and-online-payment.md)  
> **Giá trị khi bảo vệ đồ án:** Tại phòng bảo vệ, hội đồng có thể dùng điện thoại quét mã QR bàn thật → đặt món → đơn hàng lập tức nhảy sang màn hình Barista KDS kèm chuông báo trong `< 1 giây` (không cần F5/polling), và khi quầy bấm chuyển trạng thái thì điện thoại khách cập nhật tiến trình trực tiếp.

---

## 1. Hiện trạng & Hạn chế

- Thông báo đơn hàng (`NotificationCenter.vue`) hiện sử dụng HTTP **polling 10 giây/lần** (ghi chú ở mục 12.16 trong `AGENTS.md`), gây độ trễ nhận đơn và lãng phí request nền khi có nhiều khách mở web.
- Màn hình quản lý đơn hàng `AdminOrdersView.vue` hiện là bảng hành chính (phân trang), chưa tối ưu cho quầy pha chế (Barista) cần nhìn nhanh đơn mới theo cột trạng thái, số bàn, công thức đường/đá/ghi chú lớn và thời gian chờ.
- Chưa có khái niệm **Bàn (Table)** và luồng quét **QR Code tại bàn** để tự động gắn ngữ cảnh `dine_in` + số bàn cho cả khách vãng lai (Guest) lẫn khách đã đăng nhập.

---

## 2. Yêu cầu chức năng & Quy tắc nghiệp vụ

### 2.1. Hạ tầng Real-time WebSocket (Laravel Reverb)
- **FR-05.1:** Tích hợp **Laravel Reverb** (WebSocket server chính chủ Laravel 13) + `laravel-echo` & `pusher-js` ở Vue 3 frontend.
- **FR-05.2:** Chạy container riêng `reverb` trong `docker-compose.yml` và cấu hình Nginx proxy đường dẫn `/app` (WebSocket upgrade `Upgrade`/`Connection`) qua cùng tên miền `https://drinks.hmmh.click` (không cần mở cổng host mới, tương thích 100% với Cloudflare Tunnel).
- **FR-05.3:** Phân tách kênh phát sóng có xác thực bảo mật (kết hợp `APP_SURFACE` từ [SPEC-04.5](SPEC-04.5_local-admin-surface-isolation.md)):
  - `private-admin.orders`: chỉ xác thực qua `app-admin` (`APP_SURFACE=admin`, trên `http://127.0.0.1:8088` hoặc IP LAN nội bộ) cho `admin` (và `barista` nếu mở rộng role) — nhận sự kiện `OrderCreated`, `OrderStatusUpdated`, `OrderCancelled`. `app` public từ chối tuyệt đối kênh này (`403`).
  - `private-user.{userId}.orders`: xác thực qua `app` (`APP_SURFACE=public`) để chủ tài khoản nhận sự kiện cập nhật đơn hàng & thông báo mới tức thì.
  - `public/signed channel order.track.{orderCode}` (dùng token tracking ngẫu nhiên 32 ký tự trả về sau khi đặt đơn): cho phép **Guest** xem tiến trình đơn hàng real-time mà không cần đăng nhập và không lộ thông tin đơn người khác.
- **FR-05.4:** Giữ cơ chế **graceful fallback**: nếu WebSocket mất kết nối, frontend tự động kích hoạt lại polling nhẹ 15 giây và hiển thị trạng thái kết nối (*Live* / *Reconnecting*).

### 2.2. Màn hình Pha chế (Barista Kitchen Display System — KDS)
- **FR-05.5:** Tạo route riêng `/admin/kds` (bố cục toàn màn hình dạng Kanban 3 cột cho quầy pha chế):
  - **Cột 1 — Chờ xác nhận (`pending`):** hiện nổi bật, có đồng hồ đếm thời gian chờ live (đổi màu cảnh báo vàng nếu `> 5 phút`, đỏ nếu `> 10 phút`), nút 1-click **"Nhận đơn & Pha"**.
  - **Cột 2 — Đang pha chế (`confirmed`):** hiển thị rõ từng ly (Tên món, Size/Topping nếu có SPEC-06, Đường, Đá, Ghi chú in đậm, Số bàn / Mang đi), nút 1-click **"Hoàn tất món"**.
  - **Cột 3 — Vừa hoàn tất (`done` trong 30 phút gần nhất):** để nhân viên đối chiếu giao đúng bàn/khách.
- **FR-05.6:** Phát **âm thanh chuông nhẹ (Web Audio API / MP3 nội bộ)** khi có đơn `pending` mới nhảy vào KDS (có nút bật/tắt âm thanh trên góc phải).

### 2.3. Đặt món qua Mã QR tại bàn (Table QR Ordering)
- **FR-05.7:** Admin quản lý danh sách bàn tại `/admin/tables` (CRUD bàn: mã bàn `B01`, tên hiển thị `Bàn 01 - Tầng 1`, trạng thái `active/inactive`).
- **FR-05.8:** Mỗi bàn có mã QR sinh trực tiếp bằng thư viện client/server (`qrcode`) trỏ về `https://drinks.hmmh.click/?table=B01`, hỗ trợ tải ảnh PNG hoặc in nhanh phiếu QR (Print view).
- **FR-05.9:** Khi khách mở URL có `?table=B01`:
  - Frontend kiểm tra hợp lệ qua API, lưu `table_code` vào Pinia/sessionStorage và hiện banner gọn: *"📍 Bạn đang đặt món tại Bàn 01 - Tầng 1"*.
  - Tại `CheckoutView.vue`, tự động chọn sẵn `order_type = 'dine_in'` và gửi kèm `table_code`.
  - Khách vẫn có thể chủ động bấm *"Đổi sang Mang đi"* để gỡ bàn.

---

## 3. Thiết kế Cơ sở dữ liệu

### 3.1. Bảng mới: `dining_tables`
| Cột | Kiểu | Mô tả |
|---|---|---|
| `id` | `bigint PK` | |
| `code` | `string(20)`, unique | Mã bàn, ví dụ `B01`, `B02`, `T2-01` |
| `name` | `string(100)` | Tên hiển thị, ví dụ `Bàn 01 - Tầng 1` |
| `capacity` | `unsignedTinyInteger`, default `4` | Số chỗ ngồi |
| `is_active` | `boolean`, default `true` | Cho phép đặt bàn |
| `created_at`, `updated_at` | `timestamp` | |

### 3.2. Mở rộng bảng `orders`
Thêm migration `add_table_and_tracking_to_orders_table.php`:
- `dining_table_id` (`foreignId`, nullable, FK `dining_tables` `nullOnDelete`)
- `table_label` (`string(100)`, nullable): snapshot tên bàn lúc đặt (tránh mất lịch sử nếu bàn bị sửa/xóa)
- `tracking_token` (`string(64)`, nullable, unique): token bí mật để Guest theo dõi trạng thái đơn real-time.

---

## 4. Thiết kế Hạ tầng Docker & Nginx

### 4.1. Service `reverb` trong `docker-compose.yml`
- Dùng chung image PHP của service `app`, chạy lệnh:
  ```bash
  php artisan reverb:start --host=0.0.0.0 --port=8080
  ```
- Không publish cổng host; chỉ mở trong Docker internal network.
- Biến môi trường mới trong `.env.example`: `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`.

### 4.2. Nginx reverse proxy (`docker/frontend/` & `docker/nginx/`)
- Cả `site` (public qua `https://drinks.hmmh.click`) và `admin-site` (`127.0.0.1:8088` hoặc IP LAN nội bộ cho màn hình KDS) đều proxy `/app` và `/apps` sang `http://reverb:8080` với `proxy_http_version 1.1`, `Upgrade $http_upgrade`, `Connection "Upgrade"`, `proxy_read_timeout 60s`.
- Nhờ tách surface ở [SPEC-04.5](SPEC-04.5_local-admin-surface-isolation.md), các đường dẫn quản trị (`/admin/kds`, `/admin/tables`) và kênh `private-admin.orders` chỉ hoạt động trên `admin-site`, không lộ ra domain public.

---

## 5. Hợp đồng API & WebSocket Events

### 5.1. REST Endpoints mới
| Method | Route | Quyền | Chức năng |
|---|---|---|---|
| GET | `/api/tables/{code}` | Public | Xác thực bàn còn hoạt động khi khách quét QR |
| GET | `/api/orders/track/{trackingToken}` | Public (throttle 30/m) | Xem trạng thái đơn hàng real-time cho Guest |
| GET/POST | `/api/admin/tables` | Admin | Danh sách / Tạo bàn |
| PUT/DELETE | `/api/admin/tables/{table}` | Admin | Cập nhật / Xóa bàn |
| GET | `/api/admin/kds/orders` | Admin | Lấy toàn bộ đơn `pending`, `confirmed` và `done` trong 30 phút gần nhất (không phân trang nhỏ) |

### 5.2. Broadcast Events
- `App\Events\OrderCreated` → phát lên `private-admin.orders` (payload: `OrderResource` rút gọn).
- `App\Events\OrderStatusUpdated` → phát lên `private-admin.orders`, `private-user.{userId}.orders` (nếu có user), và `order.track.{trackingToken}`.
- Auth endpoint broadcast: `/api/broadcasting/auth` dùng middleware `auth:sanctum,active`.

---

## 6. Thiết kế Giao diện (Frontend Vue 3)

- **Service mới `frontend/src/services/echo.js`:** Khởi tạo Laravel Echo theo token Sanctum hiện tại, tự disconnect khi logout và reconnect khi login.
- **View mới `frontend/src/views/AdminKdsView.vue` (`/admin/kds`):** Bảng Kanban 3 cột cho quầy pha chế, badge trạng thái kết nối WebSocket (`● Live`), đồng hồ chờ real-time, nút bật/tắt âm thanh.
- **View mới `frontend/src/views/AdminTablesView.vue` (`/admin/tables`):** Quản lý bàn, hiển thị QR trực quan, nút tải QR PNG và nút *"In mã QR hàng loạt"*.
- **View mới `frontend/src/views/OrderTrackingView.vue` (`/track/:token`):** Trang theo dõi tiến trình đơn hàng live (Stepper: *Chờ xác nhận → Đang pha chế → Hoàn tất*) cho cả Guest sau khi checkout.
- **Cập nhật `NotificationCenter.vue`:** Nhận thông báo tức thì từ Echo thay vì chỉ chờ polling 10s.

---

## 7. Kế hoạch Kiểm thử & Acceptance Criteria

- **Backend Tests:**
  - `Event::fake()` kiểm tra `OrderController::store` dispatch `OrderCreated`; `updateStatus` và `cancel` dispatch `OrderStatusUpdated`.
  - `TableOrderTest`: test tạo bàn, xác thực QR bàn hợp lệ/inactive (404), đặt đơn gắn `dining_table_id` + snapshot `table_label`, tra cứu bằng `tracking_token` hợp lệ/sai token (404).
  - Kiểm tra kênh private `private-admin.orders` từ chối `customer` (403).
- **Acceptance Criteria:**
  - Demo live giữa 2 thiết bị (điện thoại quét QR + laptop mở `/admin/kds`): độ trễ cập nhật `< 1 giây`, không cần reload trang.
  - Docker `make up` khởi chạy container `reverb` healthy, không mở thêm cổng host.

---

## 8. Câu hỏi mở cần chốt trước khi lập trình

1. **Có cần thêm vai trò riêng `barista` không?** Hiện hệ thống có 2 role `customer` và `admin`. Có muốn thêm role `barista` (chỉ được vào `/admin/kds` và đổi trạng thái đơn, không xem doanh thu/quản lý user) hay dùng luôn `admin` cho gọn?
2. **In mã QR mẫu khi bảo vệ:** Bạn có muốn tạo sẵn seeder 10 bàn (`B01`–`B10`) để có thể in ngay 2–3 thẻ QR đặt lên bàn hội đồng lúc bảo vệ không?
