import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { preferencesApi } from '@/services/api'
import { hasDeclaredAllergies } from '@/utils/allergyMatcher'

const HIDE_ALLERGIC_KEY = 'smart_drink_hide_allergic_v1'

function readHidePreference() {
  try {
    return localStorage.getItem(HIDE_ALLERGIC_KEY) === 'true'
  } catch {
    return false
  }
}

export const usePreferenceStore = defineStore('preference', () => {
  const preference = ref(null)
  const isLoaded = ref(false)
  const isLoading = ref(false)
  const hideAllergicDrinks = ref(readHidePreference())

  const hasAllergies = computed(() => hasDeclaredAllergies(preference.value))

  async function load({ force = false } = {}) {
    if (isLoading.value || (isLoaded.value && !force)) return preference.value

    isLoading.value = true
    try {
      const { data } = await preferencesApi.show()
      preference.value = data.data ?? null
      isLoaded.value = true
    } catch {
      // Giữ trạng thái hiện tại nếu không tải được
    } finally {
      isLoading.value = false
    }

    return preference.value
  }

  function setPreference(nextPreference) {
    preference.value = nextPreference ?? null
    isLoaded.value = true
  }

  function setHideAllergicDrinks(value) {
    hideAllergicDrinks.value = Boolean(value)
    try {
      localStorage.setItem(HIDE_ALLERGIC_KEY, String(hideAllergicDrinks.value))
    } catch {
      // ignore storage errors
    }
  }

  function toggleHideAllergicDrinks() {
    setHideAllergicDrinks(!hideAllergicDrinks.value)
  }

  function reset() {
    preference.value = null
    isLoaded.value = false
    isLoading.value = false
  }

  return {
    preference,
    isLoaded,
    isLoading,
    hideAllergicDrinks,
    hasAllergies,
    load,
    setPreference,
    setHideAllergicDrinks,
    toggleHideAllergicDrinks,
    reset,
  }
})
