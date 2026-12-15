import { describe, it, expect, vi, beforeEach } from 'vitest'

const userApi = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }))
const adminApi = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('@/services/apiClient', () => ({ default: userApi }))
vi.mock('@/features/admin/services/adminApiClient', () => ({
  default: adminApi,
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
}))

import { adminPushClient, useAdminPush, resetAdminPushState } from '../adminPush'
import * as userPush from '@/features/notification/push/webPush'

const KEY = 'BGa-Woq2wPJvvXNVVgHvv432WHrboAtHW2ZMxc_IyBli0CrEOzM6IGWt3RvHFypZjRevEsqNpHTZZ0hCUovGAE8'
const ORIGIN = window.location.origin

function makeSubscription(endpoint: string) {
  return {
    endpoint,
    toJSON: () => ({ endpoint, keys: { p256dh: 'p', auth: 'a' } }),
    unsubscribe: vi.fn().mockResolvedValue(true),
  }
}

function makeRegistration(scopePath: string, subscription: ReturnType<typeof makeSubscription> | null) {
  return {
    scope: `${ORIGIN}${scopePath}`,
    active: {},
    pushManager: {
      getSubscription: vi.fn().mockResolvedValue(subscription),
      subscribe: vi.fn().mockResolvedValue(makeSubscription(`https://push.example${scopePath}new`)),
    },
  }
}

let rootRegistration: ReturnType<typeof makeRegistration>
let adminRegistration: ReturnType<typeof makeRegistration>
const swContainer = {
  register: vi.fn(),
  getRegistration: vi.fn(),
  ready: Promise.resolve(null as unknown),
}

function setPermission(permission: NotificationPermission): void {
  const win = window as unknown as Record<string, unknown>
  win.Notification = Object.assign(function () {}, {
    permission,
    requestPermission: vi.fn().mockResolvedValue('granted'),
  })
}

describe('adminPush', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    adminPushClient.resetVapidPublicKeyCache()
    userPush.resetVapidPublicKeyCache()
    resetAdminPushState()

    rootRegistration = makeRegistration('/', makeSubscription('https://push.example/user'))
    adminRegistration = makeRegistration('/admin/', null)
    swContainer.ready = Promise.resolve(rootRegistration)
    swContainer.register.mockImplementation(async (_url: string, opts: { scope: string }) =>
      opts.scope === '/admin/' ? adminRegistration : rootRegistration,
    )
    swContainer.getRegistration.mockImplementation(async (scope: string) =>
      scope === '/admin/' ? adminRegistration : rootRegistration,
    )

    Object.defineProperty(navigator, 'userAgent', { value: 'Mozilla/5.0 (Linux; Android 14) Chrome/130', configurable: true })
    Object.defineProperty(navigator, 'serviceWorker', { value: swContainer, configurable: true })
    ;(window as unknown as Record<string, unknown>).PushManager = class {
      static supportedContentEncodings = ['aes128gcm']
    }
    setPermission('default')

    adminApi.get.mockResolvedValue({
      data: { data: { mail: { state: 'ok' }, push: { public_key: KEY, devices_count: 0 } } },
    })
    adminApi.post.mockResolvedValue({})
    adminApi.delete.mockResolvedValue({})
    userApi.get.mockResolvedValue({ data: { data: { public_key: KEY } } })
    userApi.post.mockResolvedValue({})
  })

  it('reads the public key from the admin alerts status', async () => {
    expect(await adminPushClient.fetchVapidPublicKey()).toBe(KEY)
    expect(adminApi.get).toHaveBeenCalledWith('/admin/alerts/status')
    expect(userApi.get).not.toHaveBeenCalled()
  })

  it('registers its own /admin/ scope and posts to the admin endpoint', async () => {
    expect(await adminPushClient.subscribeThisDevice()).toBe('enabled')

    expect(swContainer.register).toHaveBeenCalledWith('/sw.js', { scope: '/admin/' })
    expect(swContainer.register).not.toHaveBeenCalledWith('/sw.js', { scope: '/' })
    expect(adminRegistration.pushManager.subscribe).toHaveBeenCalled()
    expect(rootRegistration.pushManager.subscribe).not.toHaveBeenCalled()
    expect(adminApi.post).toHaveBeenCalledWith('/admin/push-subscriptions', {
      endpoint: 'https://push.example/admin/new',
      keys: { p256dh: 'p', auth: 'a' },
      content_encoding: 'aes128gcm',
    })
    expect(userApi.post).not.toHaveBeenCalled()
  })

  it('looks up the /admin/ registration and deletes on the admin endpoint', async () => {
    const adminSub = makeSubscription('https://push.example/admin')
    adminRegistration = makeRegistration('/admin/', adminSub)

    await adminPushClient.unsubscribeThisDevice()

    expect(swContainer.getRegistration).toHaveBeenCalledWith('/admin/')
    expect(adminApi.delete).toHaveBeenCalledWith('/admin/push-subscriptions', {
      data: { endpoint: 'https://push.example/admin' },
    })
    expect(adminSub.unsubscribe).toHaveBeenCalled()
  })

  it('never touches the user (/) registration when no /admin/ registration exists yet', async () => {
    // getRegistration('/admin/') falls back to the longest matching scope: the root one.
    swContainer.getRegistration.mockResolvedValue(rootRegistration)
    setPermission('granted')

    expect(await adminPushClient.getExistingSubscription()).toBeNull()
    await adminPushClient.unsubscribeThisDevice()
    await useAdminPush().refresh()

    const userSub = await rootRegistration.pushManager.getSubscription()
    expect(userSub.unsubscribe).not.toHaveBeenCalled()
    expect(adminApi.post).not.toHaveBeenCalled()
    expect(adminApi.delete).not.toHaveBeenCalled()
    expect(useAdminPush().status.value).toBe('disabled')
  })

  it('a failed /admin/ registration is an error (toast), never a silent fallback on /', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    swContainer.register.mockRejectedValue(new Error('SecurityError'))

    expect(await useAdminPush().enable()).toBe('error')
    expect(rootRegistration.pushManager.subscribe).not.toHaveBeenCalled()
    expect(adminApi.post).not.toHaveBeenCalled()
  })

  it('admin state skips the e-mail verification check', async () => {
    await useAdminPush().refresh()
    expect(useAdminPush().status.value).toBe('disabled')
  })

  it('the user instance still uses the root scope and the user endpoints', async () => {
    expect(await userPush.subscribeThisDevice()).toBe('enabled')

    expect(swContainer.register).toHaveBeenCalledWith('/sw.js', { scope: '/' })
    expect(userApi.post).toHaveBeenCalledWith('/me/push-subscriptions', expect.any(Object))
    expect(adminApi.post).not.toHaveBeenCalled()
  })
})
