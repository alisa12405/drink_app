import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useCartStore } from '@/stores/cart'
import { usePreferenceStore } from '@/stores/preference'

const sampleDrink = {
  id: 101,
  name: 'Trà sữa Ô long',
  category: 'milk_tea',
  price: 35000,
  temperature_type: 'both',
  size_options: [
    { value: 'S', label: 'Size S', surcharge: 0 },
    { value: 'M', label: 'Size M', surcharge: 5000 },
    { value: 'L', label: 'Size L', surcharge: 10000 },
  ],
  image_url: '/api/drinks/101/image',
}

describe('useCartStore', () => {
  beforeEach(() => {
    localStorage.clear()
    sessionStorage.clear()
    setActivePinia(createPinia())
  })

  afterEach(() => {
    localStorage.clear()
  })

  it('adds items and computes base + size surcharge + toppings subtotal accurately', () => {
    const cart = useCartStore()
    const pref = usePreferenceStore()
    pref.setPreference({ sugar_level_default: '70', ice_level_default: 'less_ice' })

    cart.addItem(sampleDrink, {
      size: 'L',
      serving_temperature: 'cold',
      sugar_level: '50',
      ice_level: 'normal_ice',
      quantity: 2,
      toppings: [
        { id: 2, name: 'Trân châu đen', price: 7000 },
        { id: 1, name: 'Kem cheese', price: 10000 },
      ],
      note: 'Ít đá riêng',
    })

    expect(cart.items).toHaveLength(1)
    expect(cart.items[0].price).toBe(62000) // 35000 + 10000 + 7000 + 10000
    expect(cart.totalQuantity).toBe(2)
    expect(cart.totalPrice).toBe(124000)
  })

  it('merges identical customizations and splits lines when size, sugar, ice, toppings, or note differ', () => {
    const cart = useCartStore()

    cart.addItem(sampleDrink, { size: 'S', sugar_level: '70', ice_level: 'normal_ice', quantity: 1 })
    cart.addItem(sampleDrink, { size: 'S', sugar_level: '70', ice_level: 'normal_ice', quantity: 2 })
    cart.addItem(sampleDrink, { size: 'M', sugar_level: '70', ice_level: 'normal_ice', quantity: 1 })
    cart.addItem(sampleDrink, { size: 'S', sugar_level: '30', ice_level: 'normal_ice', quantity: 1 })
    cart.addItem(sampleDrink, { size: 'S', sugar_level: '70', ice_level: 'less_ice', quantity: 1 })
    cart.addItem(sampleDrink, { size: 'S', sugar_level: '70', ice_level: 'normal_ice', toppings: [{ id: 5, name: 'Thạch', price: 5000 }] })
    cart.addItem(sampleDrink, { size: 'S', sugar_level: '70', ice_level: 'normal_ice', note: 'Không ống hút' })

    expect(cart.items).toHaveLength(6)
    expect(cart.items[0].quantity).toBe(3)
    expect(cart.totalQuantity).toBe(8)
  })

  it('enforces max 3 unique toppings, max 20 quantity, and forces no_ice when hot', () => {
    const cart = useCartStore()

    cart.addItem(sampleDrink, {
      serving_temperature: 'hot',
      ice_level: 'extra_ice',
      quantity: 25,
      toppings: [
        { id: 1, name: 'T1', price: 5000 },
        { id: 1, name: 'T1 dup', price: 5000 },
        { id: 2, name: 'T2', price: 5000 },
        { id: 3, name: 'T3', price: 5000 },
        { id: 4, name: 'T4', price: 5000 },
      ],
    })

    expect(cart.items[0].ice_level).toBe('no_ice')
    expect(cart.items[0].toppings).toHaveLength(3)
    expect(cart.items[0].quantity).toBe(20)
    expect(cart.items[0].price).toBe(50000)
  })

  it('supports updateItemSize, increase, decrease-to-remove, and remove', () => {
    const cart = useCartStore()
    cart.addItem(sampleDrink, { size: 'S', quantity: 1 })

    cart.updateItemSize(0, 'M')
    expect(cart.items[0].size).toBe('M')
    expect(cart.items[0].price).toBe(40000)

    cart.increase(0)
    expect(cart.items[0].quantity).toBe(2)

    cart.decrease(0)
    expect(cart.items[0].quantity).toBe(1)

    cart.decrease(0)
    expect(cart.items).toHaveLength(0)

    cart.addItem(sampleDrink, { size: 'S', quantity: 2 })
    cart.remove(0)
    expect(cart.items).toHaveLength(0)
  })

  it('persists cart to localStorage, restores on fresh pinia, and recovers from malformed JSON', async () => {
    const cart = useCartStore()
    cart.occasion = 'học tập'
    cart.addItem(sampleDrink, { size: 'M', quantity: 2 })

    await Promise.resolve()

    const saved = JSON.parse(localStorage.getItem('smart_drink_cart_v1'))
    expect(saved.items).toHaveLength(1)
    expect(saved.occasion).toBe('học tập')

    setActivePinia(createPinia())
    const restored = useCartStore()
    expect(restored.items).toHaveLength(1)
    expect(restored.items[0].size).toBe('M')
    expect(restored.occasion).toBe('học tập')

    restored.clear()
    expect(localStorage.getItem('smart_drink_cart_v1')).toBeNull()

    localStorage.setItem('smart_drink_cart_v1', '{broken-json')
    setActivePinia(createPinia())
    const fallback = useCartStore()
    expect(fallback.items).toEqual([])
  })

  it('respects fixed hot-only and cold-only drink temperature constraints', () => {
    const cart = useCartStore()

    cart.addItem({ id: 1, name: 'Cacao nóng', category: 'chocolate', price: 38000, temperature_type: 'hot' })
    cart.addItem({ id: 2, name: 'Trà chanh', category: 'tea', price: 25000, temperature_type: 'cold' }, { serving_temperature: 'hot' })

    expect(cart.items[0].serving_temperature).toBe('hot')
    expect(cart.items[0].ice_level).toBe('no_ice')
    expect(cart.items[1].serving_temperature).toBe('cold')
  })

  it('uses preference defaults and weather context when options are omitted', () => {
    const pref = usePreferenceStore()
    pref.setPreference({ sugar_level_default: '30', ice_level_default: 'less_ice' })

    const cart = useCartStore()
    cart.addItem(sampleDrink)

    expect(cart.items[0].sugar_level).toBe('30')
    expect(cart.items[0].ice_level).toBe('less_ice')
  })
})
