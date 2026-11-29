<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import {
  ArrowDown,
  ArrowUp,
  Bot,
  CheckCircle2,
  Filter,
  Microscope,
  Minus,
  ShieldAlert,
  Sparkles,
  User,
  X,
} from 'lucide-vue-next'
import { formatVnd, strategyTitle, variantTitle } from './chartSetup'

const props = defineProps({
  open: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
  detail: { type: Object, default: null },
  maskEmail: { type: Boolean, default: true },
})

const emit = defineEmits(['close'])

const dialogRef = ref(null)

const displayEmail = computed(() => {
  const user = props.detail?.stage_1_input?.user
  if (!user) return '—'
  return props.maskEmail ? (user.masked_email || '—') : (user.email || '—')
})

const hasConstraints = computed(() => {
  const c = props.detail?.stage_1_input?.extracted_constraints
  return c && typeof c === 'object' && Object.keys(c).length > 0
})

function handleKeydown(event) {
  if (!props.open) return
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
    return
  }
  if (event.key !== 'Tab') return
  const focusable = dialogRef.value?.querySelectorAll('button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])')
  if (!focusable?.length) return
  const first = focusable[0]
  const last = focusable[focusable.length - 1]
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}

watch(
  () => props.open,
  async (isOpen) => {
    if (isOpen) {
      document.body.style.overflow = 'hidden'
      await nextTick()
      dialogRef.value?.focus()
    } else {
      document.body.style.overflow = ''
    }
  },
)

onBeforeUnmount(() => {
  document.body.style.overflow = ''
})

function signalPercent(val) {
  return Math.min(100, Math.max(0, Math.round(Number(val ?? 0) * 100)))
}

function rankDeltaInfo(delta) {
  if (delta === null || delta === undefined) {
    return { label: 'Mới', cls: 'bg-slate-100 text-slate-600', type: 'neutral' }
  }
  if (delta > 0) {
    return { label: `+${delta}`, cls: 'bg-emerald-50 text-emerald-700 border-emerald-200', type: 'up' }
  }
  if (delta < 0) {
    return { label: `${delta}`, cls: 'bg-rose-50 text-rose-700 border-rose-200', type: 'down' }
  }
  return { label: '0', cls: 'bg-slate-100 text-slate-600 border-slate-200', type: 'neutral' }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="fixed inset-0 z-[80] flex items-center justify-center p-3 sm:p-6"
      @keydown="handleKeydown"
    >
      <div class="absolute inset-0 bg-slate-900/55 backdrop-blur-xs" aria-hidden="true" @click="emit('close')" />

      <div
        ref="dialogRef"
        role="dialog"
        aria-modal="true"
        aria-label="Chi tiết AI Pipeline Inspector"
        tabindex="-1"
        class="relative w-full max-w-5xl max-h-[90vh] bg-white rounded-2xl shadow-2xl border border-slate-200 flex flex-col overflow-hidden outline-hidden"
      >
        <!-- Header -->
        <div class="flex items-center justify-between gap-3 px-6 py-4 bg-slate-900 text-slate-50 shrink-0">
          <div class="flex items-center gap-3 min-w-0">
            <div class="size-9 rounded-xl bg-amber-500/20 text-amber-400 flex items-center justify-center shrink-0">
              <Microscope :size="20" />
            </div>
            <div class="min-w-0">
              <h2 class="font-heading text-base font-bold truncate">
                AI Pipeline Inspector · Phiên #{{ detail?.summary?.id ?? '…' }}
              </h2>
              <p v-if="detail?.summary" class="text-xs text-slate-300 truncate">
                {{ strategyTitle(detail.summary.strategy) }} · {{ variantTitle(detail.summary.experiment_variant) }}
              </p>
            </div>
          </div>

          <button
            type="button"
            aria-label="Đóng trình soi pipeline"
            class="p-2 rounded-xl text-slate-300 hover:text-white hover:bg-slate-800 transition-colors cursor-pointer"
            @click="emit('close')"
          >
            <X :size="20" />
          </button>
        </div>

        <!-- Body -->
        <div class="flex-1 overflow-y-auto p-5 sm:p-6 bg-slate-50/70 space-y-5">
          <div v-if="loading" class="space-y-4">
            <div class="h-28 rounded-2xl bg-slate-200/70 animate-pulse" />
            <div class="h-36 rounded-2xl bg-slate-200/70 animate-pulse" />
            <div class="h-48 rounded-2xl bg-slate-200/70 animate-pulse" />
          </div>

          <p v-else-if="error" class="rounded-xl bg-destructive-bg text-destructive px-4 py-3 text-sm font-medium">
            {{ error }}
          </p>

          <template v-else-if="detail">
            <!-- Telemetry Strip -->
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2.5">
              <div class="rounded-xl bg-white border border-slate-200 px-3.5 py-2.5">
                <p class="text-[11px] font-semibold text-muted-foreground uppercase">Tổng độ trễ</p>
                <p class="font-mono tabular-nums text-sm font-bold text-foreground mt-0.5">
                  {{ detail.summary.latency_ms ?? '—' }} ms
                </p>
              </div>
              <div class="rounded-xl bg-white border border-slate-200 px-3.5 py-2.5">
                <p class="text-[11px] font-semibold text-muted-foreground uppercase">LLM Latency</p>
                <p class="font-mono tabular-nums text-sm font-bold text-foreground mt-0.5">
                  {{ detail.summary.llm_latency_ms ?? '—' }} ms
                </p>
              </div>
              <div class="rounded-xl bg-white border border-slate-200 px-3.5 py-2.5">
                <p class="text-[11px] font-semibold text-muted-foreground uppercase">Tokens (In / Out)</p>
                <p class="font-mono tabular-nums text-sm font-bold text-foreground mt-0.5">
                  {{ detail.summary.prompt_tokens ?? 0 }} / {{ detail.summary.completion_tokens ?? 0 }}
                </p>
              </div>
              <div class="rounded-xl bg-white border border-slate-200 px-3.5 py-2.5">
                <p class="text-[11px] font-semibold text-muted-foreground uppercase">Chi phí OpenAI</p>
                <p class="font-mono tabular-nums text-sm font-bold text-primary mt-0.5">
                  ${{ Number(detail.summary.estimated_cost_usd ?? 0).toFixed(5) }}
                </p>
              </div>
              <div class="rounded-xl bg-white border border-slate-200 px-3.5 py-2.5 col-span-2 sm:col-span-1">
                <p class="text-[11px] font-semibold text-muted-foreground uppercase">Kết quả phiên</p>
                <p
                  class="text-xs font-bold mt-1 flex items-center gap-1"
                  :class="detail.summary.conversion?.is_converted ? 'text-emerald-700' : 'text-slate-600'"
                >
                  <CheckCircle2 v-if="detail.summary.conversion?.is_converted" :size="14" />
                  {{
                    detail.summary.conversion?.is_converted
                      ? `Đặt #${detail.summary.conversion.matched_rank}: ${detail.summary.conversion.matched_drink_name}`
                      : `Chưa đặt (${detail.summary.events_summary?.clicks ?? 0} click)`
                  }}
                </p>
              </div>
            </div>

            <!-- STAGE 1: Input & Context -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
              <div class="flex items-center justify-between gap-2">
                <h3 class="font-heading text-sm font-bold text-foreground flex items-center gap-2">
                  <span class="size-6 rounded-full bg-primary text-white text-xs inline-flex items-center justify-center font-mono">1</span>
                  Giai đoạn 1 — Input, Hồ sơ sở thích &amp; Ngữ cảnh
                </h3>
                <span
                  v-if="detail.stage_1_input.user_tier"
                  class="rounded-full bg-slate-100 border border-slate-200 px-2.5 py-0.5 text-[11px] font-mono font-semibold text-slate-700 uppercase"
                >
                  Tier: {{ detail.stage_1_input.user_tier }}
                </span>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <div class="rounded-xl bg-slate-50 border border-slate-200/80 p-3.5 space-y-2">
                  <p class="font-semibold text-foreground flex items-center gap-1.5">
                    <User :size="14" class="text-primary" />
                    {{ detail.stage_1_input.user?.name || 'Khách' }}
                    <span class="font-mono text-muted-foreground font-normal">({{ displayEmail }})</span>
                  </p>
                  <div v-if="detail.stage_1_input.preference" class="space-y-1.5">
                    <div class="flex flex-wrap gap-1.5 items-center">
                      <span class="text-muted-foreground">Khẩu vị:</span>
                      <span
                        v-for="tag in detail.stage_1_input.preference.taste_tags"
                        :key="tag"
                        class="rounded-md bg-amber-50 border border-amber-200 px-2 py-0.5 text-[11px] font-medium text-amber-900"
                      >
                        {{ tag }}
                      </span>
                      <span v-if="!detail.stage_1_input.preference.taste_tags?.length" class="text-muted-foreground italic">Chưa khai báo</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5 items-center">
                      <span class="text-muted-foreground flex items-center gap-1">
                        <ShieldAlert :size="12" class="text-destructive" /> Tránh dị ứng:
                      </span>
                      <span
                        v-for="alg in detail.stage_1_input.preference.avoid_allergens"
                        :key="alg"
                        class="rounded-md bg-rose-50 border border-rose-200 px-2 py-0.5 text-[11px] font-semibold text-rose-800"
                      >
                        {{ alg }}
                      </span>
                      <span v-if="!detail.stage_1_input.preference.avoid_allergens?.length" class="text-muted-foreground">Không có</span>
                    </div>
                  </div>
                </div>

                <div class="rounded-xl bg-slate-50 border border-slate-200/80 p-3.5 space-y-1.5">
                  <p class="font-semibold text-foreground flex items-center gap-1.5">
                    <Sparkles :size="14" class="text-primary" /> Ngữ cảnh thực tế lúc gọi AI
                  </p>
                  <div class="grid grid-cols-2 gap-y-1 text-muted-foreground">
                    <span>Giờ / Ngày:</span>
                    <span class="font-mono text-foreground">{{ detail.stage_1_input.context.current_time || `${detail.stage_1_input.context.hour ?? '—'}:00` }} · {{ detail.stage_1_input.context.current_date || '—' }}</span>
                    <span>Thời tiết:</span>
                    <span class="font-mono text-foreground">{{ detail.stage_1_input.context.temperature ?? '—' }}°C · {{ detail.stage_1_input.context.weather || 'Không rõ' }}</span>
                    <span>Địa điểm / Dịp:</span>
                    <span class="text-foreground">{{ detail.stage_1_input.context.location_name || detail.stage_1_input.context.occasion || 'Mặc định' }}</span>
                  </div>
                </div>
              </div>

              <div v-if="detail.stage_1_input.query_text" class="rounded-xl bg-indigo-50/70 border border-indigo-200 p-3.5 text-xs space-y-2">
                <p class="font-semibold text-indigo-950 flex items-center gap-1.5">
                  <Bot :size="14" /> Câu hỏi AI Barista: <span class="italic font-normal">“{{ detail.stage_1_input.query_text }}”</span>
                </p>
                <pre v-if="hasConstraints" class="font-mono text-[11px] bg-white/80 rounded-lg p-2.5 border border-indigo-100 overflow-x-auto text-slate-800">{{ JSON.stringify(detail.stage_1_input.extracted_constraints, null, 2) }}</pre>
              </div>
            </section>

            <!-- STAGE 2: Pre-filter Funnel -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
              <div class="flex items-center justify-between gap-2">
                <h3 class="font-heading text-sm font-bold text-foreground flex items-center gap-2">
                  <span class="size-6 rounded-full bg-primary text-white text-xs inline-flex items-center justify-center font-mono">2</span>
                  Giai đoạn 2 — Phễu lọc cứng (Constraint-First Pre-filter)
                </h3>
                <span
                  v-if="detail.stage_2_prefilter?.temperature_relaxed"
                  class="rounded-full bg-amber-50 border border-amber-200 px-2.5 py-0.5 text-[11px] font-semibold text-amber-800"
                >
                  Đã nới điều kiện nhiệt độ để giữ đủ món an toàn
                </span>
              </div>

              <p v-if="!detail.stage_2_prefilter?.available" class="text-xs text-muted-foreground italic">
                Phiên log cũ chưa ghi thông số phễu pre-filter chi tiết.
              </p>

              <div v-else class="space-y-2.5">
                <div
                  v-for="step in detail.stage_2_prefilter.funnel_steps"
                  :key="step.key"
                  class="flex flex-col gap-1"
                >
                  <div class="flex items-center justify-between text-xs">
                    <span class="font-medium text-foreground flex items-center gap-1.5">
                      <Filter :size="12" class="text-primary" />
                      {{ step.label }}
                      <span v-if="step.removed > 0" class="text-[11px] font-mono font-semibold text-rose-600">
                        (-{{ step.removed }} món bị loại)
                      </span>
                    </span>
                    <span class="font-mono tabular-nums font-bold text-foreground">
                      {{ step.count }} món ({{ step.percent_of_total }}%)
                    </span>
                  </div>
                  <div class="h-2.5 rounded-full bg-slate-100 overflow-hidden">
                    <div
                      class="h-full rounded-full bg-primary transition-all"
                      :style="{ width: `${Math.min(100, Math.max(step.count > 0 ? 3 : 0, step.percent_of_total))}%` }"
                    />
                  </div>
                </div>
              </div>
            </section>

            <!-- STAGE 3: Top 10 Hybrid Score Breakdown -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="font-heading text-sm font-bold text-foreground flex items-center gap-2">
                  <span class="size-6 rounded-full bg-primary text-white text-xs inline-flex items-center justify-center font-mono">3</span>
                  Giai đoạn 3 — Chấm điểm Top 10 ứng viên (`score_breakdown`)
                </h3>
                <div class="flex flex-wrap items-center gap-2 text-[11px]">
                  <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-xs bg-indigo-500" /> Semantic</span>
                  <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-xs bg-teal-600" /> Collaborative</span>
                  <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-xs bg-amber-500" /> Context</span>
                  <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-xs bg-emerald-600" /> Rating</span>
                  <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-xs bg-rose-600" /> Penalty</span>
                </div>
              </div>

              <p v-if="!detail.stage_3_candidates?.length" class="text-xs text-muted-foreground italic">
                Phiên này không có danh sách ứng viên (out-of-scope hoặc không có món phù hợp).
              </p>

              <div v-else class="overflow-x-auto">
                <table class="w-full text-xs border-collapse">
                  <thead>
                    <tr class="border-b border-slate-200 text-left text-[11px] text-muted-foreground uppercase">
                      <th class="py-2 px-2">Pre #</th>
                      <th class="py-2 px-2">Đồ uống</th>
                      <th class="py-2 px-2 min-w-[260px]">Phân rã 4 tín hiệu &amp; phạt</th>
                      <th class="py-2 px-2 text-right">Tổng điểm</th>
                      <th class="py-2 px-2 text-center">Top 5</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="item in detail.stage_3_candidates"
                      :key="item.drink.id"
                      class="border-b border-slate-100"
                      :class="item.selected_in_final ? 'bg-amber-50/40' : ''"
                    >
                      <td class="py-2 px-2 font-mono font-bold text-muted-foreground">#{{ item.pre_rank }}</td>
                      <td class="py-2 px-2">
                        <p class="font-semibold text-foreground">
                          {{ item.drink.name }}
                          <span v-if="item.drink.is_deleted" class="text-[10px] text-rose-600 font-normal">(đã xóa)</span>
                        </p>
                        <p class="text-[11px] text-muted-foreground">
                          {{ item.drink.category || '—' }} · {{ item.drink.price !== null ? formatVnd(item.drink.price) : '—' }}
                        </p>
                      </td>
                      <td class="py-2 px-2">
                        <div v-if="item.score_breakdown" class="space-y-1">
                          <div class="grid grid-cols-5 gap-1 h-2">
                            <div class="bg-slate-100 rounded-xs overflow-hidden" title="Semantic">
                              <div class="h-full bg-indigo-500" :style="{ width: `${signalPercent(item.score_breakdown.semantic)}%` }" />
                            </div>
                            <div class="bg-slate-100 rounded-xs overflow-hidden" title="Collaborative">
                              <div class="h-full bg-teal-600" :style="{ width: `${signalPercent(item.score_breakdown.collaborative)}%` }" />
                            </div>
                            <div class="bg-slate-100 rounded-xs overflow-hidden" title="Context">
                              <div class="h-full bg-amber-500" :style="{ width: `${signalPercent(item.score_breakdown.context_popularity)}%` }" />
                            </div>
                            <div class="bg-slate-100 rounded-xs overflow-hidden" title="Rating">
                              <div class="h-full bg-emerald-600" :style="{ width: `${signalPercent(item.score_breakdown.rating)}%` }" />
                            </div>
                            <div class="bg-slate-100 rounded-xs overflow-hidden" title="Penalty">
                              <div class="h-full bg-rose-600" :style="{ width: `${signalPercent(item.score_breakdown.penalty)}%` }" />
                            </div>
                          </div>
                          <p class="font-mono text-[10px] text-muted-foreground">
                            S:{{ item.score_breakdown.semantic }} · CF:{{ item.score_breakdown.collaborative }} · Ctx:{{ item.score_breakdown.context_popularity }} · R:{{ item.score_breakdown.rating }}
                            <span v-if="item.score_breakdown.penalty > 0" class="text-rose-600 font-semibold">
                              · -P:{{ item.score_breakdown.penalty }}
                            </span>
                          </p>
                        </div>
                        <span v-else class="text-muted-foreground italic">Chiến lược cơ bản không có multi-signal breakdown</span>
                      </td>
                      <td class="py-2 px-2 text-right font-mono font-bold text-primary tabular-nums">
                        {{ item.score !== null ? item.score.toFixed(4) : '—' }}
                      </td>
                      <td class="py-2 px-2 text-center">
                        <span
                          v-if="item.selected_in_final"
                          class="inline-flex rounded-full bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-[10px] font-bold text-emerald-700"
                        >
                          Đã chọn
                        </span>
                        <span v-else class="text-slate-400">—</span>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </section>

            <!-- STAGE 4: LLM Re-rank Diff -->
            <section class="rounded-2xl border border-slate-200 bg-white p-5 space-y-3">
              <div class="flex items-center justify-between gap-2">
                <h3 class="font-heading text-sm font-bold text-foreground flex items-center gap-2">
                  <span class="size-6 rounded-full bg-primary text-white text-xs inline-flex items-center justify-center font-mono">4</span>
                  Giai đoạn 4 — Đối chiếu Thứ hạng &amp; Lý do LLM Re-rank (Top 5)
                </h3>
                <span
                  class="rounded-full px-2.5 py-0.5 text-[11px] font-semibold border"
                  :class="detail.stage_4_rerank?.used_llm ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-slate-100 border-slate-200 text-slate-700'"
                >
                  {{ detail.stage_4_rerank?.used_llm ? 'Có LLM Re-rank' : 'Không qua LLM (Baseline / Fallback)' }}
                </span>
              </div>

              <div v-if="detail.stage_4_rerank?.items?.length" class="space-y-2.5">
                <div
                  v-for="item in detail.stage_4_rerank.items"
                  :key="item.drink.id"
                  class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex flex-col sm:flex-row sm:items-start gap-3"
                >
                  <div class="flex items-center gap-2 shrink-0">
                    <span class="size-7 rounded-lg bg-primary text-white font-mono font-bold text-xs flex items-center justify-center">
                      #{{ item.final_rank }}
                    </span>
                    <span
                      class="inline-flex items-center gap-0.5 rounded-md border px-1.5 py-0.5 text-[11px] font-mono font-bold"
                      :class="rankDeltaInfo(item.rank_delta).cls"
                      :title="`Thứ hạng trước LLM: #${item.pre_rank ?? '?'}`"
                    >
                      <ArrowUp v-if="rankDeltaInfo(item.rank_delta).type === 'up'" :size="11" />
                      <ArrowDown v-else-if="rankDeltaInfo(item.rank_delta).type === 'down'" :size="11" />
                      <Minus v-else :size="11" />
                      {{ rankDeltaInfo(item.rank_delta).label }}
                    </span>
                  </div>

                  <div class="flex-1 min-w-0">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                      <p class="font-semibold text-sm text-foreground">
                        {{ item.drink.name }}
                        <span class="text-xs font-mono font-normal text-muted-foreground ml-1">
                          (Pre #{{ item.pre_rank ?? '?' }} · Điểm {{ item.score !== null ? item.score.toFixed(4) : '—' }})
                        </span>
                      </p>
                    </div>
                    <p class="text-xs text-muted-foreground mt-1 leading-relaxed">
                      {{ item.explanation || detail.stage_4_rerank?.legacy_explanation_text || 'Sử dụng lý do fallback theo ngữ cảnh.' }}
                    </p>
                  </div>
                </div>
              </div>
              <p v-else class="text-xs text-muted-foreground italic">Không có danh sách Top 5 cho phiên này.</p>
            </section>
          </template>
        </div>
      </div>
    </div>
  </Teleport>
</template>
