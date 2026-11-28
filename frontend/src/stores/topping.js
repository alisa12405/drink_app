import { ref } from 'vue'
import { defineStore } from 'pinia'
import { toppingsApi } from '@/services/api'

const TOPPINGS_TTL_MS = 5 * 60 * 1000

export const useToppingStore = defineStore('topping', () => {
  const toppings = ref([])
  const updatedAt = ref(0)
  const isLoading = ref(false)
  let pendingRequest = null

  async function load({ force = false } = {}) {
    if (!force && toppings.value.length > 0 && Date.now() - updatedAt.value < TOPPINGS_TTL_MS) {
      return toppings.value
    }
    if (pendingRequest) return pendingRequest

    isLoading.value = true
    pendingRequest = (async () => {
      try {
        const { data } = await toppingsApi.list()
        toppings.value = data.data ?? []
        updatedAt.value = Date.now()
      } catch {
        // Giữ dữ liệu hiện có nếu mạng tạm lỗi
      } finally {
        isLoading.value = false
        pendingRequest = null
      }
      return toppings.value
    })()

    return pendingRequest
  }

  return {
    toppings,
    isLoading,
    load,
  }
})
