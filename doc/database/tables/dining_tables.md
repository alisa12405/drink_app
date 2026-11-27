# Bảng `dining_tables`

## Mục đích

Lưu danh sách bàn phục vụ tại quán và hỗ trợ luồng đặt món qua mã QR tại bàn (`?table=B01` — SPEC-05).

## Cấu trúc bảng

| Cột | Kiểu | Null | Default | Ràng buộc | Mô tả |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK | Khoá chính |
| `code` | VARCHAR(20) | NO | | UNIQUE | Mã bàn in hoa (VD: `B01`, `B02`, `T2-01`) |
| `name` | VARCHAR(100) | NO | | | Tên hiển thị tại quầy và banner khách (VD: `Bàn 01 - Tầng 1`) |
| `capacity` | TINYINT UNSIGNED | NO | `4` | | Số chỗ ngồi của bàn (`1..30`) |
| `is_active` | BOOLEAN / TINYINT(1) | NO | `true` | | Cho phép quét QR đặt món tại bàn này |
| `created_at` | TIMESTAMP | YES | NULL | | |
| `updated_at` | TIMESTAMP | YES | NULL | | |

## Quan hệ (Relationships)

| Quan hệ | Bảng liên quan | Loại |
|---|---|---|
| `hasMany` | `orders` | 1 – N (`orders.dining_table_id` dùng `ON DELETE SET NULL`) |

## Seeder mẫu (`DiningTableSeeder`)

- Seeder idempotent (`firstOrCreate` theo `code`) khởi tạo sẵn 10 bàn (`B01`–`B06` tại Tầng 1, `B07`–`B10` tại Tầng 2) phục vụ demo và in mã QR hàng loạt tại `/admin/tables`.

## Business rules liên quan

- `code` được chuẩn hóa chữ in hoa và chỉ chấp nhận 2–20 ký tự `[A-Z0-9_-]`.
- API public `GET /api/tables/{code}` chỉ trả về bàn có `is_active = true`; bàn bị tắt hoặc không tồn tại trả `404`.
- Không cho xoá bàn (`422`) khi bàn đang có đơn ở trạng thái `pending` hoặc `confirmed`. Khi xoá bàn không còn đơn hoạt động, các đơn cũ giữ nguyên snapshot `table_label` và `orders.dining_table_id` trở về `NULL`.
