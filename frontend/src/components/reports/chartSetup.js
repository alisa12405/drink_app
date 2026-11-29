import {
  BarController,
  BarElement,
  CategoryScale,
  Chart as ChartJS,
  Filler,
  Legend,
  LinearScale,
  LineController,
  LineElement,
  PointElement,
  Tooltip,
} from 'chart.js'

ChartJS.register(
  CategoryScale,
  LinearScale,
  BarElement,
  LineElement,
  PointElement,
  BarController,
  LineController,
  Tooltip,
  Legend,
  Filler,
)

export const REPORT_PALETTE = {
  caramel: '#B45309',
  caramelLight: 'rgba(180, 83, 9, 0.78)',
  caramelSoft: 'rgba(245, 158, 11, 0.55)',
  amber: '#D97706',
  teal: '#0F766E',
  blue: '#2563EB',
  orange: '#C2410C',
  emerald: '#15803D',
  indigo: '#4F46E5',
  red: '#DC2626',
  slate: '#64748B',
  grid: 'rgba(148, 163, 184, 0.22)',
  tick: '#6B5848',
}

export const CATEGORY_CHART_COLORS = [
  '#B45309',
  '#0F766E',
  '#2563EB',
  '#D97706',
  '#4F46E5',
  '#15803D',
  '#DC2626',
  '#64748B',
]

export const FONT_SANS = "'Be Vietnam Pro', system-ui, sans-serif"
export const FONT_MONO = "'JetBrains Mono', ui-monospace, monospace"

export function formatVnd(value) {
  return `${Math.round(Number(value ?? 0)).toLocaleString('vi-VN')} ₫`
}

export function formatShortVnd(value) {
  const num = Number(value ?? 0)
  if (num >= 1_000_000) return `${(num / 1_000_000).toFixed(1).replace(/\.0$/, '')}M`
  if (num >= 1_000) return `${Math.round(num / 1_000)}k`
  return String(Math.round(num))
}

export function maskEmailAddress(email) {
  if (!email || typeof email !== 'string') return '—'
  const atIndex = email.lastIndexOf('@')
  if (atIndex === -1) return `${email.slice(0, 3)}***`
  const local = email.slice(0, atIndex)
  const domain = email.slice(atIndex + 1)
  return `${local.slice(0, 3)}***@${domain}`
}

export const STRATEGY_LABELS = {
  ai_barista_rag: 'AI Barista RAG (Ngôn ngữ tự nhiên)',
  ai_barista_fallback: 'AI Barista (Dự phòng)',
  ai_barista_no_match: 'AI Barista (Không khớp điều kiện)',
  ai_barista_out_of_scope: 'AI Barista (Ngoài phạm vi)',
  hybrid_llm: 'M5: Hybrid + LLM Re-rank',
  hybrid: 'M4: Hybrid Multi-Signal',
  semantic_only: 'M3: Semantic Embedding',
  semantic_fallback: 'M4: Hybrid (Semantic fallback)',
  rule_based: 'M2: Rule-based ngữ cảnh',
  profile_rule_fallback: 'M2/M4: Fallback hồ sơ',
  popular: 'M1: Phổ biến toàn quán',
  popular_fallback: 'M1/M4: Fallback phổ biến',
  unknown: 'Dữ liệu cũ (chưa gắn nhãn)',
}

export const VARIANT_LABELS = {
  treatment_hybrid_llm: 'Nhóm Hybrid + LLM',
  treatment_hybrid: 'Nhóm Hybrid',
  control_rule: 'Nhóm đối chứng (Rule)',
  admin_override: 'Admin Demo',
  default: 'Mặc định',
}

export function strategyTitle(strategy) {
  return STRATEGY_LABELS[strategy] ?? strategy ?? '—'
}

export function variantTitle(variant) {
  return VARIANT_LABELS[variant] ?? variant ?? 'Mặc định'
}
