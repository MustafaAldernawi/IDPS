import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import App from '../App.vue'
import UnitPerformance from '../components/UnitPerformance.vue'

const response = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
function stubApi(permissions: string[], routes: Record<string, unknown> = {}) {
  const mock = vi.fn<(url: string) => Promise<Response>>((url) => {
    const key = Object.keys(routes).find(path => String(url).includes(path))
    return Promise.resolve(response(String(url).includes('/auth/me') ? { user: { id: 'u1', name: 'مراجع', roles: [], permissions } } : key ? routes[key] : { data: [] }))
  })
  vi.stubGlobal('fetch', mock)
  return mock
}
beforeEach(() => { history.replaceState(null, '') })
afterEach(() => { vi.unstubAllGlobals() })

describe('operating indicators', () => {
  it('shows factors and never turns a missing total into zero', async () => {
    const totals = { service_factor: '35.59', productivity_factor: null, operating_days: '21.000', stopped_days: '38.000', feed: '48707.000000', target: null, unit_status: 'missing_target' }
    const api = vi.fn<(path: string) => Promise<unknown>>((path) => Promise.resolve(path.startsWith('/catalogs') ? { data: [{ id: 'a', name_ar: 'وحدة أسفلت الزاوية' }] } : { data: { months: [], totals, products: { rows: [], difference: null, difference_pct: null } } }))
    const wrapper = mount(UnitPerformance, { props: { api: api as never } })
    await flushPromises()
    await wrapper.get('select').setValue('a')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const values = Object.fromEntries(wrapper.findAll('dl div').map(item => [item.get('dt').text(), item.get('dd').text()]))
    expect(values['معامل الخدمة']).toContain('%')
    expect(values['معامل الإنتاجية']).toBe('—')
    expect(values['المستهدف']).toBe('—')
  })
})

describe('waiting for your approval', () => {
  it('counts the waiting records and opens them filtered', async () => {
    const mock = stubApi(['production.approve'], { '/pending-work': { data: { approvals: [{ resource: 'unit-operations', count: 3, oldest_at: '2026-01-01 10:00:00' }], returned: [], total: 3 } } })
    const wrapper = mount(App)
    await flushPromises()
    const entry = wrapper.findAll('nav button').find(button => button.text().includes('بانتظار اعتمادك'))!
    expect(entry.text()).toContain('3')
    await entry.trigger('click')
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text().includes('مراجعة'))!.trigger('click')
    await flushPromises()
    expect(wrapper.get('h1').text()).toBe('تشغيل الوحدات')
    expect(mock.mock.calls.some(([url]) => String(url).includes('/unit-operations') && String(url).includes('status=submitted'))).toBe(true)
  })

  it('is hidden from a user who only reads', async () => {
    stubApi(['engineering.read'])
    const wrapper = mount(App)
    await flushPromises()
    expect(wrapper.text()).not.toContain('بانتظار اعتمادك')
  })
})
