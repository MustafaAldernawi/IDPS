<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ApiError, type Api } from '../lib/api'
import { display, localTime } from '../lib/presentation'

type Step = 'supervisor' | 'coordinator' | 'manager'
export interface Approval {
  state: 'draft' | 'in_review' | 'approved' | 'correcting'; fingerprint: string; version_id: string | null; revision_no: number
  steps: { step: Step; title: string; approver_name: string | null; approved_at: string | null }[]
  next_step: Step | null; may_approve: boolean; may_return: boolean; may_correct: boolean; blockers: string[]; day_finished: boolean; sources_changed: boolean
  correction_reason: string | null; returned: { by: string; at: string; reason: string } | null
  versions: { id: string; attempt_no: number; revision_no: number; status: string; created_at: string; reason: string | null }[]; waiting_dates: string[]
  approved_version_id: string | null; may_dispatch: boolean
  dispatches: { id: string; version_id: string; revision_no: number; form: string; recipient: string; channel: string; sent_at: string; note: string | null; created_by_name: string; cancelled_at: string | null; cancel_reason: string | null }[]
}
const props = defineProps<{ api: Api; facility: string; date: string; approval: Approval; dirty: boolean }>()
const emit = defineEmits<{ changed: [data: unknown, message: string]; version: [id: string] }>()
const busy = ref(false), error = ref(''), form = reactive({ action: '' as '' | 'return' | 'correct', reason: '' })
const last = computed(() => props.approval.next_step === 'manager')
const blocked = computed(() => props.dirty || props.approval.blockers.length > 0)
const label = computed(() => props.approval.next_step === 'supervisor' ? 'اعتماد وإحالة إلى المنسق' : last.value ? 'اعتماد نهائي وقفل التقرير' : 'اعتماد وإحالة إلى المدير')
watch(() => [props.date, props.approval], () => { Object.assign(form, { action: '', reason: '' }); error.value = '' })

async function send(path: string, body: unknown, message: string) {
  busy.value = true; error.value = ''
  try { emit('changed', (await props.api<{ data: unknown }>(`/daily-report/${path}`, { method: 'POST', body })).data, message) }
  catch (e) { error.value = e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : 'تعذر تنفيذ الإجراء.' }
  finally { busy.value = false }
}
function approve() {
  if (!props.approval.day_finished && !window.confirm('هذا اليوم لم ينتهِ بعد، وقد تُسجل له بيانات أخرى. هل تريد الاعتماد الآن؟')) return
  if (last.value && !window.confirm('الاعتماد النهائي يقفل التقرير. أي تعديل بعده يحتاج نسخة جديدة تمر بالمراحل الثلاث. هل تريد المتابعة؟')) return
  void send('approve', { facility_id: props.facility, date: props.date, step: props.approval.next_step, fingerprint: props.approval.fingerprint }, last.value ? 'اعتُمد التقرير نهائيًا وقُفل.' : 'اعتُمدت المرحلة وأُحيل التقرير إلى التالية.')
}
function submit() {
  if (form.action === 'return') void send('return', { version_id: props.approval.version_id, reason: form.reason }, 'أُرجع التقرير للتعديل.')
  else void send('correct', { facility_id: props.facility, date: props.date, reason: form.reason }, 'فُتح التصحيح. النسخة المعتمدة سارية حتى تُعتمد النسخة الجديدة.')
}
</script>
<template>
  <div class="panel daily-approval">
    <div class="panel-title"><h2>اعتماد التقرير</h2><span class="muted">النسخة {{ approval.revision_no }}</span></div>
    <ol class="approval-steps">
      <li v-for="item in approval.steps" :key="item.step" :class="{ done: item.approver_name, next: item.step === approval.next_step }" :aria-current="item.step === approval.next_step ? 'step' : undefined">
        <strong>{{ item.title }}</strong>
        <span v-if="item.approver_name">اعتمده {{ item.approver_name }}<br />{{ localTime(item.approved_at) }}</span>
        <span v-else>{{ item.step === approval.next_step ? 'المرحلة الحالية' : 'لم تصل بعد' }}</span>
      </li>
    </ol>
    <div class="approval-body">
      <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
      <p v-if="approval.returned" class="notice warning">أرجعه {{ approval.returned.by }} في {{ localTime(approval.returned.at) }}: {{ approval.returned.reason }}</p>
      <p v-if="approval.state === 'correcting'" class="notice warning">تصحيح مفتوح: {{ approval.correction_reason }}. النسخة المعتمدة السابقة سارية حتى تُعتمد هذه.</p>
      <p v-if="approval.sources_changed" class="notice warning">تغيّرت سجلات مرتبطة بهذا اليوم بعد الاعتماد الأول. الأرقام المعروضة هي نسخة الاعتماد.</p>
      <p v-for="item in approval.blockers" :key="item" class="notice warning">{{ item }}</p>
      <p v-if="dirty && approval.may_approve" class="notice warning">احفظ التعديلات قبل الاعتماد.</p>
      <form v-if="form.action" class="approval-reason" @submit.prevent="submit">
        <label>{{ form.action === 'return' ? 'سبب الإرجاع' : 'سبب التصحيح' }}<textarea v-model="form.reason" name="reason" rows="2" minlength="10" maxlength="2000" required /></label>
        <div class="approval-actions"><button class="button primary" :disabled="busy">{{ form.action === 'return' ? 'إرجاع للتعديل' : 'فتح التصحيح' }}</button><button type="button" class="text-button" :disabled="busy" @click="form.action = ''">تراجع</button></div>
      </form>
      <div v-else class="approval-actions">
        <button v-if="approval.may_approve" type="button" class="button primary" :disabled="busy || blocked" @click="approve">{{ busy ? 'جارٍ التنفيذ…' : label }}</button>
        <button v-if="approval.may_return" type="button" class="text-button" :disabled="busy" @click="form.action = 'return'">إرجاع للتعديل</button>
        <button v-if="approval.may_correct" type="button" class="text-button" :disabled="busy" @click="form.action = 'correct'">فتح تصحيح</button>
      </div>
      <details v-if="approval.versions.length"><summary>سجل النسخ ({{ approval.versions.length }})</summary>
        <div class="table-scroll"><table>
          <thead><tr><th scope="col">المحاولة</th><th scope="col">النسخة</th><th scope="col">الحالة</th><th scope="col">التاريخ</th><th scope="col">السبب</th><th scope="col"><span class="sr-only">عرض</span></th></tr></thead>
          <tbody><tr v-for="item in approval.versions" :key="item.id"><td>{{ item.attempt_no }}</td><td>{{ item.revision_no }}</td><td>{{ display(item.status) }}</td><td>{{ localTime(item.created_at) }}</td><td>{{ item.reason ?? '—' }}</td><td><button type="button" class="text-button" @click="emit('version', item.id)">عرض</button></td></tr></tbody>
        </table></div>
      </details>
    </div>
  </div>
</template>
