# UI Design Guide — Smart Drink (`ui-ux-pro-max`)

> Tài liệu điều hướng & ánh xạ Design System chính thức cho toàn bộ frontend Vue 3 + Tailwind CSS v4 của dự án **Smart Drink** theo kiến trúc **Dual-Surface** (`public` tại `https://drinks.hmmh.click` và `admin` cục bộ tại `http://127.0.0.1:8088`).

> ⚠️ **Luật bắt buộc:** **Single Source of Truth** của hệ thống thiết kế hiện nằm tại [`design-system/smart-drink/MASTER.md`](../design-system/smart-drink/MASTER.md) và các file override theo trang trong `design-system/smart-drink/pages/`. Mỗi khi có **thay đổi lớn về UI** (token, layout, component, luồng thao tác, màn hình mới), PHẢI cập nhật đồng thời `design-system/smart-drink/` và file điều hướng này trong cùng lượt làm việc — luôn giữ tài liệu phản ánh đúng trạng thái thiết kế mục tiêu/hiện tại, không biến thành nhật ký lịch sử.

---

## 1. Kiến trúc tài liệu Design System (Master + Overrides)

Bộ file thiết kế được khởi tạo qua skill `ui-ux-pro-max` và hiệu chỉnh theo ngữ cảnh Smart Drink (tiếng Việt 100%, tương phản WCAG 2.2 AA, cách ly Public/Admin):

| Tệp | Vai trò | Mục đích sử dụng |
|---|---|---|
| [`design-system/smart-drink/MASTER.md`](../design-system/smart-drink/MASTER.md) | **Global Source of Truth** | Design Dials, bảng màu Warm Caramel & Espresso + Admin Slate Chrome, Typography tiếng Việt (`Plus Jakarta Sans` + `Be Vietnam Pro` + `JetBrains Mono`), Spacing/Radius/Shadow/Motion, Iconography (Zero Emoji → `lucide-vue-next`), chuẩn Vue 3.5 + Tailwind v4.3 và WCAG 2.2 AA. |
| [`design-system/smart-drink/tokens.json`](../design-system/smart-drink/tokens.json) | **W3C DTCG Design Tokens** | Đặc tả token chuẩn máy đọc (`$value` / `$type`) gồm color, admin chrome, font, space, radius, shadow và semantic layer. |
| [`design-system/smart-drink/tokens.css`](../design-system/smart-drink/tokens.css) | **CSS Variables Reference** | Biến `:root` cho Public Storefront và `[data-surface="admin"]` cho Cổng Quản trị Local (dùng để đối chiếu/đồng bộ vào `frontend/src/assets/theme.css`). |
| [`design-system/smart-drink/preview.html`](../design-system/smart-drink/preview.html) | **Interactive Browser Preview** | Trang HTML tự chứa minh họa trực quan bảng màu, typography tiếng Việt, nút bấm, Drink Card không emoji, Admin topbar và Form Error Summary. |
| `design-system/smart-drink/pages/*.md` | **Page-Specific Overrides** | 5 file override chỉ định khác biệt riêng theo từng nhóm màn hình (ưu tiên áp dụng đè lên `MASTER.md` khi code từng trang). |

### Quy trình đọc tài liệu trước khi code UI (Context-Aware Retrieval)

1. Đọc [`design-system/smart-drink/MASTER.md`](../design-system/smart-drink/MASTER.md).
2. Xác định màn hình cần làm thuộc Surface nào (`public` hay `admin`) và mở file override tương ứng trong `design-system/smart-drink/pages/`.
3. Áp dụng quy tắc trong file override cho màn hình đó; mọi quy tắc không bị override đều lấy nguyên từ `MASTER.md`.
4. Kiểm tra **Pre-Delivery Checklist** ở cuối `MASTER.md` trước khi kết thúc lượt code.

---

## 2. Tóm tắt định hướng theo Dual-Surface

| Thuộc tính | Public Storefront (`https://drinks.hmmh.click`) | Local Admin Portal (`http://127.0.0.1:8088`) |
|---|---|---|
| **Style & Mood** | Soft UI Evolution + Warm Block-based Accents (ấm áp, mời gọi, dễ quét thực đơn) | Real-Time Operations & BI Console (rõ ràng, sắc nét, ưu tiên tốc độ xử lý) |
| **Design Dials** | Variance `5/10` · Motion `4/10` · Density `5/10` (`4–64px`) | Variance `4/10` · Motion `3/10` · Density `8/10` (`2–32px`) |
| **Chrome & Surface** | Warm Cream `#FAF6F0`, Card `#FFFFFF`, Caramel `#B45309` | Topbar Slate-900 `#0F172A` + badge `LOCAL ADMIN` `#F59E0B`, Content `#F8FAFC` |
| **Typography** | `Plus Jakarta Sans` (Heading) · `Be Vietnam Pro` (Body) · `JetBrains Mono` (`tabular-nums` giá VND) | Cùng hệ font, tăng tỷ trọng `JetBrains Mono` cho mã đơn, bảng số liệu, `latency_ms` & chi phí AI |
| **Iconography** | `lucide-vue-next` vector thống nhất + SVG `AppLogo` (cấm emoji làm icon) | `lucide-vue-next` vector thống nhất, nút thao tác KDS tối thiểu `48px` (SPEC-05) |

---

## 3. Bảng ánh xạ View & Component Vue → Page Override

### 3.1 Surface Public (`frontend/src/router/public.js` · `VITE_APP_SURFACE=public`)

| Route | View chính | Components liên quan | Page Override |
|---|---|---|---|
| `/` | `HomeView.vue` | `AppNavbar`, `WelcomeBanner`, `RecommendationBanner`, `AiBaristaBox`, `CategorySidebar`, `DrinkCard`, `DrinkDetailModal`, `CartDrawer`, `CartSidebar` *(nếu còn giữ/chuyển đổi)*, `FloatingCartPill`, `DrinkThumbnail`, `NotificationCenter` | [`pages/home-menu.md`](../design-system/smart-drink/pages/home-menu.md) |
| `/checkout` | `CheckoutView.vue` (`form` & `confirmed`) | `AppNavbar`, `ProgressSteps`, `SectionHeader`, `FormField`, `RadioCard`, `DrinkThumbnail`, `BaseButton` | [`pages/checkout.md`](../design-system/smart-drink/pages/checkout.md) |
| `/preferences` | `PreferenceView.vue` | `AppNavbar`, `BaseCard`, `SectionHeader`, `RadioCard`, `FormField`, `BaseButton` | [`pages/preferences-orders.md`](../design-system/smart-drink/pages/preferences-orders.md) |
| `/orders` | `OrderHistoryView.vue` | `AppNavbar`, `BaseCard`, `DrinkThumbnail`, `BaseButton` | [`pages/preferences-orders.md`](../design-system/smart-drink/pages/preferences-orders.md) |
| `/login`, `/register` | `LoginView.vue`, `RegisterView.vue` | `AppLogo`, `BaseCard`, `FormField`, `BaseButton` | [`pages/auth.md`](../design-system/smart-drink/pages/auth.md) |

> **Lưu ý kiến trúc Public:** Khi tài khoản `admin` đăng nhập trên domain public, giao diện chỉ mở khóa khối demo AI gọn trong `RecommendationBanner` (`strategy_override` M1–M5 và huy hiệu kỹ thuật `JetBrains Mono`); toàn bộ menu/route quản trị bị loại khỏi bundle `public`.

### 3.2 Surface Local Admin (`frontend/src/router/admin.js` · `VITE_APP_SURFACE=admin`)

| Route | View chính | Components liên quan | Page Override |
|---|---|---|---|
| `/login` | `AdminLoginView.vue` | `AppLogo`, `BaseCard`, `FormField`, `BaseButton` | [`pages/auth.md`](../design-system/smart-drink/pages/auth.md) |
| `/admin/orders` | `AdminOrdersView.vue` | `AdminNavbar`, `NotificationCenter`, `BaseCard`, `DrinkThumbnail`, `BaseButton` | [`pages/admin-portal.md`](../design-system/smart-drink/pages/admin-portal.md) |
| `/admin/menu` | `AdminMenuView.vue` | `AdminNavbar`, `BaseCard`, `SectionHeader`, `FormField`, `RadioCard`, `DrinkThumbnail`, `BaseButton` | [`pages/admin-portal.md`](../design-system/smart-drink/pages/admin-portal.md) |
| `/admin/reports`, `/admin/ai-inspector` | `AdminReportsView.vue` | `AdminNavbar`, `BaseCard`, `FormField`, `BaseButton`, `RevenueTrendChart`, `PeakHoursChart`, `WeatherCorrelationChart`, `AbStrategyCharts`, `AiPipelineInspectorTab`, `AiPipelineInspectorModal` | [`pages/admin-portal.md`](../design-system/smart-drink/pages/admin-portal.md) |
| `/admin/users` | `AdminUsersView.vue` | `AdminNavbar`, `BaseCard`, `SectionHeader`, `FormField`, `BaseButton` | [`pages/admin-portal.md`](../design-system/smart-drink/pages/admin-portal.md) |
| `/admin/kds`, `/admin/tables` *(SPEC-05 dự kiến)* | `AdminKdsView.vue`, `AdminTablesView.vue` | `AdminNavbar`, thẻ KDS độ trễ màu, thẻ QR bàn | [`pages/admin-portal.md`](../design-system/smart-drink/pages/admin-portal.md) |

---

## 4. Khoảng cách giữa Design System mới & Code Vue hiện tại (Chưa code)

Mục này liệt kê các hạng mục nâng cấp cần thực hiện khi chuyển sang bước lập trình `frontend/` (hiện tại mới cập nhật bộ file thiết kế, **chưa sửa code ứng dụng**):

1. **Đồng bộ Design Tokens & Font Mono (`theme.css` / `fonts.css`):**
   - Nạp thêm font `JetBrains Mono` vào `frontend/src/assets/fonts.css` và biến `--font-mono`, `--color-warning*`, `--color-info*`, `--shadow-*`, khối `[data-surface="admin"]` vào `frontend/src/assets/theme.css`.
   - Áp dụng `font-mono tabular-nums` cho toàn bộ giá tiền VND, mã đơn hàng, chỉ số báo cáo và telemetry AI.
2. **Loại bỏ toàn bộ Emoji cấu trúc → `lucide-vue-next`:**
   - Thay emoji danh mục (`getCategoryEmoji()`), huy hiệu nhiệt độ (`🔥`/`🧊`), hình thức nhận đồ (`🏠`/`🥤`), huy chương báo cáo (`🥇🥈🥉`) và icon xác nhận (`✅`) bằng component icon SVG đồng bộ từ `lucide-vue-next`.
3. **Chuẩn hóa WCAG 2.2 AA cho Modal, Drawer, Chip & Form:**
   - Bổ sung focus trap + trả focus về opener + `Escape` cho `DrinkDetailModal.vue`, `CartDrawer.vue` và drawer điều hướng.
   - Bổ sung `scroll-padding-top` bù sticky navbar, `role="alert"` Focusable Error Summary ở đầu form lỗi, nút hiện/ẩn mật khẩu có `aria-pressed` & `aria-label` ở màn Auth, và `role="radiogroup"` hỗ trợ bàn phím cho đánh giá sao.
4. **Phân tách thị giác rõ ràng cho Local Admin Portal (`127.0.0.1:8088`):**
   - Áp dụng chrome topbar Slate-900 (`#0F172A`) + badge `LOCAL ADMIN` + `Density 8/10` trên `AdminNavbar`, `AdminLoginView` và 4 trang quản trị.
5. **Trực quan hóa dữ liệu BI trong `AdminReportsView.vue`:**
   - Thay lưới 4 ô số rời rạc của phần Hiệu quả gợi ý bằng **Horizontal Funnel Bar** (Impressions → Click → Add Cart → Ordered → Done) và bổ sung mini bar so sánh CTR/Conversion trong bảng A/B Testing `M1..M5`.
6. **Quy chuẩn Stack Vue 3.5:**
   - Lazy-load route components qua `() => import(...)` trong `router/public.js` và `router/admin.js`; cân nhắc `shallowRef` cho danh sách catalog/báo cáo lớn.
