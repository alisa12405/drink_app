<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import QRCode from 'qrcode'
import { Download, Edit3, MapPin, Plus, Printer, QrCode, Search, Trash2, Users } from 'lucide-vue-next'
import { adminTablesApi } from '@/services/adminApi'
import AdminNavbar from '@/components/layout/AdminNavbar.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import FormField from '@/components/ui/FormField.vue'

const publicAppUrl = (import.meta.env.VITE_PUBLIC_APP_URL || 'https://drinks.hmmh.click').replace(/\/$/, '')

const tables = ref([])
const qrDataUrls = reactive({})
const searchQuery = ref('')
const isLoading = ref(true)
const errorMessage = ref('')
const feedbackMessage = ref('')
const editingId = ref(null)
const isSaving = ref(false)
const deletingId = ref(null)
const printTargetId = ref(null)

const form = reactive({
  code: '',
  name: '',
  capacity: 4,
  is_active: true,
})

const filteredTables = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return tables.value
  return tables.value.filter(
    (table) => table.code.toLowerCase().includes(q) || table.name.toLowerCase().includes(q),
  )
})

const activeCount = computed(() => tables.value.filter((table) => table.is_active).length)
const busyTablesCount = computed(() =>
  tables.value.filter((table) => (table.active_orders_count ?? 0) > 0).length,
)

const tablesToPrint = computed(() => {
  if (printTargetId.value !== null) {
    return tables.value.filter((table) => table.id === printTargetId.value)
  }
  return tables.value.filter((table) => table.is_active)
})

function qrUrlFor(code) {
  return `${publicAppUrl}/?table=${encodeURIComponent(code)}`
}

async function generateQrForTables(list) {
  await Promise.all(
    list.map(async (table) => {
      try {
        qrDataUrls[table.code] = await QRCode.toDataURL(qrUrlFor(table.code), {
          width: 320,
          margin: 2,
          color: { dark: '#3F2A1D', light: '#FFFFFF' },
        })
      } catch {
        // Fallback safely if canvas/QR fails in headless checks.
      }
    }),
  )
}

async function loadTables() {
  isLoading.value = true
  errorMessage.value = ''

  try {
    const { data } = await adminTablesApi.list()
    tables.value = data.data ?? []
    await generateQrForTables(tables.value)
  } catch {
    errorMessage.value = 'Không tải được danh sách bàn.'
  } finally {
    isLoading.value = false
  }
}

function resetForm() {
  editingId.value = null
  form.code = ''
  form.name = ''
  form.capacity = 4
  form.is_active = true
}

function startEdit(table) {
  editingId.value = table.id
  form.code = table.code
  form.name = table.name
  form.capacity = table.capacity
  form.is_active = Boolean(table.is_active)
  feedbackMessage.value = ''
  errorMessage.value = ''
}

async function saveTable() {
  isSaving.value = true
  errorMessage.value = ''
  feedbackMessage.value = ''

  const payload = {
    code: form.code.trim().toUpperCase(),
    name: form.name.trim(),
    capacity: Number(form.capacity) || 4,
    is_active: Boolean(form.is_active),
  }

  try {
    if (editingId.value !== null) {
      await adminTablesApi.update(editingId.value, payload)
      feedbackMessage.value = `Đã cập nhật bàn ${payload.code}.`
    } else {
      await adminTablesApi.create(payload)
      feedbackMessage.value = `Đã thêm bàn ${payload.code}.`
    }
    resetForm()
    await loadTables()
  } catch (error) {
    const firstValidationError = Object.values(error.response?.data?.errors ?? {})[0]?.[0]
    errorMessage.value = firstValidationError || error.response?.data?.message || 'Không thể lưu thông tin bàn.'
  } finally {
    isSaving.value = false
  }
}

async function deleteTable(table) {
  deletingId.value = table.id
  errorMessage.value = ''
  feedbackMessage.value = ''

  try {
    await adminTablesApi.remove(table.id)
    if (editingId.value === table.id) {
      resetForm()
    }
    feedbackMessage.value = `Đã xoá bàn ${table.code}.`
    await loadTables()
  } catch (error) {
    errorMessage.value = error.response?.data?.message || 'Không thể xoá bàn này.'
  } finally {
    deletingId.value = null
  }
}

function downloadQrPng(table) {
  const dataUrl = qrDataUrls[table.code]
  if (!dataUrl) return
  const link = document.createElement('a')
  link.href = dataUrl
  link.download = `smart-drink-qr-${table.code}.png`
  link.click()
}

async function triggerPrint(tableId = null) {
  printTargetId.value = tableId
  await nextTick()
  window.print()
}

onMounted(() => {
  void loadTables()
})
</script>

<template>
  <div class="min-h-screen bg-slate-50">
    <AdminNavbar />

    <!-- Screen UI -->
    <div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-8 py-6 flex flex-col gap-5 print:hidden">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
          <p class="text-xs font-bold text-primary uppercase tracking-wide">Quản trị · Tại quán</p>
          <h1 class="font-heading font-bold text-2xl text-slate-900 mt-0.5">Quản lý Bàn &amp; Mã QR</h1>
          <p class="text-xs text-slate-500 mt-1">
            Mỗi mã QR trỏ trực tiếp tới <span class="font-mono text-slate-700">{{ publicAppUrl }}/?table=MÃ_BÀN</span>
          </p>
        </div>

        <BaseButton :full-width="false" @click="triggerPrint(null)">
          <Printer :size="16" />
          In tất cả mã QR ({{ activeCount }})
        </BaseButton>
      </div>

      <!-- KPI Summary Strip -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <BaseCard padding="sm" class="flex items-center justify-between">
          <div>
            <p class="text-xs text-slate-500">Tổng số bàn</p>
            <p class="font-mono tabular-nums text-2xl font-bold text-slate-900 mt-0.5">{{ tables.length }}</p>
          </div>
          <span class="h-10 w-10 rounded-xl bg-slate-100 text-slate-700 flex items-center justify-center">
            <QrCode :size="20" />
          </span>
        </BaseCard>
        <BaseCard padding="sm" class="flex items-center justify-between">
          <div>
            <p class="text-xs text-slate-500">Bàn đang mở QR</p>
            <p class="font-mono tabular-nums text-2xl font-bold text-emerald-700 mt-0.5">{{ activeCount }}</p>
          </div>
          <span class="h-10 w-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center">
            <MapPin :size="20" />
          </span>
        </BaseCard>
        <BaseCard padding="sm" class="flex items-center justify-between">
          <div>
            <p class="text-xs text-slate-500">Bàn đang có đơn chờ/pha</p>
            <p class="font-mono tabular-nums text-2xl font-bold text-primary mt-0.5">{{ busyTablesCount }}</p>
          </div>
          <span class="h-10 w-10 rounded-xl bg-amber-50 text-amber-800 flex items-center justify-center">
            <Users :size="20" />
          </span>
        </BaseCard>
      </div>

      <p v-if="errorMessage" role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800">
        {{ errorMessage }}
      </p>
      <p v-if="feedbackMessage" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
        {{ feedbackMessage }}
      </p>

      <div class="grid grid-cols-1 lg:grid-cols-[1.45fr_1fr] gap-5 items-start">
        <!-- Table & QR Grid -->
        <div class="flex flex-col gap-3">
          <div class="relative">
            <Search :size="16" class="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" />
            <input
              v-model="searchQuery"
              type="text"
              placeholder="Tìm theo mã bàn (B01) hoặc tên bàn..."
              class="w-full h-10 pl-10 pr-4 rounded-xl border border-slate-200 bg-white text-sm text-slate-900 outline-none focus:ring-2 focus:ring-primary/25 focus:border-primary"
            />
          </div>

          <p v-if="isLoading" class="text-sm text-slate-500 py-8 text-center">Đang tải danh sách bàn…</p>

          <BaseCard v-else-if="filteredTables.length === 0" padding="lg" class="text-center py-12">
            <p class="text-sm font-semibold text-slate-700">Chưa có bàn nào khớp bộ lọc</p>
            <p class="text-xs text-slate-500 mt-1">Thêm bàn mới ở khung bên phải để tạo mã QR.</p>
          </BaseCard>

          <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <article
              v-for="table in filteredTables"
              :key="table.id"
              class="rounded-2xl border bg-white p-4 shadow-xs flex flex-col gap-3 transition-colors"
              :class="editingId === table.id ? 'border-primary ring-2 ring-primary/20' : 'border-slate-200'"
            >
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <div class="flex items-center gap-2">
                    <span class="font-mono text-sm font-extrabold text-primary bg-amber-50 border border-amber-200 px-2 py-0.5 rounded-lg">
                      {{ table.code }}
                    </span>
                    <span
                      class="text-[11px] font-bold px-2 py-0.5 rounded-full"
                      :class="table.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'"
                    >
                      {{ table.is_active ? 'Hoạt động' : 'Tạm tắt' }}
                    </span>
                  </div>
                  <h2 class="font-heading font-bold text-base text-slate-900 mt-1.5 truncate">{{ table.name }}</h2>
                  <p class="text-xs text-slate-500 mt-0.5">
                    Sức chứa: <span class="font-mono tabular-nums font-semibold">{{ table.capacity }}</span> chỗ
                    <span v-if="(table.active_orders_count ?? 0) > 0" class="ml-2 font-semibold text-primary">
                      · Đang phục vụ {{ table.active_orders_count }} đơn
                    </span>
                  </p>
                </div>
              </div>

              <div class="flex items-center justify-center rounded-xl border border-slate-100 bg-slate-50 p-3">
                <img
                  v-if="qrDataUrls[table.code]"
                  :src="qrDataUrls[table.code]"
                  :alt="`Mã QR ${table.name}`"
                  class="w-36 h-36 rounded-lg bg-white p-1.5 border border-slate-200"
                />
                <div v-else class="w-36 h-36 flex items-center justify-center text-xs text-slate-400">
                  Đang tạo QR…
                </div>
              </div>

              <div class="grid grid-cols-2 gap-2">
                <button
                  type="button"
                  class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 py-2 text-xs font-semibold text-slate-700 hover:border-primary/40 hover:text-primary transition-colors cursor-pointer"
                  @click="downloadQrPng(table)"
                >
                  <Download :size="14" />
                  Tải PNG
                </button>
                <button
                  type="button"
                  class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 py-2 text-xs font-semibold text-slate-700 hover:border-primary/40 hover:text-primary transition-colors cursor-pointer"
                  @click="triggerPrint(table.id)"
                >
                  <Printer :size="14" />
                  In thẻ QR
                </button>
                <button
                  type="button"
                  class="inline-flex items-center justify-center gap-1.5 rounded-xl bg-secondary px-2.5 py-2 text-xs font-semibold text-secondary-foreground hover:bg-accent transition-colors cursor-pointer"
                  @click="startEdit(table)"
                >
                  <Edit3 :size="14" />
                  Sửa
                </button>
                <button
                  type="button"
                  :disabled="deletingId === table.id"
                  class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-100 transition-colors disabled:opacity-60 cursor-pointer"
                  @click="deleteTable(table)"
                >
                  <Trash2 :size="14" />
                  {{ deletingId === table.id ? 'Đang xoá…' : 'Xoá' }}
                </button>
              </div>
            </article>
          </div>
        </div>

        <!-- Sticky Create / Edit Form -->
        <BaseCard padding="md" class="lg:sticky lg:top-24">
          <div class="flex items-center justify-between gap-2 pb-3 mb-4 border-b border-slate-100">
            <h2 class="font-heading font-bold text-base text-slate-900">
              {{ editingId !== null ? 'Chỉnh sửa bàn' : 'Thêm bàn mới' }}
            </h2>
            <button
              v-if="editingId !== null"
              type="button"
              class="text-xs font-semibold text-slate-500 hover:text-primary cursor-pointer"
              @click="resetForm"
            >
              Huỷ sửa
            </button>
          </div>

          <form class="flex flex-col gap-4" @submit.prevent="saveTable">
            <FormField
              v-model="form.code"
              label="Mã bàn (tự in hoa)"
              placeholder="Ví dụ: B01, B12, T2-01"
              required
            />
            <FormField
              v-model="form.name"
              label="Tên hiển thị tại quầy"
              placeholder="Ví dụ: Bàn 01 - Tầng 1"
              required
            />
            <FormField
              v-model="form.capacity"
              type="number"
              label="Số chỗ ngồi"
              placeholder="4"
            />

            <label class="flex items-center gap-2.5 text-sm font-medium text-slate-700 cursor-pointer select-none">
              <input v-model="form.is_active" type="checkbox" class="h-4 w-4 rounded accent-primary" />
              <span>Cho phép khách quét QR đặt món tại bàn này</span>
            </label>

            <BaseButton type="submit" :disabled="isSaving">
              <Plus v-if="editingId === null" :size="16" />
              <span>{{ isSaving ? 'Đang lưu…' : editingId !== null ? 'Cập nhật bàn' : 'Thêm bàn & tạo QR' }}</span>
            </BaseButton>
          </form>
        </BaseCard>
      </div>
    </div>

    <!-- Print-Only A4 QR Cards Sheet -->
    <section class="hidden print:grid print:grid-cols-2 gap-6 p-6 bg-white text-slate-900">
      <div
        v-for="table in tablesToPrint"
        :key="table.id"
        class="break-inside-avoid rounded-2xl border-2 border-slate-900 p-5 flex flex-col items-center text-center gap-2.5"
      >
        <p class="text-xs font-bold uppercase tracking-widest text-amber-800">Smart Drink · Đặt món tại bàn</p>
        <h2 class="font-heading text-xl font-extrabold text-slate-900">{{ table.name }}</h2>
        <span class="font-mono text-sm font-bold px-3 py-0.5 rounded-full bg-amber-100 text-amber-900">
          MÃ BÀN: {{ table.code }}
        </span>
        <img
          v-if="qrDataUrls[table.code]"
          :src="qrDataUrls[table.code]"
          :alt="`QR ${table.code}`"
          class="w-44 h-44"
        />
        <p class="text-xs text-slate-600">Quét mã bằng camera điện thoại để chọn món và theo dõi pha chế trực tiếp.</p>
        <p class="font-mono text-[10px] text-slate-500 break-all">{{ qrUrlFor(table.code) }}</p>
      </div>
    </section>
  </div>
</template>
