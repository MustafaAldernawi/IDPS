<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ApiError, rowsOf, type Api, type Envelope, type Row } from '../lib/api'
import { useAccess } from '../lib/access'
import { display, localTime } from '../lib/presentation'
import type { Field } from '../lib/resources'
import DataTable from './DataTable.vue'
import DetailSheet from './DetailSheet.vue'
import RecordEditor from './RecordEditor.vue'

const props = defineProps<{ api: Api }>()
const can = useAccess()
const mayWrite = computed(() => can('marine.write'))
const fields: Field[] = [
  { key: 'berth_id', label: 'المرسى', catalog: 'berths', required: true, only: ['active', '1'] },
  { key: 'reason_code', label: 'سبب الإغلاق', required: true, options: [['weather', 'رداءة الطقس'], ['emergency_maintenance', 'صيانة طارئة'], ['planned_maintenance', 'صيانة مبرمجة']] },
  { key: 'started_at', label: 'بداية الإغلاق', type: 'datetime-local', required: true },
  { key: 'ended_at', label: 'نهاية الإغلاق', type: 'datetime-local', help: 'اتركها فارغة إذا كان الإغلاق مستمرًا' },
  { key: 'source_reference', label: 'رقم المستند', required: true },
  { key: 'notes', label: 'ملاحظات', type: 'textarea' },
]
const today = new Date(), month = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}`
const from = ref(month), to = ref(month), berths = ref<Row[]>([]), unplaced = ref(0), asOf = ref('')
const closures = ref<Row[]>([]), page = ref(1), lastPage = ref(1), selected = ref<Row | null>(null), step = reactive({ action: '', at: '', reason: '' })
const creating = ref(false), busy = ref(false), loading = ref(false), error = ref(''), success = ref(''), errors = ref<Record<string, string[]>>({})
const percentages = ['occupancy_pct', 'weather_pct', 'emergency_maintenance_pct', 'planned_maintenance_pct', 'free_pct']
const message = (e: unknown, fallback: string) => e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : fallback
let requestNumber = 0
async function load() {
  const current = ++requestNumber
  loading.value = true; error.value = ''
  try {
    const [report, list] = await Promise.all([
      props.api<{ data: { berths: Row[]; unplaced_calls: number; as_of: string } }>(`/berth-occupancy?${new URLSearchParams({ period_from: from.value, period_to: to.value })}`),
      props.api<Envelope<Row[]>>(`/berth-closures?page=${page.value}`),
    ])
    if (current !== requestNumber) return
    berths.value = report.data.berths.map(row => Object.fromEntries(Object.entries(row).map(([key, value]) => [key, percentages.includes(key) && value !== null ? Number(value) : value])))
    unplaced.value = report.data.unplaced_calls; asOf.value = report.data.as_of
    closures.value = rowsOf(list); lastPage.value = list.meta?.last_page ?? 1
  } catch (e) { if (current === requestNumber) { berths.value = []; error.value = message(e, 'تعذر تحميل إشغال المراسي.') } }
  finally { if (current === requestNumber) loading.value = false }
}
void load()
function open(row: Row) { selected.value = row; creating.value = false; success.value = ''; Object.assign(step, { action: '', at: '', reason: '' }) }
async function send(path: string, body: Row, done: string, fallback: string) {
  busy.value = true; error.value = ''; errors.value = {}
  try { await props.api(path, { method: 'POST', body }); creating.value = false; selected.value = null; await load(); success.value = done }
  catch (e) { error.value = message(e, fallback); if (e instanceof ApiError) errors.value = e.fields }
  finally { busy.value = false }
}
const save = (value: Row) => send('/berth-closures', value, 'سُجّل إغلاق المرسى.', 'تعذر حفظ الإغلاق.')
function advance() {
  if (!selected.value) return
  const { id, lock_version } = selected.value
  void send(`/berth-closures/${id}/${step.action}`, { lock_version, ...(step.action === 'end' ? { at: new Date(step.at).toISOString() } : { reason: step.reason }) }, 'حُفظ التعديل.', 'تعذر تعديل الإغلاق.')
}
</script>
<template>
  <section>
    <form class="section-toolbar" @submit.prevent="load">
      <div class="inline-filters"><label>من شهر<input v-model="from" type="month" required /></label><label>إلى شهر<input v-model="to" type="month" required /></label></div>
      <button class="button primary" :disabled="loading">{{ loading ? 'جارٍ الحساب…' : 'عرض الإشغال' }}</button>
    </form>
    <p v-if="error && !selected" role="alert" class="notice danger">{{ error }}</p><p v-if="success" role="status" class="notice positive">{{ success }}</p>
    <p v-if="unplaced" class="notice warning">{{ display(unplaced) }} رحلة في الفترة بلا مرسى أو وقت رسو، ولم تدخل في الحساب.</p>
    <div class="panel">
      <div class="panel-title"><h2>إشغال كل مرسى</h2><span v-if="asOf" class="muted">محسوب حتى {{ localTime(asOf) }}</span></div>
      <div v-if="loading && !berths.length" role="status" class="empty-state"><span class="spinner" /> جارٍ الحساب…</div>
      <div v-else-if="!berths.length" class="empty-state"><h3>لا توجد مراسٍ</h3><p>تُضاف المراسي من الإعدادات.</p></div>
      <template v-else>
        <DataTable :rows="berths" :columns="['berth_name', 'occupancy_pct', ...percentages.slice(1), 'vessel_count', 'loading_count', 'discharge_count', 'occupancy_status']" />
        <p class="form-note" style="padding-top: 14px">الإشغال من وقت الرسو إلى المغادرة ÷ وقت الفترة. الانتظار قبل الرسو لا يُحسب. أسباب الإغلاق تُحسب خارج وقت الإشغال فقط.</p>
      </template>
    </div>
    <div v-if="creating" class="panel"><div class="panel-title"><h2>إغلاق مرسى</h2></div><RecordEditor :fields="fields" direct :api="api" :busy="busy" :errors="errors" @save="save" @cancel="creating = false" /></div>
    <div class="panel">
      <div class="panel-title"><h2>فترات إغلاق المراسي</h2><button v-if="mayWrite" class="text-button" @click="creating = !creating; selected = null">{{ creating ? 'إغلاق النموذج' : '+ تسجيل إغلاق' }}</button></div>
      <DataTable v-if="closures.length" :rows="closures" :columns="['berth_name', 'reason_code', 'started_at', 'ended_at', 'source_reference', 'status']" :selectable="mayWrite" @select="open" />
      <div v-else class="empty-state"><p>لا توجد فترات إغلاق مسجلة.</p></div>
      <div v-if="lastPage > 1" class="pagination"><button class="button secondary" :disabled="page <= 1 || loading" @click="page--; load()">السابق</button><span>الصفحة {{ page }} من {{ lastPage }}</span><button class="button secondary" :disabled="page >= lastPage || loading" @click="page++; load()">التالي</button></div>
    </div>
    <DetailSheet v-if="selected" :key="String(selected.id)" :title="`${display(selected.berth_name)} · ${display(selected.reason_code)}`" :error="error" @close="selected = null; error = ''">
      <p v-if="selected.status !== 'recorded'" class="empty-state">هذا السجل ملغى.</p>
      <form v-else class="review-actions" @submit.prevent="advance">
        <div class="button-row"><button v-if="!selected.ended_at" type="button" class="button secondary" :aria-pressed="step.action === 'end'" @click="step.action = 'end'">إنهاء الإغلاق</button><button type="button" class="button secondary" :aria-pressed="step.action === 'cancel'" @click="step.action = 'cancel'">إلغاء السجل</button></div>
        <label v-if="step.action === 'end'">وقت الانتهاء<input v-model="step.at" type="datetime-local" required /></label>
        <label v-if="step.action === 'cancel'">السبب<textarea v-model="step.reason" rows="2" required minlength="10" maxlength="2000" /><small>عشرة أحرف على الأقل.</small></label>
        <div v-if="step.action" class="button-row"><button class="button primary" :disabled="busy">{{ busy ? 'جارٍ الحفظ…' : 'حفظ' }}</button></div>
      </form>
    </DetailSheet>
  </section>
</template>
