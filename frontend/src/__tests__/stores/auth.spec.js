import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

const apiMock = vi.hoisted(() => ({
  login: vi.fn(),
  register: vi.fn(),
  logout: vi.fn(),
}))

const echoMock = vi.hoisted(() => ({
  reconnectEcho: vi.fn(),
  disconnectEcho: vi.fn(),
}))

vi.mock('@/services/api', () => ({
  authApi: apiMock,
  preferencesApi: { show: vi.fn(), update: vi.fn() },
  recommendationsApi: { context: vi.fn(), list: vi.fn(), ask: vi.fn(), trackEvent: vi.fn() },
}))

vi.mock('@/services/echo', () => echoMock)

import { useAuthStore } from '@/stores/auth'
import { usePreferenceStore } from '@/stores/preference'
import publicRouter from '@/router/public'
import adminRouter from '@/router/admin'

describe('useAuthStore and surface router guards', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.clearAllMocks()
    setActivePinia(createPinia())
  })

  afterEach(() => {
    localStorage.clear()
  })

  it('persists token and user on login/register and reconnects echo', async () => {
    apiMock.login.mockResolvedValueOnce({
      data: {
        token: 'tok-login-1',
        data: { id: 10, name: 'An', email: 'an@example.com', role: 'customer' },
      },
    })

    const auth = useAuthStore()
    const user = await auth.login('an@example.com', 'secret')

    expect(auth.isAuthenticated).toBe(true)
    expect(user.email).toBe('an@example.com')
    expect(localStorage.getItem('auth_token')).toBe('tok-login-1')
    expect(echoMock.reconnectEcho).toHaveBeenCalledTimes(1)

    apiMock.register.mockResolvedValueOnce({
      data: {
        token: 'tok-reg-2',
        data: { id: 11, name: 'Binh', email: 'binh@example.com', role: 'customer' },
      },
    })

    const registered = await auth.register({ name: 'Binh', email: 'binh@example.com', password: 'secret' })
    expect(registered.id).toBe(11)
    expect(localStorage.getItem('auth_token')).toBe('tok-reg-2')
  })

  it('hydrates stored session from localStorage and clears preference & echo on logout', async () => {
    localStorage.setItem('auth_token', 'stored-tok')
    localStorage.setItem('auth_user', JSON.stringify({ id: 3, name: 'Lan', role: 'customer' }))

    const auth = useAuthStore()
    const pref = usePreferenceStore()
    pref.setPreference({ taste_tags: ['sweet'] })

    expect(auth.isAuthenticated).toBe(true)
    expect(auth.user?.name).toBe('Lan')

    apiMock.logout.mockRejectedValueOnce(new Error('expired'))
    await auth.logout()

    expect(auth.isAuthenticated).toBe(false)
    expect(auth.user).toBeNull()
    expect(pref.preference).toBeNull()
    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(echoMock.disconnectEcho).toHaveBeenCalledTimes(1)
  })

  it('enforces public router requiresAuth and guest guards', async () => {
    await publicRouter.push('/preferences')
    expect(publicRouter.currentRoute.value.name).toBe('login')

    const auth = useAuthStore()
    auth.token = 'cust-tok'
    auth.user = { id: 5, role: 'customer' }

    await publicRouter.push('/')
    await publicRouter.push('/login')
    expect(publicRouter.currentRoute.value.name).toBe('home')
  })

  it('enforces admin router requiresAdmin guard and clears non-admin local session', async () => {
    const auth = useAuthStore()
    auth.token = 'cust-tok'
    auth.user = { id: 5, role: 'customer' }

    await adminRouter.push('/admin/orders')
    expect(adminRouter.currentRoute.value.name).toBe('login')
    expect(auth.isAuthenticated).toBe(false)

    auth.token = 'adm-tok'
    auth.user = { id: 1, role: 'admin' }
    await adminRouter.push('/admin/orders')
    expect(adminRouter.currentRoute.value.name).toBe('admin-orders')
  })

  it('recovers safely when stored auth_user JSON is corrupted', () => {
    localStorage.setItem('auth_token', 'tok-123')
    localStorage.setItem('auth_user', '{invalid')

    const auth = useAuthStore()
    expect(auth.isAuthenticated).toBe(true)
    expect(auth.user).toBeNull()
  })

  it('redirects authenticated admin away from admin login guest route', async () => {
    const auth = useAuthStore()
    auth.token = 'adm-tok'
    auth.user = { id: 1, role: 'admin' }

    await adminRouter.push('/login')
    expect(adminRouter.currentRoute.value.name).toBe('admin-orders')
  })
})
