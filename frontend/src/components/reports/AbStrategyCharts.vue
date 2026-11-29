<script setup>
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'
import { BarChart3, Filter, GitCompare } from 'lucide-vue-next'
import { FONT_MONO, FONT_SANS, REPORT_PALETTE, strategyTitle } from './chartSetup'

const props = defineProps({
  abGroups: { type: Array, default: () => [] },
  abSummary: { type: Object, default: null },
  conversionByPosition: { type: Object, default: () => ({}) },
  loading: { type: Boolean, default: false },
})

const funnelSteps = computed(() => {
  const summary = props.abSummary
  if (!summary || Number(summary.impressions ?? 0) === 0) return []
  const base = Math.max(1, Number(summary.impressions))

  return [
    {
      key: 'impressions',
      label: 'Lượt hiển thị gợi ý (Impressions)',
      count: Number(summary.impressions ?? 0),
      percent: 100,
      barClass: 'bg-slate-600',
    },
    {
      key: 'clicks',
      label: 'Click xem chi tiết món',
      count: Number(summary.clicks ?? 0),
      percent: Number(summary.ctr_percent ?? Math.round((Number(summary.clicks ?? 0) / base) * 100)),
      barClass: 'bg-amber-500',
    },
    {
      key: 'add_to_carts',
      label: 'Thêm vào giỏ hàng',
      count: Number(summary.add_to_carts ?? 0),
      percent: Number(summary.add_to_cart_rate ?? 0),
      barClass: 'bg-primary',
    },
    {
      key: 'order_conversions',
      label: 'Đặt đơn hàng (không hủy)',
      count: Number(summary.order_conversions ?? 0),
      percent: Number(summary.order_conversion_rate ?? 0),
      barClass: 'bg-teal-600',
    },
    {
      key: 'completed_conversions',
      label: 'Hoàn tất đơn (done)',
      count: Number(summary.completed_conversions ?? 0),
      percent: Number(summary.completed_conversion_rate ?? 0),
      barClass: 'bg-emerald-700',
    },
  ]
})

const groupedChartData = computed(() => ({
  labels: props.abGroups.map((row) => strategyTitle(row.strategy)),
  datasets: [
    {
      label: 'CTR (%)',
      data: props.abGroups.map((row) => Number(row.ctr_percent ?? 0)),
      backgroundColor: REPORT_PALETTE.amber,
      borderRadius: 4,
    },
    {
      label: 'Add-to-Cart (%)',
      data: props.abGroups.map((row) => Number(row.add_to_cart_rate ?? 0)),
      backgroundColor: REPORT_PALETTE.caramel,
      borderRadius: 4,
    },
    {
      label: 'Đặt đơn (%)',
      data: props.abGroups.map((row) => Number(row.order_conversion_rate ?? 0)),
      backgroundColor: REPORT_PALETTE.teal,
      borderRadius: 4,
    },
    {
      label: 'Hoàn tất (%)',
      data: props.abGroups.map((row) => Number(row.completed_conversion_rate ?? 0)),
      backgroundColor: REPORT_PALETTE.emerald,
      borderRadius: 4,
    },
  ],
}))

const groupedChartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: {
      position: 'top',
      align: 'end',
      labels: {
        usePointStyle: true,
        boxWidth: 8,
        font: { family: FONT_SANS, size: 11, weight: '600' },
        color: '#3F2A1D',
      },
    },
    tooltip: {
      padding: 10,
      titleFont: { family: FONT_SANS, size: 12, weight: '700' },
      bodyFont: { family: FONT_MONO, size: 12 },
      callbacks: {
        label(ctx) {
          return ` ${ctx.dataset.label}: ${ctx.parsed.y}%`
        },
      },
    },
  },
  scales: {
    x: {
      grid: { display: false },
      ticks: {
        color: REPORT_PALETTE.tick,
        font: { family: FONT_SANS, size: 11 },
      },
    },
    y: {
      beginAtZero: true,
      suggestedMax: 100,
      grid: { color: REPORT_PALETTE.grid },
      ticks: {
        color: REPORT_PALETTE.tick,
        font: { family: FONT_MONO, size: 11 },
        callback: (value) => `${value}%`,
      },
    },
  },
}))

const positionEntries = computed(() =>
  [0, 1, 2, 3, 4].map((pos) => ({
    label: `Vị trí #${pos + 1}`,
    count: Number(props.conversionByPosition?.[pos] ?? 0),
  })),
)

const hasPositionData = computed(() => positionEntries.value.some((item) => item.count > 0))

const positionChartData = computed(() => ({
  labels: positionEntries.value.map((item) => item.label),
  datasets: [
    {
      label: 'Lượt chọn mua',
      data: positionEntries.value.map((item) => item.count),
      backgroundColor: [
        REPORT_PALETTE.caramel,
        REPORT_PALETTE.amber,
        REPORT_PALETTE.teal,
        REPORT_PALETTE.blue,
        REPORT_PALETTE.slate,
      ],
      borderRadius: 6,
    },
  ],
}))

const positionChartOptions = computed(() => ({
  indexAxis: 'y',
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { display: false },
    tooltip: {
      titleFont: { family: FONT_SANS, size: 12, weight: '700' },
      bodyFont: { family: FONT_MONO, size: 12 },
      callbacks: {
        label(ctx) {
          return ` Đã chọn mua: ${ctx.parsed.x} lượt`
        },
      },
    },
  },
  scales: {
    x: {
      beginAtZero: true,
      grid: { color: REPORT_PALETTE.grid },
      ticks: {
        precision: 0,
        color: REPORT_PALETTE.tick,
        font: { family: FONT_MONO, size: 11 },
      },
    },
    y: {
      grid: { display: false },
      ticks: {
        color: '#3F2A1D',
        font: { family: FONT_SANS, size: 12, weight: '600' },
      },
    },
  },
}))
</script>

<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
    <!-- Horizontal Funnel -->
    <div class="lg:col-span-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
      <div>
        <h3 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <Filter :size="17" class="text-primary" />
          Phễu chuyển đổi Gợi ý AI
        </h3>
        <p class="text-xs text-muted-foreground mt-0.5">
          Tỉ lệ chuyển tiếp tuần tự từ lúc hiển thị gợi ý đến đơn hoàn tất.
        </p>
      </div>

      <div v-if="loading" class="h-56 rounded-xl bg-muted/50 animate-pulse" />
      <p v-else-if="funnelSteps.length === 0" class="text-sm text-muted-foreground py-8 text-center">
        Chưa có lượt gợi ý nào trong khoảng thời gian này.
      </p>
      <div v-else class="flex flex-col gap-3">
        <div v-for="step in funnelSteps" :key="step.key" class="flex flex-col gap-1">
          <div class="flex items-center justify-between text-xs">
            <span class="font-medium text-foreground">{{ step.label }}</span>
            <span class="font-mono tabular-nums font-semibold text-foreground">
              {{ step.count }} <span class="text-muted-foreground">({{ step.percent }}%)</span>
            </span>
          </div>
          <div class="h-3 w-full rounded-full bg-slate-100 overflow-hidden">
            <div
              class="h-full rounded-full transition-all duration-300"
              :class="step.barClass"
              :style="{ width: `${Math.min(100, Math.max(step.count > 0 ? 4 : 0, step.percent))}%` }"
            />
          </div>
        </div>
      </div>
    </div>

    <!-- Position Rank Bar Chart -->
    <div class="lg:col-span-7 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
      <div>
        <h3 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <BarChart3 :size="17" class="text-primary" />
          Chuyển đổi theo vị trí Top 5 (#1 – #5)
        </h3>
        <p class="text-xs text-muted-foreground mt-0.5">
          Đo lường độ chính xác xếp hạng của thuật toán gợi ý: vị trí #1/#2 càng cao chứng tỏ ranking càng sát nhu cầu.
        </p>
      </div>

      <div v-if="loading" class="h-56 rounded-xl bg-muted/50 animate-pulse" />
      <p v-else-if="!hasPositionData" class="text-sm text-muted-foreground py-12 text-center">
        Chưa có đơn hàng khớp món trong danh sách Top 5 ở cửa sổ thời gian này.
      </p>
      <div v-else class="h-56 relative">
        <Bar :data="positionChartData" :options="positionChartOptions" />
      </div>
    </div>

    <!-- Grouped Strategy Comparison -->
    <div class="lg:col-span-12 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
      <div>
        <h3 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <GitCompare :size="17" class="text-primary" />
          So sánh chỉ số giữa các chiến lược AI
        </h3>
        <p class="text-xs text-muted-foreground mt-0.5">
          Đối chiếu CTR, Add-to-Cart, Đặt đơn và Hoàn tất trên từng mô hình (M1–M5 và AI Barista).
        </p>
      </div>

      <div v-if="loading" class="h-64 rounded-xl bg-muted/50 animate-pulse" />
      <p v-else-if="abGroups.length === 0" class="text-sm text-muted-foreground py-10 text-center">
        Chưa có dữ liệu so sánh chiến lược.
      </p>
      <div v-else class="h-64 relative">
        <Bar :data="groupedChartData" :options="groupedChartOptions" />
      </div>
    </div>
  </div>
</template>
