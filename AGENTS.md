# Smart Drink — Project Guide & Task Tracker for Coding Agents

> Cập nhật theo lần rà soát repository ngày **2026-11-28**, branch `v2`.
> Dự án chạy thực tế theo kiến trúc **Dual-Surface Docker Stack** (12 container, gồm `reverb` WebSocket và `scheduler` `schedule:work`): trang khách hàng public tại [https://drinks.hmmh.click](https://drinks.hmmh.click) (`APP_SURFACE=public`), còn Cổng Quản trị chạy cục bộ trên máy host tại `http://127.0.0.1:8088` (`APP_SURFACE=admin`) với tài khoản quản trị được khởi tạo cục bộ (không lưu mật khẩu thật trong repository; xem `DEPLOY.md`).
> Đây là điểm bắt đầu dành cho mọi coding agent. Đọc file này trước khi sửa code, sau đó đọc tài liệu và file nguồn liên quan trực tiếp đến task.

## 1. Mục tiêu và cách dùng tài liệu

Dự án là web app đặt đồ uống có cá nhân hoá theo sở thích và ngữ cảnh. Ba nhóm sử dụng:

- `guest`: xem menu/context chung, quản lý giỏ và đặt món bằng tên; không có top 5 cá nhân hóa, lịch sử hoặc rating.
- `customer`: đăng ký/đăng nhập, khai báo sở thích, xem menu, nhận gợi ý, đặt/hủy đơn, xem lịch sử và đánh giá món.
- `admin`: quản lý tài khoản, menu và trạng thái đơn, đồng thời xem báo cáo.

Thứ tự ưu tiên khi các nguồn không đồng nhất:

1. Yêu cầu mới nhất của người dùng.
2. `doc/SPEC_smart-drink-recommendation-app.md` cho phạm vi và quy tắc nghiệp vụ.
3. Migration, route và code đang chạy cho trạng thái hiện thực thực tế.
4. `design-system/smart-drink/MASTER.md` (`+ pages/*.md`), `doc/UI_DESIGN_TEMPLATE.md`, `doc/database/*.md`, README cho giải thích thiết kế.

Không xem tài liệu cũ là bằng chứng một tính năng đã chạy. Một task chỉ được đánh dấu `[x]` khi code, migration/API/UI liên quan đã hoàn tất và kiểm thử phù hợp đã pass.

## 2. Quy trình bắt buộc cho agent

Trước khi coding:

- Đọc `git status --short`; không ghi đè thay đổi chưa commit của người khác.
- Đọc task trong mục 11, các acceptance criteria, route/controller/service/model/test liên quan.
- Nếu sửa backend, đọc thêm `backend/AGENTS.md`. File này hiện yêu cầu PHP, Composer và Laravel Boost trước khi thay đổi application code.
- Nếu sửa schema, đối chiếu cả migration thực tế lẫn `doc/database/DATABASE_SCHEMA.md` và `doc/database/tables/*.md`.
- Nếu thay đổi UI lớn, đọc trước `design-system/smart-drink/MASTER.md` (+ `design-system/smart-drink/pages/*.md` tương ứng) và cập nhật cùng `doc/UI_DESIGN_TEMPLATE.md` trong lượt làm việc đó.
- Không đọc/ghi lại giá trị thật từ `.env`; chỉ tài liệu hoá tên biến từ `.env.example`.

Trong khi coding:

- Backend: Form Request chịu trách nhiệm validation, Controller điều phối HTTP, Service chứa nghiệp vụ/tích hợp ngoài, Resource định hình JSON, Job xử lý embedding bất đồng bộ.
- Frontend: mọi HTTP call đi qua `frontend/src/services/api.js`; auth/cart dùng Pinia; enum/value dùng chung đặt ở `frontend/src/constants/drinkOptions.js`.
- Giữ API dùng `snake_case` và giá trị enum đang có. Không tự đổi schema/endpoint/stack nếu chưa có yêu cầu.
- Gọi OpenAI/Weather phải có timeout, `try/catch`, log an toàn và fallback; không làm request gợi ý thất bại hoàn toàn chỉ vì dịch vụ ngoài lỗi.
- Không gọi LLM cho toàn menu: pre-filter → cosine similarity → top ứng viên → LLM re-rank.
- Với tác vụ queue, bảo đảm có worker chạy; việc `dispatch()` thành công không có nghĩa job đã được xử lý.

Khi hoàn tất task:

- Chạy test nhỏ nhất bao phủ thay đổi, sau đó suite liên quan; frontend chạy lint và production build.
- Cập nhật checkbox trong mục 11 và dòng “Bằng chứng” của task. Không đánh dấu hoàn tất nếu test chưa chạy được; ghi `BLOCKED` và lý do.
- Cập nhật mục 12 nếu phát hiện thêm lệch giữa SPEC, docs và code.
- Ghi ngắn gọn file đã đổi, test đã chạy và rủi ro còn lại trong handoff/commit.

## 3. Bản đồ repository

```text
drink_app/
├── AGENTS.md                         # File hiện tại: bản đồ + task tracker
├── DEPLOY.md                         # Triển khai từ bản clone GitHub
├── doc/                              # SPEC, UI, Docker/Cloudflare, backend/frontend và schema docs
├── Makefile                          # up/down/build/restart/logs/shell/ps
├── docker-compose.yml                # Production: PHP/Nginx/Vue/MySQL/Redis/queue/cloudflared
├── docker/                           # Dockerfile, entrypoint, Nginx, MySQL
├── backend/                          # Laravel API
│   ├── AGENTS.md                     # Hướng dẫn riêng của backend
│   ├── app/
│   │   ├── Enums/                    # Enum nghiệp vụ
│   │   ├── Http/Controllers/Api/     # Auth, menu, order, rating, reports, recommendation
│   │   ├── Http/Requests/            # Validation theo module
│   │   ├── Http/Resources/           # JSON resources
│   │   ├── Jobs/                     # Job embedding đồ uống và hồ sơ người dùng
│   │   ├── Models/                   # 7 Eloquent models
│   │   └── Services/                 # Profile, embedding, weather, recommendation và LLM rerank
│   ├── database/                     # 12 migrations, factories, seeders
│   ├── routes/api.php                # Nguồn route API thực tế
│   └── tests/                        # PHPUnit feature tests
├── frontend/                         # Vue SPA đang dùng
│   ├── src/views/                    # 10 view đang có route
│   ├── src/components/               # layout/menu/ui components
│   ├── src/stores/                   # Pinia auth/cart/menu
│   ├── src/services/api.js           # Axios client và toàn bộ API wrappers
│   └── src/assets/                   # Tailwind entry, fonts, design tokens
├── database/                         # SQL dump và các bảng tính dữ liệu menu
└── template_frontend/                # React/Figma reference, không phải app production
```

Scaffold Vue mặc định (`AboutView`, Hello/Welcome, icons mẫu và counter store) đã được xóa khỏi source production.

`template_frontend/` và `template_frontend.zip` chỉ là nguồn tham khảo hình ảnh/layout React + shadcn; không import trực tiếp vào Vue và không sửa trừ khi task yêu cầu cập nhật template.

## 4. Stack thực tế

| Layer | Công nghệ đang khai báo |
|---|---|
| Backend | PHP `^8.3`, Laravel `^13.40`, Sanctum `^4.3`, PHPUnit `^12.5` |
| Frontend | Vue `^3.5`, Vue Router `^5.2`, Pinia `^4.0`, Axios `^1.19` |
| UI | Tailwind CSS `^4.3`, `lucide-vue-next`; Inter + Poppins qua Google Fonts |
| Database | MySQL 8 trong Docker; SQLite là default của `backend/.env.example`/test skeleton |
| Cache/queue | Redis 7 theo Docker; Laravel config vẫn có database fallback |
| Web | Nginx 1.27 Alpine → PHP-FPM |
| Runtime | Docker image PHP 8.3, Node 22 build stage, Nginx 1.27 runtime |

Stack đã chốt Laravel 13/PHP 8.3; SPEC, Dockerfile và tài liệu triển khai phải giữ đồng bộ với `backend/composer.json`.

## 5. Kiến trúc và luồng dữ liệu

```text
Vue View/Component
      │
      ▼
Pinia store / services/api.js (Axios + Bearer token)
      │  JSON /api/*
      ▼
routes/api.php → Sanctum/role middleware
      │
      ▼
Form Request → API Controller → Service/Job → Eloquent Model
                                      │              │
                                      │              └── MySQL
                                      ├── Redis cache/queue
                                      ├── Weather API       [có cache + fallback]
                                      └── OpenAI API        [embedding + structured rerank]
```

### 5.1 Entry points

- Browser SPA: `frontend/src/main.js` → Pinia + `@app-router` (`public.js` khi `VITE_APP_SURFACE=public`, `admin.js` khi `VITE_APP_SURFACE=admin`) → `frontend/src/App.vue` → `RouterView`.
- Frontend routing/guards: `frontend/src/router/public.js` (trang khách public, không chứa code/route admin) và `frontend/src/router/admin.js` (Cổng Quản trị Local tại `127.0.0.1:8088`).
- HTTP client: `frontend/src/services/api.js` (public/customer) và `frontend/src/services/adminApi.js` (admin-only); token lấy từ `localStorage.auth_token`.
- Laravel HTTP: `backend/public/index.php` → `backend/bootstrap/app.php` → `backend/routes/api.php` (lọc route theo `AppSurface`: `public`, `admin`, `all`).
- Middleware alias: `active` → `EnsureUserIsActive`, `role` → `EnsureUserHasRole`, `surface` → `EnsureSurfaceAllowsRoute`, `surface.token` → `EnsureTokenMatchesSurface`; admin routes dùng `surface:admin,auth:sanctum,active,surface.token,role:admin`.

### 5.2 Module ownership

| Module | Backend | Frontend | Trạng thái ngắn |
|---|---|---|---|
| Auth | `AuthController`, Auth Requests, `UserResource` | `auth.js`, Login/Register | Hoạt động theo token Sanctum |
| Admin accounts | `AdminUserController`, Admin Requests, `UserResource` | `AdminUsersView` | Tìm/lọc/phân trang, sửa thông tin/quyền, bật/tắt tài khoản; thu hồi token, giữ lịch sử |
| Preferences | `PreferenceController`, `UserProfileTextService` | `PreferenceView` | Explicit + profile text; embedding chạy qua queue |
| Menu | `DrinkController`, `DrinkResource` | `HomeView`, menu components | Public menu/filter có |
| Cart/checkout | `OrderController::store` | `cart.js`, `CheckoutView` | Core order có; chưa có size |
| Order history | `OrderController::history/show/cancel` | `OrderHistoryView` | Có phân trang API, UI hiện chỉ lấy trang đầu |
| Ratings | `RatingController` | rating form trong `OrderHistoryView` | Mỗi món/đơn chỉ gửi một lần, UI khóa sau khi đánh giá |
| Admin menu | admin methods của `DrinkController` | `AdminMenuView` | CRUD/availability/soft delete + upload ảnh có |
| Admin orders | admin methods của `OrderController` | `AdminOrdersView` | Filter, pagination, transition có |
| Notifications | `NotificationController`, database notifications | `NotificationCenter` | Chuông, panel, polling 10 giây và toast; admin nhận đơn mới, customer nhận cập nhật đơn |
| Reports | `ReportController` | `AdminReportsView` | Tổng doanh thu + best seller + hiệu quả recommendation; cần dữ liệu vận hành thật |
| Recommendation | Controller/Services/Jobs + Redis worker | `RecommendationBanner` | Context public hiển thị trước; top 5 + lý do chỉ tải khi customer bấm; guest được mời đăng nhập |

### 5.3 Luồng chính đang hoạt động

Auth:

1. Register luôn tạo role `customer`; login xoá token cũ rồi tạo token `auth` mới.
2. Frontend lưu token và user vào localStorage; Axios thêm `Authorization: Bearer ...`.
3. Khi nhận 401 (trừ login), interceptor xoá local session và điều hướng `/login`.

Đặt hàng:

1. `HomeView` và `/checkout` là public; menu lọc ở client và giỏ nằm trong Pinia.
2. Customer dùng profile; guest nhập `customer_name`. Endpoint tạo đơn xác thực Sanctum nếu có bearer token, nếu không tạo đơn với `user_id = null`.
3. Backend validate món còn bán, mở transaction, snapshot giá vào `unit_price/subtotal`, tổng vào `orders.total_price`.
4. `context_snapshot` hiện lưu hour, order type, occasion, lat/lon; weather và temperature luôn `null`.
5. Customer chỉ hủy được `pending`; admin chuyển `pending → confirmed → done` hoặc `pending/confirmed → cancelled`.

Sở thích/feedback:

1. Preference dùng quan hệ 1-1 và `updateOrCreate`.
2. `UserProfileTextService` ghép tag/default/allergy + 5 món gần đây + 3 rating từ 4 sao.
3. Chỉ khi `profile_text` đổi mới dispatch `UpdateUserProfileEmbeddingJob`.
4. Job embedding gọi OpenAI qua queue `embeddings`; khi chưa có vector hoặc provider lỗi, API recommendation tự hạ cấp sang rule-based fallback.

## 6. Database nhanh

```text
users 1 ── 1 user_preferences
users 1 ── * orders 1 ── * order_items * ── 1 drinks
users 1 ── * ratings * ── 1 drinks
orders 1 ── * ratings
users 1 ── * recommendation_logs
users 1 ── * notifications
```

| Bảng | Dữ liệu quan trọng | Quy tắc |
|---|---|---|
| `users` | name, email, hashed password, role, is_active | email unique; role customer/admin; inactive không đăng nhập được |
| `user_preferences` | taste tags, default sugar/ice, allergy, profile text/vector | `user_id` unique, cascade khi xóa user |
| `drinks` | nội dung, category, price (Size S), `size_options`, temperature, tags, image URL/path, availability, vector | soft delete; upload ảnh lưu disk public; mặc định `S:+0, M:+5000, L:+10000` qua `config/menu.php` |
| `toppings` | name, price, `allergens`, `is_available` | soft delete; tối đa 3 topping/ly; đồng bộ lọc dị ứng `AllergenTag` |
| `orders` | nullable user, dining_table_id, table_label, tracking_token, `idempotency_key`, customer name, status, `payment_method`, `payment_status`, total, context snapshot | guest dùng `user_id=null`; chống đặt trùng `Idempotency-Key`; giá/ngữ cảnh/bàn là snapshot |
| `payments` | order_id, provider, transaction_code (unique), provider_ref, amount, status, checkout_url, expires_at, paid_at | `cash` hoặc `sepay` (`gateway` qua SDK `sepay/sepay-pg` hoặc `vietqr`); xác thực `X-Secret-Key` / `Authorization: Apikey` + `lockForUpdate()`; quá 15 phút tự huỷ qua `orders:expire-unpaid` |
| `dining_tables` | code (unique), name, capacity, is_active | QR bàn (`B01`–`B10`); không xoá khi còn đơn `pending`/`confirmed` |
| `order_items` | drink, quantity, `size`, `size_surcharge`, sugar, ice, `toppings_snapshot`, note, unit price, subtotal | `(unit_price + size_surcharge + Σtopping_price) * quantity`; cascade theo order, restrict drink |
| `ratings` | user/drink/order, 1–5, comment | unique `(user_id, order_id, drink_id)`; chỉ đơn done; không sửa sau khi gửi |
| `recommendation_logs` | context, candidates, final rank, explanation | append-only, không có `updated_at` |
| `notifications` | UUID, polymorphic owner, type, JSON data, read_at | chỉ owner được đọc; lưu bền trong MySQL |

Enum là hợp đồng giữa DB/PHP/JS:

- `UserRole`: `customer`, `admin`
- `OrderStatus`: `pending`, `confirmed`, `done`, `cancelled`
- `OrderType`: `dine_in`, `takeaway` (lưu trong JSON, không có cột riêng)
- `DrinkSize`: `S`, `M`, `L`
- `PaymentMethod`: `cash`, `online_qr`
- `PaymentStatus`: `unpaid`, `pending_payment`, `paid`, `failed`, `expired`, `refunded`
- `SugarLevel`: `0`, `30`, `50`, `70`, `100`
- `IceLevel`: `no_ice`, `less_ice`, `normal_ice`, `extra_ice`
- `TemperatureType`: `hot`, `cold`, `both`
- `AllergenTag`: `dairy`, `caffeine`, `nuts`, `soy`, `gluten`

Thay đổi enum phải đồng bộ PHP enum, migration/schema, Form Request, resource, frontend constants và tests.

## 7. API hiện có

Response Resource thường bọc payload trong `{ "data": ... }`; lỗi validation theo chuẩn Laravel 422. Register/login có `token` ở top-level bên cạnh `data`.

### Public/auth

| Method | Route | Auth | Ghi chú |
|---|---|---|---|
| GET | `/api/health` | Public | Health check nhẹ kèm header UUID `X-Request-Id` |
| POST | `/api/auth/register` | Public | name/email/password/password_confirmation |
| POST | `/api/auth/login` | Public | email/password |
| POST | `/api/auth/logout` | User | xóa toàn bộ token user |
| GET | `/api/auth/me` | User | user hiện tại |
| GET | `/api/drinks` | Public | optional `category`; chỉ available (kèm `size_options`) |
| GET | `/api/drinks/{drink}` | Public | 404 nếu unavailable |
| GET | `/api/drinks/{drink}/image` | Public | stream ảnh upload của món |
| GET | `/api/toppings` | Public | danh sách topping đang còn hàng (`is_available = true`) |
| GET | `/api/tables/{code}` | Public | xác thực bàn đang hoạt động khi quét QR |
| GET | `/api/orders/track/{trackingToken}` | Public (30/phút) | theo dõi tiến trình đơn real-time cho Guest/Customer (ẩn PII) |
| POST | `/api/orders/track/{trackingToken}/verify-payment` | Public (20/phút) | đối soát trạng thái thanh toán với SePay PG API (`sepay/sepay-pg`) khi redirect về |
| POST | `/api/payments/webhook/{provider}` | Public (SePay IPN / Apikey) | nhận SePay PG IPN (`X-Secret-Key`, `ORDER_PAID`) hoặc Bank Webhook (`Apikey`, `transferType: in`) idempotent |
| POST | `/api/broadcasting/auth` | User + surface | xác thực kênh `private-admin.orders` (admin) và `private-user.{id}.orders` (public) |
| GET | `/api/recommendation-context` | Public | giờ/thời tiết/gợi ý chung; optional lat/lon |
| POST | `/api/orders` | Public + optional Sanctum | guest bắt buộc `customer_name`; hỗ trợ `size`, `topping_ids[]`, `payment_method`, header `Idempotency-Key` |

### Customer/authenticated

| Method | Route | Chức năng |
|---|---|---|
| GET/PUT | `/api/preferences` | xem/cập nhật preference |
| GET | `/api/orders/history` | lịch sử phân trang 10 |
| GET | `/api/orders/{order}` | chi tiết của owner hoặc admin |
| PATCH | `/api/orders/{order}/cancel` | owner hủy đơn pending |
| GET/POST | `/api/ratings` | list rating của mình/upsert rating hợp lệ |
| GET | `/api/notifications` | 30 thông báo gần nhất + unread count |
| PATCH | `/api/notifications/{id}/read`, `/api/notifications/read-all` | đánh dấu đã đọc, chỉ notification của user |
| GET | `/api/recommendations` | top 5 cá nhân hóa; tối đa 5 lần/phút/user |

### Admin (chỉ đăng ký trên `APP_SURFACE=admin` hoặc `all`; domain public trả `404`)

| Method | Route | Chức năng |
|---|---|---|
| GET/POST | `/api/admin/drinks` | list tất cả đang tồn tại/tạo món |
| GET/PUT/DELETE | `/api/admin/drinks/{drink}` | xem/sửa/soft-delete |
| POST | `/api/admin/drinks/{drink}/image` | upload JPG/PNG/WebP tối đa 5 MB |
| GET | `/api/admin/orders` | optional status/user_id; phân trang 15 |
| GET | `/api/admin/orders/{order}` | chi tiết + customer |
| PATCH | `/api/admin/orders/{order}/status` | chuyển trạng thái hợp lệ (tự thu tiền mặt khi `done`, phát event WebSocket) |
| PATCH | `/api/admin/orders/{order}/payment` | đánh dấu đã thu tiền mặt tại quầy (`cash` → `paid`) |
| POST | `/api/admin/payments/{payment}/simulate-paid` | giả lập webhook SePay kèm `Authorization: Apikey` thật (khi `PAYMENT_SANDBOX_SIMULATE=true`) |
| GET | `/api/admin/kds/orders` | hàng đợi Barista KDS (`cash` hoặc `online_qr` đã `paid`, `done` 30 phút gần nhất) |
| GET/POST/PUT/DELETE | `/api/admin/toppings` | CRUD topping phụ thu |
| GET/POST/PUT/DELETE | `/api/admin/tables` | CRUD bàn & sinh/in mã QR |
| GET | `/api/admin/reports/overview` | KPI PoP + chuỗi doanh thu/số đơn (`day`/`week`/`month`) |
| GET | `/api/admin/reports/peak-hours` | phân bổ 24 khung giờ & 4 ca phục vụ |
| GET | `/api/admin/reports/weather-correlation` | tương quan nhiệt độ đặt đơn với nhóm nóng/lạnh & danh mục |
| GET | `/api/admin/reports/best-selling-drinks` | optional from/to/limit; mỗi món có `average_rating` theo thời điểm tạo đánh giá trong khoảng lọc |
| GET | `/api/admin/reports/recommendation-effectiveness` | optional from/to/window_hours/limit (2 queries, không N+1) |
| GET | `/api/admin/reports/ab-comparison` | so sánh A/B theo chiến lược/biến thể |
| GET | `/api/admin/reports/recommendation-logs` | danh sách phân trang `recommendation_logs` có filter & `masked_email` |
| GET | `/api/admin/reports/recommendation-logs/{log}` | AI Pipeline Inspector 4 giai đoạn + `rank_delta` + phễu pre-filter |
| GET | `/api/admin/reports/export` | tải CSV UTF-8 BOM cho Excel |
| GET | `/api/admin/system/health` | giám sát DB, Redis, Queue, Vector Index, circuit breaker & ngân sách LLM trong ngày |
| GET | `/api/admin/users` | optional search/role/status; phân trang 15 |
| PUT | `/api/admin/users/{user}` | sửa name/email/role/is_active; không xóa cứng, không tự khóa admin cuối |

## 8. Frontend routes và UI conventions

| URL | View | Surface / Guard |
|---|---|---|
| `/login`, `/register` | Login/Register | `public` · guest |
| `/` | context chung + menu + cart | `public` |
| `/preferences` | preference form | `public` · authenticated |
| `/checkout` | cart/checkout/confirmation | `public` |
| `/track/:token` | `OrderTrackingView` (live WS stepper) | `public` |
| `/orders` | history/cancel/rating | `public` · authenticated |
| `/login` | `AdminLoginView` | `admin` (`127.0.0.1:8088`) · guest |
| `/admin/orders` | order operations | `admin` (`127.0.0.1:8088`) · admin |
| `/admin/kds` | `AdminKdsView` (Kanban pha chế live + chuông) | `admin` (`127.0.0.1:8088`) · admin |
| `/admin/tables` | `AdminTablesView` (CRUD bàn + in mã QR) | `admin` (`127.0.0.1:8088`) · admin |
| `/admin/menu` | menu CRUD | `admin` (`127.0.0.1:8088`) · admin |
| `/admin/reports`, `/admin/ai-inspector` | reports BI & AI Inspector (lazy-loaded) | `admin` (`127.0.0.1:8088`) · admin |
| `/admin/users` | `AdminUsersView` | `admin` (`127.0.0.1:8088`) · admin |

UI dùng `<script setup>`, Composition API, Tailwind utility và token ở `frontend/src/assets/theme.css`. Dùng lại `AppNavbar`, `BaseButton`, `BaseCard`, `FormField`, `RadioCard`, `SectionHeader`, `ProgressSteps` trước khi tạo component mới. Màu thương hiệu chính là caramel `#b45309`; font body Inter, heading Poppins.

Không đưa logic nghiệp vụ mới vào `template_frontend/`. Khi port mẫu React sang Vue, chuyển ý tưởng layout/token, không copy JSX.

## 9. Cấu hình và cách chạy

### Docker — đường chạy dự kiến

```bash
cp .env.example .env
make up
make ps
make logs
```

Mặc định theo root `.env.example`, toàn bộ traffic đi qua `https://drinks.hmmh.click`; Cloudflare Tunnel trỏ nội bộ tới `http://site:80`. Database, Redis, PHP-FPM và Nginx backend không publish cổng host.

Lệnh thường dùng:

```bash
# Backend trong container
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app ./vendor/bin/phpunit
docker compose exec app ./vendor/bin/pint --dirty
docker compose exec app php artisan queue:work

# Frontend được lint + production build trong image site
docker compose build site
```

Biến môi trường OpenAI/Weather đã được khai báo trong root/backend `.env.example`, truyền qua Docker và ánh xạ tại `backend/config/services.php`; application code chỉ đọc qua `config()`. Không ghi giá trị thật vào source hoặc tài liệu.

`docker-compose.yml` có service `queue` chạy hàng đợi `embeddings,default`, restart tự động và healthcheck. Lệnh backfill chỉ được chạy sau khi `check_api_keys.php` xác nhận credential hợp lệ.

### Trạng thái xác minh tại lần rà soát

- 2026-10-01: Docker hoạt động; danh mục 50 món được đồng bộ và API local/domain đều trả đủ 50 món.
- Backend `php artisan test --filter=Drink`: 15 test, 58 assertion pass; `DrinkSeederTest` xác nhận test dùng SQLite in-memory và database MySQL chạy thật giữ nguyên.
- Frontend full lint và production build đều pass; hai biến `props` không dùng trong `DrinkCard.vue` và `FormField.vue` đã được loại bỏ.
- 2026-10-01: full backend suite **54 test / 199 assertion pass**; frontend full lint và production build pass; Nginx config test pass. API menu sau khi warm OPcache ổn định khoảng 0,15–0,20 giây local và đo qua domain khoảng 0,35 giây.
- 2026-10-01: thêm UC-04 end-to-end và 13 test cho API/ranking/fallback/embedding/weather/jobs; test suite dùng fake/mock và không sử dụng key thật.
- 2026-10-01: OpenAI và OpenWeather đều HTTP 200; worker consume đủ 50 job menu, 50/50 món có vector, 0 failed job; weather live thành công; recommendation authenticated trả 5 món `hybrid_llm` trong khoảng 5,4 giây local và 4,0 giây qua `drinks.hmmh.click`.
- 2026-10-01: full backend suite sau UC-04 **67 test / 261 assertion pass**; frontend full lint và production build pass; Pint pass 15 file UC-04.
- 2026-10-01: sau khi thêm context công khai, guest checkout và JSON 401 ổn định cho API, full backend suite **72 test / 292 assertion pass**; frontend full lint/build và Pint đều pass.
- 2026-10-01: thêm notification database/polling/toast, upload ảnh, khóa rating và throttle gợi ý theo user; full backend suite **79 test / 323 assertion pass**, frontend lint/build và Pint pass.
- 2026-10-02: chuyển Compose sang production-only qua `drinks.hmmh.click`, bỏ Vite dev/phpMyAdmin/host ports/source bind mounts và xóa scaffold Vue; production build tự lint frontend, full backend PHPUnit **79 test / 323 assertion pass**, 7 service healthy, API domain HTTP 200; MySQL giữ 50 món, 4 user và 8 đơn.
- 2026-10-11: thêm quản lý tài khoản admin và tổng quan doanh thu. Full PHPUnit trong container Docker **87 test / 362 assertion pass** trên SQLite in-memory; Pint trên 15 file PHP thay đổi pass; frontend lint/production build pass. Các container đang chạy giữ nguyên, không chạy migration lên MySQL.
- 2026-11-01: rà soát toàn bộ dự án và cập nhật tài liệu (.md); hệ thống chạy thực tế trên Docker build tại `https://drinks.hmmh.click` (tài khoản quản trị cấu hình cục bộ, đã gỡ khỏi tài liệu public); hoàn thiện `README.md` gốc chuẩn (DOC-02), bổ sung tài liệu `notifications` và cập nhật đồng bộ các tài liệu triển khai/vận hành.
- 2026-11-25: hoàn thành SPEC-01 (lọc cứng dị ứng `AllergenTag`/`DrinkAllergyFilterService`, phạt negative rating, đồng bộ implicit profile khi đơn `done`, lưu weather snapshot thật vào đơn hàng và nút gạt/cảnh báo dị ứng ở frontend). Full PHPUnit trên Docker image PHP 8.3 (SQLite in-memory) **98 test / 422 assertion pass**; Laravel Pint pass 23/23 file thay đổi; `docker compose build site` (ESLint + Vite production build) pass. Chưa chạy migration trực tiếp lên container MySQL đang chạy.
- 2026-11-27: hoàn thành SPEC-04.5 (tách biệt Dual-Surface Docker Stack 10 container: trang public `https://drinks.hmmh.click` với `APP_SURFACE=public`/`VITE_APP_SURFACE=public` chặn 404 `/admin` & `/api/admin*`, bundle JS sạch 100% code admin, giữ chế độ demo AI cho tài khoản admin nhưng tước quyền xem/hủy đơn người khác và ẩn `NewOrderNotification`; Cổng Quản trị Local tại `http://127.0.0.1:8088` với `app-admin`/`webserver-admin`/`admin-site`). Full PHPUnit **145 test / 1,461 assertion pass**; Pint 11/11 pass; `docker compose build site admin-site` (Oxlint + ESLint + Vite build) pass; bundle & route audit sạch; triển khai đủ 10 container và live smoke test pass trên cả 2 URL.
- 2026-11-27: hoàn thành SPEC-05 (Laravel Reverb WebSocket server container `reverb`, `/app` proxy tại Nginx, `OrderCreated` / `OrderStatusUpdated`, `dining_tables` + `DiningTableSeeder` 10 bàn `B01`–`B10`, Barista KDS `/admin/kds`, Quản lý bàn & In QR `/admin/tables`, quét QR `?table=B01` & `/track/:token` cho Guest/Customer, Echo + fallback polling 15s). Full PHPUnit trên image PHP 8.3 **153 test / 1,536 assertion pass**; Laravel Pint 25/25 + `RealtimeBroadcastTest` pass; `docker compose build site admin-site` (Oxlint + ESLint + Vite build) + audit bundle sạch (`CLEAN_PUBLIC_BUNDLE`); stack 11 container up/healthy, MySQL đã chạy migration + `DiningTableSeeder`, live smoke & WebSocket upgrade `/app` pass trên cả 2 surface.
- 2026-11-28: hoàn thành SPEC-06 (Size `S` +0đ / `M` +5.000đ / `L` +10.000đ mặc định & cấu hình `size_options` từng món, `toppings` CRUD + `ToppingSeeder` 8 topping đồng bộ `AllergenTag`, `OrderPricingService` tính giá 100% ở backend + snapshot, chống đặt trùng `Idempotency-Key`, thanh toán **SePay VietQR** (`qr.sepay.vn`) + Webhook `Authorization: Apikey` + nút giả lập Admin Sandbox + xác nhận thu tiền mặt + `orders:expire-unpaid` chạy mỗi 5 phút qua container `scheduler`). Full PHPUnit trên image sạch `drink-app-app:latest` **163 test / 1,665 assertion pass**; Laravel Pint 43/43 file PHP thay đổi pass; `docker compose build site admin-site` + audit bundle sạch (`CLEAN_PUBLIC_BUNDLE`); stack 12 container hoạt động healthy, MySQL đã chạy migration + `ToppingSeeder --force` (8 topping).

- 2026-11-29: hoàn thành SPEC-07 (BI Dashboard với `chart.js` + `vue-chartjs` lazy-loaded trên Cổng Quản trị Local + AI Pipeline Inspector 4 giai đoạn + ẩn email `abc***@domain` + tối ưu bỏ N+1 trong `recommendationEffectiveness` + xuất CSV UTF-8 BOM). Full PHPUnit trên image sạch `drink-app-app:latest` **170 test / 1,801 assertion pass**; Laravel Pint `--test` 7/7 file pass; `docker compose build site admin-site` (`oxlint` 0 warnings/errors trên 58 file + `eslint` + `vite build`) pass; `CLEAN_PUBLIC_BUNDLE` sạch 100% trên `site` & `AdminReportsView` tách chunk riêng trên `admin-site`; 12/12 container hoạt động và live HTTP smoke test pass trên cả 2 surface.
- 2026-11-29: hoàn thành SPEC-08 (`VectorIndexInterface` với `RedisNormalizedVectorIndex` + optional `QdrantVectorIndex` & profile `vector-db`, cache 2 tầng `DrinkCatalogCacheService` + `RecommendationCacheService` TTL 15 phút + `?refresh=1` + `DrinkObserver` invalidation, `AssignRequestId` middleware, `ExternalCallLogger`, `LlmBudgetGuard`, `GET /api/health` + `GET /api/admin/system/health`, `SystemHealthPanel.vue` & benchmark `recommendations:benchmark-vector`: 50 món `8.78 -> 0.73 ms` (`11.96x`), 1.000 món `165.93 -> 14.71 ms` (`11.28x`), 10.000 món `1.668.31 -> 156.37 ms` (`10.67x`)). Full PHPUnit trên image sạch `drink-app-app:latest` **181 test / 1,911 assertion pass**; Laravel Pint `--test` 32/32 file pass; `docker compose build site admin-site` + `CLEAN_PUBLIC_BUNDLE` pass; 12/12 container hoạt động healthy và live HTTP smoke check pass trên cả 2 surface.
- 2026-11-29: hoàn thành SPEC-09 (multi-device tối đa 5 token/surface, `AdminOrderIndexRequest` + `ShowRecommendationLogRequest`, phân trang lịch sử đơn, self-host font `@fontsource`, Vitest, Playwright E2E, GitHub Actions CI, k6 load test + tinh chỉnh PHP-FPM/`REDIS_PERSISTENT`). PHPUnit trên image `drink-app-app:latest` **181 test / 1957 assertion pass**; Pint `--test` **222 file pass**; Oxlint/ESLint 0 lỗi, Vitest **4 file / 25 test pass**, Vite build + `CLEAN_PUBLIC_BUNDLE` + `NO_GOOGLE_FONTS` (27 `.woff2`); Playwright **4 passed (34.0s)**; k6 `menu-browse` 101,632 req / 846.00 RPS / 0.00% lỗi / p95 23.36 ms, `order-burst` 13,168 đơn / p95 60.99 ms / 0 sai lệch SQL, `recommendation-load` HIT p95 18.76 ms vs MISS p95 29.06 ms (chi tiết `doc/experiments/load_test_report.md`). Redeploy live không đụng MySQL: 12/12 container Up; smoke check `https://drinks.hmmh.click` (`/api/health`, `/`, `/api/drinks` = 200; `/api/admin/orders` = 404; HTML/CSS không chứa `fonts.googleapis.com`, file `.woff2` self-host = 200) và `http://127.0.0.1:8088` (`/`, `/api/health` = 200; `/api/admin/orders` chưa đăng nhập = 401); container `drink-app-php` xác nhận `pm.max_children = 40`, `listen.backlog = 2048`, `REDIS_PERSISTENT=true`.
- 2026-11-30: nâng cấp bảo mật `laravel/framework` (`v13.29.0` → `v13.44.1`, nâng ràng buộc `^13.40`) cùng `symfony/*` và `league/commonmark`; `composer audit` sạch **0 lỗ hổng**; PHPUnit **181 test / 1957 assertion pass**; Pint `--test` **222 file pass**; rebuild & khởi động lại 5 container backend/worker (`app`, `app-admin`, `queue`, `reverb`, `scheduler` đều chạy `Laravel Framework 13.44.1`) + `webserver`/`webserver-admin`, 12/12 container Up, không đụng MySQL live, HTTP smoke check `200` trên public/admin; sửa `.github/workflows/ci.yml` (`e2e` dùng `ubuntu-24.04` thay `ubuntu-latest` do runner 26.04 chưa được Playwright 1.52 hỗ trợ, `docker-smoke` tạo sẵn `.env`/`backend/.env` từ `.env.example` và truyền `CLOUDFLARE_TUNNEL_TOKEN`).

## 10. Test map hiện có

Backend hiện có **181 test methods** chạy pass (bao gồm feature tests cho Auth, Drink, Preference, Order, OrderPricing, OrderIdempotency, AdminOrder, Rating, Report, Recommendation, AiBarista, Notification, AdminUser, EmbeddingJob, SurfaceIsolation, TableAndTracking, RealtimeBroadcast, ToppingManagement, PaymentWebhook, ExpireUnpaidOrders, VectorIndex, RecommendationCache, LlmBudgetGuard, ObservabilityHealth và unit tests cho Embedding/Weather/DrinkAllergyFilter/BaristaConstraintExtractor/BaristaConstraintFilter).

| Test file | Bao phủ |
|---|---|
| `AuthTest.php` | register/login/me/logout, duplicate/invalid credentials, multi-device tối đa 5 token/surface và logout chỉ thu hồi token hiện tại |
| `DrinkTest.php` | public menu/filter/image, availability, admin authorization/CRUD/upload/job dispatch |
| `DrinkSeederTest.php` | đồng bộ 50 món, giữ món tùy chỉnh và không ghi đè menu khi Docker restart |
| `PreferenceTest.php` | defaults, 1-1 update, profile text, không dispatch trùng |
| `OrderTest.php` | customer/guest create, optional token, snapshot/defaults/order type/history/ownership/cancel |
| `AdminOrderTest.php` | admin auth/filter/detail/status transitions, hiển thị đơn guest và `422` cho `status`/`user_id`/`page` sai |
| `RatingTest.php` | eligibility, ownership, 1–5, khóa sau lần gửi đầu, profile job |
| `ReportTest.php` | best seller/overview PoP/peak hours/weather correlation/recommendation conversion (không N+1)/AI Inspector 4 giai đoạn + `masked_email`/CSV BOM export/422 validation |
| `RecommendationTest.php` | public context, auth top 5, rate-limit theo user, validation, schema/reason/log, unavailable/empty fallback, top-10 và structured rerank |
| `NotificationTest.php` | thông báo admin/customer/guest, ownership/read và cập nhật trạng thái đơn |
| `AdminUserTest.php` | phân quyền, tìm/lọc, chỉnh sửa, vô hiệu hóa/thu hồi token, chặn phiên inactive, tự khóa và email trùng |
| `EmbeddingJobTest.php` | nguồn embedding, ghi/xóa vector, record đã xóa |
| `TableAndTrackingTest.php` | CRUD bàn QR, tra cứu `?table=`, snapshot đơn + `tracking_token`, KDS queue và `DiningTableSeeder` |
| `RealtimeBroadcastTest.php` | dispatch `OrderCreated`/`OrderStatusUpdated` và phân quyền kênh Echo theo Dual-Surface |
| `ToppingManagementTest.php` | `ToppingSeeder` idempotent, public filter available và CRUD topping kèm allergens |
| `OrderPricingTest.php` | backend tính `(base + size_surcharge + toppings) * qty`, `size_options` từng món, validation tối đa 3 topping và `menu:scale-prices` |
| `OrderIdempotencyTest.php` | chống đặt trùng qua `Idempotency-Key`, ownership conflict `409` và key quá dài `422` |
| `PaymentWebhookTest.php` | SePay PG SDK (`sepay/sepay-pg` checkout, IPN `X-Secret-Key`, `verify-payment`) + VietQR (`Authorization: Apikey`, `transferType: in`, regex code, lệch tiền `422`, idempotent replay), Admin simulator, `markCashPaid` và KDS gating |
| `ExpireUnpaidOrdersTest.php` | command `orders:expire-unpaid` tự huỷ đơn online quá 15 phút |
| `VectorIndexTest.php` | dot-product L2-normalized (`RedisNormalizedVectorIndex`), fallback `QdrantVectorIndex` và invalidation qua `DrinkObserver` |
| `RecommendationCacheTest.php` | HIT/MISS cache 2 tầng, header `X-Cache`, `?refresh=1` và vô hiệu hóa cache khi đổi preference/rating/món |
| `LlmBudgetGuardTest.php` | chặn gọi OpenAI re-rank & tự hạ cấp `hybrid` khi chạm ngưỡng `OPENAI_DAILY_BUDGET_USD` |
| `ObservabilityHealthTest.php` | header `X-Request-Id` trên `/api/*`, `GET /api/health` public và `GET /api/admin/system/health` cho admin |
| `Unit/Services/EmbeddingServiceTest.php` | cosine edge cases, response hợp lệ và malformed |
| `Unit/Services/WeatherServiceTest.php` | normalize/cache và provider failure fallback |
| `Unit/Services/DrinkAllergyFilterServiceTest.php` | suy luận `AllergenTag` (gồm ngoại lệ sữa yến mạch/đậu đỏ), lọc cứng theo tag + ghi chú tiếng Việt và không nới lỏng |

Khoảng trống test lớn nhất:

- Frontend đã có Vitest + Vue Test Utils (`frontend/src/__tests__/`: `stores/cart.spec.js` 7, `stores/auth.spec.js` 6, `components/RecommendationBanner.spec.js` 6, `views/OrderHistoryView.spec.js` 6 = **25 test**) và Playwright E2E 4 kịch bản (`e2e/tests/01-guest-checkout`, `02-customer-ai-order`, `03-admin-operations`, `04-rating-lock`); các view admin còn lại (menu/tables/KDS/reports) mới được phủ gián tiếp qua E2E-03.
- Hai skeleton `ExampleTest.php` đã được xóa (SPEC-09); load test k6 nằm ở `perf/k6/` và chạy trên stack cô lập `perf/docker-compose.perf.yml`.

## 11. Task tracker

### 11.1 Đã hoàn thành trong code

- [x] **SPEC-09 — Kiểm thử toàn diện, CI/CD, Load Testing & dọn nợ P1**: hoàn tất `TEST-01`, `TEST-02`, `API-01`, `PAGINATION-01`, `AUTH-02`, `UI-02`; thêm Vitest (25 test), Playwright E2E (4 kịch bản), `.github/workflows/ci.yml` (4 job `backend`/`frontend`/`e2e`/`docker-smoke` trên runner miễn phí), 3 kịch bản k6 (`perf/k6/`), PHP-FPM pool `docker/php/zz-fpm-pool.conf` (`pm.max_children = 40`, `listen.backlog = 2048`), `REDIS_PERSISTENT=true` cho `app`/`app-admin`, limiter cấu hình được `api-context`/`api-orders` và ưu tiên `auth.optional` trước `ThrottleRequests`. Bằng chứng: `doc/specs/SPEC-09_testing-ci-cd-load-testing-and-p1-cleanup.md`, `doc/experiments/load_test_report.md`, PHPUnit **181 test / 1957 assertion pass**, Pint **222 file pass**, Vitest **25/25 pass**, Playwright **4 passed (34.0s)**, k6 3/3 kịch bản đạt ngưỡng.

- [x] **SPEC-08 — Tối ưu Hiệu năng, Chiến lược Mở rộng Vector (Caching / Vector DB) & Observability cho LLM**: triển khai `VectorIndexInterface` với driver mặc định `RedisNormalizedVectorIndex` (`VECTOR_DRIVER=php_redis`, dot-product unit vector trên Redis) và optional `QdrantVectorIndex` (`VECTOR_DRIVER=qdrant` kèm fallback Redis, `qdrant` service dưới `profiles: ["vector-db"]` để giữ production 12 container); bổ sung cache 2 tầng (`DrinkCatalogCacheService` tách `description_embedding` khỏi menu + `RecommendationCacheService` TTL 15 phút theo context/preference/rating/menu version, `?refresh=1` & `X-Cache: HIT|MISS`) kèm `DrinkObserver` tự invalidation; thêm `AssignRequestId` middleware (`X-Request-Id`), `ExternalCallLogger` (không lộ secret/PII), `LlmBudgetGuard` (`OPENAI_DAILY_BUDGET_USD=1.00`), `GET /api/health`, `GET /api/admin/system/health`, `SystemHealthPanel.vue` ở Admin Tab 2, badge cache & nút làm mới trên `RecommendationBanner.vue`, và command `recommendations:benchmark-vector`. Bằng chứng: `doc/specs/SPEC-08_scalability-caching-and-observability.md`, `VectorIndexTest`, `RecommendationCacheTest`, `LlmBudgetGuardTest`, `ObservabilityHealthTest`, `SurfaceIsolationTest`, PHPUnit **181 test / 1,911 assertion pass**, Pint **32/32 pass**, benchmark vector đạt tăng tốc **10.67x–11.96x** (tối đa 10.000 món), `docker compose build site admin-site` + `CLEAN_PUBLIC_BUNDLE` pass, live HTTP smoke check pass ngày 2026-11-29.

- [x] **SPEC-07 — Dashboard Phân tích Trực quan (BI Charts) & Trình soi Hộp đen AI (AI Pipeline Inspector)**: tách `BusinessReportService` & `AiAnalyticsReportService` (loại bỏ N+1 trong `recommendationEffectiveness` còn 2 query, chuẩn hóa `ReportFilterRequest` & `RecommendationLogsFilterRequest`), thêm 6 endpoint `/api/admin/reports/{overview,peak-hours,weather-correlation,recommendation-logs,recommendation-logs/{log},export}` (tương thích cả MySQL 8 & SQLite test, xuất CSV UTF-8 BOM, ẩn email `abc***@domain`); frontend cài `chart.js` + `vue-chartjs` (tree-shaken, lazy-loaded riêng trong `AdminReportsView` trên `APP_SURFACE=admin`, hỗ trợ alias `/admin/ai-inspector`), nâng cấp `AdminReportsView.vue` thành 3 tab (*Doanh thu & Kinh doanh* với 4 KPI PoP + Combo Line/Bar + Peak Hours 24h/4 ca + Weather Correlation Stacked Bar + Best Sellers không emoji; *Hiệu quả AI & A/B* với Horizontal Funnel + Grouped Bar + Position Bar; *AI Pipeline Inspector* với bộ lọc, nút gạt *"Ẩn email khách"* mặc định Bật và Modal soi 4 giai đoạn Pipeline kèm `score_breakdown` & LLM Re-rank Diff). Bằng chứng: `doc/specs/SPEC-07_bi-dashboard-and-ai-pipeline-inspector.md`, `ReportTest`, `SurfaceIsolationTest`, PHPUnit **170 test / 1,801 assertion pass**, Pint 7/7 pass, `docker compose build site admin-site` + `CLEAN_PUBLIC_BUNDLE` pass, live HTTP smoke check pass ngày 2026-11-29.

- [x] **SPEC-06 — Size (S/M/L), Topping Phụ thu & Thanh toán Online SePay (`sepay/sepay-pg` Payment Gateway + VietQR Fallback)**: chuẩn hóa enum `DrinkSize` (`S` +0đ mặc định / `M` +5.000đ / `L` +10.000đ qua `config/menu.php` + tuỳ biến `drinks.size_options` + command `menu:scale-prices`), `PaymentMethod`, `PaymentStatus`; tạo bảng `toppings` (`ToppingSeeder` 8 topping kèm `AllergenTag`), `payments`, mở rộng `orders` (`payment_method`, `payment_status`, `idempotency_key`) & `order_items` (`size`, `size_surcharge`, `toppings_snapshot`); `OrderPricingService` tính giá 100% ở server; `OrderController` hỗ trợ `Idempotency-Key` + `Cache::lock` + lọc KDS chỉ hiện đơn tiền mặt hoặc online đã `paid`; `SepayService` hỗ trợ 2 chế độ (`gateway` dùng SDK chính thức `sepay/sepay-pg` ký HMAC-SHA256 + IPN `X-Secret-Key` + đối soát `POST /api/orders/track/{trackingToken}/verify-payment`, hoặc `vietqr` sinh ảnh `https://qr.sepay.vn/img` + Bank Webhook `Authorization: Apikey` + `transferType === 'in'`) cùng `lockForUpdate()`, nút Admin `Đã thu tiền` & `Giả lập thanh toán SePay` (trên `APP_SURFACE=admin` + `PAYMENT_SANDBOX_SIMULATE=true`), và `orders:expire-unpaid` chạy mỗi 5 phút trong container `scheduler` (12 container stack); frontend cập nhật `DrinkDetailModal` (size + tối đa 3 topping + cảnh báo dị ứng), `CartDrawer`, `CheckoutView` (nút POST đã ký qua Cổng SePay hoặc ảnh VietQR + sao chép STK/nội dung CK + đếm ngược 15:00 + Echo live), `OrderTrackingView` (tự động xử lý `?payment=success|error|cancel` và `verify-payment`), `AdminMenuView` (tab Topping + Size món), `AdminOrdersView` & `AdminKdsView`. Bằng chứng: `doc/specs/SPEC-06_size-topping-and-online-payment.md`, 5 feature test mới (`ToppingManagementTest`, `OrderPricingTest`, `OrderIdempotencyTest`, `PaymentWebhookTest`, `ExpireUnpaidOrdersTest`), PHPUnit **165 test / 1,717 assertion pass**, Pint pass, `docker compose build site admin-site` + bundle audit sạch (`CLEAN_PUBLIC_BUNDLE`), 12/12 container hoạt động, live API smoke test pass và đã xác minh chuyển khoản thật thành công qua SePay Live ngày 2026-11-28.

- [x] **SPEC-05 — Real-time WebSocket (Laravel Reverb), Màn hình Pha chế (Barista KDS) & Đặt món qua QR tại bàn**: tích hợp `laravel/reverb` chạy trên container riêng `reverb` (11 container Stack, không mở cổng host mới), cấu hình Nginx proxy `/app` trên cả `site` và `admin-site`, kích hoạt `/api/broadcasting/auth` trong `bootstrap/app.php` + `routes/channels.php` cô lập theo Dual-Surface (`private-admin.orders` chỉ cho admin trên `APP_SURFACE=admin`, từ chối 403 trên `public`; `private-user.{id}.orders` cho chủ đơn trên `public`; `order.track.{token}` cho Guest), phát `OrderCreated`/`OrderStatusUpdated` qua `ShouldBroadcastNow` an toàn (không chứa PII); tạo bảng `dining_tables`, `DiningTableSeeder` (10 bàn `B01`–`B10`), mở rộng `orders` (`dining_table_id`, `table_label`, `tracking_token`), CRUD bàn & KDS FIFO API `/api/admin/kds/orders` & `/api/admin/tables*`, public `/api/tables/{code}` & `/api/orders/track/{trackingToken}`; frontend thêm `laravel-echo`/`pusher-js`/`qrcode` (`echo.js`, `useTableStore`, `AdminKdsView.vue` Kanban 3 cột + chuông Web Audio + nút `>= 48px`, `AdminTablesView.vue` tải PNG & in hàng loạt A4, `OrderTrackingView.vue` live stepper + fallback polling 15s, banner bàn QR trong `HomeView`/`CheckoutView`, cập nhật realtime `NotificationCenter`/`OrderHistoryView`). Bằng chứng: `doc/specs/SPEC-05_realtime-websocket-kds-and-table-qr.md`, `TableAndTrackingTest`, `RealtimeBroadcastTest`, PHPUnit **153 test / 1,536 assertion pass**, Pint 25/25 pass, `docker compose build site admin-site` + bundle audit sạch (`CLEAN_PUBLIC_BUNDLE`), 11/11 container healthy & live WebSocket/API smoke test pass ngày 2026-11-27.

- [x] **SPEC-04.5 — Tách biệt Cổng Quản trị chạy Local trên Máy Host (`127.0.0.1:8088`)**: áp dụng kiến trúc Dual-Surface Docker Stack 10 container (`site`/`webserver`/`app` với `APP_SURFACE=public` phục vụ khách hàng qua Cloudflare Tunnel; `admin-site`/`webserver-admin`/`app-admin` với `APP_SURFACE=admin` chỉ bind `127.0.0.1:8088`); thêm `AppSurface` enum, middleware `EnsureSurfaceAllowsRoute` & `EnsureTokenMatchesSurface` (`surface:public` / `surface:admin`), chặn Nginx 404 biên tại `default.public.conf`, tách `router/public.js` vs `router/admin.js` qua alias Vite `@app-router` và `services/adminApi.js`, tạo `AdminNavbar.vue` và `AdminLoginView.vue`, gỡ link quản trị khỏi `AppNavbar.vue`, hạ quyền `admin` trên public (tước `authorizeOwner` & lọc `NewOrderNotification` nhưng giữ demo AI `M1..M5` & miễn rate-limit), thu hồi token cả 2 surface khi đổi role. Bằng chứng: `doc/specs/SPEC-04.5_local-admin-surface-isolation.md`, `SurfaceIsolationTest`, PHPUnit **145 test / 1,461 assertion pass**, Pint 11/11 pass, `site` & `admin-site` lint/build + bundle/route audit pass, live smoke test pass trên `https://drinks.hmmh.click` và `http://127.0.0.1:8088` ngày 2026-11-27.

- [x] **SPEC-01 — Lọc cứng dị ứng, Negative Rating Penalty, Implicit Profile khi `done` & Order Weather Context**: thêm enum `AllergenTag`, 2 migration `drinks.allergens` (tự backfill 50 món) và `user_preferences.avoid_allergens`, service `DrinkAllergyFilterService` lọc cứng trước temperature/scoring/LLM (tuyệt đối không nới lỏng khi lọc hết → `allergy_filtered_empty`), phạt đánh giá 1–2 sao (`-0.35`/`-0.20`), bỏ `allergy_notes` khỏi `profile_text`, đồng bộ implicit profile sau `DB::afterCommit` khi đơn chuyển `done`, và chụp weather snapshot thật khi tạo đơn; bổ sung `usePreferenceStore`, `allergyMatcher.js`, nút gạt *"Ẩn món gây dị ứng của tôi"* trên `HomeView`, cảnh báo dị ứng trên `DrinkCard`/`DrinkDetailModal`, badge minh bạch trên `RecommendationBanner` và chọn `allergens` ở `PreferenceView`/`AdminMenuView`. Bằng chứng: `doc/specs/SPEC-01_allergy-hard-filter-and-feedback-loop.md`, PHPUnit **98 test / 422 assertion pass**, Pint 23/23 pass, `docker compose build site` (ESLint + build) pass ngày 2026-11-25.
- [x] **UI-04 — Nâng cấp toàn diện giao diện, logo, typography & animation**: thay emoji 🧋 và favicon Vue cũ bằng logo vector SVG/ICO Smart Drink hoàn chỉnh (`AppLogo.vue`, `logo.svg`, `favicon.svg`, `favicon.ico` với cache-busting `?v=2`); sửa dứt điểm lỗi hiển thị tiếng Việt bằng bộ font **Plus Jakarta Sans** (tiêu đề/logo) và **Be Vietnam Pro** (nội dung/diacritics chuẩn xác 100%); bổ sung modal chi tiết món & lý do gợi ý AI `DrinkDetailModal.vue` khi bấm vào bất kỳ món nào (xem trọn vẹn tên, mô tả, lý do AI, tùy chọn đường/đá/ghi chú/số lượng); bổ sung animation chuyển trang trượt ngang trái/phải (`page-fade`), hiệu ứng slide-over mượt mà khi mở giỏ hàng `CartDrawer.vue` (`cart-slide` trượt từ mép phải kèm backdrop blur), drawer menu trượt trái (`navbar-drawer`), chuyển đổi danh mục đồ uống với hiệu ứng bậc thang (`staggered cascading wave 30ms`); tạo store `useRecommendationStore` lưu trữ bền vững gợi ý AI (chuyển trang/back lại không bị mất gợi ý); tự động cập nhật vị trí và thời tiết khi trình duyệt đã cấp quyền (silently query geolocation permissions); mở rộng lưới sản phẩm chính hiển thị tối thiểu 3–4 món/hàng trên desktop (`md:grid-cols-3 xl:grid-cols-4`); tích hợp thanh tìm kiếm món tức thì; nâng cấp thẻ món `DrinkCard.vue` (badge bán chạy flame, nhãn nhiệt độ, calo, hover zoom mượt); làm mới `WelcomeBanner.vue`, `RecommendationBanner.vue`, `AppNavbar.vue`, `LoginView.vue`, `RegisterView.vue`. Bằng chứng: `frontend/src/*`, `doc/UI_DESIGN_TEMPLATE.md`; Docker production build pass, kiểm tra live tại `https://drinks.hmmh.click`.
- [x] **UI-03 — Sửa điều hướng responsive và màu chữ CTA**: nhánh `fix`; header mở sidebar trái chứa chức năng theo role, highlight nền/viền theo route, hỗ trợ Escape/focus và mobile 320px; dùng chung tại checkout, sửa CSS link không ghi đè chữ trắng nút đăng ký, bỏ toàn bộ mã UC khỏi giao diện. Bằng chứng: `AppNavbar.vue`, `AppLogo.vue`, `main.css`, 7 view và `doc/UI_DESIGN_TEMPLATE.md`; ngày 2026-10-02 Docker frontend lint/production build pass, smoke Chromium với API mock pass 9 trường hợp (guest/customer/admin × 320/390/1280px), `git diff --check` pass. Đã deploy production `https://drinks.hmmh.click` ngày 2026-10-02: homepage/JS/API HTTP 200, đủ 50 món, JS có sidebar mới. Sửa thêm virtual host backend Nginx (xóa default.conf từ image và dùng default_server) để API localhost/127.0.0.1 cùng hoạt động; `nginx -t` ở site/webserver và smoke cả 3 hostname pass. Không thay đổi dữ liệu DB.
- [x] **DOC-05 — Gom tài liệu và hướng dẫn triển khai từ GitHub**: chuyển 16 tài liệu dự án vào `doc/`, thêm mục lục `doc/README.md`, README root và `DEPLOY.md` hướng dẫn clone, hai file môi trường, tạo APP_KEY bằng Docker, Cloudflare, khởi tạo menu/admin, tích hợp ngoài, kiểm tra/cập nhật và bảo toàn dữ liệu. Giữ hướng dẫn agent tại vị trí tự nhận diện và dữ liệu SQL/XLSX trong `database/`. Bằng chứng: ngày 2026-10-02 kiểm tra 31 liên kết Markdown nội bộ, code fence của 20 tài liệu, Compose `config --quiet` bằng env mẫu và `git diff --check` đều pass; chỉ thay đổi tài liệu, không chạy lại ứng dụng hoặc triển khai lên domain.
- [x] **DOC-00 — Agent project guide và task tracker**: kiến trúc, module/API/schema/runtime, test map, rủi ro, backlog có acceptance criteria và quy tắc cập nhật đã được tổng hợp trong file này. Bằng chứng: `AGENTS.md`, audit source ngày 2026-09-03.
- [x] **DOC-04 — Báo cáo quản lý dự án và khởi tạo Taiga**: báo cáo Word 51 trang theo ba chương khởi tạo, triển khai và kết thúc, kế hoạch 6 người trong 8 tuần; tạo dự án Scrum riêng tư trên Taiga với 4 Epic, 20 story (82 điểm), 4 sprint, 5 task mẫu và 8 trang Wiki quản lý cùng trang tổng quan. Đã thêm 4 tài khoản Active, 2 thành viên chờ thông tin. Bằng chứng: `output/bao_cao_taiga/Bao_cao_Quan_ly_du_an_Smart_Drink_Taiga.docx`, `output/bao_cao_taiga/minh_chung/*`, https://tree.taiga.io/project/alisa12405-smart-drink-web-app/backlog; ngày 2026-10-01 đã cập nhật mục lục bằng Word và kiểm tra hình render đủ 51 trang. Chỉ hoàn tất hồ sơ và cấu hình quản lý; story giữ New, chưa chạy test ứng dụng hoặc nghiệm thu sản phẩm.
- [x] **DOC-03 — Tài liệu phân tích và thiết kế hệ thống**: bộ tài liệu Markdown theo hướng khảo sát/phân tích/thiết kế trước khi lập trình, dùng cửa hàng nhỏ Mộc Nhiên Coffee làm tình huống nghiên cứu, gồm phỏng vấn, 19 câu Google Forms, 31 UC con thuộc 10 nhóm, biểu đồ UC/trình tự/hoạt động/thành phần, kiến trúc, lớp/triển khai, cơ sở dữ liệu và API/UI/an toàn. Bằng chứng: `tai_lieu_phan_tich_thiet_ke_he_thong/*.md`; cập nhật Component Diagram theo bố cục mẫu ngày 2026-09-15; kiểm tra liên kết, code fence và whitespace đã pass.
- [x] **FOUND-01 — Docker production full stack**: Cloudflare Tunnel → static Vue/Nginx → Laravel Nginx/PHP-FPM, MySQL, Redis và queue worker; không publish service nội bộ, không bind mount source. Bằng chứng: `docker-compose.yml`, `docker/*`, `Makefile`, `doc/README-DOCKER.md`.
- [x] **DB-01 — Schema nghiệp vụ và Eloquent models**: 8 bảng nghiệp vụ gồm notifications, enum, quan hệ, casts, fillable, soft delete và constraints đã được hiện thực. Bằng chứng: `backend/database/migrations/*`, `backend/app/Models/*`, feature tests.
- [x] **DATA-01 — Factory/seeder demo**: customer/admin mẫu và danh mục 50 món từ `database/drinks_menu.xlsx` đã có; seeder đồng bộ theo tên và không xóa món ngoài danh mục. Bằng chứng: `backend/database/data/drinks_menu.csv`, `DatabaseSeeder`, `DrinkSeeder`, `MissingDrinkSeeder`, `UserFactory`, `DrinkFactory`.
- [x] **DATA-02 — SQL dump dữ liệu mẫu**: dump idempotent vẫn được giữ để nạp thủ công khi cần; production chỉ tự chạy migration, không import/seed lại lúc restart nên không ghi đè dữ liệu vận hành. Bằng chứng: `database/dump.sql`, `docker/php/entrypoint.sh`, `doc/README-DOCKER.md`.
- [x] **OPS-02 — Kiểm tra API key ngoài hệ thống**: script PHP không lộ secret kiểm tra OpenAI và OpenWeather/WeatherAPI theo provider đã chọn. Bằng chứng: `backend/scripts/check_api_keys.php`; 2026-10-01 chạy trong Docker, OpenAI và OpenWeather đều trả HTTP 200; `test_api.md` chỉ lưu kết quả đã làm sạch.
- [x] **UC-01 — Đăng ký/đăng nhập/đăng xuất/profile**: Sanctum token, API, Pinia và UI đã có. Bằng chứng: Auth controller/routes/store/views + `AuthTest`.
- [x] **UC-02A — Khai báo/cập nhật sở thích explicit**: 1 preference/user, defaults, tag/sugar/ice/allergy UI/API. Bằng chứng: Preference module + `PreferenceTest`.
- [x] **UC-02B — Tổng hợp profile text**: sở thích + lịch sử mua + rating cao, tránh dispatch khi text không đổi. Bằng chứng: `UserProfileTextService` + tests.
- [x] **UC-03 — Xem menu và lọc category**: public API/UI chỉ lấy available; guest xem menu, thời gian/thời tiết và gợi ý chung không cần đăng nhập. Bằng chứng: Drink module, context route, HomeView + tests.
- [x] **UC-05A — Giỏ hàng và tạo đơn cốt lõi**: customer/guest dùng chung giỏ và checkout; guest nhập tên, order lưu nullable user + customer name; quantity/sugar/ice/note/order type/occasion, transaction và price snapshot. Bằng chứng: Order module/cart/Checkout + `OrderTest`.
- [x] **UC-06 — Lịch sử/chi tiết/hủy đơn**: ownership và rule chỉ customer hủy pending. Bằng chứng: Order controller/UI/tests.
- [x] **UC-07A — Rating/feedback cốt lõi**: chỉ món thuộc order done, unique và khóa sau lần gửi đầu, list rating của chính user. Bằng chứng: Rating module/UI + `RatingTest`.
- [x] **UC-08A — Admin CRUD menu**: role guard, create/update/availability/soft delete, upload/replace ảnh và UI không hiện mã UC. Bằng chứng: Drink controller/admin routes/AdminMenu + `DrinkTest`.
- [x] **NOTIFY-01 — Thông báo đơn hàng online**: lưu database; chuông/panel/polling 10 giây/toast; admin nhận đơn mới, customer nhận đặt hàng thành công và trạng thái mới; ownership/read API. Bằng chứng: notification classes/controller/routes, `NotificationCenter.vue`, `NotificationTest`.
- [x] **UC-09 — Admin quản lý đơn**: list/filter/detail/pagination và state machine. Bằng chứng: Order controller/AdminOrders + `AdminOrderTest`.
- [x] **UC-10A — Báo cáo món bán chạy và tổng quan doanh thu**: chỉ đếm đơn `done`; lọc ngày; tổng doanh thu toàn khoảng lọc độc lập với giới hạn danh sách món; bảng món bán chạy kèm số lượng, doanh thu và rating. Ngày mặc định từ đầu tháng đến hiện tại, riêng ngày đầu tháng lấy từ đầu tháng trước. Bằng chứng: `ReportController`, `AdminReportsView`, `ReportTest`; ngày 2026-10-11 full PHPUnit Docker 87 test/362 assertion pass, gồm kiểm tra tổng doanh thu và date range; frontend lint và production build pass.
- [x] **AUTH-01 / UC-11 — Admin quản lý tài khoản**: tìm/lọc/phân trang; sửa tên/email/vai trò; kích hoạt/vô hiệu hóa; tài khoản inactive bị chặn đăng nhập và token bị thu hồi; bảo vệ admin hiện tại/admin active cuối cùng; không xóa cứng để giữ dữ liệu giao dịch. Bằng chứng: `AdminUserController`, `AdminUsersView`, migration `is_active`, `AdminUserTest`, SPEC và schema docs; ngày 2026-10-11 full PHPUnit Docker 87 test/362 assertion pass, Pint trên 15 file PHP thay đổi pass, frontend lint và production build pass.
- [x] **UI-01 — Design system và 10 màn hình**: Tailwind tokens/components dùng chung, responsive layout, customer/admin views; menu rộng tối đa 1800px, dùng thẻ lớn 3 cột trên màn rộng, ảnh trọn khung và phân trang 12 món/trang. Bằng chứng: `frontend/src`, `doc/UI_DESIGN_TEMPLATE.md`; 2026-10-11 frontend lint/build pass.

### 11.2 Ưu tiên P0 — cần làm để hoàn thành tính năng cốt lõi

- [x] **REC-01 — Chốt contract API recommendation**
  - Acceptance: có Request validate `lat/lon/occasion` (hoặc contract được chốt khác), Resource/JSON schema cho từng món + score + explanation, fallback schema giống success schema.
  - Acceptance: thêm route authenticated `GET /api/recommendations` và controller không chứa logic tích hợp chi tiết.
  - Bằng chứng: `GetRecommendationRequest`, `RecommendationResource`, `RecommendationController`, `routes/api.php`, `RecommendationTest`.
- [x] **REC-02 — Implement `EmbeddingService`**
  - Acceptance: gọi model embedding đã chốt qua config; timeout/retry/error handling; validate vector; cosine similarity xử lý vector rỗng, khác chiều, zero norm.
  - Acceptance: unit tests bao phủ cosine và failure paths; không log API key/input nhạy cảm.
  - Bằng chứng: `EmbeddingService`, `EmbeddingServiceTest`; HTTP được fake trong test.
- [x] **REC-03 — Hoàn thiện hai embedding jobs**
  - Acceptance: `UpdateDrinkEmbeddingJob` ghép `name + description + ingredients + tags`, ghi `description_embedding` nếu nguồn đổi.
  - Acceptance: `UpdateUserProfileEmbeddingJob` embed `profile_text`, ghi `profile_embedding`; retry/backoff/failed behavior rõ ràng.
  - Acceptance: sửa `DrinkController::update()` để thay đổi `description` cũng trigger job.
  - Bằng chứng: hai job queue `embeddings`, `DrinkController`, `EmbeddingJobTest`, command backfill.
- [x] **REC-04 — Implement `WeatherService`**
  - Acceptance: lấy weather/temperature theo lat/lon, cache theo tọa độ + time bucket khoảng 30 phút, timeout/fallback `null`, fake HTTP trong test.
  - Bằng chứng: `WeatherService`, `WeatherServiceTest`.
- [x] **REC-05 — Implement `RecommendationService` end-to-end**
  - Acceptance: chỉ món available; weather-aware pre-filter; fallback khi thiếu location/weather/vector/API.
  - Acceptance: cosine rank → top 10 → LLM structured re-rank top 5; không gửi toàn menu.
  - Acceptance: ghi `recommendation_logs` với context/candidate/final/explanation theo đúng thứ tự.
  - Bằng chứng: `RecommendationService`, `RecommendationReranker`, `RecommendationTest`; OpenAI lỗi vẫn trả fallback cùng schema. Ngày 2026-10-02: structured output bổ sung `summary` một câu dựa trên sở thích/ngữ cảnh và top ứng viên; `reason_summary` trả câu OpenAI hoặc câu dự phòng riêng, `RecommendationTest` 7 test/59 assertion, full backend suite 79 test/325 assertion và Pint pass; gọi OpenAI thật với 32,6°C trả câu về trời nóng, không lộ key.
- [x] **REC-06 — Nối recommendation vào frontend**
  - Acceptance: wrapper trong `services/api.js`; `RecommendationBanner`/Home hiển thị loading/error/fallback/results và cho thêm món vào cart.
  - Acceptance: xin vị trí là tùy chọn; từ chối vị trí vẫn có gợi ý rule-based.
  - Bằng chứng: `services/api.js`, `RecommendationBanner.vue`; context giờ/thời tiết/gợi ý chung hiển thị trước, top 5 chỉ tải khi bấm, có lý do tổng quát/từng món, popup đăng nhập/sở thích; frontend lint/build pass ngày 2026-10-01. Ngày 2026-10-02: gợi ý chung rút ngắn theo giờ/nhiệt độ, trình duyệt yêu cầu tọa độ mới; sau phản hồi người dùng, đã bỏ dòng chú thích cache thời tiết, dùng `meta.reason_summary` cho đoạn sau top 5 và chuyển badge cá nhân hóa tới đoạn đó; `docker compose build site` lint/build pass, đã cập nhật app/webserver/site, webserver/site healthy, domain trang/API HTTP 200 và JS mới không còn dòng chú thích.
- [x] **REC-07 — Test UC-04**
  - Acceptance: feature tests cho auth/validation/logging/ranking/fallback; unit tests services/jobs; external calls đều fake.
  - Acceptance: đo response time cục bộ và tránh N+1/call OpenAI lặp.
  - Bằng chứng: `RecommendationTest`, service/unit/job/order/admin-order tests; full suite 79/323 pass; smoke live một lần re-rank trả 5 món trong khoảng 5,4 giây.
  - Rate-limit: 5 request/phút theo user; UI đếm ngược theo `Retry-After`; test xác nhận request vượt ngưỡng nhận 429.
- [x] **OPS-01 — Bảo đảm queue worker chạy**
  - Acceptance: thêm worker process/service phù hợp Docker, health/restart policy, tài liệu command; chứng minh job thực sự được consume.
  - Bằng chứng: service `queue` healthy; backfill 50 món được consume đủ, 50 vector được ghi, Redis queue trống và failed job bằng 0.
- [x] **DOC-01 — Đồng bộ stack Laravel 13 và tài liệu triển khai**
  - Acceptance: chốt version mục tiêu; đồng bộ SPEC/README/Docker comments/composer.
  - Bằng chứng: `doc/SPEC_smart-drink-recommendation-app.md`, PHP Dockerfile, `doc/README-DOCKER.md`, `doc/CLOUDFLARE_DEPLOYMENT.md`; production chốt Laravel 13/PHP 8.3.

### 11.3 Ưu tiên P1 — hoàn thiện hợp đồng nghiệp vụ và độ tin cậy

- [x] **ORDER-01 — Chốt và triển khai size đồ uống**: đã hoàn thành cùng **SPEC-06** (`DrinkSize` S/M/L, `drinks.size_options`, `order_items.size`/`size_surcharge`, `OrderPricingService`, UI chọn size tại `DrinkDetailModal`/`CheckoutView`/`AdminMenuView` và hiển thị tại `AdminKdsView`). Bằng chứng: `OrderPricingTest`, PHPUnit **165 test / 1,717 assertion pass** ngày 2026-11-28.
- [x] **PROFILE-01 — Đồng bộ implicit profile sau đơn hàng**
  - Đã chốt đồng bộ khi đơn hàng chuyển sang trạng thái `done` (`OrderController::updateStatus()` + `DB::afterCommit`), loại đơn `cancelled` khỏi lịch sử `profile_text` và không dispatch job trùng khi nội dung không đổi.
  - Bằng chứng: `OrderController`, `UserProfileTextService`, `AdminOrderTest::test_completing_order_syncs_implicit_user_profile_without_duplicate_jobs` (2026-11-25).
- [x] **CONTEXT-01 — Ghi weather thật vào order context**
  - `OrderController::store()` tái dùng `WeatherService` (trước DB transaction, fallback `null` an toàn khi thiếu tọa độ hoặc provider lỗi) và ghi `weather`, `temperature`, `weather_captured_at` theo timezone cấu hình.
  - Bằng chứng: `OrderController`, `OrderTest::test_order_captures_real_weather_snapshot_when_coordinates_provided`, `OrderTest::test_order_still_succeeds_when_weather_provider_fails` (2026-11-25).
- [ ] **UC-10B — Vận hành báo cáo hiệu quả gợi ý**
  - Endpoint/UI/query đã có nhưng chưa có log thật từ UC-04.
  - Acceptance: dữ liệu từ REC-05 hiển thị đúng; chốt conversion là “tạo order” hay chỉ order `done`; test theo quyết định.
- [x] **TEST-01 — Khôi phục môi trường và chạy full verification**
  - Acceptance: PHP/Composer/Node/npm hoặc Docker hoạt động; migrate fresh seed; backend full suite, frontend lint/build đều pass; ghi kết quả mới vào mục 9.
  - Bằng chứng (SPEC-09): toàn bộ kiểm tra chạy trong Docker; PHPUnit 181 test / 1957 assertion pass, Pint 222 file pass, frontend lint + Vitest + build pass trong `docker compose build site admin-site`; E2E dùng SQLite migrate + seed sạch.
- [x] **TEST-02 — Thêm frontend tests**
  - Acceptance: setup Vitest + Vue Test Utils cho store/view quan trọng; E2E tối thiểu login → menu → checkout → history và admin flow, hoặc ghi rõ phạm vi test được chốt.
  - Bằng chứng (SPEC-09): Vitest 4 file / 25 test pass; Playwright `e2e/tests/` 4 passed (34.0s) với ảnh trong `e2e/screenshots/`; chạy tự động ở job `e2e` của `.github/workflows/ci.yml`.
- [x] **API-01 — Chuẩn hóa validation query admin reports/orders**
  - Acceptance: validate status/date range/positive limit/window; không truyền limit âm hoặc date lỗi xuống query builder; tests 422. *(Phần reports đã hoàn tất cùng SPEC-07 qua `ReportFilterRequest` & `RecommendationLogsFilterRequest`).*
  - Bằng chứng (SPEC-09): `AdminOrderIndexRequest` (`status` enum, `user_id`/`page` nguyên dương), `ShowRecommendationLogRequest` (`window_hours`), test 422 trong `AdminOrderTest`.
- [x] **PAGINATION-01 — Hỗ trợ đầy đủ lịch sử đơn ở frontend**
  - Acceptance: pagination UX + giữ rating map đúng giữa các trang + tests.
  - Bằng chứng (SPEC-09): `OrderHistoryView.vue` đọc `meta`, điều hướng Trước/Số trang/Sau, giữ `ratingsByKey` giữa các trang; `views/OrderHistoryView.spec.js` 6 test pass.

### 11.4 Ưu tiên P2 — bảo trì và mở rộng

- [x] **CLEAN-01 — Xóa scaffold/dev runtime không dùng**: đã xóa About/Hello/Welcome/icons/counter, Vite devtools, Docker Node dev service và phpMyAdmin khỏi stack production; frontend dùng `/api` cùng origin. Bằng chứng: `frontend/src`, `frontend/package.json`, `docker-compose.yml`; lint/build trong image site.
- [x] **DOC-02 — Viết README root chuẩn**: giới thiệu tổng quan hệ thống, kiến trúc container, tính năng chi tiết của 3 nhóm đối tượng, thông tin triển khai (tài khoản admin cấu hình cục bộ, không công khai credential thật), hướng dẫn khởi chạy nhanh và danh mục tài liệu liên kết. Bằng chứng: `README.md`.
- [x] **AUTH-02 — Chốt chiến lược token/session**: chọn multi-device; login/register giữ tối đa 5 token gần nhất cho mỗi surface (`auth:public`, `auth:admin`, `auth`) với tên token gắn thiết bị qua `AppSurface::tokenNameForDevice()`; logout chỉ xóa `currentAccessToken()`; vô hiệu hóa/hạ quyền vẫn thu hồi toàn bộ token. Bằng chứng: `AuthController::pruneExcessSurfaceTokens()`, `AuthTest`, `SurfaceIsolationTest`, `AdminUserTest` (SPEC-09).
- [x] **MEDIA-01 — Ảnh món upload**: Admin tải JPG/PNG/WebP tối đa 5 MB, file lưu trong `backend/storage/app/public/drinks`, thay ảnh dọn file cũ, Resource trả endpoint stream public và UI có preview. Bằng chứng: migration `image_path`, upload request/controller/routes, `AdminMenuView`, `DrinkTest`.
- [x] **UI-02 — Self-host hoặc fallback font**: bỏ Google Fonts khỏi `index.html`/CSS, self-host `@fontsource/be-vietnam-pro` + `@fontsource/plus-jakarta-sans` trong `frontend/src/main.js`. Bằng chứng: audit image `drink-app-site:latest` in `CLEAN_PUBLIC_BUNDLE`, `NO_GOOGLE_FONTS`, 27 file `.woff2` (SPEC-09).
- [x] **OBS-01 — Logging/monitoring tích hợp ngoài**: hoàn thành cùng **SPEC-08** (`AssignRequestId` gắn `X-Request-Id`, `ExternalCallLogger` log provider latency/fallback/status không lộ secret/PII, `LlmBudgetGuard` cảnh báo & hạ cấp khi vượt ngưỡng ngày, endpoint `GET /api/health`, `GET /api/admin/system/health` & `SystemHealthPanel.vue`; `ObservabilityHealthTest` & `LlmBudgetGuardTest` pass).
- [x] **PERF-01 — Cache menu/weather/recommendation có invalidation**: hoàn thành cùng **SPEC-08** (`DrinkCatalogCacheService` + `RecommendationCacheService` TTL 15 phút + `DrinkObserver` invalidation tự động + `?refresh=1` + `RedisNormalizedVectorIndex`; `VectorIndexTest` & `RecommendationCacheTest` pass).

## 12. Các lệch/rủi ro đã biết

1. **Production cần secret ngoài Git:** deploy yêu cầu token Cloudflare/root `.env` và `APP_KEY` ổn định trong `backend/.env`; không có secret mặc định dùng được.
2. **Backfill profile embedding người dùng hiện có:** `allergy_notes` đã được loại khỏi `profile_text` để bảo vệ quyền riêng tư và lọc cứng ở backend; cần chạy lại job/backfill `profile_embedding` cho các user thật hiện có trên production sau khi deploy.
3. **Latency LLM phụ thuộc provider:** smoke live khoảng 5,4 giây; timeout riêng đã tăng lên 15 giây và hệ thống vẫn fallback khi lỗi/chậm.
4. **~~Frontend UC-04 chưa có automated test~~ (đã xử lý SPEC-09):** `RecommendationBanner.spec.js` (6 test) và E2E-02 phủ luồng gợi ý.
5. **Hiệu quả recommendation chưa nghiệm thu bằng dữ liệu vận hành:** log API đã có, nhưng báo cáo cần lượt gợi ý và đơn hàng thật để đối chiếu conversion.
6. **Migration SPEC-01 chưa áp dụng lên MySQL production đang chạy:** hai migration mới (`drinks.allergens` kèm backfill và `user_preferences.avoid_allergens`) đã pass trên SQLite test; cần `docker compose up -d --build app queue webserver site` khi triển khai thực tế để chạy `php artisan migrate`.
9. **Schema phải tiếp tục được đồng bộ:** mọi migration/model mới cần cập nhật `doc/database/DATABASE_SCHEMA.md` và `doc/database/tables/*.md` trong cùng task.
10. **~~Frontend history mất phần sau trang 1~~ (đã xử lý SPEC-09):** `OrderHistoryView.vue` có điều hướng trang đầy đủ.
11. **~~Frontend không có automated tests~~ (đã xử lý SPEC-09):** Vitest 25 test + Playwright E2E 4 kịch bản + CI.
12. **Artefact tham khảo:** `template_frontend/` và `template_frontend.zip` chỉ là nguồn thiết kế, không được copy vào image production nhờ `.dockerignore`.
13. **Dev runtime phụ thuộc Docker:** Docker hoạt động và đã dùng để test/build; host không cần cài riêng PHP/Node.
14. **Auth client tin user cache:** route guard dùng `auth_user` trong localStorage; quyền thật vẫn được backend bảo vệ, nhưng UI có thể tạm hiển thị sai tới khi API trả 401/403.
15. **Report conversion cần định nghĩa:** query hiện coi bất kỳ order status nào trong window là conversion; cần xác nhận nghiệp vụ.
16. **Notification là near-real-time qua polling:** độ trễ tối đa khoảng 10 giây; nếu cần push tức thời ở quy mô lớn thì chuyển sang WebSocket/SSE và bổ sung hạ tầng broadcast.

## 13. Definition of Done chung

Một task chỉ chuyển sang `[x]` khi:

- Acceptance criteria đã đáp ứng; không còn TODO giả lập trong đường chạy của task.
- Validation, authorization, transaction/side effect đúng và có failure/fallback path.
- Backend có test cho happy path + permission/validation + edge case quan trọng.
- Frontend thay đổi đã lint/build; nếu là luồng chính, có test phù hợp hoặc ghi rõ debt.
- Migration tương thích MySQL Docker và test DB; có phương án rollback.
- Không lộ secret/PII trong code, log, fixture hoặc Markdown.
- SPEC/schema/API/UI docs và task tracker được cập nhật cùng code.
- `git diff` chỉ chứa file thuộc task và không ghi đè thay đổi của người khác.

## 14. Handoff template

```markdown
### TASK-ID — Tên task

- Status: DONE | PARTIAL | BLOCKED
- Changed: `path/to/file`, ...
- Behavior: mô tả ngắn hành vi mới
- Tests: lệnh + kết quả chính xác
- Docs/checklist: file/mục đã cập nhật
- Remaining risk: không có | mô tả cụ thể
```
