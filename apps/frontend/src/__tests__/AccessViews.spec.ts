import { flushPromises, mount } from '@vue/test-utils'
import { computed } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import type { Api } from '../lib/api'
import AdminView from '../components/AdminView.vue'
import DepartmentsView from '../components/DepartmentsView.vue'
import RolesView from '../components/RolesView.vue'

const role = { id: 'r1', code: 'PRODUCTION_ENGINEER', name_ar: 'مهندس إنتاج', description: null, department_id: null, active: true, version: 2, users_count: 3, held_by_me: false, permissions: ['production.read', 'production.write'] }
const groups = [{ title: 'الإنتاج', permissions: [{ code: 'production.read', label: 'عرض الإنتاج' }, { code: 'production.write', label: 'إدخال الإنتاج' }, { code: 'production.approve', label: 'اعتماد الإنتاج' }] }]
const departments = [{ id: 'd1', name_ar: 'العمليات', parent_id: null, active: 1, version: 1, users_count: 2, roles_count: 0 }, { id: 'd2', name_ar: 'الإنتاج', parent_id: 'd1', active: 1, version: 1, users_count: 0, roles_count: 0 }]
type Call = (path: string, options?: { method?: string; body?: Record<string, unknown> }) => Promise<unknown>
const apiFor = (roles: unknown[] = [role]) => vi.fn<Call>(async (path) => {
  if (path === '/roles') return { data: roles }
  if (path === '/permissions') return { data: groups }
  if (path === '/departments') return { data: departments }
  if (path === '/roles/r1/versions') return { data: [{ version: 2, snapshot: role, reason: 'توسيع الصلاحية', actor_name: 'المدير', created_at: '2026-12-31 10:00:00' }, { version: 1, snapshot: { ...role, permissions: ['production.read'] }, reason: 'النسخة الأصلية', actor_name: null, created_at: '2026-12-30 10:00:00' }] }
  if (path === '/users') return { data: { users: [{ id: 'me', name: 'المدير', email: 'a@example.test', active: true }, { id: 'u1', name: 'سالم', email: 's@example.test', active: true, department_id: 'd1', department_name: 'العمليات' }], roles: [role, { id: 'r2', name_ar: 'مهندس تخطيط', active: 1 }], assignments: [{ id: 'a1', user_id: 'u1', role_id: 'r1', facility_id: null, unit_id: null }] } }
  return { data: [] }
})

describe('الأدوار والأقسام الديناميكية', () => {
  it('shows the effect of a permission change before saving it', async () => {
    const api = apiFor()
    const wrapper = mount(RolesView, { props: { api: api as unknown as Api } })
    await flushPromises()
    await wrapper.get('[aria-label="تعديل مهندس إنتاج"]').trigger('click')
    await wrapper.get('input[value="production.read"]').setValue(false)
    await wrapper.get('input[value="production.approve"]').setValue(true)
    expect(wrapper.text()).toContain('ستُضاف: اعتماد الإنتاج')
    expect(wrapper.text()).toContain('ستُسحب: عرض الإنتاج')
    expect(wrapper.text()).toContain('يجمع الإدخال والاعتماد')
    expect(wrapper.get('form .button.primary').attributes('disabled')).toBeDefined()
    await wrapper.get('textarea').setValue('تعديل معتمد من الإدارة')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/roles/r1', { method: 'PUT', body: { name_ar: 'مهندس إنتاج', description: null, department_id: null, permissions: ['production.write', 'production.approve'], active: true, version: 2, reason: 'تعديل معتمد من الإدارة' } })
  })

  it('locks permissions of a role held by the current administrator', async () => {
    const wrapper = mount(RolesView, { props: { api: apiFor([{ ...role, held_by_me: true }]) as unknown as Api } })
    await flushPromises()
    await wrapper.get('[aria-label="تعديل مهندس إنتاج"]').trigger('click')
    expect(wrapper.get('fieldset').attributes('disabled')).toBeDefined()
  })

  it('restores a previous role version with its reason', async () => {
    const api = apiFor()
    const wrapper = mount(RolesView, { props: { api: api as unknown as Api } })
    await flushPromises()
    await wrapper.get('[aria-label="سجل مهندس إنتاج"]').trigger('click')
    await flushPromises()
    await wrapper.findAll('button').find(item => item.text() === 'استرجاع')!.trigger('click')
    expect(wrapper.text()).toContain('ستُسحب: إدخال الإنتاج')
    await wrapper.get('textarea').setValue('التغيير السابق كان خطأ')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/roles/r1/restore', { method: 'POST', body: { restore_version: 1, version: 2, reason: 'التغيير السابق كان خطأ' } })
  })

  it('does not offer a department or its children as its own parent', async () => {
    const wrapper = mount(DepartmentsView, { props: { api: apiFor() as unknown as Api } })
    await flushPromises()
    await wrapper.get('[aria-label="تعديل العمليات"]').trigger('click')
    expect(wrapper.findAll('select option')).toHaveLength(1)
  })

  it('transfers an employee but never offers actions on the current account', async () => {
    const api = apiFor()
    const wrapper = mount(AdminView, { props: { api: api as unknown as Api, currentUserId: 'me' }, global: { provide: { permissions: computed(() => ['users.manage']) } } })
    await flushPromises()
    const transfer = wrapper.findAll('button').filter(item => item.text() === 'نقل')
    expect(transfer).toHaveLength(1)
    await transfer[0]!.trigger('click')
    await flushPromises()
    const form = wrapper.get('[aria-labelledby="transfer-title"]')
    await form.get('select').setValue('d2')
    await form.get('input[value="r1"]').setValue(false)
    await form.get('input[value="r2"]').setValue(true)
    expect(form.text()).toContain('ستُسحب: مهندس إنتاج')
    await form.get('textarea').setValue('نقل بقرار إداري')
    await form.get('form').trigger('submit')
    await flushPromises()
    expect(api).toHaveBeenCalledWith('/users/u1/transfer', { method: 'POST', body: { department_id: 'd2', role_ids: ['r2'], facility_id: null, unit_id: null, reason: 'نقل بقرار إداري' } })
  })
})
