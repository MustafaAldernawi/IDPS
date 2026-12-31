import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import DailyReport from '../components/DailyReport.vue'
import VesselCalls from '../components/VesselCalls.vue'
import type { Api } from '../lib/api'
import { amount, plainNumber } from '../lib/presentation'

const stock = { stock: null, free_space: null, stock_status: 'no_tanks', unknown_tanks: [] }
const total = { quantity: null, computed: null, difference: null, barrels: null, base_date: null, missing_days: 12, status: 'insufficient_data' }
const product = (code: string) => ({ code, name_ar: code, produced: null, produced_status: 'missing_actual', ready: null, ...stock })
const report = (sheet: unknown = null) => ({
  facility_id: 'f1', date: '2026-04-19', as_of: '', pending_count: 2, warnings: [], sheet,
  crude: { processed: '10000.000000', processed_status: 'valid', received: null, mix: [{ id: 'c', crude_name: 'الشرارة', quantity: '9100', share_pct: '91.00' }], ...stock },
  year: { processed: total, received: total },
  products: ['LPG', 'LIGHT_NAPHTHA', 'HEAVY_NAPHTHA', 'REFORMATE', 'UNPROCESSED_NAPHTHA', 'GASOLINE_95', 'KEROSENE', 'DIESEL', 'HEAVY_FUEL_OIL', 'MTBE'].map(product),
  asphalt: { feed: null, topped_stock: stock, products: ['ASPHALT', 'VACUUM_GAS_OIL'].map(product) },
  fuel: [{ code: 'HEAVY_FUEL_OIL', quantity: null, fuel_status: 'missing_actual' }], port: [],
})
async function open(permissions: string[], sheet: unknown = null) {
  const calls: { path: string; body?: unknown }[] = []
  const api = (async (path: string, options?: { body?: unknown }) => {
    calls.push({ path, body: options?.body })
    return { data: path === '/catalogs/facilities' ? [{ id: 'f1', name_ar: 'مصفاة' }] : report(sheet) }
  }) as Api
  const wrapper = mount(DailyReport, { props: { api }, global: { provide: { permissions: ref(permissions) } } })
  await flushPromises()
  return { wrapper, calls }
}
afterEach(() => vi.restoreAllMocks())

describe('daily report', () => {
  it('formats decimals without rounding and reads Arabic digits', () => {
    expect([amount('13687.000000'), amount('1234567.500000'), amount('0.000000'), amount(null)]).toEqual(['13,687', '1,234,567.5', '0', '—'])
    expect(plainNumber('١٣٬٦٨٧٫٥')).toBe('13687.5')
  })

  it('sends only what was typed, with marks instead of invented numbers', async () => {
    const { wrapper, calls } = await open(['planning.read', 'planning.write'])
    expect(wrapper.text()).toContain('2 سجل لهذا اليوم غير معتمد')
    expect(wrapper.find('input[name="ullage.MTBE"]').exists()).toBe(false)
    await wrapper.get('input[name="barrels.processed"]').setValue('77,680')
    await wrapper.get('input[name="barrels.processed"]').trigger('change')
    await wrapper.get('#shutdown-ASPHALT_BENGHAZI').setValue(true)
    await wrapper.get('input[name="source_reference"]').setValue('تقرير تجريبي')
    expect(wrapper.text()).toContain('توجد تعديلات لم تُحفظ')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(calls[calls.length - 1]).toEqual({ path: '/daily-report', body: { facility_id: 'f1', date: '2026-04-19', lock_version: 0, source_reference: 'تقرير تجريبي', weather_code: null, port_code: null, remarks: null,
      values: [{ metric: 'barrels.processed', quantity: '77680', flag: null }, { metric: 'capacity.ASPHALT_BENGHAZI', quantity: null, flag: 'shutdown' }] } })
  })

  it('keeps unsaved values unless the user agrees to leave the day', async () => {
    const { wrapper, calls } = await open(['planning.read', 'planning.write'])
    const before = calls.length
    await wrapper.get('textarea[name="remarks"]').setValue('ملاحظة')
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    await wrapper.get('input[name="date"]').setValue('2026-04-18')
    expect([confirm.mock.calls.length, calls.length]).toEqual([1, before])
  })

  it('is read only without planning.write', async () => {
    const { wrapper } = await open(['planning.read'], { lock_version: 3, source_reference: 'x', weather_code: 'good', port_code: null, remarks: null, updated_at: '2026-04-19 10:00:00', updated_by_name: 'م', values: { 'ullage.VACUUM_GAS_OIL': { quantity: '30.000000', flag: 'at_least' } } })
    expect(wrapper.text()).not.toContain('حفظ بيانات اليوم')
    expect((wrapper.get('input[name="ullage.VACUUM_GAS_OIL"]').element as HTMLInputElement).value).toBe('30')
    expect(wrapper.findAll('form input, form select, form textarea').every(item => (item.element as HTMLInputElement).disabled)).toBe(true)
  })

  it('updates the announced cargo of a vessel', async () => {
    const calls: [string, unknown][] = []
    const api = (async (path: string, options?: { body?: unknown }) => { if (options) calls.push([path, options.body]); return { data: [{ id: 'v1', facility_id: 'f1', vessel_name: 'سفينة', status: 'arrived', lock_version: 2 }], meta: { total: 1 } } }) as Api
    const wrapper = mount(VesselCalls, { props: { api }, global: { provide: { permissions: ref(['marine.write']) } } })
    await flushPromises()
    const press = async (label: string) => wrapper.findAll('button').find(button => button.text().includes(label))!.trigger('click')
    await press('التفاصيل'); await press('بيانات الشحنة')
    await wrapper.get('input[name="planned_quantity"]').setValue('30000')
    await wrapper.get('form.review-actions').trigger('submit')
    expect(calls).toEqual([['/vessel-calls/v1/details', { lock_version: 2, voyage_no: null, cargo_name: null, planned_quantity: '30000' }]])
  })
})
