import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import BerthOccupancy from '../components/BerthOccupancy.vue'
import RecordEditor from '../components/RecordEditor.vue'
import VesselCalls from '../components/VesselCalls.vue'
import type { Api } from '../lib/api'
import { resources } from '../lib/resources'

const text = (wrapper: { findAll: (selector: string) => { text: () => string; trigger: (event: string) => Promise<void> }[] }, label: string) => wrapper.findAll('button').find(button => button.text().includes(label))!

describe('marine operations', () => {
  it('shows an unrecorded berth as unknown, not empty', async () => {
    const berth = { id: 'b1', berth_name: 'المرسى رقم 1', occupancy_pct: null, weather_pct: null, emergency_maintenance_pct: null, planned_maintenance_pct: null, free_pct: null, vessel_count: 0, loading_count: 0, discharge_count: 0, occupancy_status: 'no_records' }
    const api = (async (path: string) => path.startsWith('/berth-occupancy') ? { data: { berths: [berth], unplaced_calls: 2, as_of: '2026-01-31 10:00:00' } } : { data: [], meta: {} }) as Api
    const wrapper = mount(BerthOccupancy, { props: { api }, global: { provide: { permissions: ref(['marine.read']) } } })
    await flushPromises()
    expect(wrapper.text()).toContain('لا توجد سجلات')
    expect(wrapper.text()).toContain('بلا مرسى أو وقت رسو')
    expect(wrapper.text()).not.toContain('تسجيل إغلاق')
  })

  it('asks for the berth when the vessel berths', async () => {
    const calls: [string, unknown][] = []
    const api = (async (path: string, options?: { body?: unknown }) => {
      if (options) calls.push([path, options.body])
      if (path === '/catalogs/berths') return { data: [{ id: 'b1', facility_id: 'f1', name_ar: 'المرسى رقم 1', active: 1 }, { id: 'b2', facility_id: 'f2', name_ar: 'مرسى آخر', active: 1 }] }
      return { data: [{ id: 'v1', facility_id: 'f1', vessel_name: 'سفينة', status: 'arrived', lock_version: 2 }], meta: { total: 1 } }
    }) as Api
    const wrapper = mount(VesselCalls, { props: { api }, global: { provide: { permissions: ref(['marine.write']) } } })
    await flushPromises()
    await text(wrapper, 'التفاصيل').trigger('click')
    await text(wrapper, 'تسجيل الرسو').trigger('click')
    await flushPromises()
    expect(wrapper.text()).not.toContain('مرسى آخر')
    await wrapper.get('form.review-actions select').setValue('b1')
    await wrapper.get('form.review-actions input').setValue('2026-01-01T08:00')
    await wrapper.get('form.review-actions').trigger('submit')
    await flushPromises()
    expect(calls[0]).toEqual(['/vessel-calls/v1/berth', { lock_version: 2, reason: null, at: new Date('2026-01-01T08:00').toISOString(), berth_id: 'b1' }])
  })

  it('sends only the corrected time with its reason', async () => {
    const calls: [string, unknown][] = []
    const row = { id: 'v1', facility_id: 'f1', vessel_name: 'سفينة', status: 'berthed', lock_version: 3, berth_id: 'b1', arrived_at: '2026-01-01 06:00:30.000000', berthed_at: '2026-01-01 08:00:00.000000' }
    const api = (async (path: string, options?: { body?: unknown }) => {
      if (options) calls.push([path, options.body])
      return { data: path === '/catalogs/berths' ? [{ id: 'b1', facility_id: 'f1', name_ar: 'المرسى رقم 1', active: 0 }] : [row], meta: { total: 1 } }
    }) as Api
    const wrapper = mount(VesselCalls, { props: { api }, global: { provide: { permissions: ref(['marine.write']) } } })
    await flushPromises()
    await text(wrapper, 'التفاصيل').trigger('click')
    await text(wrapper, 'تصحيح الأوقات').trigger('click')
    await flushPromises()
    expect(wrapper.find('input[name=departed_at]').exists()).toBe(false)
    await wrapper.get('input[name=berthed_at]').setValue('2026-01-02T09:00')
    await wrapper.get('form.review-actions textarea').setValue('أُدخل يوم خاطئ')
    await wrapper.get('form.review-actions').trigger('submit')
    await flushPromises()
    expect(calls).toEqual([['/vessel-calls/v1/correct', { lock_version: 3, reason: 'أُدخل يوم خاطئ', berthed_at: new Date('2026-01-02T09:00').toISOString() }]])
  })

  it('asks for a tank or a depot, never both', async () => {
    const fields = resources.find(item => item.key === 'crude-shipments')!.fields!
    const wrapper = mount(RecordEditor, { props: { api: (async () => ({ data: [] })) as Api, busy: false, errors: {}, fields } })
    await flushPromises()
    await wrapper.findAll('select')[1]!.setValue('depot')
    expect(wrapper.text()).toContain('اسم المستودع')
    expect(wrapper.text()).not.toContain('تُخصم الكمية')
    await wrapper.findAll('select')[1]!.setValue('tank')
    expect(wrapper.text()).not.toContain('اسم المستودع')
  })
})
