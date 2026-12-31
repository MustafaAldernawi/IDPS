<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, type Api, type Row } from '../lib/api'
import { display, localTime } from '../lib/presentation'
import DataTable from './DataTable.vue'

interface Balances { as_of: string; period_month: string; tanks: Row[]; feed_comparison: Row[] }
const props = defineProps<{ api: Api }>()
const result = ref<Balances>()
const period = ref(''), error = ref(''), loading = ref(false)
const conflicts = computed(() => (result.value?.tanks ?? []).filter(tank => ['negative_balance', 'over_capacity'].includes(String(tank.balance_status))))
const tanks = computed(() => result.value?.tanks ?? [])
let requestNumber = 0
async function load() {
  const number = ++requestNumber
  loading.value = true; error.value = ''
  try {
    const data = (await props.api<{ data: Balances }>('/tank-balances' + (period.value ? `?period_month=${period.value}` : ''))).data
    if (number === requestNumber) result.value = data
  } catch (e) {
    if (number === requestNumber) { result.value = undefined; error.value = e instanceof ApiError ? e.message : 'تعذر تحميل الأرصدة.' }
  } finally { if (number === requestNumber) loading.value = false }
}
onMounted(load)
</script>
<template>
  <section>
    <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
    <p v-if="conflicts.length" role="alert" class="notice warning">أرصدة تحتاج مراجعة: {{ conflicts.map(tank => tank.name_ar).join('، ') }}. راجع الحركات والقياسات؛ لا يُعدّل الرصيد تلقائيًا.</p>
    <div class="panel">
      <div class="panel-title"><h2>الأرصدة الحالية</h2><button class="text-button" :disabled="loading" @click="load">↻ تحديث</button></div>
      <p v-if="result" class="form-note" style="padding-top: 14px">الرصيد في {{ localTime(result.as_of) }} = آخر قياس معتمد + الداخل بعده − الخارج بعده. السجلات غير المعتمدة لا تدخل في الحساب.</p>
      <div v-if="loading && !result" role="status" class="empty-state"><span class="spinner" /> جارٍ تحميل الأرصدة…</div>
      <div v-else-if="result && !tanks.length" class="empty-state"><h3>لا توجد خزانات</h3><p>أضف الخزانات من شاشة «الخزانات»، ثم سجّل قياسًا أول لكل خزان.</p></div>
      <DataTable v-else-if="result" :rows="tanks" :columns="['name_ar', 'content_name', 'balance', 'unit_code', 'capacity', 'fill_pct', 'balance_status', 'last_measurement', 'last_measured_at', 'incoming', 'outgoing', 'measurement_difference', 'pending_count']" />
    </div>
    <div class="panel">
      <div class="panel-title"><h2>المصروف للوحدات والخام المعالج</h2><label>الشهر<input v-model="period" type="month" @change="load" /></label></div>
      <p class="form-note" style="padding-top: 14px">رقمان لنفس الخام من مصدرين مختلفين، للمقارنة فقط ولا يُجمعان.</p>
      <DataTable v-if="result?.feed_comparison.length" :rows="result.feed_comparison" :columns="['crude_name', 'sent_quantity', 'processed_quantity', 'difference', 'unit_code', 'comparison_status']" />
      <p v-else-if="result" class="empty-state">لا توجد سجلات معتمدة لشهر {{ display(result.period_month) }}.</p>
    </div>
  </section>
</template>
