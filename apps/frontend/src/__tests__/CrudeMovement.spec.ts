import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import RecordEditor from '../components/RecordEditor.vue'
import TankBalances from '../components/TankBalances.vue'
import type { Api } from '../lib/api'
import { displayField } from '../lib/presentation'
import { resources } from '../lib/resources'

describe('crude movement', () => {
  it('asks only for the chosen destination and clears the others', async () => {
    const fields = resources.find(item => item.key === 'transfers')!.fields!.filter(field => ['destination_kind', 'destination_unit_id', 'utility_name', 'to_tank_id'].includes(field.key))
    const wrapper = mount(RecordEditor, { props: { api: (async () => ({ data: [] })) as Api, busy: false, errors: {}, fields } })
    expect(wrapper.findAll('label')).toHaveLength(1)
    await wrapper.get('select').setValue('utility')
    await wrapper.get('input').setValue('الغلايات')
    await wrapper.get('select').setValue('unit')
    expect(wrapper.text()).toContain('وحدة التكرير')
    await wrapper.get('form').trigger('submit')
    expect(wrapper.emitted('save')?.[0]?.[0]).toEqual({ destination_kind: 'unit', destination_unit_id: null, utility_name: null, to_tank_id: null })
  })

  it('shows movement times in refinery time', () => {
    expect(displayField('occurred_at', '2026-02-28 23:00:00.000000')).toMatch(/01.*03.*2026.*1:00/)
    expect(displayField('last_measured_at', null)).toBe('—')
  })

  it('shows an unknown balance as unknown and warns about conflicts', async () => {
    const tanks = [
      { id: '1', name_ar: 'خزان أول', balance: null, balance_status: 'balance_unknown', pending_count: 2 },
      { id: '2', name_ar: 'خزان ثانٍ', balance: '-5.000000', balance_status: 'negative_balance', pending_count: 0 },
    ]
    const wrapper = mount(TankBalances, { props: { api: (async () => ({ data: { as_of: '2026-01-01 10:00:00.000000', period_month: '2026-01', tanks, feed_comparison: [] } })) as Api } })
    await flushPromises()
    expect(wrapper.text()).toContain('الرصيد غير معروف')
    expect(wrapper.get('[role=alert]').text()).toContain('خزان ثانٍ')
    expect(wrapper.get('[role=alert]').text()).not.toContain('خزان أول')
  })
})
