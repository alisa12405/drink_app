<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import {
  ChartColumn,
  ChefHat,
  ClipboardList,
  LogOut,
  Menu,
  QrCode,
  Shield,
  Users,
  Utensils,
  X,
} from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import AppLogo from '@/components/ui/AppLogo.vue'
import NotificationCenter from '@/components/layout/NotificationCenter.vue'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const isOpen = ref(false)
const menuButton = ref(null)
const drawer = ref(null)
const isLoggingOut = ref(false)
let previousOverflow = ''

const adminLinks = [
  { name: 'admin-orders', label: 'Đơn hàng', fullLabel: 'Quản lý đơn hàng', icon: ClipboardList },
  { name: 'admin-kds', label: 'Pha chế (KDS)', fullLabel: 'Màn hình pha chế (KDS)', icon: ChefHat },
  { name: 'admin-tables', label: 'Bàn & QR', fullLabel: 'Quản lý bàn & QR', icon: QrCode },
  { name: 'admin-menu', label: 'Menu', fullLabel: 'Quản lý menu', icon: Utensils },
  { name: 'admin-reports', label: 'Báo cáo', fullLabel: 'Báo cáo doanh thu', icon: ChartColumn },
  { name: 'admin-users', label: 'Tài khoản', fullLabel: 'Quản lý tài khoản', icon: Users },
]

function closeMenu() {
  isOpen.value = false
}

function onKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault()
    closeMenu()
  }
  if (event.key !== 'Tab') return
  const elements = drawer.value?.querySelectorAll('a[href], button:not([disabled])')
  if (!elements?.length) return
  const first = elements[0]
  const last = elements[elements.length - 1]
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}

watch(isOpen, async (open) => {
  if (open) {
    previousOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    await nextTick()
    if (isOpen.value) drawer.value?.querySelector('button')?.focus()
  } else {
    document.body.style.overflow = previousOverflow
    menuButton.value?.focus()
  }
})

watch(() => route.fullPath, closeMenu)

onBeforeUnmount(() => {
  if (isOpen.value) document.body.style.overflow = previousOverflow
})

async function logout() {
  isLoggingOut.value = true
  try {
    await auth.logout()
    closeMenu()
    await router.replace({ name: 'login' })
  } finally {
    isLoggingOut.value = false
  }
}
</script>

<template>
  <header class="bg-card/95 backdrop-blur-md shadow-xs sticky top-0 z-50 border-b border-border/80 print:hidden">
    <div class="max-w-[1700px] mx-auto px-4 sm:px-6 lg:px-8 h-16 sm:h-18 flex items-center justify-between gap-4">
      <!-- Left: Drawer Toggle + Logo + Local Admin Badge -->
      <div class="flex items-center gap-3 min-w-0">
        <button
          ref="menuButton"
          type="button"
          class="lg:hidden shrink-0 p-2 sm:p-2.5 rounded-xl text-foreground hover:bg-secondary focus-visible:outline-2 focus-visible:outline-ring border border-border/60 hover:border-border transition-colors"
          aria-label="Mở menu quản trị"
          aria-controls="admin-navigation"
          :aria-expanded="isOpen"
          @click="isOpen = !isOpen"
        >
          <Menu :size="20" />
        </button>

        <RouterLink :to="{ name: 'admin-orders' }" aria-label="Smart Drink Local Admin" class="shrink-0 flex items-center gap-2.5">
          <AppLogo size="sm" compact-on-mobile />
          <span class="hidden sm:inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-500/10 px-2.5 py-0.5 text-[11px] font-bold text-amber-800">
            <Shield :size="12" />
            Local Admin
          </span>
        </RouterLink>
      </div>

      <!-- Center: Desktop Admin Navigation -->
      <nav class="hidden lg:flex items-center gap-1 xl:gap-2">
        <RouterLink
          v-for="link in adminLinks"
          :key="link.name"
          :to="{ name: link.name }"
          class="relative px-4 py-2 rounded-xl text-sm font-semibold transition-all duration-200 group flex items-center gap-1.5"
          :class="route.name === link.name ? 'text-primary bg-secondary/90 shadow-xs' : 'text-muted-foreground hover:text-foreground hover:bg-muted/60'"
        >
          <component :is="link.icon" :size="16" class="transition-transform group-hover:scale-110" />
          <span>{{ link.label }}</span>
          <span
            v-if="route.name === link.name"
            class="absolute bottom-1 left-4 right-4 h-0.5 bg-primary rounded-full"
          />
        </RouterLink>
      </nav>

      <!-- Right: Notifications + Admin Chip + Logout -->
      <div class="flex items-center gap-2 sm:gap-3 shrink-0">
        <NotificationCenter v-if="auth.isAuthenticated" />

        <div class="hidden sm:inline-flex items-center gap-2 px-3 py-1.5 rounded-xl border border-border/80 bg-secondary/40 text-left">
          <div class="w-7 h-7 rounded-lg bg-primary/10 text-primary flex items-center justify-center font-bold text-xs">
            {{ auth.user?.name?.charAt(0) || 'A' }}
          </div>
          <div class="max-w-[140px] truncate">
            <p class="text-xs font-semibold text-foreground truncate">{{ auth.user?.name || 'Quản trị viên' }}</p>
          </div>
        </div>

        <button
          type="button"
          :disabled="isLoggingOut"
          class="hidden lg:inline-flex items-center gap-1.5 rounded-xl border border-destructive/20 bg-destructive-bg px-3 py-2 text-xs font-semibold text-destructive hover:bg-destructive/10 transition-colors disabled:opacity-60 cursor-pointer"
          @click="logout"
        >
          <LogOut :size="14" />
          <span>{{ isLoggingOut ? 'Đang thoát…' : 'Đăng xuất' }}</span>
        </button>
      </div>
    </div>
  </header>

  <!-- Mobile Navigation Drawer -->
  <Teleport to="body">
    <Transition name="navbar-drawer">
      <div v-if="isOpen" class="fixed inset-0 z-[70]" @keydown="onKeydown">
        <div class="drawer-backdrop absolute inset-0 bg-black/40 backdrop-blur-xs transition-opacity duration-300" aria-hidden="true" @click="closeMenu" />
        <aside
          id="admin-navigation"
          ref="drawer"
          role="dialog"
          aria-modal="true"
          aria-label="Điều hướng cổng quản trị"
          class="drawer-panel relative h-dvh w-80 max-w-[calc(100vw-2rem)] bg-card shadow-2xl flex flex-col border-r border-border transition-transform duration-300 ease-out"
        >
          <div class="flex items-center justify-between gap-3 px-6 h-18 shrink-0 border-b border-border">
            <AppLogo size="sm" />
            <button
              type="button"
              aria-label="Đóng menu quản trị"
              class="p-2 rounded-xl text-muted-foreground hover:bg-secondary hover:text-foreground transition-colors"
              @click="closeMenu"
            >
              <X :size="20" />
            </button>
          </div>

          <div class="flex-1 overflow-y-auto p-5">
            <div class="mb-5 rounded-2xl bg-secondary/70 border border-accent/50 p-4">
              <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-primary text-primary-foreground flex items-center justify-center font-bold text-sm shrink-0">
                  {{ auth.user?.name?.charAt(0) || 'A' }}
                </div>
                <div class="min-w-0 flex-1">
                  <p class="font-bold text-foreground text-sm truncate">{{ auth.user?.name || 'Quản trị viên' }}</p>
                  <p class="text-[11px] text-amber-800 mt-0.5 font-semibold flex items-center gap-1">
                    <Shield :size="11" /> Cổng Quản trị Local
                  </p>
                </div>
              </div>
            </div>

            <nav aria-label="Điều hướng quản trị" class="flex flex-col gap-1.5">
              <RouterLink
                v-for="link in adminLinks"
                :key="link.name"
                :to="{ name: link.name }"
                :aria-current="route.name === link.name ? 'page' : undefined"
                class="flex items-center gap-3 rounded-xl border px-3.5 py-3 text-sm transition-all"
                :class="
                  route.name === link.name
                    ? 'bg-primary text-primary-foreground border-primary font-semibold shadow-xs'
                    : 'border-transparent text-muted-foreground hover:bg-secondary hover:text-primary font-medium'
                "
                @click="closeMenu"
              >
                <component :is="link.icon" :size="18" class="shrink-0" />
                <span>{{ link.fullLabel }}</span>
              </RouterLink>
            </nav>
          </div>

          <div class="p-5 border-t border-border bg-muted/20">
            <button
              type="button"
              :disabled="isLoggingOut"
              class="flex items-center justify-center gap-2 w-full rounded-xl border border-destructive/20 bg-destructive-bg px-4 py-3 text-sm font-semibold text-destructive hover:bg-destructive/10 transition-colors disabled:opacity-60"
              @click="logout"
            >
              <LogOut :size="16" />
              <span>{{ isLoggingOut ? 'Đang đăng xuất…' : 'Đăng xuất' }}</span>
            </button>
          </div>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.navbar-drawer-enter-active,
.navbar-drawer-leave-active {
  transition: opacity 0.28s cubic-bezier(0.16, 1, 0.3, 1);
}

.navbar-drawer-enter-active .drawer-panel,
.navbar-drawer-leave-active .drawer-panel {
  transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1);
}

.navbar-drawer-enter-from .drawer-backdrop,
.navbar-drawer-leave-to .drawer-backdrop {
  opacity: 0;
}

.navbar-drawer-enter-from .drawer-panel,
.navbar-drawer-leave-to .drawer-panel {
  transform: translateX(-100%);
}
</style>
