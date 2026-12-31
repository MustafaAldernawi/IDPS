<script setup lang="ts">
import { computed, onMounted, provide, ref } from 'vue'
import { ApiError, createApi, type User } from './lib/api'
import { resources } from './lib/resources'
import AnalyticsView from './components/AnalyticsView.vue'
import ResourceView from './components/ResourceView.vue'
import ImportsView from './components/ImportsView.vue'
import ReportTranscriptions from './components/ReportTranscriptions.vue'
import TrainingStudio from './components/TrainingStudio.vue'
import AdminView from './components/AdminView.vue'
import ReportsView from './components/ReportsView.vue'
import DefinitionsView from './components/DefinitionsView.vue'
import ReferencesView from './components/ReferencesView.vue'
import DailyReport from './components/DailyReport.vue'
import DailyReadiness from './components/DailyReadiness.vue'
import MonitoringView from './components/MonitoringView.vue'
import AlertsView from './components/AlertsView.vue'
import ChemicalVarianceView from './components/ChemicalVarianceView.vue'
import TankBalances from './components/TankBalances.vue'
import BerthOccupancy from './components/BerthOccupancy.vue'
import PendingWork from './components/PendingWork.vue'
import UnitPerformance from './components/UnitPerformance.vue'
import VesselCalls from './components/VesselCalls.vue'
import MovementSummary from './components/MovementSummary.vue'
import { localTime } from './lib/presentation'
import PasswordForm from './components/PasswordForm.vue'
import './style.css'

const user = ref<User | null>(null), checking = ref(true), changingPassword = ref(false), email = ref(''), password = ref(''), error = ref(''), busy = ref(false), active = ref('overview'), menuOpen = ref(false)
const api = createApi(() => user.value?.id, () => { signedOut(); error.value = 'انتهت الجلسة. سجل الدخول مجددًا.' })
const navigation = [
  { key: 'overview', title: 'نظرة عامة', subtitle: 'مؤشرات موثقة وقراءة موحدة للأداء', group: 'الرئيسية', icon: '▦' },
  { key: 'pending', title: 'بانتظار اعتمادك', subtitle: 'السجلات المحالة إليك وسجلاتك المرفوضة', group: 'الرئيسية', icon: '✓' },
  { key: 'daily-report', title: 'التقرير اليومي', subtitle: 'بيانات اليوم وحساباتها بترتيب التقرير الورقي', group: 'الرئيسية', icon: '▤' },
  { key: 'tank-balances', title: 'أرصدة الخزانات', subtitle: 'محسوبة من آخر قياس والحركات المعتمدة بعده', group: 'الخزانات والحركة', icon: '◫' },
  { key: 'movement-summary', title: 'ملخص الحركة والتوزيع', subtitle: 'الشحن والجاهز للشحن وتوزيع الخام وإنتاج المرافق', group: 'الخزانات والحركة', icon: '▦' },
  ...resources,
  { key: 'unit-performance', title: 'مؤشرات التشغيل', subtitle: 'معامل الخدمة والإنتاجية ومنتجات كل وحدة', group: 'العمليات والتخطيط', icon: '⌁' },
  { key: 'vessels', title: 'رحلات السفن', subtitle: 'مواعيد السفن وحالة الشحن والتفريغ', group: 'التوزيع والعمليات البحرية', icon: '⚓' },
  { key: 'berths', title: 'إشغال المراسي', subtitle: 'نسبة إشغال كل مرسى وأسباب عدم الشغل', group: 'التوزيع والعمليات البحرية', icon: '▤' },
  { key: 'engineering', title: 'المؤشرات والتحليل', subtitle: 'الفعلي والمستهدف والطاقة والفواقد ضمن نطاق معتمد', group: 'هندسة العمليات', icon: '⌁' },
  { key: 'imports', title: 'تكامل البيانات', subtitle: 'مصادر محفوظة وفحوص جودة واعتماد قابل للتتبع', group: 'البيانات والحوكمة', icon: '↥' },
  { key: 'transcriptions', title: 'نسخ التقارير الممسوحة', subtitle: 'نسخ بشري من صفحات موثقة ومراجعة مستقلة', group: 'البيانات والحوكمة', icon: '▤' },
  { key: 'ai', title: 'استوديو التدريب والتوقع', subtitle: 'من نسخة البيانات إلى نموذج مرشح وقرار موثق', group: 'الذكاء الاصطناعي', icon: '✧' },
  { key: 'reports', title: 'التقارير والتصدير', subtitle: 'تقارير شهرية مرتبطة بالمصدر والفترة وحالة الاعتماد', group: 'البيانات والحوكمة', icon: '▧' },
  { key: 'admin', title: 'المستخدمون والمرجعيات', subtitle: 'الحسابات والأقسام والأدوار ونطاق المرافق والوحدات', group: 'البيانات والحوكمة', icon: '⚙' },
  { key: 'definitions', title: 'تعريف المؤشرات', subtitle: 'نطاقات ومعاملات موثقة بإصدارات واعتماد مستقل', group: 'هندسة العمليات', icon: '∑' },
  { key: 'references', title: 'الورديات والحالة والجودة', subtitle: 'تقويم العمل وحالة الوحدات ومواصفات الجودة المعتمدة', group: 'العمليات والتخطيط', icon: '◷' },
  { key: 'daily-readiness', title: 'جاهزية البيانات اليومية', subtitle: 'تغطية القياسات الفعلية وحالات النقص', group: 'البيانات والحوكمة', icon: '▤' },
  { key: 'model-monitoring', title: 'مراقبة النماذج', subtitle: 'التقييمات وسياسات إعادة التدريب المقيدة', group: 'الذكاء الاصطناعي', icon: '◉' },
  { key: 'alerts', title: 'التنبيهات', subtitle: 'متابعة الأحداث المسجلة وإقرار مراجعتها', group: 'العمليات والتخطيط', icon: '◈' },
  { key: 'chemical-variance', title: 'استهلاك المواد الكيميائية', subtitle: 'مقارنة الاستهلاك الفعلي بالمستهدف المعتمد', group: 'هندسة العمليات', icon: '∑' },
]
const groups = ['الرئيسية', 'الخزانات والحركة', 'التوزيع والعمليات البحرية', 'العمليات والتخطيط', 'هندسة العمليات', 'البيانات والحوكمة', 'الذكاء الاصطناعي']
provide('permissions', computed(() => user.value?.permissions ?? []))
const permissionMap: Record<string, string[]> = { overview: ['engineering.read'], engineering: ['engineering.read'], production: ['production.write', 'production.read', 'engineering.read'], feed: ['production.write', 'production.read', 'engineering.read'], energy: ['production.write', 'engineering.read'], losses: ['production.write', 'engineering.read'], chemicals: ['production.write', 'engineering.read'], planning: ['planning.write', 'planning.read', 'engineering.read'], events: ['events.write', 'events.read', 'events.approve', 'engineering.read'], quality: ['quality.write', 'quality.read', 'engineering.read'], blending: ['quality.write', 'quality.read', 'engineering.read'], monthly: ['production.read'], audit: ['audit.read'], imports: ['imports.read', 'imports.write', 'imports.approve'], ai: ['ai.read', 'dataset.read', 'ai.train'], reports: ['reports.export'], admin: ['users.manage', 'catalogs.manage'] }
permissionMap.definitions = ['engineering.read', 'production.approve', 'planning.approve']
permissionMap.transcriptions = ['imports.read']
permissionMap.annotations = ['engineering.read', 'production.approve']
permissionMap.references = ['catalogs.read', 'quality.read', 'production.read', 'engineering.read']
permissionMap['daily-report'] = ['planning.read', 'daily_supervisor.approve', 'daily_coordinator.approve', 'daily_manager.approve']
permissionMap['daily-readiness'] = ['engineering.read']
permissionMap['model-monitoring'] = ['ai.read']
for (const key of ['receipts', 'transfers', 'tank-measurements', 'product-receipts']) permissionMap[key] = ['movement.read', 'movement.write', 'movement.approve']
permissionMap['tank-balances'] = ['movement.read']
permissionMap['movement-summary'] = ['movement.read', 'distribution.read', 'production.read']
permissionMap.releases = ['quality.read', 'quality.write', 'quality.approve', 'distribution.read', 'distribution.write']
permissionMap.shipments = ['distribution.read', 'distribution.write', 'distribution.approve']
permissionMap.allocations = permissionMap.shipments
permissionMap['crude-shipments'] = permissionMap.shipments
permissionMap.vessels = permissionMap.berths = ['marine.read', 'marine.write']
permissionMap.utilities = ['production.write', 'production.approve', 'engineering.read']
permissionMap['unit-performance'] = ['engineering.read']
permissionMap['unit-operations'] = ['production.write', 'production.approve', 'engineering.read']
permissionMap['unit-feed-targets'] = ['planning.write', 'planning.approve', 'engineering.read']
permissionMap.tanks = ['movement.read', 'catalogs.manage']
permissionMap.alerts = ['events.read','events.write','engineering.read']
permissionMap['chemical-variance'] = ['engineering.read', 'planning.read', 'planning.write']
const visibleNavigation = computed(() => navigation.filter(item => item.key === 'pending' ? user.value?.permissions.some(permission => /\.(approve|write)$|^\*$/.test(permission)) : user.value?.permissions.includes('*') || permissionMap[item.key]?.some(permission => user.value?.permissions.includes(permission))))
const current = computed(() => navigation.find(item => item.key === active.value) ?? navigation[0]!)
/** Reviews outside the shared record screens, by the page that holds them. */
const reviewPages: Record<string, string> = { 'unit-status-intervals': 'references', 'quality-specifications': 'references', 'daily-reports': 'daily-report', imports: 'imports', transcriptions: 'transcriptions', annotations: 'annotations', definitions: 'definitions', 'chemical-targets': 'chemical-variance' }
const reviewTitles: Record<string, string> = { 'unit-status-intervals': 'حالات الوحدات', 'quality-specifications': 'مواصفات الجودة', 'chemical-targets': 'مستهدفات المواد الكيميائية' }
const pageOf = (name: string) => reviewPages[name] ?? resources.find(item => item.endpoint === `/${name}`)?.key ?? 'pending'
const titleOf = (name: string) => reviewTitles[name] ?? navigation.find(item => item.key === pageOf(name))?.title ?? name
const pendingTotal = ref(0), openStatus = ref('')
function openWork(name: string, status: string) { navigate(pageOf(name)); openStatus.value = name in reviewPages || name === 'events' ? '' : status }
async function countPending() {
  if (!visibleNavigation.value.some(item => item.key === 'pending')) return
  try { pendingTotal.value = (await api<{ data?: { total?: number } }>('/pending-work')).data?.total ?? 0 } catch { /* The page itself reports the error. */ }
}
const resource = computed(() => resources.find(item => item.key === active.value))
function openPage(key?: unknown) {
  openStatus.value = ''
  active.value = (visibleNavigation.value.find(item => item.key === key) ?? visibleNavigation.value[0])?.key ?? 'overview'
  history.replaceState({ page: active.value }, '')
}
function signedOut() { user.value = null; pendingTotal.value = 0; changingPassword.value = false; error.value = ''; history.replaceState(null, '') }
onMounted(async () => {
  try {
    user.value = (await api<{ user?: User }>('/auth/me')).user ?? null
    if (user.value) { openPage(history.state?.page); void countPending() }
  } catch (e) { if (!(e instanceof ApiError && e.status === 401)) error.value = e instanceof ApiError ? e.message : 'تعذر التحقق من الجلسة.' }
  finally { checking.value = false }
})
async function login() {
  busy.value = true; error.value = ''
  try {
    const result = await api<{ user: User }>('/auth/login', { method: 'POST', body: { email: email.value, password: password.value } })
    user.value = result.user; password.value = ''; openPage(); void countPending()
  } catch (e) { error.value = e instanceof ApiError ? e.message : 'تعذر تسجيل الدخول.' }
  finally { busy.value = false }
}
/** Set only by the separate demo runtime, so invented figures are never mistaken for real ones. */
const demo = import.meta.env.VITE_IDPS_DEMO === '1'
const logoutError = ref('')
async function logout() {
  logoutError.value = ''
  try { await api('/auth/logout', { method: 'POST' }); signedOut() }
  catch (e) { if (user.value) logoutError.value = e instanceof ApiError ? e.message : 'تعذر تسجيل الخروج.' }
}
async function refreshAccess() {
  try {
    const result = await api<{ user?: User }>('/auth/me')
    if (!result.user || !user.value) return
    user.value = result.user
    void countPending()
    if (!visibleNavigation.value.some(item => item.key === active.value)) openPage()
  } catch { /* Every page request is still authorized by the server and reports its own error. */ }
}
function navigate(key: string) { openPage(key); changingPassword.value = false; menuOpen.value = false; void refreshAccess() }
</script>

<template>
  <div v-if="checking" class="empty-state" role="status" dir="rtl"><span class="spinner" /> جارٍ التحقق من الجلسة…</div>
  <div v-else-if="!user" class="login-layout" dir="rtl">
    <section class="login-story"><div class="brand brand-light"><img :src="'/zawiya-refinery-logo.png'" alt="شعار مصفاة الزاوية" /><div><strong>مصفاة الزاوية</strong><span>AZZAWIYA OIL REFINING COMPANY</span></div></div><div class="story-copy"><span class="eyebrow">INTEGRATED DATA & PRODUCTION SYSTEM</span><h1>بيانات موثّقة.<br />رؤية أوضح للإنتاج.</h1><p>مساحة عمل موحدة للإنتاج والتخطيط وهندسة العمليات، تربط مصدر القياس بمؤشرات الأداء والتوقع.</p><div class="story-divider" /><div class="story-points"><span>تكامل البيانات</span><span>تحليل الأداء</span><span>توقع مسؤول</span></div></div><p class="story-footer">IDPS · نظام دعم قرار الإنتاج</p></section>
    <main class="login-main"><div class="login-card"><span class="product-name">IDPS<span class="product-dot" /></span><span class="eyebrow">بوابة منظومة الإنتاج</span><h2>مرحبًا بعودتك</h2><p class="muted">سجّل الدخول إلى مساحة العمل الخاصة بك.</p><p v-if="demo" class="notice warning">نسخة تجربة: كل الأرقام هنا تجريبية وليست بيانات المصفاة.</p><p v-if="error" role="alert" class="notice danger">{{ error }}</p><form @submit.prevent="login"><label>البريد الإلكتروني<input v-model="email" type="email" autocomplete="username" dir="ltr" placeholder="name@company.ly" required /></label><label>كلمة المرور<input v-model="password" type="password" autocomplete="current-password" dir="ltr" required /></label><button class="button primary login-button" :disabled="busy">{{ busy ? 'جارٍ تسجيل الدخول…' : 'تسجيل الدخول' }} <span aria-hidden="true">←</span></button></form><div class="login-note"><span aria-hidden="true">◈</span><p>الوصول حسب الصلاحية، والإجراءات قابلة للتتبع والمراجعة.</p></div></div><p class="login-footer">تصميم منظومة ذكية لتكامل البيانات وتحليل الإنتاج النفطي وحساب مؤشرات الأداء</p></main>
  </div>
  <main v-else-if="user.must_change_password" class="main-content" dir="rtl">
    <p class="notice warning">أُصدرت لحسابك كلمة مرور مؤقتة{{ user.password_reset?.issued_by ? ` بواسطة ${user.password_reset.issued_by}` : '' }}{{ user.password_reset ? ` في ${localTime(user.password_reset.issued_at)}` : '' }}. اختر كلمة جديدة لا يعرفها غيرك قبل المتابعة. إن لم تطلبها، فأبلغ إدارتك.</p>
    <PasswordForm :api="api" forced @changed="refreshAccess" />
    <button class="text-button" @click="logout">خروج</button>
  </main>
  <div v-else class="app-layout" dir="rtl">
    <a class="skip-link" href="#main-content">انتقل إلى المحتوى</a>
    <aside class="sidebar" :class="{ open: menuOpen }"><div class="brand"><img :src="'/zawiya-refinery-logo.png'" alt="شعار مصفاة الزاوية" /><div><strong>مصفاة الزاوية</strong><span>منظومة البيانات والإنتاج</span></div></div><div class="workspace-label"><span class="workspace-dot" /> مساحة العمل <strong>IDPS</strong></div><nav aria-label="القائمة الرئيسية"><div v-for="group in groups.filter(name => visibleNavigation.some(item => item.group === name))" :key="group" class="nav-group"><div class="nav-group-label">{{ group }}</div><button v-for="item in visibleNavigation.filter(item => item.group === group)" :key="item.key" :class="{ active: active === item.key }" :aria-current="active === item.key ? 'page' : undefined" @click="navigate(item.key)"><span class="nav-icon" aria-hidden="true">{{ item.icon }}</span>{{ item.title }}<span v-if="item.key === 'pending' && pendingTotal" class="badge nav-count" :aria-label="`${pendingTotal} سجل بانتظارك`">{{ pendingTotal }}</span><span v-else-if="active === item.key" class="nav-active-dot" /></button></div></nav><div class="sidebar-footer"><span>منظومة دعم قرار</span><strong>إصدار التطوير المحلي</strong></div></aside>
    <div v-if="menuOpen" class="menu-backdrop" @click="menuOpen = false" />
    <div class="workspace"><header class="topbar"><div class="breadcrumb"><button class="menu-button" aria-label="فتح القائمة" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen">☰</button><span>مساحة العمل</span><span class="separator">/</span><strong>{{ current.title }}</strong></div><div class="user-area"><span class="local-chip" :class="{ demo }"><i /> {{ demo ? 'بيانات تجريبية' : 'محلي' }}</span><div class="user-avatar">{{ user.name?.slice(0, 1) ?? 'م' }}</div><div class="user-name"><strong>{{ user.name }}</strong><span>{{ (user.role_names ?? user.roles)?.join(' · ') || 'مستخدم المنظومة' }}</span></div><button class="text-button" @click="changingPassword = !changingPassword">كلمة المرور</button><button class="text-button logout-button" @click="logout">خروج</button></div></header>
      <main id="main-content" class="main-content"><p v-if="logoutError" role="alert" class="notice danger">لم يكتمل تسجيل الخروج: {{ logoutError }}</p><PasswordForm v-if="changingPassword" :api="api" @close="changingPassword = false" /><div class="page-heading"><div><span class="eyebrow">{{ current.group }}</span><h1>{{ current.title }}</h1><p>{{ current.subtitle }}</p></div><span class="page-version">V1 <span>منظومة الإنتاج</span></span></div>
        <AnalyticsView v-if="active === 'overview'" key="overview" :api="api" overview />
        <AnalyticsView v-else-if="active === 'engineering'" key="engineering" :api="api" />
        <ImportsView v-else-if="active === 'imports'" :api="api" />
        <ReportTranscriptions v-else-if="active === 'transcriptions'" :api="api" :user-id="user.id" />
        <TrainingStudio v-else-if="active === 'ai'" :api="api" />
        <AdminView v-else-if="active === 'admin'" :api="api" :current-user-id="user.id" />
        <ReportsView v-else-if="active === 'reports'" :api="api" />
        <DefinitionsView v-else-if="active === 'definitions'" :api="api" />
        <ReferencesView v-else-if="active === 'references'" :api="api" />
        <DailyReport v-else-if="active === 'daily-report'" :api="api" />
        <DailyReadiness v-else-if="active === 'daily-readiness'" :api="api" />
        <MonitoringView v-else-if="active === 'model-monitoring'" :api="api" />
        <AlertsView v-else-if="active === 'alerts'" :api="api" />
        <ChemicalVarianceView v-else-if="active === 'chemical-variance'" :api="api" />
        <TankBalances v-else-if="active === 'tank-balances'" :api="api" />
        <PendingWork v-else-if="active === 'pending'" :api="api" :title-of="titleOf" @open="openWork" @loaded="pendingTotal = $event" />
        <UnitPerformance v-else-if="active === 'unit-performance'" :api="api" />
        <MovementSummary v-else-if="active === 'movement-summary'" :api="api" />
        <BerthOccupancy v-else-if="active === 'berths'" :api="api" />
        <VesselCalls v-else-if="active === 'vessels'" :api="api" />
        <ResourceView v-else-if="resource" :resource="resource" :initial-status="openStatus" :api="api" />
      </main><footer class="workspace-footer"><span>IDPS — Integrated Data and Production System</span><span>مصفاة الزاوية · Africa/Tripoli</span></footer>
    </div>
  </div>
</template>


