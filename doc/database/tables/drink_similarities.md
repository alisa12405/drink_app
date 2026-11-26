# Bảng `drink_similarities`

Lưu ma trận tương đồng Item-Item Collaborative Filtering tính offline từ các đơn hàng hoàn tất (`orders.status = 'done'`) bởi command `php artisan recommendations:compute-signals` (SPEC-02).

## Cấu trúc cột

| Cột | Kiểu | Ràng buộc | Mô tả |
|---|---|---|---|
| `id` | `bigint unsigned` | `PK`, `AUTO_INCREMENT` | Khóa chính |
| `drink_id` | `bigint unsigned` | `FK → drinks.id` (`CASCADE`) | Món nguồn |
| `similar_drink_id` | `bigint unsigned` | `FK → drinks.id` (`CASCADE`) | Món thường được đặt cùng / tương đồng |
| `score` | `decimal(6,4)` | `NOT NULL` | Điểm đồng xuất hiện Cosine-Lift chuẩn hóa $[0, 1]$ |
| `co_order_count` | `int unsigned` | `NOT NULL`, default `0` | Số rổ khách hàng/đơn hàng đồng xuất hiện |
| `computed_at` | `timestamp` | `NULL` | Thời điểm tính toán gần nhất |

## Chỉ mục

- `UNIQUE (drink_id, similar_drink_id)`: mỗi cặp món có hướng chỉ lưu duy nhất 1 dòng.
- `INDEX (drink_id, score)`: tối ưu truy vấn runtime `scoresForUser()` và `GET /api/drinks/{drink}/related` (`< 5ms`).

## Quy tắc vận hành

- Mỗi món lưu tối đa `top_k_per_drink` (mặc định `10`, cấu hình tại `config/recommendation.php`) món tương đồng cao nhất → tối đa ~500 dòng cho thực đơn 50 món.
- Tính lại toàn bộ bảng trong DB transaction (idempotent, an toàn khi DB chưa có đơn hàng) thông qua `php artisan recommendations:compute-signals` hoặc Laravel Scheduler hằng ngày lúc `02:00`.
