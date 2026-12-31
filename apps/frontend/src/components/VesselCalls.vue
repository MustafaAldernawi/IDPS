<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ApiError, rowsOf, type Api, type Envelope, type Row } from '../lib/api'
import { useAccess } from '../lib/access'
import { amount, display, localTime } from '../lib/presentation'
import { vesselPurposes, type Field } from '../lib/resources'
import DataTable from './DataTable.vue'
import DetailSheet from './DetailSheet.vue'
import RecordEditor from './RecordEditor.vue'

const props = defineProps<{ api: Api }>()
const can = useAccess()
const mayWrite = computed(() => can('marine.write'))
const fields: Field[] = [
  { key: 'facility_id', label: 'المرفق', catalog: 'facilities', required: true },
  { key: 'vessel_name', label: 'اسم السفينة', required: true },
  { key: 'purpose', label: 'نوع العملية', required: true, options: vesselPurposes },
  { key: 'expected_at', label: 'موعد الوصول المتوقع', type: 'datetime-local', required: true },
  { key: 'berth_id', label: 'المرسى المتوقع', catalog: 'berths', match: 'facility_id', only: ['active', '1'] },
  { key: 'voyage_no', label: 'رقم الرحلة' },
  { key: 'cargo_name', label: 'نوع الشحنة' },
  { key: 'planned_quantity', label: 'الكمية المعلنة (طن)', type: 'number' },
  { key: 'source_reference', label: 'رقم المستند', required: true },
  { key: 'notes', label: 'ملاحظات', type: 'textarea' },
]
const correction: [string, string] = ['correct', 'تصحيح الأوقات']
const cargo: [string, string] = ['details', 'بيانات الشحنة']
const steps: Record<string, [string, string][]> = {
  scheduled: [['arrive', 'تسجيل الوصول'], ['reschedule', 'تغيير الموعد'], ['cancel', 'إلغاء الرحلة'], cargo],
  arrived: [['berth', 'تسجيل الرسو'], correction, cargo],
  berthed: [['start', 'بدء الشحن أو التفريغ'], correction, cargo],
  operating: [['depart', 'تسجيل المغادرة'], correction, cargo],
  departed: [correction, cargo],
}
/** Recorded times in step order; a call may correct only the steps it has already taken. */
const recorded: [string, string][] = [['arrived_at', 'وقت الوصول'], ['berthed_at', 'وقت الرسو'], ['operation_started_at', 'وقت بدء العملية'], ['departed_at', 'وقت المغادرة']]
const rows = ref<Row[]>([]), selected = ref<Row | null>(null), total = ref(0), page = ref(1), lastPage = ref(1)
const status = ref(''), creating = ref(false), busy = ref(false), loading = ref(false), error = ref(''), success = ref('')
const errors = ref<Record<string, string[]>>({}), step = reactive({ action: '', at: '', reason: '', berth: '' }), berths = ref<Row[]>([])
const shipment = reactive({ voyage_no: '', cargo_name: '', planned_quantity: '' })
const times = reactive<Record<string, string>>({})
const correctable = computed(() => recorded.slice(0, ['arrived', 'berthed', 'operating', 'departed'].indexOf(String(selected.value?.status)) + 1))
const asInput = (value: unknown) => { const date = new Date(`${String(value ?? '').replace(' ', 'T')}Z`); return Number.isNaN(date.getTime()) ? '' : new Date(date.getTime() - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 16) }
const needsReason = computed(() => ['reschedule', 'cancel', 'correct'].includes(step.action))
const message = (e: unknown, fallback: string) => e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : fallback
let requestNumber = 0
async function load() {
  const number = ++requestNumber
  loading.value = true
  try {
    const result = await props.api<Envelope<Row[]>>(`/vessel-calls?page=${page.value}${status.value ? `&status=${status.value}` : ''}`)
    if (number !== requestNumber) return
    rows.value = rowsOf(result); total.value = result.meta?.total ?? 0; lastPage.value = result.meta?.last_page ?? 1
  } catch (e) { if (number === requestNumber) error.value = message(e, 'تعذر تحميل رحلات السفن.') }
  finally { if (number === requestNumber) loading.value = false }
}
void load()
function open(row: Row) { selected.value = row; creating.value = false; error.value = ''; success.value = ''; Object.assign(step, { action: '', at: '', reason: '', berth: String(row.berth_id ?? '') }) }
async function choose(action: string) {
  step.action = action; error.value = ''
  if (action === 'correct') for (const [key] of recorded) times[key] = asInput(selected.value?.[key])
  if (action === 'details') for (const key of ['voyage_no', 'cargo_name', 'planned_quantity'] as const) shipment[key] = String(selected.value?.[key] ?? '')
  if (!['berth', 'correct'].includes(action) || berths.value.length) return
  try { berths.value = rowsOf(await props.api('/catalogs/berths')) } catch (e) { error.value = message(e, 'تعذر تحميل المراسي.') }
}
async function save(value: Row) {
  busy.value = true; error.value = ''; errors.value = {}
  try { await props.api('/vessel-calls', { method: 'POST', body: value }); creating.value = false; success.value = 'سُجّلت الرحلة في الجدول.'; await load() }
  catch (e) { error.value = message(e, 'تعذر حفظ الرحلة.'); if (e instanceof ApiError) errors.value = e.fields }
  finally { busy.value = false }
}
/** Only what the user changed, so seconds in untouched times are kept. */
function corrections(row: Row) {
  const changed = correctable.value.filter(([key]) => times[key] && times[key] !== asInput(row[key])).map(([key]) => [key, new Date(times[key]!).toISOString()])
  return { ...Object.fromEntries(changed), ...(step.berth && step.berth !== String(row.berth_id ?? '') ? { berth_id: step.berth } : {}) }
}
async function advance() {
  if (!selected.value) return
  busy.value = true; error.value = ''
  try {
    await props.api(`/vessel-calls/${selected.value.id}/${step.action}`, { method: 'POST', body: step.action === 'details' ? { lock_version: selected.value.lock_version, voyage_no: shipment.voyage_no || null, cargo_name: shipment.cargo_name || null, planned_quantity: shipment.planned_quantity || null } : { lock_version: selected.value.lock_version, reason: step.reason || null, ...(step.action === 'correct' ? corrections(selected.value) : step.action === 'cancel' ? {} : { at: new Date(step.at).toISOString() }), ...(step.action === 'berth' ? { berth_id: step.berth } : {}) } })
    selected.value = null; success.value = 'حُفظت حالة الرحلة.'; await load()
  } catch (e) { error.value = message(e, 'تعذر تحديث الرحلة.') }
  finally { busy.value = false }
}
</script>
<template>
  <section>
    <div class="section-toolbar">
      <div class="inline-filters"><label>الحالة<select v-model="status" @change="page = 1; load()"><option value="">كل الحالات</option><option v-for="value in ['scheduled', 'arrived', 'berthed', 'operating', 'departed', 'cancelled']" :key="value" :value="value">{{ display(value) }}</option></select></label></div>
      <button v-if="mayWrite" class="button primary" @click="creating = !creating; selected = null">{{ creating ? 'إغلاق النموذج' : '+ إضافة رحلة' }}</button>
    </div>
    <p v-if="error && !selected" role="alert" class="notice danger">{{ error }}</p><p v-if="success" role="status" class="notice positive">{{ success }}</p>
    <div v-if="creating" class="panel"><div class="panel-title"><h2>رحلة جديدة</h2></div><RecordEditor :fields="fields" direct :api="api" :busy="busy" :errors="errors" @save="save" @cancel="creating = false" /></div>
    <div class="panel">
      <div class="panel-title"><h2>جدول السفن</h2><div class="panel-actions"><span class="muted">{{ display(total) }} رحلة</span><button class="text-button" :disabled="loading" @click="load">↻ تحديث</button></div></div>
      <div v-if="loading && !rows.length" role="status" class="empty-state"><span class="spinner" /> جارٍ تحميل الرحلات…</div>
      <div v-else-if="!rows.length" class="empty-state"><h3>لا توجد رحلات</h3><p>تظهر هنا السفن المتوقعة والراسية والمغادرة.</p></div>
      <DataTable v-else :rows="rows" :columns="['vessel_name', 'purpose', 'berth_name', 'expected_at', 'berthed_at', 'departed_at', 'status']" selectable @select="open" />
      <div v-if="lastPage > 1" class="pagination"><button class="button secondary" :disabled="page <= 1 || loading" @click="page--; load()">السابق</button><span>الصفحة {{ page }} من {{ lastPage }}</span><button class="button secondary" :disabled="page >= lastPage || loading" @click="page++; load()">التالي</button></div>
    </div>
    <DetailSheet v-if="selected" :key="String(selected.id)" :title="display(selected.vessel_name)" :error="error" @close="selected = null; error = ''">
      <dl class="detail-grid">
        <div><dt>الموعد المتوقع</dt><dd>{{ localTime(selected.expected_at) }}</dd></div><div><dt>الوصول</dt><dd>{{ localTime(selected.arrived_at) }}</dd></div>
        <div><dt>المرسى</dt><dd>{{ display(selected.berth_name) }}</dd></div><div><dt>الرسو</dt><dd>{{ localTime(selected.berthed_at) }}</dd></div>
        <div><dt>بدء العملية</dt><dd>{{ localTime(selected.operation_started_at) }}</dd></div><div><dt>المغادرة</dt><dd>{{ localTime(selected.departed_at) }}</dd></div>
        <div><dt>رقم الرحلة</dt><dd>{{ display(selected.voyage_no) }}</dd></div><div><dt>الشحنة المعلنة</dt><dd>{{ display(selected.cargo_name) }}<template v-if="selected.planned_quantity"> · {{ amount(String(selected.planned_quantity)) }} طن</template></dd></div>
        <div><dt>رقم المستند</dt><dd>{{ display(selected.source_reference) }}</dd></div><div><dt>ملاحظات</dt><dd>{{ display(selected.notes) }}</dd></div>
      </dl>
      <form v-if="mayWrite && steps[String(selected.status)]" class="review-actions" @submit.prevent="advance">
        <div class="button-row"><button v-for="[action, title] in steps[String(selected.status)]" :key="action" type="button" class="button secondary" :aria-pressed="step.action === action" @click="choose(action)">{{ title }}</button></div>
        <template v-if="step.action">
          <template v-if="step.action === 'correct'"><label v-for="[key, title] in correctable" :key="key">{{ title }}<input v-model="times[key]" :name="key" type="datetime-local" :required="Boolean(selected[key])" /></label></template>
          <template v-else-if="step.action === 'details'"><label>رقم الرحلة<input v-model="shipment.voyage_no" name="voyage_no" maxlength="64" /></label><label>نوع الشحنة<input v-model="shipment.cargo_name" name="cargo_name" maxlength="255" /></label><label>الكمية المعلنة (طن)<input v-model="shipment.planned_quantity" name="planned_quantity" inputmode="decimal" pattern="\d{1,14}(\.\d{1,6})?" dir="ltr" /></label></template>
          <label v-else-if="step.action !== 'cancel'">{{ step.action === 'reschedule' ? 'الموعد الجديد' : 'الوقت الفعلي' }}<input v-model="step.at" type="datetime-local" required /></label>
          <label v-if="step.action === 'berth' || (step.action === 'correct' && correctable.length > 1)">المرسى<select v-model="step.berth" :required="step.action === 'berth' || Boolean(selected.berthed_at)"><option value="">اختر المرسى</option><option v-for="berth in berths.filter(item => (item.active || item.id === selected?.berth_id) && item.facility_id === selected?.facility_id)" :key="String(berth.id)" :value="String(berth.id)">{{ berth.name_ar }}</option></select></label>
          <label v-if="needsReason">السبب<textarea v-model="step.reason" rows="2" required minlength="10" maxlength="2000" /><small>عشرة أحرف على الأقل.{{ step.action === 'correct' ? ' القيم القديمة تبقى في سجل التدقيق.' : '' }}</small></label>
          <div class="button-row"><button class="button primary" :disabled="busy">{{ busy ? 'جارٍ الحفظ…' : 'حفظ' }}</button></div>
        </template>
      </form>
    </DetailSheet>
  </section>
</template>
