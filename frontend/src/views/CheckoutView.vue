<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import QRCode from 'qrcode'
import {
  AlertTriangle,
  Banknote,
  Check,
  CheckCircle2,
  Clock,
  Copy,
  MapPin,
  Minus,
  Plus,
  QrCode,
  Radio,
  RefreshCw,
  ShoppingBag,
  Sparkles,
  Trash2,
} from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'
import { usePreferenceStore } from '@/stores/preference'
import { useRecommendationStore } from '@/stores/recommendation'
import { useTableStore } from '@/stores/table'
import { drinksApi, ordersApi } from '@/services/api'
import { echoConnectionState, getEcho } from '@/services/echo'
import {
  SUGAR_OPTIONS,
  ICE_OPTIONS,
  ORDER_TYPE_OPTIONS,
  PAYMENT_METHOD_OPTIONS,
  SERVING_TEMPERATURE_OPTIONS,
  getPaymentMethodLabel,
  getPaymentStatusBadgeClass,
  getPaymentStatusLabel,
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

function generateIdempotencyKey() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  const bytes = new Uint8Array(16)
  if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
    crypto.getRandomValues(bytes)
  } else {
    for (let i = 0; i < 16; i += 1) {
      bytes[i] = Math.floor(Math.random() * 256)
    }
  }
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

function onItemServingTemperatureChange(item) {
  if (item.serving_temperature === 'hot') {
    item.ice_level = 'no_ice'
  } else {
    item.ice_level = preferenceStore.preference?.ice_level_default || 'normal_ice'
  }
}

const step = ref('form') // 'form' | 'payment' | 'confirmed'
const orderType = ref('dine_in')
const paymentMethod = ref('cash')
const note = ref('')
const guestName = ref('')
const isSubmitting = ref(false)
const errorMessage = ref('')
const lastOrder = ref(null)
const relatedDrinks = ref([])
const relatedSource = ref('')
const idempotencyKey = ref(generateIdempotencyKey())
const qrDataUrl = ref('')
const remainingSeconds = ref(0)
const isCheckingPayment = ref(false)
const copiedField = ref('')

async function copyText(field, text) {
  if (!text) return
  try {
    await navigator.clipboard.writeText(String(text))
    copiedField.value = field
    window.setTimeout(() => {
      if (copiedField.value === field) copiedField.value = ''
    }, 1800)
  } catch {
    // Clipboard có thể bị chặn trong context không HTTPS
  }
}

let countdownTimer = null
let paymentPollTimer = null
let activeTrackToken = ''

const primaryCartDrinkId = computed(() => cart.items[0]?.drink_id ?? null)
const visibleRelatedDrinks = computed(() => {
  const inCartIds = new Set(cart.items.map((item) => item.drink_id))
  return relatedDrinks.value.filter((drink) => !inCartIds.has(drink.id)).slice(0, 4)
})

const formattedCountdown = computed(() => {
  const total = Math.max(0, remainingSeconds.value)
  const mins = Math.floor(total / 60)
  const secs = total % 60
  return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`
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
  [() => JSON.stringify(cart.items), paymentMethod],
  () => {
    idempotencyKey.value = generateIdempotencyKey()
  },
)

watch(
  () => cart.items.length,
  (length) => {
    if (length === 0 && step.value === 'form') {
      router.replace({ name: 'home' })
    }
  },
)

function stopPaymentMonitors() {
  window.clearInterval(countdownTimer)
  window.clearInterval(paymentPollTimer)
  countdownTimer = null
  paymentPollTimer = null

  const echo = getEcho()
  if (echo && activeTrackToken) {
    echo.leave(`order.track.${activeTrackToken}`)
  }
  activeTrackToken = ''
}

function handleTrackedOrderUpdate(updatedOrder) {
  if (!updatedOrder) return
  lastOrder.value = {
    ...lastOrder.value,
    ...updatedOrder,
  }

  if (updatedOrder.payment_status === 'paid') {
    stopPaymentMonitors()
    step.value = 'confirmed'
  } else if (updatedOrder.payment_status === 'expired' || updatedOrder.payment_status === 'failed') {
    window.clearInterval(countdownTimer)
    window.clearInterval(paymentPollTimer)
  }
}

async function refreshPaymentStatus() {
  const token = lastOrder.value?.tracking_token
  if (!token || isCheckingPayment.value) return

  isCheckingPayment.value = true
  try {
    const { data } = await ordersApi.track(token)
    handleTrackedOrderUpdate(data.data)
  } catch {
    // Polling nhẹ không làm gián đoạn giao diện thanh toán
  } finally {
    isCheckingPayment.value = false
  }
}

async function enterOnlinePaymentStep(order) {
  stopPaymentMonitors()
  step.value = 'payment'

  const checkoutUrl = order.payment?.checkout_url || ''
  const isConfigured = Boolean(order.payment?.is_configured && checkoutUrl)
  if (!isConfigured && order.payment?.transaction_code) {
    try {
      qrDataUrl.value = await QRCode.toDataURL(order.payment.transaction_code, {
        width: 220,
        margin: 1,
        color: { dark: '#1c1917', light: '#ffffff' },
      })
    } catch {
      qrDataUrl.value = ''
    }
  } else {
    qrDataUrl.value = ''
  }

  const updateRemaining = () => {
    const expiresAtMs = order.payment?.expires_at ? new Date(order.payment.expires_at).getTime() : 0
    remainingSeconds.value = expiresAtMs > 0 ? Math.max(0, Math.floor((expiresAtMs - Date.now()) / 1000)) : 0
  }
  updateRemaining()
  countdownTimer = window.setInterval(updateRemaining, 1000)

  const echo = getEcho()
  if (echo && order.tracking_token) {
    activeTrackToken = order.tracking_token
    echo.channel(`order.track.${activeTrackToken}`).listen('.order.status.updated', (payload) => {
      if (payload?.order) {
        handleTrackedOrderUpdate(payload.order)
      }
    })
  }

  paymentPollTimer = window.setInterval(() => {
    void refreshPaymentStatus()
  }, echoConnectionState.value === 'connected' ? 10_000 : 5_000)
}

onBeforeUnmount(() => {
  stopPaymentMonitors()
})

async function confirmOrder() {
  errorMessage.value = ''

  if (!auth.isAuthenticated && guestName.value.trim().length < 2) {
    errorMessage.value = 'Vui lòng nhập tên khách hàng (ít nhất 2 ký tự).'
    return
  }

  isSubmitting.value = true

  try {
    const { data } = await ordersApi.create(
      {
        ...(!auth.isAuthenticated ? { customer_name: guestName.value.trim() } : {}),
        ...(orderType.value === 'dine_in' && tableStore.activeTable
          ? { table_code: tableStore.activeTable.code }
          : {}),
        payment_method: paymentMethod.value,
        items: cart.items.map((item) => ({
          drink_id: item.drink_id,
          quantity: item.quantity,
          size: item.size || 'S',
          serving_temperature: item.serving_temperature,
          sugar_level: item.sugar_level,
          ice_level: item.serving_temperature === 'hot' ? 'no_ice' : item.ice_level,
          topping_ids: (item.toppings ?? []).map((t) => t.id),
          note: item.note || null,
        })),
        order_type: orderType.value,
        occasion: note.value.trim() || null,
        ...(recStore.coordinates
          ? { lat: recStore.coordinates.lat, lon: recStore.coordinates.lon }
          : {}),
      },
      { idempotencyKey: idempotencyKey.value },
    )
    lastOrder.value = data.data
    cart.clear()

    if (
      lastOrder.value?.payment_method === 'online_qr' &&
      lastOrder.value?.payment_status === 'pending_payment'
    ) {
      await enterOnlinePaymentStep(lastOrder.value)
    } else {
      step.value = 'confirmed'
    }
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

    <!-- Step: Waiting for SePay VietQR Transfer -->
    <div v-if="step === 'payment'" class="flex-1 flex items-center justify-center px-4 py-10">
      <BaseCard padding="lg" class="max-w-lg w-full flex flex-col items-center text-center gap-4">
        <div class="w-16 h-16 rounded-2xl bg-secondary text-primary flex items-center justify-center">
          <QrCode :size="32" />
        </div>
        <div>
          <h1 class="font-heading font-bold text-2xl text-foreground">Chuyển khoản VietQR · Đơn #{{ lastOrder?.id }}</h1>
          <p class="text-sm text-muted-foreground mt-1">
            Quét mã QR bằng ứng dụng ngân hàng bất kỳ, giữ nguyên nội dung chuyển khoản để hệ thống tự xác nhận qua SePay.
          </p>
        </div>

        <div class="flex flex-wrap items-center justify-center gap-2">
          <span
            class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold"
            :class="getPaymentStatusBadgeClass(lastOrder?.payment_status)"
          >
            {{ getPaymentStatusLabel(lastOrder?.payment_status) }}
          </span>
          <span
            v-if="lastOrder?.payment_status === 'pending_payment'"
            class="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 font-mono tabular-nums text-xs font-bold text-amber-800"
          >
            <Clock :size="13" />
            Hết hạn sau {{ formattedCountdown }}
          </span>
        </div>

        <div
          v-if="lastOrder?.payment_status === 'expired' || lastOrder?.payment_status === 'failed'"
          class="w-full rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 flex items-start gap-2.5 text-left"
        >
          <AlertTriangle :size="18" class="shrink-0 mt-0.5" />
          <div>
            <p class="font-bold">
              {{ lastOrder.payment_status === 'expired' ? 'Đơn đã quá hạn thanh toán 15 phút' : 'Thanh toán chưa thành công' }}
            </p>
            <p class="text-xs mt-0.5">
              Vui lòng quay lại thực đơn để đặt đơn mới nếu bạn vẫn muốn dùng món.
            </p>
          </div>
        </div>

        <template v-else-if="lastOrder?.payment?.mode === 'gateway' && lastOrder?.payment?.gateway_checkout">
          <div class="w-full rounded-2xl border border-sky-200 bg-sky-50/70 p-4 text-left flex flex-col gap-3">
            <div class="flex items-center justify-between gap-2 flex-wrap">
              <span class="inline-flex items-center gap-1.5 rounded-full bg-sky-100 px-2.5 py-0.5 text-[11px] font-bold text-sky-900">
                <QrCode :size="13" />
                {{ lastOrder.payment.gateway_checkout.environment === 'production' ? 'Cổng thanh toán SePay' : 'Cổng thanh toán SePay (Sandbox)' }}
              </span>
              <span class="font-mono text-xs font-bold text-muted-foreground">
                {{ lastOrder.payment.transaction_code }}
              </span>
            </div>

            <div class="flex items-baseline justify-between gap-2">
              <span class="text-xs text-muted-foreground">Tổng cần thanh toán</span>
              <span class="font-mono tabular-nums text-xl font-extrabold text-primary">
                {{ Number(lastOrder?.total_price ?? 0).toLocaleString('vi-VN') }}đ
              </span>
            </div>

            <p class="text-xs text-sky-900/90 leading-relaxed">
              Nhấn nút bên dưới để chuyển sang cổng thanh toán bảo mật của SePay (quét QR ngân hàng / thẻ / Napas), sau đó tự động quay về trang theo dõi đơn hàng.
            </p>

            <form
              method="POST"
              :action="lastOrder.payment.gateway_checkout.action_url"
              class="w-full"
            >
              <input
                v-for="(val, key) in lastOrder.payment.gateway_checkout.fields"
                :key="key"
                type="hidden"
                :name="key"
                :value="val ?? ''"
              />
              <BaseButton type="submit" class="w-full justify-center">
                <QrCode :size="16" />
                Thanh toán ngay qua Cổng SePay
              </BaseButton>
            </form>
          </div>
        </template>

        <template v-else>
          <div class="rounded-2xl border border-border bg-white p-4 shadow-xs flex flex-col items-center gap-2 w-full max-w-xs">
            <img
              v-if="lastOrder?.payment?.is_configured && lastOrder?.payment?.checkout_url"
              :src="lastOrder.payment.checkout_url"
              alt="Mã VietQR SePay"
              class="w-56 h-56 object-contain"
            />
            <img
              v-else-if="qrDataUrl"
              :src="qrDataUrl"
              alt="Mã QR giao dịch thử nghiệm"
              class="w-44 h-44 object-contain"
            />
            <p class="font-mono tabular-nums text-lg font-extrabold text-primary">
              {{ Number(lastOrder?.total_price ?? 0).toLocaleString('vi-VN') }}đ
            </p>
          </div>

          <div
            v-if="!lastOrder?.payment?.is_configured"
            class="w-full rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-left text-xs text-amber-900"
          >
            Chưa cấu hình thông tin Cổng thanh toán SePay hoặc tài khoản VietQR trên máy chủ. Bạn có thể bấm <strong>Giả lập thanh toán SePay</strong> trên Cổng Quản trị Local để demo tức thì.
          </div>

          <div class="w-full rounded-2xl border border-border bg-secondary/40 p-4 text-left flex flex-col gap-2.5 text-xs">
            <div v-if="lastOrder?.payment?.bank_code" class="flex items-center justify-between gap-2">
              <span class="text-muted-foreground">Ngân hàng</span>
              <span class="font-bold text-foreground">{{ lastOrder.payment.bank_code }}</span>
            </div>
            <div v-if="lastOrder?.payment?.account_number" class="flex items-center justify-between gap-2">
              <span class="text-muted-foreground">Số tài khoản</span>
              <button
                type="button"
                class="inline-flex items-center gap-1.5 font-mono font-bold text-foreground hover:text-primary cursor-pointer"
                @click="copyText('acc', lastOrder.payment.account_number)"
              >
                <span>{{ lastOrder.payment.account_number }}</span>
                <Check v-if="copiedField === 'acc'" :size="13" class="text-success" />
                <Copy v-else :size="13" />
              </button>
            </div>
            <div v-if="lastOrder?.payment?.account_name" class="flex items-center justify-between gap-2">
              <span class="text-muted-foreground">Chủ tài khoản</span>
              <span class="font-bold text-foreground">{{ lastOrder.payment.account_name }}</span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-muted-foreground">Số tiền</span>
              <button
                type="button"
                class="inline-flex items-center gap-1.5 font-mono font-bold text-primary cursor-pointer"
                @click="copyText('amount', Math.round(Number(lastOrder?.total_price ?? 0)))"
              >
                <span>{{ Number(lastOrder?.total_price ?? 0).toLocaleString('vi-VN') }}đ</span>
                <Check v-if="copiedField === 'amount'" :size="13" class="text-success" />
                <Copy v-else :size="13" />
              </button>
            </div>
            <div v-if="lastOrder?.payment?.transfer_content" class="flex items-center justify-between gap-2 pt-2 border-t border-border/70">
              <span class="text-muted-foreground">Nội dung CK</span>
              <button
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg bg-white border border-border px-2.5 py-1 font-mono font-extrabold text-primary hover:border-primary cursor-pointer"
                @click="copyText('code', lastOrder.payment.transfer_content)"
              >
                <span>{{ lastOrder.payment.transfer_content }}</span>
                <Check v-if="copiedField === 'code'" :size="13" class="text-success" />
                <Copy v-else :size="13" />
              </button>
            </div>
          </div>
        </template>

        <div class="w-full flex flex-col gap-3 mt-1">
          <BaseButton variant="secondary" :disabled="isCheckingPayment" @click="refreshPaymentStatus">
            <RefreshCw :size="15" :class="{ 'animate-spin': isCheckingPayment }" />
            {{ isCheckingPayment ? 'Đang kiểm tra…' : 'Kiểm tra trạng thái thanh toán' }}
          </BaseButton>

          <BaseButton v-if="lastOrder?.tracking_token" variant="ghost" @click="goToLiveTracking">
            <Radio :size="15" />
            Mở trang theo dõi đơn hàng
          </BaseButton>

          <BaseButton variant="ghost" @click="goHome">
            Về trang chủ
          </BaseButton>
        </div>
      </BaseCard>
    </div>

    <!-- Step: Confirmed -->
    <div v-else-if="step === 'confirmed'" class="flex-1 flex items-center justify-center px-4 py-16">
      <BaseCard padding="lg" class="max-w-md w-full flex flex-col items-center text-center">
        <div class="w-20 h-20 bg-success-bg rounded-full flex items-center justify-center mb-6">
          <CheckCircle2 :size="40" class="text-success" />
        </div>
        <h2 class="font-heading font-bold text-2xl text-foreground mb-2">
          {{ lastOrder?.payment_status === 'paid' && lastOrder?.payment_method === 'online_qr' ? 'Thanh toán VietQR thành công!' : 'Đặt hàng thành công!' }}
        </h2>
        <p class="text-sm text-muted-foreground leading-relaxed mb-3">
          Đơn hàng của bạn đã được ghi nhận và chuyển tới quầy pha chế.
        </p>
        <p class="text-sm text-muted-foreground mb-1">
          Mã đơn <span class="font-mono font-semibold text-foreground">#{{ lastOrder?.id }}</span>
        </p>
        <div class="flex items-center justify-center gap-2 flex-wrap mb-2">
          <span class="text-xs font-semibold px-2.5 py-1 rounded-full bg-secondary text-secondary-foreground">
            {{ getPaymentMethodLabel(lastOrder?.payment_method) }}
          </span>
          <span
            class="text-xs font-semibold px-2.5 py-1 rounded-full"
            :class="getPaymentStatusBadgeClass(lastOrder?.payment_status)"
          >
            {{ getPaymentStatusLabel(lastOrder?.payment_status) }}
          </span>
        </div>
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

    <!-- Step: Form -->
    <div v-else class="max-w-[1200px] w-full mx-auto px-4 md:px-6 py-8 flex flex-col md:flex-row gap-6">
      <div class="flex-1 w-full flex flex-col gap-5">
        <BaseCard>
          <SectionHeader :number="1" title="Món đã chọn" />
          <div class="flex flex-col gap-4">
            <div
              v-for="(item, index) in cart.items"
              :key="item.cart_key || index"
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
                  <div class="flex items-center gap-2 flex-wrap">
                    <p class="text-sm font-semibold text-foreground truncate">{{ item.name }}</p>
                    <span class="rounded-md bg-secondary px-2 py-0.5 text-[11px] font-bold text-primary">
                      Size {{ item.size || 'S' }}
                    </span>
                  </div>
                  <div v-if="item.toppings?.length" class="flex flex-wrap gap-1 mt-1">
                    <span
                      v-for="topping in item.toppings"
                      :key="topping.id"
                      class="rounded-full bg-amber-50 border border-amber-200/80 px-2 py-0.5 text-[10px] font-semibold text-amber-900"
                    >
                      + {{ topping.name }} ({{ Number(topping.price).toLocaleString('vi-VN') }}đ)
                    </span>
                  </div>
                  <p class="font-mono tabular-nums text-sm text-primary font-bold mt-1">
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
                  v-if="item.size_options?.length"
                  :value="item.size"
                  aria-label="Chọn kích cỡ"
                  class="min-w-[120px] text-xs border border-border rounded-lg px-2.5 py-2 bg-input-background text-foreground outline-none focus:ring-2 focus:ring-primary/30"
                  @change="cart.updateItemSize(index, $event.target.value)"
                >
                  <option v-for="opt in item.size_options" :key="opt.value" :value="opt.value">
                    {{ opt.label }} ({{ opt.surcharge > 0 ? `+${opt.surcharge.toLocaleString('vi-VN')}đ` : 'chuẩn' }})
                  </option>
                </select>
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
                    {{ opt.label }}
                  </option>
                </select>
                <span
                  v-if="item.serving_temperature === 'hot'"
                  class="text-xs font-semibold px-3 py-2 rounded-lg bg-amber-50 border border-amber-200/80 text-amber-900"
                >
                  Dùng nóng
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
                <p class="font-mono tabular-nums text-xs font-bold text-primary mt-0.5">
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
          <SectionHeader :number="5" title="Phương thức thanh toán" />
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <button
              v-for="opt in PAYMENT_METHOD_OPTIONS"
              :key="opt.value"
              type="button"
              class="flex items-start gap-3 p-4 rounded-xl border-2 text-left transition-all cursor-pointer"
              :class="
                paymentMethod === opt.value
                  ? 'border-primary bg-secondary text-foreground shadow-2xs'
                  : 'border-border bg-card text-muted-foreground hover:border-accent'
              "
              @click="paymentMethod = opt.value"
            >
              <span
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl"
                :class="paymentMethod === opt.value ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'"
              >
                <Banknote v-if="opt.value === 'cash'" :size="18" />
                <QrCode v-else :size="18" />
              </span>
              <span class="min-w-0">
                <span class="block text-sm font-bold text-foreground">{{ opt.label }}</span>
                <span class="block text-xs text-muted-foreground mt-0.5">{{ opt.description }}</span>
              </span>
            </button>
          </div>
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
            <div v-for="(item, index) in cart.items" :key="item.cart_key || index" class="flex items-center gap-3">
              <DrinkThumbnail
                :image-url="item.image_url"
                :category="item.category"
                :name="item.name"
              />
              <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-foreground truncate">{{ item.name }}</p>
                <p class="text-xs text-muted-foreground mt-0.5 truncate">
                  x{{ item.quantity }} · Size {{ item.size || 'S' }}
                  <template v-if="item.toppings?.length">
                    · {{ item.toppings.length }} topping
                  </template>
                </p>
              </div>
              <span class="font-mono tabular-nums text-sm font-bold text-primary shrink-0">
                {{ (item.price * item.quantity).toLocaleString('vi-VN') }}đ
              </span>
            </div>
          </div>

          <div class="px-6 py-4 border-t border-border bg-muted/40">
            <div class="flex justify-between text-base font-bold text-foreground">
              <span>Tổng cộng</span>
              <span class="font-mono tabular-nums text-primary text-xl">{{ cart.totalPrice.toLocaleString('vi-VN') }}đ</span>
            </div>
          </div>

          <div class="px-6 py-5 flex flex-col gap-3">
            <p v-if="errorMessage" role="alert" class="text-sm text-destructive bg-destructive-bg rounded-xl px-3.5 py-2.5">
              {{ errorMessage }}
            </p>
            <BaseButton :disabled="isSubmitting" @click="confirmOrder">
              <ShoppingBag :size="16" />
              {{
                isSubmitting
                  ? 'Đang xử lý…'
                  : paymentMethod === 'online_qr'
                    ? 'Đặt hàng & Tạo mã VietQR'
                    : 'Xác nhận đặt hàng'
              }}
            </BaseButton>
          </div>
        </BaseCard>
      </aside>
    </div>
  </div>
</template>
