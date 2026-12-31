<script setup lang="ts">
import { ref } from 'vue'
import { ApiError, type Api, type Row } from '../lib/api'
import { display } from '../lib/presentation'
import DataTable from './DataTable.vue'

interface Summary { period_month: string; shipments: Row[] | null; crude_exports?: Row[] | null; releases: Row[] | null; allocations?: Row[] | null; crude_use: Row[] | null; utilities: Row[] | null }
const props = defineProps<{ api: Api }>()
const result = ref<Summary>(), period = ref(''), error = ref(''), loading = ref(false)
const sections = [
  { key: 'shipments', title: 'التوزيع والتصدير', note: 'الشحنات المعتمدة خلال الشهر.', columns: ['product_name', 'destination_kind', 'region', 'transport_mode', 'quantity', 'unit_code', 'shipment_count'] },
  { key: 'crude_exports', title: 'تصدير الخام', note: 'البراميل كما وردت في المستندات. تظهر إذا سُجّلت لكل الشحنات.', columns: ['crude_name', 'origin_kind', 'quantity', 'unit_code', 'quantity_bbl', 'shipment_count'] },
  { key: 'releases', title: 'جاهز للتصدير أو التوزيع', note: 'كميات اعتمدتها الجودة ولم يُتفق على تصديرها ولم تُشحن، من كل الشهور.', columns: ['source_reference', 'product_name', 'tank_name', 'quantity', 'remaining_quantity', 'unit_code'] },
  { key: 'allocations', title: 'مفرج عنه ولم يُشحن', note: 'كميات تم الاتفاق على تصديرها وتنتظر الشحن، من كل الشهور.', columns: ['source_reference', 'buyer_name', 'product_name', 'tank_name', 'quantity', 'remaining_quantity', 'unit_code'] },
  { key: 'crude_use', title: 'توزيع الخام بين الوحدات والمرافق', note: 'نسبة كل جهة من الخام المصروف المعتمد خلال الشهر.', columns: ['destination_kind', 'quantity', 'unit_code', 'share_pct'] },
  { key: 'utilities', title: 'إنتاج المرافق', note: 'كل خدمة بوحدتها الأصلية، ولا تُجمع الخدمات المختلفة.', columns: ['utility_code', 'quantity', 'unit_code', 'total_status'] },
] as const
let requestNumber = 0
async function load() {
  const number = ++requestNumber
  loading.value = true; error.value = ''
  try {
    const data = (await props.api<{ data: Summary }>('/movement-summary' + (period.value ? `?period_month=${period.value}` : ''))).data
    if (number === requestNumber) result.value = data
  } catch (e) { if (number === requestNumber) { result.value = undefined; error.value = e instanceof ApiError ? e.message : 'تعذر تحميل الملخص.' } }
  finally { if (number === requestNumber) loading.value = false }
}
void load()
</script>
<template>
  <section>
    <div class="section-toolbar"><div class="inline-filters"><label>الشهر<input v-model="period" type="month" @change="load" /></label></div><button class="text-button" :disabled="loading" @click="load">↻ تحديث</button></div>
    <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
    <div v-if="loading && !result" role="status" class="empty-state"><span class="spinner" /> جارٍ تحميل الملخص…</div>
    <template v-for="section in sections" :key="section.key">
      <div v-if="result?.[section.key]" class="panel">
        <div class="panel-title"><h2>{{ section.title }}</h2></div>
        <p class="form-note" style="padding-top: 14px">{{ section.note }}</p>
        <DataTable v-if="result[section.key]?.length" :rows="result[section.key] ?? []" :columns="[...section.columns]" />
        <p v-else class="empty-state">لا توجد سجلات معتمدة{{ ['releases', 'allocations'].includes(section.key) ? '' : ` لشهر ${display(result.period_month)}` }}.</p>
      </div>
    </template>
  </section>
</template>
