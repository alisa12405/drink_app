# Changelog

Tất cả các thay đổi đáng chú ý của dự án **Smart Drink** được ghi nhận tại tài liệu này.

Định dạng tuân theo [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) và quy ước đánh số phiên bản [Semantic Versioning](https://semver.org/).

---

## [1.0.0] - 2026-11-25

Phiên bản ổn định đầu tiên (**Production Baseline v1.0.0**) đóng gói từ nhánh `staging`, hoàn thiện toàn bộ các use case cốt lõi (UC-01 đến UC-11), hệ thống gợi ý cá nhân hóa dùng AI, hạ tầng Docker production và bộ giao diện mới — làm mốc chuẩn trước khi nâng cấp lên phiên bản **2.0**.

### Added

#### Xác thực & Phân quyền (UC-01, UC-11)
- Đăng ký, đăng nhập, đăng xuất và xem hồ sơ bằng Laravel Sanctum Bearer Token.
- Hỗ trợ 3 vai trò người dùng: `guest` (khách vãng lai), `customer` (khách hàng), `admin` (quản trị viên).
- Quản lý tài khoản cho Admin (`/admin/users`): tìm kiếm, lọc theo vai trò/trạng thái, chỉnh sửa thông tin, bật/tắt kích hoạt (`is_active`), thu hồi token ngay khi vô hiệu hóa và bảo vệ admin đang đăng nhập / admin active cuối cùng.

#### Sở thích cá nhân & Hồ sơ ngữ nghĩa (UC-02)
- Khai báo và cập nhật sở thích 1-1 (`user_preferences`): mức đường/đá mặc định, tag hương vị yêu thích và ghi chú dị ứng.
- `UserProfileTextService` tổng hợp `profile_text` từ sở thích tường minh, 5 món gần đây và 3 đánh giá cao nhất (từ 4 sao), tránh phát lại job khi nội dung không đổi.
- Xử lý sinh vector embedding bất đồng bộ qua Redis Queue (`embeddings`).

#### Thực đơn & Trải nghiệm đặt món (UC-03, UC-05, UC-06, UC-07)
- Danh mục chuẩn 50 đồ uống kèm seeder đồng bộ an toàn, bộ lọc danh mục và tìm kiếm tức thì.
- Hỗ trợ khách vãng lai (`guest`) xem menu, xem ngữ cảnh thời tiết và đặt hàng nhanh bằng tên khách hàng (`customer_name`).
- Giỏ hàng Pinia kèm `CartDrawer` trượt ngang, tùy chỉnh đường/đá/ghi chú/loại đơn (`dine_in`, `takeaway`), giao dịch tạo đơn lưu snapshot giá và ngữ cảnh.
- Lịch sử đơn hàng, xem chi tiết, hủy đơn khi còn ở trạng thái `pending`.
- Đánh giá món uống (1–5 sao + bình luận) cho món thuộc đơn `done`, mỗi món/đơn chỉ gửi một lần và khóa sau khi gửi.

#### Gợi ý đồ uống cá nhân hóa thông minh (UC-04)
- API ngữ cảnh công khai (`GET /api/recommendation-context`) cung cấp giờ máy chủ, thời tiết/nhiệt độ theo tọa độ (cache Redis 30 phút) và gợi ý chung.
- Pipeline gợi ý cá nhân hóa (`GET /api/recommendations`, giới hạn 5 lần/phút/user): lọc món khả dụng theo ngữ cảnh thời tiết → xếp hạng cosine similarity bằng OpenAI Embeddings (`text-embedding-3-small`) → lấy top ứng viên → LLM Structured Re-ranking (`gpt-4o-mini`) trả top 5 kèm câu tóm tắt tổng quan và lý do từng món.
- Cơ chế fallback rule-based an toàn khi thiếu vị trí, thiếu vector hoặc dịch vụ ngoài gián đoạn; ghi nhận lịch sử vào `recommendation_logs`.

#### Quản trị vận hành, Thông báo & Báo cáo (UC-08, UC-09, UC-10)
- Quản lý thực đơn (`/admin/menu`): CRUD, bật/tắt phục vụ (`is_available`), soft-delete, tải lên/thay thế ảnh (JPG/PNG/WebP tối đa 5 MB) tự động dọn ảnh cũ và phát job cập nhật embedding.
- Quản lý đơn hàng (`/admin/orders`): lọc theo trạng thái/khách hàng, xem chi tiết đơn customer & guest, chuyển trạng thái theo luồng hợp lệ (`pending → confirmed → done` hoặc hủy đơn).
- Hệ thống thông báo lưu DB kèm trung tâm thông báo (`NotificationCenter`), polling 10 giây và toast cho cả admin (đơn mới) và customer (cập nhật trạng thái đơn).
- Báo cáo & thống kê (`/admin/reports`): tổng quan doanh thu toàn khoảng lọc, bảng xếp hạng món bán chạy kèm rating trung bình và báo cáo hiệu quả chuyển đổi gợi ý.

#### Giao diện & Trải nghiệm người dùng (UI-01, UI-03, UI-04)
- Bộ nhận diện thương hiệu Smart Drink với logo & favicon SVG/ICO hoàn chỉnh.
- Hệ thống typography tiếng Việt với **Plus Jakarta Sans** và **Be Vietnam Pro**.
- Modal chi tiết món & lý do gợi ý AI (`DrinkDetailModal`), ngăn kéo giỏ hàng (`CartDrawer`), thanh điều hướng responsive theo vai trò, hiệu ứng chuyển trang/danh mục mượt mà.
- `useRecommendationStore` lưu trữ bền vững kết quả gợi ý AI và tự động cập nhật vị trí/thời tiết khi trình duyệt đã cấp quyền.

#### Hạ tầng Production, Kiểm thử & Tài liệu
- Docker Compose production gồm 7 container (`site`, `webserver`, `app`, `db`, `redis`, `queue`, `cloudflared`), triển khai qua Cloudflare Tunnel tại `https://drinks.hmmh.click`.
- Bộ kiểm thử backend PHPUnit gồm 87 test methods (81 feature + 6 unit) bao phủ Auth, Menu, Preferences, Orders, Admin Orders, Ratings, Reports, Recommendations, Notifications, Admin Users và Embedding/Weather services.
- Tài liệu dự án đầy đủ tại `README.md`, `DEPLOY.md`, `AGENTS.md` và thư mục `doc/`.

### Known Limitations (Chuyển sang lộ trình v2.0)

Các hạng mục sau chưa nằm trong phạm vi `v1.0.0` và dự kiến triển khai trong lộ trình nâng cấp `v2.0`:
- Tùy chọn kích cỡ (`size`) & phụ thu giá đồ uống (`ORDER-01`).
- Tự động đồng bộ implicit profile sau khi tạo/hoàn tất đơn hàng (`PROFILE-01`) và lưu thời tiết thực vào `orders.context_snapshot` (`CONTEXT-01`).
- Bộ lọc cứng dị ứng, nâng cấp thuật toán Hybrid Multi-Signal & đánh giá offline/A-B testing.
- Phân trang đầy đủ trên UI lịch sử đơn hàng (`PAGINATION-01`) và bộ kiểm thử tự động frontend (Vitest / E2E).
- Thông báo thời gian thực qua WebSocket (hiện dùng polling 10 giây).

[1.0.0]: https://github.com/alisa12405/drink_app/releases/tag/v1.0.0
