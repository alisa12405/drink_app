# Bảng `toppings`

## Mục đích

Quản lý danh mục topping phụ thu (Trân châu đen, Kem phô mai, Thạch dừa…) phục vụ khách chọn kèm đồ uống trong `DrinkDetailModal` và đồng bộ cảnh báo dị ứng `AllergenTag` (SPEC-06 + SPEC-01).

## Cấu trúc bảng

| Cột | Kiểu | Null | Default | Ràng buộc | Mô tả |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK | Khoá chính |
| `name` | VARCHAR(100) | NO | | | Tên topping hiển thị |
| `price` | DECIMAL(10,2) | NO | | | Phụ thu mỗi ly (VNĐ) |
| `allergens` | JSON | YES | NULL | | Mảng `AllergenTag` (`dairy`, `caffeine`, `nuts`, `soy`, `gluten`) |
| `is_available` | BOOLEAN / TINYINT(1) | NO | `true` | | Còn hàng phục vụ |
| `created_at` | TIMESTAMP | YES | NULL | | |
| `updated_at` | TIMESTAMP | YES | NULL | | |
| `deleted_at` | TIMESTAMP | YES | NULL | INDEX | Soft delete bảo toàn đối soát lịch sử |

## Quan hệ & Dữ liệu mẫu

- Được snapshot cứng (`id`, `name`, `price`) vào `order_items.toppings_snapshot` khi tạo đơn.
- Mỗi dòng `order_items` cho phép tối đa `3` topping khác nhau.
- `ToppingSeeder` seed idempotent 8 topping mẫu (`Trân châu đen`, `Trân châu trắng`, `Kem phô mai`, `Thạch dừa`, `Thạch vải`, `Pudding trứng`, `Thạch cà phê`, `Hạnh nhân lát rang`).
