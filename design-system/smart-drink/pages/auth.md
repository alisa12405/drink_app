# Authentication Pages Overrides

> **PROJECT:** Smart Drink (Public `/login`, `/register` & Local Admin `127.0.0.1:8088/login`)
> **Page Type:** Centered Focused Authentication
> **Views / Components:** `LoginView.vue`, `RegisterView.vue`, `AdminLoginView.vue`, `AppLogo.vue`, `BaseCard.vue`, `FormField.vue`, `BaseButton.vue`

> ⚠️ **OVERRIDE LOGIC:** Các quy tắc dưới đây ghi đè phần tương ứng trong `design-system/smart-drink/MASTER.md`.

---

## 1. Layout & Surface Distinction Overrides

- **Max Width:** `max-w-md` (`448px`) căn giữa dọc & ngang (`min-h-[100dvh]`), nền Warm Cream `#FAF6F0` kèm ambient glow caramel rất nhẹ (tắt blur nặng ở chế độ `prefers-reduced-motion`).
- **Public Auth (`LoginView.vue`, `RegisterView.vue`):**
  - Header card hiển thị `AppLogo` + tiêu đề rõ ràng (*Đăng nhập Smart Drink* / *Tạo tài khoản mới*), có link chuyển qua lại giữa Đăng nhập ↔ Đăng ký và quay về xem Menu công khai với tư cách khách.
- **Local Admin Auth (`AdminLoginView.vue` trên `127.0.0.1:8088`):**
  - Card có dải header nhấn Slate-900 (`#0F172A`) + huy hiệu `LOCAL ADMIN · 127.0.0.1:8088` (icon `ShieldCheck`), giúp người vận hành nhận biết ngay đang đăng nhập cổng quản trị cục bộ.
  - **Tuyệt đối không hiển thị** link Đăng ký, link Menu công khai, hay nút "Điền nhanh tài khoản demo".

---

## 2. Accessible Authentication & Security UX (WCAG 2.2)

- **Password Managers & Paste:** Tuyệt đối **không chặn `paste`**, không vô hiệu hóa autocomplete trình duyệt; khai báo đúng thuộc tính HTML:
  - `email`: `type="email" autocomplete="email" inputmode="email"`
  - `password` (Login): `autocomplete="current-password"`
  - `password` / `password_confirmation` (Register): `autocomplete="new-password"`
- **Show / Hide Password Toggle:** Nút con mắt (`Eye` / `EyeOff` của `lucide-vue-next`) đặt trong trường mật khẩu phải là `<button type="button">` thật (không dùng `<div>`), có `aria-label="Hiện mật khẩu"` / `"Ẩn mật khẩu"` và `:aria-pressed="showPassword"`.
- **Error Summary & Preserved Values:**
  - Lỗi `422` từ `LoginRequest`/`RegisterRequest` (ví dụ `name`, `email`, `password`) hiển thị inline dưới từng trường (`aria-describedby`) và giữ nguyên giá trị `name`/`email` đã nhập (chỉ xóa trắng mật khẩu nếu cần theo quy chuẩn bảo mật).
  - Khối thông báo lỗi tổng quát ở đầu form dùng `role="alert"` (ví dụ tài khoản bị vô hiệu hóa `is_active = false` hoặc sai thông tin đăng nhập).
- **Rate Limit Feedback (`throttle:10,1`):** Nếu gặp HTTP `429`, hiển thị thông báo rõ thời gian chờ thay vì lỗi chung chung.
