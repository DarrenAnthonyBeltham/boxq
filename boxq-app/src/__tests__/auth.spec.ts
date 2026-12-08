import { describe, it, expect, beforeEach, vi } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useAuthStore } from '../stores/auth'
import api from '../services/api'

vi.mock('../services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}))

describe('useAuthStore', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('sets and clears auth state and localStorage', () => {
    const store = useAuthStore()
    expect(store.isAuthenticated).toBe(false)
    expect(store.userRole).toBe('employee')

    store.setAuth(
      { id: '1', name: 'Adeline', email: 'adeline@example.com', role: 'finance', department: 'Finance' },
      'tok_1|secret'
    )

    expect(store.isAuthenticated).toBe(true)
    expect(store.userRole).toBe('finance')
    expect(localStorage.getItem('token')).toBe('tok_1|secret')

    store.clearAuth()
    expect(store.isAuthenticated).toBe(false)
    expect(localStorage.getItem('token')).toBeNull()
  })

  it('updates user from /user on checkAuth', async () => {
    localStorage.setItem('token', 'tok_1|secret')
    setActivePinia(createPinia())
    const store = useAuthStore()

    vi.mocked(api.get).mockResolvedValueOnce({
      data: { id: '1', name: 'Adeline', email: 'adeline@example.com', role: 'manager', department: 'Engineering' },
    })

    const ok = await store.checkAuth()
    expect(ok).toBe(true)
    expect(store.user?.role).toBe('manager')
  })
})
