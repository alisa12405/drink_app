<script setup>
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'
import { Clock } from 'lucide-vue-next'
import { FONT_MONO, FONT_SANS, REPORT_PALETTE, formatVnd } from './chartSetup'

const props = defineProps({
  hours: { type: Array, default: () => [] },
  shifts: { type: Array, default: () => [] },
  peakHour: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})

const hasData = computed(() => props.hours.some((h) => Number(h.orders_count ?? 0) > 0))

const chartData = computed(() => {
  const maxOrders = Math.max(1, ...props.hours.map((h) => Number(h.orders_count ?? 0)))

  return {
    labels: props.hours.map((h) => h.label),
    datasets: [
      {
        label: 'Số đơn hoàn tất',
        data: props.hours.map((h) => Number(h.orders_count ?? 0)),
        backgroundColor: props.hours.map((h) =>
          Number(h.orders_count ?? 0) === maxOrders && maxOrders > 0
            ? REPORT_PALETTE.caramel
            : REPORT_PALETTE.caramelSoft,
        ),
        borderRadius: 4,
      },
    ],
  }
})

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { display: false },
    tooltip: {
      padding: 10,
      titleFont: { family: FONT_SANS, size: 12, weight: '700' },
      bodyFont: { family: FONT_MONO, size: 12 },
      callbacks: {
        label(ctx) {
          const item = props.hours[ctx.dataIndex]
          return [
            ` Số đơn: ${ctx.parsed.y} đơn`,
            ` Doanh thu: ${formatVnd(item?.revenue ?? 0)}`,
          ]
        },
      },
    },
  },
  scales: {
    x: {
      grid: { display: false },
      ticks: {
        color: REPORT_PALETTE.tick,
        font: { family: FONT_MONO, size: 10 },
        maxRotation: 0,
        autoSkip: true,
        maxTicksLimit: 12,
      },
    },
    y: {
      beginAtZero: true,
      grid: { color: REPORT_PALETTE.grid },
      ticks: {
        color: REPORT_PALETTE.tick,
        precision: 0,
        font: { family: FONT_MONO, size: 11 },
      },
    },
  },
}))
</script>

<template>
  <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
    <div class="flex items-start justify-between gap-2">
      <div>
        <h2 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <Clock :size="18" class="text-primary" />
          Khung giờ cao điểm (24h)
        </h2>
        <p class="text-xs text-muted-foreground mt-0.5">
          Phân bổ đơn hoàn tất theo giờ địa phương để sắp xếp nhân sự quầy pha chế.
        </p>
      </div>
      <span
        v-if="peakHour"
        class="inline-flex items-center gap-1 rounded-full bg-amber-50 border border-amber-200 px-2.5 py-1 text-xs font-semibold text-amber-900 shrink-0 font-mono tabular-nums"
      >
        Đỉnh: {{ peakHour.label }} ({{ peakHour.orders_count }} đơn)
      </span>
    </div>

    <div v-if="loading" class="h-56 rounded-xl bg-muted/50 animate-pulse" />
    <div
      v-else-if="!hasData"
      class="h-56 rounded-xl border border-dashed border-border flex flex-col items-center justify-center text-center px-4"
    >
      <Clock :size="26" class="text-muted-foreground/60 mb-2" />
      <p class="text-sm font-medium text-foreground">Chưa có dữ liệu đơn hàng theo giờ</p>
    </div>
    <template v-else>
      <div class="h-56 relative">
        <Bar :data="chartData" :options="chartOptions" />
      </div>

      <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-slate-100">
        <div
          v-for="shift in shifts"
          :key="shift.key"
          class="rounded-xl bg-slate-50 border border-slate-200/70 px-3 py-2"
        >
          <p class="text-[11px] font-semibold text-muted-foreground truncate">{{ shift.label }}</p>
          <p class="font-mono tabular-nums text-sm font-bold text-foreground mt-0.5">
            {{ shift.orders_count }} đơn
          </p>
          <p class="font-mono tabular-nums text-[11px] text-primary">
            {{ formatVnd(shift.revenue) }}
          </p>
        </div>
      </div>
    </template>
  </div>
</template>
