# Báo cáo Kiểm thử Tải (Load Test Report) — SPEC-09

- **Ngày thực hiện:** `2026-11-29`
- **Môi trường thử nghiệm cô lập (`drink-app-perf`):** `perf/docker-compose.perf.yml`
  - **Application / Nginx:** Nginx 1.27 Alpine + PHP 8.3 FPM (`pm = dynamic`, `pm.max_children = 40`, `pm.start_servers = 8`, `pm.min_spare_servers = 5`, `pm.max_spare_servers = 16`, `pm.max_requests = 500`, `listen.backlog = 2048`), `REDIS_PERSISTENT=true`, `VECTOR_DRIVER=php_redis`, `OPENAI_API_KEY=""` (deterministic fallback), `CONTEXT_RATE_LIMIT_PER_MINUTE=100000`, `ORDER_RATE_LIMIT_PER_MINUTE=100000`, `RECOMMENDATION_RATE_LIMIT_PER_MINUTE=5`.
  - **Database / Cache:** MySQL 8 (`tmpfs`) + Redis 7 (`tmpfs`), dữ liệu khởi tạo qua `perf/seed_perf.php` (menu + 30 customer token cho `order-burst` + user rate-limit `perf-ratelimit@example.com`).
  - **Engine:** `grafana/k6` chạy nội bộ trong Docker network `perf-net`, không chạm tới MySQL live (`drink-app-mysql`).

---

## 1. Tổng hợp kết quả đạt được (Run chính thức)

| Kịch bản (`perf/k6/*.js`) | Thời lượng & VUs | Thông lượng | Lỗi (`http_req_failed`) | Latency (`med` / `p95` / `max`) | Ngưỡng SPEC-09 & Kết quả |
|---|---|---:|---:|---:|---|
| **1. `menu-browse.js`** (`GET /api/drinks` + `GET /api/recommendation-context`) | `2m00.1s`, stages `50 → 100 → 200 → 0` VUs | **101,632 req** (**846.00 RPS**, 50,816 iters) | **0 / 101,632 (0.00%)** | `8.06 ms` / **`23.36 ms`** / `82.27 ms` (`avg=10.22ms`) | `p95 < 300ms`, `fail < 1%` → **PASS** (`checks 152,448 / 152,448`) |
| **2. `order-burst.js`** (`POST /api/orders` + `Idempotency-Key` trên 30 user) | `1m00.1s`, constant `30` VUs | **13,168 đơn** (**218.99 đơn/s**) | **0 / 13,168 (0.00%)** | `34.24 ms` / **`60.99 ms`** / `110.47 ms` (`avg=36.02ms`) | `p95 < 500ms`, `fail < 1%` → **PASS** (`checks 13,168 / 13,168`) |
| **3. `recommendation-load.js` — Cache HIT** (`GET /api/recommendations`) | `15s` @ `10` VUs (`cache_hit_burst`) | **9,493 req** (tổng suite 9,522 req, **428.69 RPS**) | **0% lỗi ngoài dự kiến** (`9,493 / 9,493` `X-Cache: HIT`) | `15.36 ms` / **`18.76 ms`** / `34.61 ms` (`avg=15.64ms`) | `p95 < 200ms`, `HIT rate 100.00%` → **PASS** |
| **3b. `recommendation-load.js` — Cache MISS** (`?refresh=1`) | `20` iters (`cache_miss_warmup_and_measure`) | **20 req** (`20 / 20` `X-Cache: MISS`) | **0 / 20** | `23.86 ms` / **`29.06 ms`** / `32.13 ms` (`avg=24.17ms`) | Warm-up & vector index fallback pass |
| **3c. `recommendation-load.js` — Rate Limit (`429`)** (`perf-ratelimit@example.com`) | `8` iters liên tiếp | `5` × `HTTP 200` + `3` × `HTTP 429` | Expected `3 / 8` (`37.50%`) kèm header `Retry-After` | — | Kiểm chứng throttle 5 req/phút/user → **PASS** (`8/8` checks) |

> **Ghi chú:** Tổng số HTTP request toàn suite `recommendation-load.js` là `9,522` req (`checks 19,042 / 19,042` = `100.00%`); `3` phản hồi `429` có chủ đích từ kịch bản 3c làm metric thô `http_req_failed` đạt `3 / 9,522` (`0.03%`). Ngoài ra, một lượt spike test cố định `200 VUs` trong `25s` trên `/api/drinks` + `/api/recommendation-context` đạt **40,292 req** (**1,597.52 RPS**), `0.00%` lỗi, `p95 = 53.55 ms`.

---

## 2. Kiểm tra toàn vẹn dữ liệu SQL (`order-burst`)

Truy vấn đối soát trực tiếp trên `perf-db` ngay sau `order-burst.js`:

- `total_orders = 13168` — khớp 100% với bộ đếm `orders_created_201 = 13168` từ k6 (`0` đơn mất, `0` đơn trùng lặp nhờ `Idempotency-Key`, `0` deadlock).
- `mismatched_orders = 0` — tổng `orders.total_price` khớp tuyệt đối với `SUM(order_items.subtotal)` trên toàn bộ 13,168 đơn.
- `sum_orders_total = 1385413000.00` (VNĐ).

---

## 3. Quá trình phát hiện & xử lý nút thắt cổ chai (Bottleneck Analysis)

Trong quá trình chạy thực tế SPEC-09, load test đã bộc lộ **3 nút thắt hạ tầng/middleware** và toàn bộ đã được khắc phục trong mã nguồn production:

1. **PHP-FPM Worker Pool mặc định quá nhỏ (`pm.max_children = 5`) & Middleware Priority (`auth.optional` vs `throttle`):**
   - *Hiện tượng (Run 1):* Khi tăng tải lên 150–200 VUs, `GET /api/drinks` phát sinh ~25% request lỗi do cạn worker PHP-FPM, còn `context` bị chặn ở `20,002` request bởi ngưỡng rate-limit cũ (10k/phút); đồng thời `POST /api/orders` bị chặn ở ngưỡng `5,001` request do `AuthenticateSanctumIfPresent` (`auth.optional`) chạy **sau** `ThrottleRequests`, khiến cả 30 customer có Bearer token bị gộp chung vào một rate-limit bucket theo IP của Docker gateway.
   - *Khắc phục:* Tạo `docker/php/zz-fpm-pool.conf` (`pm.max_children = 40`, `pm.start_servers = 8`, `pm.min_spare_servers = 5`, `pm.max_spare_servers = 16`, `pm.max_requests = 500`, `listen.backlog = 2048`), đăng ký `prependToPriorityList(ThrottleRequests::class, AuthenticateSanctumIfPresent::class)` trong `backend/bootstrap/app.php`, và cấu hình hóa `api-context` / `api-orders` trong `config/recommendation.php` + `AppServiceProvider.php`.

2. **Cạn kiệt Ephemeral Ports (`TIME_WAIT`) kết nối Redis dưới tải cao (`REDIS_PERSISTENT=false`):**
   - *Hiện tượng (Run 2):* Sau khi mở rộng PHP-FPM lên 40 worker, `menu-browse` ở ngưỡng 200 VUs chạy ~20 giây thì phát sinh `RedisException: Cannot assign requested address` do mỗi request tạo kết nối TCP ngắn tới Redis, tích tụ ~28,000 socket `TIME_WAIT` lấp đầy dải cổng ephemeral của container (`32768-60999`).
   - *Khắc phục:* Bật `REDIS_PERSISTENT: "${REDIS_PERSISTENT:-true}"` cho các service `app` và `app-admin` trong `docker-compose.yml` để tái sử dụng kết nối Redis giữa các request trong cùng worker PHP-FPM. Sau khi bật, Run 3 đạt **0.00% lỗi** trên toàn bộ `101,632` request browse, `13,168` đơn tạo mới và `9,493` recommendation cache HIT.

3. **Artifact kết quả thô:**
   - `perf/results/menu-browse-summary.json`
   - `perf/results/order-burst-summary.json`
   - `perf/results/recommendation-load-summary.json`
