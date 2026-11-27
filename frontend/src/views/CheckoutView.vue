<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { CheckCircle2, MapPin, Minus, Plus, Radio, ShoppingBag, Sparkles, Trash2 } from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'
import { usePreferenceStore } from '@/stores/preference'
import { useRecommendationStore } from '@/stores/recommendation'
import { useTableStore } from '@/stores/table'
import { drinksApi, ordersApi } from '@/services/api'
import {
  SUGAR_OPTIONS,
  ICE_OPTIONS,
  ORDER_TYPE_OPTIONS,
  SERVING_TEMPERATURE_OPTIONS,
} from '@/constants/drinkOptions'
import DrinkThumbnail from '@/components/menu/DrinkThumbnail.vue'
import AppNavbar from '@/components/layout/AppNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import FormField from '@/components/ui/FormField.vue'
import SectionHeader from '@/components/ui/SectionHeader.vue'
import ProgressSteps from '@/components/ui/ProgressSteps.vue'
import RadioCard from '@/components/ui/RadioCard.vue'

const router = useRouter()
const auth = useAuthStore()
const cart = useCartStore()
const preferenceStore = usePreferenceStore()
const recStore = useRecommendationStore()
const tableStore = useTableStore()

function onItemServingTemperatureChange(item) {
  if (item.serving_temperature === 'hot') {
    item.ice_level = 'no_ice'
  } else {
    item.ice_level = preferenceStore.preference?.ice_level_default || 'normal_ice'
  }
}

const PAYMENT_OPTIONS = [
  { value: 'cash', label: 'Tiền mặt', icon: '💵' },
  { value: 'qr', label: 'Chuyển khoản QR', icon: '📱' },
]

const step = ref('form') // 'form' | 'confirmed'
const orderType = ref('dine_in')
const paymentMethod = ref('cash')
const note = ref('')
const guestName = ref('')
const isSubmitting = ref(false)
const errorMessage = ref('')
const lastOrder = ref(null)
const relatedDrinks = ref([])
const relatedSource = ref('')

const primaryCartDrinkId = computed(() => cart.items[0]?.drink_id ?? null)
const visibleRelatedDrinks = computed(() => {
  const inCartIds = new Set(cart.items.map((item) => item.drink_id))
  return relatedDrinks.value.filter((drink) => !inCartIds.has(drink.id)).slice(0, 4)
})

async function loadRelatedForCart(drinkId) {
  if (!drinkId) {
    relatedDrinks.value = []
    relatedSource.value = ''
    return
  }

  try {
    const { data } = await drinksApi.related(drinkId)
    relatedDrinks.value = data.data ?? []
    relatedSource.value = data.meta?.source ?? ''
  } catch {
    relatedDrinks.value = []
    relatedSource.value = ''
  }
}

onMounted(() => {
  if (cart.items.length === 0) {
    router.replace({ name: 'home' })
    return
  }
  if (tableStore.activeTable) {
    orderType.value = 'dine_in'
  }
  void loadRelatedForCart(primaryCartDrinkId.value)
})

function switchToTakeaway() {
  orderType.value = 'takeaway'
  tableStore.clearTable()
}

function selectOrderType(value) {
  orderType.value = value
  if (value === 'takeaway' && tableStore.activeTable) {
    tableStore.clearTable()
  }
}

watch(primaryCartDrinkId, (nextId, prevId) => {
  if (nextId && nextId !== prevId) {
    void loadRelatedForCart(nextId)
  }
})

watch(
  () => cart.items.length,
  (length) => {
    if (length === 0 && step.value === 'form') {
      router.replace({ name: 'home' })
    }
  },
)

async function confirmOrder() {
  errorMessage.value = ''

  if (!auth.isAuthenticated && guestName.value.trim().length < 2) {
    errorMessage.value = 'Vui lòng nhập tên khách hàng (ít nhất 2 ký tự).'
    return
  }

  isSubmitting.value = true

  try {
    const { data } = await ordersApi.create({
      ...(!auth.isAuthenticated ? { customer_name: guestName.value.trim() } : {}),
      ...(orderType.value === 'dine_in' && tableStore.activeTable
        ? { table_code: tableStore.activeTable.code }
        : {}),
      items: cart.items.map((item) => ({
        drink_id: item.drink_id,
        quantity: item.quantity,
        serving_temperature: item.serving_temperature,
        sugar_level: item.sugar_level,
        ice_level: item.serving_temperature === 'hot' ? 'no_ice' : item.ice_level,
        note: item.note || null,
      })),
      order_type: orderType.value,
      occasion: note.value.trim() || null,
      ...(recStore.coordinates
        ? { lat: recStore.coordinates.lat, lon: recStore.coordinates.lon }
        : {}),
    })
    lastOrder.value = data.data
    cart.clear()
    step.value = 'confirmed'
  } catch (error) {
    if (error.response?.data?.errors?.table_code) {
      tableStore.clearTable()
    }
    errorMessage.value = error.response?.data?.message || 'Đặt hàng thất bại. Vui lòng thử lại.'
  } finally {
    isSubmitting.value = false
  }
}

function goHome() {
  router.push({ name: 'home' })
}

function goToOrderHistory() {
  router.push({ name: 'order-history' })
}

function goToLiveTracking() {
  if (!lastOrder.value?.tracking_token) return
  router.push({ name: 'order-track', params: { token: lastOrder.value.tracking_token } })
}
</script>

<template>
  <div class="min-h-screen bg-background flex flex-col">
    <AppNavbar />
    <div class="bg-card border-b border-border">
      <div class="max-w-[1200px] mx-auto px-4 md:px-6 py-3 flex items-center justify-between gap-4">
        <p class="hidden sm:block text-sm text-muted-foreground font-medium">Đặt hàng an toàn &amp; đơn giản</p>
        <ProgressSteps :current-step="step === 'confirmed' ? 2 : 1" />
      </div>
    </div>

    <div v-if="step === 'confirmed'" class="flex-1 flex items-center justify-center px-4 py-16">
      <BaseCard padding="lg" class="max-w-md w-full flex flex-col items-center text-center">
        <div class="w-20 h-20 bg-success-bg rounded-full flex items-center justify-center mb-6">
          <CheckCircle2 :size="40" class="text-success" />
        </div>
        <h2 class="font-heading font-bold text-2xl text-foreground mb-2">Đặt hàng thành công!</h2>
        <p class="text-sm text-muted-foreground leading-relaxed mb-3">
          Đơn hàng của bạn đã được ghi nhận và đang chờ quán xác nhận.
        </p>
        <p class="text-sm text-muted-foreground mb-1">
          Mã đơn <span class="font-mono font-semibold text-foreground">#{{ lastOrder?.id }}</span>
        </p>
        <p v-if="lastOrder?.table_label" class="inline-flex items-center gap-1.5 text-xs font-semibold text-primary bg-secondary px-3 py-1 rounded-full mb-2">
          <MapPin :size="13" />
          {{ lastOrder.table_label }}
        </p>
        <p class="font-mono tabular-nums text-lg font-bold text-primary mb-8">
          {{ Number(lastOrder?.total_price ?? 0).toLocaleString('vi-VN') }}đ
        </p>
        <div class="w-full flex flex-col gap-3">
          <BaseButton v-if="lastOrder?.tracking_token" @click="goToLiveTracking">
            <Radio :size="16" />
            Theo dõi đơn hàng trực tiếp
          </BaseButton>
          <BaseButton :variant="lastOrder?.tracking_token ? 'secondary' : 'primary'" @click="goHome">
            Về trang chủ
          </BaseButton>
          <BaseButton v-if="auth.isAuthenticated" variant="secondary" @click="goToOrderHistory">
            Xem lịch sử đơn hàng
          </BaseButton>
        </div>
      </BaseCard>
    </div>

    <div v-else class="max-w-[1200px] w-full mx-auto px-4 md:px-6 py-8 flex flex-col md:flex-row gap-6">
      <div class="flex-1 w-full flex flex-col gap-5">
        <BaseCard>
          <SectionHeader :number="1" title="Món đã chọn" />
          <div class="flex flex-col gap-4">
            <div
              v-for="(item, index) in cart.items"
              :key="index"
              class="flex flex-col gap-3 pb-4 border-b border-border last:border-0 last:pb-0"
            >
              <div class="flex items-center gap-3">
                <DrinkThumbnail
                  :image-url="item.image_url"
                  :category="item.category"
                  :name="item.name"
                  size="md"
                />
                <div class="flex-1 min-w-0">
                  <p class="text-sm font-semibold text-foreground truncate">{{ item.name }}</p>
                  <p class="text-sm text-primary font-bold mt-0.5">
                    {{ (item.price * item.quantity).toLocaleString('vi-VN') }}đ
                  </p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <button
                    type="button"
                    class="w-6 h-6 rounded-full border border-border flex items-center justify-center text-muted-foreground hover:bg-muted transition-colors"
                    @click="cart.decrease(index)"
                  >
                    <Minus :size="12" />
                  </button>
                  <span class="text-sm font-semibold text-foreground w-4 text-center">{{ item.quantity }}</span>
                  <button
                    type="button"
                    class="w-6 h-6 rounded-full bg-primary flex items-center justify-center text-primary-foreground hover:bg-primary-hover transition-colors"
                    @click="cart.increase(index)"
                  >
                    <Plus :size="12" />
                  </button>
                </div>
                <button
                  type="button"
                  class="text-muted-foreground/60 hover:text-destructive transition-colors shrink-0"
                  @click="cart.remove(index)"
                >
                  <Trash2 :size="16" />
                </button>
              </div>

              <div class="flex items-center gap-2 pl-14 flex-wrap">
                <select
                  v-model="item.sugar_level"
                  class="flex-1 min-w-[130px] text-xs border border-border rounded-lg px-2.5 py-2 bg-input-background text-foreground outline-none focus:ring-2 focus:ring-primary/30"
                >
                  <option v-for="option in SUGAR_OPTIONS" :key="option.value" :value="option.value">
                    {{ option.label }}
                  </option>
                </select>
                <select
                  v-if="item.temperature_type === 'both'"
                  v-model="item.serving_temperature"
                  class="flex-1 min-w-[130px] text-xs border border-border rounded-lg px-2.5 py-2 bg-input-background text-foreground outline-none focus:ring-2 focus:ring-primary/30"
                  @change="onItemServingTemperatureChange(item)"
                >
                  <option v-for="opt in SERVING_TEMPERATURE_OPTIONS" :key="opt.value" :value="opt.value">
                    {{ opt.icon }} {{ opt.label }}
                  </option>
                </select>
                <span
                  v-if="item.serving_temperature === 'hot'"
                  class="text-xs font-semibold px-3 py-2 rounded-lg bg-amber-50 border border-amber-200/80 text-amber-900"
                >
                  🔥 Dùng nóng
                </span>
                <select
                  v-else
                  v-model="item.ice_level"
                  class="flex-1 min-w-[130px] text-xs border border-border rounded-lg px-2.5 py-2 bg-input-background text-foreground outline-none focus:ring-2 focus:ring-primary/30"
                >
                  <option v-for="option in ICE_OPTIONS" :key="option.value" :value="option.value">
                    {{ option.label }}
                  </option>
                </select>
              </div>

              <input
                v-model="item.note"
                type="text"
                placeholder="Ghi chú riêng cho món (tuỳ chọn)"
                class="ml-14 text-xs border border-border rounded-lg px-3 py-2 bg-input-background text-foreground outline-none focus:ring-2 focus:ring-primary/30 placeholder-gray-400"
              />
            </div>
          </div>
        </BaseCard>

        <BaseCard v-if="visibleRelatedDrinks.length > 0">
          <div class="flex items-center justify-between gap-2 mb-3">
            <div class="flex items-center gap-2">
              <Sparkles :size="16" class="text-primary" />
              <h2 class="font-heading font-bold text-sm sm:text-base text-foreground">Khách cũng thường chọn thêm</h2>
            </div>
            <span
              v-if="relatedSource === 'collaborative'"
              class="text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-secondary text-primary"
            >
              Hay đặt cùng
            </span>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div
              v-for="rel in visibleRelatedDrinks"
              :key="rel.id"
              class="flex items-center gap-3 rounded-xl border border-border p-3 bg-background/60"
            >
              <DrinkThumbnail
                :image-url="rel.image_url"
                :category="rel.category"
                :name="rel.name"
                size="sm"
              />
              <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-foreground truncate">{{ rel.name }}</p>
                <p class="text-xs font-bold text-primary mt-0.5">
                  {{ Number(rel.price).toLocaleString('vi-VN') }}đ
                </p>
              </div>
              <button
                type="button"
                class="shrink-0 h-8 px-3 rounded-xl bg-secondary text-primary text-xs font-bold hover:bg-primary hover:text-primary-foreground transition-colors cursor-pointer inline-flex items-center gap-1"
                @click="cart.addItem(rel)"
              >
                <Plus :size="13" />
                Thêm
              </button>
            </div>
          </div>
        </BaseCard>

        <BaseCard>
          <SectionHeader :number="2" title="Thông tin khách hàng" />
          <div v-if="auth.isAuthenticated" class="text-sm">
            <p class="font-semibold text-foreground">{{ auth.user?.name }}</p>
            <p class="text-muted-foreground">{{ auth.user?.email }}</p>
          </div>
          <div v-else class="flex flex-col gap-3">
            <FormField
              v-model="guestName"
              label="Tên khách hàng"
              autocomplete="name"
              placeholder="Nhập tên để quán gọi khi đơn sẵn sàng"
              required
            />
            <p class="text-xs text-muted-foreground">
              Bạn đang đặt món với tư cách khách vãng lai. Đăng nhập nếu muốn lưu lịch sử và đánh giá món.
            </p>
          </div>
        </BaseCard>

        <BaseCard>
          <SectionHeader :number="3" title="Hình thức nhận đồ" />
          <div
            v-if="tableStore.activeTable && orderType === 'dine_in'"
            class="mb-4 rounded-xl border border-primary/30 bg-secondary/70 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs"
          >
            <span class="inline-flex items-center gap-1.5 font-semibold text-foreground">
              <MapPin :size="14" class="text-primary" />
              Phục vụ tại bàn: <strong class="text-primary">{{ tableStore.activeTable.name }}</strong>
              <span class="font-mono text-muted-foreground">({{ tableStore.activeTable.code }})</span>
            </span>
            <button
              type="button"
              class="font-semibold text-primary hover:underline cursor-pointer"
              @click="switchToTakeaway"
            >
              Đổi sang Mang đi
            </button>
          </div>
          <div class="flex gap-4 flex-wrap">
            <RadioCard
              v-for="opt in ORDER_TYPE_OPTIONS"
              :key="opt.value"
              :label="opt.label"
              :icon="opt.icon"
              :selected="orderType === opt.value"
              @select="selectOrderType(opt.value)"
            />
          </div>
        </BaseCard>

        <BaseCard>
          <SectionHeader :number="4" title="Ghi chú thêm" />
          <FormField v-model="note" label="Dịp / ghi chú (tuỳ chọn)" placeholder="vd: sau khi tập gym" />
        </BaseCard>

        <BaseCard>
          <SectionHeader :number="5" title="Phương thức thanh toán (giả lập)" />
          <div class="flex gap-3 flex-wrap">
            <RadioCard
              v-for="opt in PAYMENT_OPTIONS"
              :key="opt.value"
              :label="opt.label"
              :icon="opt.icon"
              :selected="paymentMethod === opt.value"
              @select="paymentMethod = opt.value"
            />
          </div>
          <p class="text-xs text-muted-foreground mt-4">
            * Đây là bước thanh toán giả lập cho mục đích demo, chưa tích hợp cổng thanh toán thật.
          </p>
        </BaseCard>

        <RouterLink
          :to="{ name: 'home' }"
          class="flex items-center gap-1 text-sm text-muted-foreground hover:text-primary transition-colors w-fit"
        >
          ← Quay lại menu
        </RouterLink>
      </div>

      <aside class="w-full md:w-80 shrink-0">
        <BaseCard padding="none" class="overflow-hidden md:sticky md:top-24">
          <div class="px-6 py-4 border-b border-border">
            <h2 class="font-heading font-bold text-foreground">Đơn hàng của bạn</h2>
          </div>

          <div class="px-6 py-4 flex flex-col gap-4 max-h-[280px] overflow-y-auto">
            <div v-for="(item, index) in cart.items" :key="index" class="flex items-center gap-3">
              <DrinkThumbnail
                :image-url="item.image_url"
                :category="item.category"
                :name="item.name"
              />
              <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-foreground truncate">{{ item.name }}</p>
                <p class="text-xs text-muted-foreground mt-0.5">x{{ item.quantity }}</p>
              </div>
              <span class="text-sm font-bold text-primary shrink-0">
                {{ (item.price * item.quantity).toLocaleString('vi-VN') }}đ
              </span>
            </div>
          </div>

          <div class="px-6 py-4 border-t border-border bg-muted/40">
            <div class="flex justify-between text-base font-bold text-foreground">
              <span>Tổng cộng</span>
              <span class="text-primary text-xl">{{ cart.totalPrice.toLocaleString('vi-VN') }}đ</span>
            </div>
          </div>

          <div class="px-6 py-5 flex flex-col gap-3">
            <p v-if="errorMessage" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
              {{ errorMessage }}
            </p>
            <BaseButton :disabled="isSubmitting" @click="confirmOrder">
              <ShoppingBag :size="16" />
              {{ isSubmitting ? 'Đang xử lý…' : 'Xác nhận đặt hàng' }}
            </BaseButton>
          </div>
        </BaseCard>
      </aside>
    </div>
  </div>
</template>
