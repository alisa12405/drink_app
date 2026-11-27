# Home & Menu Page Overrides

> **PROJECT:** Smart Drink (`https://drinks.hmmh.click` · `APP_SURFACE=public`)
> **Page Type:** Product Discovery, AI Recommendation & Ordering Catalog
> **Views / Components:** `HomeView.vue`, `AppNavbar.vue`, `WelcomeBanner.vue`, `RecommendationBanner.vue`, `AiBaristaBox.vue`, `CategorySidebar.vue`, `DrinkCard.vue`, `DrinkDetailModal.vue`, `CartDrawer.vue`, `FloatingCartPill.vue`, `NotificationCenter.vue`

> ⚠️ **OVERRIDE LOGIC:** Các quy tắc dưới đây ghi đè phần tương ứng trong `design-system/smart-drink/MASTER.md`. Mọi token màu, font, contrast và a11y khác kế thừa từ `MASTER.md`.

---

## 1. Layout & Responsive Grid Overrides

- **Max Width:** Mở rộng lên `max-w-[1600px]` (thay vì `800px` trong scaffold thô) để hiển thị thoải mái `CategorySidebar` + lưới món đa cột mà vẫn giữ container gọn ở màn hình siêu rộng.
- **Catalog Grid:**
  - Mobile (`375px`): `grid-cols-1` hoặc `grid-cols-2` gọn, category chuyển thành thanh chip trượt ngang `overflow-x-auto` (`whitespace-nowrap`).
  - Tablet (`768px`): `md:grid-cols-3`.
  - Desktop (`>=1280px`): `xl:grid-cols-4`, phân trang `12` món/trang; đổi danh mục tự về trang 1 và cuộn mượt lên đầu lưới (tôn trọng `prefers-reduced-motion`).
- **Cart Interaction:** Dùng `CartDrawer` slide-over từ cạnh phải (`width <= 420px`) kết hợp `FloatingCartPill` cố định mép dưới khi `totalQuantity > 0`, thêm `pb-24` ở đáy trang để `FloatingCartPill` không che nút phân trang hoặc card cuối.

---

## 2. AI Recommendation & AI Barista Pattern

- **Dual-Tab Layout (`RecommendationBanner`):**
  - Tab 1 — **Gợi ý theo hồ sơ (`GET /api/recommendations`):** Hiển thị context thời tiết/giờ/địa điểm (glassmorphic card sáng trên nền gradient caramel), chọn ngữ cảnh (*Học tập*, *Thư giãn*, *Tỉnh táo*, ...), chỉ gọi AI khi user bấm CTA (không tự đốt token khi vừa tải trang). Hiển thị badge minh bạch số món đã loại trừ theo dị ứng.
  - Tab 2 — **Hỏi AI Barista (`AiBaristaBox.vue`, `POST /api/recommendations/ask`):** Guest thấy preview mô tả + CTA đăng nhập; Customer nhập prompt `3–250` ký tự (kèm đếm ký tự trực quan) hoặc chọn 4 chip gợi ý mẫu (`whitespace-nowrap`, `min-w-0`). Kết quả gồm: lời tư vấn Barista, hàng chip **"AI đã hiểu"** (`exclude_allergens`, nhiệt độ, giá trần, calo, caffeine, độ ngọt), và 5 thẻ gợi ý có nút **"Thêm (X% đường · Đá/Nóng)"** đồng bộ `suggested_options` vào `DrinkDetailModal` / giỏ hàng.
- **AI Transparency & Labeling:** Luôn gắn nhãn nội dung do AI đề xuất (icon `Sparkles` + tiêu đề rõ), có trạng thái skeleton nhẹ trong lúc chờ và fallback thân thiện nếu vượt quá `5 lần/phút` hoặc provider ngoài chậm — không treo spinner vô hạn.
- **Admin Demo Strip (chỉ hiển thị khi tài khoản `role=admin` đăng nhập trên domain public):**
  - Chỉ hiển thị thanh công cụ demo thu gọn: dropdown chọn `strategy_override` (`M1..M5`) và badge `JetBrains Mono` (`strategy`, `experiment_variant`, `latency_ms`).
  - **Tuyệt đối không hiển thị** link/menu `/admin/*` hay quyền sửa/xóa dữ liệu của người dùng khác.
- **Event Tracking (Fire-and-Forget):** Bấm vào thẻ gợi ý gửi sự kiện `click`; thêm từ gợi ý gửi `add_to_cart`.

---

## 3. Component & Icon Overrides (Zero Emoji)

- **Allergy Guard (Customer đã đăng nhập):** Toolbar trên lưới món có công tắc gạt *"Ẩn món gây dị ứng của tôi"* (`role="switch"`, `aria-checked`) và huy hiệu cảnh báo màu `--color-destructive` kèm icon `AlertTriangle` trên thẻ món xung đột.
- **Thay thế Emoji → `lucide-vue-next`:**
  - `CategorySidebar`: `LayoutGrid` (Tất cả), `Coffee` (Cà phê), `CupSoda` (Trà sữa / Soda), `Leaf` (Trà trái cây / Matcha), `Citrus` (Nước ép).
  - `DrinkCard` & `DrinkDetailModal`: `Flame` (Bán chạy / Nóng), `Snowflake` (Đá), `Thermometer` (Nóng & Đá), `Sparkles` (Lý do AI gợi ý), `AlertTriangle` (Cảnh báo dị ứng).
- **Modal & Drawer Focus (`DrinkDetailModal`, `CartDrawer`, Mobile Nav Drawer):**
  - Bắt buộc focus trap khi mở, đóng bằng `Escape`, khôi phục focus về thẻ món/nút mở khi đóng.
  - `CartDrawer` & badge đếm dùng 1 vùng `role="status" aria-atomic="true"` đọc rõ ngữ cảnh (ví dụ `"4 món trong giỏ hàng"`).
