# Smart Drink — Design System Master File

> **LOGIC (Hierarchical Retrieval):** Khi thiết kế hoặc lập trình bất kỳ màn hình nào, **đọc file này trước**, sau đó kiểm tra `design-system/smart-drink/pages/[page-name].md`.
> Nếu file page tồn tại, các quy tắc trong file page **ghi đè (override)** phần tương ứng tại Master này. Nếu không, tuân thủ tuyệt đối Master.

---

**Project:** Smart Drink (`smart-drink`)
**Generated & Curated via:** Skill `ui-ux-pro-max`
**Category:** Bakery / Cafe & AI-Assisted Beverage Ordering
**Token Files:** `tokens.json` (W3C DTCG JSON) · `tokens.css` (`:root` + `[data-surface="admin"]`) · `preview.html`
*(Token files thuộc cấp Master; các file `pages/*.md` không sinh token file riêng.)*

### Design Dials theo kiến trúc Dual-Surface

| Surface | URL thực tế | Design Style | Variance | Motion | Density |
|---|---|---|---|---|---|
| **Public Storefront** | `https://drinks.hmmh.click` (`APP_SURFACE=public`) | **Soft UI Evolution + Warm Block-based Accents** (Nền kem ấm, card nổi nhẹ, CTA caramel rõ nét) | `5/10` (Balanced / Modern) | `4/10` (Standard) | `5/10` (Standard: `4px–64px`) |
| **Local Admin Portal** | `http://127.0.0.1:8088` (`APP_SURFACE=admin`) | **Real-Time Operations & BI Console** (Slate-900 header phân tách nhận diện + bảng mật độ cao; xem `pages/admin-portal.md`) | `4/10` (Structured) | `3/10` (Subtle, không bounce) | `8/10` (Dense: `2px–32px`) |

---

## 1. Global Rules & Color System (Warm Caramel & Espresso)

> **Hiệu chỉnh có chủ đích từ output thô của `ui-ux-pro-max`:** Palette Bakery/Cafe gốc trả về nền `#FEF3C7` (vàng rực dễ gây chói khi duyệt thực đơn dài) và foreground `#78350F`. Smart Drink giữ tinh thần nâu rang/caramel chủ đạo (`#B45309` / `#92400E`) nhưng hạ nền trang về kem ấm `#FAF6F0` và chữ espresso `#3F2A1D` để đạt độ tương phản cao, đọc lâu không mỏi mắt.

### 1.1 Bảng màu Light Mode (Public Default & Admin Content Surface)

| Role | Hex | CSS Variable | Mục đích sử dụng & Ghi chú tương phản |
|---|---|---|---|
| **Primary** | `#B45309` | `--color-primary` | Nút CTA chính, trạng thái active, brand highlight (`5.02:1` với `#FFFFFF` — AA) |
| **Primary Hover** | `#92400E` | `--color-primary-hover` | Trạng thái hover/pressed của nút primary, link nhấn mạnh (`7.09:1` với `#FFFFFF` — AAA) |
| **On Primary** | `#FFFFFF` | `--color-on-primary` | Chữ/icon trên nền `--color-primary` |
| **Secondary** | `#FFF7ED` | `--color-secondary` | Nền phụ ấm, hover chip nhẹ, khối nền card nổi bật nhẹ |
| **On Secondary** | `#9A3412` | `--color-on-secondary` | Chữ/icon trên nền `--color-secondary` |
| **Accent** | `#FED7AA` | `--color-accent` | Viền nhấn nhẹ, trạng thái chip/radio được chọn |
| **On Accent** | `#9A3412` | `--color-on-accent` | Chữ trên nền `--color-accent` |
| **Background** | `#FAF6F0` | `--color-background` | Nền trang tổng thể (Warm Cream) |
| **Foreground** | `#3F2A1D` | `--color-foreground` | Chữ chính (Espresso Dark, contrast ≥ `12:1` trên `#FAF6F0` — AAA) |
| **Card** | `#FFFFFF` | `--color-card` | Nền card/modal/drawer |
| **Card Foreground** | `#3F2A1D` | `--color-card-foreground` | Chữ chính trong card |
| **Muted** | `#F1EDE6` | `--color-muted` | Nền khối trung tính, skeleton, readout hệ thống |
| **Muted Foreground** | `#6B5848` | `--color-muted-foreground` | Chữ phụ, mô tả 2 dòng, caption (`≥ 4.5:1` trên `#FFFFFF` và `#FAF6F0`) |
| **Border** | `#EADFCE` | `--color-border` | Viền card, divider bảng, viền input |
| **Input Background** | `#FFFDF8` | `--color-input-background` | Nền ô nhập liệu, select, textarea |
| **Ring (Focus)** | `#D97706` | `--color-ring` | Viền focus bàn phím (`focus-visible`) |
| **Success / Bg** | `#15803D` / `#F0FDF4` | `--color-success` / `--color-success-bg` | Hoàn tất (`done`), Đang bán, kết nối live, bảo mật |
| **Warning / Bg** | `#B45309` / `#FFFBEB` | `--color-warning` / `--color-warning-bg` | Chờ xác nhận (`pending`), cảnh báo thời gian chờ KDS, lưu ý nhẹ |
| **Destructive / Bg** | `#B91C1C` / `#FEF2F2` | `--color-destructive` / `--color-destructive-bg` | Lỗi form, hủy đơn (`cancelled`), cảnh báo xung đột dị ứng (`≥ 4.5:1`) |
| **Info / Bg** | `#1D4ED8` / `#EFF6FF` | `--color-info` / `--color-info-bg` | Đang pha chế (`confirmed`), gợi ý AI / ngữ cảnh thời tiết |

### 1.2 Admin Surface Accent Tokens (`[data-surface="admin"]`)

Áp dụng cho Cổng Quản trị Local (`127.0.0.1:8088`) để phân biệt tức thì với storefront khách hàng:

| Token | Hex | Vai trò |
|---|---|---|
| `--admin-chrome-bg` | `#0F172A` | Nền thanh topbar / navigation bar cục bộ (Slate-900) |
| `--admin-chrome-surface` | `#1E293B` | Nền card tối / item active trong topbar |
| `--admin-chrome-border` | `#334155` | Viền chia trên nền topbar tối |
| `--admin-chrome-foreground` | `#F8FAFC` | Chữ chính trên topbar tối |
| `--admin-chrome-accent` | `#F59E0B` | Huy hiệu `LOCAL ADMIN`, đường gạch active tab |

---

## 2. Typography System (100% Vietnamese Diacritic Verified)

> **Hiệu chỉnh từ output thô:** Script gợi ý mặc định `Playfair Display SC + Karla` hoặc `Fredoka + Nunito`, nhưng tra cứu `google-fonts.csv` xác nhận bộ 3 **Plus Jakarta Sans + Be Vietnam Pro + JetBrains Mono** hỗ trợ đầy đủ subset `vietnamese`, khắc phục triệt để lỗi vỡ/lệch dấu tiếng Việt (`ă, â, ê, ô, ơ, ư, đ`).

| Vai trò | Font Family | Weights | Mục đích sử dụng |
|---|---|---|---|
| **Heading (`--font-heading`)** | `'Plus Jakarta Sans', 'Be Vietnam Pro', system-ui, sans-serif` | `600, 700, 800` | Tiêu đề trang, tên món, modal title, brand wordmark (`letter-spacing: -0.015em`) |
| **Body (`--font-body`)** | `'Be Vietnam Pro', 'Plus Jakarta Sans', system-ui, sans-serif` | `400, 500, 600` | Văn bản mô tả, nhãn form, câu tư vấn AI Barista, nút bấm (`line-height: 1.5`) |
| **Mono (`--font-mono`)** | `'JetBrains Mono', ui-monospace, SFMono-Regular, monospace` | `400, 500, 600` | Giá tiền VND (`font-variant-numeric: tabular-nums`), mã đơn `#1042`, KPI báo cáo, `latency_ms`, `estimated_cost_usd` |

**CSS Import chuẩn:**
```css
@import url('https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap');
```

### Type Scale chuẩn

| Level | Size / Line-height | Weight | Font | Áp dụng |
|---|---|---|---|---|
| `Display / Hero` | `2rem–2.25rem` (`32–36px`) / `1.2` | `800` | Heading | `WelcomeBanner` headline |
| `Page H1` | `1.5rem–1.75rem` (`24–28px`) / `1.25` | `700` | Heading | Tiêu đề trang (`Checkout`, `Sở thích`, `Admin`) |
| `Section H2` | `1.25rem` (`20px`) / `1.3` | `700` | Heading | `SectionHeader`, tiêu đề card lớn |
| `Card Title H3` | `1rem–1.125rem` (`16–18px`) / `1.35` | `700` | Heading | Tên món `DrinkCard`, tên card đơn hàng |
| `Body` | `0.9375rem–1rem` (`15–16px`) / `1.5` | `400–500` | Body | Nội dung chính, mô tả, lý do AI |
| `Caption / Badge` | `0.75rem–0.8125rem` (`12–13px`) / `1.4` | `500–600` | Body | Chip tags, metadata, label nhỏ |
| `Numeric / Code` | `0.875rem–1.5rem` / `1.2` | `500–600` | Mono (`tabular-nums`) | Giá VND, mã đơn, KPI bảng thống kê |

---

## 3. Spacing, Radius, Elevation & Motion Tokens

### 3.1 Spacing Scale (Public Standard `Density 5/10`)

| Token | Value | Usage |
|---|---|---|
| `--space-xs` | `4px` (`0.25rem`) | Khoảng hở chặt giữa badge/icon phụ |
| `--space-sm` | `8px` (`0.5rem`) | Khoảng cách icon–text, gap các chip nhỏ |
| `--space-md` | `16px` (`1rem`) | Padding chuẩn trong nút, list item, grid gap mobile |
| `--space-lg` | `24px` (`1.5rem`) | Padding chuẩn của `BaseCard` (`p-6`), khoảng cách giữa các block trong card |
| `--space-xl` | `32px` (`2rem`) | Khoảng cách giữa các section lớn |
| `--space-2xl` | `48px` (`3rem`) | Margin phân tách vùng hero và catalog |
| `--space-3xl` | `64px` (`4rem`) | Khoảng thở đầu/cuối trang |

*(Admin Portal `pages/admin-portal.md` override sang thang nén `2px / 4px / 8px / 12px / 16px / 24px / 32px`.)*

### 3.2 Border Radius & Soft UI Evolution Shadows

| Token | Value | Áp dụng |
|---|---|---|
| `--radius-sm` | `6px` | Badge trạng thái, tag nhỏ |
| `--radius-md` | `8px` | Nút phụ gọn, dropdown menu item |
| `--radius-lg` | `10px` (`0.625rem`) | Input, select, nút chính |
| `--radius-xl` | `14px` | Card con, radio-card, thông báo toast |
| `--radius-2xl` | `16px` | `BaseCard`, `DrinkCard`, `DrinkDetailModal`, `CartDrawer` panel |
| `--radius-full` | `9999px` | Pill chip, avatar, nút tròn stepper `+/-`, `FloatingCartPill` |

| Shadow Level | Value | Áp dụng |
|---|---|---|
| `--shadow-xs` | `0 1px 2px rgba(63, 42, 29, 0.05)` | Nút phụ, input nền sáng |
| `--shadow-sm` | `0 2px 6px rgba(63, 42, 29, 0.06)` | `BaseCard`, `DrinkCard` mặc định |
| `--shadow-md` | `0 6px 16px rgba(63, 42, 29, 0.08)` | Thẻ món khi hover, sticky order summary |
| `--shadow-lg` | `0 16px 32px rgba(63, 42, 29, 0.14)` | `DrinkDetailModal`, `CartDrawer`, `FloatingCartPill`, popover thông báo |
| `--shadow-primary-cta` | `0 6px 16px rgba(180, 83, 9, 0.24)` | Nút CTA quan trọng nhất (*Xác nhận đặt hàng*, *Gọi gợi ý AI*) |

### 3.3 Motion Tokens & Reduced Motion Rules

- **Micro-interaction (`150ms–200ms`, `cubic-bezier(0.16, 1, 0.3, 1)`):** đổi màu/viền/elevation khi hover hoặc `:active`. Không dùng `scale` gây dịch chuyển layout card xung quanh.
- **Drawer / Modal / Page Transition (`220ms–280ms`):** slide-over `CartDrawer`, `page-fade`, fade modal backdrop (`backdrop-filter: blur(4px)`).
- **Stagger Grid (chỉ dùng cho lưới thẻ món Public):** tối đa `24–30ms` mỗi thẻ (`drinkCardIn`), **tuyệt đối không dùng hiệu ứng nảy (`back.out`) trên bảng dữ liệu hoặc danh sách đơn Admin**.
- **Accessibility bắt buộc:** mọi animation/transition phải kèm `@media (prefers-reduced-motion: reduce)` và class `motion-reduce:transition-none motion-reduce:animate-none`.

---

## 4. Iconography & Visual Asset Rules

1. **Cấm dùng Emoji làm Icon Cấu trúc UI:** không dùng `🧋`, `🔥`, `🧊`, `🏠`, `🥤`, `🥇🥈🥉`, `✅` trong nút điều hướng, badge trạng thái, category sidebar, hay thứ hạng báo cáo (emoji phụ thuộc font OS, không ăn màu token và thiếu nhất quán).
2. **Thư viện Icon Thống nhất:** dùng duy nhất **`lucide-vue-next`** (SVG vector, đồng bộ độ dày nét `stroke-width="1.75"` hoặc `2`).
   - Size tokens: `icon-xs` (`14px`), `icon-sm` (`16px`), `icon-md` (`20px`), `icon-lg` (`24px`).
   - Logo thương hiệu: giữ vector SVG riêng trong `AppLogo.vue`.
   - Quy tắc a11y: icon đứng cạnh text dùng `aria-hidden="true"`; nút chỉ có icon (đóng modal, xóa món, giỏ hàng, chuông thông báo) **bắt buộc có `aria-label` rõ nghĩa** và vùng chạm tối thiểu `40×40px` (mobile `44×44px`).
3. **Ảnh món uống (`DrinkCard` / `DrinkDetailModal` / `DrinkThumbnail`):** dùng khung tỉ lệ ổn định (`aspect-[4/3]` hoặc `h-48`), ảnh thật dùng `object-contain` trên nền kem sạch để không cắt cúp ly nước; món chưa có ảnh hiển thị SVG icon theo danh mục (không fallback emoji).

---

## 5. Stack Implementation Guidelines (`Vue 3.5` + `Tailwind CSS v4.3`)

Từ `--stack vue` và `--stack html-tailwind` của skill:

1. **Vue 3 Composition API:**
   - Mọi file UI viết dạng `.vue` SFC với `<script setup>`; đặt tên component theo `PascalCase` trong cả import và template (`<DrinkCard />`, `<BaseButton />`).
   - Lazy-load các route nặng/ít truy cập ngay (`() => import('../views/CheckoutView.vue')`, các view Admin) để giảm JS bundle khởi đầu.
   - Dùng `shallowRef` cho danh sách dữ liệu lớn ít biến đổi sâu (danh sách món catalog, bảng báo cáo doanh thu) để tránh overhead deep-proxy.
   - Dùng `ref()` cho primitive (`isLoading`, `selectedCategory`), tách toàn bộ HTTP call qua `services/api.js` (public) và `services/adminApi.js` (admin).
2. **Tailwind CSS v4 (`@theme inline`):**
   - Khai báo biến màu/font/radius/shadow trong `theme.css` (đồng bộ với `tokens.css`) và ánh xạ qua `@theme inline` để dùng utility class như `bg-primary`, `text-foreground`, `border-border`, `font-heading`, `font-mono`.
   - Padding ngang container chuẩn hóa mobile-first: `px-4 sm:px-6 lg:px-8`; card dùng thống nhất `rounded-2xl shadow-sm border border-border p-5 sm:p-6 space-y-4`.
   - Mọi phần tử tương tác (`button`, `a`, `RadioCard`, clickable card) phải có `cursor-pointer` (và `cursor-not-allowed opacity-50` khi `disabled`).

---

## 6. Web UX & Accessibility Standards (WCAG 2.2 AA)

Tổng hợp trực tiếp từ domain `ux` của skill `ui-ux-pro-max`:

1. **Modal & Drawer Focus Management (`DrinkDetailModal`, `CartDrawer`, `AppNavbar` drawer):**
   - Khi mở: chuyển focus vào phần tử tương tác đầu tiên hoặc container modal (`tabindex="-1"`).
   - Khi đang mở: giữ vòng `Tab` / `Shift+Tab` bên trong modal (focus trap), hỗ trợ đóng bằng phím `Escape`.
   - Khi đóng: trả focus về đúng nút đã kích hoạt mở modal/drawer.
2. **Visible Focus & Focus Not Obscured:**
   - Không bao giờ xóa `outline` mà không thay bằng `focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2`.
   - Khai báo `scroll-padding-top` tương ứng chiều cao sticky header (~`80px`) để khi Tab cuộn trang, nút không bị header hay `FloatingCartPill` che khuất.
3. **Form Validation & Error Summary:**
   - Mọi input đều phải có `<label>` hiển thị rõ ràng (`for`/`id`), không dùng `placeholder` thay nhãn.
   - Lỗi theo trường đặt ngay bên dưới input và nối bằng `aria-describedby` + `aria-invalid="true"`.
   - Với form dài (`CheckoutView`, `RegisterView`, `AdminMenuView`), khi submit lỗi đặt một khối **Error Summary** ở đầu form (`role="alert" tabindex="-1"`), focus vào summary và liên kết tới từng trường lỗi; **tuyệt đối giữ nguyên giá trị người dùng đã nhập** sau lỗi 422/500.
4. **Badges, Chips & Live Regions:**
   - Tag hương vị, nhãn nhiệt độ, nhãn dị ứng dùng `whitespace-nowrap` kết hợp container `flex-wrap gap-2` và `min-w-0` để không gãy chữ xấu giữa một chip.
   - Badge đếm giỏ hàng hoặc số thông báo chưa đọc chỉ dùng một `role="status" aria-atomic="true"` đọc câu có ngữ cảnh (ví dụ `"3 món trong giỏ hàng"`), không đặt live region đọc con số cộc lốc.
5. **Contrast & Color Independence:**
   - Trạng thái đơn hàng, cảnh báo dị ứng và KPI tăng/giảm **không chỉ dựa vào màu sắc** mà phải kèm text label và icon phân biệt rõ ràng.

---

## 7. Anti-Patterns (Cấm sử dụng)

- ❌ Dùng emoji thay icon SVG trong điều hướng, danh mục, badge trạng thái, huy chương bảng xếp hạng.
- ❌ Hiển thị mã kỹ thuật `UC-01..UC-11` trong giao diện người dùng cuối.
- ❌ Nền vàng rực gắt hoặc text xám quá nhạt dưới chuẩn tương phản `4.5:1`.
- ❌ Để thẻ món rung/nhảy layout khi hover, hoặc dùng animation `back.out` nảy trên bảng dữ liệu Admin.
- ❌ Xóa trắng form sau lỗi validate/API; chặn paste hoặc password manager trên form đăng nhập/đăng ký.
- ❌ Đặt code/route/link điều hướng `/admin/*` trong bundle hoặc giao diện Public Storefront.

---

## 8. Pre-Delivery Checklist (Kiểm tra trước khi bàn giao UI)

- [ ] **0 emoji** được dùng làm icon cấu trúc (toàn bộ dùng `lucide-vue-next` hoặc SVG `AppLogo`).
- [ ] Tỉ lệ tương phản chữ thường ≥ `4.5:1`, chữ lớn/icon chức năng ≥ `3:1`.
- [ ] Toàn bộ font tiếng Việt hiển thị đúng với `Plus Jakarta Sans` + `Be Vietnam Pro` + `JetBrains Mono` (`tabular-nums` cho giá tiền & số liệu).
- [ ] Modal/Drawer có focus trap, đóng bằng `Escape` và trả focus về opener.
- [ ] Mọi nút, card chọn, chip lọc đều có `cursor-pointer` và `focus-visible` rõ nét.
- [ ] Responsive sạch không tràn ngang tại `375px`, `768px`, `1024px`, `1440px`.
- [ ] Hỗ trợ `prefers-reduced-motion: reduce` đầy đủ.
- [ ] Tuân thủ tuyệt đối cách ly **Dual-Surface** (`public` vs `admin`).
