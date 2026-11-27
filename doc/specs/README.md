# Bộ SPEC Nâng cấp Smart Drink cho Đồ án Tốt nghiệp

> **Trạng thái bộ tài liệu:** `DRAFT — Chờ rà soát & phê duyệt`  
> **Cơ sở tham chiếu:** Codebase hiện tại trên nhánh `fix` (Laravel 13 / PHP 8.3, MySQL 8, Redis 7, Vue 3, OpenAI API, Docker Compose production) và [SPEC cốt lõi](../SPEC_smart-drink-recommendation-app.md).  
> **Mục đích:** Chi tiết hóa từng hạng mục nâng cấp thành SPEC độc lập để người dùng rà soát, chọn lọc phạm vi theo thời gian/nhân sự trước khi bắt đầu chỉnh sửa mã nguồn.

---

## 1. Danh mục các file SPEC

| Mã | File SPEC | Nhóm giá trị | Ưu tiên | Độ phức tạp | Phụ thuộc |
|---|---|---|---|---|---|
| **SPEC-01** | [SPEC-01_allergy-hard-filter-and-feedback-loop.md](SPEC-01_allergy-hard-filter-and-feedback-loop.md) | Vá lỗ hổng AI & nghiệp vụ cốt lõi | **P0 — Bắt buộc** | Trung bình | Không |
| **SPEC-02** | [SPEC-02_hybrid-multi-signal-and-cold-start.md](SPEC-02_hybrid-multi-signal-and-cold-start.md) | Chiều sâu thuật toán Recommendation | **P0 — Ăn điểm AI** | Trung bình – Cao | SPEC-01 |
| **SPEC-03** | [SPEC-03_offline-evaluation-and-ab-testing.md](SPEC-03_offline-evaluation-and-ab-testing.md) | Thực nghiệm khoa học & số liệu báo cáo | **P0 — Ăn điểm AI** | Trung bình | SPEC-01, SPEC-02 |
| **SPEC-04** | [SPEC-04_natural-language-ai-barista.md](SPEC-04_natural-language-ai-barista.md) | Trải nghiệm AI tương tác (Demo "Wow") | **P1 — Rất nên làm** | Trung bình | SPEC-01, SPEC-02 |
| **SPEC-04.5** | [SPEC-04.5_local-admin-surface-isolation.md](SPEC-04.5_local-admin-surface-isolation.md) | Bảo mật kiến trúc & cô lập cổng Quản trị | **P0 — Bảo mật** | Trung bình | Độc lập (trước SPEC-05) |
| **SPEC-05** | [SPEC-05_realtime-websocket-kds-and-table-qr.md](SPEC-05_realtime-websocket-kds-and-table-qr.md) | Demo thực tế đa thiết bị (WebSocket + QR) | **P1 — Ăn điểm Demo** | Cao | SPEC-04.5 (khuyến nghị) |
| **SPEC-06** | [SPEC-06_size-topping-and-online-payment.md](SPEC-06_size-topping-and-online-payment.md) | Hoàn thiện nghiệp vụ F&B & Thanh toán | **P1 — Tính thương mại** | Cao | Không |
| **SPEC-07** | [SPEC-07_bi-dashboard-and-ai-pipeline-inspector.md](SPEC-07_bi-dashboard-and-ai-pipeline-inspector.md) | Trực quan hóa dữ liệu & Explainable AI | **P1 — Rất nên làm** | Trung bình | SPEC-01, SPEC-02, SPEC-03 |
| **SPEC-08** | [SPEC-08_scalability-caching-and-observability.md](SPEC-08_scalability-caching-and-observability.md) | Hiệu năng, mở rộng & kiểm soát chi phí LLM | **P2 — Điểm cộng kỹ thuật** | Trung bình | SPEC-02, SPEC-03 |
| **SPEC-09** | [SPEC-09_testing-ci-cd-load-testing-and-p1-cleanup.md](SPEC-09_testing-ci-cd-load-testing-and-p1-cleanup.md) | Đảm bảo chất lượng, CI/CD, k6 & nợ P1 | **P1/P2 — Báo cáo QA** | Trung bình | Độc lập (nên chạy xuyên suốt) |

---

## 2. Gợi ý 3 gói phạm vi theo quỹ thời gian

### Gói A — Tối ưu điểm AI & Nghiên cứu (3–4 tuần, 1–2 người)
Tập trung tối đa vào hàm lượng khoa học và tránh mọi câu hỏi vặn về thuật toán:
- Bắt buộc: **SPEC-01** + **SPEC-02** + **SPEC-03** + **SPEC-07**
- Khuyến nghị thêm: **SPEC-04** + phần dọn nợ P1 & Load Test của **SPEC-09**

### Gói B — Cân bằng AI + Demo ấn tượng trước hội đồng (5–6 tuần, 2–3 người)
Kết hợp chiều sâu AI với trải nghiệm demo đa thiết bị ngay tại phòng bảo vệ:
- Toàn bộ Gói A + **SPEC-05** (WebSocket + Barista KDS + Table QR) + **SPEC-06** (tối thiểu phần Size/Topping + VietQR sandbox)

### Gói C — Đồ án xuất sắc toàn diện chuẩn Production (7–8 tuần, nhóm 3–4 người)
Triển khai đầy đủ từ **SPEC-01** đến **SPEC-09**, sẵn sàng cả về thuật toán, sản phẩm thương mại, hạ tầng mở rộng và số liệu kiểm thử định lượng.

---

## 3. Sơ đồ phụ thuộc giữa các SPEC

```mermaid
flowchart TD
    S1["SPEC-01: Allergy Filter, Feedback Loop & Order Context"]
    S2["SPEC-02: Hybrid Multi-Signal & Cold-Start"]
    S3["SPEC-03: Offline Eval & A/B Testing"]
    S4["SPEC-04: Natural-Language AI Barista"]
    S45["SPEC-04.5: Local Admin Surface Isolation"]
    S5["SPEC-05: WebSocket Reverb, KDS & Table QR"]
    S6["SPEC-06: Size, Topping & Payment Sandbox"]
    S7["SPEC-07: BI Dashboard & AI Pipeline Inspector"]
    S8["SPEC-08: Caching, Vector Scale & Observability"]
    S9["SPEC-09: Vitest, Playwright, CI/CD, k6 & P1 Cleanup"]

    S1 --> S2
    S2 --> S3
    S2 --> S4
    S1 --> S4
    S45 --> S5
    S3 --> S7
    S2 --> S7
    S2 --> S8
    S3 --> S8
    S5 -.-> S6
```

---

## 4. Nguyên tắc chung khi rà soát & triển khai

1. **Tương thích ngược (Backward Compatibility):** Mọi thay đổi DB và API phải giữ tương thích với dữ liệu hiện tại trên MySQL production và 87 bài test PHPUnit sẵn có; không xóa cột đang sử dụng khi chưa migrate dữ liệu.
2. **Quy ước dự án:** Giữ `snake_case` cho DB/API JSON, Form Request cho validation, Service cho nghiệp vụ/tích hợp ngoài, Resource cho JSON output, và toàn bộ HTTP call frontend đi qua `frontend/src/services/api.js`.
3. **An toàn dữ liệu & chi phí:** Không commit secret/API key; mọi lời gọi OpenAI/Weather/Payment đều có timeout, `try/catch`, circuit breaker và fallback; toàn bộ automated tests mock/fake dịch vụ ngoài.
4. **Cập nhật tài liệu đồng bộ:** Khi mỗi SPEC được duyệt và triển khai xong, cần cập nhật `AGENTS.md`, `doc/SPEC_smart-drink-recommendation-app.md`, `doc/database/DATABASE_SCHEMA.md` và `doc/UI_DESIGN_TEMPLATE.md`.
