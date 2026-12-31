import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import App from '../App.vue'
import CommandPalette from '../components/CommandPalette.vue'
import DetailSheet from '../components/DetailSheet.vue'
import ResourceView from '../components/ResourceView.vue'
import { icons } from '../lib/icons'
import { displayField } from '../lib/presentation'
import { resources } from '../lib/resources'
import type { Api } from '../lib/api'

const pages = [
  { key: 'energy', title: 'الطاقة والوقود', subtitle: 'كميات الوقود', group: 'هندسة العمليات' },
  { key: 'quality', title: 'المختبر والجودة', subtitle: 'نتائج العينات', group: 'هندسة العمليات' },
]
beforeEach(() => {
  history.replaceState(null, '')
  vi.stubGlobal('fetch', vi.fn(async (url: string) => new Response(JSON.stringify(url.includes('/auth/me') ? { user: { id: 'u1', name: 'مهندس', roles: [], permissions: ['*'] } } : { data: {} }), { headers: { 'Content-Type': 'application/json' } })))
})
afterEach(() => { vi.unstubAllGlobals() })

describe('navigation', () => {
  it('folds long menus and opens the group of the current page', async () => {
    const wrapper = mount(App); await flushPromises()
    const group = (title: string) => wrapper.findAll('.nav-group-label').find(item => item.text() === title)!
    expect(group('الرئيسية').attributes('aria-expanded')).toBe('true')
    expect(group('هندسة العمليات').attributes('aria-expanded')).toBe('false')
    await group('هندسة العمليات').trigger('click')
    expect(group('هندسة العمليات').attributes('aria-expanded')).toBe('true')
    wrapper.unmount()
  })

  it('opens page search from the keyboard and returns with the browser back button', async () => {
    const wrapper = mount(App); await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { code: 'KeyK', ctrlKey: true })); await flushPromises()
    await wrapper.get('[role=combobox]').setValue('الطاقه')
    await wrapper.get('[role=combobox]').trigger('keydown', { key: 'Enter' }); await flushPromises()
    expect(wrapper.get('h1').text()).toBe('الطاقة والوقود')
    expect(wrapper.find('.palette').exists()).toBe(false)
    window.dispatchEvent(new PopStateEvent('popstate', { state: { page: 'overview' } })); await flushPromises()
    expect(wrapper.get('h1').text()).toBe('نظرة عامة')
    wrapper.unmount()
  })

  it('finds pages whatever the hamza or taa spelling, and says when nothing matches', async () => {
    const wrapper = mount(CommandPalette, { props: { pages } })
    await wrapper.get('input').setValue('الجوده')
    expect(wrapper.findAll('[role=option]').map(item => item.get('strong').text())).toEqual(['المختبر والجودة'])
    await wrapper.get('input').setValue('زززز')
    expect(wrapper.text()).toContain('لا توجد صفحة')
  })

  it('has an icon for every record page', () => {
    expect(resources.filter(item => !icons[item.key]).map(item => item.key)).toEqual([])
  })
})

describe('welcome animation', () => {
  const answer = (status: number) => vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status, headers: { 'Content-Type': 'application/json' } })))
  it('greets a signed-out visitor, then hands over to the sign-in form', async () => {
    answer(401)
    const wrapper = mount(App, { attachTo: document.body }); await flushPromises()
    expect(wrapper.get('.login-card').attributes('inert')).toBeDefined()
    await wrapper.get('.intro-button').trigger('click'); await flushPromises()
    expect(wrapper.find('.intro').exists()).toBe(false)
    expect(wrapper.get('.login-card').attributes('inert')).toBeUndefined()
    expect(document.activeElement).toBe(wrapper.get('input[type=email]').element)
    wrapper.unmount()
  })
  it('never covers an error or a running session', async () => {
    const running = mount(App); await flushPromises()
    expect(running.find('.intro').exists()).toBe(false)
    running.unmount()
    answer(503)
    const failed = mount(App); await flushPromises()
    expect(failed.find('.intro').exists()).toBe(false)
    expect(failed.find('[role=alert]').exists()).toBe(true)
    failed.unmount()
  })
})

describe('record details', () => {
  it('closes on Escape, but not after something was typed', async () => {
    const wrapper = mount(DetailSheet, { props: { title: 'سجل' }, slots: { default: '<textarea />' } })
    await wrapper.get('textarea').setValue('سبب')
    await wrapper.get('[role=dialog]').trigger('keydown', { key: 'Escape' })
    await wrapper.get('.sheet-backdrop').trigger('click')
    expect(wrapper.emitted('close')).toBeUndefined()
    await wrapper.get('[aria-label="إغلاق"]').trigger('click')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('opens from the row, folds identifiers and shows a refused action inside the sheet', async () => {
    const row = { id: 'r1', facility_id: 'f1', product_code: 'DIESEL', product_name: 'ديزل', quantity: '4098.900000', status: 'submitted' }
    const api = (async (url: string) => url.includes('/history') ? { data: { versions: [], decisions: [] } } : { data: [row], meta: { total: 1 } }) as unknown as Api
    const wrapper = mount(ResourceView, { props: { resource: resources.find(item => item.key === 'production')!, api } })
    await flushPromises()
    await wrapper.get('tbody tr').trigger('click')
    const sheet = wrapper.get('[role=dialog]')
    expect(sheet.get('.detail-grid').text()).toContain('4,098.9')
    expect(sheet.get('.detail-grid').text()).not.toContain('DIESEL')
    expect(sheet.get('details').text()).toContain('DIESEL')
    await sheet.findAll('button').find(button => button.text() === 'اعتماد السجل')!.trigger('click')
    expect(sheet.get('[role=alert]').text()).toContain('أدخل سبب الإجراء')
  })

  it('tidies decimals without rounding and leaves references and missing values alone', () => {
    expect(displayField('quantity', '13687.123400')).toBe('13,687.1234')
    expect(displayField('quantity', '-5.000000')).toBe('-5')
    expect(displayField('quantity', null)).toBe('—')
    expect(displayField('source_reference', '12.50')).toBe('12.50')
  })
})
