import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'

const pushMock = vi.hoisted(() => vi.fn())
const ordersApiMock = vi.hoisted(() => ({
  history: vi.fn(),
  cancel: vi.fn(),
}))
const ratingsApiMock = vi.hoisted(() => ({
  list: vi.fn(),
  create: vi.fn(),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: pushMock }),
}))

vi.mock('@/services/api', () => ({
  authApi: { login: vi.fn(), register: vi.fn(), logout: vi.fn() },
  ordersApi: ordersApiMock,
  ratingsApi: ratingsApiMock,
  preferencesApi: { show: vi.fn(), update: vi.fn() },
  recommendationsApi: { context: vi.fn(), list: vi.fn(), ask: vi.fn(), trackEvent: vi.fn() },
}))

vi.mock('@/services/echo', () => ({
  getEcho: vi.fn(() => null),
  reconnectEcho: vi.fn(),
  disconnectEcho: vi.fn(),
}))

import OrderHistoryView from '@/views/OrderHistoryView.vue'
import { useAuthStore } from '@/stores/auth'

function mountOrderHistory() {
  return mount(OrderHistoryView, {
    global: {
      stubs: {
        AppNavbar: { template: '<header data-testid="navbar-stub" />' },
      },
    },
  })
}

const pageOneOrders = [
  {
    id: 21,
    status: 'pending',
    payment_method: 'cash',
    payment_status: 'unpaid',
    total_price: 45000,
    created_at: '2026-11-29T10:00:00Z',
    context_snapshot: { order_type: 'dine_in' },
    items: [
      {
        id: 201,
        drink_id: 5,
        drink_name: 'Cà phê sữa đá',
        drink_category: 'coffee',
        quantity: 1,
        size: 'M',
        sugar_level: '70',
        ice_level: 'normal_ice',
        subtotal: 45000,
      },
    ],
  },
]

const pageTwoOrders = [
  {
    id: 10,
    status: 'done',
    payment_method: 'online_qr',
    payment_status: 'paid',
    total_price: 55000,
    created_at: '2026-11-28T09:00:00Z',
    context_snapshot: { order_type: 'takeaway' },
    items: [
      {
        id: 101,
        drink_id: 8,
        drink_name: 'Trà sen vàng',
        drink_category: 'tea',
        quantity: 1,
        size: 'L',
        sugar_level: '50',
        ice_level: 'less_ice',
        subtotal: 55000,
      },
    ],
  },
]

describe('OrderHistoryView', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.clearAllMocks()
    setActivePinia(createPinia())
    const auth = useAuthStore()
    auth.token = 'cust-tok'
    auth.user = { id: 7, name: 'Khách test', role: 'customer' }
  })

  it('paginates across pages and retains existing ratings map without redundant ratings fetch', async () => {
    ordersApiMock.history
      .mockResolvedValueOnce({
        data: { data: pageOneOrders, meta: { current_page: 1, last_page: 2, total: 11 } },
      })
      .mockResolvedValueOnce({
        data: { data: pageTwoOrders, meta: { current_page: 2, last_page: 2, total: 11 } },
      })

    ratingsApiMock.list.mockResolvedValueOnce({
      data: {
        data: [{ id: 88, order_id: 10, drink_id: 8, rating: 5, comment: 'Rất ngon' }],
      },
    })

    const wrapper = mountOrderHistory()
    await flushPromises()

    expect(ordersApiMock.history).toHaveBeenCalledWith({ page: 1 })
    expect(wrapper.text()).toContain('Đơn #21')
    expect(wrapper.text()).toContain('Trang 1 / 2')

    await wrapper.get('[data-testid="pagination-next"]').trigger('click')
    await flushPromises()

    expect(ordersApiMock.history).toHaveBeenLastCalledWith({ page: 2 })
    expect(ratingsApiMock.list).toHaveBeenCalledTimes(1)
    expect(wrapper.text()).toContain('Đơn #10')
    expect(wrapper.text()).toContain('Đã đánh giá · Đã khóa')
  })

  it('submits rating on a done order and immediately locks form controls', async () => {
    ordersApiMock.history.mockResolvedValueOnce({
      data: { data: pageTwoOrders, meta: { current_page: 1, last_page: 1, total: 1 } },
    })
    ratingsApiMock.list.mockResolvedValueOnce({ data: { data: [] } })
    ratingsApiMock.create.mockResolvedValueOnce({
      data: { data: { id: 91, order_id: 10, drink_id: 8, rating: 5, comment: 'Quá tuyệt!' } },
    })

    const wrapper = mountOrderHistory()
    await flushPromises()

    const starButtons = wrapper.findAll('ul li button')
    await starButtons[4].trigger('click')

    const input = wrapper.get('input[placeholder="Nhận xét (tuỳ chọn)"]')
    await input.setValue('Quá tuyệt!')

    const submitBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Gửi đánh giá'))
    await submitBtn.trigger('click')
    await flushPromises()

    expect(ratingsApiMock.create).toHaveBeenCalledWith({
      order_id: 10,
      drink_id: 8,
      rating: 5,
      comment: 'Quá tuyệt!',
    })
    expect(wrapper.text()).toContain('Đã đánh giá · Đã khóa')
    expect(wrapper.text()).toContain('Đánh giá đã gửi không thể chỉnh sửa.')
    expect(wrapper.get('input[placeholder="Nhận xét (tuỳ chọn)"]').attributes('disabled')).toBeDefined()
  })

  it('cancels a pending order and reloads the current page', async () => {
    ordersApiMock.history
      .mockResolvedValueOnce({
        data: { data: pageOneOrders, meta: { current_page: 1, last_page: 1, total: 1 } },
      })
      .mockResolvedValueOnce({
        data: {
          data: [{ ...pageOneOrders[0], status: 'cancelled' }],
          meta: { current_page: 1, last_page: 1, total: 1 },
        },
      })
    ratingsApiMock.list.mockResolvedValueOnce({ data: { data: [] } })
    ordersApiMock.cancel.mockResolvedValueOnce({ data: { data: { ...pageOneOrders[0], status: 'cancelled' } } })

    const wrapper = mountOrderHistory()
    await flushPromises()

    const cancelBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Huỷ đơn'))
    await cancelBtn.trigger('click')
    await flushPromises()

    expect(ordersApiMock.cancel).toHaveBeenCalledWith(21)
    expect(ordersApiMock.history).toHaveBeenLastCalledWith({ page: 1 })
    expect(wrapper.text()).toContain('Đã huỷ')
  })

  it('validates that user selects at least 1 star before submitting a rating', async () => {
    ordersApiMock.history.mockResolvedValueOnce({
      data: { data: pageTwoOrders, meta: { current_page: 1, last_page: 1, total: 1 } },
    })
    ratingsApiMock.list.mockResolvedValueOnce({ data: { data: [] } })

    const wrapper = mountOrderHistory()
    await flushPromises()

    const submitBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Gửi đánh giá'))
    await submitBtn.trigger('click')
    await flushPromises()

    expect(ratingsApiMock.create).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Vui lòng chọn số sao.')
  })

  it('shows empty order history call-to-action and navigates home on click', async () => {
    ordersApiMock.history.mockResolvedValueOnce({
      data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } },
    })
    ratingsApiMock.list.mockResolvedValueOnce({ data: { data: [] } })

    const wrapper = mountOrderHistory()
    await flushPromises()

    expect(wrapper.text()).toContain('Bạn chưa có đơn hàng nào')
    const orderNowBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Đặt đồ ngay'))
    await orderNowBtn.trigger('click')
    expect(pushMock).toHaveBeenCalledWith({ name: 'home' })
  })

  it('rewinds to previous page when reloading an empty page after cancelling', async () => {
    ordersApiMock.history
      .mockResolvedValueOnce({
        data: { data: pageOneOrders, meta: { current_page: 1, last_page: 2, total: 11 } },
      })
      .mockResolvedValueOnce({
        data: { data: pageOneOrders, meta: { current_page: 2, last_page: 2, total: 11 } },
      })
      .mockResolvedValueOnce({
        data: { data: [], meta: { current_page: 2, last_page: 1, total: 10 } },
      })
      .mockResolvedValueOnce({
        data: { data: pageOneOrders, meta: { current_page: 1, last_page: 1, total: 10 } },
      })

    ratingsApiMock.list.mockResolvedValueOnce({ data: { data: [] } })
    ordersApiMock.cancel.mockResolvedValueOnce({ data: { data: { ...pageOneOrders[0], status: 'cancelled' } } })

    const wrapper = mountOrderHistory()
    await flushPromises()

    await wrapper.get('[data-testid="pagination-next"]').trigger('click')
    await flushPromises()

    const cancelBtn = wrapper.findAll('button').find((btn) => btn.text().includes('Huỷ đơn'))
    await cancelBtn.trigger('click')
    await flushPromises()

    expect(ordersApiMock.history).toHaveBeenLastCalledWith({ page: 1 })
    expect(wrapper.text()).toContain('Đơn #21')
  })
})
