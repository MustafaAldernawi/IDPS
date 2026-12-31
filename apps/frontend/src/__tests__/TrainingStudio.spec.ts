import { expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import TrainingStudio from '../components/TrainingStudio.vue'
import type { Api } from '../lib/api'

it('compares the methods and never asks for datasets without permission', async () => {
  const paths: string[] = []
  const score = (value: number) => ({ validation: { WAPE_pct: value, MAE_t: 100 }, test: { WAPE_pct: value + 1, MAE_t: 1234.4 } })
  const run = { id: 'r1', status: 'completed', result_json: { product_code: 'DIESEL', selected_method: 'last_month', candidates: { last_month: score(24.23), xgboost: score(32.8) } } }
  const api = (async (path: string) => { paths.push(path); return { data: path === '/ai/training-runs' ? [run] : [] } }) as Api
  const wrapper = mount(TrainingStudio, { props: { api }, global: { provide: { permissions: ref(['ai.read']) } } })
  await flushPromises()
  expect(paths).not.toContain('/ai/datasets')
  expect(wrapper.text()).not.toContain('مجموعات البيانات')
  expect(wrapper.text()).toContain('DIESEL')
  await wrapper.findAll('button').find(button => button.text().includes('التفاصيل'))!.trigger('click')
  const rows = wrapper.findAll('table')[1]!.findAll('tbody tr').map(row => row.text())
  expect(rows[0]).toContain('المختارة')
  expect(rows[1]).not.toContain('المختارة')
  expect(wrapper.text()).not.toContain('selected_method')
})
