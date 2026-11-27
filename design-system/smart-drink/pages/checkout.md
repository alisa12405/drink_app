# Checkout & Confirmation Page Overrides

> **PROJECT:** Smart Drink (`https://drinks.hmmh.click/checkout`)
> **Page Type:** 3-Step Conversion Funnel (`Giỏ hàng → Thanh toán → Hoàn tất`)
> **Views / Components:** `CheckoutView.vue` (`step: 'form' | 'confirmed'`), `ProgressSteps.vue`, `SectionHeader.vue`, `FormField.vue`, `RadioCard.vue`, `DrinkThumbnail.vue`

> ⚠️ **OVERRIDE LOGIC:** Các quy tắc dưới đây ghi đè phần tương ứng trong `design-system/smart-drink/MASTER.md`.

---

## 1. Layout & Sticky Order Summary Overrides

- **Max Width:** `max-w-6xl` (`1152px`), padding `px-4 sm:px-6 lg:px-8`.
- **Two-Column Asymmetric Layout (`md:grid` / `md:flex`):**
  - Cột trái (~62%): `ProgressSteps` phía trên, nối tiếp 5 khối `SectionHeader` đánh số (`1. Món đã chọn`, `2. Thông tin khách hàng`, `3. Hình thức nhận đồ`, `4. Ghi chú thêm`, `5. Phương thức thanh toán giả lập`).
  - Cột phải (~38%): Panel **"Đơn hàng của bạn"** (`sticky top-24` từ breakpoint `md:` trở lên).
- **Quy tắc Flexbox Sticky Bắt buộc:** Container bọc 2 cột **không đặt `items-start` hoặc `self-start` lên `<aside>`**; giữ `items-stretch` mặc định để `<aside>` cao bằng cột trái, cho phép card sticky bên trong trượt mượt mà theo cuộn trang.
- **Empty Cart Guard:** Tự động điều hướng về `/` nếu giỏ hàng rỗng khi vào `/checkout` hoặc khi người dùng xóa hết món ở bước 1.

---

## 2. Stepper, Guest Flow & Form Accessibility Overrides

- **Guest vs. Customer Block (Bước 2):**
  - Customer đăng nhập: hiển thị tên & email dạng readout khóa sửa.
  - Guest: input `customer_name` (`2–100` ký tự) kèm khung thông báo info nhẹ (`--color-info-bg`) giải thích đơn khách vãng lai không lưu vào Lịch sử đơn hàng và không mở chức năng Đánh giá.
- **Tùy chỉnh từng món (Bước 1):**
  - Đường (`0% / 30% / 50% / 70% / 100%`) và Đá (`no_ice / less_ice / normal_ice / extra_ice`) nhóm bằng `fieldset` + `legend` rõ ngữ nghĩa; giá tiền và thành tiền dùng `font-mono tabular-nums`.
- **Error Summary & Preserve Input (WCAG 2.2):**
  - Khi validate client hoặc server `422` thất bại: hiển thị khối Error Summary (`role="alert" tabindex="-1"`) ngay trên đầu cột form với link nhảy tới từng input lỗi, đồng thời gắn `aria-describedby` dưới từng `FormField`.
  - **Không reset** `customer_name`, `order_type`, `occasion` hay lựa chọn đường/đá khi gửi đơn lỗi.
- **Confirmation State (`step === 'confirmed'`):**
  - Card căn giữa `max-w-xl`, thay emoji `✅` bằng SVG `CheckCircle2` (`48px`, màu `--color-success`), mã đơn hàng hiển thị bằng `font-mono font-bold`, nút CTA chính quay về Menu và nút phụ xem Lịch sử (chỉ hiện khi đã đăng nhập).
  - Không hiển thị bản đồ giả lập hoặc trường địa chỉ giao hàng (không thuộc phạm vi quán tại chỗ/mang đi).
