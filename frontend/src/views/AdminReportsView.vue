<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowDownRight,
  ArrowUpRight,
  Banknote,
  BarChart3,
  CheckCircle2,
  Coffee,
  Download,
  FlaskConical,
  Microscope,
  Receipt,
  RefreshCw,
  ShoppingBag,
  Sparkles,
  Star,
  Target,
  TrendingUp,
  Trophy,
  XCircle,
} from 'lucide-vue-next'
import { adminReportsApi } from '@/services/adminApi'
import AdminNavbar from '@/components/layout/AdminNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import FormField from '@/components/ui/FormField.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import RevenueTrendChart from '@/components/reports/RevenueTrendChart.vue'
import PeakHoursChart from '@/components/reports/PeakHoursChart.vue'
import WeatherCorrelationChart from '@/components/reports/WeatherCorrelationChart.vue'
import AbStrategyCharts from '@/components/reports/AbStrategyCharts.vue'
import SystemHealthPanel from '@/components/reports/SystemHealthPanel.vue'
import AiPipelineInspectorTab from '@/components/reports/AiPipelineInspectorTab.vue'
import AiPipelineInspectorModal from '@/components/reports/AiPipelineInspectorModal.vue'
import { formatVnd, strategyTitle, variantTitle } from '@/components/reports/chartSetup'

function toLocalDateString(date) {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

const route = useRoute()
const router = useRouter()

const VALID_TABS = ['business', 'ai-ab', 'inspector']
const activeTab = ref(VALID_TABS.includes(String(route.query.tab)) ? String(route.query.tab) : 'business')

const today = new Date()
const firstDayOfRange = new Date(today.getFullYear(), today.getMonth() - (today.getDate() === 1 ? 1 : 0), 1)
const fromDate = ref(toLocalDateString(firstDayOfRange))
const toDate = ref(toLocalDateString(today))
const dateValidationError = ref('')

// Tab 1: Business BI state
const granularity = ref('auto')
const overviewLoading = ref(true)
const overviewError = ref('')
const overviewData = reactive({
  kpis: {
    total_revenue: 0,
    completed_orders: 0,
    aov: 0,
    total_orders: 0,
    cancelled_orders: 0,
    cancellation_rate: 0,
  },
  previous_period: null,
  changes: {
    revenue_pct: null,
    completed_orders_pct: null,
    aov_pct: null,
    cancellation_rate_delta: null,
  },
  series: [],
})
const resolvedGranularity = ref('day')

const peakHoursLoading = ref(true)
const peakHoursData = reactive({
  hours: [],
  shifts: [],
  peak_hour: null,
})

const weatherLoading = ref(true)
const weatherData = reactive({
  bands: [],
  categories: [],
})

const bestSellers = ref([])
const bestSellersLoading = ref(true)
const bestSellersError = ref('')
const exportingCsv = ref(false)
const exportError = ref('')

// Tab 2: AI Effectiveness & A/B state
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

// Tab 3: AI Pipeline Inspector state
const inspectorTabRef = ref(null)
const maskEmailEnabled = ref(true)
const inspectorModalOpen = ref(false)
const inspectorLoading = ref(false)
const inspectorError = ref('')
const inspectorDetail = ref(null)
let modalOpenerEl = null

function dateParams() {
  const params = {}
  if (fromDate.value) params.from = fromDate.value
  if (toDate.value) params.to = toDate.value
  return params
}

function validateDateRange() {
  if (fromDate.value && toDate.value && fromDate.value > toDate.value) {
    dateValidationError.value = 'Ngày bắt đầu phải nhỏ hơn hoặc bằng ngày kết thúc.'
    return false
  }
  dateValidationError.value = ''
  return true
}

function applyPresetDays(days) {
  const end = new Date()
  const start = new Date()
  if (days === 'month') {
    start.setDate(1)
  } else {
    start.setDate(end.getDate() - (days - 1))
  }
  fromDate.value = toLocalDateString(start)
  toDate.value = toLocalDateString(end)
  dateValidationError.value = ''
  loadAll()
}

async function loadOverview() {
  overviewLoading.value = true
  overviewError.value = ''
  try {
    const { data } = await adminReportsApi.overview({
      ...dateParams(),
      granularity: granularity.value,
    })
    Object.assign(overviewData.kpis, data.data?.kpis ?? {})
    overviewData.previous_period = data.data?.previous_period ?? null
    Object.assign(overviewData.changes, data.data?.changes ?? {})
    overviewData.series = data.data?.series ?? []
    resolvedGranularity.value = data.meta?.granularity ?? 'day'
  } catch {
    overviewError.value = 'Không tải được số liệu tổng quan KPI và xu hướng doanh thu.'
  } finally {
    overviewLoading.value = false
  }
}

async function loadPeakHours() {
  peakHoursLoading.value = true
  try {
    const { data } = await adminReportsApi.peakHours(dateParams())
    peakHoursData.hours = data.data?.hours ?? []
    peakHoursData.shifts = data.data?.shifts ?? []
    peakHoursData.peak_hour = data.data?.peak_hour ?? null
  } catch {
    peakHoursData.hours = []
    peakHoursData.shifts = []
    peakHoursData.peak_hour = null
  } finally {
    peakHoursLoading.value = false
  }
}

async function loadWeatherCorrelation() {
  weatherLoading.value = true
  try {
    const { data } = await adminReportsApi.weatherCorrelation(dateParams())
    weatherData.bands = data.data?.bands ?? []
    weatherData.categories = data.data?.categories ?? []
  } catch {
    weatherData.bands = []
    weatherData.categories = []
  } finally {
    weatherLoading.value = false
  }
}

async function loadBestSellers() {
  bestSellersLoading.value = true
  bestSellersError.value = ''
  try {
    const { data } = await adminReportsApi.bestSellingDrinks(dateParams())
    bestSellers.value = data.data ?? []
  } catch {
    bestSellersError.value = 'Không tải được bảng món bán chạy.'
  } finally {
    bestSellersLoading.value = false
  }
}

async function loadEffectiveness() {
  effectivenessLoading.value = true
  effectivenessError.value = ''
  try {
    const { data } = await adminReportsApi.recommendationEffectiveness({
      ...dateParams(),
      window_hours: windowHours.value,
    })
    Object.assign(effectiveness, data.data ?? {})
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

async function handleExportCsv() {
  if (!validateDateRange()) return
  exportingCsv.value = true
  exportError.value = ''
  try {
    const response = await adminReportsApi.exportCsv(dateParams())
    const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8;' })
    const url = window.URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', `smart-drink-report-${fromDate.value || 'all'}-to-${toDate.value || 'today'}.csv`)
    document.body.appendChild(link)
    link.click()
    link.remove()
    window.URL.revokeObjectURL(url)
  } catch {
    exportError.value = 'Không thể xuất file CSV. Vui lòng thử lại.'
  } finally {
    exportingCsv.value = false
  }
}

async function openInspectorModal(logId, openerEl) {
  modalOpenerEl = openerEl || null
  inspectorModalOpen.value = true
  inspectorLoading.value = true
  inspectorError.value = ''
  inspectorDetail.value = null
  try {
    const { data } = await adminReportsApi.recommendationLogDetail(logId, {
      window_hours: windowHours.value,
    })
    inspectorDetail.value = data.data ?? null
  } catch {
    inspectorError.value = 'Không tải được chi tiết pipeline cho phiên gợi ý này.'
  } finally {
    inspectorLoading.value = false
  }
}

function closeInspectorModal() {
  inspectorModalOpen.value = false
  modalOpenerEl?.focus?.()
  modalOpenerEl = null
}

function selectTab(tab) {
  activeTab.value = tab
  router.replace({ query: { ...route.query, tab } })
}

function onGranularityChange(value) {
  granularity.value = value
  loadOverview()
}

function loadAiAnalytics() {
  loadEffectiveness()
  loadAbComparison()
}

function loadAll() {
  if (!validateDateRange()) return
  loadOverview()
  loadPeakHours()
  loadWeatherCorrelation()
  loadBestSellers()
  loadAiAnalytics()
  if (activeTab.value === 'inspector') {
    inspectorTabRef.value?.reload?.()
  }
}

watch(
  () => route.query.tab,
  (tab) => {
    if (VALID_TABS.includes(String(tab))) {
      activeTab.value = String(tab)
    }
  },
)

onMounted(loadAll)

const kpiCards = computed(() => {
  const k = overviewData.kpis
  const c = overviewData.changes

  return [
    {
      key: 'revenue',
      label: 'Tổng doanh thu (Done)',
      value: formatVnd(k.total_revenue),
      sub: overviewData.previous_period ? `Kỳ trước: ${formatVnd(overviewData.previous_period.kpis?.total_revenue)}` : 'Toàn bộ đơn hoàn tất',
      delta: c.revenue_pct,
      deltaSuffix: '%',
      inverseTrend: false,
      icon: Banknote,
      accentClass: 'bg-primary/10 text-primary',
    },
    {
      key: 'orders',
      label: 'Đơn hoàn tất',
      value: String(k.completed_orders ?? 0),
      sub: `Tổng ${k.total_orders ?? 0} đơn đã tạo`,
      delta: c.completed_orders_pct,
      deltaSuffix: '%',
      inverseTrend: false,
      icon: ShoppingBag,
      accentClass: 'bg-teal-50 text-teal-700',
    },
    {
      key: 'aov',
      label: 'Giá trị đơn TB (AOV)',
      value: formatVnd(k.aov),
      sub: 'Doanh thu / Đơn hoàn tất',
      delta: c.aov_pct,
      deltaSuffix: '%',
      inverseTrend: false,
      icon: Receipt,
      accentClass: 'bg-amber-50 text-amber-800',
    },
    {
      key: 'cancel',
      label: 'Tỉ lệ hủy đơn',
      value: `${k.cancellation_rate ?? 0}%`,
      sub: `${k.cancelled_orders ?? 0} đơn đã hủy`,
      delta: c.cancellation_rate_delta,
      deltaSuffix: ' điểm %',
      inverseTrend: true,
      icon: XCircle,
      accentClass: 'bg-rose-50 text-rose-700',
    },
  ]
})

function rankBadgeClass(index) {
  if (index === 0) return 'bg-amber-100 text-amber-900 border-amber-300'
  if (index === 1) return 'bg-slate-200 text-slate-800 border-slate-300'
  if (index === 2) return 'bg-orange-100 text-orange-900 border-orange-300'
  return 'bg-slate-50 text-slate-600 border-slate-200'
}

function formatAverageRating(value) {
  if (value === null || value === undefined) return '—'
  return Number(value).toLocaleString('vi-VN', { minimumFractionDigits: 1, maximumFractionDigits: 1 })
}

function formatCostUsd(value) {
  const num = Number(value ?? 0)
  return num > 0 ? `$${num.toFixed(4)}` : '$0.0000'
}
</script>

<template>
  <div class="min-h-screen bg-slate-50">
    <AdminNavbar />

    <main class="max-w-[1360px] mx-auto px-4 sm:px-6 lg:px-8 py-6 flex flex-col gap-5">
      <!-- Page Title & Actions -->
      <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">
        <div>
          <p class="text-xs font-semibold text-primary uppercase tracking-wider">Cổng Quản trị · BI &amp; Explainable AI</p>
          <h1 class="font-heading font-bold text-2xl text-foreground mt-0.5">
            Báo cáo Thống kê &amp; Soi Pipeline AI
          </h1>
          <p class="text-sm text-muted-foreground mt-1">
            Phân tích doanh thu theo thời tiết/giờ cao điểm, đối chứng A/B và kiểm tra từng bước gợi ý của AI.
          </p>
        </div>

        <div class="flex items-center gap-2 shrink-0">
          <button
            type="button"
            :disabled="exportingCsv"
            class="h-10 inline-flex items-center gap-2 rounded-xl border border-slate-300 bg-white px-4 text-xs font-semibold text-foreground hover:bg-slate-100 transition-colors cursor-pointer disabled:opacity-50"
            @click="handleExportCsv"
          >
            <Download :size="15" class="text-primary" />
            <span>{{ exportingCsv ? 'Đang xuất CSV…' : 'Xuất CSV (Excel)' }}</span>
          </button>
          <BaseButton :full-width="false" size="sm" type="button" @click="loadAll">
            <RefreshCw :size="14" /> Làm mới
          </BaseButton>
        </div>
      </div>

      <!-- Global Date Filter Bar -->
      <BaseCard padding="sm" class="flex flex-col gap-3">
        <div class="flex flex-wrap items-end gap-3">
          <FormField v-model="fromDate" label="Từ ngày" type="date" class="w-auto" />
          <FormField v-model="toDate" label="Đến ngày" type="date" class="w-auto" />
          <BaseButton :full-width="false" type="button" @click="loadAll">Áp dụng</BaseButton>

          <div class="flex flex-wrap items-center gap-1.5 sm:ml-auto">
            <span class="text-xs font-medium text-muted-foreground mr-1">Chọn nhanh:</span>
            <button
              type="button"
              class="h-8 rounded-lg border border-border bg-white px-2.5 text-xs font-medium text-foreground hover:bg-secondary transition-colors cursor-pointer"
              @click="applyPresetDays(7)"
            >
              7 ngày
            </button>
            <button
              type="button"
              class="h-8 rounded-lg border border-border bg-white px-2.5 text-xs font-medium text-foreground hover:bg-secondary transition-colors cursor-pointer"
              @click="applyPresetDays(30)"
            >
              30 ngày
            </button>
            <button
              type="button"
              class="h-8 rounded-lg border border-border bg-white px-2.5 text-xs font-medium text-foreground hover:bg-secondary transition-colors cursor-pointer"
              @click="applyPresetDays('month')"
            >
              Tháng này
            </button>
          </div>
        </div>

        <p v-if="dateValidationError" class="text-xs font-medium text-destructive">
          {{ dateValidationError }}
        </p>
        <p v-if="exportError" class="text-xs font-medium text-destructive">
          {{ exportError }}
        </p>
      </BaseCard>

      <!-- Tabs Navigation -->
      <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-2" role="tablist" aria-label="Nhóm báo cáo">
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'business'"
          class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold transition-colors cursor-pointer"
          :class="
            activeTab === 'business'
              ? 'bg-slate-900 text-white shadow-xs'
              : 'bg-white border border-slate-200 text-muted-foreground hover:text-foreground'
          "
          @click="selectTab('business')"
        >
          <BarChart3 :size="16" />
          Doanh thu &amp; Kinh doanh
        </button>

        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'ai-ab'"
          class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold transition-colors cursor-pointer"
          :class="
            activeTab === 'ai-ab'
              ? 'bg-slate-900 text-white shadow-xs'
              : 'bg-white border border-slate-200 text-muted-foreground hover:text-foreground'
          "
          @click="selectTab('ai-ab')"
        >
          <FlaskConical :size="16" />
          Hiệu quả AI &amp; A/B Testing
        </button>

        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'inspector'"
          class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold transition-colors cursor-pointer"
          :class="
            activeTab === 'inspector'
              ? 'bg-slate-900 text-white shadow-xs'
              : 'bg-white border border-slate-200 text-muted-foreground hover:text-foreground'
          "
          @click="selectTab('inspector')"
        >
          <Microscope :size="16" />
          AI Pipeline Inspector
        </button>
      </div>

      <!-- TAB 1: BUSINESS ANALYTICS -->
      <section v-if="activeTab === 'business'" class="flex flex-col gap-5">
        <p v-if="overviewError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-4 py-3">
          {{ overviewError }}
        </p>

        <!-- KPI Summary Strip -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <div
            v-for="card in kpiCards"
            :key="card.key"
            class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-2"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ card.label }}</span>
              <span class="size-9 rounded-xl flex items-center justify-center shrink-0" :class="card.accentClass">
                <component :is="card.icon" :size="18" />
              </span>
            </div>

            <div v-if="overviewLoading" class="h-8 w-28 rounded-lg bg-muted/60 animate-pulse" />
            <p v-else class="font-mono tabular-nums text-2xl font-bold text-foreground">
              {{ card.value }}
            </p>

            <div class="flex items-center justify-between gap-2 text-xs">
              <span class="text-muted-foreground truncate">{{ card.sub }}</span>
              <span
                v-if="card.delta !== null && card.delta !== undefined && !overviewLoading"
                class="inline-flex items-center gap-0.5 rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold shrink-0"
                :class="
                  (card.inverseTrend ? card.delta <= 0 : card.delta >= 0)
                    ? 'bg-emerald-50 text-emerald-700'
                    : 'bg-rose-50 text-rose-700'
                "
              >
                <ArrowUpRight v-if="card.delta >= 0" :size="12" />
                <ArrowDownRight v-else :size="12" />
                {{ card.delta > 0 ? `+${card.delta}` : card.delta }}{{ card.deltaSuffix }}
              </span>
            </div>
          </div>
        </div>

        <!-- Revenue Combo Chart -->
        <RevenueTrendChart
          :series="overviewData.series"
          :granularity="granularity"
          :resolved-granularity="resolvedGranularity"
          :loading="overviewLoading"
          @update:granularity="onGranularityChange"
        />

        <!-- Peak Hours + Weather Correlation -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <PeakHoursChart
            :hours="peakHoursData.hours"
            :shifts="peakHoursData.shifts"
            :peak-hour="peakHoursData.peak_hour"
            :loading="peakHoursLoading"
          />
          <WeatherCorrelationChart
            :bands="weatherData.bands"
            :categories="weatherData.categories"
            :loading="weatherLoading"
          />
        </div>

        <!-- Best Sellers Table -->
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
          <div>
            <h2 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
              <Trophy :size="18" class="text-primary" />
              Món bán chạy nhất
            </h2>
            <p class="text-xs text-muted-foreground mt-0.5">
              Chỉ tính các đơn đã ở trạng thái "Hoàn tất" (bao gồm cả món đã ẩn khỏi menu).
            </p>
          </div>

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
                <tr class="border-b border-slate-200">
                  <th class="text-left py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Hạng</th>
                  <th class="text-left py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Món</th>
                  <th class="text-left py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Danh mục</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase tracking-wide">SL bán</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Đánh giá</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase tracking-wide">Doanh thu</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="(row, index) in bestSellers"
                  :key="row.drink_id"
                  class="border-b border-slate-100 hover:bg-secondary/30 transition-colors"
                >
                  <td class="py-2.5 px-3">
                    <span
                      class="inline-flex items-center gap-1 rounded-lg border px-2 py-0.5 text-xs font-mono font-bold"
                      :class="rankBadgeClass(index)"
                    >
                      <Trophy v-if="index < 3" :size="12" />
                      #{{ index + 1 }}
                    </span>
                  </td>
                  <td class="py-2.5 px-3 font-medium text-foreground">
                    <span class="inline-flex items-center gap-1.5">
                      <Coffee :size="14" class="text-primary shrink-0" />
                      {{ row.drink_name }}
                    </span>
                  </td>
                  <td class="py-2.5 px-3 text-muted-foreground capitalize">{{ row.drink_category }}</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums text-foreground">{{ row.total_quantity }}</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums text-foreground">
                    <span v-if="row.average_rating !== null" class="inline-flex items-center justify-end gap-1">
                      {{ formatAverageRating(row.average_rating) }}
                      <Star :size="13" class="text-amber-500 fill-amber-500" />
                    </span>
                    <span v-else class="text-muted-foreground">—</span>
                  </td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums font-bold text-primary">
                    {{ formatVnd(row.total_revenue) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB 2: AI EFFECTIVENESS & A/B TESTING -->
      <section v-else-if="activeTab === 'ai-ab'" class="flex flex-col gap-5">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
              <h2 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
                <Sparkles :size="18" class="text-primary" />
                Hiệu quả gợi ý tổng quan &amp; A/B Testing
              </h2>
              <p class="text-xs text-muted-foreground mt-0.5">
                Đối chiếu lượt gợi ý với đơn hàng cùng khách hàng trong cửa sổ quy đổi (không hủy vs hoàn tất done).
              </p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <span
                v-if="abMeta"
                class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold border"
                :class="abMeta.ab_enabled ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-slate-100 border-slate-200 text-muted-foreground'"
              >
                <FlaskConical :size="13" />
                {{ abMeta.ab_enabled ? `A/B bật (${abMeta.experiment_key})` : 'A/B tắt · Nhóm theo chiến lược' }}
              </span>
              <select
                v-model.number="windowHours"
                class="h-9 rounded-xl border border-border bg-white px-2.5 text-xs font-semibold text-foreground outline-hidden focus:border-primary"
                aria-label="Cửa sổ quy đổi"
                @change="loadAiAnalytics"
              >
                <option :value="24">Cửa sổ 24 giờ</option>
                <option :value="48">Cửa sổ 48 giờ</option>
                <option :value="72">Cửa sổ 72 giờ</option>
              </select>
            </div>
          </div>

          <p v-if="effectivenessError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
            {{ effectivenessError }}
          </p>
          <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 flex items-center gap-3">
              <Sparkles :size="20" class="text-primary shrink-0" />
              <div>
                <p class="text-[11px] text-muted-foreground uppercase font-semibold">Lượt gợi ý</p>
                <p class="font-mono tabular-nums font-bold text-2xl text-foreground">
                  {{ effectivenessLoading ? '…' : effectiveness.total_recommendations }}
                </p>
              </div>
            </div>
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 flex items-center gap-3">
              <TrendingUp :size="20" class="text-primary shrink-0" />
              <div>
                <p class="text-[11px] text-muted-foreground uppercase font-semibold">Dẫn đến đặt hàng</p>
                <p class="font-mono tabular-nums font-bold text-2xl text-foreground">
                  {{ effectivenessLoading ? '…' : effectiveness.converted_recommendations }}
                </p>
              </div>
            </div>
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 flex items-center gap-3">
              <Target :size="20" class="text-primary shrink-0" />
              <div>
                <p class="text-[11px] text-muted-foreground uppercase font-semibold">Tỉ lệ đặt đơn</p>
                <p class="font-mono tabular-nums font-bold text-2xl text-primary">
                  {{ effectivenessLoading ? '…' : `${effectiveness.conversion_rate}%` }}
                </p>
              </div>
            </div>
            <div class="bg-emerald-50/70 border border-emerald-200 rounded-xl p-4 flex items-center gap-3">
              <CheckCircle2 :size="20" class="text-emerald-700 shrink-0" />
              <div>
                <p class="text-[11px] text-emerald-900 uppercase font-semibold">Hoàn tất (done)</p>
                <p class="font-mono tabular-nums font-bold text-2xl text-emerald-800">
                  {{ effectivenessLoading ? '…' : `${effectiveness.completed_conversion_rate}%` }}
                </p>
              </div>
            </div>
          </div>
        </div>

        <AbStrategyCharts
          :ab-groups="abGroups"
          :ab-summary="abSummary"
          :conversion-by-position="effectiveness.conversion_by_position"
          :loading="abLoading || effectivenessLoading"
        />

        <SystemHealthPanel />

        <!-- A/B Strategy Detail Table -->
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
          <h3 class="font-heading text-base font-bold text-foreground">
            Bảng chi tiết theo chiến lược &amp; nhóm A/B
          </h3>

          <p v-if="abLoading" class="text-sm text-muted-foreground">Đang tải số liệu A/B…</p>
          <p v-else-if="abError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
            {{ abError }}
          </p>
          <p v-else-if="abGroups.length === 0" class="text-sm text-muted-foreground">
            Chưa có phiên gợi ý nào trong khoảng thời gian này.
          </p>
          <div v-else class="overflow-x-auto">
            <table class="w-full text-sm border-collapse">
              <thead>
                <tr class="border-b border-slate-200">
                  <th class="text-left py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Chiến lược / Nhóm</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Impr.</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">CTR</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Add Cart</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Đặt đơn</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Hoàn tất</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Latency TB</th>
                  <th class="text-right py-2.5 px-3 text-xs font-semibold text-muted-foreground uppercase">Chi phí AI</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in abGroups"
                  :key="`${row.strategy}-${row.experiment_variant}`"
                  class="border-b border-slate-100 hover:bg-secondary/30 transition-colors"
                >
                  <td class="py-2.5 px-3">
                    <p class="font-semibold text-foreground">{{ strategyTitle(row.strategy) }}</p>
                    <p class="text-[11px] text-muted-foreground">{{ variantTitle(row.experiment_variant) }}</p>
                  </td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums font-semibold">{{ row.impressions }}</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums">{{ row.ctr_percent }}%</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums">{{ row.add_to_cart_rate }}%</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums font-bold text-primary">{{ row.order_conversion_rate }}%</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums font-semibold text-emerald-700">{{ row.completed_conversion_rate }}%</td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums text-muted-foreground">
                    {{ row.avg_latency_ms !== null ? `${row.avg_latency_ms} ms` : '—' }}
                  </td>
                  <td class="py-2.5 px-3 text-right font-mono tabular-nums text-xs text-muted-foreground">
                    {{ formatCostUsd(row.total_cost_usd) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB 3: AI PIPELINE INSPECTOR -->
      <section v-else>
        <AiPipelineInspectorTab
          ref="inspectorTabRef"
          v-model:mask-email="maskEmailEnabled"
          :from-date="fromDate"
          :to-date="toDate"
          :window-hours="windowHours"
          :active="activeTab === 'inspector'"
          @inspect="openInspectorModal"
        />
      </section>
    </main>

    <AiPipelineInspectorModal
      :open="inspectorModalOpen"
      :loading="inspectorLoading"
      :error="inspectorError"
      :detail="inspectorDetail"
      :mask-email="maskEmailEnabled"
      @close="closeInspectorModal"
    />
  </div>
</template>
