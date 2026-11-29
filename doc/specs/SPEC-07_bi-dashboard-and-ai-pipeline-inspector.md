# SPEC-07: Dashboard Phân tích Trực quan (BI Charts) & Trình soi Hộp đen AI (AI Pipeline Inspector)

> **Trạng thái:** `DONE — Đã hoàn thành trên Cổng Quản trị Local (Chart.js + vue-chartjs, 3 Tab BI & AI Inspector, ẩn email abc***@domain)`  
> **Mức ưu tiên:** `P1 — Rất nên làm (Điểm nhấn Explainable AI & Quản trị)`  
> **Phụ thuộc:** [SPEC-01](SPEC-01_allergy-hard-filter-and-feedback-loop.md), [SPEC-02](SPEC-02_hybrid-multi-signal-and-cold-start.md), [SPEC-03](SPEC-03_offline-evaluation-and-ab-testing.md)  
> **Giá trị khi bảo vệ đồ án:** Biến trang báo cáo từ bảng số đơn giản thành một **Analytics Dashboard** trực quan có biểu đồ tương quan thời tiết–doanh thu, đồng thời cung cấp công cụ **AI Pipeline Inspector** giúp hội đồng nhìn tận mắt từng bước tính toán của thuật toán gợi ý thay vì xem AI như một "hộp đen".

---

## 1. Hiện trạng & Hạn chế

- `frontend/src/views/AdminReportsView.vue` hiện chỉ gồm 1 card Tổng doanh thu, 1 bảng Top món bán chạy và 3 ô số về tỷ lệ chuyển đổi gợi ý — hoàn toàn chưa có biểu đồ trực quan.
- Dữ liệu phong phú đã và sẽ lưu trong `recommendation_logs` (`context_snapshot`, `candidate_drink_ids`, `final_ranked_ids`, `score_breakdown`, `llm_explanation`, `latency_ms`, `tokens`) hiện chưa có giao diện quản trị để tra cứu, kiểm chứng và gỡ lỗi.

---

## 2. Yêu cầu chức năng

### 2.1. Khu vực BI Dashboard (Biểu đồ trực quan)
Sử dụng thư viện nhẹ chuẩn Vue 3 (**Apache ECharts** hoặc **Chart.js + vue-chartjs**) với bảng màu đồng bộ design system caramel `#b45309`:

1. **Biểu đồ Doanh thu & Số đơn theo thời gian (Combo Line + Bar Chart):**
   - Nhóm theo ngày (khi khoảng lọc `<= 31 ngày`) hoặc theo tuần/tháng (khi `> 31 ngày`).
   - Có KPI cards so sánh phần trăm tăng/giảm với kỳ trước (*Period-over-Period*): Tổng doanh thu, Tổng đơn hoàn tất, Giá trị đơn trung bình (AOV), Tỷ lệ hủy đơn.
2. **Biểu đồ Phân bố đơn hàng theo Khung giờ cao điểm (Peak Hours Bar Chart):**
   - Thống kê lượng đơn theo 24 giờ (hoặc 4 khung giờ sáng/trưa/chiều/tối) giúp chủ quán bố trí nhân sự.
3. **Biểu đồ Tương quan Thời tiết / Nhiệt độ ↔ Danh mục đồ uống (Context Correlation Stacked Bar / Heatmap):**
   - Khai thác `orders.context_snapshot.temperature` (từ SPEC-01) để trực quan hóa tỷ trọng đồ uống **Lạnh / Nóng / Trà trái cây / Cà phê** theo 3 ngưỡng nhiệt độ (`<= 20°C`, `21–27°C`, `>= 28°C`).
   - *Rất khớp trực tiếp với luận điểm cốt lõi của đề tài!*
4. **Biểu đồ So sánh Hiệu quả A/B các chiến lược AI (từ SPEC-03):**
   - Biểu đồ cột nhóm so sánh **CTR**, **Add-to-Cart Rate**, **Conversion Rate** và **Latency trung bình** giữa `rule_based`, `semantic_only`, `hybrid`, `hybrid_llm`.
5. **Xuất báo cáo CSV:** Nút *"Xuất CSV"* tải dữ liệu thống kê (định dạng UTF-8 BOM để mở Excel tiếng Việt không lỗi font).

### 2.2. Trình soi Hộp đen AI — AI Recommendation Pipeline Inspector
Thêm tab hoặc trang con `/admin/ai-inspector` (hoặc tab thứ 2 ngay trong `AdminReportsView.vue`):

1. **Danh sách lịch sử phiên gợi ý (`recommendation_logs` phân trang):**
   - Bộ lọc theo ngày, `strategy`, `user_id`, có/không chuyển đổi thành đơn hàng, và loại gợi ý (`profile` vs `ai_barista`).
   - Hiển thị nhanh: Thời gian, Khách hàng, Ngữ cảnh (`33°C · 14:20 · Trời nắng`), Chiến lược (`hybrid_llm`), Độ trễ (`2.4s`), Chi phí (`$0.0003`), Trạng thái chuyển đổi (`Đã đặt món #2`).
2. **Màn hình chi tiết 1 phiên gợi ý (Pipeline Visualizer 4 giai đoạn):**
   - **Giai đoạn 1 — Input & Context:** Hồ sơ user (`taste_tags`, `avoid_allergens`, `user_tier`), câu hỏi AI Barista + constraints trích xuất (nếu có), thời tiết/giờ.
   - **Giai đoạn 2 — Phễu Pre-filter (Funnel Visualization):**
     `50 món menu` → `-12 món (dị ứng)` → `-8 món (nhiệt độ)` → `30 ứng viên hợp lệ`.
   - **Giai đoạn 3 — Bảng điểm Top 10 ứng viên (`score_breakdown`):**
     Hiển thị thanh ngang phân rã điểm từng tín hiệu: `Semantic` | `Collaborative` | `Context` | `Rating` | `Penalty` → **Tổng điểm Hybrid**.
   - **Giai đoạn 4 — LLM Re-rank Diff (So sánh trước & sau Re-rank):**
     Hiển thị 2 cột đối chiếu thứ hạng trước LLM (`#1..#10`) và Top 5 sau LLM (`#1..#5`) kèm mũi tên thăng hạng (`▲ +3`), tụt hạng (`▼ -1`), lý do LLM sinh cho từng món, cùng thông số `prompt_tokens`, `completion_tokens`, `llm_latency_ms`.

---

## 3. Hợp đồng API (Admin Only)

Toàn bộ route nằm dưới prefix `/api/admin/reports` với Form Request validation chặt chẽ (`ReportFilterRequest` — giải quyết `API-01`):

| Method | Route | Chức năng |
|---|---|---|
| GET | `/api/admin/reports/overview` | KPI tổng quan + % so với kỳ trước + chuỗi doanh thu/số đơn theo ngày |
| GET | `/api/admin/reports/peak-hours` | Thống kê số đơn & doanh thu theo khung giờ trong ngày |
| GET | `/api/admin/reports/weather-correlation` | Tương quan nhiệt độ (`<=20`, `21-27`, `>=28`, `unknown`) với `temperature_type` & `category` |
| GET | `/api/admin/reports/best-selling-drinks` | *(Giữ nguyên API cũ, thêm validation)* |
| GET | `/api/admin/reports/recommendation-effectiveness` | *(Tối ưu bỏ N+1 query, giữ tương thích schema cũ)* |
| GET | `/api/admin/reports/ab-comparison` | *(Định nghĩa ở SPEC-03)* |
| GET | `/api/admin/reports/recommendation-logs` | Danh sách phân trang `recommendation_logs` có filter |
| GET | `/api/admin/reports/recommendation-logs/{log}` | Chi tiết đầy đủ 4 giai đoạn pipeline (kèm tên món map từ `candidate_drink_ids` & `final_ranked_ids`, kể cả món đã soft-delete) |
| GET | `/api/admin/reports/export` | Tải file CSV (UTF-8 BOM) cho báo cáo bán hàng trong khoảng lọc |

---

## 4. Tối ưu Truy vấn SQL

- **Bỏ N+1 trong `recommendationEffectiveness`:** Thay vòng lặp query `OrderItem` cho từng log bằng 1–2 truy vấn gom theo `user_id` + khung thời gian hoặc `JOIN` trực tiếp rồi map trong PHP (giảm từ `500` queries xuống `2` queries).
- **Trích xuất JSON trong MySQL 8 & tương thích SQLite test:**
  - Vì PHPUnit chạy trên SQLite in-memory còn production chạy MySQL 8, phần tổng hợp `weather-correlation` nên đọc tập `orders` đã lọc ngày (`select(['id', 'context_snapshot'])` + eager load `items.drink:id,category,temperature_type`) rồi aggregate bằng PHP Collection hoặc viết helper tương thích cả 2 driver để test suite 100% đồng nhất với production.

---

## 5. Thiết kế Giao diện (Frontend Vue 3)

- Cấu trúc tab rõ ràng trong `AdminReportsView.vue`:
  - **Tab 1: Doanh thu & Kinh doanh** (KPI cards, Biểu đồ doanh thu, Khung giờ cao điểm, Tương quan thời tiết, Bảng Best-sellers, Nút Xuất CSV).
  - **Tab 2: Hiệu quả AI & A/B Testing** (Biểu đồ so sánh chiến lược, Biểu đồ chuyển đổi theo vị trí `#1`–`#5`, Tổng chi phí & latency OpenAI).
  - **Tab 3: AI Pipeline Inspector** (Bảng tra cứu phiên gợi ý + Modal/Drawer trực quan hóa 4 giai đoạn pipeline & bảng so sánh trước/sau LLM Re-rank).
- Tất cả biểu đồ phải responsive trên tablet/desktop, có skeleton loading và empty state rõ ràng khi khoảng ngày chưa có dữ liệu.

---

## 6. Kế hoạch Kiểm thử & Acceptance Criteria

- **Feature Tests (`ReportTest.php` & `SurfaceIsolationTest.php`):**
  - Validation `422` khi `from > to`, `limit <= 0`, `window_hours <= 0`, `from` sai định dạng ngày, `source` không hợp lệ.
  - Chặn `guest` (`401`), `customer` (`403`) và trả `404` trên `APP_SURFACE=public` cho tất cả 6 endpoint mới.
  - `overview` & `peak-hours`: tính đúng KPI, so sánh kỳ trước (PoP), chuỗi thời gian, 24 giờ và 4 ca trên đơn `done`.
  - `weather-correlation`: phân nhóm chính xác 4 dải nhiệt độ (`<=20`, `21-27`, `>=28`, `unknown`), bao gồm món đã soft-delete.
  - `recommendation-effectiveness`: xác nhận bỏ N+1 (`<= 4` SQL queries cho cả tập log), giữ nguyên kết quả và contract cũ.
  - `recommendation-logs` & `recommendation-logs/{log}`: lọc chuẩn (`strategy`, `source`, `converted`, `user_id`), che email đúng quy tắc `abc***@domain`, map món đã soft-delete, trả phễu pre-filter và `rank_delta` chính xác.
  - `export`: trả `Content-Type: text/csv; charset=UTF-8` có UTF-8 BOM `\xEF\xBB\xBF` và dữ liệu tiếng Việt sạch công thức CSV injection.
- **Kết quả xác minh thực tế:**
  - Full PHPUnit trên Docker image sạch: **170 tests / 1,801 assertions pass** (`00:02.560`); Laravel Pint `--test` 7/7 file pass.
  - Frontend `oxlint` (0 warnings/errors trên 58 files) + `eslint` + `vite build` pass; `AdminReportsView` tách chunk riêng lazy-loaded trên `admin-site` và `CLEAN_PUBLIC_BUNDLE` sạch 100% trên `site`.
  - Live smoke checks pass: `https://drinks.hmmh.click/api/admin/reports/overview` & `/recommendation-logs` → `404`; `http://127.0.0.1:8088/admin/reports` & `/admin/ai-inspector` → `200`; `/api/admin/reports/overview` chưa auth → `401`.

---

## 7. Quyết định đã chốt

1. **Thư viện biểu đồ:** Chọn **Chart.js (`chart.js` + `vue-chartjs`)** lazy-load riêng trong chunk `AdminReportsView` của Cổng Quản trị Local, kết hợp **CSS/SVG tự vẽ** cho phễu Pre-filter, phễu chuyển đổi và thanh phân rã `score_breakdown`.
2. **Ẩn danh dữ liệu trong AI Inspector:** Bổ sung nút gạt **"Ẩn email khách"** (mặc định **Bật**), che theo định dạng `abc***@domain` (giữ 3 ký tự đầu phần trước `@`, thay phần còn lại bằng `***`).
