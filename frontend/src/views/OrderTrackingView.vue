<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft,
  CheckCircle2,
  ChefHat,
  Clock,
  Coffee,
  Flame,
  MapPin,
  RefreshCw,
  ShoppingBag,
  Snowflake,
  Wifi,
  WifiOff,
  XCircle,
} from 'lucide-vue-next'
import { ordersApi } from '@/services/api'
import { echoConnectionState, getEcho } from '@/services/echo'
import {
  getIceLabel,
  getPaymentMethodLabel,
  getPaymentStatusBadgeClass,
  getPaymentStatusLabel,
} from '@/constants/drinkOptions'
import AppNavbar from '@/components/layout/AppNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseButton from '@/components/ui/BaseButton.vue'

const route = useRoute()
const router = useRouter()

const order = ref(null)
const isLoading = ref(true)
const errorMessage = ref('')
const paymentNotice = ref(null)
const lastUpdatedAt = ref(null)

let fallbackTimer = null
let activeToken = ''

const steps = [
  { key: 'pending', label: 'Chờ xác nhận', description: 'Đơn đã gửi tới quầy pha chế', icon: Clock },
  { key: 'confirmed', label: 'Đang pha chế', description: 'Barista đang chuẩn bị đồ uống', icon: ChefHat },
  { key: 'done', label: 'Hoàn tất', description: 'Đồ uống đã sẵn sàng phục vụ', icon: CheckCircle2 },
]

const currentStepIndex = computed(() => {
  const status = order.value?.status
  if (status === 'confirmed') return 1
  if (status === 'done') return 2
  return 0
})

const connectionBadge = computed(() => {
  if (echoConnectionState.value === 'connected') {
    return {
      label: 'Live WebSocket',
      classes: 'border-emerald-200 bg-emerald-50 text-emerald-800',
      dotClass: 'bg-emerald-500',
      icon: Wifi,
    }
  }
  if (echoConnectionState.value === 'reconnecting' || echoConnectionState.value === 'connecting') {
    return {
      label: 'Đang kết nối lại',
      classes: 'border-amber-200 bg-amber-50 text-amber-800',
      dotClass: 'bg-amber-500',
      icon: Wifi,
    }
  }
  return {
    label: 'Cập nhật dự phòng (15s)',
    classes: 'border-border bg-secondary text-muted-foreground',
    dotClass: 'bg-muted-foreground',
    icon: WifiOff,
  }
})

async function loadOrder({ silent = false } = {}) {
  const token = String(route.params.token || '').trim()
  if (!token) {
    errorMessage.value = 'Liên kết theo dõi đơn hàng không hợp lệ.'
    isLoading.value = false
    return
  }

  if (!silent) isLoading.value = true
  errorMessage.value = ''

  try {
    const { data } = await ordersApi.track(token)
    order.value = data.data
    lastUpdatedAt.value = new Date()
  } catch {
    order.value = null
    errorMessage.value = 'Không tìm thấy đơn hàng hoặc mã theo dõi không còn hiệu lực.'
  } finally {
    isLoading.value = false
  }
}

function unsubscribeTrackChannel() {
  const echo = getEcho()
  if (echo && activeToken) {
    echo.leave(`order.track.${activeToken}`)
  }
  activeToken = ''
}

function subscribeTrackChannel(token) {
  unsubscribeTrackChannel()
  const echo = getEcho()
  if (!echo || !token) return

  activeToken = token
  echo.channel(`order.track.${token}`).listen('.order.status.updated', (payload) => {
    if (!payload?.order) return
    order.value = {
      ...payload.order,
      order_type: payload.order.context_snapshot?.order_type ?? order.value?.order_type ?? null,
      occasion: payload.order.context_snapshot?.occasion ?? order.value?.occasion ?? null,
    }
    lastUpdatedAt.value = new Date()
  })
}

function syncFallbackPolling() {
  window.clearInterval(fallbackTimer)
  fallbackTimer = null

  if (!order.value || order.value.status === 'done' || order.value.status === 'cancelled') {
    return
  }

  if (echoConnectionState.value !== 'connected') {
    fallbackTimer = window.setInterval(() => {
      void loadOrder({ silent: true })
    }, 15_000)
  }
}

watch(echoConnectionState, syncFallbackPolling)

watch(
  () => order.value?.status,
  () => {
    syncFallbackPolling()
  },
)

watch(
  () => route.params.token,
  async (nextToken) => {
    const token = String(nextToken || '').trim()
    await loadOrder()
    if (order.value) {
      subscribeTrackChannel(token)
      syncFallbackPolling()
    }
  },
)

async function applyPaymentReturnQuery(token) {
  const paymentQuery = String(route.query.payment || '').toLowerCase()
  if (!paymentQuery || !order.value) return

  if (paymentQuery === 'cancel') {
    paymentNotice.value = {
      tone: 'warning',
      text: 'Bạn đã hủy thao tác trên cổng SePay. Bạn có thể nhấn thanh toán lại bên dưới trước khi đơn hết hạn.',
    }
    return
  }

  if (paymentQuery === 'error') {
    paymentNotice.value = {
      tone: 'warning',
      text: 'Giao dịch trên cổng SePay chưa thành công. Vui lòng thử lại hoặc kiểm tra trạng thái đơn.',
    }
    return
  }

  if (paymentQuery === 'success') {
    if (order.value.payment_status === 'paid') {
      paymentNotice.value = {
        tone: 'success',
        text: 'Thanh toán SePay đã được xác nhận thành công.',
      }
      return
    }

    try {
      const { data } = await ordersApi.verifyPayment(token)
      if (data?.data) {
        order.value = data.data
        lastUpdatedAt.value = new Date()
      }
      paymentNotice.value = data?.verified
        ? {
            tone: 'success',
            text: data.message || 'Đã đối soát và xác nhận thanh toán SePay thành công.',
          }
        : {
            tone: 'info',
            text: data?.message || 'Đang chờ SePay gửi IPN xác nhận thanh toán…',
          }
    } catch {
      paymentNotice.value = {
        tone: 'info',
        text: 'Đang chờ SePay xác nhận giao dịch, trang sẽ tự cập nhật ngay khi nhận IPN.',
      }
    }
  }
}

onMounted(async () => {
  const token = String(route.params.token || '').trim()
  await loadOrder()
  if (order.value) {
    await applyPaymentReturnQuery(token)
    subscribeTrackChannel(token)
    syncFallbackPolling()
  }
})

onBeforeUnmount(() => {
  window.clearInterval(fallbackTimer)
  unsubscribeTrackChannel()
})
</script>

<template>
  <div class="min-h-screen bg-background flex flex-col">
    <AppNavbar :cart-count="0" :show-cart="false" />

    <main class="max-w-3xl w-full mx-auto px-4 sm:px-6 py-8 flex flex-col gap-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <button
          type="button"
          class="inline-flex items-center gap-1.5 text-sm font-semibold text-muted-foreground hover:text-primary transition-colors cursor-pointer"
          @click="router.push({ name: 'home' })"
        >
          <ArrowLeft :size="16" />
          Quay lại menu
        </button>

        <div class="flex items-center gap-2">
          <span
            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-semibold"
            :class="connectionBadge.classes"
          >
            <span class="h-2 w-2 rounded-full" :class="connectionBadge.dotClass" />
            <component :is="connectionBadge.icon" :size="13" />
            <span>{{ connectionBadge.label }}</span>
          </span>

          <button
            type="button"
            class="inline-flex items-center gap-1 rounded-xl border border-border bg-card px-3 py-1.5 text-xs font-semibold text-foreground hover:border-primary/40 hover:text-primary transition-colors cursor-pointer"
            @click="loadOrder({ silent: true })"
          >
            <RefreshCw :size="13" />
            Làm mới
          </button>
        </div>
      </div>

      <BaseCard v-if="isLoading" padding="lg" class="text-center py-12">
        <p class="text-sm text-muted-foreground">Đang tải trạng thái đơn hàng…</p>
      </BaseCard>

      <BaseCard v-else-if="errorMessage" padding="lg" class="flex flex-col items-center text-center py-12 gap-3">
        <XCircle :size="40" class="text-destructive" />
        <p class="font-heading font-bold text-lg text-foreground">Không tìm thấy đơn hàng</p>
        <p class="text-sm text-muted-foreground max-w-md">{{ errorMessage }}</p>
        <BaseButton :full-width="false" class="mt-2" @click="router.push({ name: 'home' })">
          Về trang chủ
        </BaseButton>
      </BaseCard>

      <template v-else-if="order">
        <BaseCard padding="lg" class="flex flex-col gap-6">
          <div class="flex flex-wrap items-start justify-between gap-4 border-b border-border pb-4">
            <div class="flex flex-col gap-1.5">
              <div class="flex items-center gap-2 flex-wrap">
                <h1 class="font-heading font-bold text-xl sm:text-2xl text-foreground">
                  Đơn <span class="font-mono">#{{ order.id }}</span>
                </h1>
                <span
                  v-if="order.table_label"
                  class="inline-flex items-center gap-1 rounded-full bg-secondary px-3 py-1 text-xs font-bold text-primary"
                >
                  <MapPin :size="13" />
                  {{ order.table_label }}
                </span>
                <span
                  v-else-if="order.order_type === 'takeaway'"
                  class="inline-flex items-center gap-1 rounded-full bg-secondary px-3 py-1 text-xs font-semibold text-foreground"
                >
                  <ShoppingBag :size="13" />
                  Mang đi
                </span>
              </div>
              <p class="text-sm text-muted-foreground">
                Khách hàng: <strong class="text-foreground">{{ order.customer_name || 'Khách tại quán' }}</strong>
              </p>
              <p class="text-xs text-muted-foreground">
                Đặt lúc {{ new Date(order.created_at).toLocaleString('vi-VN') }}
                <span v-if="lastUpdatedAt"> · Cập nhật {{ lastUpdatedAt.toLocaleTimeString('vi-VN') }}</span>
              </p>
            </div>

            <div class="text-right flex flex-col items-end gap-1">
              <p class="text-xs text-muted-foreground">Tổng thanh toán</p>
              <p class="font-mono tabular-nums text-xl font-bold text-primary">
                {{ Number(order.total_price).toLocaleString('vi-VN') }}đ
              </p>
              <div class="flex items-center gap-1.5 flex-wrap justify-end">
                <span class="text-[11px] font-semibold text-muted-foreground">
                  {{ getPaymentMethodLabel(order.payment_method) }}
                </span>
                <span
                  class="rounded-full px-2.5 py-0.5 text-[11px] font-bold"
                  :class="getPaymentStatusBadgeClass(order.payment_status)"
                >
                  {{ getPaymentStatusLabel(order.payment_status) }}
                </span>
              </div>
            </div>
          </div>

          <div
            v-if="paymentNotice"
            class="rounded-2xl border px-4 py-3 text-xs font-medium"
            :class="
              paymentNotice.tone === 'success'
                ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
                : paymentNotice.tone === 'warning'
                  ? 'border-amber-200 bg-amber-50 text-amber-900'
                  : 'border-sky-200 bg-sky-50 text-sky-900'
            "
          >
            {{ paymentNotice.text }}
          </div>

          <div
            v-if="order.payment_method === 'online_qr' && order.payment_status === 'pending_payment'"
            class="rounded-2xl border border-sky-200 bg-sky-50/80 p-4 flex flex-wrap items-center justify-between gap-4"
          >
            <template v-if="order.payment?.mode === 'gateway' && order.payment?.gateway_checkout">
              <div class="min-w-0 flex-1">
                <p class="font-heading font-bold text-sm text-sky-950">Đơn đang chờ thanh toán qua Cổng SePay</p>
                <p class="text-xs text-sky-800 mt-0.5">
                  Mã đơn giao dịch:
                  <strong class="font-mono text-sky-950">{{ order.payment.transaction_code }}</strong>
                </p>
                <p class="text-xs text-sky-800 mt-1">
                  Nhấn nút bên cạnh để mở trang thanh toán SePay; hệ thống sẽ tự xác nhận và chuyển đơn sang quầy pha chế ngay khi hoàn tất.
                </p>
              </div>
              <form
                method="POST"
                :action="order.payment.gateway_checkout.action_url"
                class="shrink-0"
              >
                <input
                  v-for="(val, key) in order.payment.gateway_checkout.fields"
                  :key="key"
                  type="hidden"
                  :name="key"
                  :value="val ?? ''"
                />
                <BaseButton type="submit" size="sm">
                  Thanh toán ngay qua SePay
                </BaseButton>
              </form>
            </template>

            <template v-else>
              <div class="min-w-0 flex-1">
                <p class="font-heading font-bold text-sm text-sky-950">Đơn đang chờ chuyển khoản VietQR (SePay)</p>
                <p class="text-xs text-sky-800 mt-0.5">
                  Nội dung chuyển khoản:
                  <strong class="font-mono text-sky-950">{{ order.payment?.transfer_content || order.payment?.transaction_code }}</strong>
                  <span v-if="order.payment?.account_number"> · STK <strong class="font-mono">{{ order.payment.account_number }}</strong> ({{ order.payment.bank_code }})</span>
                </p>
                <p class="text-xs text-sky-800 mt-1">
                  Ngay sau khi chuyển đúng số tiền, hệ thống sẽ tự động xác nhận và chuyển đơn sang quầy pha chế.
                </p>
              </div>
              <img
                v-if="order.payment?.is_configured && order.payment?.checkout_url"
                :src="order.payment.checkout_url"
                alt="Mã VietQR SePay"
                class="w-24 h-24 rounded-xl border border-sky-200 bg-white p-1 object-contain shrink-0"
              />
            </template>
          </div>

          <!-- Cancelled state -->
          <div
            v-if="order.status === 'cancelled'"
            class="rounded-2xl border border-destructive/30 bg-destructive-bg p-4 flex items-center gap-3 text-destructive"
          >
            <XCircle :size="24" class="shrink-0" />
            <div>
              <p class="font-heading font-bold text-sm">Đơn hàng đã bị huỷ</p>
              <p class="text-xs mt-0.5 opacity-90">Nếu cần hỗ trợ thêm, vui lòng liên hệ trực tiếp tại quầy.</p>
            </div>
          </div>

          <!-- 3-step live progress stepper -->
          <ol v-else class="grid grid-cols-1 sm:grid-cols-3 gap-3" aria-label="Tiến trình xử lý đơn">
            <li
              v-for="(stepItem, idx) in steps"
              :key="stepItem.key"
              class="rounded-2xl border p-4 transition-colors flex flex-col gap-2"
              :class="[
                idx < currentStepIndex
                  ? 'border-emerald-200 bg-emerald-50/70'
                  : idx === currentStepIndex
                    ? 'border-primary bg-secondary/70 shadow-xs'
                    : 'border-border bg-background/60 opacity-65',
              ]"
            >
              <div class="flex items-center justify-between gap-2">
                <span
                  class="flex h-8 w-8 items-center justify-center rounded-xl"
                  :class="
                    idx <= currentStepIndex
                      ? idx === 2 && order.status === 'done'
                        ? 'bg-emerald-600 text-white'
                        : 'bg-primary text-primary-foreground'
                      : 'bg-muted text-muted-foreground'
                  "
                >
                  <component :is="stepItem.icon" :size="16" />
                </span>
                <span
                  v-if="idx === currentStepIndex && order.status !== 'done'"
                  class="rounded-full bg-primary/15 px-2.5 py-0.5 text-[11px] font-bold text-primary"
                >
                  Hiện tại
                </span>
                <span
                  v-else-if="idx < currentStepIndex || (idx === 2 && order.status === 'done')"
                  class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800"
                >
                  Xong
                </span>
              </div>
              <div>
                <p class="font-heading font-bold text-sm text-foreground">{{ stepItem.label }}</p>
                <p class="text-xs text-muted-foreground mt-0.5">{{ stepItem.description }}</p>
              </div>
            </li>
          </ol>

          <p
            v-if="order.occasion"
            class="rounded-xl border border-dashed border-border bg-muted/50 px-3.5 py-2.5 text-sm text-muted-foreground"
          >
            Ghi chú đơn: <strong class="text-foreground">{{ order.occasion }}</strong>
          </p>

          <div class="flex flex-col gap-3">
            <h2 class="font-heading font-bold text-base text-foreground">Chi tiết món đã đặt</h2>
            <ul class="divide-y divide-border rounded-2xl border border-border bg-background/50">
              <li
                v-for="item in order.items"
                :key="item.id"
                class="flex items-start justify-between gap-3 px-4 py-3"
              >
                <div class="flex items-start gap-3 min-w-0">
                  <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary">
                    <Coffee :size="16" />
                  </span>
                  <div class="min-w-0">
                    <p class="text-sm font-semibold text-foreground">
                      <span class="font-mono font-bold text-primary">{{ item.quantity }}×</span>
                      {{ item.drink_name }}
                    </p>
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                      <span v-if="item.size" class="font-semibold text-foreground">Size {{ item.size }}</span>
                      <span>{{ item.sugar_level }}% đường</span>
                      <span class="inline-flex items-center gap-1">
                        <Flame v-if="item.serving_temperature === 'hot'" :size="12" class="text-amber-600" />
                        <Snowflake v-else :size="12" class="text-sky-600" />
                        {{ item.serving_temperature === 'hot' ? 'Dùng nóng' : getIceLabel(item.ice_level) }}
                      </span>
                    </div>
                    <div v-if="item.toppings_snapshot?.length" class="mt-1 flex flex-wrap gap-1">
                      <span
                        v-for="topping in item.toppings_snapshot"
                        :key="topping.id"
                        class="rounded-full bg-amber-50 border border-amber-200/80 px-2 py-0.5 text-[10px] font-semibold text-amber-900"
                      >
                        + {{ topping.name }}
                      </span>
                    </div>
                    <p v-if="item.note" class="mt-1 text-xs font-semibold text-foreground">
                      Ghi chú: {{ item.note }}
                    </p>
                  </div>
                </div>

                <span class="font-mono tabular-nums text-sm font-bold text-primary shrink-0">
                  {{ Number(item.subtotal).toLocaleString('vi-VN') }}đ
                </span>
              </li>
            </ul>
          </div>
        </BaseCard>
      </template>
    </main>
  </div>
</template>
