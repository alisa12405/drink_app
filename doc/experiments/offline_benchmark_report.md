# Báo cáo Thực nghiệm Đánh giá Offline (SPEC-03)

- **Thời điểm chạy:** 2026-11-26T11:56:57+00:00
- **Nguồn dữ liệu (`--source`):** benchmark
- **Số user đủ điều kiện:** 50
- **Số đơn Train:** 600 | **Số phiên Test:** 150 (Temporal Split 80%)
- **Cutoff K:** 5 | **LLM sample (`hybrid_llm`):** 30 | **Zero Data Leakage:** Có

## Bảng so sánh 5 chiến lược

| Mô hình | Cases | HR@5 | P@5 | R@5 | NDCG@5 | MRR | ILD@5 | Coverage | Allergy Viol. | Latency p50/p95 | Est. Cost/1k |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| M1: Global Popularity | 150 | 0.2733 | 0.0627 | 0.1867 | 0.1271 | 0.1330 | 0.3877 | 10.00% | 30.00% | 1.00 / 1.17 ms | $0.0000 |
| M2: Rule-based Context | 150 | 0.3933 | 0.0987 | 0.3167 | 0.2174 | 0.2102 | 0.3800 | 34.00% | 30.00% | 1.03 / 1.28 ms | $0.0000 |
| M3: Semantic Only | 150 | 0.4200 | 0.0893 | 0.2767 | 0.1800 | 0.1876 | 0.2770 | 82.00% | 0.00% | 19.98 / 21.21 ms | $0.0000 |
| M4: Hybrid Multi-Signal | 150 | 0.4667 | 0.1213 | 0.3500 | 0.2547 | 0.2663 | 0.3651 | 92.00% | 0.00% | 1138.57 / 1265.07 ms | $0.0000 |
| M5: Hybrid + LLM Re-rank | 30* | 0.6333 | 0.1400 | 0.4500 | 0.3016 | 0.3061 | 0.3737 | 82.00% | 0.00% | 7063.91 / 8773.97 ms | $0.4346 |

> *Ghi chú: Dấu `*` thể hiện chiến lược `M5 (Hybrid + LLM Re-rank)` được chạy trên mẫu ngẫu nhiên xác định (`seed = 42`) để kiểm soát chi phí OpenAI API.* 
