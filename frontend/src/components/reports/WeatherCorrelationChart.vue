<script setup>
import { computed, ref } from 'vue'
import { Bar } from 'vue-chartjs'
import { CloudSun } from 'lucide-vue-next'
import { CATEGORY_CHART_COLORS, FONT_MONO, FONT_SANS, REPORT_PALETTE } from './chartSetup'

const props = defineProps({
  bands: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
})

const mode = ref('temperature') // 'temperature' | 'category'

const hasData = computed(() => props.bands.some((b) => Number(b.items_count ?? 0) > 0))

const chartData = computed(() => {
  const labels = props.bands.map((b) => b.label)

  if (mode.value === 'category' && props.categories.length > 0) {
    return {
      labels,
      datasets: props.categories.map((cat, idx) => ({
        label: cat,
        data: props.bands.map((b) => Number(b.by_category?.[cat]?.percent ?? 0)),
        backgroundColor: CATEGORY_CHART_COLORS[idx % CATEGORY_CHART_COLORS.length],
        borderRadius: 3,
      })),
    }
  }

  return {
    labels,
    datasets: [
      {
        label: 'Đồ uống Lạnh (%)',
        data: props.bands.map((b) => Number(b.by_temperature_type?.cold?.percent ?? 0)),
        backgroundColor: REPORT_PALETTE.blue,
        borderRadius: 3,
      },
      {
        label: 'Đồ uống Nóng (%)',
        data: props.bands.map((b) => Number(b.by_temperature_type?.hot?.percent ?? 0)),
        backgroundColor: REPORT_PALETTE.orange,
        borderRadius: 3,
      },
      {
        label: 'Phục vụ cả hai (%)',
        data: props.bands.map((b) => Number(b.by_temperature_type?.both?.percent ?? 0)),
        backgroundColor: REPORT_PALETTE.amber,
        borderRadius: 3,
      },
    ],
  }
})

const chartOptions = computed(() => ({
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
      stacked: true,
      grid: { display: false },
      ticks: {
        color: REPORT_PALETTE.tick,
        font: { family: FONT_SANS, size: 11 },
      },
    },
    y: {
      stacked: true,
      beginAtZero: true,
      max: 100,
      grid: { color: REPORT_PALETTE.grid },
      ticks: {
        color: REPORT_PALETTE.tick,
        font: { family: FONT_MONO, size: 11 },
        callback: (value) => `${value}%`,
      },
    },
  },
}))
</script>

<template>
  <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
      <div>
        <h2 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <CloudSun :size="18" class="text-primary" />
          Tương quan Thời tiết &amp; Đồ uống
        </h2>
        <p class="text-xs text-muted-foreground mt-0.5">
          Tỷ trọng ly bán theo ngưỡng nhiệt độ lúc đặt đơn (`context_snapshot`).
        </p>
      </div>

      <div class="inline-flex items-center rounded-xl border border-slate-200 bg-slate-50 p-1 self-start">
        <button
          type="button"
          class="px-2.5 py-1 rounded-lg text-xs font-semibold transition-colors cursor-pointer"
          :class="mode === 'temperature' ? 'bg-white text-primary shadow-xs border border-slate-200/80' : 'text-muted-foreground hover:text-foreground'"
          @click="mode = 'temperature'"
        >
          Nóng / Lạnh
        </button>
        <button
          type="button"
          class="px-2.5 py-1 rounded-lg text-xs font-semibold transition-colors cursor-pointer"
          :class="mode === 'category' ? 'bg-white text-primary shadow-xs border border-slate-200/80' : 'text-muted-foreground hover:text-foreground'"
          @click="mode = 'category'"
        >
          Danh mục
        </button>
      </div>
    </div>

    <div v-if="loading" class="h-56 rounded-xl bg-muted/50 animate-pulse" />
    <div
      v-else-if="!hasData"
      class="h-56 rounded-xl border border-dashed border-border flex flex-col items-center justify-center text-center px-4"
    >
      <CloudSun :size="26" class="text-muted-foreground/60 mb-2" />
      <p class="text-sm font-medium text-foreground">Chưa có dữ liệu đơn hàng hoàn tất để đối chiếu thời tiết</p>
    </div>
    <template v-else>
      <div class="h-56 relative">
        <Bar :data="chartData" :options="chartOptions" />
      </div>

      <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-slate-100">
        <div
          v-for="band in bands"
          :key="band.band"
          class="rounded-xl bg-slate-50 border border-slate-200/70 px-3 py-2"
        >
          <p class="text-[11px] font-semibold text-muted-foreground truncate">{{ band.label }}</p>
          <p class="font-mono tabular-nums text-sm font-bold text-foreground mt-0.5">
            {{ band.items_count }} ly
          </p>
          <p class="font-mono tabular-nums text-[11px] text-muted-foreground">
            {{ band.orders_count }} đơn
          </p>
        </div>
      </div>
    </template>
  </div>
</template>
