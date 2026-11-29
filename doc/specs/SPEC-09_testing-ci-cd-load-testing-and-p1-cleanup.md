# SPEC-09: Kiểm thử Toàn diện (Vitest + Playwright E2E), CI/CD, Load Testing (k6) & Dọn nợ Kỹ thuật P1

> **Trạng thái:** `DONE` — Ngày hoàn tất: `2026-11-29` (xem mục 5)  
> **Mức ưu tiên:** `P1/P2 — Bắt buộc cho chương Kiểm thử & Đảm bảo chất lượng của Đồ án Tốt nghiệp`  
> **Liên kết backlog hiện có:** `TEST-01`, `TEST-02`, `API-01`, `PAGINATION-01`, `AUTH-02`, `UI-02` trong `AGENTS.md`  
> **Giá trị khi bảo vệ đồ án:** Khép kín toàn bộ kim tự tháp kiểm thử (Unit → Feature → Frontend Component → E2E Browser → Load Test k6), tự động hóa bằng GitHub Actions CI, dọn sạch toàn bộ nợ kỹ thuật P1 đã ghi nhận trong `AGENTS.md`, và cung cấp biểu đồ hiệu năng chịu tải thực tế cho quyển báo cáo.

---

## 1. Hiện trạng & Khoảng trống QA

Theo mục 10 và mục 11.3 trong `AGENTS.md`:
1. **Frontend chưa có automated test nào (`TEST-02`):** `frontend/package.json` mới chỉ có ESLint + Vite build, chưa có Vitest hay E2E browser test.
2. **Chưa có CI/CD Pipeline:** Kiểm tra code (Pint, PHPUnit, ESLint, Build) đang phải chạy thủ công.
3. **Chưa có kiểm thử tải (Load / Stress Testing):** Chưa có số liệu đo đạc khả năng chịu tải đồng thời (50–200 concurrent users) cho các API quan trọng.
4. **Các món nợ kỹ thuật P1 còn tồn đọng:**
   - `PAGINATION-01`: `OrderHistoryView.vue` chỉ hiển thị trang 1 (10 đơn đầu tiên) dù API `GET /api/orders/history` có phân trang đầy đủ.
   - `API-01`: `ReportController` và `OrderController::adminIndex` chưa validate chặt query params (`from > to`, `limit <= 0`, `status` không hợp lệ).
   - `AUTH-02`: Login/logout hiện thu hồi toàn bộ token (`$user->tokens()->delete()`), khiến đăng nhập trên điện thoại làm văng phiên trên laptop (gây bất tiện khi demo đa thiết bị!).
   - `UI-02`: Google Fonts phụ thuộc mạng ngoài; cần fallback hoặc self-host font (`@fontsource/be-vietnam-pro`, `@fontsource/plus-jakarta-sans`) để demo offline vẫn hiển thị tiếng Việt chuẩn 100%.
   - Hai file test skeleton `ExampleTest.php` và `Unit/ExampleTest.php` vẫn còn nằm trong backend.

---

## 2. Yêu cầu Chi tiết theo 4 Hạng mục

### 2.1. Dọn nợ Kỹ thuật P1 (Quick Wins bắt buộc)

1. **`PAGINATION-01` — Phân trang đầy đủ Lịch sử đơn hàng:**
   - Cập nhật `OrderHistoryView.vue` đọc `meta.current_page`, `meta.last_page`, `meta.total` từ `GET /api/orders/history?page=N`.
   - Thêm thanh điều hướng trang (Trước / Số trang / Sau) kèm giữ đúng trạng thái `ratingsMap` xuyên suốt các trang.
2. **`API-01` — Chuẩn hóa Form Request cho Query Params:**
   - Tạo `AdminOrderIndexRequest`, `ReportFilterRequest`, `BestSellingReportRequest`, `RecommendationEffectivenessRequest`.
   - Validate: `from` (`date`), `to` (`date|after_or_equal:from`), `limit` (`integer|min:1|max:2000`), `window_hours` (`integer|min:1|max:720`), `status` (`Rule::enum(OrderStatus::class)`), `user_id` (`integer|min:1`). Trả `422` chuẩn Laravel khi sai.
3. **`AUTH-02` — Chuyển sang Multi-Device Session an toàn:**
   - Khi `login`: tạo token mới (có gắn tên thiết bị/user-agent rút gọn), **không** xóa token của thiết bị khác; giới hạn tối đa 5 token gần nhất/user để tránh rác DB.
   - Khi `logout`: chỉ xóa `currentAccessToken()`.
   - Khi Admin vô hiệu hóa tài khoản (`is_active = false`) hoặc đổi mật khẩu: vẫn xóa **toàn bộ** token của user đó.
4. **`UI-02` — Self-host Font tiếng Việt:**
   - Cài `@fontsource/be-vietnam-pro` và `@fontsource/plus-jakarta-sans` vào bundle Vue build để trang web hiển thị chuẩn tiếng Việt ngay cả khi mất Internet/chặn Google Fonts trong mạng trường học.
5. **Xóa 2 file skeleton `ExampleTest.php`** để bảng thống kê PHPUnit test suite hoàn toàn là test nghiệp vụ thật.

### 2.2. Kiểm thử Frontend (Vitest + Vue Test Utils) & E2E (Playwright)

1. **Vitest Unit & Component Tests (`frontend/src/__tests__/`):**
   - `stores/cart.spec.js`: thêm/sửa/xóa item, tách đúng item khác đường/đá/size/topping, tính tổng tiền, lưu/khôi phục `localStorage`.
   - `stores/auth.spec.js`: login/logout, khôi phục phiên, guard theo role.
   - `components/RecommendationBanner.spec.js`: trạng thái Guest (mời đăng nhập), trạng thái loading, hiển thị Top 5 + lý do, đếm ngược `429 Retry-After`, thêm món vào giỏ.
   - `views/OrderHistoryView.spec.js`: chuyển trang phân trang, khóa form rating sau khi gửi đánh giá.
   - Script trong `frontend/package.json`: `"test": "vitest run"`, `"test:coverage": "vitest run --coverage"`.

2. **Playwright E2E Tests (`e2e/` ở root repo):**
   Tối thiểu **4 kịch bản End-to-End** chạy thật trên trình duyệt Chromium (dùng API thật trên test stack hoặc seeded Docker stack):
   - **E2E-01 (Guest Flow):** Mở trang chủ → lọc danh mục → tìm món → thêm giỏ → Checkout bằng tên khách vãng lai → nhận mã đơn thành công.
   - **E2E-02 (Customer Core + AI Flow):** Đăng nhập → cập nhật sở thích & dị ứng → gọi gợi ý AI → thêm món từ gợi ý vào giỏ → đặt hàng → xem lịch sử đơn → hủy đơn `pending`.
   - **E2E-03 (Admin Operations Flow):** Đăng nhập Admin → tạo món mới → xác nhận & hoàn tất đơn hàng → kiểm tra báo cáo doanh thu cập nhật.
   - **E2E-04 (Rating & Lock Flow):** Customer đăng nhập → đánh giá đơn `done` → reload trang xác nhận form đánh giá đã khóa.

### 2.3. GitHub Actions CI Pipeline (`.github/workflows/ci.yml`)
Tự động kích hoạt trên `push` và `pull_request` vào nhánh `main` / `fix`:
- **Job 1 — Backend Quality & Tests:** PHP 8.3 → `composer install` → `./vendor/bin/pint --test` → `./vendor/bin/phpunit` (SQLite in-memory, fail nếu có bất kỳ lỗi nào).
- **Job 2 — Frontend Quality & Tests:** Node 22 → `npm ci` → `npm run lint` → `npm run test` (Vitest) → `npm run build`.
- **Job 3 — Docker Build Smoke Check:** `docker compose config --quiet` (với file `.env.example`) và build kiểm tra Dockerfile không lỗi cú pháp.

### 2.4. Load Testing & Performance Benchmark (`perf/k6/`)
Viết 3 kịch bản **k6** chạy trong container `grafana/k6` (không cần cài k6 lên máy host):

1. `perf/k6/menu-browse.js`: Giả lập `50 → 100 → 200 VUs` duyệt menu (`GET /api/drinks`, `GET /api/recommendation-context`) trong 2 phút.
   - Ngưỡng đạt (*Threshold*): `http_req_failed < 1%`, `p(95) < 300ms`.
2. `perf/k6/order-burst.js`: Giả lập giờ cao điểm buổi trưa `30 VUs` đồng thời tạo đơn (`POST /api/orders`) và kiểm tra tính nhất quán DB (không lỗi deadlock, tổng doanh thu khớp 100%).
   - Ngưỡng đạt: `http_req_failed < 1%`, `p(95) < 500ms`.
3. `perf/k6/recommendation-load.js`: Đo hiệu năng `GET /api/recommendations` ở 2 kịch bản:
   - Cache HIT (SPEC-08) vs Cache MISS (Hybrid No-LLM / Mocked LLM) + xác minh rate-limiter `429` hoạt động chính xác dưới tải cao.
- Lưu kết quả đo đạc (summary JSON + bảng số liệu Markdown) vào `doc/experiments/load_test_report.md` để trích dẫn vào quyển báo cáo.

---

## 3. Kế hoạch Kiểm thử & Acceptance Criteria

- **Backend:** 100% PHPUnit tests (kể cả test mới cho `API-01`, `AUTH-02`) pass; `./vendor/bin/pint --test` pass 0 lỗi.
- **Frontend:** `npm run lint`, `npm run test` (Vitest >= 20 test cases bao phủ store + components trọng yếu), và `npm run build` đều pass; kiểm tra tắt mạng DevTools vẫn render đúng font tiếng Việt.
- **E2E:** 4/4 luồng Playwright pass và chụp được screenshot/video minh chứng lưu làm phụ lục báo cáo.
- **CI:** GitHub Actions xanh toàn bộ 3 jobs.
- **Load Test:** Có báo cáo số liệu `RPS`, `p50`, `p95`, `p99`, `error_rate` cho cả 3 kịch bản k6.

---

## 4. Câu hỏi mở cần chốt trước khi lập trình

1. **Phạm vi E2E trong CI:** Chạy Playwright E2E ở local trước khi release (cho nhẹ CI miễn phí) hay chạy tự động luôn trong GitHub Actions bằng SQLite + `php artisan serve`?
2. **Chiến lược `AUTH-02`:** Xác nhận chuyển sang **Multi-device** (cho phép tối đa 5 phiên đăng nhập đồng thời trên điện thoại + laptop) để thuận tiện demo cùng lúc 2 thiết bị trong buổi bảo vệ (phối hợp với SPEC-05)?

**Quyết định đã chốt:**
1. Chạy Playwright E2E **trực tiếp trong GitHub Actions** (`ubuntu-latest`, miễn phí) bằng SQLite seed + `php artisan serve` + 2 bản `vite preview` (Public + Admin), `OPENAI_API_KEY=""`, `QUEUE_CONNECTION=database` → chi phí \$0.
2. **Multi-device đã xác nhận:** tối đa **5 token gần nhất cho mỗi surface** (`auth:public`, `auth:admin`, `auth`), nên đăng nhập trên điện thoại không làm văng phiên laptop hay phiên Cổng Quản trị Local; `logout` chỉ thu hồi `currentAccessToken()`; vô hiệu hóa/hạ quyền tài khoản vẫn thu hồi toàn bộ token trên cả 2 surface.

---

## 5. Kết quả hiện thực & Bằng chứng (2026-11-29)

### 5.1. Dọn nợ kỹ thuật P1/P2
- **`AUTH-02`:** `AppSurface::tokenNameForDevice()` (tên token gồm prefix surface + thiết bị/user-agent rút gọn, tối đa 120 ký tự); `AuthController` giữ `MAX_TOKENS_PER_SURFACE = 5` qua `pruneExcessSurfaceTokens()`; `logout()` chỉ xóa token hiện tại.
- **`API-01`:** `AdminOrderIndexRequest` (validate `status` theo `OrderStatus`, `user_id`/`page` nguyên dương) và `ShowRecommendationLogRequest` (`window_hours`) thay validation inline; phần reports đã có từ SPEC-07.
- **`PAGINATION-01`:** `OrderHistoryView.vue` đọc `meta` (`current_page`, `last_page`, `total`), thanh `<nav aria-label="Phân trang lịch sử đơn hàng">`, giữ `ratingsByKey` giữa các trang và tự lùi trang khi trang hiện tại rỗng.
- **`UI-02`:** bỏ Google Fonts khỏi `index.html`/CSS, self-host `@fontsource/be-vietnam-pro` + `@fontsource/plus-jakarta-sans` import trong `main.js`.
- Giỏ hàng lưu bền `localStorage` (`smart_drink_cart_v1`) và tự phục hồi khi JSON hỏng.
- Xóa `tests/Feature/ExampleTest.php` và `tests/Unit/ExampleTest.php`.
- Rate limit cấu hình được: `CONTEXT_RATE_LIMIT_PER_MINUTE` (mặc định 60) và `ORDER_RATE_LIMIT_PER_MINUTE` (mặc định 10) qua limiter `api-context`, `api-orders`; `auth.optional` được ưu tiên chạy trước `ThrottleRequests` để key rate-limit theo user.
- Hạ tầng: `docker/php/zz-fpm-pool.conf` (`pm.max_children = 40`, `listen.backlog = 2048`) và `REDIS_PERSISTENT=true` cho `app`/`app-admin` (khắc phục nút thắt phát hiện bởi k6).

### 5.2. Kết quả kiểm thử
| Hạng mục | Kết quả |
|---|---|
| Backend PHPUnit (image `drink-app-app:latest`) | **OK (181 tests, 1957 assertions)** |
| Laravel Pint `--test` | **PASS 222 files** |
| Frontend Oxlint + ESLint | 0 lỗi / 0 cảnh báo (64 files) |
| Vitest (`frontend/src/__tests__/`) | **4 files / 25 tests passed** (cart 7, auth 6, RecommendationBanner 6, OrderHistoryView 6) |
| Vite build + audit bundle public | `CLEAN_PUBLIC_BUNDLE`, `NO_GOOGLE_FONTS`, 27 file `.woff2` self-host |
| Playwright E2E (`e2e/tests/`, Chromium) | **4 passed (34.0s)**; ảnh minh chứng trong `e2e/screenshots/` |
| GitHub Actions (`.github/workflows/ci.yml`) | 4 job miễn phí `backend`, `frontend`, `e2e`, `docker-smoke`; `docker compose --env-file .env.example config --quiet` exit 0 |
| k6 load test | Xem `doc/experiments/load_test_report.md`: `menu-browse` 101,632 req, 846.00 RPS, 0.00% lỗi, p95 23.36 ms; `order-burst` 13,168 đơn, 0.00% lỗi, p95 60.99 ms, SQL lệch 0; `recommendation-load` Cache HIT p95 18.76 ms (100% HIT) vs MISS p95 29.06 ms, rate-limit 5×200 + 3×429 kèm `Retry-After` |

> Ghi chú: Docker frontend build chạy `npm run lint && npm run test && npm run build`, nên mọi image `site`/`admin-site` đều phải qua Vitest.

### 5.3. Triển khai live (2026-11-29)
- `docker compose up -d --build app app-admin queue scheduler reverb site admin-site` + `restart webserver webserver-admin`, **không** chạy `migrate:fresh` và không tác động dữ liệu MySQL: 12/12 container Up (healthcheck đạt ở các service có healthcheck).
- Public `https://drinks.hmmh.click`: `/api/health`, `/`, `/api/drinks` trả `200`; `/api/admin/orders` trả `404`; HTML và CSS không chứa `fonts.googleapis.com`, CSS tham chiếu 27 file `.woff2` và file font self-host trả `200`.
- Admin `http://127.0.0.1:8088`: `/`, `/api/health` trả `200`; `/api/admin/orders` khi chưa đăng nhập trả `401`.
- Container `drink-app-php`: `pm.max_children = 40`, `listen.backlog = 2048`, `REDIS_PERSISTENT=true`.
