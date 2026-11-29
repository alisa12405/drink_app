import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'

const pushMock = vi.hoisted(() => vi.fn())
const prefApiMock = vi.hoisted(() => ({ show: vi.fn() }))
const recApiMock = vi.hoisted(() => ({
  context: vi.fn(),
  list: vi.fn(),
  ask: vi.fn(),
  trackEvent: vi.fn(),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: pushMock }),
}))

vi.mock('@/services/api', () => ({
  authApi: { login: vi.fn(), register: vi.fn(), logout: vi.fn() },
  preferencesApi: prefApiMock,
  recommendationsApi: recApiMock,
}))

vi.mock('@/services/echo', () => ({
  reconnectEcho: vi.fn(),
  disconnectEcho: vi.fn(),
}))

import RecommendationBanner from '@/components/menu/RecommendationBanner.vue'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'
import { useRecommendationStore } from '@/stores/recommendation'

function mountBanner() {
  return mount(RecommendationBanner, {
    global: {
      stubs: {
        AiBaristaBox: { template: '<div data-testid="ai-barista-stub" />' },
        DrinkDetailModal: { template: '<div data-testid="drink-detail-stub" />' },
        Teleport: { template: '<div><slot /></div>' },
      },
    },
  })
}

const sampleRecommendations = [
  {
    rank: 1,
    score: 0.92,
    explanation: 'Hợp vị trà xanh thanh mát và thời tiết nóng.',
    score_breakdown: { semantic: 0.9, context_popularity: 0.8 },
    drink: { id: 12, name: 'Trà đào cam sả', category: 'fruit_tea', price: 42000, temperature_type: 'cold' },
  },
  {
    rank: 2,
    score: 0.87,
    explanation: 'Ít ngọt, dễ uống cả ngày.',
    score_breakdown: { semantic: 0.85 },
    drink: { id: 15, name: 'Matcha Latte', category: 'matcha', price: 48000, temperature_type: 'both' },
  },
]

describe('RecommendationBanner', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    sessionStorage.clear()
    vi.clearAllMocks()
    setActivePinia(createPinia())
    recApiMock.context.mockResolvedValue({
      data: { data: { hour: 14, weather: 'clear', temperature: 32.5, location_used: true, location_name: 'Hà Nội' } },
    })
    recApiMock.trackEvent.mockResolvedValue({ data: { ok: true } })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('opens login prompt modal when an unauthenticated guest clicks recommendation CTA', async () => {
    const wrapper = mountBanner()
    await flushPromises()

    const cta = wrapper.findAll('button').find((btn) => btn.text().includes('Nhận gợi ý cho bạn'))
    expect(cta).toBeTruthy()
    await cta.trigger('click')

    expect(wrapper.text()).toContain('Đăng nhập để nhận gợi ý của bạn')
    expect(recApiMock.list).not.toHaveBeenCalled()
  })

  it('shows skeleton while loading, renders top items + cache/allergy badges, and adds drink to cart', async () => {
    const auth = useAuthStore()
    auth.token = 'user-tok'
    auth.user = { id: 2, name: 'Khách', role: 'customer' }

    prefApiMock.show.mockResolvedValueOnce({
      data: { data: { updated_at: '2026-11-29T10:00:00Z', taste_tags: ['thanh mát'] } },
    })

    let resolveRecs
    recApiMock.list.mockReturnValueOnce(
      new Promise((resolve) => {
        resolveRecs = resolve
      }),
    )

    const wrapper = mountBanner()
    await flushPromises()

    const cta = wrapper.findAll('button').find((btn) => btn.text().includes('Nhận gợi ý cho bạn'))
    await cta.trigger('click')
    await flushPromises()

    expect(wrapper.findAll('.animate-pulse')).toHaveLength(5)

    resolveRecs({
      data: {
        data: sampleRecommendations,
        meta: {
          strategy: 'hybrid_llm',
          user_tier: 'active',
          cache_hit: true,
          recommendation_log_id: 99,
          reason_summary: 'Trời nắng 32.5°C, ưu tiên nhóm trà trái cây giải nhiệt.',
          filter_summary: { removed_by_allergy: 2 },
        },
      },
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Trà đào cam sả')
    expect(wrapper.text()).toContain('Phản hồi nhanh từ bộ nhớ đệm')
    expect(wrapper.text()).toContain('Đã tự động loại trừ 2 món theo lưu ý dị ứng của bạn')

    const cart = useCartStore()
    const addButtons = wrapper.findAll('button').filter((btn) => btn.text().includes('Thêm vào giỏ'))
    await addButtons[0].trigger('click')

    expect(cart.totalQuantity).toBe(1)
    expect(cart.items[0].name).toBe('Trà đào cam sả')
    expect(recApiMock.trackEvent).toHaveBeenCalledWith(99, {
      drink_id: 12,
      event_type: 'add_to_cart',
      rank_position: 1,
    })
  })

  it('starts Retry-After countdown and disables button when backend responds 429', async () => {
    const auth = useAuthStore()
    auth.token = 'user-tok'
    auth.user = { id: 2, name: 'Khách', role: 'customer' }
    prefApiMock.show.mockResolvedValueOnce({
      data: { data: { updated_at: '2026-11-29T10:00:00Z', taste_tags: ['ít ngọt'] } },
    })

    recApiMock.list.mockRejectedValueOnce({
      response: {
        status: 429,
        headers: { 'retry-after': '12' },
        data: { message: 'Bạn đã yêu cầu gợi ý quá nhanh.' },
      },
    })

    const wrapper = mountBanner()
    await flushPromises()

    const cta = wrapper.findAll('button').find((btn) => btn.text().includes('Nhận gợi ý cho bạn'))
    await cta.trigger('click')
    await flushPromises()

    const recStore = useRecommendationStore()
    expect(recStore.cooldownSeconds).toBe(12)
    expect(wrapper.text()).toContain('Thử lại sau 12s')
    expect(wrapper.text()).toContain('Bạn đã yêu cầu gợi ý quá nhanh.')

    const throttledButton = wrapper.findAll('button').find((btn) => btn.text().includes('Thử lại sau 12s'))
    expect(throttledButton.attributes('disabled')).toBeDefined()

    vi.advanceTimersByTime(3000)
    await flushPromises()
    expect(recStore.cooldownSeconds).toBe(9)
    expect(wrapper.text()).toContain('Thử lại sau 9s')
  })

  it('prompts preference modal if user has not declared preferences and allows skipping to fetch', async () => {
    const auth = useAuthStore()
    auth.token = 'user-tok'
    auth.user = { id: 2, name: 'Khách mới', role: 'customer' }

    prefApiMock.show.mockResolvedValueOnce({
      data: { data: { updated_at: null, taste_tags: [], avoid_allergens: [] } },
    })
    recApiMock.list.mockResolvedValueOnce({
      data: { data: sampleRecommendations, meta: { strategy: 'popular', reason_summary: 'Gợi ý cơ bản.' } },
    })

    const wrapper = mountBanner()
    await flushPromises()

    const cta = wrapper.findAll('button').find((btn) => btn.text().includes('Nhận gợi ý cho bạn'))
    await cta.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Bạn chưa khai báo sở thích')

    const skipBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Bỏ qua, nhận gợi ý cơ bản'))
    await skipBtn.trigger('click')
    await flushPromises()

    expect(recApiMock.list).toHaveBeenCalledTimes(1)
    expect(wrapper.text()).toContain('Matcha Latte')
  })

  it('shows allergy_filtered_empty guidance and navigates to preferences on click', async () => {
    const auth = useAuthStore()
    auth.token = 'user-tok'
    auth.user = { id: 2, name: 'Khách', role: 'customer' }
    prefApiMock.show.mockResolvedValueOnce({
      data: { data: { updated_at: '2026-11-29T10:00:00Z', avoid_allergens: ['dairy', 'caffeine'] } },
    })
    recApiMock.list.mockResolvedValueOnce({
      data: {
        data: [],
        meta: {
          strategy: 'allergy_filtered_empty',
          reason_summary: 'Toàn bộ món đều xung đột dị ứng đã khai báo.',
        },
      },
    })

    const wrapper = mountBanner()
    await flushPromises()

    const cta = wrapper.findAll('button').find((btn) => btn.text().includes('Nhận gợi ý cho bạn'))
    await cta.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Toàn bộ món đều xung đột dị ứng đã khai báo.')
    const adjustBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Điều chỉnh dị ứng'))
    await adjustBtn.trigger('click')
    expect(pushMock).toHaveBeenCalledWith({ name: 'preferences' })
  })

  it('passes admin strategy_override when an admin uses demo mode selector', async () => {
    const auth = useAuthStore()
    auth.token = 'adm-tok'
    auth.user = { id: 1, name: 'Admin', role: 'admin' }
    prefApiMock.show.mockResolvedValueOnce({
      data: { data: { updated_at: '2026-11-29T10:00:00Z', taste_tags: ['đậm vị'] } },
    })
    recApiMock.list.mockResolvedValueOnce({
      data: {
        data: sampleRecommendations,
        meta: { strategy: 'semantic', experiment_variant: 'admin_override', latency_ms: 42 },
      },
    })

    const wrapper = mountBanner()
    await flushPromises()

    const strategySelect = wrapper.get('select[aria-label="Chiến lược AI (Demo)"]')
    await strategySelect.setValue('semantic')

    const cta = wrapper.findAll('button').find((btn) => btn.text().includes('Nhận gợi ý cho bạn'))
    await cta.trigger('click')
    await flushPromises()

    expect(recApiMock.list).toHaveBeenCalledWith({ strategy_override: 'semantic' })
    expect(wrapper.text()).toContain('semantic · admin_override · 42ms')
  })
})
