<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { Shield } from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import AppLogo from '@/components/ui/AppLogo.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import FormField from '@/components/ui/FormField.vue'
import BaseButton from '@/components/ui/BaseButton.vue'

const router = useRouter()
const auth = useAuthStore()

const email = ref('')
const password = ref('')
const errorMessage = ref('')
const isSubmitting = ref(false)

async function onSubmit() {
  errorMessage.value = ''
  isSubmitting.value = true

  try {
    await auth.login(email.value.trim(), password.value)
    await router.replace({ name: 'admin-orders' })
  } catch (error) {
    const apiMessage = error.response?.data?.errors?.email?.[0] || error.response?.data?.message
    errorMessage.value = apiMessage || 'Đăng nhập thất bại. Vui lòng kiểm tra tài khoản quản trị.'
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <div class="min-h-screen bg-gradient-to-br from-secondary/40 via-background to-secondary/20 flex items-center justify-center px-4 py-12 relative overflow-hidden">
    <div
      class="absolute -top-24 -left-24 w-96 h-96 rounded-full bg-primary/10 blur-3xl pointer-events-none"
      aria-hidden="true"
    ></div>
    <div
      class="absolute -bottom-24 -right-24 w-96 h-96 rounded-full bg-accent/20 blur-3xl pointer-events-none"
      aria-hidden="true"
    ></div>

    <div class="w-full max-w-[440px] flex flex-col items-center gap-6 relative z-10">
      <AppLogo size="lg" />

      <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-300 bg-amber-500/10 px-3.5 py-1 text-xs font-bold text-amber-800">
        <Shield :size="14" />
        Smart Drink — Cổng Quản trị Local
      </span>

      <BaseCard class="w-full shadow-lg border-border/80" padding="lg">
        <form class="flex flex-col gap-5" @submit.prevent="onSubmit">
          <div>
            <h1 class="font-heading font-extrabold text-2xl text-foreground">Đăng nhập Quản trị</h1>
            <p class="text-sm text-muted-foreground mt-1.5 leading-relaxed">
              Chỉ dành cho tài khoản quản trị viên trên mạng cục bộ.
            </p>
          </div>

          <FormField
            v-model="email"
            label="Email quản trị"
            type="email"
            autocomplete="username"
            placeholder="admin@example.com"
            required
          />

          <FormField
            v-model="password"
            label="Mật khẩu"
            type="password"
            autocomplete="current-password"
            placeholder="••••••••"
            required
          />

          <p v-if="errorMessage" class="text-sm text-destructive bg-destructive-bg border border-destructive/20 rounded-xl px-3.5 py-2.5" role="alert">
            {{ errorMessage }}
          </p>

          <BaseButton type="submit" :disabled="isSubmitting" class="shadow-sm shadow-primary/20">
            {{ isSubmitting ? 'Đang xác thực…' : 'Vào cổng quản trị' }}
          </BaseButton>
        </form>
      </BaseCard>
    </div>
  </div>
</template>
