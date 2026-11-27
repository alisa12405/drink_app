# Preferences & Order History Page Overrides

> **PROJECT:** Smart Drink (`/preferences`, `/orders` · `requiresAuth: true`)
> **Page Type:** Authenticated Customer Account Workflows
> **Views / Components:** `PreferenceView.vue`, `OrderHistoryView.vue`, `BaseCard.vue`, `SectionHeader.vue`, `RadioCard.vue`, `FormField.vue`, `BaseButton.vue`

> ⚠️ **OVERRIDE LOGIC:** Các quy tắc dưới đây ghi đè phần tương ứng trong `design-system/smart-drink/MASTER.md`.

---

## 1. Layout & Rhythm Overrides

- **Max Width:** `max-w-4xl` (`896px`) căn giữa để tối ưu độ rộng đọc thẻ thông tin và radio card mà không bị dàn trải quá rộng trên màn hình `1440px+`.
- **Spacing:** Các section cách nhau `space-y-6` (`24px`), tôn trọng `prefers-reduced-motion` cho mọi hiệu ứng mở/đóng chi tiết đơn hoặc chip.

---

## 2. `PreferenceView.vue` — Hồ sơ Khẩu vị & Dị ứng

- **Khối 1 — Sở thích vị giác (`taste_tags`):**
  - Chip preset (`TASTE_TAG_PRESETS`) dùng `<button type="button" :aria-pressed="isSelected">` với `whitespace-nowrap`, `min-h-[40px]` để chạm dễ trên mobile, trạng thái chọn nổi bật bằng viền `border-primary`, nền `bg-secondary` và icon `Check` (`14px`) thay vì chỉ đổi màu nền.
  - Ô thêm tag tuỳ ý đi kèm nút `Thêm`, chip tự nhập hiển thị nút xóa `X` có `aria-label="Xóa thẻ <tag>"`.
- **Khối 2 — Đường & Đá mặc định:** Dùng lưới `RadioCard` 2 cột (mobile) / 4–5 cột (desktop), có border & check indicator rõ ràng.
- **Khối 3 — Dị ứng (`allergies` & ghi chú):** Checkbox/pill cho 5 nhóm chuẩn (`dairy`, `caffeine`, `nuts`, `soy`, `gluten`) + textarea `FormField` (`multiline`). Nhấn mạnh bằng helper text rằng bộ lọc dị ứng sẽ **loại cứng** món chứa thành phần tương ứng khỏi gợi ý AI.
- **Khối Readout `profile_text`:** Card nền `--color-muted` (`#F1EDE6`), viền nét đứt `border-dashed`, icon `Sparkles`, chú thích rõ đây là văn bản hệ thống tự tổng hợp để tính vector sở thích (read-only).

---

## 3. `OrderHistoryView.vue` — Lịch sử Đơn & Đánh giá 1 Lần

- **Order Card Structure:**
  - Header: Mã đơn (`font-mono font-bold`), thời gian tạo, badge hình thức nhận đồ (icon `Store` cho Dùng tại quán / `ShoppingBag` cho Mang đi — thay emoji `🏠`/`🥤`), và badge trạng thái có cả icon + text (`Clock` Chờ xác nhận, `ChefHat` Đang pha chế, `CheckCircle2` Hoàn tất, `XCircle` Đã hủy).
  - Body: Danh sách món dùng `DrinkThumbnail`, hiển thị rõ đường/đá/ghi chú và đơn giá `tabular-nums`.
  - Footer: Tổng tiền (`font-mono font-bold text-primary`) + nút **Hủy đơn** (`variant="danger"`, `fullWidth: false`) chỉ hiện khi `status === 'pending'`.
- **One-Time Rating Interaction (chỉ đơn `done`):**
  - Bộ chọn sao 1–5 dùng `role="radiogroup"` với các nút có `aria-label="Đánh giá X sao"`, hỗ trợ điều hướng phím mũi tên trái/phải; icon `Star` SVG tô màu `#D97706`.
  - Sau khi gửi thành công: khóa form đánh giá ngay trong UI và hiển thị huy hiệu `Lock` + chú thích *"Đã đánh giá · Không thể chỉnh sửa sau khi gửi"*.
- **Empty State & Pagination:** Trạng thái chưa có đơn dùng icon `PackageOpen` (`48px`) + `BaseButton` về Menu; bổ sung điều khiển phân trang rõ ràng khi lịch sử nhiều hơn 10 đơn.
