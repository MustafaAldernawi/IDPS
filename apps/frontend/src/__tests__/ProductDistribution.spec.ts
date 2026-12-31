import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import App from '../App.vue'
import MovementSummary from '../components/MovementSummary.vue'
import RecordEditor from '../components/RecordEditor.vue'
import VesselCalls from '../components/VesselCalls.vue'
import type { Api } from '../lib/api'
import { resources } from '../lib/resources'

const lists: Record<string, unknown[]> = {
  '/catalogs/tanks': [{ id: 'c1', name_ar: 'خزان خام', content_kind: 'crude' }, { id: 'p1', name_ar: 'خزان بنزين', content_kind: 'product' }, { id: 'p2', name_ar: 'خزان ديزل', content_kind: 'product' }],
  '/quality-releases': [{ id: 'r1', tank_id: 'p1', label: 'اعتماد البنزين' }, { id: 'r2', tank_id: 'p2', label: 'اعتماد الديزل' }],
  '/export-allocations': [{ id: 'a1', tank_id: 'p1', label: 'اتفاق البنزين', remaining_quantity: '5.000000' }, { id: 'a0', tank_id: 'p1', label: 'اتفاق منتهٍ', remaining_quantity: '0.000000' }, { id: 'a2', tank_id: 'p2', label: 'اتفاق الديزل' }],
}
const api = (async (path: string) => ({ data: lists[path.split('?')[0]!] ?? [] })) as Api
const fieldsOf = (key: string, names: string[]) => resources.find(item => item.key === key)!.fields!.filter(field => names.includes(field.key))
const editor = async (key: string, names: string[]) => {
  const wrapper = mount(RecordEditor, { props: { api, busy: false, errors: {}, fields: fieldsOf(key, names) } })
  await flushPromises()
  return wrapper
}

describe('product distribution', () => {
  afterEach(() => { vi.unstubAllGlobals() })

  it('asks a local shipment for its quality approval and an export for its export release', async () => {
    const wrapper = await editor('shipments', ['tank_id', 'destination_kind', 'release_id', 'allocation_id'])
    expect(wrapper.text()).not.toContain('خزان خام')
    await wrapper.findAll('select')[0]!.setValue('p1')
    await wrapper.findAll('select')[1]!.setValue('local')
    expect(wrapper.text()).toContain('اعتماد البنزين')
    expect(wrapper.text()).not.toContain('اعتماد الديزل')
    await wrapper.findAll('select')[2]!.setValue('r1')
    await wrapper.findAll('select')[1]!.setValue('export')
    expect(wrapper.text()).toContain('اتفاق البنزين')
    expect(wrapper.text()).not.toContain('اتفاق الديزل')
    expect(wrapper.text()).not.toContain('اتفاق منتهٍ')
    await wrapper.findAll('select')[2]!.setValue('a1')
    await wrapper.get('form').trigger('submit')
    expect(wrapper.emitted('save')?.[0]?.[0]).toEqual({ tank_id: 'p1', destination_kind: 'export', release_id: null, allocation_id: 'a1' })
  })

  it('drops the vessel and transport when the source is no longer an import', async () => {
    const wrapper = await editor('product-receipts', ['source_kind', 'supplier_name', 'transport_mode', 'vessel_call_id'])
    await wrapper.get('select').setValue('import')
    await wrapper.findAll('select')[1]!.setValue('sea')
    expect(wrapper.text()).toContain('رحلة السفينة')
    await wrapper.get('select').setValue('production')
    expect(wrapper.text()).not.toContain('رحلة السفينة')
    await wrapper.get('form').trigger('submit')
    expect(wrapper.emitted('save')?.[0]?.[0]).toEqual({ source_kind: 'production', supplier_name: null, transport_mode: null, vessel_call_id: null })
  })

  it('sends the tank of each blend component but not of plan targets', async () => {
    const blend = await editor('blending', ['components'])
    await blend.get('form').trigger('submit')
    expect((blend.emitted('save')![0]![0] as { components: unknown[] }).components[0]).toHaveProperty('tank_id', null)
    const plan = await editor('planning', ['targets'])
    await plan.get('form').trigger('submit')
    expect((plan.emitted('save')![0]![0] as { targets: unknown[] }).targets[0]).not.toHaveProperty('tank_id')
  })

  it('hides summary parts the reader has no access to', async () => {
    const wrapper = mount(MovementSummary, { props: { api: (async () => ({ data: { period_month: '2026-01', shipments: [], releases: [], crude_use: null, utilities: null } })) as Api } })
    await flushPromises()
    expect(wrapper.text()).toContain('التوزيع والتصدير')
    expect(wrapper.text()).not.toContain('إنتاج المرافق')
  })

  it('offers only the next vessel step and sends the version it read', async () => {
    const calls: [string, unknown][] = []
    const vesselApi = (async (path: string, options?: { body?: unknown }) => {
      if (options) calls.push([path, options.body])
      return { data: [{ id: 'v1', vessel_name: 'سفينة', purpose: 'load_product', status: 'berthed', lock_version: 2 }], meta: { total: 1 } }
    }) as Api
    const wrapper = mount(VesselCalls, { props: { api: vesselApi }, global: { provide: { permissions: ref(['marine.write']) } } })
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text().includes('التفاصيل'))!.trigger('click')
    expect(wrapper.text()).toContain('بدء الشحن أو التفريغ')
    expect(wrapper.text()).not.toContain('تسجيل المغادرة')
    await wrapper.findAll('button').find(button => button.text() === 'بدء الشحن أو التفريغ')!.trigger('click')
    await wrapper.get('input[type=datetime-local]').setValue('2026-01-01T08:00')
    await wrapper.get('form.review-actions').trigger('submit')
    await flushPromises()
    expect(calls[0]?.[0]).toBe('/vessel-calls/v1/start')
    expect(calls[0]?.[1]).toMatchObject({ lock_version: 2, at: new Date('2026-01-01T08:00').toISOString() })
  })

  it('opens nothing but the password form for a temporary password', async () => {
    const user = { id: 'u1', name: 'موظف', roles: [], permissions: ['*'], must_change_password: true, password_reset: { issued_by: 'مدير الحسابات', issued_at: '2026-01-01 08:00:00.000000' } }
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ user }), { status: 200 })))
    const wrapper = mount(App)
    await flushPromises()
    expect(wrapper.find('nav').exists()).toBe(false)
    expect(wrapper.text()).toContain('مدير الحسابات')
    expect(wrapper.findAll('input[type=password]')).toHaveLength(3)
  })
})
