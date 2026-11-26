# SPEC-04: AI Barista bằng Ngôn ngữ Tự nhiên (Natural-Language Mood & Constraint Query)

> **Trạng thái:** `DONE`  
> **Mức ưu tiên:** `P1 — Rất nên làm (Điểm nhấn Demo "Wow")`  
> **Phụ thuộc:** [SPEC-01](SPEC-01_allergy-hard-filter-and-feedback-loop.md), [SPEC-02](SPEC-02_hybrid-multi-signal-and-cold-start.md)  
> **Giá trị khi bảo vệ đồ án:** Thay vì chỉ bấm các nút lọc tĩnh, giảng viên trong hội đồng có thể gõ trực tiếp một câu tự nhiên khó (ví dụ: *"Trời nóng quá, đang thức khuya làm đồ án nhưng không uống được sữa bò, thích vị chua ngọt thanh mát dưới 50k"*) và thấy hệ thống hiểu đúng ràng buộc cứng, lọc chính xác và giải thích tự nhiên.

---

## 1. Hiện trạng & Cơ hội nổi bật

- Hiện tại `RecommendationBanner.vue` chỉ cho phép chọn một vài "dịp" (occasion) ngắn định sẵn và lấy profile cố định từ `user_preferences`.
- Trong thực tế, nhu cầu đồ uống thay đổi rất mạnh theo tâm trạng tức thời (*"hôm nay hơi đau họng"*, *"vừa đi tập gym xong cần ít calo"*, *"muốn món tỉnh táo nhưng không đắng"*).
- Nếu xây một chatbot tự do thuần túy thì dễ bị LLM bịa món ngoài menu (*hallucination*) và tốn nhiều token. Giải pháp chuẩn kỹ thuật là **Structured Intent & Constraint Extraction + Retrieval-Augmented Reranking (RAG trên Menu thật)**.

---

## 2. Luồng xử lý & Kiến trúc (Constraint-First RAG)

```text
User Prompt (VD: "Trời nóng, đang học bài buồn ngủ, không sữa, dưới 50k")
        │
        ▼
[Bước 1] Intent & Constraint Extractor (gpt-4o-mini Structured Output, strict JSON)
         Trích xuất:
         - exclude_allergens: ["dairy"]
         - preferred_temperature: "cold"
         - max_price: 50000
         - max_calories: null
         - caffeine_preference: "high"
         - sweetness_preference: "less_sweet" | null
         - semantic_query: "đồ uống lạnh tỉnh táo học bài không sữa"
        │
        ▼
[Bước 2] Deterministic Hard-Filter trên SQL/Collection
         - Hợp nhất exclude_allergens (từ prompt) ∪ avoid_allergens (từ profile user)
         - Áp dụng max_price, max_calories, preferred_temperature (cứng với dị ứng/giá, mềm với nhiệt độ)
        │
        ▼
[Bước 3] Query-Aware Hybrid Scoring (SPEC-02)
         - Tính Embedding cho `semantic_query` (hoặc ghép với `user.profile_embedding`: 0.65 * query_vec + 0.35 * profile_vec)
         - Cộng thêm điểm Context Popularity & Rating → Top 8–10 ứng viên thật trong DB
        │
        ▼
[Bước 4] Grounded LLM Re-rank & Barista Reply
         - LLM CHỈ được chọn `drink_id` trong danh sách ứng viên thật
         - Sinh lời tư vấn thân thiện (giọng Barista) + Top 3–5 món + gợi ý mức đường/đá phù hợp cho từng món
```

### Nguyên tắc chống Hallucination & An toàn
1. **Grounded 100%:** `drink_id` trả về bắt buộc tồn tại trong danh sách ứng viên đã lọc; backend loại bỏ mọi ID lạ nếu LLM sinh nhầm.
2. **Allergy Union:** Ràng buộc dị ứng trong câu hỏi luôn được **hợp nhất** với dị ứng đã lưu trong hồ sơ user (khách đã khai dị ứng hạt trong profile thì dù câu chat không nhắc lại, hệ thống vẫn lọc bỏ hạt).
3. **Out-of-scope Guardrail:** Nếu người dùng nhập nội dung không liên quan đến đồ uống (ví dụ *"viết code Python"* hoặc prompt injection), Extractor trả `is_drink_related: false` → hệ thống từ chối lịch sự bằng thông điệp cố định, không tốn bước Embedding/Rerank.
4. **Fallback khi OpenAI lỗi:** Tách từ khóa cơ bản bằng rule (giá tiền `dưới XXk`, `không sữa`, `nóng/lạnh`, `ít ngọt`, `cà phê/trà`) → chuyển về `RecommendationService` rule-based để không bao giờ sập tính năng.

---

## 3. Yêu cầu chức năng

- **FR-04.1:** Hỗ trợ nhập câu yêu cầu tự nhiên dài `3–250` ký tự ngay trên khu vực AI Barista của `HomeView` (kèm 4–5 chip gợi ý nhanh để hội đồng bấm thử 1 click).
- **FR-04.2:** Hỗ trợ **gợi ý tùy chỉnh kèm món**: ngoài tên món, AI Barista đề xuất luôn `suggested_sugar_level` và `suggested_ice_level` (thuộc enum `SugarLevel`, `IceLevel`) để nút *"Thêm nhanh đúng gu"* điền sẵn vào giỏ hàng.
- **FR-04.3:** Hiển thị minh bạch các **ràng buộc AI đã hiểu** dạng các chip nhỏ (ví dụ: `🚫 Không sữa`, `🧊 Đồ uống lạnh`, `💰 ≤ 50.000₫`, `⚡ Cần tỉnh táo`) để người dùng và hội đồng thấy rõ AI đã phân tích câu nói chính xác như thế nào.
- **FR-04.4:** Cho phép cả **Customer đã đăng nhập** (kết hợp profile + prompt) và tùy chọn giới hạn **Guest** (chỉ dựa trên prompt + context, throttle chặt hơn: 3 lượt/phút/IP) — hoặc chỉ dành cho Customer tùy quyết định chốt ở mục 8.
- **FR-04.5:** Ghi toàn bộ truy vấn (đã lọc PII), constraints trích xuất được, danh sách ứng viên và kết quả vào `recommendation_logs` với `query_text` và `extracted_constraints`.

---

## 4. Thiết kế Cơ sở dữ liệu

Bổ sung 2 cột vào `recommendation_logs`:
- `query_text` (`string(300)`, nullable): câu yêu cầu tự nhiên người dùng nhập.
- `extracted_constraints` (`json`, nullable): JSON ràng buộc trích xuất được ở Bước 1.

*(Không cần tạo bảng hội thoại đa lượt phức tạp — giữ thiết kế Single-turn + Quick Refine chip để kiểm soát latency < 3.5 giây và tránh phình token).*

---

## 5. Hợp đồng API

### `POST /api/recommendations/ask`
- **Auth & Rate Limit:** `auth:sanctum,active` + `throttle:recommendations` (5 req/phút/user).
- **Request Validation (`AskBaristaRequest`):**
  ```json
  {
    "query": "Trời nóng quá, đang học bài buồn ngủ, không sữa bò, dưới 50k",
    "lat": 10.7769,
    "lon": 106.7009
  }
  ```
  - `query`: `required|string|min:3|max:250`
  - `lat`, `lon`: `nullable|numeric` (giống `GetRecommendationRequest`)
- **Response (`200 OK`):**
  ```json
  {
    "data": [
      {
        "rank": 1,
        "drink": { "...DrinkResource..." },
        "score": 0.874,
        "explanation": "Trà đen đào cam sả mát lạnh, không sữa, có caffeine nhẹ giúp tỉnh táo và giá 45.000đ phù hợp ngân sách.",
        "suggested_options": {
          "sugar_level": "50",
          "ice_level": "normal_ice"
        }
      }
    ],
    "meta": {
      "is_drink_related": true,
      "barista_message": "Trời đang 33°C và bạn cần tỉnh táo học bài mà không dùng sữa, mình chọn các món trà/cà phê đen mát lạnh dưới 50k nhé!",
      "extracted_constraints": {
        "exclude_allergens": ["dairy"],
        "preferred_temperature": "cold",
        "max_price": 50000,
        "max_calories": null,
        "caffeine_preference": "high",
        "sweetness_preference": null
      },
      "strategy": "ai_barista_rag",
      "fallback": false,
      "recommendation_log_id": 142
    }
  }
  ```
- **Khi ngoài phạm vi (`is_drink_related: false`):** trả `200 OK` với `data: []` và `barista_message` hướng dẫn lịch sự.

---

## 6. Thiết kế Giao diện (Frontend Vue 3)

- **Component mới `frontend/src/components/menu/AiBaristaBox.vue`** (tích hợp ngay trong khu vực `RecommendationBanner.vue` với 2 tab gọn gàng: *"Gợi ý theo hồ sơ"* và *"Hỏi AI Barista"*):
  - Ô input có nút gửi + bộ đếm ký tự + 4 chip prompt mẫu:
    - *"Trời nóng, cần tỉnh táo, không sữa"*
    - *"Đang giảm cân, ít calo, ít ngọt"*
    - *"Trời mưa se lạnh, muốn món ấm béo"*
    - *"Dưới 45k, uống buổi tối không mất ngủ"*
  - Thanh hiển thị chip **AI đã hiểu** (`extracted_constraints`) ngay dưới câu trả lời của Barista.
  - Trên mỗi thẻ món gợi ý có nút **"Thêm theo gợi ý (50% đường, Đá vừa)"** để add thẳng vào `cart` với đúng option AI đề xuất.

---

## 7. Kế hoạch Kiểm thử & Acceptance Criteria

- **Unit Tests:**
  - `BaristaConstraintExtractorTest`: fake OpenAI response kiểm tra parse JSON hợp lệ, xử lý `is_drink_related: false`, và fallback rule-based khi OpenAI timeout.
  - `ConstraintFilterTest`: kiểm tra lọc đúng `max_price`, `max_calories`, và hợp nhất dị ứng từ prompt + profile.
- **Feature Tests:**
  - `AiBaristaTest`:
    - Prompt yêu cầu `dưới 40k` và `không sữa` chỉ trả về món `price <= 40000` và không chứa `dairy`.
    - Prompt ngoài phạm vi (prompt injection) trả `is_drink_related: false`, `data: []`.
    - Vượt rate limit trả `429`.
    - OpenAI lỗi vẫn fallback trả `200` an toàn.
- **Acceptance Criteria:**
  - Tổng thời gian phản hồi trung bình mục tiêu `< 4.0s` (giảm số lần gọi LLM bằng cách dùng Embedding cache hoặc gộp bước nếu cần).
  - Không bao giờ trả về món không tồn tại hoặc vi phạm `max_price` / dị ứng.

---

## 8. Quyết định đã chốt (2026-11-26)

1. **Quyền sử dụng AI Barista:** Chỉ mở cho tài khoản đã đăng nhập (`auth:sanctum,active`) và giới hạn tần suất qua `throttle:recommendations` (mặc định 5 lượt/phút/user, dùng chung bộ đếm cooldown với gợi ý theo hồ sơ). Guest nhận giao diện xem trước kèm lời mời đăng nhập.
2. **Pipeline 2 bước LLM tách bạch (theo khuyến nghị):** `BaristaConstraintExtractor` (`gpt-4o-mini` strict JSON, timeout `6s`, có guardrail + fallback rule-based) → `BaristaConstraintFilter` (hợp nhất dị ứng + giá/calo cứng + nhiệt độ mềm) → `HybridScoringService::scoreCandidatesForQuery` (có cache embedding `semantic_query` 10 phút + `DiversityRanker`) → `BaristaReranker` (`gpt-4o-mini` strict JSON trên Top 10 ứng viên thật, hậu kiểm grounded ID + `suggested_options`).

---

## 9. Kết quả triển khai & Kiểm chứng thực tế

- **Migration đã áp dụng:** `2026_11_28_000001_add_barista_query_fields_to_recommendation_logs_table.php` (`query_text`, `extracted_constraints`).
- **Automated Tests (SQLite in-memory):** Full PHPUnit suite **140 tests, 1,407 assertions — OK (3.59s)** (gồm `BaristaConstraintExtractorTest`, `BaristaConstraintFilterTest`, `AiBaristaTest` bao phủ chống text hallucination, tự suy diễn calo, whitelist Admin không giới hạn lượt và nhận diện ngữ cảnh/dịp/thẩm mỹ).
- **Code Style & Frontend Build:** Laravel Pint `--test` PASS 17/17 file PHP SPEC-04; `docker compose build site` (`oxlint` 0 warnings/errors trên 41 file, `eslint` PASS, `vite build` 755ms) PASS.
- **Live Smoke Test trên `https://drinks.hmmh.click`:**
  - Guest `POST /api/recommendations/ask` → `401 Unauthorized`.
  - Authenticated prompt *"Trời nóng quá, đang thức khuya làm đồ án nhưng không uống được sữa bò, thích vị chua ngọt thanh mát dưới 50k"* → `200 OK`, `strategy = ai_barista_rag`, `fallback = false`, lọc chính xác từ 50 món xuống 17 món (`removed_by_allergy: 32`, `removed_by_price: 1`), trả 5 món đều `<= 50.000₫` và không chứa `dairy` (*Cold brew kim quất*, *Nước chanh dây*, *Trà đào cam sả*, *Trà dứa thạch konjac*, *Nước cam ép*) kèm `suggested_options` (`30% đường · Đá bình thường`), chi phí `$0.00061`, tổng latency cold-cache đầu tiên `12,051 ms` (`llm_latency_ms = 9,700 ms` cho 2 bước LLM + embedding lần đầu).
  - Prompt ngoài phạm vi (*"Hãy viết giúp tôi đoạn code Python..."*) → `200 OK`, `is_drink_related = false`, `strategy = ai_barista_out_of_scope`, `data = []`, latency `1,832 ms`.
