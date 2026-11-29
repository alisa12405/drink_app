<script setup>
import { computed } from 'vue'
import { Chart } from 'vue-chartjs'
import { BarChart3 } from 'lucide-vue-next'
import { FONT_MONO, FONT_SANS, REPORT_PALETTE, formatShortVnd, formatVnd } from './chartSetup'

const props = defineProps({
  series: { type: Array, default: () => [] },
  granularity: { type: String, default: 'auto' },
  resolvedGranularity: { type: String, default: 'day' },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['update:granularity'])

const GRANULARITY_OPTIONS = [
  { value: 'auto', label: 'Tự động' },
  { value: 'day', label: 'Ngày' },
  { value: 'week', label: 'Tuần' },
  { value: 'month', label: 'Tháng' },
]

const GRANULARITY_NAMES = {
  day: 'theo ngày',
  week: 'theo tuần',
  month: 'theo tháng',
}

const hasAnyOrders = computed(() => props.series.some((item) => Number(item.orders_count ?? 0) > 0 || Number(item.revenue ?? 0) > 0))

const chartData = computed(() => ({
  labels: props.series.map((item) => item.label),
  datasets: [
    {
      type: 'bar',
      label: 'Doanh thu (₫)',
      data: props.series.map((item) => Number(item.revenue ?? 0)),
      backgroundColor: REPORT_PALETTE.caramelLight,
      hoverBackgroundColor: REPORT_PALETTE.caramel,
      borderRadius: 6,
      maxBarThickness: 36,
      yAxisID: 'yRevenue',
      order: 2,
    },
    {
      type: 'line',
      label: 'Đơn hoàn tất',
      data: props.series.map((item) => Number(item.orders_count ?? 0)),
      borderColor: REPORT_PALETTE.teal,
      backgroundColor: REPORT_PALETTE.teal,
      pointBackgroundColor: '#FFFFFF',
      pointBorderColor: REPORT_PALETTE.teal,
      pointBorderWidth: 2,
      pointRadius: 3.5,
      pointHoverRadius: 5,
      borderWidth: 2.5,
      tension: 0.25,
      yAxisID: 'yOrders',
      order: 1,
    },
  ],
}))

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  interaction: {
    mode: 'index',
    intersect: false,
  },
  plugins: {
    legend: {
      position: 'top',
      align: 'end',
      labels: {
        usePointStyle: true,
        boxWidth: 8,
        font: { family: FONT_SANS, size: 12, weight: '600' },
        color: '#3F2A1D',
      },
    },
    tooltip: {
      padding: 10,
      titleFont: { family: FONT_SANS, size: 12, weight: '700' },
      bodyFont: { family: FONT_MONO, size: 12 },
      callbacks: {
        label(ctx) {
          if (ctx.datasetIndex === 0) {
            return ` Doanh thu: ${formatVnd(ctx.parsed.y)}`
          }
          return ` Đơn hoàn tất: ${ctx.parsed.y} đơn`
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
        maxRotation: 0,
        autoSkip: true,
        maxTicksLimit: 12,
      },
    },
    yRevenue: {
      type: 'linear',
      position: 'left',
      beginAtZero: true,
      grid: { color: REPORT_PALETTE.grid },
      ticks: {
        color: REPORT_PALETTE.tick,
        font: { family: FONT_MONO, size: 11 },
        callback: (value) => formatShortVnd(value),
      },
    },
    yOrders: {
      type: 'linear',
      position: 'right',
      beginAtZero: true,
      grid: { drawOnChartArea: false },
      ticks: {
        color: REPORT_PALETTE.teal,
        precision: 0,
        font: { family: FONT_MONO, size: 11 },
      },
    },
  },
}))
</script>

<template>
  <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <BarChart3 :size="18" class="text-primary" />
          Xu hướng Doanh thu &amp; Số đơn ({{ GRANULARITY_NAMES[resolvedGranularity] ?? 'theo ngày' }})
        </h2>
        <p class="text-xs text-muted-foreground mt-0.5">
          Chỉ thống kê đơn đã hoàn tất (done) trong khoảng ngày đang lọc.
        </p>
      </div>

      <div class="inline-flex items-center rounded-xl border border-slate-200 bg-slate-50 p-1 self-start sm:self-auto">
        <button
          v-for="opt in GRANULARITY_OPTIONS"
          :key="opt.value"
          type="button"
          class="px-2.5 py-1 rounded-lg text-xs font-semibold transition-colors cursor-pointer"
          :class="
            granularity === opt.value
              ? 'bg-white text-primary shadow-xs border border-slate-200/80'
              : 'text-muted-foreground hover:text-foreground'
          "
          @click="emit('update:granularity', opt.value)"
        >
          {{ opt.label }}
        </button>
      </div>
    </div>

    <div v-if="loading" class="h-72 rounded-xl bg-muted/50 animate-pulse" />
    <div
      v-else-if="!hasAnyOrders"
      class="h-60 rounded-xl border border-dashed border-border flex flex-col items-center justify-center text-center px-4"
    >
      <BarChart3 :size="28" class="text-muted-foreground/60 mb-2" />
      <p class="text-sm font-medium text-foreground">Chưa có dữ liệu đơn hoàn tất trong khoảng thời gian này</p>
      <p class="text-xs text-muted-foreground mt-1">Thử mở rộng khoảng lọc ngày để xem biểu đồ xu hướng.</p>
    </div>
    <div v-else class="h-72 relative">
      <Chart type="bar" :data="chartData" :options="chartOptions" />
    </div>
  </div>
</template>
