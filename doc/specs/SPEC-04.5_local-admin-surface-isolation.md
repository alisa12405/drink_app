# SPEC-04.5: Tách biệt Cổng Quản trị chạy Local trên Máy Host (Public Storefront vs. Local Admin Surface Isolation)

> **Trạng thái:** `DONE (2026-11-27)`  
> **Mức ưu tiên:** `P0 — Bảo mật kiến trúc (Triển khai trước SPEC-05)`  
> **Phụ thuộc:** Độc lập; khuyến nghị hoàn tất trước [SPEC-05](SPEC-05_realtime-websocket-kds-and-table-qr.md)  
> **Giá trị khi bảo vệ đồ án:** Áp dụng kiến trúc tách mặt phẳng công khai và mặt phẳng điều khiển (**Public Storefront vs. Local Control Plane**, theo nguyên lý *Defense-in-Depth* và *Zero Public Admin Attack Surface*). Loại bỏ hoàn toàn UI & API quản trị khỏi Internet (`https://drinks.hmmh.click`), chuyển toàn bộ nghiệp vụ quản trị sang cổng nội bộ trên máy host (`http://127.0.0.1:8088`), đồng thời vẫn giữ chế độ xem/demo AI an toàn (phi quản trị) cho tài khoản `admin` trên trang public.

---

## 1. Hiện trạng & Rủi ro Bảo mật

Hiện tại, toàn bộ giao diện khách hàng và quản trị viên đang được phục vụ chung trên một origin công khai (`https://drinks.hmmh.click` qua Cloudflare Tunnel → `site` → `webserver` → `app`). Rà soát codebase ghi nhận 3 điểm yếu bảo mật khi mở rộng sang KDS / thanh toán:

1. **Lộ toàn bộ UI & API quản trị ra Internet:**
   - Bundle JavaScript của container `site` đang đóng gói chung cả `AdminMenuView.vue`, `AdminOrdersView.vue`, `AdminReportsView.vue`, `AdminUsersView.vue` và toàn bộ wrapper `admin*Api` trong `frontend/src/services/api.js`.
   - Mọi endpoint `/api/admin/*` đều có thể chạm tới từ ngoài Internet, hiện chỉ phụ thuộc duy nhất vào một lớp kiểm tra middleware `role:admin`.
2. **Đặc quyền ngầm trên route khách hàng (`OrderController::authorizeOwner`):**
   - Trong `backend/app/Http/Controllers/Api/OrderController.php`, `authorizeOwner()` hiện cho phép `$order->user_id === $user->id || $user->isAdmin()`.
   - Điều này dẫn đến việc nếu tài khoản `admin` đăng nhập trên domain public, phiên đó vẫn có thể gọi `GET /api/orders/{order}` hoặc `PATCH /api/orders/{order}/cancel` đối với đơn hàng của khách hàng khác.
3. **Rò rỉ thông báo quản trị & xung đột phiên đăng nhập đa nơi:**
   - `NotificationController::index()` trả về cả `NewOrderNotification` (chứa thông tin đơn hàng mới của khách và `url: '/admin/orders'`) khi `admin` đăng nhập trên trang public.
   - `AuthController::login()` hiện gọi `$user->tokens()->delete()` để xóa sạch mọi token cũ: nếu `admin` đăng nhập trên domain public để demo AI thì sẽ làm mất phiên đang mở ở cổng quản trị tại quầy (và ngược lại).

### Lý do giữ đăng nhập `admin` ở chế độ bị tước quyền quản trị trên domain public

Trong quá trình rà soát giao diện public, tài khoản `admin` hiện có **3 tiện ích đọc/demo AI phục vụ thuyết trình** trên màn hình trang chủ (`HomeView.vue`), không mang rủi ro thay đổi dữ liệu quản trị:
- Bộ chọn `strategyOverride` (`M1`..`M5`) và badge metadata kỹ thuật (`strategy`, `experiment_variant`, `latency_ms`) trong `RecommendationBanner.vue`.
- Badge thông số kỹ thuật (`strategy`, `latency_ms`, `estimated_cost_usd`) trong `AiBaristaBox.vue`.
- Miễn giới hạn tốc độ (`Limit::none()`) trong `AppServiceProvider.php` cho `throttle:recommendations` để giảng viên/hội đồng thử liên tiếp các câu truy vấn AI Barista.

Vì vậy, thiết kế mới **vẫn cho phép tài khoản `admin` đăng nhập trên domain public**, nhưng **tước bỏ 100% quyền quản trị và quyền truy cập dữ liệu người dùng khác** ở mọi tầng (Nginx, Route, Controller, Frontend bundle).

---

## 2. Kiến trúc mục tiêu: Dual-Surface Docker Stack (Phương án A — Đã chốt)

Sử dụng **Dual-Surface Docker Stack** dùng chung 1 codebase (`backend/`, `frontend/`) và dùng chung hạ tầng dữ liệu nội bộ (`db`, `redis`, `queue`, shared volume `drink-app-storage`), nhưng tách thành **2 mặt phẳng thực thi độc lập**:

```mermaid
flowchart TD
    Internet["Internet (Khách hàng / Demo AI)"] -->|HTTPS| CF["Cloudflare Tunnel (cloudflared)"]
    CF --> SitePub["site (Nginx + Vue Public Bundle)"]
    SitePub -->|"Chặn 404 /admin & /api/admin/*"| Block404["HTTP 404"]
    SitePub -->|/api/*| WebPub["webserver (Nginx)"]
    WebPub -->|FastCGI| AppPub["app (PHP-FPM, APP_SURFACE=public)"]

    Host["Máy Host nội bộ (127.0.0.1:8088)"] -->|HTTP Local| SiteAdm["admin-site (Nginx + Vue Admin Bundle)"]
    SiteAdm -->|/api/*| WebAdm["webserver-admin (Nginx)"]
    WebAdm -->|FastCGI| AppAdm["app-admin (PHP-FPM, APP_SURFACE=admin)"]

    AppPub --> DB[("MySQL 8 (internal)")]
    AppAdm --> DB
    AppPub --> Redis[("Redis 7 (internal)")]
    AppAdm --> Redis
    AppPub --> Storage[("drink-app-storage (shared volume)")]
    AppAdm --> Storage
    Redis --> Queue["queue worker"]
    Queue --> DB
    Queue --> Storage
```

### Lý do chốt Phương án A thay vì chạy PHP/Node native trên máy host

- **Không phụ thuộc môi trường host:** Máy host hiện cài PHP 8.2 và chưa cài Node, trong khi stack chuẩn của dự án chạy PHP 8.3 (`phpredis`) và Node 22.
- **Đóng kín MySQL & Redis:** Cả `db` (`3306`) và `redis` (`6379`) tiếp tục không publish cổng ra ngoài máy host, tránh mở rộng bề mặt tấn công nội bộ.
- **Đồng bộ ảnh upload tức thì:** `app`, `app-admin` và `queue` mount chung Docker volume `drink-app-storage:/var/www/html/storage`; admin upload ảnh món trên cổng local thì `site` public stream được ngay qua `/api/drinks/{drink}/image`.
- **Sẵn sàng cho SPEC-05:** Khi thêm container `reverb` (WebSocket) ở bước tiếp theo, cả `site` và `admin-site` đều proxy nội bộ qua `drink-app-network` mà không gặp rào cản CORS/SSL giữa host và container.

---

## 3. Thiết kế Bảo mật 4 Lớp Độc lập (Defense-in-Depth)

### 3.1. Lớp 1 — Cô lập Mạng & Docker Compose

- **Giữ nguyên tên service public (`site`, `webserver`, `app`)** để tương thích 100% với cấu hình Cloudflare Tunnel hiện hữu (`http://site:80`) và các lệnh vận hành trong `Makefile` (`docker compose exec app ...`).
- **Không publish cổng host** cho `site`, `webserver`, `app`, `webserver-admin`, `app-admin`, `queue`, `db`, `redis`.
- **Duy nhất `admin-site` publish cổng có kiểm soát lên máy host:**
  ```yaml
  ports:
    - "${ADMIN_BIND_HOST:-127.0.0.1}:${ADMIN_PORT:-8088}:80"
  ```
  - Mặc định chỉ lắng nghe trên loopback `127.0.0.1:8088` (chỉ máy host truy cập được).
  - Khi cần mở màn hình KDS trên iPad/tablet trong mạng Wi-Fi nội bộ lúc demo [SPEC-05](SPEC-05_realtime-websocket-kds-and-table-qr.md), quản trị viên chỉ cần đổi `ADMIN_BIND_HOST` sang IP LAN của máy host trong `.env`.
- **Tránh xung đột khởi động (`SKIP_APP_BOOTSTRAP`):**
  - `app` (`APP_SURFACE=public`) đảm nhiệm chạy `migrate --force` khi khởi động container.
  - `app-admin` (`APP_SURFACE=admin`) đặt `SKIP_APP_BOOTSTRAP: "true"` (tương tự `queue`) và `depends_on` `webserver` (`service_healthy`) hoặc `db`/`redis` healthy để tránh 2 container chạy migration song song.

### 3.2. Lớp 2 — Cô lập ở tầng Nginx

1. **Public Frontend Nginx (`docker/frontend/default.public.conf` dùng cho `site`):**
   - Chặn cứng ngay tại biên trước khi request chạm PHP hay SPA fallback:
     ```nginx
     location ^~ /api/admin {
         return 404;
     }

     location ^~ /admin {
         return 404;
     }
     ```
   - `location ^~ /api/` proxy sang `http://webserver`.
2. **Admin Frontend Nginx (`docker/frontend/default.admin.conf` dùng cho `admin-site`):**
   - `location ^~ /api/` proxy sang `http://webserver-admin`.
   - Thêm header bảo mật chống index/rò rỉ referrer: `X-Robots-Tag "noindex, nofollow" always;`, `X-Frame-Options "SAMEORIGIN" always;`.
   - `location / { try_files $uri $uri/ /index.html; }` phục vụ SPA cổng quản trị.
3. **Nginx Backend (`docker/nginx/`):**
   - Tách hoặc tham số hóa `fastcgi_pass`: `webserver` trỏ tới `app:9000`, `webserver-admin` trỏ tới `app-admin:9000` (qua biến `NGINX_FPM_HOST` hoặc 2 file config riêng `app.conf` / `admin.conf`).

### 3.3. Lớp 3 — Cô lập ở tầng Backend Laravel (`APP_SURFACE` + Sanctum Abilities)

Thêm enum `App\Enums\AppSurface` (`public`, `admin`, `all`) và cấu hình `config('app.surface')` đọc từ `env('APP_SURFACE', 'all')` trong `backend/config/app.php` (giữ `all` làm mặc định ở môi trường CLI/PHPUnit để bảo toàn khả năng chạy test tổng hợp, trong khi Docker Compose ép rõ `APP_SURFACE=public` cho `app` và `APP_SURFACE=admin` cho `app-admin`).

#### A. Phân tách Route trong `backend/routes/api.php`

| Nhóm Route | `APP_SURFACE=public` | `APP_SURFACE=admin` | `APP_SURFACE=all` (Test/Dev) |
|---|---|---|---|
| `POST /api/auth/register` | Có | **Không (404)** | Có |
| `POST /api/auth/login` (`throttle:10,1`) | Có | Có | Có |
| `POST /api/auth/logout`, `GET /api/auth/me` | Có | Có | Có |
| `GET /api/drinks`, `GET /api/drinks/{drink}`, `GET /api/drinks/{drink}/related`, `GET /api/recommendation-context` | Có | **Không (404)** | Có |
| `GET /api/drinks/{drink}/image` | Có | Có *(preview ảnh trong AdminMenuView)* | Có |
| `POST /api/orders`, `GET /api/orders/history`, `GET /api/orders/{order}`, `PATCH /api/orders/{order}/cancel` | Có | **Không (404)** | Có |
| `GET /api/preferences`, `PUT /api/preferences`, `GET/POST /api/ratings` | Có | **Không (404)** | Có |
| `GET /api/recommendations`, `POST /api/recommendations/ask`, `POST /api/recommendations/{recommendationLog}/events` | Có | **Không (404)** | Có |
| `GET /api/notifications`, `PATCH /api/notifications/*` | Có *(đã lọc bỏ `NewOrderNotification`)* | Có | Có |
| Toàn bộ nhóm `/api/admin/*` (`users`, `drinks`, `orders`, `reports`, và `tables`/`kds` ở SPEC-05) | **Không đăng ký (404)** | Có | Có |

#### B. Chính sách Tài khoản, Token & Hạ quyền trên Surface Public

| Quy tắc | `APP_SURFACE=public` | `APP_SURFACE=admin` |
|---|---|---|
| **Vai trò được đăng nhập** | `customer` và `admin` | Chỉ `admin` (`customer` trả `422` cùng thông báo chung *"Email hoặc mật khẩu không đúng."*) |
| **Tên & Ability của Sanctum Token** | Token name `auth:public`, abilities `['surface:public']` | Token name `auth:admin`, abilities `['surface:admin']` |
| **Thu hồi token khi Login/Logout** | Chỉ xóa token có `name = 'auth:public'` của user đó → không đá phiên đang mở ở cổng admin local | Chỉ xóa token có `name = 'auth:admin'` của user đó → không đá phiên ở trang public |
| **Thu hồi token khi Admin khóa/đổi role** (`AdminUserController::update`) | Thu hồi **toàn bộ** token ở cả 2 surface | Thu hồi **toàn bộ** token ở cả 2 surface |
| **Middleware mới `surface.token` (`EnsureTokenMatchesSurface`)** | Yêu cầu token có ability `surface:public`; token `surface:admin` dùng sang public trả **`403`** | Yêu cầu token có ability `surface:admin`; token `surface:public` dùng sang admin trả **`403`** |
| **Giới hạn quyền `admin` trên Public** | Chỉ giữ tiện ích demo AI: `strategyOverride` (`M1..M5`), xem debug/cost badge và miễn `throttle:recommendations`. **Chặn toàn bộ `/api/admin/*` (404)** | Đầy đủ quyền quản trị theo middleware `role:admin` |
| **`OrderController::authorizeOwner()`** | Bắt buộc `$order->user_id === $user->id` (tài khoản `admin` trên `public` cũng bị trả **`403`** nếu gọi `/api/orders/{id}` hoặc `/cancel` của đơn người khác) | Không mở route `/api/orders/{id}`; dùng `/api/admin/orders/{id}` |
| **`NotificationController` (`index`, `markAsRead`, `markAllAsRead`)** | Loại bỏ mọi notification có `type === NewOrderNotification::class` (và không tính vào `unread_count`), tránh lộ thông tin đơn khách mới và link `/admin/orders` | Trả về đầy đủ thông báo vận hành |

### 3.4. Lớp 4 — Cô lập Frontend Build (`VITE_APP_SURFACE=public|admin`)

Giữ chung 1 codebase `frontend/` để tái sử dụng toàn bộ UI kit (`BaseButton`, `BaseCard`, `FormField`, `NotificationCenter`, `DrinkDetailModal`), Pinia stores và design tokens (`theme.css`), nhưng build thành **2 image/dist hoàn toàn tách biệt** qua `ARG VITE_APP_SURFACE=public|admin` trong `docker/frontend/Dockerfile`:

1. **Tách Router & Alias khi Build (`frontend/vite.config.js`):**
   - Tách `frontend/src/router/index.js` thành `frontend/src/router/public.js` và `frontend/src/router/admin.js`.
   - `vite.config.js` ánh xạ alias `@app-router` dựa trên `process.env.VITE_APP_SURFACE`:
     - Khi `VITE_APP_SURFACE=public`: Vite **chỉ** đóng gói `router/public.js` → không import `AdminMenuView`, `AdminOrdersView`, `AdminReportsView`, `AdminUsersView`, giúp **bundle JS tải về từ `https://drinks.hmmh.click` sạch 100% code và URL quản trị**.
     - Khi `VITE_APP_SURFACE=admin`: Vite đóng gói `router/admin.js` cùng toàn bộ màn hình quản trị.
2. **Giao diện Public (`site` — `https://drinks.hmmh.click`):**
   - Routes gồm: `/`, `/login`, `/register`, `/preferences`, `/orders`, `/checkout` (và fallback route lạ về `/`).
   - `AppNavbar.vue`: bỏ hoàn toàn nút *"Quản trị"* và 4 mục admin khỏi thanh điều hướng và drawer; nếu tài khoản đang đăng nhập có `role === 'admin'`, chỉ hiển thị nhãn phụ *"Quản trị viên · Chế độ xem & Demo AI"*.
   - `RecommendationBanner.vue` và `AiBaristaBox.vue`: giữ nguyên bộ chọn chiến lược Demo (`M1..M5`) và badge kỹ thuật khi `auth.user?.role === 'admin'`.
3. **Giao diện Admin Local (`admin-site` — `http://127.0.0.1:8088`):**
   - Routes gồm: `/login` (`AdminLoginView.vue`), `/admin/orders`, `/admin/menu`, `/admin/reports`, `/admin/users` (mặc định `/` redirect sang `/admin/orders` nếu đã đăng nhập hoặc `/login` nếu chưa).
   - `AdminLoginView.vue`: form đăng nhập riêng cho quản trị viên (không có link Đăng ký / Menu mua hàng, hiển thị rõ badge *"Smart Drink — Cổng Quản trị Local"*).
   - `AdminNavbar.vue` (hoặc layout navbar riêng cho Admin): gồm logo + tab điều hướng nhanh (`Đơn hàng`, `Menu`, `Báo cáo`, `Tài khoản` — sẵn chỗ cho `Barista KDS` và `Bàn QR` ở SPEC-05) + `NotificationCenter` + nút Đăng xuất.
   - `frontend/src/services/api.js`: chuẩn hóa base path và tách gọn điều hướng khi nhận `401` (trên cả 2 surface đều chuyển về `/login` tương ứng của surface đó).

---

## 4. Tương thích & Lợi ích trực tiếp cho SPEC-05 (WebSocket & KDS)

Kiến trúc trong SPEC-04.5 dọn đường trực tiếp cho [SPEC-05](SPEC-05_realtime-websocket-kds-and-table-qr.md):

1. **Kênh WebSocket phân lập theo Surface (`routes/channels.php`):**
   - Khi chạy Laravel Reverb (`reverb:8080` nội bộ trong `drink-app-network`), cả `site` và `admin-site` đều proxy đường dẫn `/app` về `reverb:8080`.
   - Tuy nhiên, endpoint `/api/broadcasting/auth` đi qua backend riêng của từng surface:
     - `app` (`APP_SURFACE=public`): **từ chối tuyệt đối (`403`)** việc subscribe kênh `private-admin.orders`; chỉ cấp quyền `private-user.{userId}.orders` và kênh tracking của guest.
     - `app-admin` (`APP_SURFACE=admin`): cho phép xác thực kênh `private-admin.orders` để màn hình `/admin/kds` và `NotificationCenter` tại quầy nhận đơn mới `< 1 giây`.
2. **Vận hành Quầy Pha chế (Barista KDS) an toàn:**
   - Mặc định quầy dùng máy chủ local tại `http://127.0.0.1:8088/admin/kds`.
   - Nếu quán/phòng bảo vệ cần mở KDS trên tablet riêng qua Wi-Fi nội bộ, chỉ cần cấu hình `ADMIN_BIND_HOST=<IP-LAN>` mà không hề đưa trang KDS ra Internet.

---

## 5. Danh mục thay đổi Cấu hình & Tập tin dự kiến

| Nhóm | Tập tin tạo mới / chỉnh sửa | Nội dung chính |
|---|---|---|
| **Docker & Env** | `docker-compose.yml`, `.env.example` | Thêm `app-admin`, `webserver-admin`, `admin-site`; cấu hình `APP_SURFACE`, `ADMIN_BIND_HOST`, `ADMIN_PORT` |
| **Nginx & Frontend Docker** | `docker/frontend/Dockerfile`, `docker/frontend/default.public.conf`, `docker/frontend/default.admin.conf`, `docker/nginx/Dockerfile`, `docker/nginx/conf.d/` | Chặn `/admin` & `/api/admin*` trả 404 trên `site`; build arg `VITE_APP_SURFACE`; route FastCGI `webserver-admin` → `app-admin:9000` |
| **Backend Core** | `backend/app/Enums/AppSurface.php`, `backend/config/app.php`, `backend/bootstrap/app.php`, `backend/app/Http/Middleware/EnsureTokenMatchesSurface.php` | Enum surface, middleware `surface.token` đối chiếu Sanctum token ability |
| **Backend API & Auth** | `backend/routes/api.php`, `backend/app/Http/Controllers/Api/AuthController.php`, `OrderController.php`, `NotificationController.php` | Chia nhóm route theo `AppSurface`; token ability `surface:public` / `surface:admin`; hạ quyền `admin` trên `public` |
| **Frontend Build & Router** | `frontend/vite.config.js`, `frontend/package.json`, `frontend/src/main.js`, `frontend/src/router/public.js`, `frontend/src/router/admin.js` | Alias `@app-router` theo `VITE_APP_SURFACE` để tách bundle hoàn toàn |
| **Frontend Views & Nav** | `frontend/src/components/layout/AppNavbar.vue`, `frontend/src/components/layout/AdminNavbar.vue`, `frontend/src/views/AdminLoginView.vue` | Loại bỏ điều hướng admin khỏi public; cổng login + navbar riêng cho Admin local |
| **Tests & Docs** | `backend/tests/Feature/SurfaceIsolationTest.php`, `AGENTS.md`, `DEPLOY.md`, `doc/UI_DESIGN_TEMPLATE.md` | Test ma trận cô lập surface; cập nhật hướng dẫn vận hành 2 URL |

---

## 6. Kế hoạch Kiểm thử & Acceptance Criteria

### 6.1. Automated Tests (Backend PHPUnit)
- Tạo `backend/tests/Feature/SurfaceIsolationTest.php` giả lập chuyển đổi `config(['app.surface' => 'public'])` và `config(['app.surface' => 'admin'])` (kèm re-register/load routes theo surface nếu cần hoặc unit/feature check theo route registration & middleware):
  - **Mode `public`:**
    - Đăng nhập `customer` & `admin` đều thành công, nhận token có ability `surface:public`.
    - `admin` gọi `GET /api/recommendations` vẫn dùng được `strategyOverride` và không bị giới hạn 5 req/phút.
    - Gọi `GET /api/admin/drinks`, `GET /api/admin/orders`, `GET /api/admin/users`, `GET /api/admin/reports/best-selling-drinks` trả `404`.
    - Dùng token `surface:admin` gọi route `public` bị chặn `403`.
    - Tài khoản `admin` trên `public` gọi `GET /api/orders/{don_cua_khach}` hoặc `PATCH /api/orders/{don_cua_khach}/cancel` bị trả `403` (nhưng vẫn xem/hủy được đơn do chính mình tự đặt).
    - `GET /api/notifications` trên `public` không trả về `NewOrderNotification`.
  - **Mode `admin`:**
    - Tài khoản `customer` đăng nhập trả `422` (cùng thông báo lỗi chung); `admin` đăng nhập thành công, nhận token `surface:admin` và không xóa mất token `auth:public` trước đó.
    - Dùng token `surface:public` gọi `/api/admin/orders` bị chặn `403`.
    - Route khách hàng (`/api/orders`, `/api/recommendations`, `/api/auth/register`) trả `404`.

### 6.2. Build & Bundle Verification
- `docker compose build site admin-site` pass `eslint` / `oxlint` và `vite build`.
- Kiểm tra output tĩnh trong `dist/` của image `site`: **không chứa** tên component/chunk `AdminMenuView`, `AdminOrdersView`, `AdminReportsView`, `AdminUsersView` và không chứa đường dẫn `/api/admin/`.

### 6.3. Docker & Live Acceptance Criteria
- `docker compose ps`: toàn bộ service healthy; `docker port` xác nhận chỉ duy nhất `admin-site` mở cổng `127.0.0.1:8088` trên máy host.
- Truy cập ngoài Internet (`https://drinks.hmmh.click/admin/menu`, `https://drinks.hmmh.click/api/admin/drinks`) trả `404` ở cả tầng Nginx lẫn Laravel.
- Đăng nhập `admin` trên `https://drinks.hmmh.click`: xem được menu, đặt thử món như khách, thử chuyển đổi chiến lược `M1..M5` và xem latency/cost AI Barista bình thường; không thấy bất kỳ nút hay dữ liệu quản trị nào.
- Truy cập `http://127.0.0.1:8088`: đăng nhập `admin`, tạo/upload ảnh món mới và đổi trạng thái đơn hàng → trang public `https://drinks.hmmh.click` hiển thị ảnh/món mới ngay lập tức; hai phiên đăng nhập cùng lúc không đá nhau.

---

## 7. Quyết định đã chốt (2026-11-27)

1. **Mô hình chạy local:** Chọn **Phương án A — Dual-Surface Docker Stack** (`admin-site` + `webserver-admin` + `app-admin`), giữ DB/Redis đóng kín trong mạng Docker và dùng chung volume `drink-app-storage`.
2. **Cổng & phạm vi mạng:** Mặc định `127.0.0.1:8088`, cấu hình động qua `ADMIN_BIND_HOST` và `ADMIN_PORT` trong `.env`.
3. **Chính sách tài khoản `admin` trên domain public:** Cho phép đăng nhập để dùng chế độ xem & demo AI (`M1..M5`, debug/cost badge, miễn rate-limit gợi ý), nhưng **tước bỏ 100% quyền quản trị và quyền truy cập đơn/thông báo của khách hàng khác** ở cả Nginx, API route, middleware token và controller.
4. **Cấu trúc Frontend:** Giữ chung thư mục `frontend/`, tách 2 router (`public` vs `admin`) qua `VITE_APP_SURFACE` để build ra 2 bundle độc lập sạch 100% code admin trên trang public.

---

## 8. Kết quả triển khai & Kiểm chứng thực tế (2026-11-27)

- **Kiến trúc đã triển khai:** Dual-Surface Docker Stack gồm 10 container (`app`, `app-admin`, `webserver`, `webserver-admin`, `site`, `admin-site`, `queue`, `cloudflared`, `db`, `redis`). Chỉ duy nhất `admin-site` mở cổng `127.0.0.1:8088->80/tcp`; MySQL và Redis giữ kín trong mạng nội bộ `drink-app-network`.
- **Automated Tests & Code Style (Docker PHP 8.3, SQLite in-memory):**
  - Full PHPUnit suite: **145 tests, 1,461 assertions — OK (1.989s)** (gồm `SurfaceIsolationTest` kiểm chứng đủ 5 nhóm kịch bản `public` vs `admin`, cross-surface token `403`, hạ quyền `OrderController` và lọc `NewOrderNotification` trên `public`, thu hồi token 2 surface khi hạ role).
  - Laravel Pint `--test`: **11/11 file PHP thay đổi — PASS**.
  - Frontend build & lint (`docker compose build site admin-site`): `oxlint` (0 warnings/errors trên 45 file) + `eslint` + `vite build` **PASS** cả 2 surface.
- **Route Table & Bundle Leak Audit:**
  - `APP_SURFACE=public php artisan route:list --path=api`: 23 routes, **0 route `/api/admin/*`**.
  - `APP_SURFACE=admin php artisan route:list --path=api`: 22 routes (`api/admin/*`, `api/auth/login|logout|me`, `api/drinks/{drink}/image`, `api/notifications*`), **0 route đặt hàng/gợi ý/đăng ký**.
  - Quét `dist/assets/` trong image `drink-app-site`: **CLEAN_PUBLIC_BUNDLE** (0 kết quả chứa `AdminMenuView`, `AdminOrdersView`, `AdminReportsView`, `AdminUsersView`, `/api/admin`).
- **Live Smoke Test (trên `https://drinks.hmmh.click` & `http://127.0.0.1:8088`):**
  - Public: `GET /admin/menu` → `404`, `GET /api/admin/drinks` → `404`, `GET /api/drinks` → `200` (50 món).
  - Local Admin: `GET /healthz` → `200`, `GET /` → `200`, `GET /api/drinks` → `404`, `GET /api/recommendations` → `404`.
  - Dual-session & cross-surface: đăng nhập tài khoản admin vận hành đồng thời ở cả 2 surface đều `200`, không đá phiên nhau; token `public` gọi sang admin local nhận `403` và ngược lại; demo AI `strategy_override=popular` trên public trả `200` (`admin_override`); dữ liệu MySQL giữ nguyên toàn vẹn.
