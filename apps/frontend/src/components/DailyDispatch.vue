<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ApiError, type Api } from '../lib/api'
import { localTime } from '../lib/presentation'
import type { Approval } from './DailyApproval.vue'

const props = defineProps<{ api: Api; approval: Approval }>()
const emit = defineEmits<{ changed: [data: unknown, message: string] }>()
const forms: Record<string, string> = { both: 'الورقتان', detailed: 'المفصلة', summary: 'المختصرة' }
const channels: Record<string, string> = { email: 'بريد إلكتروني', paper: 'نسخة ورقية', other: 'وسيلة أخرى' }
const now = () => new Intl.DateTimeFormat('sv-SE', { timeZone: 'Africa/Tripoli', dateStyle: 'short', timeStyle: 'short' }).format(new Date()).replace(' ', 'T')
const empty = () => ({ form: 'both', recipient: '', channel: 'email', sent_at: now(), note: '' })
const open = ref(false), busy = ref(false), error = ref(''), entry = reactive(empty()), cancelling = ref(''), reason = ref('')
/** People who hold an earlier version still need the one in force. */
const unsent = computed(() => {
  const active = props.approval.dispatches.filter(item => !item.cancelled_at)
  return props.approval.approved_version_id !== null && active.length > 0 && !active.some(item => item.version_id === props.approval.approved_version_id)
})
async function send(path: string, body: unknown, message: string) {
  busy.value = true; error.value = ''
  try {
    const { data } = await props.api<{ data: unknown }>(`/daily-report/dispatches${path}`, { method: 'POST', body })
    open.value = false; cancelling.value = ''; reason.value = ''
    emit('changed', data, message)
  } catch (e) { error.value = e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : 'تعذر حفظ السجل.' }
  finally { busy.value = false }
}
function start() { Object.assign(entry, empty()); error.value = ''; open.value = true }
</script>
<template>
  <div class="panel daily-approval">
    <div class="panel-title"><h2>سجل الإرسال</h2><button v-if="approval.may_dispatch && !open" type="button" class="text-button" @click="start">+ تسجيل إرسال</button></div>
    <div class="approval-body">
      <p class="muted">أرسل الملف بطريقتك المعتادة، ثم سجّل هنا لمن أُرسل ومتى.</p>
      <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
      <p v-if="unsent" class="notice warning">أُرسلت نسخة سابقة، ولم يُسجل إرسال النسخة المعتمدة الحالية بعد.</p>
      <form v-if="open" class="dispatch-form" @submit.prevent="send('', { version_id: approval.approved_version_id, ...entry, note: entry.note || null }, 'سُجل الإرسال.')">
        <div class="sheet-fields">
          <label>الجهة المستلمة<input v-model="entry.recipient" name="recipient" maxlength="255" required placeholder="مثال: الإدارة العامة للعمليات" /></label>
          <label>الورقة<select v-model="entry.form" name="form"><option v-for="(title, key) in forms" :key="key" :value="key">{{ title }}</option></select></label>
          <label>طريقة الإرسال<select v-model="entry.channel" name="channel"><option v-for="(title, key) in channels" :key="key" :value="key">{{ title }}</option></select></label>
          <label>وقت الإرسال<input v-model="entry.sent_at" name="sent_at" type="datetime-local" required /></label>
          <label class="wide">ملاحظة<input v-model="entry.note" name="note" maxlength="2000" /></label>
        </div>
        <div class="approval-actions"><button class="button primary" :disabled="busy">{{ busy ? 'جارٍ الحفظ…' : 'حفظ' }}</button><button type="button" class="text-button" :disabled="busy" @click="open = false">تراجع</button></div>
      </form>
      <div v-if="approval.dispatches.length" class="table-scroll"><table>
        <thead><tr><th scope="col">الجهة المستلمة</th><th scope="col">الورقة</th><th scope="col">النسخة</th><th scope="col">الطريقة</th><th scope="col">وقت الإرسال</th><th scope="col">سجّله</th><th scope="col">ملاحظة</th><th scope="col"><span class="sr-only">إلغاء</span></th></tr></thead>
        <tbody><tr v-for="item in approval.dispatches" :key="item.id"><th scope="row">{{ item.recipient }}</th><td>{{ forms[item.form] }}</td><td>{{ item.revision_no }}</td><td>{{ channels[item.channel] }}</td><td>{{ localTime(item.sent_at) }}</td><td>{{ item.created_by_name }}</td><td>{{ item.note ?? '—' }}</td>
          <td><span v-if="item.cancelled_at">أُلغي: {{ item.cancel_reason }}</span><button v-else-if="approval.may_dispatch" type="button" class="text-button" @click="cancelling = item.id; reason = ''; error = ''">إلغاء</button></td></tr></tbody>
      </table></div>
      <p v-else-if="!open" class="empty-state">لم يُسجل إرسال هذا التقرير.</p>
      <form v-if="cancelling" class="approval-reason" @submit.prevent="send(`/${cancelling}/cancel`, { reason }, 'أُلغي سجل الإرسال وبقي في السجل.')">
        <label>سبب إلغاء السجل<textarea v-model="reason" name="cancel_reason" rows="2" minlength="10" maxlength="2000" required /></label>
        <div class="approval-actions"><button class="button primary" :disabled="busy">إلغاء السجل</button><button type="button" class="text-button" :disabled="busy" @click="cancelling = ''">تراجع</button></div>
      </form>
    </div>
  </div>
</template>
