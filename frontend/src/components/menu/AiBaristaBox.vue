<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { storeToRefs } from 'pinia'
import {
  AlertTriangle,
  BarChart3,
  Check,
  LoaderCircle,
  Lock,
  LogIn,
  MessageSquare,
  Plus,
  Send,
  ShieldCheck,
  Sparkles,
  X,
} from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'
import { useRecommendationStore } from '@/stores/recommendation'
import { getCategoryEmoji, getIceLabel } from '@/constants/drinkOptions'

const emit = defineEmits(['open-detail', 'require-auth'])

const auth = useAuthStore()
const cart = useCartStore()
const recStore = useRecommendationStore()

const {
  baristaQuery,
  baristaRecommendations,
  baristaMeta,
  isBaristaLoading,
  hasAskedBarista,
  baristaError,
  cooldownSeconds,
} = storeToRefs(recStore)

const addedDrinkId = ref(null)
let addedFeedbackTimer = null

const isAdmin = computed(() => auth.user?.role === 'admin')
const charCount = computed(() => String(baristaQuery.value ?? '').length)
const canSubmit = computed(
  () =>
    auth.isAuthenticated &&
    !isBaristaLoading.value &&
    cooldownSeconds.value === 0 &&
    String(baristaQuery.value ?? '').trim().length >= 3,
)

const QUICK_PROMPTS = [
  'Trời nóng, cần tỉnh táo, không sữa',
  'Đang giảm cân, ít calo, ít ngọt',
  'Trời mưa se lạnh, muốn món ấm béo',
  'Dưới 45k, uống buổi tối không mất ngủ',
]

const ALLERGEN_CHIP_LABELS = {
  dairy: '🚫 Không sữa',
  caffeine: '🌙 Không caffeine',
  nuts: '🚫 Không hạt',
  soy: '🚫 Không đậu nành',
  gluten: '🚫 Không gluten',
}

const constraintChips = computed(() => {
  const c = baristaMeta.value?.extracted_constraints
  if (!c || baristaMeta.value?.is_drink_related === false) return []

  const chips = []
  const allergens = Array.isArray(c.exclude_allergens) ? c.exclude_allergens : []
  for (const tag of allergens) {
    chips.push({
      key: `allergen-${tag}`,
      label: ALLERGEN_CHIP_LABELS[tag] ?? `🚫 Tránh ${tag}`,
      tone: 'rose',
    })
  }

  const profileAllergens = Array.isArray(baristaMeta.value?.applied_profile_allergens)
    ? baristaMeta.value.applied_profile_allergens
    : []
  if (profileAllergens.length > 0) {
    chips.push({
      key: 'profile-allergy',
      label: `🛡️ Hợp nhất dị ứng hồ sơ (${profileAllergens.length})`,
      tone: 'emerald',
    })
  }

  if (c.preferred_temperature === 'cold') {
    chips.push({ key: 'temp-cold', label: '🧊 Đồ uống lạnh', tone: 'sky' })
  } else if (c.preferred_temperature === 'hot') {
    chips.push({ key: 'temp-hot', label: '🔥 Đồ uống nóng', tone: 'amber' })
  }

  if (Number(c.max_price) > 0) {
    chips.push({
      key: 'max-price',
      label: `💰 ≤ ${Number(c.max_price).toLocaleString('vi-VN')}₫`,
      tone: 'amber',
    })
  }

  if (Number(c.max_calories) > 0) {
    chips.push({
      key: 'max-cal',
      label: `🥗 ≤ ${Number(c.max_calories)} kcal`,
      tone: 'emerald',
    })
  }

  if (c.caffeine_preference === 'high') {
    chips.push({ key: 'caf-high', label: '⚡ Cần tỉnh táo', tone: 'amber' })
  } else if (c.caffeine_preference === 'none' && !allergens.includes('caffeine')) {
    chips.push({ key: 'caf-none', label: '🌙 Không caffeine', tone: 'indigo' })
  }

  if (c.sweetness_preference === 'no_sugar') {
    chips.push({ key: 'sweet-none', label: '🌿 Không đường', tone: 'emerald' })
  } else if (c.sweetness_preference === 'less_sweet') {
    chips.push({ key: 'sweet-less', label: '🍯 Ít ngọt', tone: 'emerald' })
  } else if (c.sweetness_preference === 'sweet') {
    chips.push({ key: 'sweet-high', label: '🍬 Vị ngọt béo', tone: 'amber' })
  }

  return chips
})

function chipClass(tone) {
  if (tone === 'rose') return 'bg-rose-50 text-rose-700 border-rose-200'
  if (tone === 'emerald') return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  if (tone === 'sky') return 'bg-sky-50 text-sky-700 border-sky-200'
  if (tone === 'indigo') return 'bg-indigo-50 text-indigo-700 border-indigo-200'
  return 'bg-amber-50 text-amber-800 border-amber-200'
}

function formatSuggestedOptionLabel(options) {
  if (!options) return 'Thêm nhanh đúng gu'
  const sugar = `${options.sugar_level ?? '50'}% đường`
  const tempOrIce =
    options.serving_temperature === 'hot' ? 'Dùng nóng' : getIceLabel(options.ice_level ?? 'normal_ice')
  return `${sugar} · ${tempOrIce}`
}

async function submitQuery() {
  if (!auth.isAuthenticated) {
    emit('require-auth')
    return
  }
  await recStore.askBarista(baristaQuery.value)
}

async function runQuickPrompt(promptText) {
  if (!auth.isAuthenticated) {
    emit('require-auth')
    return
  }
  baristaQuery.value = promptText
  await recStore.askBarista(promptText)
}

function openCardDetail(item, index) {
  const rank = item.rank ?? index + 1
  const logId = baristaMeta.value?.recommendation_log_id ?? null
  recStore.trackEvent(item.drink?.id, 'click', rank, logId)
  emit('open-detail', { item, rank, logId })
}

function addSuggestedToCart(item, index) {
  const rank = item.rank ?? index + 1
  const logId = baristaMeta.value?.recommendation_log_id ?? null
  cart.addItem(item.drink, item.suggested_options ?? {})
  recStore.trackEvent(item.drink?.id, 'add_to_cart', rank, logId)

  addedDrinkId.value = item.drink?.id ?? null
  if (addedFeedbackTimer !== null) {
    window.clearTimeout(addedFeedbackTimer)
  }
  addedFeedbackTimer = window.setTimeout(() => {
    addedDrinkId.value = null
  }, 1400)
}

onBeforeUnmount(() => {
  if (addedFeedbackTimer !== null) {
    window.clearTimeout(addedFeedbackTimer)
  }
})
</script>

<template>
  <div class="mt-4">
    <!-- Guest View -->
    <div
      v-if="!auth.isAuthenticated"
      class="rounded-2xl border border-primary/20 bg-card/90 p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4 shadow-2xs"
    >
      <div class="space-y-2 max-w-2xl">
        <div class="inline-flex items-center gap-1.5 text-xs font-bold text-primary">
          <Lock :size="14" />
          <span>Tính năng dành cho thành viên đã đăng nhập</span>
        </div>
        <p class="text-sm font-semibold text-foreground">
          Nhắn trực tiếp tâm trạng, ngân sách hoặc dị ứng của bạn — AI Barista sẽ lọc đúng trên menu thật và gợi ý mức đường/đá chuẩn gu.
        </p>
        <div class="flex flex-wrap gap-1.5 pt-1">
          <button
            v-for="prompt in QUICK_PROMPTS"
            :key="prompt"
            type="button"
            class="px-2.5 py-1 rounded-full bg-secondary/80 border border-border text-[11px] font-medium text-muted-foreground hover:text-primary hover:border-primary/40 transition-colors cursor-pointer"
            @click="emit('require-auth')"
          >
            “{{ prompt }}”
          </button>
        </div>
      </div>

      <button
        type="button"
        class="h-11 px-5 rounded-xl bg-gradient-to-r from-primary to-primary-hover text-sm font-bold text-primary-foreground hover:shadow-md hover:shadow-primary/20 transition-all inline-flex items-center justify-center gap-2 shrink-0 cursor-pointer"
        @click="emit('require-auth')"
      >
        <LogIn :size="16" />
        <span>Đăng nhập để hỏi AI Barista</span>
      </button>
    </div>

    <!-- Authenticated View -->
    <div v-else>
      <form class="flex flex-col sm:flex-row gap-2.5" @submit.prevent="submitQuery">
        <div class="relative flex-1 min-w-0">
          <MessageSquare
            :size="16"
            class="absolute left-3.5 top-1/2 -translate-y-1/2 text-primary/70 pointer-events-none"
          />
          <input
            v-model="baristaQuery"
            type="text"
            maxlength="250"
            placeholder="Ví dụ: Trời nóng quá, cần tỉnh táo học bài, không sữa bò, dưới 50k..."
            class="w-full h-11 pl-10 pr-20 rounded-xl border border-border bg-card text-sm text-foreground placeholder:text-muted-foreground/70 outline-hidden focus:border-primary focus:ring-2 focus:ring-primary/20 shadow-2xs transition-all"
            aria-label="Nhập yêu cầu cho AI Barista"
          />
          <div class="absolute right-3 top-1/2 -translate-y-1/2 flex items-center gap-1.5">
            <span class="text-[10px] font-semibold text-muted-foreground tabular-nums">
              {{ charCount }}/250
            </span>
            <button
              v-if="baristaQuery"
              type="button"
              class="text-muted-foreground hover:text-foreground p-0.5 cursor-pointer"
              aria-label="Xóa nội dung"
              @click="baristaQuery = ''"
            >
              <X :size="14" />
            </button>
          </div>
        </div>

        <button
          type="submit"
          class="h-11 px-5 rounded-xl bg-gradient-to-r from-primary to-primary-hover text-sm font-bold text-primary-foreground hover:shadow-md hover:shadow-primary/20 transition-all inline-flex items-center justify-center gap-2 disabled:opacity-60 shrink-0 cursor-pointer"
          :disabled="!canSubmit"
        >
          <LoaderCircle v-if="isBaristaLoading" :size="16" class="animate-spin" />
          <Send v-else :size="15" />
          <span>
            {{
              cooldownSeconds > 0
                ? `Thử lại sau ${cooldownSeconds}s`
                : isBaristaLoading
                  ? 'Barista đang tìm…'
                  : 'Hỏi AI Barista'
            }}
          </span>
        </button>
      </form>

      <!-- Quick Prompt Chips -->
      <div class="mt-2.5 flex flex-wrap items-center gap-1.5">
        <span class="text-[11px] font-semibold text-muted-foreground mr-1">Gợi ý nhanh:</span>
        <button
          v-for="prompt in QUICK_PROMPTS"
          :key="prompt"
          type="button"
          class="px-3 py-1 rounded-full bg-card border border-border/80 text-[11px] font-medium text-foreground hover:border-primary/50 hover:text-primary hover:bg-secondary/60 transition-colors disabled:opacity-50 cursor-pointer"
          :disabled="isBaristaLoading || cooldownSeconds > 0"
          @click="runQuickPrompt(prompt)"
        >
          {{ prompt }}
        </button>
      </div>

      <!-- Loading Skeletons -->
      <div
        v-if="isBaristaLoading"
        class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-3.5 mt-4"
      >
        <div
          v-for="index in 5"
          :key="index"
          class="h-48 rounded-2xl bg-card animate-pulse border border-border"
        />
      </div>

      <!-- Error State -->
      <div
        v-else-if="baristaError"
        class="mt-4 rounded-2xl bg-card border border-destructive/20 p-4 flex items-center justify-between gap-3 shadow-2xs"
      >
        <p class="text-xs text-destructive font-medium">{{ baristaError }}</p>
        <button
          v-if="cooldownSeconds === 0 && canSubmit"
          type="button"
          class="text-xs font-bold text-primary hover:underline shrink-0 cursor-pointer"
          @click="submitQuery"
        >
          Thử lại
        </button>
      </div>

      <!-- Barista Result Area -->
      <template v-else-if="hasAskedBarista && baristaMeta">
        <div class="mt-4 rounded-2xl border border-primary/20 bg-card p-4 sm:p-5 shadow-2xs">
          <div class="flex items-center gap-2 flex-wrap mb-2">
            <span
              class="inline-flex items-center gap-1 text-[10px] font-bold rounded-full px-2.5 py-0.5 border"
              :class="
                baristaMeta.is_drink_related === false
                  ? 'bg-amber-50 border-amber-200 text-amber-800'
                  : baristaMeta.fallback
                    ? 'bg-secondary border-accent text-primary'
                    : 'bg-primary/10 border-primary/25 text-primary'
              "
            >
              <Sparkles :size="11" />
              {{
                baristaMeta.is_drink_related === false
                  ? 'Ngoài phạm vi tư vấn'
                  : baristaMeta.fallback
                    ? 'AI Barista (Dự phòng)'
                    : 'AI Barista RAG'
              }}
            </span>
            <span
              v-if="baristaMeta.filter_summary?.removed_by_allergy > 0"
              class="inline-flex items-center gap-1 text-[10px] font-semibold rounded-full bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-emerald-700"
            >
              <ShieldCheck :size="12" />
              Đã loại trừ {{ baristaMeta.filter_summary.removed_by_allergy }} món không phù hợp dị ứng
            </span>
            <span
              v-if="isAdmin && baristaMeta.strategy"
              class="inline-flex items-center gap-1 text-[10px] font-mono font-semibold rounded-full bg-muted border border-border px-2.5 py-0.5 text-muted-foreground"
            >
              {{ baristaMeta.strategy }}<template v-if="baristaMeta.latency_ms !== null && baristaMeta.latency_ms !== undefined"> · {{ baristaMeta.latency_ms }}ms</template><template v-if="baristaMeta.estimated_cost_usd !== null && baristaMeta.estimated_cost_usd !== undefined"> · ${{ Number(baristaMeta.estimated_cost_usd).toFixed(5) }}</template>
            </span>
            <span class="text-xs text-muted-foreground font-semibold">Phản hồi từ AI Barista</span>
          </div>

          <p class="text-xs sm:text-sm leading-relaxed text-foreground">
            {{ baristaMeta.barista_message }}
          </p>

          <!-- Extracted Constraints Bar -->
          <div v-if="constraintChips.length > 0" class="mt-3 pt-3 border-t border-border/60 flex flex-wrap items-center gap-1.5">
            <span class="text-[11px] font-bold text-muted-foreground mr-1">AI đã hiểu:</span>
            <span
              v-for="chip in constraintChips"
              :key="chip.key"
              class="inline-flex items-center px-2.5 py-0.5 rounded-full border text-[11px] font-semibold"
              :class="chipClass(chip.tone)"
            >
              {{ chip.label }}
            </span>
          </div>

          <p
            v-if="baristaMeta.filter_summary?.temperature_relaxed && baristaRecommendations.length > 0"
            class="mt-2.5 text-[11px] text-amber-800 bg-amber-50/80 border border-amber-200/80 rounded-xl px-3 py-2 flex items-center gap-1.5"
          >
            <AlertTriangle :size="13" class="shrink-0 text-amber-600" />
            <span>
              Menu hiện chưa có món đúng nhiệt độ bạn tìm mà vẫn thỏa toàn bộ điều kiện kiêng/ngân sách, nên quán hiển thị các lựa chọn an toàn gần nhất (khuyến nghị chọn <strong>Không đá</strong> nếu muốn uống đỡ lạnh).
            </span>
          </p>
        </div>

        <!-- Out of scope or 0 matching drinks -->
        <div
          v-if="baristaMeta.is_drink_related === false"
          class="mt-3 rounded-2xl border border-amber-300/60 bg-amber-50/70 px-4 py-3 text-xs text-amber-900 flex items-center gap-2"
        >
          <AlertTriangle :size="15" class="shrink-0 text-amber-600" />
          <span>Hãy bấm một gợi ý nhanh bên trên hoặc mô tả vị, thời tiết, mức giá bạn muốn nhé.</span>
        </div>

        <div
          v-else-if="baristaRecommendations.length === 0"
          class="mt-3 rounded-2xl border border-amber-300/60 bg-amber-50/70 px-4 py-3 text-xs text-amber-900 space-y-1"
        >
          <p class="font-bold">Không còn món nào thỏa đồng thời mọi điều kiện lọc cứng:</p>
          <p v-if="baristaMeta.filter_summary">
            Đã lọc từ {{ baristaMeta.filter_summary.total_available }} món:
            loại {{ baristaMeta.filter_summary.removed_by_allergy }} món dị ứng/kiêng,
            {{ baristaMeta.filter_summary.removed_by_price }} món vượt giá,
            {{ baristaMeta.filter_summary.removed_by_calories }} món vượt calo.
          </p>
        </div>

        <!-- Grounded Recommendations Grid -->
        <div
          v-else
          class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-3.5 mt-4"
        >
          <article
            v-for="(item, itemIndex) in baristaRecommendations"
            :key="item.drink.id"
            class="bg-card rounded-2xl border border-border/80 p-3.5 flex flex-col gap-3 min-w-0 transition-all duration-200 hover:-translate-y-1.5 hover:shadow-lg hover:border-primary/50 relative group cursor-pointer focus-visible:outline-2 focus-visible:outline-primary"
            tabindex="0"
            role="button"
            :aria-label="`Xem chi tiết gợi ý AI Barista cho món ${item.drink.name}`"
            @click="openCardDetail(item, itemIndex)"
            @keydown.enter="openCardDetail(item, itemIndex)"
          >
            <div class="absolute top-2.5 left-2.5 z-10">
              <span
                class="w-6 h-6 rounded-lg text-white font-heading font-extrabold text-[11px] flex items-center justify-center shadow-xs"
                :class="[
                  itemIndex === 0
                    ? 'bg-amber-500'
                    : itemIndex === 1
                      ? 'bg-stone-500'
                      : itemIndex === 2
                        ? 'bg-amber-700'
                        : 'bg-primary/80',
                ]"
              >
                #{{ itemIndex + 1 }}
              </span>
            </div>

            <div class="flex items-center gap-3 pt-5">
              <div class="w-16 h-16 rounded-xl bg-secondary overflow-hidden shrink-0 flex items-center justify-center p-1">
                <img
                  v-if="item.drink.image_url"
                  :src="item.drink.image_url"
                  :alt="item.drink.name"
                  class="w-full h-full object-contain group-hover:scale-105 transition-transform"
                  loading="lazy"
                  decoding="async"
                />
                <span v-else class="text-2xl" aria-hidden="true">
                  {{ getCategoryEmoji(item.drink.category) }}
                </span>
              </div>
              <div class="min-w-0 flex-1">
                <p class="text-xs font-bold text-foreground truncate group-hover:text-primary transition-colors">
                  {{ item.drink.name }}
                </p>
                <div class="flex items-center gap-1.5 mt-0.5">
                  <span class="text-xs font-heading font-extrabold text-primary">
                    {{ Number(item.drink.price).toLocaleString('vi-VN') }}đ
                  </span>
                  <span v-if="item.drink.calories" class="text-[10px] text-muted-foreground">
                    · {{ item.drink.calories }} kcal
                  </span>
                </div>
              </div>
            </div>

            <p class="text-xs text-muted-foreground leading-relaxed flex-1 line-clamp-4">
              {{ item.explanation }}
            </p>

            <div
              v-if="item.score_breakdown"
              class="flex items-center justify-between gap-2 text-[11px] font-semibold text-primary/85 pt-1 border-t border-border/50"
            >
              <span class="inline-flex items-center gap-1">
                <BarChart3 :size="12" />
                Phù hợp {{ Math.round((Number(item.score) || 0) * 100) }}%
              </span>
              <span class="text-[10px] text-muted-foreground group-hover:text-primary transition-colors">
                Tùy chỉnh →
              </span>
            </div>

            <button
              type="button"
              class="w-full min-h-9 px-2.5 py-1.5 rounded-xl text-[11px] font-bold flex items-center justify-center gap-1.5 active:scale-95 transition-all duration-200 shadow-2xs cursor-pointer"
              :class="
                addedDrinkId === item.drink.id
                  ? 'bg-emerald-600 text-white'
                  : 'bg-secondary text-secondary-foreground hover:bg-primary hover:text-primary-foreground'
              "
              @click.stop="addSuggestedToCart(item, itemIndex)"
            >
              <Check v-if="addedDrinkId === item.drink.id" :size="13" />
              <Plus v-else :size="13" />
              <span class="truncate">
                {{
                  addedDrinkId === item.drink.id
                    ? 'Đã thêm vào giỏ'
                    : `Thêm (${formatSuggestedOptionLabel(item.suggested_options)})`
                }}
              </span>
            </button>
          </article>
        </div>
      </template>
    </div>
  </div>
</template>
