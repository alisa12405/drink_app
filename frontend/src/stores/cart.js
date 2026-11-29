import { computed, ref, watch } from 'vue'
import { defineStore } from 'pinia'
import { usePreferenceStore } from '@/stores/preference'
import { useRecommendationStore } from '@/stores/recommendation'
import {
  MAX_TOPPINGS_PER_ITEM,
  getDrinkSizeOptions,
  resolveDefaultDrinkOptions,
} from '@/constants/drinkOptions'

const CART_STORAGE_KEY = 'smart_drink_cart_v1'

function readStoredCart() {
  try {
    if (typeof localStorage === 'undefined') return null
    const raw = localStorage.getItem(CART_STORAGE_KEY)
    if (!raw) return null
    const parsed = JSON.parse(raw)
    if (!parsed || typeof parsed !== 'object') return null

    return {
      items: Array.isArray(parsed.items) ? parsed.items : [],
      occasion: typeof parsed.occasion === 'string' ? parsed.occasion : '',
    }
  } catch {
    return null
  }
}

function writeStoredCart(itemsValue, occasionValue) {
  try {
    if (typeof localStorage === 'undefined') return
    localStorage.setItem(
      CART_STORAGE_KEY,
      JSON.stringify({
        items: itemsValue,
        occasion: occasionValue,
      }),
    )
  } catch {
    // ignore storage quota / private mode errors
  }
}

function buildCartKey({ drink_id, size, serving_temperature, sugar_level, ice_level, toppings, note }) {
  const toppingIds = (toppings ?? [])
    .map((t) => Number(t.id))
    .filter(Number.isFinite)
    .sort((a, b) => a - b)
    .join(',')

  return [drink_id, size, serving_temperature, sugar_level, ice_level, toppingIds, note].join('|')
}

function recalculateItemPricing(item) {
  const sizeOptions = Array.isArray(item.size_options) ? item.size_options : []
  const matchedSize = sizeOptions.find((opt) => opt.value === item.size) ?? sizeOptions[0]
  if (matchedSize) {
    item.size = matchedSize.value
    item.size_surcharge = Number(matchedSize.surcharge) || 0
  } else {
    item.size_surcharge = Number(item.size_surcharge) || 0
  }

  const toppingsTotal = (item.toppings ?? []).reduce((sum, t) => sum + (Number(t.price) || 0), 0)
  item.price = Number(item.base_price) + item.size_surcharge + toppingsTotal
  item.cart_key = buildCartKey(item)
}

export const useCartStore = defineStore('cart', () => {
  const stored = readStoredCart()
  const items = ref(stored?.items ?? [])
  const occasion = ref(stored?.occasion ?? '')

  watch(
    [items, occasion],
    () => {
      writeStoredCart(items.value, occasion.value)
    },
    { deep: true },
  )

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

    const sugar = String(options.sugar_level || defaults.sugar_level)
    const ice = serving_temperature === 'hot' ? 'no_ice' : options.ice_level || defaults.ice_level
    const note = (options.note || '').trim()
    const qty = Math.max(1, Number(options.quantity) || 1)

    const sizeOptions = getDrinkSizeOptions(drink)
    const requestedSize = typeof options.size === 'string' ? options.size.toUpperCase() : null
    const matchedSize =
      sizeOptions.find((opt) => opt.value === requestedSize) ??
      sizeOptions.find((opt) => opt.value === 'S') ??
      sizeOptions[0]

    const size = matchedSize.value
    const size_surcharge = Number(matchedSize.surcharge) || 0

    const rawToppings = Array.isArray(options.toppings) ? options.toppings : []
    const uniqueToppingsMap = new Map()
    for (const topping of rawToppings) {
      if (uniqueToppingsMap.size >= MAX_TOPPINGS_PER_ITEM) break
      const id = Number(topping.id)
      if (Number.isFinite(id) && !uniqueToppingsMap.has(id)) {
        uniqueToppingsMap.set(id, {
          id,
          name: topping.name,
          price: Number(topping.price) || 0,
        })
      }
    }
    const toppings = [...uniqueToppingsMap.values()].sort((a, b) => a.id - b.id)

    const base_price = Number(drink.price)
    const toppingsTotal = toppings.reduce((sum, t) => sum + t.price, 0)
    const price = base_price + size_surcharge + toppingsTotal
    const cart_key = buildCartKey({
      drink_id: drink.id,
      size,
      serving_temperature,
      sugar_level: sugar,
      ice_level: ice,
      toppings,
      note,
    })

    const existing = items.value.find((item) => item.cart_key === cart_key)
    if (existing) {
      existing.quantity = Math.min(20, existing.quantity + qty)
      existing.image_url = drink.image_url || existing.image_url || null
      return
    }

    items.value.push({
      cart_key,
      drink_id: drink.id,
      name: drink.name,
      category: drink.category,
      temperature_type: drink.temperature_type || 'cold',
      image_url: drink.image_url || null,
      base_price,
      size,
      size_surcharge,
      size_options: sizeOptions,
      toppings,
      price,
      quantity: Math.min(20, qty),
      serving_temperature,
      sugar_level: sugar,
      ice_level: ice,
      note,
    })
  }

  function updateItemSize(index, nextSize) {
    const item = items.value[index]
    if (!item) return
    item.size = nextSize
    recalculateItemPricing(item)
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
    try {
      if (typeof localStorage !== 'undefined') {
        localStorage.removeItem(CART_STORAGE_KEY)
      }
    } catch {
      // ignore storage errors
    }
  }

  return {
    items,
    occasion,
    totalQuantity,
    totalPrice,
    addItem,
    updateItemSize,
    increase,
    decrease,
    remove,
    clear,
  }
})
