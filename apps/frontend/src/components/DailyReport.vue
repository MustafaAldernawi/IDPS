<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ApiError, rowsOf, type Api, type Row } from '../lib/api'
import { useAccess } from '../lib/access'
import { amount, display, localTime, plainNumber } from '../lib/presentation'
import DailyApproval, { type Approval } from './DailyApproval.vue'
import DailyDispatch from './DailyDispatch.vue'
import SheetInput from './SheetInput.vue'

type Flag = 'at_least' | 'shutdown' | null
interface Cell { quantity: string; flag: Flag }
interface Stock { stock: string | null; free_space: string | null; stock_status: string; unknown_tanks: string[] }
interface Product extends Stock { code: string; name_ar: string | null; produced: string | null; produced_status: string; ready: string | null; allocated?: string | null }
interface Total { quantity: string | null; computed: string | null; difference: string | null; barrels: string | null; base_date: string | null; missing_days: number; status: string }
interface Report {
  facility_id: string; date: string; as_of: string; pending_count: number; warnings: string[]
  sheet: { lock_version: number; source_reference: string; weather_code: string | null; port_code: string | null; remarks: string | null; updated_at: string; updated_by_name: string; values: Record<string, { quantity: string | null; flag: Flag }> } | null
  crude: Stock & { processed: string | null; processed_status: string; received: string | null; mix: { id: string; crude_name: string; quantity: string | null; share_pct: string | null }[] }
  year: { processed: Total; received: Total }
  products: Product[]
  asphalt: { feed: string | null; topped_stock: Stock; products: Product[] }
  fuel: { code: string; quantity: string | null; fuel_status: string }[]
  port: { id: string; carrier: string; number: string | null; purpose: string; cargo: string | null; planned_quantity: string | null; quantity: string | null; business_date: string | null; port_status: string }[]
  approval?: Approval
  version?: { id: string; attempt_no: number; revision_no: number; status: string; steps: Approval['steps'] }
}
const props = defineProps<{ api: Api }>()
const can = useAccess()
const units: [string, string][] = [['CDU_1', 'الوحدة الأولى'], ['CDU_2', 'الوحدة الثانية'], ['ASPHALT_ZAWIYA', 'أسفلت الزاوية'], ['ASPHALT_BENGHAZI', 'أسفلت بنغازي']]
const plants: [string, string][] = [['REFINERY', 'المصفاة'], ['ASPHALT_ZAWIYA', 'أسفلت الزاوية'], ['ASPHALT_BENGHAZI', 'أسفلت بنغازي']]
const benghazi: [string, string, string, string, string][] = [['أسفلت', 'asphalt', 'asphalt_stock', 'asphalt_ready', 'BENGHAZI_ASPHALT'], ['ديزل خوائي', 'vgo', 'vgo_stock', 'vgo_ready', 'BENGHAZI_VACUUM_GAS_OIL']]
const cans: [string, string][] = [['1L', 'عبوة 1 لتر'], ['4L', 'عبوة 4 لتر'], ['20L', 'جالون 20 لتر'], ['200L', 'برميل 200 لتر']]
const names: Record<string, string> = { HEAVY_FUEL_OIL: 'زيت وقود ثقيل', DIESEL: 'وقود الديزل' }

const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Tripoli' })
const today = parts.format(new Date())
const facilities = ref<Row[]>([]), facility = ref(''), date = ref(parts.format(new Date(Date.now() - 86_400_000)))
const report = ref<Report>(), loading = ref(false), busy = ref(false), error = ref(''), success = ref(''), saved = ref('')
const waiting = computed(() => (report.value?.approval?.waiting_dates ?? []).filter(day => day !== report.value?.date))
const mayWrite = computed(() => can('planning.write') && ['draft', 'correcting'].includes(report.value?.approval?.state ?? ''))
const cells = reactive<Record<string, Cell>>({})
const form = reactive({ source_reference: '', weather_code: '', port_code: '', remarks: '' })
const cell = (metric: string): Cell => cells[metric]!
/** Extra products have no line in the printed report, so nothing is typed for them. */
/** Versions approved before the two states were separated hold one combined figure. */
const split = computed(() => (report.value?.products ?? []).some(product => 'allocated' in product))
const printed = computed(() => new Set([...(report.value?.products ?? []).slice(0, 9), ...(report.value?.asphalt.products ?? [])].map(product => product.code)))
const values = () => Object.entries(cells).filter(([, value]) => value.quantity !== '' || value.flag === 'shutdown').map(([metric, value]) => ({ metric, quantity: value.flag === 'shutdown' ? null : plainNumber(value.quantity), flag: value.flag })).sort((a, b) => a.metric.localeCompare(b.metric))
const snapshot = () => JSON.stringify([values(), form])
const dirty = computed(() => Boolean(report.value) && snapshot() !== saved.value)
const message = (e: unknown, fallback: string) => e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : fallback

function show(data: Report) {
  const metrics = [...units.map(([code]) => `capacity.${code}`), ...plants.map(([code]) => `operating_days.${code}`), ...cans.map(([code]) => `cans.${code}`),
    ...[...data.products, ...data.asphalt.products].map(product => `ullage.${product.code}`), ...benghazi.flatMap(([, output, stock, ready, ullage]) => [output, stock, ready].map(key => `benghazi.${key}`).concat(`ullage.${ullage}`)),
    'benghazi.feed', 'benghazi.topped_stock', 'barrels.processed', 'barrels.received', 'barrels.stock', 'year.processed_t', 'year.received_t', 'year_barrels.processed', 'year_barrels.received']
  for (const key of Object.keys(cells)) if (!metrics.includes(key)) delete cells[key]
  for (const metric of metrics) cells[metric] = { quantity: '', flag: null }
  for (const [metric, value] of Object.entries(data.sheet?.values ?? {})) cells[metric] = { quantity: value.quantity === null ? '' : plainNumber(amount(value.quantity)), flag: value.flag }
  Object.assign(form, { source_reference: data.sheet?.source_reference ?? '', weather_code: data.sheet?.weather_code ?? '', port_code: data.sheet?.port_code ?? '', remarks: data.sheet?.remarks ?? '' })
  saved.value = snapshot()
  report.value = data
}
let requestNumber = 0
async function load() {
  if (!facility.value || !date.value) return
  const number = ++requestNumber
  loading.value = true; error.value = ''; success.value = ''
  try {
    const data = (await props.api<{ data: Report }>(`/daily-report?facility_id=${facility.value}&date=${date.value}`)).data
    if (number === requestNumber) show(data)
  } catch (e) { if (number === requestNumber) { report.value = undefined; error.value = message(e, 'تعذر تحميل بيانات اليوم.') } }
  finally { if (number === requestNumber) loading.value = false }
}
/** Typed values belong to the day on screen, so leaving it needs a decision. */
function move(event: Event, field: 'facility' | 'date') {
  const input = event.target as HTMLInputElement, target = field === 'date' ? date : facility
  if (dirty.value && !window.confirm('توجد تعديلات لم تُحفظ في هذا اليوم. هل تريد تركها؟')) { input.value = target.value; return }
  target.value = input.value
  void load()
}
function reload() { if (!dirty.value || window.confirm('التحديث يلغي التعديلات التي لم تُحفظ. هل تريد المتابعة؟')) void load() }
function changed(data: unknown, text: string) { show(data as Report); error.value = ''; success.value = text }
function openDate(value: string) {
  if (dirty.value && !window.confirm('توجد تعديلات لم تُحفظ في هذا اليوم. هل تريد تركها؟')) return
  date.value = value
  void load()
}
async function print(kind: 'detailed' | 'summary') {
  if (!report.value) return
  const { facility_id, date: day, version, approval } = report.value
  const query = new URLSearchParams({ facility_id, date: day, form: kind })
  const id = version?.id ?? approval?.version_id
  if (id) query.set('version_id', id)
  busy.value = true; error.value = ''
  try {
    const url = URL.createObjectURL(await props.api<Blob>(`/daily-report/pdf?${query}`, { download: true }))
    const link = document.createElement('a')
    link.href = url; link.download = `daily-report-${day}-${kind}.pdf`; link.click()
    URL.revokeObjectURL(url)
  } catch (e) { error.value = message(e, 'تعذر تجهيز ملف PDF.') }
  finally { busy.value = false }
}
async function openVersion(id: string) {
  if (dirty.value && !window.confirm('توجد تعديلات لم تُحفظ في هذا اليوم. هل تريد تركها؟')) return
  const number = ++requestNumber
  loading.value = true; error.value = ''; success.value = ''
  try {
    const data = (await props.api<{ data: Report }>(`/daily-report/versions/${id}`)).data
    if (number === requestNumber) show(data)
  } catch (e) { if (number === requestNumber) error.value = message(e, 'تعذر عرض النسخة.') }
  finally { if (number === requestNumber) loading.value = false }
}
async function save() {
  if (!report.value) return
  busy.value = true; error.value = ''; success.value = ''
  try {
    const body = { facility_id: report.value.facility_id, date: report.value.date, lock_version: report.value.sheet?.lock_version ?? 0, source_reference: form.source_reference, weather_code: form.weather_code || null, port_code: form.port_code || null, remarks: form.remarks || null, values: values() }
    show((await props.api<{ data: Report }>('/daily-report', { method: 'PUT', body })).data)
    success.value = 'حُفظت بيانات اليوم.'
  } catch (e) { error.value = message(e, 'تعذر حفظ بيانات اليوم.') }
  finally { busy.value = false }
}
const stockText = (stock: Stock) => stock.stock !== null ? amount(stock.stock) : stock.stock_status === 'balance_unknown' ? 'ينقص قياس' : stock.stock_status === 'source_conflict' ? 'تعارض' : '—'
const stockHint = (stock: Stock) => stock.unknown_tanks.length ? `بلا قياس معتمد بالطن: ${stock.unknown_tanks.join('، ')}` : ''
const measured = (value: string | null, status: string) => value !== null ? amount(value) : status === 'source_conflict' ? 'تعارض' : '—'
/** Estimate only: the refinery has not confirmed its formula. Rounded down, so a tank never looks emptier than it is. */
const fillDays = (product: Product) => {
  const [space, rate] = [Number(product.free_space), Number(product.produced)]
  return product.free_space === null || product.produced === null || !(rate > 0) ? '—' : amount(String(Math.floor(space / rate * 10) / 10))
}
function yearNote(total: Total, received: boolean) {
  if (total.status === 'source_conflict') return 'سجلات الفترة متعارضة.'
  if (total.quantity === null) return received ? 'اكتب التراكمي من آخر تقرير ورقي مرة واحدة، وتُضاف إليه الاستلامات المعتمدة بعده.' : `ينقص سجل معتمد لعدد ${total.missing_days} يوم. يمكنك كتابة التراكمي من آخر تقرير ورقي.`
  if (total.computed === null) return 'مكتوب من التقرير الورقي.'
  return total.base_date ? `محسوب من تراكمي ${total.base_date} والسجلات المعتمدة بعده.` : 'محسوب من سجلات السنة المعتمدة.'
}
onMounted(async () => {
  try { facilities.value = rowsOf(await props.api('/catalogs/facilities')); facility.value = String(facilities.value[0]?.id ?? ''); await load() }
  catch (e) { error.value = message(e, 'تعذر تحميل المرافق.') }
})
</script>
<template>
  <section class="daily-report">
    <div class="section-toolbar">
      <div class="inline-filters">
        <label v-if="facilities.length > 1">المرفق<select :value="facility" @change="move($event, 'facility')"><option v-for="item in facilities" :key="String(item.id)" :value="String(item.id)">{{ item.name_ar }}</option></select></label>
        <label>تاريخ اليوم<input :value="date" type="date" name="date" :max="today" required @change="move($event, 'date')" /></label>
      </div>
      <div class="approval-actions sheet-print">
        <template v-if="report"><button v-for="[kind, title] in ([['detailed', 'المفصلة PDF'], ['summary', 'المختصرة PDF']] as const)" :key="kind" type="button" class="text-button" :disabled="busy || loading || dirty" :title="dirty ? 'احفظ التعديلات قبل الطباعة' : undefined" @click="print(kind)">↓ {{ title }}</button></template>
        <button class="text-button" :disabled="loading" @click="reload">↻ تحديث</button>
      </div>
    </div>
    <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
    <p v-if="success" role="status" class="notice positive">{{ success }}</p>
    <div v-if="loading && !report" role="status" class="empty-state"><span class="spinner" /> جارٍ تحميل بيانات اليوم…</div>
    <p v-if="waiting.length" class="notice warning">بانتظار اعتمادك: <button v-for="day in waiting" :key="day" type="button" class="text-button" @click="openDate(day)"><bdi dir="ltr">{{ day }}</bdi></button></p>
    <form v-if="report" :aria-busy="loading" @submit.prevent="save">
      <div v-if="report.version" class="notice warning"><strong>محاولة {{ report.version.attempt_no }}، النسخة {{ report.version.revision_no }}: {{ display(report.version.status) }}.</strong> للعرض فقط.
        <span v-for="item in report.version.steps.filter(step => step.approver_name)" :key="item.step"> {{ item.title }}: {{ item.approver_name }}، {{ localTime(item.approved_at) }}.</span>
        <button type="button" class="text-button" @click="load">الرجوع إلى التقرير الحالي</button></div>
      <p v-else-if="report.approval?.state === 'approved'" class="notice positive">تقرير معتمد ومقفل. الأرقام كما اعتُمدت.</p>
      <p v-else-if="report.approval?.state === 'in_review'" class="notice warning">قيد الاعتماد. الأرقام ثابتة منذ الاعتماد الأول، ولا يمكن تعديلها إلا بعد إرجاع التقرير.</p>
      <p v-else class="notice warning">مسودة غير معتمدة. الأرقام الثابتة محسوبة من السجلات المعتمدة، والخانات البيضاء تُكتب هنا. «—» تعني غير مسجل، وليست صفرًا.</p>
      <p v-if="report.pending_count" class="notice warning">{{ report.pending_count }} سجل لهذا اليوم غير معتمد، ولم يدخل في الأرقام.</p>
      <p v-for="warning in report.warnings" :key="warning" role="alert" class="notice danger">{{ warning }}</p>

      <div class="panel">
        <div class="panel-title"><h2>أولًا: المصفاة</h2></div>
        <div class="sheet-fields">
          <div v-for="[code, title] in units" :key="code" class="sheet-field"><span>الطاقة الإنتاجية — {{ title }} %</span>
            <span class="sheet-pair"><SheetInput v-model="cell(`capacity.${code}`).quantity" :name="`capacity.${code}`" :label="`الطاقة الإنتاجية ${title}`" :disabled="!mayWrite || cell(`capacity.${code}`).flag === 'shutdown'" />
              <span class="sheet-check"><input :id="`shutdown-${code}`" type="checkbox" :disabled="!mayWrite" :checked="cell(`capacity.${code}`).flag === 'shutdown'" @change="cells[`capacity.${code}`] = { quantity: '', flag: ($event.target as HTMLInputElement).checked ? 'shutdown' : null }" /><label :for="`shutdown-${code}`">متوقفة</label></span></span>
          </div>
          <label v-for="[code, title] in plants" :key="code">أيام التشغيل — {{ title }}<SheetInput v-model="cell(`operating_days.${code}`).quantity" :name="`operating_days.${code}`" :label="`أيام التشغيل ${title}`" :disabled="!mayWrite" /></label>
        </div>
        <div class="table-scroll"><table>
          <thead><tr><th scope="col">الخام</th><th scope="col">بالطن المتري</th><th scope="col">بالبراميل</th><th scope="col">ملاحظة</th></tr></thead>
          <tbody>
            <tr><th scope="row">مكرر يومي</th><td>{{ measured(report.crude.processed, report.crude.processed_status) }}</td><td><SheetInput v-model="cell('barrels.processed').quantity" name="barrels.processed" label="المكرر اليومي بالبراميل" :disabled="!mayWrite" /></td><td><span v-for="item in report.crude.mix" :key="item.id" class="sheet-mix">{{ item.crude_name }} {{ item.share_pct === null ? '—' : `${amount(item.share_pct)}%` }}</span></td></tr>
            <tr><th scope="row">مستلم يومي</th><td>{{ amount(report.crude.received) }}</td><td><SheetInput v-model="cell('barrels.received').quantity" name="barrels.received" label="المستلم اليومي بالبراميل" :disabled="!mayWrite" /></td><td>{{ report.crude.received === null ? 'لا يوجد استلام معتمد لهذا اليوم.' : '' }}</td></tr>
            <tr><th scope="row">الرصيد</th><td>{{ stockText(report.crude) }}</td><td><SheetInput v-model="cell('barrels.stock').quantity" name="barrels.stock" label="الرصيد بالبراميل" :disabled="!mayWrite" /></td><td>{{ stockHint(report.crude) }}</td></tr>
            <tr v-for="[kind, title] in ([['processed', 'مكرر من بداية السنة'], ['received', 'مستلم من بداية السنة']] as const)" :key="kind"><th scope="row">{{ title }}</th>
              <td><span>{{ amount(report.year[kind].quantity) }}</span><SheetInput v-model="cell(`year.${kind}_t`).quantity" :name="`year.${kind}_t`" :label="`${title} بالطن من التقرير الورقي`" placeholder="من الورقة" :disabled="!mayWrite" /></td>
              <td><span>{{ amount(report.year[kind].barrels) }}</span><SheetInput v-model="cell(`year_barrels.${kind}`).quantity" :name="`year_barrels.${kind}`" :label="`${title} بالبراميل من التقرير الورقي`" placeholder="من الورقة" :disabled="!mayWrite" /></td>
              <td>{{ yearNote(report.year[kind], kind === 'received') }}</td></tr>
          </tbody>
        </table></div>
      </div>

      <div v-for="[title, products] in ([['منتجات التكرير النهائية بالطن المتري', report.products], ['ثانيًا: أسفلت الزاوية', report.asphalt.products]] as const)" :key="title" class="panel">
        <div class="panel-title"><h2>{{ title }}</h2></div>
        <dl v-if="products === report.asphalt.products" class="detail-grid"><div><dt>الخام المقطوف الداخل للوحدة (طن)</dt><dd>{{ amount(report.asphalt.feed) }}</dd></div><div><dt>مخزون الخام المقطوف (طن)</dt><dd :title="stockHint(report.asphalt.topped_stock)">{{ stockText(report.asphalt.topped_stock) }}</dd></div></dl>
        <p class="form-note">الفراغ التقديري = المساحة الفارغة ÷ إنتاج اليوم، بدون خصم السحب والشحن. للمقارنة فقط ولا يُطبع في الـPDF. الرقم الرسمي هو المكتوب في الخانة.</p>
        <div class="table-scroll"><table>
          <thead><tr><th scope="col">المنتج</th><th scope="col">الإنتاج اليومي</th><th scope="col">المخزون الحالي</th><th v-if="split" scope="col">الجاهز للتصدير</th><th scope="col">مفرج عنه ولم يُشحن</th><th scope="col">المساحة الفارغة (طن)</th><th scope="col">الفراغ بالأيام</th></tr></thead>
          <tbody><tr v-for="product in products" :key="product.code"><th scope="row">{{ product.name_ar ?? product.code }}<small v-if="!product.name_ar"> غير مضاف في المرجعيات</small></th><td>{{ measured(product.produced, product.produced_status) }}</td><td :title="stockHint(product)">{{ stockText(product) }}</td><td>{{ amount(product.ready) }}</td><td v-if="split">{{ amount(product.allocated ?? null) }}</td><td>{{ amount(product.free_space) }}</td>
            <td><span v-if="printed.has(product.code)" class="sheet-pair"><SheetInput v-model="cell(`ullage.${product.code}`).quantity" :name="`ullage.${product.code}`" :label="`الفراغ بالأيام ${product.name_ar ?? product.code}`" :disabled="!mayWrite" /><span class="sheet-check"><input :id="`more-${product.code}`" type="checkbox" :disabled="!mayWrite" :checked="cell(`ullage.${product.code}`).flag === 'at_least'" @change="cell(`ullage.${product.code}`).flag = ($event.target as HTMLInputElement).checked ? 'at_least' : null" /><label :for="`more-${product.code}`">أو أكثر</label></span></span><small class="sheet-estimate">التقديري: {{ fillDays(product) }}</small></td></tr></tbody>
        </table></div>
      </div>

      <div class="panel">
        <div class="panel-title"><h2>ثالثًا: أسفلت بنغازي</h2></div>
        <div class="sheet-fields"><label>الخام المقطوف الداخل للوحدة (طن)<SheetInput v-model="cell('benghazi.feed').quantity" name="benghazi.feed" label="الخام المقطوف لبنغازي" :disabled="!mayWrite" /></label><label>مخزون الخام المقطوف (طن)<SheetInput v-model="cell('benghazi.topped_stock').quantity" name="benghazi.topped_stock" label="مخزون الخام المقطوف في بنغازي" :disabled="!mayWrite" /></label></div>
        <div class="table-scroll"><table>
          <thead><tr><th scope="col">المنتج</th><th scope="col">الإنتاج اليومي</th><th scope="col">إجمالي المخزون</th><th scope="col">جاهز للتصدير</th><th scope="col">الفراغ بالأيام</th></tr></thead>
          <tbody><tr v-for="[title, output, stock, ready, ullage] in benghazi" :key="output"><th scope="row">{{ title }}</th>
            <td v-for="[metric, head] in [[output, 'الإنتاج'], [stock, 'المخزون'], [ready, 'الجاهز للتصدير']]" :key="metric"><SheetInput v-model="cell(`benghazi.${metric}`).quantity" :name="`benghazi.${metric}`" :label="`${head} ${title} بنغازي`" :disabled="!mayWrite" /></td>
            <td><SheetInput v-model="cell(`ullage.${ullage}`).quantity" :name="`ullage.${ullage}`" :label="`الفراغ بالأيام ${title} بنغازي`" :disabled="!mayWrite" /></td></tr></tbody>
        </table></div>
      </div>

      <div class="panel">
        <div class="panel-title"><h2>رابعًا: الوقود المستهلك داخليًا</h2></div>
        <dl class="detail-grid"><div v-for="item in report.fuel" :key="item.code"><dt>{{ names[item.code] }} (طن)</dt><dd>{{ measured(item.quantity, item.fuel_status) }}</dd></div></dl>
      </div>

      <div class="panel">
        <div class="panel-title"><h2>حركة الميناء والضخ الخارجي</h2></div>
        <div v-if="report.port.length" class="table-scroll"><table>
          <thead><tr><th scope="col">وسيلة التحويل أو الجهة</th><th scope="col">الرقم</th><th scope="col">العملية</th><th scope="col">نوع الشحنة</th><th scope="col">المعلن (طن)</th><th scope="col">المنفذ المعتمد (طن)</th><th scope="col">الحالة</th></tr></thead>
          <tbody><tr v-for="row in report.port" :key="row.id"><th scope="row">{{ row.carrier }}</th><td>{{ display(row.number) }}</td><td>{{ display(row.purpose) }}</td><td>{{ display(row.cargo) }}</td><td>{{ amount(row.planned_quantity) }}</td><td>{{ amount(row.quantity) }}</td><td>{{ display(row.port_status) }}<bdi v-if="row.business_date" class="sheet-date" dir="ltr">{{ row.business_date }}</bdi></td></tr></tbody>
        </table></div>
        <p v-else class="empty-state">لا توجد سفن أو شحنات معتمدة لهذا اليوم.</p>
        <div class="sheet-fields">
          <label>حالة الجو<select v-model="form.weather_code" name="weather_code" :disabled="!mayWrite"><option value="">غير مسجلة</option><option value="good">جيدة</option><option value="moderate">متوسطة</option><option value="bad">رديئة</option></select></label>
          <label>حالة الميناء<select v-model="form.port_code" name="port_code" :disabled="!mayWrite"><option value="">غير مسجلة</option><option value="open">مفتوح</option><option value="closed">مغلق</option></select></label>
        </div>
      </div>

      <div class="panel">
        <div class="panel-title"><h2>عبوات الزيوت والملاحظات</h2></div>
        <div class="sheet-fields">
          <label v-for="[code, title] in cans" :key="code">{{ title }}<SheetInput v-model="cell(`cans.${code}`).quantity" :name="`cans.${code}`" :label="title" :disabled="!mayWrite" /></label>
          <label class="wide">ملاحظات التقرير<textarea v-model="form.remarks" name="remarks" rows="3" maxlength="5000" :disabled="!mayWrite" /></label>
          <label class="wide">مرجع المصدر<input v-model="form.source_reference" name="source_reference" maxlength="500" required :disabled="!mayWrite" placeholder="مثال: التقرير اليومي الورقي بتاريخ اليوم" /></label>
        </div>
      </div>
      <div class="sheet-actions">
        <span class="muted"><template v-if="report.sheet">آخر حفظ: {{ report.sheet.updated_by_name }}، {{ localTime(report.sheet.updated_at) }}</template><template v-else>لم تُحفظ بيانات هذا اليوم بعد.</template><strong v-if="dirty"> توجد تعديلات لم تُحفظ.</strong></span>
        <button v-if="mayWrite" class="button primary" :disabled="busy || loading">{{ busy ? 'جارٍ الحفظ…' : 'حفظ بيانات اليوم' }}</button>
      </div>
    </form>
    <DailyApproval v-if="report?.approval" :api="api" :facility="report.facility_id" :date="report.date" :approval="report.approval" :dirty="dirty" @changed="changed" @version="openVersion" />
    <DailyDispatch v-if="report?.approval && (report.approval.may_dispatch || report.approval.dispatches.length)" :key="`${report.facility_id}|${report.date}`" :api="api" :approval="report.approval" @changed="changed" />
  </section>
</template>
