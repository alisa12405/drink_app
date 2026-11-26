<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { ImagePlus, LoaderCircle, Pencil, Search, Sparkles, Trash2 } from 'lucide-vue-next'
import { useMenuStore } from '@/stores/menu'
import { adminDrinksApi } from '@/services/api'
import { ALLERGEN_OPTIONS, TEMPERATURE_OPTIONS, getAllergenLabel, getCategoryEmoji } from '@/constants/drinkOptions'
import AppNavbar from '@/components/layout/AppNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import SectionHeader from '@/components/ui/SectionHeader.vue'
import FormField from '@/components/ui/FormField.vue'
import RadioCard from '@/components/ui/RadioCard.vue'
import BaseButton from '@/components/ui/BaseButton.vue'

const publicMenu = useMenuStore()

const drinks = ref([])
const isLoading = ref(true)
const listError = ref('')
const categoryFilter = ref('')

const embeddingStats = ref({ total: 0, embedded: 0, missing: 0 })
const isBackfilling = ref(false)
const isPollingEmbeddings = ref(false)
const backfillMessage = ref('')
const backfillError = ref('')
let backfillPollTimer = null

const deletingId = ref(null)
const togglingId = ref(null)

const isSaving = ref(false)
const formError = ref('')
const fieldErrors = ref({})
const successMessage = ref('')
const imageFile = ref(null)
const imagePreview = ref('')

function emptyForm() {
  return {
    id: null,
    name: '',
    description: '',
    ingredients: '',
    category: '',
    price: '',
    calories: '',
    temperature_type: 'cold',
    tagsInput: '',
    allergens: [],
    image_url: '',
    is_available: true,
  }
}

const form = reactive(emptyForm())
const isEditing = computed(() => form.id !== null)

function stopBackfillPolling() {
  if (backfillPollTimer !== null) {
    window.clearInterval(backfillPollTimer)
    backfillPollTimer = null
  }
  isPollingEmbeddings.value = false
}

async function loadDrinks({ silent = false } = {}) {
  if (!silent) {
    isLoading.value = true
    listError.value = ''
  }
  try {
    const { data } = await adminDrinksApi.list(
      categoryFilter.value ? { category: categoryFilter.value } : undefined,
    )
    drinks.value = data.data ?? []
    if (data.meta?.embedding_stats) {
      embeddingStats.value = data.meta.embedding_stats
    } else {
      const total = drinks.value.length
      const embedded = drinks.value.filter((item) => item.has_embedding).length
      embeddingStats.value = { total, embedded, missing: total - embedded }
    }
  } catch {
    if (!silent) {
      listError.value = 'Không tải được danh sách món.'
    }
  } finally {
    if (!silent) {
      isLoading.value = false
    }
  }
}

function startBackfillPolling() {
  stopBackfillPolling()
  isPollingEmbeddings.value = true
  let attempts = 0

  backfillPollTimer = window.setInterval(async () => {
    attempts += 1
    await loadDrinks({ silent: true })

    if (embeddingStats.value.missing === 0) {
      backfillMessage.value = `Đã đồng bộ xong vector AI cho ${embeddingStats.value.embedded}/${embeddingStats.value.total} món.`
      stopBackfillPolling()
    } else if (attempts >= 15) {
      backfillMessage.value = `Đang xử lý nền (${embeddingStats.value.embedded}/${embeddingStats.value.total} món đã có vector AI). Bạn có thể tải lại sau vài giây.`
      stopBackfillPolling()
    }
  }, 2000)
}

async function runBackfillEmbeddings() {
  const force = embeddingStats.value.missing === 0
  if (
    force &&
    !window.confirm(
      `Tất cả ${embeddingStats.value.total} món đã có vector AI. Bạn có chắc muốn tạo lại toàn bộ vector không?`,
    )
  ) {
    return
  }

  isBackfilling.value = true
  backfillError.value = ''
  backfillMessage.value = ''

  try {
    const { data } = await adminDrinksApi.backfillEmbeddings({ force })
    if (data.data) {
      embeddingStats.value = {
        total: data.data.total,
        embedded: data.data.embedded,
        missing: data.data.missing,
      }
    }
    backfillMessage.value = data.message || 'Đã gửi yêu cầu backfill vector AI.'
    if ((data.data?.dispatched ?? 0) > 0) {
      startBackfillPolling()
    }
  } catch (error) {
    backfillError.value =
      error.response?.data?.message || 'Không thể chạy backfill vector AI. Vui lòng thử lại.'
  } finally {
    isBackfilling.value = false
  }
}

onMounted(loadDrinks)
onBeforeUnmount(stopBackfillPolling)

function resetForm() {
  if (imagePreview.value.startsWith('blob:')) URL.revokeObjectURL(imagePreview.value)
  Object.assign(form, emptyForm())
  imageFile.value = null
  imagePreview.value = ''
  formError.value = ''
  fieldErrors.value = {}
}

function editDrink(drink) {
  if (imagePreview.value.startsWith('blob:')) URL.revokeObjectURL(imagePreview.value)
  form.id = drink.id
  form.name = drink.name
  form.description = drink.description ?? ''
  form.ingredients = drink.ingredients ?? ''
  form.category = drink.category
  form.price = Number(drink.price)
  form.calories = drink.calories ?? ''
  form.temperature_type = drink.temperature_type
  form.tagsInput = (drink.tags ?? []).join(', ')
  form.allergens = [...(drink.allergens ?? [])]
  form.image_url = drink.image_url ?? ''
  form.is_available = drink.is_available
  imageFile.value = null
  imagePreview.value = drink.image_url ?? ''
  formError.value = ''
  fieldErrors.value = {}
  successMessage.value = ''
}

function onImageSelected(event) {
  const [file] = event.target.files ?? []
  if (imagePreview.value.startsWith('blob:')) URL.revokeObjectURL(imagePreview.value)
  imageFile.value = file ?? null
  imagePreview.value = file ? URL.createObjectURL(file) : form.image_url
}

function buildPayload() {
  return {
    name: form.name,
    description: form.description || null,
    ingredients: form.ingredients || null,
    category: form.category,
    price: Number(form.price),
    calories: form.calories === '' ? null : Number(form.calories),
    temperature_type: form.temperature_type,
    tags: form.tagsInput
      .split(',')
      .map((tag) => tag.trim())
      .filter(Boolean),
    allergens: [...form.allergens],
    image_url: form.image_url || null,
    is_available: form.is_available,
  }
}

async function onSubmit() {
  isSaving.value = true
  formError.value = ''
  fieldErrors.value = {}
  successMessage.value = ''

  try {
    let savedDrink
    if (isEditing.value) {
      const { data } = await adminDrinksApi.update(form.id, buildPayload())
      savedDrink = data.data
      successMessage.value = 'Đã cập nhật món.'
    } else {
      const { data } = await adminDrinksApi.create(buildPayload())
      savedDrink = data.data
      successMessage.value = 'Đã thêm món mới.'
    }

    if (imageFile.value && savedDrink?.id) {
      await adminDrinksApi.uploadImage(savedDrink.id, imageFile.value)
      successMessage.value = isEditing.value
        ? 'Đã cập nhật món và ảnh.'
        : 'Đã thêm món mới và tải ảnh lên.'
    }
    await loadDrinks()
    void publicMenu.refresh()
    resetForm()
  } catch (error) {
    if (error.response?.status === 422) {
      fieldErrors.value = error.response.data.errors || {}
    }
    formError.value = error.response?.data?.message || 'Lưu món thất bại. Vui lòng thử lại.'
  } finally {
    isSaving.value = false
  }
}

async function toggleAvailability(drink) {
  togglingId.value = drink.id
  try {
    await adminDrinksApi.update(drink.id, { is_available: !drink.is_available })
    await loadDrinks()
    void publicMenu.refresh()
  } catch {
    listError.value = 'Không thể cập nhật trạng thái món.'
  } finally {
    togglingId.value = null
  }
}

async function deleteDrink(drink) {
  if (!window.confirm(`Xoá món "${drink.name}"?`)) return

  deletingId.value = drink.id
  try {
    await adminDrinksApi.remove(drink.id)
    if (form.id === drink.id) resetForm()
    await loadDrinks()
    void publicMenu.refresh()
  } catch {
    listError.value = 'Không thể xoá món này.'
  } finally {
    deletingId.value = null
  }
}

function temperatureLabel(value) {
  return TEMPERATURE_OPTIONS.find((opt) => opt.value === value)?.label ?? value
}

function toggleFormAllergen(value) {
  if (form.allergens.includes(value)) {
    form.allergens = form.allergens.filter((item) => item !== value)
  } else {
    form.allergens = [...form.allergens, value]
  }
}

</script>

<template>
  <div class="min-h-screen bg-background">
    <AppNavbar :cart-count="0" :show-cart="false" />

    <div class="max-w-[1200px] mx-auto px-4 md:px-6 py-8 flex flex-col gap-6">
      <div>
        <h1 class="font-heading font-bold text-2xl text-foreground">Quản lý menu đồ uống</h1>
        <p class="text-sm text-muted-foreground mt-1">Thêm, chỉnh sửa, ẩn/hiện hoặc xoá món trong thực đơn.</p>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-[1.3fr_1fr] gap-6">
        <BaseCard padding="lg" class="flex flex-col gap-4 min-w-0">
          <div class="flex items-center justify-between gap-3 flex-wrap">
            <div class="flex items-center gap-2.5 flex-wrap">
              <h2 class="font-heading font-bold text-foreground">Danh sách món ({{ drinks.length }})</h2>
              <span
                v-if="embeddingStats.total > 0"
                class="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full border"
                :class="
                  embeddingStats.missing > 0
                    ? 'bg-amber-50 border-amber-200 text-amber-800'
                    : 'bg-emerald-50 border-emerald-200 text-emerald-700'
                "
              >
                <Sparkles :size="12" />
                Vector AI: {{ embeddingStats.embedded }}/{{ embeddingStats.total }}
              </span>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <BaseButton
                type="button"
                :full-width="false"
                :variant="embeddingStats.missing > 0 ? 'primary' : 'secondary'"
                :disabled="isBackfilling || isPollingEmbeddings || embeddingStats.total === 0"
                @click="runBackfillEmbeddings"
              >
                <LoaderCircle v-if="isBackfilling || isPollingEmbeddings" :size="15" class="animate-spin" />
                <Sparkles v-else :size="15" />
                <span>
                  {{
                    isBackfilling
                      ? 'Đang gửi…'
                      : isPollingEmbeddings
                        ? `Đang đồng bộ (${embeddingStats.embedded}/${embeddingStats.total})…`
                        : embeddingStats.missing > 0
                          ? `Backfill vector AI (${embeddingStats.missing})`
                          : 'Tạo lại vector AI'
                  }}
                </span>
              </BaseButton>
              <div class="relative">
                <Search :size="15" class="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground" />
                <input
                  v-model="categoryFilter"
                  type="text"
                  placeholder="Lọc theo danh mục…"
                  class="pl-9 pr-3.5 py-2 text-sm border border-border rounded-xl bg-input-background outline-none transition placeholder-gray-400 focus:ring-2 focus:ring-primary/30 focus:border-primary/60"
                  @keyup.enter="loadDrinks"
                />
              </div>
              <BaseButton :full-width="false" variant="secondary" @click="loadDrinks">Lọc</BaseButton>
            </div>
          </div>

          <p
            v-if="backfillError"
            class="text-xs sm:text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5"
            role="alert"
          >
            {{ backfillError }}
          </p>
          <p
            v-else-if="backfillMessage"
            class="text-xs sm:text-sm text-success bg-success-bg rounded-xl px-3.5 py-2.5"
            role="status"
          >
            {{ backfillMessage }}
          </p>

          <p v-if="isLoading" class="text-sm text-muted-foreground">Đang tải…</p>
          <p v-else-if="listError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
            {{ listError }}
          </p>
          <p v-else-if="drinks.length === 0" class="text-sm text-muted-foreground">Chưa có món nào.</p>

          <ul v-else class="flex flex-col gap-3 max-h-[640px] overflow-y-auto pr-1">
            <li
              v-for="drink in drinks"
              :key="drink.id"
              class="rounded-xl border p-4 flex flex-col gap-3 transition-colors"
              :class="form.id === drink.id ? 'border-primary bg-secondary/40' : 'border-border'"
            >
              <div class="flex items-start justify-between gap-3">
                <div class="flex items-start gap-3 min-w-0">
                  <div class="w-10 h-10 rounded-xl bg-secondary flex items-center justify-center text-lg shrink-0 overflow-hidden">
                    <img v-if="drink.image_url" :src="drink.image_url" :alt="drink.name" class="h-full w-full object-cover" />
                    <span v-else>{{ getCategoryEmoji(drink.category) }}</span>
                  </div>
                  <div class="min-w-0 flex flex-col gap-1">
                    <p class="text-sm font-semibold text-foreground truncate">{{ drink.name }}</p>
                    <p class="text-xs text-muted-foreground">
                      {{ drink.category }} · {{ Number(drink.price).toLocaleString('vi-VN') }}đ ·
                      {{ temperatureLabel(drink.temperature_type) }}
                    </p>
                    <p v-if="drink.tags?.length" class="text-xs text-secondary-foreground">
                      {{ drink.tags.join(', ') }}
                    </p>
                    <div v-if="drink.allergens?.length" class="flex flex-wrap gap-1 mt-0.5">
                      <span
                        v-for="allergen in drink.allergens"
                        :key="allergen"
                        class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80"
                      >
                        {{ getAllergenLabel(allergen, { short: true }) }}
                      </span>
                    </div>
                  </div>
                </div>
                <div class="flex flex-col items-end gap-1.5 shrink-0">
                  <span
                    class="text-xs font-semibold px-2.5 py-1 rounded-full whitespace-nowrap"
                    :class="drink.is_available ? 'bg-success-bg text-success' : 'bg-destructive-bg text-destructive'"
                  >
                    {{ drink.is_available ? 'Đang bán' : 'Ngừng bán' }}
                  </span>
                  <span
                    v-if="!drink.has_embedding"
                    class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80 whitespace-nowrap"
                  >
                    Chưa có vector AI
                  </span>
                </div>
              </div>

              <div class="flex gap-2 flex-wrap">
                <BaseButton :full-width="false" variant="secondary" @click="editDrink(drink)">
                  <Pencil :size="14" /> Sửa
                </BaseButton>
                <BaseButton
                  :full-width="false"
                  variant="ghost"
                  class="border border-border"
                  :disabled="togglingId === drink.id"
                  @click="toggleAvailability(drink)"
                >
                  {{ drink.is_available ? 'Ngừng bán' : 'Mở bán lại' }}
                </BaseButton>
                <BaseButton
                  :full-width="false"
                  variant="danger"
                  :disabled="deletingId === drink.id"
                  @click="deleteDrink(drink)"
                >
                  <Trash2 :size="14" /> {{ deletingId === drink.id ? 'Đang xoá…' : 'Xoá' }}
                </BaseButton>
              </div>
            </li>
          </ul>
        </BaseCard>

        <BaseCard padding="lg" class="flex flex-col gap-4 h-fit">
          <SectionHeader :title="isEditing ? `Sửa món #${form.id}` : 'Thêm món mới'" />

          <form class="flex flex-col gap-4" @submit.prevent="onSubmit">
            <FormField v-model="form.name" label="Tên món" required :error="fieldErrors.name?.[0]" />

            <FormField v-model="form.category" label="Danh mục" required :error="fieldErrors.category?.[0]" />

            <div class="flex flex-col gap-1.5">
              <p class="text-xs font-semibold text-muted-foreground">Nhiệt độ phục vụ</p>
              <div class="flex gap-2 flex-wrap">
                <RadioCard
                  v-for="option in TEMPERATURE_OPTIONS"
                  :key="option.value"
                  :label="option.label"
                  :icon="option.icon"
                  :selected="form.temperature_type === option.value"
                  @select="form.temperature_type = option.value"
                />
              </div>
            </div>

            <div class="grid grid-cols-2 gap-4">
              <FormField
                v-model="form.price"
                label="Giá (VNĐ)"
                type="number"
                min="0"
                step="1000"
                required
                :error="fieldErrors.price?.[0]"
              />
              <FormField v-model="form.calories" label="Calories" type="number" min="0" />
            </div>

            <FormField v-model="form.description" label="Mô tả" multiline :rows="2" />

            <FormField v-model="form.ingredients" label="Nguyên liệu" multiline :rows="2" />

            <FormField
              v-model="form.tagsInput"
              label="Tags (cách nhau bởi dấu phẩy)"
              placeholder="vd: best_seller, ít_ngọt"
            />

            <div class="flex flex-col gap-1.5">
              <p class="text-xs font-semibold text-muted-foreground">Thành phần có thể gây dị ứng</p>
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="option in ALLERGEN_OPTIONS"
                  :key="option.value"
                  type="button"
                  class="px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors cursor-pointer"
                  :class="
                    form.allergens.includes(option.value)
                      ? 'bg-rose-50 border-rose-500 text-rose-700'
                      : 'bg-card border-border text-muted-foreground hover:border-rose-300'
                  "
                  @click="toggleFormAllergen(option.value)"
                >
                  {{ option.shortLabel }}
                </button>
              </div>
              <p v-if="fieldErrors.allergens?.[0]" class="text-xs text-destructive">{{ fieldErrors.allergens[0] }}</p>
            </div>

            <div class="flex flex-col gap-2">
              <p class="text-xs font-semibold text-muted-foreground">Ảnh đồ uống</p>
              <label
                class="flex cursor-pointer items-center gap-3 rounded-xl border border-dashed border-border bg-input-background px-3.5 py-3 transition hover:border-primary/50"
              >
                <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-secondary text-primary">
                  <ImagePlus :size="19" />
                </span>
                <span class="min-w-0 flex-1">
                  <span class="block text-sm font-semibold text-foreground">
                    {{ imageFile?.name || 'Chọn ảnh từ máy' }}
                  </span>
                  <span class="block text-[11px] text-muted-foreground">JPG, PNG hoặc WebP · tối đa 5 MB</span>
                </span>
                <input class="sr-only" type="file" accept="image/jpeg,image/png,image/webp" @change="onImageSelected" />
              </label>
              <p v-if="fieldErrors.image?.[0]" class="text-xs text-destructive">{{ fieldErrors.image[0] }}</p>
              <img
                v-if="imagePreview"
                :src="imagePreview"
                alt="Xem trước ảnh đồ uống"
                class="h-44 w-full rounded-xl border border-border bg-secondary object-contain"
              />
            </div>

            <label class="flex items-center gap-2.5 text-sm text-foreground cursor-pointer select-none">
              <input v-model="form.is_available" type="checkbox" class="w-4 h-4 rounded accent-current text-primary cursor-pointer" />
              Đang bán
            </label>

            <p v-if="formError" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5" role="alert">
              {{ formError }}
            </p>
            <p v-if="successMessage" class="text-sm text-success bg-success-bg rounded-xl px-3.5 py-2.5" role="status">
              {{ successMessage }}
            </p>

            <div class="flex gap-3">
              <BaseButton type="submit" :full-width="false" :disabled="isSaving">
                {{ isSaving ? 'Đang lưu…' : isEditing ? 'Cập nhật món' : 'Thêm món' }}
              </BaseButton>
              <BaseButton v-if="isEditing" type="button" :full-width="false" variant="ghost" @click="resetForm">
                Huỷ sửa
              </BaseButton>
            </div>
          </form>
        </BaseCard>
      </div>
    </div>
  </div>
</template>
