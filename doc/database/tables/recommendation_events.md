# Bảng `recommendation_events`

## Mục đích

Ghi nhận chi tiết tương tác của người dùng (`click`, `add_to_cart`) trên danh sách Top 5 gợi ý trong từng phiên (`recommendation_logs`), phục vụ đo lường **CTR (Click-Through Rate)** và **Add-to-Cart Rate** theo từng chiến lược và nhóm A/B testing (`SPEC-03`).

## Cấu trúc bảng

| Cột | Kiểu | Null | Default | Ràng buộc | Mô tả |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK | Khóa chính |
| `recommendation_log_id` | BIGINT UNSIGNED | NO | | FK → `recommendation_logs.id` (`CASCADE`) | Phiên gợi ý tương ứng |
| `user_id` | BIGINT UNSIGNED | NO | | FK → `users.id` (`CASCADE`) | Người dùng tương tác |
| `drink_id` | BIGINT UNSIGNED | NO | | FK → `drinks.id` (`CASCADE`) | Món được tương tác (thuộc `final_ranked_ids`) |
| `event_type` | VARCHAR(30) | NO | | `click` \| `add_to_cart` | Loại sự kiện tương tác |
| `rank_position` | TINYINT UNSIGNED | NO | | `1..5` | Vị trí món trong Top 5 tại thời điểm tương tác |
| `created_at` | TIMESTAMP | YES | NULL | INDEX | Thời điểm ghi nhận (append-only, không có `updated_at`) |

## Index & Constraints

- `UNIQUE rec_events_idempotent_unique (recommendation_log_id, user_id, drink_id, event_type)`: bảo đảm ghi nhận idempotent nếu người dùng bấm nhiều lần trên cùng món và cùng phiên gợi ý (`201 Created` lần đầu, `200 OK` các lần lặp lại).
- `INDEX rec_events_log_type_index (recommendation_log_id, event_type)`: tối ưu truy vấn tổng hợp CTR và Add-to-Cart cho báo cáo `GET /api/admin/reports/ab-comparison`.
- `INDEX created_at`: hỗ trợ thống kê theo khoảng thời gian.

## Quan hệ (Relationships)

| Quan hệ | Bảng liên quan | Loại |
|---|---|---|
| `belongsTo` | `recommendation_logs` | N – 1 |
| `belongsTo` | `users` | N – 1 |
| `belongsTo` | `drinks` | N – 1 |
