import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { usePreferenceStore } from '@/stores/preference'
import { useRecommendationStore } from '@/stores/recommendation'
import { resolveDefaultDrinkOptions } from '@/constants/drinkOptions'

export const useCartStore = defineStore('cart', () => {
  const items = ref([])
  const occasion = ref('')

  const totalQuantity = computed(() => items.value.reduce((sum, item) => sum + item.quantity, 0))
  const totalPrice = computed(() =>
    items.value.reduce((sum, item) => sum + item.price * item.quantity, 0),
  )

  function addItem(drink, options = {}) {
    const preferenceStore = usePreferenceStore()
    const recStore = useRecommendationStore()
    const defaults = resolveDefaultDrinkOptions(
      drink,
      preferenceStore.preference,
      recStore.context?.temperature,
    )

    let serving_temperature = options.serving_temperature || defaults.serving_temperature
    if (drink.temperature_type === 'hot') serving_temperature = 'hot'
    if (drink.temperature_type === 'cold') serving_temperature = 'cold'

    const sugar = options.sugar_level || defaults.sugar_level
    const ice = serving_temperature === 'hot' ? 'no_ice' : options.ice_level || defaults.ice_level
    const note = options.note || ''
    const qty = Math.max(1, Number(options.quantity) || 1)

    const existing = items.value.find(
      (item) =>
        item.drink_id === drink.id &&
        item.serving_temperature === serving_temperature &&
        item.sugar_level === sugar &&
        item.ice_level === ice &&
        item.note === note,
    )
    if (existing) {
      existing.quantity += qty
      existing.image_url = drink.image_url || existing.image_url || null
      return
    }
    items.value.push({
      drink_id: drink.id,
      name: drink.name,
      category: drink.category,
      temperature_type: drink.temperature_type || 'cold',
      image_url: drink.image_url || null,
      price: Number(drink.price),
      quantity: qty,
      serving_temperature,
      sugar_level: sugar,
      ice_level: ice,
      note,
    })
  }

  function increase(index) {
    items.value[index].quantity = Math.min(20, items.value[index].quantity + 1)
  }

  function decrease(index) {
    const item = items.value[index]
    if (item.quantity <= 1) {
      items.value.splice(index, 1)
      return
    }
    item.quantity -= 1
  }

  function remove(index) {
    items.value.splice(index, 1)
  }

  function clear() {
    items.value = []
    occasion.value = ''
  }

  return {
    items,
    occasion,
    totalQuantity,
    totalPrice,
    addItem,
    increase,
    decrease,
    remove,
    clear,
  }
})
