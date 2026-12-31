<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ApiError, rowsOf, type Api, type Row } from '../lib/api'
import { display } from '../lib/presentation'
import DataTable from './DataTable.vue'
import StatusBadge from './StatusBadge.vue'

interface Result { months: Row[]; totals: Row; products: { rows: Row[]; difference: string | null; difference_pct: string | null } }
const props = defineProps<{ api: Api }>()
const units = ref<Row[]>([]), unit = ref(''), result = ref<Result>(), error = ref(''), loading = ref(false)
const now = new Date(), previous = new Date(now.getFullYear(), now.getMonth() - 1, 1)
const monthOf = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`
const from = ref(`${previous.getFullYear()}-01`), to = ref(monthOf(previous))
const cards = [['service_factor', 'معامل الخدمة', '%'], ['productivity_factor', 'معامل الإنتاجية', '%'], ['operating_days', 'أيام التشغيل', 'يوم'], ['stopped_days', 'أيام التوقف', 'يوم'], ['feed', 'المكرر الفعلي', 'طن'], ['target', 'المستهدف', 'طن']] as const
const number = (value: unknown) => value === null || value === undefined ? '—' : display(Number(value))
const amounts = ['operating_days', 'stopped_days', 'feed', 'target', 'service_factor', 'productivity_factor', 'quantity', 'yield_pct']
const readable = (rows: Row[]) => rows.map(row => Object.fromEntries(Object.entries(row).map(([key, value]) => [key, amounts.includes(key) && value !== null ? Number(value) : value])))
const message = (e: unknown) => e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : 'تعذر حساب المؤشرات.'
onMounted(async () => { try { units.value = rowsOf(await props.api('/catalogs/units')) } catch (e) { error.value = message(e) } })
let requestNumber = 0
async function load() {
  const current = ++requestNumber
  loading.value = true; error.value = ''
  try {
    const { data } = await props.api<{ data: Result }>(`/unit-performance?${new URLSearchParams({ unit_id: unit.value, period_from: from.value, period_to: to.value })}`)
    if (current === requestNumber) result.value = data
  } catch (e) { if (current === requestNumber) { result.value = undefined; error.value = message(e) } }
  finally { if (current === requestNumber) loading.value = false }
}
</script>
<template>
  <section>
    <form class="section-toolbar" @submit.prevent="load">
      <div class="inline-filters">
        <label>الوحدة<select v-model="unit" required><option value="">اختر الوحدة</option><option v-for="row in units" :key="String(row.id)" :value="String(row.id)">{{ row.name_ar }}</option></select></label>
        <label>من شهر<input v-model="from" type="month" required /></label><label>إلى شهر<input v-model="to" type="month" required /></label>
      </div>
      <button class="button primary" :disabled="loading">{{ loading ? 'جارٍ الحساب…' : 'عرض المؤشرات' }}</button>
    </form>
    <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
    <div v-if="!result && !error" class="empty-state"><h3>اختر الوحدة والفترة</h3><p>تُحسب المؤشرات من سجلات «تشغيل الوحدات» و«مستهدف التغذية» المعتمدة.</p></div>
    <template v-if="result">
      <div class="panel">
        <div class="panel-title"><h2>إجمالي الفترة</h2><StatusBadge :value="result.totals.unit_status" /></div>
        <dl class="detail-grid"><div v-for="[key, title, suffix] in cards" :key="key"><dt>{{ title }}</dt><dd>{{ number(result.totals[key]) }}{{ result.totals[key] === null ? '' : ` ${suffix}` }}</dd></div></dl>
        <p class="form-note">معامل الخدمة = أيام التشغيل ÷ أيام الفترة. معامل الإنتاجية = المكرر الفعلي ÷ المستهدف. لا يظهر الإجمالي إذا نقص شهر واحد.</p>
      </div>
      <div class="panel"><div class="panel-title"><h2>تفصيل الشهور</h2></div><DataTable :rows="readable(result.months)" :columns="['period_month', 'operating_days', 'stopped_days', 'stop_reason', 'feed', 'target', 'service_factor', 'productivity_factor', 'unit_status']" /></div>
      <div class="panel">
        <div class="panel-title"><h2>منتجات الوحدة</h2></div>
        <template v-if="result.products.rows.length">
          <DataTable :rows="readable(result.products.rows)" :columns="['product_name', 'quantity', 'yield_pct', 'total_status']" />
          <p v-if="result.products.difference !== null" class="form-note" style="padding-top: 14px">الفرق بين التغذية والمنتجات المسجلة: {{ number(result.products.difference) }} طن ({{ number(result.products.difference_pct) }}%). في وحدة الأسفلت هذا هو الفاقد.</p>
        </template>
        <p v-else class="empty-state">لا يوجد إنتاج معتمد لهذه الوحدة في الفترة.</p>
      </div>
    </template>
  </section>
</template>
