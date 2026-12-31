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
const steps = [['supervisor', 'مشرف'], ['coordinator', 'منسق'], ['manager', 'مدير']].map(([step, title]) => ({ step, title, approver_name: null, approved_at: null }))
const draft = { state: 'draft', fingerprint: 'abc', version_id: null, revision_no: 1, steps, next_step: 'supervisor', may_approve: false, may_return: false, may_correct: false, blockers: [], day_finished: true, sources_changed: false, correction_reason: null, returned: null, versions: [], waiting_dates: [], approved_version_id: null, may_dispatch: false, dispatches: [] }
const report = (sheet: unknown = null, approval: object = {}) => ({
  approval: { ...draft, ...approval },
  facility_id: 'f1', date: '2026-04-19', as_of: '', pending_count: 2, warnings: [], sheet,
  crude: { processed: '10000.000000', processed_status: 'valid', received: null, mix: [{ id: 'c', crude_name: 'الشرارة', quantity: '9100', share_pct: '91.00' }], ...stock },
  year: { processed: total, received: total },
  products: ['LPG', 'LIGHT_NAPHTHA', 'HEAVY_NAPHTHA', 'REFORMATE', 'UNPROCESSED_NAPHTHA', 'GASOLINE_95', 'KEROSENE', 'DIESEL', 'HEAVY_FUEL_OIL', 'MTBE'].map(product),
  asphalt: { feed: null, topped_stock: stock, products: ['ASPHALT', 'VACUUM_GAS_OIL'].map(product) },
  fuel: [{ code: 'HEAVY_FUEL_OIL', quantity: null, fuel_status: 'missing_actual' }], port: [],
})
async function open(permissions: string[], sheet: unknown = null, approval: object = {}) {
  const calls: { path: string; body?: unknown }[] = []
  const api = (async (path: string, options?: { body?: unknown }) => {
    calls.push({ path, body: options?.body })
    return { data: path === '/catalogs/facilities' ? [{ id: 'f1', name_ar: 'مصفاة' }] : report(sheet, approval) }
  }) as Api
  const wrapper = mount(DailyReport, { props: { api }, global: { provide: { permissions: ref(permissions) } } })
  await flushPromises()
  return { wrapper, calls }
}
afterEach(() => vi.restoreAllMocks())

describe('daily report', () => {
  it('estimates the days until the tanks fill, and only from a known stock and output', async () => {
    const data = report()
    const states: [string | null, string | null][] = [['880.000000', '110.000000'], ['1000.000000', '0.000000'], [null, '414.000000'], ['100.000000', null], ['0.000000', '50.000000'], ['199.000000', '100.000000']]
    states.forEach(([free_space, produced], index) => Object.assign(data.products[index]!, { free_space, produced }))
    const wrapper = mount(DailyReport, { props: { api: (async (path: string) => ({ data: path === '/catalogs/facilities' ? [{ id: 'f1', name_ar: 'مصفاة' }] : data })) as Api }, global: { provide: { permissions: ref(['planning.write']) } } })
    await flushPromises()
    expect(wrapper.findAll('.sheet-estimate').slice(0, 6).map(item => item.text().replace('التقديري: ', ''))).toEqual(['8', '—', '—', '—', '0', '1.9'])
    expect((wrapper.get('input[name="ullage.LPG"]').element as HTMLInputElement).value).toBe('')
  })

  it('shows the ready and the agreed quantity apart, and an older version with its single figure', async () => {
    const show = async (states: object) => {
      const data = report()
      Object.assign(data.products[0]!, states)
      const wrapper = mount(DailyReport, { props: { api: (async (path: string) => ({ data: path === '/catalogs/facilities' ? [{ id: 'f1', name_ar: 'مصفاة' }] : data })) as Api }, global: { provide: { permissions: ref([]) } } })
      await flushPromises()
      const table = wrapper.findAll('table').find(item => item.text().includes('مفرج عنه ولم يُشحن'))!
      const heads = table.findAll('thead th').map(head => head.text())
      const cells = table.findAll('tbody tr')[0]!.findAll('th, td').map(cell => cell.text())
      return Object.fromEntries(heads.map((head, index) => [head, cells[index]]))
    }
    const now = await show({ ready: '4000.000000', allocated: '2000.000000' })
    expect([now['الجاهز للتصدير'], now['مفرج عنه ولم يُشحن']]).toEqual([amount('4000'), amount('2000')])
    const old = await show({ ready: '6000.000000' })
    expect(old).not.toHaveProperty('الجاهز للتصدير')
    expect(old['مفرج عنه ولم يُشحن']).toBe(amount('6000'))
  })

  it('approves exactly the version on screen and locks its fields', async () => {
    const { wrapper, calls } = await open(['planning.write'], null, { state: 'in_review', version_id: 'v1', next_step: 'coordinator', may_approve: true, may_return: true, waiting_dates: ['2026-04-18', '2026-04-19'] })
    expect(wrapper.get('input[name="barrels.processed"]').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('2026-04-18')
    await wrapper.get('.approval-actions .primary').trigger('click')
    await flushPromises()
    expect(calls[calls.length - 1]).toEqual({ path: '/daily-report/approve', body: { facility_id: 'f1', date: '2026-04-19', step: 'coordinator', fingerprint: 'abc' } })
  })

  it('asks before the final approval and needs unsaved values saved first', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const final = await open([], null, { state: 'in_review', version_id: 'v1', next_step: 'manager', may_approve: true })
    await final.wrapper.get('.approval-actions .primary').trigger('click')
    expect(confirm).toHaveBeenCalledOnce()
    expect(final.calls.some(call => call.path === '/daily-report/approve')).toBe(false)
    const { wrapper } = await open(['planning.write'], null, { may_approve: true })
    await wrapper.get('textarea[name="remarks"]').setValue('ملاحظة')
    expect(wrapper.get('.approval-actions .primary').attributes('disabled')).toBeDefined()
  })

  it('prints the version on screen and records who received it', async () => {
    const create = vi.fn<() => string>(() => 'blob:x')
    Object.assign(URL, { createObjectURL: create, revokeObjectURL: vi.fn<() => void>() })
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const old = { id: 'd1', version_id: 'v1', revision_no: 1, form: 'both', recipient: 'جهة', channel: 'email', sent_at: '2026-04-20 08:00:00', note: null, created_by_name: 'x', cancelled_at: null, cancel_reason: null }
    const { wrapper, calls } = await open([], null, { state: 'approved', next_step: null, version_id: 'v2', approved_version_id: 'v2', may_dispatch: true, dispatches: [old] })
    expect(wrapper.text()).toContain('لم يُسجل إرسال النسخة المعتمدة الحالية')
    await wrapper.findAll('.sheet-print button')[1]!.trigger('click')
    await flushPromises()
    expect(calls[calls.length - 1]!.path).toBe('/daily-report/pdf?facility_id=f1&date=2026-04-19&form=summary&version_id=v2')
    expect(create).toHaveBeenCalledOnce()
    await wrapper.findAll('button').find(button => button.text().includes('تسجيل إرسال'))!.trigger('click')
    await wrapper.get('input[name="recipient"]').setValue('الإدارة العامة')
    await wrapper.get('input[name="sent_at"]').setValue('2026-04-20T11:30')
    await wrapper.get('.dispatch-form').trigger('submit')
    await flushPromises()
    expect(calls[calls.length - 1]).toEqual({ path: '/daily-report/dispatches', body: { version_id: 'v2', form: 'both', recipient: 'الإدارة العامة', channel: 'email', sent_at: '2026-04-20T11:30', note: null } })
  })

  it('returns a report with a written reason', async () => {
    const { wrapper, calls } = await open([], null, { state: 'in_review', version_id: 'v1', next_step: 'coordinator', may_return: true })
    await wrapper.get('.approval-body .text-button').trigger('click')
    await wrapper.get('textarea[name="reason"]').setValue('الرقم يحتاج مراجعة')
    await wrapper.get('.approval-reason').trigger('submit')
    await flushPromises()
    expect(calls[calls.length - 1]).toEqual({ path: '/daily-report/return', body: { version_id: 'v1', reason: 'الرقم يحتاج مراجعة' } })
  })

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
