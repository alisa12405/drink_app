<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import {
  X,
  Plus,
  Minus,
  Sparkles,
  Flame,
  ShieldAlert,
  ShoppingBag,
  BarChart3,
  Check,
} from 'lucide-vue-next'
import { drinksApi } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { usePreferenceStore } from '@/stores/preference'
import { useRecommendationStore } from '@/stores/recommendation'
import { useToppingStore } from '@/stores/topping'
import { getToppingAllergyConflicts } from '@/utils/allergyMatcher'
import {
  SUGAR_OPTIONS,
  ICE_OPTIONS,
  SERVING_TEMPERATURE_OPTIONS,
  MAX_TOPPINGS_PER_ITEM,
  getAllergenLabel,
  getCategoryEmoji,
  getDrinkSizeOptions,
  getIceLabel,
  resolveDefaultDrinkOptions,
} from '@/constants/drinkOptions'

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  drink: {
    type: Object,
    default: null,
  },
  recommendation: {
    type: Object,
    default: null,
  },
  allergyConflicts: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['close', 'add'])

const auth = useAuthStore()
const preferenceStore = usePreferenceStore()
const recStore = useRecommendationStore()
const toppingStore = useToppingStore()

const selectedSize = ref('S')
const selectedToppingIds = ref([])
const selectedSugar = ref('100')
const selectedTemperature = ref('cold')
const selectedIce = ref('normal_ice')
const syncSummary = ref('')
const note = ref('')
const quantity = ref(1)
const modalRef = ref(null)
const relatedDrinks = ref([])
const relatedSource = ref('')
const isLoadingRelated = ref(false)
const recentlyAddedId = ref(null)
let relatedRequestSeq = 0
let recentAddedTimer = null
let previousOverflow = ''

const sizeOptions = computed(() => getDrinkSizeOptions(props.drink))

const selectedSizeOption = computed(() =>
  sizeOptions.value.find((opt) => opt.value === selectedSize.value) ?? sizeOptions.value[0],
)

const selectedToppings = computed(() =>
  toppingStore.toppings.filter((topping) => selectedToppingIds.value.includes(topping.id)),
)

function toggleTopping(toppingId) {
  if (selectedToppingIds.value.includes(toppingId)) {
    selectedToppingIds.value = selectedToppingIds.value.filter((id) => id !== toppingId)
    return
  }
  if (selectedToppingIds.value.length >= MAX_TOPPINGS_PER_ITEM) {
    return
  }
  selectedToppingIds.value = [...selectedToppingIds.value, toppingId]
}

function toppingConflicts(topping) {
  if (!auth.isAuthenticated || !preferenceStore.preference) return []
  return getToppingAllergyConflicts(topping, preferenceStore.preference)
}

function applySmartDefaults(drink) {
  const defaults = resolveDefaultDrinkOptions(
    drink,
    preferenceStore.preference,
    recStore.context?.temperature,
  )

  const suggested = props.recommendation?.suggested_options
  if (suggested && typeof suggested === 'object') {
    let servingTemp = suggested.serving_temperature || defaults.serving_temperature
    if (drink?.temperature_type === 'hot') servingTemp = 'hot'
    if (drink?.temperature_type === 'cold') servingTemp = 'cold'

    const sugarLevel = String(suggested.sugar_level || defaults.sugar_level)
    const iceLevel = servingTemp === 'hot' ? 'no_ice' : suggested.ice_level || defaults.ice_level

    selectedSugar.value = sugarLevel
    selectedTemperature.value = servingTemp
    selectedIce.value = iceLevel

    const tempLabel = servingTemp === 'hot' ? 'Dùng nóng' : getIceLabel(iceLevel)
    syncSummary.value = `Tự động chọn theo gợi ý AI Barista (${sugarLevel}% đường · ${tempLabel})`
    return
  }

  selectedSugar.value = defaults.sugar_level
  selectedTemperature.value = defaults.serving_temperature
  selectedIce.value = defaults.ice_level

  const parts = []
  if (defaults.syncedFromPreference) {
    parts.push(`${defaults.sugar_level}% đường`)
  }
  if (defaults.syncedHotFromWeather) {
    const tempVal = Number(recStore.context?.temperature)
    parts.push(`trời lạnh ${Number.isFinite(tempVal) ? `${tempVal.toFixed(1)}°C ` : ''}→ Dùng nóng`)
  }
  syncSummary.value = parts.length > 0 ? `Tự động chọn theo hồ sơ (${parts.join(' · ')})` : ''
}

function selectServingTemperature(temp) {
  selectedTemperature.value = temp
  if (temp === 'hot') {
    selectedIce.value = 'no_ice'
  } else {
    selectedIce.value = preferenceStore.preference?.ice_level_default || 'normal_ice'
  }
}

async function loadRelatedDrinks(drinkId) {
  if (!drinkId) {
    relatedDrinks.value = []
    relatedSource.value = ''
    return
  }

  const seq = ++relatedRequestSeq
  isLoadingRelated.value = true
  try {
    const { data } = await drinksApi.related(drinkId)
    if (seq !== relatedRequestSeq) return
    relatedDrinks.value = data.data ?? []
    relatedSource.value = data.meta?.source ?? ''
  } catch {
    if (seq === relatedRequestSeq) {
      relatedDrinks.value = []
      relatedSource.value = ''
    }
  } finally {
    if (seq === relatedRequestSeq) {
      isLoadingRelated.value = false
    }
  }
}

watch(
  [() => props.isOpen, () => props.drink?.id],
  async ([open, drinkId]) => {
    if (open) {
      previousOverflow = document.body.style.overflow
      document.body.style.overflow = 'hidden'
      note.value = ''
      quantity.value = 1
      const availableSizes = getDrinkSizeOptions(props.drink)
      selectedSize.value =
        availableSizes.find((opt) => opt.value === 'S')?.value ?? availableSizes[0]?.value ?? 'S'
      selectedToppingIds.value = []
      applySmartDefaults(props.drink)
      void toppingStore.load()
      if (auth.isAuthenticated && !preferenceStore.isLoaded) {
        void preferenceStore.load().then(() => {
          if (props.isOpen && props.drink?.id === drinkId) {
            applySmartDefaults(props.drink)
          }
        })
      }
      void loadRelatedDrinks(drinkId)
      await nextTick()
      modalRef.value?.focus()
    } else {
      document.body.style.overflow = previousOverflow
      relatedDrinks.value = []
      relatedSource.value = ''
    }
  },
)

onBeforeUnmount(() => {
  if (recentAddedTimer !== null) {
    window.clearTimeout(recentAddedTimer)
  }
  if (props.isOpen) {
    document.body.style.overflow = previousOverflow
  }
})

const scoreBreakdownItems = computed(() => {
  const bd = props.recommendation?.score_breakdown
  if (!bd || typeof bd !== 'object') return []

  return [
    { key: 'semantic', label: 'Khớp khẩu vị & ngữ nghĩa', percent: Math.round((Number(bd.semantic) || 0) * 100) },
    { key: 'collaborative', label: 'Cộng đồng hay chọn cùng', percent: Math.round((Number(bd.collaborative) || 0) * 100) },
    { key: 'context_popularity', label: 'Hợp thời tiết & khung giờ', percent: Math.round((Number(bd.context_popularity) || 0) * 100) },
    { key: 'rating', label: 'Đánh giá & chất lượng món', percent: Math.round((Number(bd.rating) || 0) * 100) },
  ]
})

const penaltyPercent = computed(() => {
  const penalty = Number(props.recommendation?.score_breakdown?.penalty ?? 0)
  return penalty > 0 ? Math.round(penalty * 100) : 0
})

function quickAddRelated(relatedDrink) {
  const defaults = resolveDefaultDrinkOptions(
    relatedDrink,
    preferenceStore.preference,
    recStore.context?.temperature,
  )
  emit('add', {
    drink: relatedDrink,
    options: {
      serving_temperature: defaults.serving_temperature,
      sugar_level: defaults.sugar_level,
      ice_level: defaults.ice_level,
      note: '',
      quantity: 1,
    },
  })
  recentlyAddedId.value = relatedDrink.id
  if (recentAddedTimer !== null) {
    window.clearTimeout(recentAddedTimer)
  }
  recentAddedTimer = window.setTimeout(() => {
    recentlyAddedId.value = null
  }, 1400)
}

function onKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}

function increaseQty() {
  quantity.value = Math.min(20, quantity.value + 1)
}

function decreaseQty() {
  quantity.value = Math.max(1, quantity.value - 1)
}

const unitPrice = computed(() => {
  if (!props.drink) return 0
  const base = Number(props.drink.price) || 0
  const sizeSurcharge = Number(selectedSizeOption.value?.surcharge) || 0
  const toppingsSum = selectedToppings.value.reduce((sum, item) => sum + (Number(item.price) || 0), 0)
  return base + sizeSurcharge + toppingsSum
})

const totalPrice = computed(() => unitPrice.value * quantity.value)

const temperatureLabel = computed(() => {
  if (!props.drink?.temperature_type) return null
  const map = {
    hot: 'Món nóng',
    cold: 'Món đá',
    both: 'Nóng & Đá',
  }
  return map[props.drink.temperature_type] || null
})

const isBestSeller = computed(() => {
  return Array.isArray(props.drink?.tags) && props.drink.tags.includes('best_seller')
})

function onAddToCart() {
  if (!props.drink) return
  emit('add', {
    drink: props.drink,
    options: {
      size: selectedSize.value,
      toppings: selectedToppings.value,
      serving_temperature: selectedTemperature.value,
      sugar_level: selectedSugar.value,
      ice_level: selectedTemperature.value === 'hot' ? 'no_ice' : selectedIce.value,
      note: note.value.trim(),
      quantity: quantity.value,
    },
  })
  emit('close')
}
</script>

<template>
  <Teleport to="body">
    <Transition name="modal-bounce">
      <div
        v-if="isOpen && drink"
        class="fixed inset-0 z-[90] overflow-y-auto p-4 sm:p-6 flex items-center justify-center"
        role="dialog"
        aria-modal="true"
        aria-labelledby="drink-detail-title"
        @keydown="onKeydown"
      >
        <!-- Backdrop -->
        <div
          class="modal-backdrop fixed inset-0 bg-black/55 backdrop-blur-xs transition-opacity duration-300"
          aria-hidden="true"
          @click="$emit('close')"
        />

        <!-- Modal Dialog Card -->
        <div
          ref="modalRef"
          tabindex="-1"
          class="modal-card relative w-full max-w-lg bg-card rounded-3xl shadow-2xl border border-border overflow-hidden outline-hidden my-auto z-10 flex flex-col max-h-[92vh]"
        >
          <!-- Sticky Close Button -->
          <button
            type="button"
            class="absolute top-4 right-4 z-20 w-9 h-9 rounded-full bg-card/85 backdrop-blur-md border border-border text-foreground hover:bg-secondary flex items-center justify-center transition-all duration-200 shadow-sm cursor-pointer hover:scale-105 active:scale-90"
            aria-label="Đóng"
            @click="$emit('close')"
          >
            <X :size="18" />
          </button>

          <!-- Scrollable Content Area -->
          <div class="overflow-y-auto flex-1 p-5 sm:p-6">
            <!-- Header: Image Banner -->
            <div class="relative h-56 sm:h-64 rounded-2xl bg-gradient-to-b from-secondary/70 to-secondary flex items-center justify-center overflow-hidden p-4 mb-5 border border-border/60">
              <img
                v-if="drink.image_url"
                :src="drink.image_url"
                :alt="drink.name"
                class="w-full h-full object-contain drop-shadow-md"
              />
              <div v-else class="w-24 h-24 rounded-3xl bg-card flex items-center justify-center shadow-inner">
                <span class="text-6xl">{{ getCategoryEmoji(drink.category) }}</span>
              </div>

              <!-- Top Left Badges -->
              <div class="absolute top-3 left-3 flex flex-wrap gap-1.5 items-center">
                <span
                  v-if="recommendation?.rank"
                  class="inline-flex items-center gap-1 bg-amber-500 text-white text-xs font-heading font-extrabold px-3 py-1 rounded-full shadow-md"
                >
                  <Sparkles :size="13" />
                  Top #{{ recommendation.rank }} Gợi ý
                </span>
                <span
                  v-if="isBestSeller"
                  class="inline-flex items-center gap-1 bg-gradient-to-r from-amber-600 to-primary text-white text-xs font-bold px-2.5 py-1 rounded-full shadow-sm"
                >
                  <Flame :size="13" class="fill-white" />
                  Bán chạy
                </span>
              </div>

              <!-- Top Right Temperature Badge -->
              <div v-if="temperatureLabel" class="absolute bottom-3 right-3">
                <span class="text-xs font-semibold px-2.5 py-1 rounded-full bg-card/90 backdrop-blur-xs border border-border text-foreground shadow-2xs">
                  {{ temperatureLabel }}
                </span>
              </div>
            </div>

            <!-- AI Recommendation Highlight Box (If opened from AI recommendation) -->
            <div
              v-if="recommendation?.explanation"
              class="mb-5 rounded-2xl bg-gradient-to-r from-amber-500/10 via-primary/10 to-amber-500/15 border border-amber-400/40 p-4 shadow-2xs"
            >
              <div class="flex items-center gap-2 mb-1.5">
                <div class="w-6 h-6 rounded-lg bg-primary text-white flex items-center justify-center shrink-0">
                  <Sparkles :size="13" />
                </div>
                <span class="text-xs font-bold text-primary uppercase tracking-wider">
                  Lý do AI gợi ý món này cho bạn
                </span>
              </div>
              <p class="text-sm text-foreground font-medium leading-relaxed pl-8">
                {{ recommendation.explanation }}
              </p>

              <!-- Hybrid Multi-Signal Score Breakdown (Visible to Customer & Admin) -->
              <div
                v-if="scoreBreakdownItems.length > 0"
                class="mt-3.5 pt-3 border-t border-amber-400/30 pl-0 sm:pl-8"
              >
                <div class="flex items-center justify-between gap-2 mb-2">
                  <span class="inline-flex items-center gap-1.5 text-[11px] font-bold text-foreground">
                    <BarChart3 :size="13" class="text-primary" />
                    Vì sao gợi ý món này?
                  </span>
                  <span class="text-[11px] font-extrabold text-primary">
                    Tổng hợp {{ Math.round((Number(recommendation.score) || 0) * 100) }}%
                  </span>
                </div>
                <div class="space-y-1.5">
                  <div v-for="signal in scoreBreakdownItems" :key="signal.key" class="flex items-center gap-2.5">
                    <span class="text-[11px] text-muted-foreground w-40 shrink-0">{{ signal.label }}</span>
                    <div class="flex-1 h-1.5 rounded-full bg-amber-950/10 overflow-hidden">
                      <div
                        class="h-full rounded-full bg-gradient-to-r from-amber-500 to-primary transition-all duration-300"
                        :style="{ width: `${Math.min(100, Math.max(0, signal.percent))}%` }"
                      />
                    </div>
                    <span class="text-[11px] font-bold text-foreground w-9 text-right shrink-0">
                      {{ signal.percent }}%
                    </span>
                  </div>
                </div>
                <p v-if="penaltyPercent > 0" class="text-[10px] text-amber-800 mt-1.5">
                  * Đã điều chỉnh giảm {{ penaltyPercent }}% điểm do lịch sử đặt gần đây hoặc đánh giá thấp.
                </p>
              </div>
            </div>

            <!-- Title & Basic Info -->
            <div class="flex items-start justify-between gap-4 mb-2">
              <div>
                <span class="text-xs font-bold uppercase tracking-wider text-primary">
                  {{ drink.category }}
                </span>
                <h2 id="drink-detail-title" class="font-heading font-extrabold text-xl sm:text-2xl text-foreground mt-0.5 leading-snug">
                  {{ drink.name }}
                </h2>
              </div>
              <div class="text-right shrink-0">
                <span class="font-heading font-extrabold text-2xl text-primary block leading-none">
                  {{ Number(drink.price).toLocaleString('vi-VN') }}đ
                </span>
                <span v-if="drink.calories" class="text-xs text-muted-foreground mt-1 block">
                  {{ drink.calories }} kcal
                </span>
              </div>
            </div>

            <!-- Personal Allergy Conflict Warning -->
            <div
              v-if="allergyConflicts.length > 0"
              class="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-3.5 flex items-start gap-2.5"
              role="alert"
            >
              <ShieldAlert :size="18" class="text-rose-600 shrink-0 mt-0.5" />
              <div class="text-xs text-rose-800 leading-relaxed">
                <p class="font-bold">Lưu ý dị ứng theo hồ sơ của bạn</p>
                <p class="mt-0.5">
                  Món này có thành phần trùng với mục cần tránh: <strong>{{ allergyConflicts.join(', ') }}</strong>.
                </p>
              </div>
            </div>

            <!-- Full Description (Unclipped) -->
            <p class="text-sm text-muted-foreground leading-relaxed mt-2 pb-4 border-b border-border/80">
              {{ drink.description || 'Thức uống tươi ngon, được pha chế tỉ mỉ từ những nguyên liệu chọn lọc mang đến trải nghiệm hương vị trọn vẹn nhất.' }}
            </p>

            <!-- General Allergen Tags -->
            <div v-if="drink.allergens?.length" class="mt-3 flex flex-wrap items-center gap-1.5">
              <span class="text-[11px] font-semibold text-muted-foreground mr-1">Thành phần lưu ý:</span>
              <span
                v-for="allergen in drink.allergens"
                :key="allergen"
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-amber-50 text-amber-800 border border-amber-200/80"
              >
                {{ getAllergenLabel(allergen, { short: true }) }}
              </span>
            </div>

            <!-- Customization Options -->
            <div class="mt-5 space-y-4">
              <p
                v-if="syncSummary"
                class="inline-flex items-center gap-1.5 rounded-full bg-secondary px-3 py-1 text-[11px] font-semibold text-primary border border-primary/15"
              >
                <Sparkles :size="12" />
                {{ syncSummary }}
              </p>

              <!-- Size Selection -->
              <div>
                <div class="flex items-center justify-between gap-2 mb-2">
                  <label class="block text-xs font-bold uppercase tracking-wider text-foreground">
                    Kích cỡ (Size)
                  </label>
                  <span class="text-[11px] text-muted-foreground font-mono tabular-nums">
                    Giá gốc {{ Number(drink.price).toLocaleString('vi-VN') }}đ
                  </span>
                </div>
                <div
                  class="grid gap-2"
                  :class="sizeOptions.length === 1 ? 'grid-cols-1' : sizeOptions.length === 2 ? 'grid-cols-2' : 'grid-cols-3'"
                >
                  <button
                    v-for="opt in sizeOptions"
                    :key="opt.value"
                    type="button"
                    class="py-2.5 px-3 text-center rounded-xl text-xs font-semibold border transition-all duration-150 cursor-pointer flex flex-col items-center gap-0.5"
                    :class="
                      selectedSize === opt.value
                        ? 'bg-primary text-primary-foreground border-primary shadow-xs font-bold'
                        : 'bg-background text-muted-foreground hover:bg-secondary hover:text-primary border-border'
                    "
                    @click="selectedSize = opt.value"
                  >
                    <span>{{ opt.label }}</span>
                    <span
                      class="font-mono tabular-nums text-[11px]"
                      :class="selectedSize === opt.value ? 'text-primary-foreground/90' : 'text-muted-foreground'"
                    >
                      {{ opt.surcharge > 0 ? `+${opt.surcharge.toLocaleString('vi-VN')}đ` : 'Giá chuẩn' }}
                    </span>
                  </button>
                </div>
              </div>

              <!-- Sugar Level -->
              <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-foreground mb-2">
                  Lượng đường
                </label>
                <div class="grid grid-cols-3 sm:grid-cols-5 gap-2">
                  <button
                    v-for="opt in SUGAR_OPTIONS"
                    :key="opt.value"
                    type="button"
                    class="py-2 px-1 text-center rounded-xl text-xs font-semibold border transition-all duration-150 cursor-pointer"
                    :class="
                      selectedSugar === opt.value
                        ? 'bg-primary text-primary-foreground border-primary shadow-xs scale-102 font-bold'
                        : 'bg-background text-muted-foreground hover:bg-secondary hover:text-primary border-border'
                    "
                    @click="selectedSugar = opt.value"
                  >
                    {{ opt.value }}%
                  </button>
                </div>
              </div>

              <!-- Serving Temperature (Explicit Hot vs Cold) -->
              <div v-if="drink.temperature_type === 'both'">
                <label class="block text-xs font-bold uppercase tracking-wider text-foreground mb-2">
                  Nhiệt độ phục vụ
                </label>
                <div class="grid grid-cols-2 gap-2">
                  <button
                    v-for="opt in SERVING_TEMPERATURE_OPTIONS"
                    :key="opt.value"
                    type="button"
                    class="py-2.5 px-3 text-center rounded-xl text-xs font-semibold border transition-all duration-150 cursor-pointer flex items-center justify-center gap-1.5"
                    :class="
                      selectedTemperature === opt.value
                        ? 'bg-primary text-primary-foreground border-primary shadow-xs scale-102 font-bold'
                        : 'bg-background text-muted-foreground hover:bg-secondary hover:text-primary border-border'
                    "
                    @click="selectServingTemperature(opt.value)"
                  >
                    <span>{{ opt.icon }}</span>
                    <span>{{ opt.label }}</span>
                  </button>
                </div>
              </div>
              <div
                v-else-if="drink.temperature_type === 'hot'"
                class="rounded-xl bg-amber-50 border border-amber-200/80 px-3.5 py-2.5 text-xs font-semibold text-amber-900 flex items-center gap-2"
              >
                <span>🔥</span>
                <span>Món phục vụ nóng (không dùng đá)</span>
              </div>

              <!-- Ice Level (Only shown when serving cold) -->
              <div v-if="selectedTemperature === 'cold'">
                <label class="block text-xs font-bold uppercase tracking-wider text-foreground mb-2">
                  Lượng đá
                </label>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                  <button
                    v-for="opt in ICE_OPTIONS"
                    :key="opt.value"
                    type="button"
                    class="py-2 px-2 text-center rounded-xl text-xs font-semibold border transition-all duration-150 cursor-pointer"
                    :class="
                      selectedIce === opt.value
                        ? 'bg-primary text-primary-foreground border-primary shadow-xs scale-102 font-bold'
                        : 'bg-background text-muted-foreground hover:bg-secondary hover:text-primary border-border'
                    "
                    @click="selectedIce = opt.value"
                  >
                    {{ opt.label }}
                  </button>
                </div>
              </div>
              <p
                v-else-if="drink.temperature_type === 'both'"
                class="text-xs text-muted-foreground bg-muted/50 rounded-xl px-3.5 py-2 border border-border/60"
              >
                🔥 Đang chọn <strong>Dùng nóng</strong> — không thêm đá. Chọn &ldquo;Dùng lạnh / đá&rdquo; nếu bạn muốn tuỳ chỉnh lượng đá (kể cả Không đá).
              </p>

              <!-- Toppings Selection (Max 3) -->
              <div v-if="toppingStore.toppings.length > 0">
                <div class="flex items-center justify-between gap-2 mb-2">
                  <label class="block text-xs font-bold uppercase tracking-wider text-foreground">
                    Topping thêm (Tối đa {{ MAX_TOPPINGS_PER_ITEM }})
                  </label>
                  <span class="font-mono tabular-nums text-[11px] font-semibold text-primary">
                    {{ selectedToppingIds.length }}/{{ MAX_TOPPINGS_PER_ITEM }}
                  </span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                  <button
                    v-for="topping in toppingStore.toppings"
                    :key="topping.id"
                    type="button"
                    :disabled="!selectedToppingIds.includes(topping.id) && selectedToppingIds.length >= MAX_TOPPINGS_PER_ITEM"
                    class="flex items-center justify-between gap-2 rounded-xl border px-3 py-2 text-left text-xs transition-all cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed"
                    :class="
                      selectedToppingIds.includes(topping.id)
                        ? 'border-primary bg-secondary text-foreground font-semibold shadow-2xs'
                        : 'border-border bg-background text-muted-foreground hover:border-primary/40 hover:text-foreground'
                    "
                    @click="toggleTopping(topping.id)"
                  >
                    <span class="min-w-0 flex-1">
                      <span class="block truncate font-semibold text-foreground">{{ topping.name }}</span>
                      <span
                        v-if="toppingConflicts(topping).length > 0"
                        class="inline-flex items-center gap-1 mt-0.5 text-[10px] font-semibold text-rose-700"
                      >
                        <ShieldAlert :size="11" />
                        Chứa {{ toppingConflicts(topping).join(', ') }}
                      </span>
                    </span>
                    <span class="font-mono tabular-nums shrink-0 font-bold text-primary">
                      +{{ Number(topping.price).toLocaleString('vi-VN') }}đ
                    </span>
                  </button>
                </div>
              </div>

              <!-- Special Note -->
              <div>
                <label for="drink-special-note" class="block text-xs font-bold uppercase tracking-wider text-foreground mb-1.5">
                  Ghi chú cho quán (tuỳ chọn)
                </label>
                <input
                  id="drink-special-note"
                  v-model="note"
                  type="text"
                  placeholder="Ví dụ: Ít ngọt, dùng ống hút to, uống liền..."
                  class="w-full h-10 px-3.5 rounded-xl border border-border bg-background text-xs text-foreground placeholder:text-muted-foreground/60 outline-hidden focus:border-primary focus:ring-2 focus:ring-primary/20 transition-all"
                />
              </div>

              <!-- Related Drinks (Collaborative Filtering / Semantic Fallback) -->
              <div v-if="isLoadingRelated || relatedDrinks.length > 0" class="pt-4 border-t border-border/80">
                <div class="flex items-center justify-between gap-2 mb-2.5">
                  <h3 class="text-xs font-bold uppercase tracking-wider text-foreground">
                    Có thể bạn sẽ thích kèm
                  </h3>
                  <span
                    v-if="relatedSource === 'collaborative'"
                    class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-secondary text-primary"
                  >
                    Thường đặt cùng
                  </span>
                </div>

                <div v-if="isLoadingRelated" class="grid grid-cols-2 gap-2">
                  <div v-for="n in 2" :key="n" class="h-16 rounded-xl bg-muted/50 animate-pulse" />
                </div>

                <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                  <div
                    v-for="rel in relatedDrinks"
                    :key="rel.id"
                    class="flex items-center gap-2.5 rounded-xl border border-border/80 bg-background p-2.5"
                  >
                    <div class="w-10 h-10 rounded-lg bg-secondary overflow-hidden shrink-0 flex items-center justify-center">
                      <img
                        v-if="rel.image_url"
                        :src="rel.image_url"
                        :alt="rel.name"
                        class="w-full h-full object-contain p-0.5"
                        loading="lazy"
                      />
                      <span v-else class="text-lg">{{ getCategoryEmoji(rel.category) }}</span>
                    </div>
                    <div class="min-w-0 flex-1">
                      <p class="text-xs font-semibold text-foreground truncate">{{ rel.name }}</p>
                      <p class="text-[11px] font-bold text-primary">
                        {{ Number(rel.price).toLocaleString('vi-VN') }}đ
                      </p>
                    </div>
                    <button
                      type="button"
                      class="shrink-0 h-7 px-2.5 rounded-lg text-[11px] font-bold transition-colors cursor-pointer inline-flex items-center gap-1"
                      :class="
                        recentlyAddedId === rel.id
                          ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                          : 'bg-secondary text-primary hover:bg-primary hover:text-primary-foreground'
                      "
                      @click="quickAddRelated(rel)"
                    >
                      <Check v-if="recentlyAddedId === rel.id" :size="12" />
                      <Plus v-else :size="12" />
                      <span>{{ recentlyAddedId === rel.id ? 'Đã thêm' : 'Thêm' }}</span>
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Modal Footer: Quantity Stepper & Add to Cart Button -->
          <div class="p-4 sm:p-5 border-t border-border bg-muted/20 flex items-center justify-between gap-4 shrink-0">
            <!-- Quantity Stepper -->
            <div class="flex items-center rounded-xl border border-border bg-card p-1 shadow-2xs">
              <button
                type="button"
                class="w-8 h-8 rounded-lg text-muted-foreground hover:text-primary hover:bg-secondary flex items-center justify-center transition-colors disabled:opacity-40 cursor-pointer"
                :disabled="quantity <= 1"
                aria-label="Giảm số lượng"
                @click="decreaseQty"
              >
                <Minus :size="15" />
              </button>
              <span class="w-9 text-center font-bold text-sm text-foreground">
                {{ quantity }}
              </span>
              <button
                type="button"
                class="w-8 h-8 rounded-lg text-muted-foreground hover:text-primary hover:bg-secondary flex items-center justify-center transition-colors disabled:opacity-40 cursor-pointer"
                :disabled="quantity >= 20"
                aria-label="Tăng số lượng"
                @click="increaseQty"
              >
                <Plus :size="15" />
              </button>
            </div>

            <!-- Add to Cart CTA -->
            <button
              type="button"
              class="flex-1 h-11 px-5 rounded-xl bg-primary hover:bg-primary-hover active:scale-95 text-primary-foreground font-bold text-sm flex items-center justify-center gap-2 shadow-md shadow-primary/20 transition-all cursor-pointer"
              @click="onAddToCart"
            >
              <ShoppingBag :size="17" />
              <span>Thêm vào giỏ</span>
              <span class="ml-1 text-xs font-extrabold bg-black/15 px-2 py-0.5 rounded-lg">
                {{ totalPrice.toLocaleString('vi-VN') }}đ
              </span>
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.modal-bounce-enter-active,
.modal-bounce-leave-active {
  transition: opacity 0.24s cubic-bezier(0.16, 1, 0.3, 1);
}

.modal-bounce-enter-active .modal-card,
.modal-bounce-leave-active .modal-card {
  transition: transform 0.24s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.24s cubic-bezier(0.16, 1, 0.3, 1);
}

.modal-bounce-enter-from .modal-backdrop,
.modal-bounce-leave-to .modal-backdrop {
  opacity: 0;
}

.modal-bounce-enter-from .modal-card {
  opacity: 0;
  transform: scale(0.94) translateY(12px);
}

.modal-bounce-leave-to .modal-card {
  opacity: 0;
  transform: scale(0.96) translateY(8px);
}
</style>
