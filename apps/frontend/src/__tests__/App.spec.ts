import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import App from '../App.vue'

type Fetch = (url: string, options?: RequestInit) => Promise<Response>
const response = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
const engineer = { id: 'u1', name: 'مهندس العمليات', roles: ['PROCESS_ENGINEER'], permissions: ['*'] }

/** Answers by path; an unknown session check is refused as the server does without a cookie. */
function stubApi(routes: Record<string, () => Response>) {
  const mock = vi.fn<Fetch>().mockImplementation((url: string) => {
    const key = Object.keys(routes).find(path => String(url).includes(path))
    return Promise.resolve(key ? routes[key]!() : String(url).includes('/auth/me') ? response({ message: 'Unauthenticated' }, 401) : response({ data: {} }))
  })
  vi.stubGlobal('fetch', mock)
  return mock
}
async function open() { const wrapper = mount(App); await flushPromises(); return wrapper }
async function signIn(wrapper: Awaited<ReturnType<typeof open>>) {
  await wrapper.get('input[type=email]').setValue('engineer@example.test')
  await wrapper.get('input[type=password]').setValue('a-long-password')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

beforeEach(() => { history.replaceState(null, '') })
afterEach(() => { vi.unstubAllGlobals() })

describe('IDPS console', () => {
  it('requires sign in before showing operational data', async () => {
    stubApi({})
    const wrapper = await open()
    expect(wrapper.find('input[type=email]').exists()).toBe(true)
    expect(wrapper.text()).toContain('تسجيل الدخول')
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
  })

  it('shows rejected credentials without exposing a protected console', async () => {
    stubApi({ '/auth/login': () => response({ message: 'بيانات الدخول غير صحيحة' }, 422) })
    const wrapper = await open()
    await signIn(wrapper)
    expect(wrapper.get('[role=alert]').text()).toContain('بيانات الدخول غير صحيحة')
    expect(wrapper.find('nav').exists()).toBe(false)
  })

  it('never handles a token and displays empty approved-data state', async () => {
    const blockedStorage = { setItem: () => { throw new Error('Authentication must not persist tokens') } }
    vi.stubGlobal('localStorage', blockedStorage)
    vi.stubGlobal('sessionStorage', blockedStorage)
    const fetchMock = stubApi({ '/auth/login': () => response({ user: engineer }) })
    const wrapper = await open()
    await signIn(wrapper)
    expect(wrapper.find('nav').exists()).toBe(true)
    expect(wrapper.text()).toContain('لا توجد مؤشرات متاحة')
    const headers = new Headers(fetchMock.mock.calls.find(([url]) => String(url).includes('/dashboard'))?.[1]?.headers)
    expect(headers.has('Authorization')).toBe(false)
    expect([headers.get('X-IDPS-Client'), headers.get('X-IDPS-User')]).toEqual(['web', 'u1'])
  })

  it('returns to the same page after a refresh and signs out when the session ends', async () => {
    let active = true
    stubApi({ '/auth/me': () => active ? response({ user: engineer }) : response({}, 401), '/tank-balances': () => active ? response({ data: { as_of: '2026-01-01 10:00:00', period_month: '2026-01', tanks: [], feed_comparison: [] } }) : response({}, 401) })
    const first = await open()
    await first.findAll('nav button').find(button => button.text().includes('أرصدة الخزانات'))!.trigger('click')
    await flushPromises()
    first.unmount()
    const refreshed = await open()
    expect(refreshed.get('h1').text()).toBe('أرصدة الخزانات')
    active = false
    await refreshed.findAll('button').find(button => button.text().includes('تحديث'))!.trigger('click')
    await flushPromises()
    expect(refreshed.get('[role=alert]').text()).toContain('انتهت الجلسة')
    expect(refreshed.find('nav').exists()).toBe(false)
  })

  it('does not claim to be signed out when the server could not end the session', async () => {
    stubApi({ '/auth/me': () => response({ user: engineer }), '/auth/logout': () => response({}, 503) })
    const wrapper = await open()
    await wrapper.get('.logout-button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('لم يكتمل تسجيل الخروج')
    expect(wrapper.find('nav').exists()).toBe(true)
  })

  it('changes the password and explains a wrong current password', async () => {
    let correct = false
    const fetchMock = stubApi({ '/auth/me': () => response({ user: engineer }), '/auth/password': () => correct ? response({ data: { changed: true } }) : response({ message: 'x', errors: { current_password: ['كلمة المرور الحالية غير صحيحة.'] } }, 422) })
    const wrapper = await open()
    await wrapper.findAll('button').find(button => button.text() === 'كلمة المرور')!.trigger('click')
    const fill = async (values: string[]) => { for (const [index, input] of wrapper.findAll('input[type=password]').entries()) await input.setValue(values[index]); await wrapper.get('form').trigger('submit'); await flushPromises() }
    await fill(['old-password-1', 'new-password-12', 'different-one-12'])
    expect(wrapper.text()).toContain('غير مطابق')
    expect(fetchMock.mock.calls.some(([url]) => String(url).includes('/auth/password'))).toBe(false)
    await fill(['old-password-1', 'new-password-12', 'new-password-12'])
    expect(wrapper.text()).toContain('كلمة المرور الحالية غير صحيحة')
    correct = true
    await fill(['old-password-1', 'new-password-12', 'new-password-12'])
    expect(wrapper.text()).toContain('تغيّرت كلمة المرور')
  })

  it('shows a permission error and never replaces missing results with zero', async () => {
    stubApi({ '/auth/login': () => response({ user: { id: 'u1', name: 'قارئ', roles: [], permissions: [] } }), '/dashboard': () => response({ message: 'غير مصرح بالوصول' }, 403) })
    const wrapper = await open()
    await signIn(wrapper)
    expect(wrapper.get('[role=alert]').text()).toContain('غير مصرح بالوصول')
    expect(wrapper.text()).not.toContain('100%')
  })
})
