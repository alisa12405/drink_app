<script setup>
import { onMounted, ref } from 'vue'
import { Activity, AlertTriangle, CheckCircle2, Cpu, Database, HardDrive, RefreshCw, ShieldAlert } from 'lucide-vue-next'
import { adminSystemApi } from '@/services/adminApi'

const health = ref(null)
const loading = ref(true)
const error = ref('')

async function loadHealth() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await adminSystemApi.health()
    health.value = data.data ?? null
  } catch {
    error.value = 'Không thể kiểm tra trạng thái hệ thống lúc này.'
  } finally {
    loading.value = false
  }
}

onMounted(loadHealth)

function statusPillClass(ok) {
  return ok
    ? 'bg-emerald-50 border-emerald-200 text-emerald-800'
    : 'bg-rose-50 border-rose-200 text-rose-800'
}
</script>

<template>
  <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs flex flex-col gap-4">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
      <div>
        <h3 class="font-heading text-base font-bold text-foreground flex items-center gap-2">
          <Activity :size="18" class="text-primary" />
          Tình trạng Hạ tầng, Vector Index &amp; Ngân sách AI
        </h3>
        <p class="text-xs text-muted-foreground mt-0.5">
          Giám sát sức khỏe Database, Redis cache/queue, driver Vector Search và hạn mức chi phí OpenAI trong ngày.
        </p>
      </div>

      <button
        type="button"
        :disabled="loading"
        class="h-8 inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-foreground hover:bg-slate-100 transition-colors cursor-pointer disabled:opacity-50 self-start sm:self-auto"
        @click="loadHealth"
      >
        <RefreshCw :size="13" :class="loading ? 'animate-spin' : ''" />
        Kiểm tra lại
      </button>
    </div>

    <div v-if="loading && !health" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
      <div v-for="i in 4" :key="i" class="h-20 rounded-xl bg-muted/50 animate-pulse" />
    </div>

    <p v-else-if="error" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
      {{ error }}
    </p>

    <template v-else-if="health">
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <!-- Database & Redis -->
        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex flex-col gap-1.5">
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-muted-foreground flex items-center gap-1.5">
              <Database :size="14" class="text-primary" /> Database &amp; Redis
            </span>
            <span
              class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold"
              :class="statusPillClass(health.database?.status === 'ok' && health.redis?.status === 'ok')"
            >
              <CheckCircle2 v-if="health.database?.status === 'ok' && health.redis?.status === 'ok'" :size="11" />
              <AlertTriangle v-else :size="11" />
              {{ health.database?.status === 'ok' && health.redis?.status === 'ok' ? 'Healthy' : 'Degraded' }}
            </span>
          </div>
          <p class="font-mono tabular-nums text-xs text-foreground mt-1">
            MySQL: <strong>{{ health.database?.latency_ms ?? '—' }} ms</strong> · Redis ({{ health.redis?.driver }}): <strong>{{ health.redis?.latency_ms ?? '—' }} ms</strong>
          </p>
        </div>

        <!-- Queue Backlog -->
        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex flex-col gap-1.5">
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-muted-foreground flex items-center gap-1.5">
              <HardDrive :size="14" class="text-primary" /> Queue ({{ health.queue?.connection }})
            </span>
            <span
              class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-mono font-semibold"
              :class="statusPillClass((health.queue?.failed_jobs ?? 0) === 0)"
            >
              Failed: {{ health.queue?.failed_jobs ?? 0 }}
            </span>
          </div>
          <p class="font-mono tabular-nums text-xs text-foreground mt-1">
            Embeddings: <strong>{{ health.queue?.embeddings_pending ?? 0 }}</strong> · Default: <strong>{{ health.queue?.default_pending ?? 0 }}</strong>
          </p>
        </div>

        <!-- Vector Index & Circuit Breaker -->
        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex flex-col gap-1.5">
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-muted-foreground flex items-center gap-1.5">
              <Cpu :size="14" class="text-primary" /> Vector Index
            </span>
            <span
              class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-mono font-semibold"
              :class="statusPillClass(Boolean(health.vector_index?.healthy))"
            >
              {{ health.vector_index?.driver }}
            </span>
          </div>
          <p class="font-mono tabular-nums text-xs text-foreground mt-1">
            {{ health.vector_index?.indexed_count ?? 0 }} vectors · Menu v{{ health.vector_index?.menu_version ?? 1 }}
          </p>
          <p class="text-[11px] text-muted-foreground">
            Circuit Reranker:
            <strong :class="health.circuit_breakers?.openai_reranker_open ? 'text-rose-700' : 'text-emerald-700'">
              {{ health.circuit_breakers?.openai_reranker_open ? 'OPEN' : 'Closed' }}
            </strong>
          </p>
        </div>

        <!-- Daily OpenAI Budget Guardrail -->
        <div
          class="rounded-xl border p-3.5 flex flex-col gap-1.5"
          :class="health.llm_budget?.exceeded ? 'border-rose-300 bg-rose-50/70' : 'border-slate-200 bg-slate-50/70'"
        >
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-muted-foreground flex items-center gap-1.5">
              <ShieldAlert :size="14" :class="health.llm_budget?.exceeded ? 'text-rose-600' : 'text-primary'" />
              Ngân sách OpenAI/ngày
            </span>
            <span
              class="font-mono tabular-nums text-[11px] font-bold"
              :class="health.llm_budget?.exceeded ? 'text-rose-700' : 'text-foreground'"
            >
              {{ health.llm_budget?.usage_percent ?? 0 }}%
            </span>
          </div>
          <p class="font-mono tabular-nums text-xs text-foreground">
            <strong>${{ Number(health.llm_budget?.daily_cost_usd ?? 0).toFixed(4) }}</strong>
            / ${{ Number(health.llm_budget?.daily_budget_usd ?? 0).toFixed(2) }}
          </p>
          <div class="h-2 rounded-full bg-slate-200 overflow-hidden">
            <div
              class="h-full rounded-full transition-all"
              :class="health.llm_budget?.exceeded ? 'bg-rose-600' : 'bg-primary'"
              :style="{ width: `${Math.min(100, Number(health.llm_budget?.usage_percent ?? 0))}%` }"
            />
          </div>
          <p v-if="health.llm_budget?.exceeded" class="text-[11px] font-semibold text-rose-700">
            Đã vượt ngưỡng ngày — tự động hạ cấp sang Hybrid không tốn token.
          </p>
        </div>
      </div>
    </template>
  </div>
</template>
