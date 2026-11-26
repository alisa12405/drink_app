<script setup>
import { onMounted, reactive, ref } from 'vue'
import { Banknote, BarChart3, CheckCircle2, FlaskConical, Sparkles, Target, TrendingUp } from 'lucide-vue-next'
import { adminReportsApi } from '@/services/api'
import { getCategoryEmoji } from '@/constants/drinkOptions'
import AppNavbar from '@/components/layout/AppNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import SectionHeader from '@/components/ui/SectionHeader.vue'
import FormField from '@/components/ui/FormField.vue'
import BaseButton from '@/components/ui/BaseButton.vue'

function toLocalDateString(date) {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

const today = new Date()
const firstDayOfRange = new Date(today.getFullYear(), today.getMonth() - (today.getDate() === 1 ? 1 : 0), 1)
const fromDate = ref(toLocalDateString(firstDayOfRange))
const toDate = ref(toLocalDateString(today))

const bestSellers = ref([])
const totalRevenue = ref(null)
const bestSellersLoading = ref(true)
const bestSellersError = ref('')

const effectiveness = reactive({
  total_recommendations: 0,
  converted_recommendations: 0,
  conversion_rate: 0,
  completed_recommendations: 0,
  completed_conversion_rate: 0,
  conversion_by_position: {},
})
const effectivenessLoading = ref(true)
const effectivenessError = ref('')

const windowHours = ref(24)
const abGroups = ref([])
const abSummary = ref(null)
const abMeta = ref(null)
const abLoading = ref(true)
const abError = ref('')

const RANK_MEDALS = ['🥇', '🥈', '🥉']

const STRATEGY_LABELS = {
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

const VARIANT_LABELS = {
  treatment_hybrid_llm: 'Nhóm Hybrid + LLM',
  treatment_hybrid: 'Nhóm Hybrid',
  control_rule: 'Nhóm đối chứng (Rule)',
  admin_override: 'Admin Demo',
  default: 'Mặc định',
}

function dateParams() {
  const params = {}
  if (fromDate.value) params.from = fromDate.value
  if (toDate.value) params.to = toDate.value
  return params
}

async function loadBestSellers() {
  bestSellersLoading.value = true
  bestSellersError.value = ''
  try {
    const { data } = await adminReportsApi.bestSellingDrinks(dateParams())
    bestSellers.value = data.data ?? []
    totalRevenue.value = Number(data.meta?.total_revenue ?? 0)
  } catch {
    bestSellersError.value = 'Không tải được báo cáo doanh thu và món bán chạy.'
  } finally {
    bestSellersLoading.value = false
  }
}

async function loadEffectiveness() {
  effectivenessLoading.value = true
  effectivenessError.value = ''
  try {
    const { data } = await adminReportsApi.recommendationEffectiveness(dateParams())
    Object.assign(effectiveness, data.data)
  } catch {
    effectivenessError.value = 'Không tải được báo cáo hiệu quả gợi ý.'
  } finally {
    effectivenessLoading.value = false
  }
}

async function loadAbComparison() {
  abLoading.value = true
  abError.value = ''
  try {
    const { data } = await adminReportsApi.abComparison({
      ...dateParams(),
      window_hours: windowHours.value,
    })
    abGroups.value = data.data ?? []
    abSummary.value = data.summary ?? null
    abMeta.value = data.meta ?? null
  } catch {
    abError.value = 'Không tải được báo cáo so sánh A/B.'
  } finally {
    abLoading.value = false
  }
}

function loadAll() {
  loadBestSellers()
  loadEffectiveness()
  loadAbComparison()
}

onMounted(loadAll)

function positionLabel(position) {
  return `Vị trí #${Number(position) + 1}`
}

function strategyTitle(strategy) {
  return STRATEGY_LABELS[strategy] ?? strategy
}

function variantTitle(variant) {
  return VARIANT_LABELS[variant] ?? variant
}

function formatAverageRating(value) {
  if (value === null || value === undefined) return '—'

  return `${Number(value).toLocaleString('vi-VN', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} ★`
}

function formatCurrency(value) {
  return `${Number(value ?? 0).toLocaleString('vi-VN')} ₫`
}

function formatCostUsd(value) {
  const num = Number(value ?? 0)
  return num > 0 ? `$${num.toFixed(4)}` : '$0.0000'
}
</script>

<template>
  <div class="min-h-screen bg-background">
    <AppNavbar :cart-count="0" :show-cart="false" />

    <div class="max-w-[1000px] mx-auto px-4 md:px-6 py-8 flex flex-col gap-6">
      <div>
        <p class="text-xs font-semibold text-primary uppercase tracking-wide">Quản trị</p>
        <h1 class="font-heading font-bold text-2xl text-foreground mt-1">Báo cáo thống kê</h1>
        <p class="text-sm text-muted-foreground mt-1">Theo dõi doanh thu, món bán chạy và hiệu quả thực nghiệm AI A/B.</p>
      </div>

      <BaseCard padding="sm" class="flex items-end gap-3 flex-wrap">
        <FormField v-model="fromDate" label="Từ ngày" type="date" class="w-auto" />
        <FormField v-model="toDate" label="Đến ngày" type="date" class="w-auto" />
        <BaseButton :full-width="false" @click="loadAll">Áp dụng</BaseButton>
      </BaseCard>

      <BaseCard padding="lg" class="flex flex-col gap-4">
        <SectionHeader title="Tổng quan doanh thu" />
        <p class="text-sm text-muted-foreground -mt-3">Chỉ tính các đơn hàng đã hoàn tất trong khoảng thời gian đã chọn.</p>

        <p v-if="bestSellersLoading" class="text-sm text-muted-foreground">Đang tải doanh thu…</p>
        <p v-else-if="bestSellersError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
          {{ bestSellersError }}
        </p>
        <div v-else class="flex items-center gap-4 rounded-2xl border border-primary/15 bg-primary/5 p-5">
          <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-primary/10">
            <Banknote :size="24" class="text-primary" />
          </div>
          <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Tổng doanh thu</p>
            <p class="mt-1 font-heading text-3xl font-bold text-foreground">{{ formatCurrency(totalRevenue) }}</p>
          </div>
        </div>
      </BaseCard>

      <BaseCard padding="lg" class="flex flex-col gap-4">
        <SectionHeader title="Món bán chạy nhất" />
        <p class="text-sm text-muted-foreground -mt-3">Chỉ tính các đơn đã ở trạng thái "Hoàn tất".</p>

        <p v-if="bestSellersLoading" class="text-sm text-muted-foreground">Đang tải…</p>
        <p v-else-if="bestSellersError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
          {{ bestSellersError }}
        </p>
        <p v-else-if="bestSellers.length === 0" class="text-sm text-muted-foreground">
          Chưa có đơn hàng hoàn tất nào trong khoảng thời gian này.
        </p>

        <div v-else class="overflow-x-auto">
          <table class="w-full text-sm border-collapse">
            <thead>
              <tr class="border-b border-border">
                <th class="text-left py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">#</th>
                <th class="text-left py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Món</th>
                <th class="text-left py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Danh mục</th>
                <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">SL bán</th>
                <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Đánh giá</th>
                <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Doanh thu</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, index) in bestSellers"
                :key="row.drink_id"
                class="border-b border-border/60 hover:bg-secondary/30 transition-colors"
              >
                <td class="py-2.5 px-2 text-foreground font-semibold">{{ RANK_MEDALS[index] ?? index + 1 }}</td>
                <td class="py-2.5 px-2 text-foreground">
                  <span class="mr-1.5">{{ getCategoryEmoji(row.drink_category) }}</span>{{ row.drink_name }}
                </td>
                <td class="py-2.5 px-2 text-muted-foreground">{{ row.drink_category }}</td>
                <td class="py-2.5 px-2 text-right text-foreground">{{ row.total_quantity }}</td>
                <td class="py-2.5 px-2 text-right text-foreground">{{ formatAverageRating(row.average_rating) }}</td>
                <td class="py-2.5 px-2 text-right font-bold text-primary">
                  {{ Number(row.total_revenue).toLocaleString('vi-VN') }}đ
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </BaseCard>

      <BaseCard padding="lg" class="flex flex-col gap-4">
        <SectionHeader title="Hiệu quả gợi ý" />
        <p class="text-sm text-muted-foreground -mt-3">
          Đối chiếu danh sách gợi ý với đơn hàng thực tế của cùng khách hàng trong 24h sau đó (tách riêng đơn đặt hợp lệ và đơn đã hoàn tất).
        </p>

        <p v-if="effectivenessLoading" class="text-sm text-muted-foreground">Đang tải…</p>
        <p v-else-if="effectivenessError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
          {{ effectivenessError }}
        </p>
        <template v-else>
          <p v-if="effectiveness.total_recommendations === 0" class="text-sm text-muted-foreground">
            Chưa có dữ liệu gợi ý nào được ghi nhận.
          </p>

          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="bg-secondary/40 border border-border rounded-2xl p-5 flex flex-col items-center gap-1.5 text-center">
              <Sparkles :size="20" class="text-primary" />
              <span class="font-heading font-bold text-3xl text-foreground">{{ effectiveness.total_recommendations }}</span>
              <span class="text-xs text-muted-foreground uppercase tracking-wide">Lượt gợi ý</span>
            </div>
            <div class="bg-secondary/40 border border-border rounded-2xl p-5 flex flex-col items-center gap-1.5 text-center">
              <TrendingUp :size="20" class="text-primary" />
              <span class="font-heading font-bold text-3xl text-foreground">{{ effectiveness.converted_recommendations }}</span>
              <span class="text-xs text-muted-foreground uppercase tracking-wide">Lượt dẫn đến mua hàng</span>
            </div>
            <div class="bg-secondary/40 border border-border rounded-2xl p-5 flex flex-col items-center gap-1.5 text-center">
              <Target :size="20" class="text-primary" />
              <span class="font-heading font-bold text-3xl text-foreground">{{ effectiveness.conversion_rate }}%</span>
              <span class="text-xs text-muted-foreground uppercase tracking-wide">Tỉ lệ đặt đơn (không hủy)</span>
            </div>
            <div class="bg-emerald-50/60 border border-emerald-200 rounded-2xl p-5 flex flex-col items-center gap-1.5 text-center">
              <CheckCircle2 :size="20" class="text-emerald-700" />
              <span class="font-heading font-bold text-3xl text-emerald-800">{{ effectiveness.completed_conversion_rate }}%</span>
              <span class="text-xs text-emerald-800/80 uppercase tracking-wide">Tỉ lệ hoàn tất (done)</span>
              <span class="text-[11px] text-emerald-700">{{ effectiveness.completed_recommendations }} lượt hoàn tất</span>
            </div>
          </div>

          <div v-if="Object.keys(effectiveness.conversion_by_position).length > 0" class="border-t border-dashed border-border pt-4 flex flex-col gap-2.5">
            <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
              <BarChart3 :size="16" class="text-primary" /> Phân bố theo vị trí gợi ý được chọn mua
            </h3>
            <ul class="flex flex-col gap-1.5">
              <li
                v-for="(count, position) in effectiveness.conversion_by_position"
                :key="position"
                class="flex items-center justify-between text-sm text-foreground bg-muted/60 rounded-lg px-3.5 py-2"
              >
                <span class="text-muted-foreground">{{ positionLabel(position) }}</span>
                <strong>{{ count }} lượt</strong>
              </li>
            </ul>
          </div>
        </template>
      </BaseCard>

      <BaseCard padding="lg" class="flex flex-col gap-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <SectionHeader title="So sánh hiệu quả A/B giữa các chiến lược gợi ý" />
            <p class="text-sm text-muted-foreground mt-1">
              Theo dõi CTR, tỷ lệ thêm vào giỏ, chuyển đổi đơn hàng, độ trễ và chi phí API theo từng chiến lược/nhóm A/B.
            </p>
          </div>
          <div class="flex items-center gap-2 shrink-0">
            <span
              v-if="abMeta"
              class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold border"
              :class="abMeta.ab_enabled ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-secondary border-border text-muted-foreground'"
            >
              <FlaskConical :size="13" />
              {{ abMeta.ab_enabled ? `A/B bật (${abMeta.experiment_key})` : 'A/B tắt · Nhóm theo chiến lược' }}
            </span>
            <select
              v-model.number="windowHours"
              class="h-9 rounded-xl border border-border bg-card px-2.5 text-xs font-semibold text-foreground outline-hidden focus:border-primary"
              aria-label="Cửa sổ quy đổi"
              @change="loadAbComparison"
            >
              <option :value="24">Cửa sổ 24 giờ</option>
              <option :value="48">Cửa sổ 48 giờ</option>
              <option :value="72">Cửa sổ 72 giờ</option>
            </select>
          </div>
        </div>

        <p v-if="abLoading" class="text-sm text-muted-foreground">Đang tải số liệu A/B…</p>
        <p v-else-if="abError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
          {{ abError }}
        </p>
        <p v-else-if="abGroups.length === 0" class="text-sm text-muted-foreground">
          Chưa có phiên gợi ý nào trong khoảng thời gian này để so sánh.
        </p>
        <template v-else>
          <div v-if="abSummary" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <div class="rounded-xl bg-secondary/40 border border-border px-3.5 py-3">
              <p class="text-[11px] text-muted-foreground uppercase font-semibold">Impressions</p>
              <p class="font-heading font-bold text-xl text-foreground mt-0.5">{{ abSummary.impressions }}</p>
            </div>
            <div class="rounded-xl bg-secondary/40 border border-border px-3.5 py-3">
              <p class="text-[11px] text-muted-foreground uppercase font-semibold">CTR</p>
              <p class="font-heading font-bold text-xl text-foreground mt-0.5">{{ abSummary.ctr_percent }}%</p>
            </div>
            <div class="rounded-xl bg-secondary/40 border border-border px-3.5 py-3">
              <p class="text-[11px] text-muted-foreground uppercase font-semibold">Add-to-Cart</p>
              <p class="font-heading font-bold text-xl text-foreground mt-0.5">{{ abSummary.add_to_cart_rate }}%</p>
            </div>
            <div class="rounded-xl bg-secondary/40 border border-border px-3.5 py-3">
              <p class="text-[11px] text-muted-foreground uppercase font-semibold">Đặt đơn</p>
              <p class="font-heading font-bold text-xl text-primary mt-0.5">{{ abSummary.order_conversion_rate }}%</p>
            </div>
            <div class="rounded-xl bg-emerald-50/60 border border-emerald-200 px-3.5 py-3">
              <p class="text-[11px] text-emerald-800/80 uppercase font-semibold">Hoàn tất (done)</p>
              <p class="font-heading font-bold text-xl text-emerald-800 mt-0.5">{{ abSummary.completed_conversion_rate }}%</p>
            </div>
            <div class="rounded-xl bg-secondary/40 border border-border px-3.5 py-3">
              <p class="text-[11px] text-muted-foreground uppercase font-semibold">Latency / Cost</p>
              <p class="font-heading font-bold text-sm text-foreground mt-1">
                {{ abSummary.avg_latency_ms !== null ? `${abSummary.avg_latency_ms}ms` : '—' }} · {{ formatCostUsd(abSummary.total_cost_usd) }}
              </p>
            </div>
          </div>

          <div class="overflow-x-auto">
            <table class="w-full text-sm border-collapse">
              <thead>
                <tr class="border-b border-border">
                  <th class="text-left py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Chiến lược / Nhóm A/B</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Impr.</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">CTR</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Add Cart</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Đặt đơn</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Hoàn tất</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Latency TB</th>
                  <th class="text-right py-2.5 px-2 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Chi phí AI</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in abGroups"
                  :key="`${row.strategy}-${row.experiment_variant}`"
                  class="border-b border-border/60 hover:bg-secondary/30 transition-colors"
                >
                  <td class="py-2.5 px-2">
                    <p class="font-semibold text-foreground">{{ strategyTitle(row.strategy) }}</p>
                    <p class="text-[11px] text-muted-foreground">{{ variantTitle(row.experiment_variant) }}</p>
                  </td>
                  <td class="py-2.5 px-2 text-right font-semibold text-foreground">{{ row.impressions }}</td>
                  <td class="py-2.5 px-2 text-right text-foreground">{{ row.ctr_percent }}%</td>
                  <td class="py-2.5 px-2 text-right text-foreground">{{ row.add_to_cart_rate }}%</td>
                  <td class="py-2.5 px-2 text-right font-bold text-primary">{{ row.order_conversion_rate }}%</td>
                  <td class="py-2.5 px-2 text-right font-semibold text-emerald-700">{{ row.completed_conversion_rate }}%</td>
                  <td class="py-2.5 px-2 text-right text-muted-foreground">
                    {{ row.avg_latency_ms !== null ? `${row.avg_latency_ms} ms` : '—' }}
                  </td>
                  <td class="py-2.5 px-2 text-right font-mono text-xs text-muted-foreground">
                    {{ formatCostUsd(row.total_cost_usd) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="border-t border-dashed border-border pt-4 flex flex-col gap-3">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
              Biểu đồ tỷ lệ tương tác theo chiến lược
            </h3>
            <div
              v-for="row in abGroups"
              :key="`bar-${row.strategy}-${row.experiment_variant}`"
              class="flex flex-col gap-1.5 rounded-xl bg-muted/40 p-3"
            >
              <div class="flex items-center justify-between text-xs">
                <span class="font-semibold text-foreground">
                  {{ strategyTitle(row.strategy) }}
                  <span class="text-muted-foreground font-normal">({{ variantTitle(row.experiment_variant) }})</span>
                </span>
                <span class="text-muted-foreground">
                  CTR {{ row.ctr_percent }}% · Cart {{ row.add_to_cart_rate }}% · Đơn {{ row.order_conversion_rate }}% · Done {{ row.completed_conversion_rate }}%
                </span>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div class="flex items-center gap-2">
                  <span class="w-12 text-[10px] text-muted-foreground shrink-0">CTR</span>
                  <div class="h-2 flex-1 rounded-full bg-border/70 overflow-hidden">
                    <div class="h-full rounded-full bg-amber-500 transition-all" :style="{ width: `${Math.min(100, row.ctr_percent)}%` }" />
                  </div>
                </div>
                <div class="flex items-center gap-2">
                  <span class="w-12 text-[10px] text-muted-foreground shrink-0">Giỏ hàng</span>
                  <div class="h-2 flex-1 rounded-full bg-border/70 overflow-hidden">
                    <div class="h-full rounded-full bg-primary transition-all" :style="{ width: `${Math.min(100, row.add_to_cart_rate)}%` }" />
                  </div>
                </div>
                <div class="flex items-center gap-2">
                  <span class="w-12 text-[10px] text-muted-foreground shrink-0">Đặt đơn</span>
                  <div class="h-2 flex-1 rounded-full bg-border/70 overflow-hidden">
                    <div class="h-full rounded-full bg-emerald-600 transition-all" :style="{ width: `${Math.min(100, row.order_conversion_rate)}%` }" />
                  </div>
                </div>
              </div>
            </div>
          </div>
        </template>
      </BaseCard>
    </div>
  </div>
</template>
