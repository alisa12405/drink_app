<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import {
  Bot,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock,
  Eye,
  EyeOff,
  Microscope,
  RotateCcw,
  Search,
  Sparkles,
} from 'lucide-vue-next'
import { adminReportsApi } from '@/services/adminApi'
import BaseButton from '@/components/ui/BaseButton.vue'
import { strategyTitle } from './chartSetup'

const props = defineProps({
  fromDate: { type: String, default: '' },
  toDate: { type: String, default: '' },
  windowHours: { type: Number, default: 24 },
  active: { type: Boolean, default: false },
  maskEmail: { type: Boolean, default: true },
})

const emit = defineEmits(['update:maskEmail', 'inspect'])

const filters = reactive({
  strategy: '',
  source: 'all',
  converted: 'all',
  user_id: '',
})

const logs = ref([])
const availableStrategies = ref([])
const pagination = reactive({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
})
const loading = ref(false)
const errorMessage = ref('')
const hasLoadedOnce = ref(false)

const STRATEGY_OPTION_KEYS = computed(() => {
  const known = ['hybrid_llm', 'hybrid', 'semantic_only', 'rule_based', 'popular', 'ai_barista_rag', 'ai_barista_fallback', 'ai_barista_no_match', 'ai_barista_out_of_scope']
  const set = new Set([...known, ...availableStrategies.value])
  return Array.from(set)
})

function buildQuery(page = 1) {
  const params = {
    page,
    per_page: pagination.per_page,
    window_hours: props.windowHours,
  }
  if (props.fromDate) params.from = props.fromDate
  if (props.toDate) params.to = props.toDate
  if (filters.strategy) params.strategy = filters.strategy
  if (filters.source && filters.source !== 'all') params.source = filters.source
  if (filters.converted && filters.converted !== 'all') params.converted = filters.converted
  if (String(filters.user_id).trim() !== '') params.user_id = Number(filters.user_id)
  return params
}

async function loadLogs(page = 1) {
  loading.value = true
  errorMessage.value = ''
  try {
    const { data } = await adminReportsApi.recommendationLogs(buildQuery(page))
    logs.value = data.data ?? []
    pagination.current_page = Number(data.meta?.current_page ?? 1)
    pagination.last_page = Number(data.meta?.last_page ?? 1)
    pagination.per_page = Number(data.meta?.per_page ?? 15)
    pagination.total = Number(data.meta?.total ?? 0)
    if (Array.isArray(data.meta?.available_strategies)) {
      availableStrategies.value = data.meta.available_strategies
    }
    hasLoadedOnce.value = true
  } catch {
    errorMessage.value = 'Không tải được nhật ký phiên gợi ý AI.'
  } finally {
    loading.value = false
  }
}

function resetFilters() {
  filters.strategy = ''
  filters.source = 'all'
  filters.converted = 'all'
  filters.user_id = ''
  loadLogs(1)
}

function formatDateTime(iso) {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  })
}

function displayEmail(user) {
  if (!user) return 'Khách'
  return props.maskEmail ? (user.masked_email || '—') : (user.email || '—')
}

function contextSummaryText(ctx) {
  if (!ctx) return 'Không rõ ngữ cảnh'
  const parts = []
  if (ctx.temperature !== null && ctx.temperature !== undefined) {
    parts.push(`${ctx.temperature}°C`)
  }
  if (ctx.current_time) {
    parts.push(ctx.current_time)
  }
  if (ctx.weather) {
    parts.push(ctx.weather)
  }
  if (ctx.occasion) {
    parts.push(`Dịp: ${ctx.occasion}`)
  }
  return parts.length > 0 ? parts.join(' · ') : 'Mặc định theo hồ sơ'
}

watch(
  () => props.active,
  (isActive) => {
    if (isActive && !hasLoadedOnce.value) {
      loadLogs(1)
    }
  },
  { immediate: true },
)

onMounted(() => {
  if (props.active && !hasLoadedOnce.value) {
    loadLogs(1)
  }
})

defineExpose({ reload: () => loadLogs(1) })
</script>

<template>
  <div class="flex flex-col gap-4">
    <!-- Filter & Privacy Bar -->
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs flex flex-col gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div class="flex flex-col gap-1 min-w-[180px] flex-1">
          <label for="inspector-strategy" class="text-xs font-semibold text-muted-foreground">Chiến lược</label>
          <select
            id="inspector-strategy"
            v-model="filters.strategy"
            class="h-9 rounded-xl border border-border bg-input-background px-3 text-xs font-medium text-foreground outline-hidden focus:border-primary"
          >
            <option value="">Tất cả chiến lược</option>
            <option v-for="strat in STRATEGY_OPTION_KEYS" :key="strat" :value="strat">
              {{ strategyTitle(strat) }}
            </option>
          </select>
        </div>

        <div class="flex flex-col gap-1 min-w-[155px]">
          <label for="inspector-source" class="text-xs font-semibold text-muted-foreground">Nguồn gợi ý</label>
          <select
            id="inspector-source"
            v-model="filters.source"
            class="h-9 rounded-xl border border-border bg-input-background px-3 text-xs font-medium text-foreground outline-hidden focus:border-primary"
          >
            <option value="all">Tất cả nguồn</option>
            <option value="profile">Hồ sơ &amp; Ngữ cảnh</option>
            <option value="ai_barista">AI Barista</option>
          </select>
        </div>

        <div class="flex flex-col gap-1 min-w-[155px]">
          <label for="inspector-converted" class="text-xs font-semibold text-muted-foreground">Chuyển đổi</label>
          <select
            id="inspector-converted"
            v-model="filters.converted"
            class="h-9 rounded-xl border border-border bg-input-background px-3 text-xs font-medium text-foreground outline-hidden focus:border-primary"
          >
            <option value="all">Tất cả trạng thái</option>
            <option value="yes">Đã đặt món</option>
            <option value="no">Chưa đặt món</option>
          </select>
        </div>

        <div class="flex flex-col gap-1 w-28">
          <label for="inspector-user-id" class="text-xs font-semibold text-muted-foreground">User ID</label>
          <input
            id="inspector-user-id"
            v-model="filters.user_id"
            type="number"
            min="1"
            placeholder="VD: 5"
            class="h-9 rounded-xl border border-border bg-input-background px-3 text-xs font-mono text-foreground outline-hidden focus:border-primary"
          />
        </div>

        <div class="flex items-center gap-2">
          <BaseButton :full-width="false" size="sm" type="button" @click="loadLogs(1)">
            <Search :size="14" /> Lọc phiên
          </BaseButton>
          <button
            type="button"
            class="h-9 inline-flex items-center gap-1.5 rounded-xl border border-border bg-white px-3 text-xs font-semibold text-muted-foreground hover:text-foreground hover:bg-muted/50 transition-colors cursor-pointer"
            @click="resetFilters"
          >
            <RotateCcw :size="13" /> Đặt lại
          </button>
        </div>

        <button
          type="button"
          class="ml-auto h-9 inline-flex items-center gap-2 rounded-xl border px-3 text-xs font-semibold transition-colors cursor-pointer"
          :class="
            maskEmail
              ? 'border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100'
              : 'border-slate-300 bg-slate-50 text-slate-700 hover:bg-slate-100'
          "
          :aria-pressed="maskEmail"
          title="Che email theo dạng abc***@domain khi trình chiếu màn hình lớn"
          @click="emit('update:maskEmail', !maskEmail)"
        >
          <EyeOff v-if="maskEmail" :size="14" />
          <Eye v-else :size="14" />
          <span>{{ maskEmail ? 'Đang ẩn email khách (abc***@...)' : 'Đang hiện email đầy đủ' }}</span>
        </button>
      </div>
    </div>

    <!-- Logs Table -->
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
      <div class="flex items-center justify-between gap-2">
        <div>
          <h2 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
            <Microscope :size="18" class="text-primary" />
            Nhật ký Phiên gợi ý AI ({{ pagination.total }})
          </h2>
          <p class="text-xs text-muted-foreground mt-0.5">
            Chọn bất kỳ phiên nào để mở trình soi 4 giai đoạn: Input &amp; Context → Phễu Pre-filter → Top 10 Breakdown → LLM Re-rank Diff.
          </p>
        </div>
      </div>

      <p v-if="errorMessage" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
        {{ errorMessage }}
      </p>

      <div v-if="loading" class="space-y-2.5">
        <div v-for="i in 5" :key="i" class="h-12 rounded-xl bg-muted/50 animate-pulse" />
      </div>

      <p v-else-if="logs.length === 0" class="text-sm text-muted-foreground py-10 text-center">
        Không tìm thấy phiên gợi ý nào khớp bộ lọc hiện tại.
      </p>

      <div v-else class="overflow-x-auto">
        <table class="w-full text-xs sm:text-sm border-collapse">
          <thead>
            <tr class="border-b border-slate-200 text-left">
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide">Phiên / Thời gian</th>
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide">Khách hàng</th>
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide">Ngữ cảnh &amp; Câu hỏi</th>
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide">Chiến lược</th>
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide text-right">Độ trễ / Chi phí</th>
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide">Chuyển đổi</th>
              <th class="py-2.5 px-3 font-semibold text-muted-foreground uppercase text-[11px] tracking-wide text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in logs"
              :key="row.id"
              class="border-b border-slate-100 hover:bg-secondary/35 transition-colors"
            >
              <td class="py-2.5 px-3 align-top whitespace-nowrap">
                <p class="font-mono font-bold text-foreground">#{{ row.id }}</p>
                <p class="text-[11px] text-muted-foreground font-mono">{{ formatDateTime(row.created_at) }}</p>
              </td>

              <td class="py-2.5 px-3 align-top">
                <p class="font-semibold text-foreground">{{ row.user?.name || 'Khách' }}</p>
                <p class="text-[11px] font-mono text-muted-foreground">{{ displayEmail(row.user) }}</p>
              </td>

              <td class="py-2.5 px-3 align-top max-w-[260px]">
                <p class="text-xs text-foreground truncate" :title="contextSummaryText(row.context_summary)">
                  {{ contextSummaryText(row.context_summary) }}
                </p>
                <p
                  v-if="row.query_text"
                  class="text-[11px] text-primary font-medium mt-0.5 truncate"
                  :title="row.query_text"
                >
                  “{{ row.query_text }}”
                </p>
              </td>

              <td class="py-2.5 px-3 align-top">
                <span
                  class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold border"
                  :class="
                    row.source === 'ai_barista'
                      ? 'bg-indigo-50 border-indigo-200 text-indigo-800'
                      : 'bg-amber-50 border-amber-200 text-amber-900'
                  "
                >
                  <Bot v-if="row.source === 'ai_barista'" :size="11" />
                  <Sparkles v-else :size="11" />
                  {{ row.source === 'ai_barista' ? 'AI Barista' : 'Hồ sơ' }}
                </span>
                <p class="text-xs font-medium text-foreground mt-1">{{ strategyTitle(row.strategy) }}</p>
              </td>

              <td class="py-2.5 px-3 align-top text-right font-mono tabular-nums whitespace-nowrap">
                <p class="text-foreground font-semibold">
                  {{ row.latency_ms !== null ? `${row.latency_ms} ms` : '—' }}
                </p>
                <p class="text-[11px] text-muted-foreground">
                  ${{ Number(row.estimated_cost_usd ?? 0).toFixed(4) }}
                </p>
              </td>

              <td class="py-2.5 px-3 align-top whitespace-nowrap">
                <span
                  v-if="row.conversion?.is_converted"
                  class="inline-flex items-center gap-1 rounded-full bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800"
                >
                  <CheckCircle2 :size="12" />
                  Đã đặt #{{ row.conversion.matched_rank ?? '?' }} · {{ row.conversion.matched_drink_name }}
                </span>
                <span
                  v-else
                  class="inline-flex items-center gap-1 rounded-full bg-slate-100 border border-slate-200 px-2.5 py-0.5 text-[11px] font-medium text-slate-600"
                >
                  <Clock :size="11" />
                  Chưa đặt ({{ row.events_summary?.clicks ?? 0 }} click)
                </span>
              </td>

              <td class="py-2.5 px-3 align-top text-right whitespace-nowrap">
                <button
                  type="button"
                  class="inline-flex items-center gap-1.5 rounded-xl border border-primary/30 bg-primary/5 px-3 py-1.5 text-xs font-semibold text-primary hover:bg-primary hover:text-white transition-colors cursor-pointer"
                  @click="emit('inspect', row.id, $event.currentTarget)"
                >
                  <Microscope :size="13" />
                  Soi Pipeline
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <div v-if="pagination.last_page > 1" class="flex items-center justify-between pt-2 border-t border-slate-100 text-xs">
        <p class="text-muted-foreground font-mono tabular-nums">
          Trang {{ pagination.current_page }} / {{ pagination.last_page }} · Tổng {{ pagination.total }} phiên
        </p>
        <div class="flex items-center gap-2">
          <button
            type="button"
            :disabled="pagination.current_page <= 1 || loading"
            class="h-8 px-2.5 rounded-lg border border-border bg-white text-foreground inline-flex items-center gap-1 disabled:opacity-40 cursor-pointer disabled:cursor-not-allowed"
            @click="loadLogs(pagination.current_page - 1)"
          >
            <ChevronLeft :size="14" /> Trước
          </button>
          <button
            type="button"
            :disabled="pagination.current_page >= pagination.last_page || loading"
            class="h-8 px-2.5 rounded-lg border border-border bg-white text-foreground inline-flex items-center gap-1 disabled:opacity-40 cursor-pointer disabled:cursor-not-allowed"
            @click="loadLogs(pagination.current_page + 1)"
          >
            Sau <ChevronRight :size="14" />
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
