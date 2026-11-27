# Local Admin Portal Page Overrides

> **PROJECT:** Smart Drink — Cổng Quản trị Local (`http://127.0.0.1:8088` · `APP_SURFACE=admin`)
> **Page Type:** High-Density Operations, Telemetry & BI Dashboard
> **Views / Components:** `AdminNavbar.vue`, `AdminOrdersView.vue`, `AdminMenuView.vue`, `AdminReportsView.vue`, `AdminUsersView.vue`, `NotificationCenter.vue` *(và dự kiến SPEC-05: `AdminKdsView.vue`, `AdminTablesView.vue`)*

> ⚠️ **OVERRIDE LOGIC:** File này áp dụng cho toàn bộ bundle `VITE_APP_SURFACE=admin` (`[data-surface="admin"]`). Các quy tắc dưới đây ghi đè phần tương ứng trong `design-system/smart-drink/MASTER.md`.

---

## 1. Design Dials & Visual Identity Overrides

- **Design Dials:** `Variance: 4/10 (Structured)` · `Motion: 3/10 (Subtle)` · **`Density: 8/10 (Dense / Dashboard)`**.
- **Spacing Scale Override (Density 8/10):**
  - Thu gọn nhịp khoảng cách so với storefront: `--space-xs: 2px`, `--space-sm: 4px`, `--space-md: 8px`, `--space-lg: 12px`, `--space-xl: 16px`, `--space-2xl: 24px`, `--space-3xl: 32px`.
  - Padding table cell chuẩn: `px-3 py-2.5` (hiện được nhiều hàng hơn trên màn hình vận hành).
- **Color & Chrome Override (Phân biệt trực quan với Storefront Public):**
  - Topbar `AdminNavbar` dùng nền Slate-900 (`#0F172A`), chữ `#F8FAFC`, huy hiệu pill `LOCAL ADMIN` màu `#F59E0B`, 4 tab điều hướng nhanh (`Đơn hàng`, `Menu`, `Báo cáo`, `Tài khoản`) luôn rõ ràng trên desktop và gom gọn vào drawer trên tablet/mobile.
  - Nền nội dung dùng xám lạnh sáng `#F8FAFC` kết hợp card trắng `#FFFFFF` viền `#E2E8F0` để giữ mắt tỉnh táo khi đọc bảng số liệu nhiều giờ; giữ màu thương hiệu Caramel `#B45309` cho CTA chính và các màu trạng thái ngữ nghĩa (`success`, `warning`, `destructive`, `info`).
- **Motion Override:** Chuyển cảnh bảng/lọc chỉ dùng fade/opacity `150ms` mượt, **cấm tuyệt đối** hiệu ứng overshoot/bounce (`back.out`) hoặc stagger chậm làm nhân viên pha chế phải chờ thao tác.

---

## 2. View-Specific Rules

### 2.1 `AdminOrdersView.vue` — Điều phối Đơn hàng
- Toolbar lọc trạng thái (`Tất cả`, `pending`, `confirmed`, `done`, `cancelled`) + tổng số đơn + nút làm mới gọn trên 1 hàng.
- Mỗi card đơn hiển thị rõ: mã đơn (`font-mono`), tên/email khách, badge hình thức nhận đồ (`Store` / `ShoppingBag`), badge trạng thái 4 màu, ghi chú `occasion` viền nét đứt, tổng tiền `tabular-nums` và nút hành động tiến trình thuận (`Xác nhận`, `Hoàn tất` dùng variant `success`) tách biệt rõ với nút `Hủy đơn` (`danger`).
- `NotificationCenter` chỉ hiển thị thông báo đơn hàng mới (`NewOrderNotification`), có trạng thái kết nối/cập nhật rõ ràng.

### 2.2 `AdminMenuView.vue` — Quản lý Thực đơn & Upload Ảnh
- Layout 2 cột desktop `lg:grid-cols-[1.35fr_1fr]`: trái là danh sách món có ô tìm kiếm + lọc danh mục; phải là form Thêm/Sửa sticky vừa tầm nhìn.
- Thẻ món đang được sửa highlight bằng viền `border-primary ring-2 ring-primary/20` và có nút **"Hủy sửa"** rõ ràng.
- Khối upload ảnh (`JPG / PNG / WebP <= 5 MB`) có vùng preview ảnh cố định, hiển thị tên file/dung lượng và thông báo lỗi inline ngay dưới input file nếu vượt kích thước hoặc sai định dạng.
- Không gọi public API `/api/drinks` (trả `404` trên surface admin); chỉ gọi endpoints `/api/admin/drinks*`.

### 2.3 `AdminReportsView.vue` — Báo cáo & Biểu đồ BI (từ `--domain chart`)
- **KPI Summary Strip:** 3–4 thẻ KPI đầu trang dùng số lớn `JetBrains Mono` (`tabular-nums`), hiển thị rõ khoảng ngày đang lọc (`from` → `to`).
- **Best Sellers Table:** Thay emoji huy chương `🥇🥈🥉` bằng **rank badge đánh số (`#1`, `#2`, `#3`)** kèm icon `Trophy` (vàng/bạc/đồng) + thay emoji danh mục bằng icon SVG `lucide-vue-next`; hiển thị số ly bán, doanh thu và điểm đánh giá trung bình (`Star` + `tabular-nums`).
- **Recommendation Funnel (`Hiệu quả gợi ý`):** Trực quan hóa chuỗi chuyển đổi tuần tự (**Lượt hiển thị → Click → Thêm giỏ → Đặt đơn → Hoàn tất**) dạng **Horizontal Funnel Bar** có giá trị tuyệt đối và % bên cạnh thanh (tránh chỉ đặt 4 ô số rời rạc).
- **A/B Testing Table (`M1..M5`):** Bảng so sánh theo chiến lược hiển thị `Impr.`, `CTR`, `Add Cart`, `Đặt đơn`, `Hoàn tất`, `Latency TB (ms)` và `Chi phí AI ($)` bằng `font-mono tabular-nums`, gắn kèm thanh tiến độ ngang mini trong ô tỷ lệ để so sánh nhanh giữa các mô hình.

### 2.4 `AdminUsersView.vue` — Quản lý Tài khoản
- Thanh lọc tìm kiếm + filter Vai trò + filter Trạng thái gọn trên 1 dòng; bảng cuộn ngang mượt trên màn hình nhỏ (`overflow-x-auto`).
- Khóa/hạ quyền tự động chặn với admin cuối cùng hoặc chính tài khoản đang đăng nhập kèm tooltip/helper giải thích lý do nút bị vô hiệu hóa (`disabled` rõ ràng).

---

## 3. Forward Compatibility với SPEC-05 (Barista KDS & Bàn QR)

Khi triển khai SPEC-05 trên cùng Cổng Quản trị Local (`127.0.0.1:8088` hoặc IP LAN cấu hình qua `ADMIN_BIND_HOST`):
- **Real-Time Telemetry State:** Mọi bảng/KDS cập nhật qua WebSocket (Reverb) phải hiển thị badge trạng thái kết nối (**Live** xanh lá / **Đang kết nối lại** vàng / **Mất kết nối** đỏ) kèm thời gian cập nhật gần nhất — không giả lập trạng thái live khi socket rớt.
- **KDS Ticket Cards (`AdminKdsView`):** Bố cục 2–3 cột tối ưu cho màn hình quầy bar/tablet, màu viền trên card phản ánh độ trễ xử lý (`< 5 phút` xanh, `5–10 phút` vàng, `> 10 phút` đỏ + icon `Clock`), nút chuyển trạng thái (`Nhận pha` / `Pha xong`) có chiều cao tối thiểu **`48px`** để chạm nhanh không nhầm.
- **Table QR (`AdminTablesView`):** Hiển thị lưới bàn, trạng thái đang phục vụ/trống, xem trước mã QR kèm nút tải ảnh/in trực tiếp (không lộ thông tin mật).
