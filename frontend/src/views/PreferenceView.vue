<script setup>
import { computed, onMounted, ref } from 'vue'
import { AlertTriangle, Info, ShieldAlert, Sparkles, X } from 'lucide-vue-next'
import { preferencesApi } from '@/services/api'
import { usePreferenceStore } from '@/stores/preference'
import { useRecommendationStore } from '@/stores/recommendation'
import {
  ALLERGEN_OPTIONS,
  SUGAR_OPTIONS,
  ICE_OPTIONS,
  TASTE_TAG_PRESETS,
  SWEETNESS_TASTE_TAGS,
  MILK_TASTE_TAGS,
  SWEETNESS_SUGAR_RULES,
  getSugarLabel,
  getTasteTagLabel,
} from '@/constants/drinkOptions'
import AppNavbar from '@/components/layout/AppNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import FormField from '@/components/ui/FormField.vue'
import SectionHeader from '@/components/ui/SectionHeader.vue'
import RadioCard from '@/components/ui/RadioCard.vue'

const preferenceStore = usePreferenceStore()
const recommendationStore = useRecommendationStore()

const isLoading = ref(true)
const isSaving = ref(false)
const errorMessage = ref('')
const successMessage = ref('')
const syncNotice = ref('')

const selectedTags = ref([])
const avoidAllergens = ref([])
const customTagInput = ref('')
const sugarLevelDefault = ref('100')
const iceLevelDefault = ref('normal_ice')
const allergyNotes = ref('')
const profileText = ref('')

const customTags = computed(() =>
  selectedTags.value.filter((tag) => !TASTE_TAG_PRESETS.some((preset) => preset.value === tag)),
)

const activeSweetnessTags = computed(() =>
  selectedTags.value.filter((tag) => SWEETNESS_TASTE_TAGS.includes(tag)),
)

const activeSweetnessTag = computed(() =>
  activeSweetnessTags.value.length === 1 ? activeSweetnessTags.value[0] : null,
)

const activeSweetnessRule = computed(() =>
  activeSweetnessTag.value ? SWEETNESS_SUGAR_RULES[activeSweetnessTag.value] : null,
)

const preferenceConflict = computed(() => {
  if (activeSweetnessTags.value.length > 1) {
    return {
      type: 'sweetness_tags',
      message: 'Đang có nhiều sở thích độ ngọt trái ngược nhau (Ngọt, Ít ngọt, Không thêm đường).',
    }
  }

  const milkTags = selectedTags.value.filter((tag) => MILK_TASTE_TAGS.includes(tag))
  if (milkTags.length > 1) {
    return {
      type: 'milk_tags',
      message: 'Không thể chọn đồng thời "Không sữa" và "Béo sữa".',
    }
  }

  if (
    activeSweetnessTag.value &&
    activeSweetnessRule.value &&
    !activeSweetnessRule.value.allowed.includes(String(sugarLevelDefault.value))
  ) {
    return {
      type: 'sugar_mismatch',
      tag: activeSweetnessTag.value,
      recommendedSugar: activeSweetnessRule.value.recommended,
      message: `Sở thích "${getTasteTagLabel(activeSweetnessTag.value)}" không khớp với mức đường mặc định ${getSugarLabel(sugarLevelDefault.value)} (phù hợp: ${activeSweetnessRule.value.hint}).`,
    }
  }

  return null
})

function isSugarOptionMuted(optionValue) {
  if (!activeSweetnessRule.value) return false
  return !activeSweetnessRule.value.allowed.includes(optionValue)
}

function applyPreference(preference) {
  selectedTags.value = [...(preference.taste_tags ?? [])]
  avoidAllergens.value = [...(preference.avoid_allergens ?? [])]
  sugarLevelDefault.value = preference.sugar_level_default
  iceLevelDefault.value = preference.ice_level_default
  allergyNotes.value = preference.allergy_notes ?? ''
  profileText.value = preference.profile_text ?? ''
}

onMounted(async () => {
  try {
    const { data } = await preferencesApi.show()
    applyPreference(data.data)
    preferenceStore.setPreference(data.data)
  } catch {
    errorMessage.value = 'Không tải được hồ sơ sở thích.'
  } finally {
    isLoading.value = false
  }
})

function toggleAllergen(allergen) {
  if (avoidAllergens.value.includes(allergen)) {
    avoidAllergens.value = avoidAllergens.value.filter((item) => item !== allergen)
  } else {
    avoidAllergens.value = [...avoidAllergens.value, allergen]
  }
}

function addTagWithSync(tag) {
  syncNotice.value = ''
  let nextTags = [...selectedTags.value]
  const notes = []

  if (SWEETNESS_TASTE_TAGS.includes(tag)) {
    const removed = nextTags.filter((item) => SWEETNESS_TASTE_TAGS.includes(item) && item !== tag)
    if (removed.length > 0) {
      nextTags = nextTags.filter((item) => !removed.includes(item))
      notes.push(`đã bỏ "${removed.map(getTasteTagLabel).join(', ')}"`)
    }

    const rule = SWEETNESS_SUGAR_RULES[tag]
    if (rule && !rule.allowed.includes(String(sugarLevelDefault.value))) {
      sugarLevelDefault.value = rule.recommended
      notes.push(`điều chỉnh mức đường mặc định sang ${getSugarLabel(rule.recommended)}`)
    }
  }

  if (MILK_TASTE_TAGS.includes(tag)) {
    const removed = nextTags.filter((item) => MILK_TASTE_TAGS.includes(item) && item !== tag)
    if (removed.length > 0) {
      nextTags = nextTags.filter((item) => !removed.includes(item))
      notes.push(`đã bỏ "${removed.map(getTasteTagLabel).join(', ')}"`)
    }
  }

  if (!nextTags.includes(tag)) {
    nextTags.push(tag)
  }
  selectedTags.value = nextTags

  if (notes.length > 0) {
    syncNotice.value = `Đã tự động đồng bộ theo "${getTasteTagLabel(tag)}": ${notes.join(' và ')}.`
  }
}

function toggleTag(tag) {
  syncNotice.value = ''
  if (selectedTags.value.includes(tag)) {
    selectedTags.value = selectedTags.value.filter((t) => t !== tag)
  } else {
    addTagWithSync(tag)
  }
}

function selectSugarLevel(value) {
  syncNotice.value = ''
  sugarLevelDefault.value = value

  const conflictingTags = selectedTags.value.filter((tag) => {
    const rule = SWEETNESS_SUGAR_RULES[tag]
    return rule && !rule.allowed.includes(value)
  })

  if (conflictingTags.length > 0) {
    selectedTags.value = selectedTags.value.filter((tag) => !conflictingTags.includes(tag))
    syncNotice.value = `Đã tự động bỏ sở thích "${conflictingTags.map(getTasteTagLabel).join(', ')}" để khớp với mức đường ${getSugarLabel(value)}.`
  }
}

function resolveConflictBySugar() {
  if (!preferenceConflict.value) return
  if (preferenceConflict.value.type === 'sugar_mismatch') {
    sugarLevelDefault.value = preferenceConflict.value.recommendedSugar
    syncNotice.value = `Đã đồng bộ mức đường mặc định sang ${getSugarLabel(sugarLevelDefault.value)}.`
  } else if (preferenceConflict.value.type === 'sweetness_tags') {
    const kept = activeSweetnessTags.value[activeSweetnessTags.value.length - 1]
    selectedTags.value = selectedTags.value.filter((tag) => !SWEETNESS_TASTE_TAGS.includes(tag) || tag === kept)
    const rule = SWEETNESS_SUGAR_RULES[kept]
    if (rule && !rule.allowed.includes(String(sugarLevelDefault.value))) {
      sugarLevelDefault.value = rule.recommended
    }
    syncNotice.value = `Đã giữ lại "${getTasteTagLabel(kept)}" và đồng bộ mức đường phù hợp.`
  } else if (preferenceConflict.value.type === 'milk_tags') {
    const milkTags = selectedTags.value.filter((tag) => MILK_TASTE_TAGS.includes(tag))
    const kept = milkTags[milkTags.length - 1]
    selectedTags.value = selectedTags.value.filter((tag) => !MILK_TASTE_TAGS.includes(tag) || tag === kept)
    syncNotice.value = `Đã giữ lại sở thích "${getTasteTagLabel(kept)}".`
  }
}

function resolveConflictByRemovingTag() {
  if (preferenceConflict.value?.type !== 'sugar_mismatch') return
  const tag = preferenceConflict.value.tag
  selectedTags.value = selectedTags.value.filter((item) => item !== tag)
  syncNotice.value = `Đã bỏ thẻ "${getTasteTagLabel(tag)}" để giữ mức đường ${getSugarLabel(sugarLevelDefault.value)}.`
}

function removeTag(tag) {
  syncNotice.value = ''
  selectedTags.value = selectedTags.value.filter((t) => t !== tag)
}

function addCustomTag() {
  const tag = customTagInput.value.trim().toLowerCase().replace(/\s+/g, '_')
  if (tag && !selectedTags.value.includes(tag)) {
    addTagWithSync(tag)
  }
  customTagInput.value = ''
}

async function onSubmit() {
  errorMessage.value = ''
  successMessage.value = ''
  if (preferenceConflict.value) {
    errorMessage.value = preferenceConflict.value.message
    return
  }

  isSaving.value = true

  try {
    const { data } = await preferencesApi.update({
      taste_tags: selectedTags.value,
      avoid_allergens: avoidAllergens.value,
      sugar_level_default: sugarLevelDefault.value,
      ice_level_default: iceLevelDefault.value,
      allergy_notes: allergyNotes.value || null,
    })
    applyPreference(data.data)
    preferenceStore.setPreference(data.data)
    recommendationStore.reset()
    syncNotice.value = ''
    successMessage.value = 'Đã lưu sở thích của bạn.'
  } catch (error) {
    const validationErrors = error.response?.data?.errors
    const firstFieldError = validationErrors ? Object.values(validationErrors).flat()[0] : null
    errorMessage.value = firstFieldError || error.response?.data?.message || 'Lưu thất bại. Vui lòng thử lại.'
  } finally {
    isSaving.value = false
  }
}

</script>

<template>
  <div class="min-h-screen bg-background">
    <AppNavbar :cart-count="0" :show-cart="false" />

    <div class="max-w-[680px] mx-auto px-4 md:px-6 py-8 flex flex-col gap-5">
      <div>
        <h1 class="font-heading font-bold text-2xl text-foreground">Sở thích đồ uống</h1>
        <p class="text-sm text-muted-foreground mt-1">
          Khai báo sở thích để hệ thống gợi ý đồ uống phù hợp hơn với bạn.
        </p>
      </div>

      <p v-if="isLoading" class="text-sm text-muted-foreground">Đang tải…</p>

      <form v-else class="flex flex-col gap-5" @submit.prevent="onSubmit">
        <BaseCard>
          <SectionHeader :number="1" title="Sở thích vị giác" />
          <div class="flex flex-wrap gap-2">
            <button
              v-for="preset in TASTE_TAG_PRESETS"
              :key="preset.value"
              type="button"
              class="px-3.5 py-1.5 rounded-full text-sm font-medium border-2 transition-colors"
              :class="
                selectedTags.includes(preset.value)
                  ? 'bg-secondary border-primary text-primary'
                  : 'bg-card border-border text-muted-foreground hover:border-accent'
              "
              @click="toggleTag(preset.value)"
            >
              {{ preset.label }}
            </button>
          </div>

          <div v-if="customTags.length" class="flex flex-wrap gap-2 mt-3">
            <span
              v-for="tag in customTags"
              :key="tag"
              class="inline-flex items-center gap-1.5 pl-3.5 pr-2 py-1.5 rounded-full text-sm font-medium bg-secondary border-2 border-primary text-primary"
            >
              {{ getTasteTagLabel(tag) }}
              <button type="button" class="hover:text-destructive transition-colors" @click="removeTag(tag)">
                <X :size="14" />
              </button>
            </span>
          </div>

          <div class="flex gap-2 mt-4">
            <input
              v-model="customTagInput"
              type="text"
              placeholder="Thêm sở thích khác (vd: sữa_yến_mạch)"
              class="flex-1 px-3.5 py-2.5 text-sm border border-border rounded-xl bg-input-background outline-none transition placeholder-gray-400 focus:ring-2 focus:ring-primary/30 focus:border-primary/60"
              @keydown.enter.prevent="addCustomTag"
            />
            <BaseButton type="button" variant="secondary" :full-width="false" @click="addCustomTag">Thêm</BaseButton>
          </div>
        </BaseCard>

        <BaseCard>
          <SectionHeader :number="2" title="Mức đường & đá mặc định" />
          <div class="flex flex-col gap-4">
            <div>
              <p class="text-xs font-semibold text-muted-foreground mb-2">Mức đường</p>
              <div class="flex gap-3 flex-wrap">
                <RadioCard
                  v-for="option in SUGAR_OPTIONS"
                  :key="option.value"
                  :label="option.label"
                  :selected="sugarLevelDefault === option.value"
                  :muted="isSugarOptionMuted(option.value)"
                  @select="selectSugarLevel(option.value)"
                />
              </div>
              <p v-if="activeSweetnessRule && !preferenceConflict" class="text-xs text-muted-foreground mt-2">
                Đang chọn <strong>{{ getTasteTagLabel(activeSweetnessTag) }}</strong> — mức đường phù hợp là
                <strong>{{ activeSweetnessRule.hint }}</strong>. Chọn mức khác sẽ tự động bỏ thẻ này.
              </p>
            </div>
            <div>
              <p class="text-xs font-semibold text-muted-foreground mb-2">Mức đá</p>
              <div class="flex gap-3 flex-wrap">
                <RadioCard
                  v-for="option in ICE_OPTIONS"
                  :key="option.value"
                  :label="option.label"
                  :selected="iceLevelDefault === option.value"
                  @select="iceLevelDefault = option.value"
                />
              </div>
            </div>
          </div>

          <div
            v-if="syncNotice"
            class="mt-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50/80 px-3.5 py-2.5 text-xs text-amber-900"
            role="status"
          >
            <Info :size="15" class="shrink-0 mt-0.5 text-amber-700" />
            <span>{{ syncNotice }}</span>
          </div>

          <div
            v-if="preferenceConflict"
            class="mt-4 rounded-xl border border-destructive/30 bg-destructive-bg px-3.5 py-3 text-sm text-destructive"
            role="alert"
          >
            <div class="flex items-start gap-2">
              <AlertTriangle :size="16" class="shrink-0 mt-0.5" />
              <div class="flex-1">
                <p class="font-medium">{{ preferenceConflict.message }}</p>
                <div class="mt-2.5 flex flex-wrap gap-2">
                  <button
                    type="button"
                    class="rounded-lg bg-destructive px-3 py-1.5 text-xs font-semibold text-white hover:opacity-90 transition cursor-pointer"
                    @click="resolveConflictBySugar"
                  >
                    {{
                      preferenceConflict.type === 'sugar_mismatch'
                        ? `Đổi về ${getSugarLabel(preferenceConflict.recommendedSugar)}`
                        : 'Tự động đồng bộ'
                    }}
                  </button>
                  <button
                    v-if="preferenceConflict.type === 'sugar_mismatch'"
                    type="button"
                    class="rounded-lg border border-destructive/40 bg-white px-3 py-1.5 text-xs font-semibold text-destructive hover:bg-destructive/5 transition cursor-pointer"
                    @click="resolveConflictByRemovingTag"
                  >
                    Bỏ thẻ "{{ getTasteTagLabel(preferenceConflict.tag) }}"
                  </button>
                </div>
              </div>
            </div>
          </div>
        </BaseCard>

        <BaseCard>
          <SectionHeader :number="3" title="Dị ứng & thành phần cần tránh" />
          <p class="text-xs text-muted-foreground mb-3">
            Hệ thống sẽ loại bỏ nghiêm ngặt các món chứa thành phần này khỏi danh sách gợi ý AI và hỗ trợ ẩn nhanh trên menu.
          </p>
          <div class="flex flex-wrap gap-2 mb-4">
            <button
              v-for="option in ALLERGEN_OPTIONS"
              :key="option.value"
              type="button"
              class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-sm font-medium border-2 transition-colors cursor-pointer"
              :class="
                avoidAllergens.includes(option.value)
                  ? 'bg-rose-50 border-rose-500 text-rose-700'
                  : 'bg-card border-border text-muted-foreground hover:border-rose-300'
              "
              @click="toggleAllergen(option.value)"
            >
              <ShieldAlert v-if="avoidAllergens.includes(option.value)" :size="14" />
              {{ option.label }}
            </button>
          </div>
          <FormField
            v-model="allergyNotes"
            label="Ghi chú dị ứng khác (tuỳ chọn)"
            multiline
            :rows="3"
            placeholder="Ví dụ: dị ứng đậu phộng, dâu tây, không dùng được sữa bò..."
          />
        </BaseCard>

        <p v-if="errorMessage" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5" role="alert">
          {{ errorMessage }}
        </p>
        <p v-if="successMessage" class="text-sm text-success bg-success-bg rounded-xl px-3.5 py-2.5" role="status">
          {{ successMessage }}
        </p>

        <BaseButton type="submit" :disabled="isSaving || Boolean(preferenceConflict)">
          {{ isSaving ? 'Đang lưu…' : 'Lưu sở thích' }}
        </BaseButton>
      </form>

      <div v-if="profileText" class="bg-muted/40 border border-dashed border-border rounded-2xl p-6">
        <div class="flex items-center gap-2 mb-2">
          <Sparkles :size="16" class="text-primary" />
          <h2 class="text-xs font-bold text-primary uppercase tracking-wide">Hồ sơ tổng hợp dùng để gợi ý</h2>
        </div>
        <p class="text-sm text-muted-foreground leading-relaxed">{{ profileText }}</p>
      </div>
    </div>
  </div>
</template>
