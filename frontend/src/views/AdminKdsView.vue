<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
  BellRing,
  CheckCircle2,
  ChefHat,
  Clock,
  Flame,
  MapPin,
  RefreshCw,
  ShoppingBag,
  Snowflake,
  Volume2,
  VolumeX,
  Wifi,
  WifiOff,
  XCircle,
} from 'lucide-vue-next'
import { adminKdsApi, adminOrdersApi } from '@/services/adminApi'
import { echoConnectionState, getEcho, playKdsChime } from '@/services/echo'
import {
  getIceLabel,
  getPaymentStatusBadgeClass,
  getPaymentStatusLabel,
} from '@/constants/drinkOptions'
import AdminNavbar from '@/components/layout/AdminNavbar.vue'

const SOUND_STORAGE_KEY = 'smart_drink_kds_sound'

const orders = ref([])
const isLoading = ref(true)
const errorMessage = ref('')
const updatingId = ref(null)
const serverClockOffsetMs = ref(0)
const nowTickMs = ref(Date.now())
const lastSyncedAt = ref(null)
const soundEnabled = ref(localStorage.getItem(SOUND_STORAGE_KEY) !== 'false')

let tickTimer = null
let fallbackTimer = null
let adminChannel = null
let createdHandler = null
let updatedHandler = null

const connectionBadge = computed(() => {
  if (echoConnectionState.value === 'connected') {
    return {
      label: 'Live',
      classes: 'border-emerald-200 bg-emerald-50 text-emerald-800',
      dot: 'bg-emerald-500 animate-pulse',
      icon: Wifi,
    }
  }
  if (echoConnectionState.value === 'connecting' || echoConnectionState.value === 'reconnecting') {
    return {
      label: 'Đang kết nối lại',
      classes: 'border-amber-200 bg-amber-50 text-amber-800',
      dot: 'bg-amber-500',
      icon: Wifi,
    }
  }
  return {
    label: 'Mất kết nối (Polling 15s)',
    classes: 'border-rose-200 bg-rose-50 text-rose-800',
    dot: 'bg-rose-500',
    icon: WifiOff,
  }
})

const pendingOrders = computed(() =>
  orders.value
    .filter((order) => order.status === 'pending')
    .slice()
    .sort((a, b) => new Date(a.created_at) - new Date(b.created_at)),
)

const confirmedOrders = computed(() =>
  orders.value
    .filter((order) => order.status === 'confirmed')
    .slice()
    .sort((a, b) => new Date(a.created_at) - new Date(b.created_at)),
)

const recentDoneOrders = computed(() => {
  const cutoff = nowTickMs.value + serverClockOffsetMs.value - 30 * 60 * 1000
  return orders.value
    .filter((order) => order.status === 'done' && new Date(order.updated_at).getTime() >= cutoff)
    .slice()
    .sort((a, b) => new Date(b.updated_at) - new Date(a.updated_at))
})

function elapsedSeconds(isoTime) {
  const createdMs = new Date(isoTime).getTime()
  const adjustedNow = nowTickMs.value + serverClockOffsetMs.value
  return Math.max(0, Math.floor((adjustedNow - createdMs) / 1000))
}

function formatWaitDuration(isoTime) {
  const totalSec = elapsedSeconds(isoTime)
  const mins = Math.floor(totalSec / 60)
  const secs = totalSec % 60
  return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`
}

function pendingUrgencyClass(isoTime) {
  const mins = elapsedSeconds(isoTime) / 60
  if (mins >= 10) return 'border-t-4 border-t-rose-600'
  if (mins >= 5) return 'border-t-4 border-t-amber-500'
  return 'border-t-4 border-t-emerald-500'
}

function pendingTimerBadgeClass(isoTime) {
  const mins = elapsedSeconds(isoTime) / 60
  if (mins >= 10) return 'bg-rose-50 text-rose-700 border-rose-200'
  if (mins >= 5) return 'bg-amber-50 text-amber-800 border-amber-200'
  return 'bg-emerald-50 text-emerald-700 border-emerald-200'
}

function toggleSound() {
  soundEnabled.value = !soundEnabled.value
  localStorage.setItem(SOUND_STORAGE_KEY, String(soundEnabled.value))
  if (soundEnabled.value) {
    playKdsChime()
  }
}

function upsertOrder(incoming) {
  if (!incoming?.id) return
  if (incoming.status === 'cancelled') {
    orders.value = orders.value.filter((item) => item.id !== incoming.id)
    return
  }

  const index = orders.value.findIndex((item) => item.id === incoming.id)
  if (index === -1) {
    orders.value = [incoming, ...orders.value]
  } else {
    const next = [...orders.value]
    next[index] = incoming
    orders.value = next
  }
}

async function loadKdsOrders({ silent = false } = {}) {
  if (!silent) isLoading.value = true
  errorMessage.value = ''

  try {
    const { data } = await adminKdsApi.list()
    orders.value = data.data ?? []
    if (data.meta?.server_time) {
      serverClockOffsetMs.value = new Date(data.meta.server_time).getTime() - Date.now()
    }
    lastSyncedAt.value = new Date()
  } catch {
    errorMessage.value = 'Không tải được danh sách đơn cho màn hình pha chế.'
  } finally {
    isLoading.value = false
  }
}

async function advanceOrder(order, targetStatus) {
  updatingId.value = order.id
  errorMessage.value = ''

  try {
    const { data } = await adminOrdersApi.updateStatus(order.id, targetStatus)
    upsertOrder(data.data)
    lastSyncedAt.value = new Date()
  } catch (error) {
    errorMessage.value = error.response?.data?.message || 'Không thể cập nhật trạng thái đơn.'
  } finally {
    updatingId.value = null
  }
}

function teardownRealtime() {
  if (adminChannel && createdHandler) {
    adminChannel.stopListening('.order.created', createdHandler)
  }
  if (adminChannel && updatedHandler) {
    adminChannel.stopListening('.order.status.updated', updatedHandler)
  }
  adminChannel = null
  createdHandler = null
  updatedHandler = null
}

function setupRealtime() {
  teardownRealtime()
  const echo = getEcho()
  if (!echo) return

  adminChannel = echo.private('admin.orders')
  createdHandler = (payload) => {
    if (!payload?.order) return
    const alreadyExists = orders.value.some((item) => item.id === payload.order.id)
    upsertOrder(payload.order)
    lastSyncedAt.value = new Date()
    if (!alreadyExists && payload.order.status === 'pending' && soundEnabled.value) {
      playKdsChime()
    }
  }
  updatedHandler = (payload) => {
    if (!payload?.order) return
    upsertOrder(payload.order)
    lastSyncedAt.value = new Date()
  }

  adminChannel.listen('.order.created', createdHandler)
  adminChannel.listen('.order.status.updated', updatedHandler)
}

function syncFallbackPolling() {
  window.clearInterval(fallbackTimer)
  fallbackTimer = null
  if (echoConnectionState.value !== 'connected') {
    fallbackTimer = window.setInterval(() => {
      void loadKdsOrders({ silent: true })
    }, 15_000)
  }
}

watch(echoConnectionState, syncFallbackPolling)

onMounted(() => {
  void loadKdsOrders()
  setupRealtime()
  syncFallbackPolling()
  tickTimer = window.setInterval(() => {
    nowTickMs.value = Date.now()
  }, 1000)
})

onBeforeUnmount(() => {
  window.clearInterval(tickTimer)
  window.clearInterval(fallbackTimer)
  teardownRealtime()
})
</script>

<template>
  <div class="min-h-screen bg-slate-50 flex flex-col">
    <AdminNavbar />

    <main class="max-w-[1800px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-5 flex flex-col gap-4">
      <!-- Telemetry Toolbar (Density 8/10) -->
      <header class="rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-xs flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3 min-w-0">
          <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-900 text-white">
            <ChefHat :size="20" />
          </span>
          <div>
            <div class="flex items-center gap-2 flex-wrap">
              <h1 class="font-heading font-bold text-lg sm:text-xl text-slate-900">
                Màn hình Pha chế (Barista KDS)
              </h1>
              <span
                class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-bold"
                :class="connectionBadge.classes"
              >
                <span class="h-2 w-2 rounded-full" :class="connectionBadge.dot" />
                <component :is="connectionBadge.icon" :size="12" />
                <span>{{ connectionBadge.label }}</span>
              </span>
            </div>
            <p class="text-xs text-slate-500 mt-0.5">
              Tự động nhận đơn từ quét QR tại bàn và đặt món trực tuyến
              <span v-if="lastSyncedAt" class="font-mono tabular-nums">
                · Đồng bộ {{ lastSyncedAt.toLocaleTimeString('vi-VN') }}
              </span>
            </p>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-xs font-semibold transition-colors cursor-pointer"
            :class="
              soundEnabled
                ? 'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100'
                : 'border-slate-200 bg-slate-100 text-slate-600 hover:bg-slate-200'
            "
            @click="toggleSound"
          >
            <Volume2 v-if="soundEnabled" :size="15" />
            <VolumeX v-else :size="15" />
            <span>{{ soundEnabled ? 'Chuông báo: Bật' : 'Chuông báo: Tắt' }}</span>
          </button>

          <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-primary/40 hover:text-primary transition-colors cursor-pointer"
            @click="playKdsChime()"
          >
            <BellRing :size="14" />
            <span>Thử chuông</span>
          </button>

          <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:border-primary/40 hover:text-primary transition-colors cursor-pointer"
            @click="loadKdsOrders({ silent: true })"
          >
            <RefreshCw :size="14" />
            <span>Làm mới</span>
          </button>
        </div>
      </header>

      <p
        v-if="errorMessage"
        role="alert"
        class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm font-medium text-rose-800"
      >
        {{ errorMessage }}
      </p>

      <p v-if="isLoading" class="text-sm text-slate-500 py-8 text-center">Đang tải hàng đợi pha chế…</p>

      <!-- 3-Column Kanban Board -->
      <div v-else class="grid grid-cols-1 lg:grid-cols-3 gap-4 items-start">
        <!-- Column 1: Pending -->
        <section class="rounded-2xl border border-slate-200 bg-white/90 p-3 flex flex-col gap-3">
          <div class="flex items-center justify-between px-1 py-1 border-b border-slate-100">
            <div class="flex items-center gap-2">
              <span class="h-2.5 w-2.5 rounded-full bg-amber-500" />
              <h2 class="font-heading font-bold text-sm uppercase tracking-wide text-slate-800">
                Chờ xác nhận
              </h2>
            </div>
            <span class="font-mono tabular-nums rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-bold text-amber-900">
              {{ pendingOrders.length }}
            </span>
          </div>

          <p v-if="pendingOrders.length === 0" class="py-10 text-center text-xs text-slate-400">
            Chưa có đơn mới chờ nhận.
          </p>

          <article
            v-for="order in pendingOrders"
            :key="order.id"
            class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-xs flex flex-col gap-3"
            :class="pendingUrgencyClass(order.created_at)"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="font-mono text-base font-extrabold text-slate-900">#{{ order.id }}</span>
                  <span
                    v-if="order.table_label"
                    class="inline-flex items-center gap-1 rounded-lg bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-900"
                  >
                    <MapPin :size="12" />
                    {{ order.table_label }}
                  </span>
                  <span
                    v-else
                    class="inline-flex items-center gap-1 rounded-lg bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700"
                  >
                    <ShoppingBag :size="12" />
                    {{ order.context_snapshot?.order_type === 'dine_in' ? 'Tại quán' : 'Mang đi' }}
                  </span>
                  <span
                    class="rounded-md px-2 py-0.5 text-[11px] font-bold"
                    :class="getPaymentStatusBadgeClass(order.payment_status)"
                  >
                    {{ order.payment_method === 'online_qr' ? 'SePay VietQR' : 'Tiền mặt' }} · {{ getPaymentStatusLabel(order.payment_status) }}
                  </span>
                </div>
                <p class="text-xs text-slate-600 mt-1 truncate font-medium">
                  {{ order.customer_name || order.user?.name || 'Khách tại quán' }}
                </p>
              </div>

              <span
                class="inline-flex items-center gap-1 rounded-lg border px-2 py-1 font-mono tabular-nums text-xs font-bold shrink-0"
                :class="pendingTimerBadgeClass(order.created_at)"
              >
                <Clock :size="12" />
                {{ formatWaitDuration(order.created_at) }}
              </span>
            </div>

            <p
              v-if="order.context_snapshot?.occasion"
              class="rounded-lg border border-dashed border-amber-300 bg-amber-50/70 px-2.5 py-1.5 text-xs font-semibold text-amber-900"
            >
              Ghi chú đơn: {{ order.context_snapshot.occasion }}
            </p>

            <ul class="divide-y divide-slate-100 border-t border-slate-100 pt-1">
              <li v-for="item in order.items" :key="item.id" class="py-2 first:pt-1 last:pb-0">
                <div class="flex items-baseline gap-2 flex-wrap">
                  <span class="font-mono text-sm font-extrabold text-primary">{{ item.quantity }}×</span>
                  <span class="text-sm font-bold text-slate-900">{{ item.drink_name }}</span>
                  <span class="rounded bg-slate-900 px-1.5 py-0.5 font-mono text-[11px] font-bold text-white">
                    Size {{ item.size || 'S' }}
                  </span>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-600 pl-6">
                  <span class="inline-flex items-center gap-1 font-medium">
                    <Flame v-if="item.serving_temperature === 'hot'" :size="12" class="text-amber-600" />
                    <Snowflake v-else :size="12" class="text-sky-600" />
                    {{ item.serving_temperature === 'hot' ? 'Dùng nóng' : getIceLabel(item.ice_level) }}
                  </span>
                  <span>· {{ item.sugar_level }}% đường</span>
                </div>
                <p
                  v-if="item.toppings_snapshot?.length"
                  class="mt-1 pl-6 text-xs font-semibold text-amber-900"
                >
                  + {{ item.toppings_snapshot.map((t) => t.name).join(', ') }}
                </p>
                <p v-if="item.note" class="mt-1 pl-6 text-xs font-bold text-rose-700">
                  Lưu ý: {{ item.note }}
                </p>
              </li>
            </ul>

            <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                :disabled="updatingId === order.id"
                class="flex-1 min-h-12 rounded-xl bg-primary hover:bg-primary-hover text-primary-foreground font-semibold text-sm inline-flex items-center justify-center gap-2 transition-colors disabled:opacity-60 cursor-pointer"
                @click="advanceOrder(order, 'confirmed')"
              >
                <ChefHat :size="17" />
                <span>{{ updatingId === order.id ? 'Đang nhận…' : 'Nhận đơn & Pha' }}</span>
              </button>
              <button
                type="button"
                title="Huỷ đơn"
                aria-label="Huỷ đơn"
                :disabled="updatingId === order.id"
                class="min-h-12 px-3 rounded-xl border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 transition-colors disabled:opacity-60 cursor-pointer"
                @click="advanceOrder(order, 'cancelled')"
              >
                <XCircle :size="18" />
              </button>
            </div>
          </article>
        </section>

        <!-- Column 2: Confirmed / In Progress -->
        <section class="rounded-2xl border border-slate-200 bg-white/90 p-3 flex flex-col gap-3">
          <div class="flex items-center justify-between px-1 py-1 border-b border-slate-100">
            <div class="flex items-center gap-2">
              <span class="h-2.5 w-2.5 rounded-full bg-blue-600" />
              <h2 class="font-heading font-bold text-sm uppercase tracking-wide text-slate-800">
                Đang pha chế
              </h2>
            </div>
            <span class="font-mono tabular-nums rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-bold text-blue-900">
              {{ confirmedOrders.length }}
            </span>
          </div>

          <p v-if="confirmedOrders.length === 0" class="py-10 text-center text-xs text-slate-400">
            Chưa có đơn nào đang pha chế.
          </p>

          <article
            v-for="order in confirmedOrders"
            :key="order.id"
            class="rounded-xl border border-slate-200 border-t-4 border-t-blue-600 bg-white p-3.5 shadow-xs flex flex-col gap-3"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="font-mono text-base font-extrabold text-slate-900">#{{ order.id }}</span>
                  <span
                    v-if="order.table_label"
                    class="inline-flex items-center gap-1 rounded-lg bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-900"
                  >
                    <MapPin :size="12" />
                    {{ order.table_label }}
                  </span>
                  <span
                    v-else
                    class="inline-flex items-center gap-1 rounded-lg bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700"
                  >
                    <ShoppingBag :size="12" />
                    {{ order.context_snapshot?.order_type === 'dine_in' ? 'Tại quán' : 'Mang đi' }}
                  </span>
                  <span
                    class="rounded-md px-2 py-0.5 text-[11px] font-bold"
                    :class="getPaymentStatusBadgeClass(order.payment_status)"
                  >
                    {{ order.payment_method === 'online_qr' ? 'SePay VietQR' : 'Tiền mặt' }} · {{ getPaymentStatusLabel(order.payment_status) }}
                  </span>
                </div>
                <p class="text-xs text-slate-600 mt-1 truncate font-medium">
                  {{ order.customer_name || order.user?.name || 'Khách tại quán' }}
                </p>
              </div>

              <span class="inline-flex items-center gap-1 rounded-lg border border-blue-200 bg-blue-50 px-2 py-1 font-mono tabular-nums text-xs font-bold text-blue-800 shrink-0">
                <Clock :size="12" />
                {{ formatWaitDuration(order.created_at) }}
              </span>
            </div>

            <p
              v-if="order.context_snapshot?.occasion"
              class="rounded-lg border border-dashed border-slate-300 bg-slate-50 px-2.5 py-1.5 text-xs font-semibold text-slate-800"
            >
              Ghi chú đơn: {{ order.context_snapshot.occasion }}
            </p>

            <ul class="divide-y divide-slate-100 border-t border-slate-100 pt-1">
              <li v-for="item in order.items" :key="item.id" class="py-2 first:pt-1 last:pb-0">
                <div class="flex items-baseline gap-2 flex-wrap">
                  <span class="font-mono text-sm font-extrabold text-blue-700">{{ item.quantity }}×</span>
                  <span class="text-sm font-bold text-slate-900">{{ item.drink_name }}</span>
                  <span class="rounded bg-slate-900 px-1.5 py-0.5 font-mono text-[11px] font-bold text-white">
                    Size {{ item.size || 'S' }}
                  </span>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-600 pl-6">
                  <span class="inline-flex items-center gap-1 font-medium">
                    <Flame v-if="item.serving_temperature === 'hot'" :size="12" class="text-amber-600" />
                    <Snowflake v-else :size="12" class="text-sky-600" />
                    {{ item.serving_temperature === 'hot' ? 'Dùng nóng' : getIceLabel(item.ice_level) }}
                  </span>
                  <span>· {{ item.sugar_level }}% đường</span>
                </div>
                <p
                  v-if="item.toppings_snapshot?.length"
                  class="mt-1 pl-6 text-xs font-semibold text-amber-900"
                >
                  + {{ item.toppings_snapshot.map((t) => t.name).join(', ') }}
                </p>
                <p v-if="item.note" class="mt-1 pl-6 text-xs font-bold text-rose-700">
                  Lưu ý: {{ item.note }}
                </p>
              </li>
            </ul>

            <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                :disabled="updatingId === order.id"
                class="flex-1 min-h-12 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-sm inline-flex items-center justify-center gap-2 transition-colors disabled:opacity-60 cursor-pointer"
                @click="advanceOrder(order, 'done')"
              >
                <CheckCircle2 :size="17" />
                <span>{{ updatingId === order.id ? 'Đang cập nhật…' : 'Hoàn tất món' }}</span>
              </button>
              <button
                type="button"
                title="Huỷ đơn"
                aria-label="Huỷ đơn"
                :disabled="updatingId === order.id"
                class="min-h-12 px-3 rounded-xl border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 transition-colors disabled:opacity-60 cursor-pointer"
                @click="advanceOrder(order, 'cancelled')"
              >
                <XCircle :size="18" />
              </button>
            </div>
          </article>
        </section>

        <!-- Column 3: Recently Done (30 min) -->
        <section class="rounded-2xl border border-slate-200 bg-white/90 p-3 flex flex-col gap-3">
          <div class="flex items-center justify-between px-1 py-1 border-b border-slate-100">
            <div class="flex items-center gap-2">
              <span class="h-2.5 w-2.5 rounded-full bg-emerald-600" />
              <h2 class="font-heading font-bold text-sm uppercase tracking-wide text-slate-800">
                Vừa hoàn tất (30 phút)
              </h2>
            </div>
            <span class="font-mono tabular-nums rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-bold text-emerald-900">
              {{ recentDoneOrders.length }}
            </span>
          </div>

          <p v-if="recentDoneOrders.length === 0" class="py-10 text-center text-xs text-slate-400">
            Chưa có đơn hoàn tất trong 30 phút gần nhất.
          </p>

          <article
            v-for="order in recentDoneOrders"
            :key="order.id"
            class="rounded-xl border border-slate-200 bg-slate-50/70 p-3 flex flex-col gap-2"
          >
            <div class="flex items-center justify-between gap-2">
              <div class="flex items-center gap-2 flex-wrap">
                <span class="font-mono text-sm font-bold text-slate-800">#{{ order.id }}</span>
                <span
                  v-if="order.table_label"
                  class="inline-flex items-center gap-1 rounded-lg bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-900"
                >
                  <MapPin :size="11" />
                  {{ order.table_label }}
                </span>
                <span class="text-xs font-medium text-slate-600 truncate">
                  {{ order.customer_name || order.user?.name }}
                </span>
              </div>
              <span class="font-mono tabular-nums text-[11px] font-semibold text-emerald-700">
                {{ new Date(order.updated_at).toLocaleTimeString('vi-VN') }}
              </span>
            </div>

            <p class="text-xs text-slate-600">
              {{ order.items.map((item) => `${item.quantity}× ${item.drink_name} (${item.size || 'S'})`).join(' · ') }}
            </p>
          </article>
        </section>
      </div>
    </main>
  </div>
</template>
