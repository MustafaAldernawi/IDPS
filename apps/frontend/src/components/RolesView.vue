<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { ApiError, rowsOf, type Api } from '../lib/api'
import { display } from '../lib/presentation'
import StatusBadge from './StatusBadge.vue'

interface Permission { code: string; label: string }
interface Group { title: string; permissions: Permission[] }
interface Definition { name_ar: string; description: string | null; department_id: string | null; active: boolean; permissions: string[] }
interface Role extends Definition { id: string; code: string; version: number; users_count: number; held_by_me: boolean }
interface Department { id: string; name_ar: string; active: boolean | number }
interface Version { version: number; snapshot: Definition; reason: string; actor_name: string | null; created_at: string }

const props = defineProps<{ api: Api }>()
const roles = ref<Role[]>([]), groups = ref<Group[]>([]), departments = ref<Department[]>([]), versions = ref<Version[]>([])
const editing = ref<Role | null>(null), formOpen = ref(false), historyRole = ref<Role | null>(null), restoring = ref<Version | null>(null)
const name = ref(''), description = ref(''), departmentId = ref(''), active = ref(true), selected = ref<string[]>([]), reason = ref('')
const error = ref(''), success = ref(''), busy = ref(false), loading = ref(true), panel = ref<HTMLElement | null>(null)

const labels = computed(() => new Map(groups.value.flatMap(group => group.permissions.map(item => [item.code, item.label] as const))))
const label = (code: string) => labels.value.get(code) ?? code
const target = computed(() => restoring.value?.snapshot ?? { permissions: selected.value, active: active.value })
const base = computed(() => historyRole.value ?? editing.value)
const added = computed(() => target.value.permissions.filter(code => !base.value?.permissions.includes(code)))
const removed = computed(() => (base.value?.permissions ?? []).filter(code => !target.value.permissions.includes(code)))
const conflicts = computed(() => ['production', 'movement', 'distribution', 'planning', 'events', 'quality', 'imports'].filter(area => target.value.permissions.includes(`${area}.write`) && target.value.permissions.includes(`${area}.approve`)))
const locked = computed(() => Boolean(editing.value?.held_by_me))
const departmentName = (id: string | null) => departments.value.find(item => item.id === id)?.name_ar ?? '—'
const message = (e: unknown, fallback: string) => e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : fallback

async function load() {
  try {
    const [roleResult, groupResult, departmentResult] = await Promise.all([props.api('/roles'), props.api('/permissions'), props.api('/departments')])
    roles.value = rowsOf(roleResult) as unknown as Role[]
    groups.value = rowsOf(groupResult) as unknown as Group[]
    departments.value = rowsOf(departmentResult) as unknown as Department[]
  } catch (e) {
    error.value = message(e, 'تعذر تحميل الأدوار')
  } finally {
    loading.value = false
  }
}
onMounted(load)

function close() {
  formOpen.value = false; editing.value = null; historyRole.value = null; restoring.value = null; reason.value = ''
}

async function show() {
  error.value = ''; success.value = ''
  await nextTick()
  panel.value?.focus()
}

async function open(role: Role | null, copy = false) {
  close()
  editing.value = copy ? null : role
  name.value = role ? (copy ? `نسخة من ${role.name_ar}` : role.name_ar) : ''
  description.value = role?.description ?? ''
  departmentId.value = role?.department_id ?? ''
  active.value = copy || (role?.active ?? true)
  selected.value = [...(role?.permissions ?? [])]
  formOpen.value = true
  await show()
}

async function openHistory(role: Role) {
  close()
  busy.value = true
  try {
    versions.value = rowsOf(await props.api(`/roles/${role.id}/versions`)) as unknown as Version[]
    historyRole.value = role
    await show()
  } catch (e) {
    error.value = message(e, 'تعذر تحميل سجل الدور')
  } finally {
    busy.value = false
  }
}

async function submit(path: string, method: string, body: Record<string, unknown>, done: string) {
  busy.value = true; error.value = ''; success.value = ''
  try {
    await props.api(path, { method, body: { ...body, reason: reason.value.trim() } })
    close()
    await load()
    success.value = done
  } catch (e) {
    error.value = message(e, 'تعذر حفظ الدور')
  } finally {
    busy.value = false
  }
}

function save() {
  const body = { name_ar: name.value.trim(), description: description.value.trim() || null, department_id: departmentId.value || null, permissions: selected.value }
  return editing.value
    ? submit(`/roles/${editing.value.id}`, 'PUT', { ...body, active: active.value, version: editing.value.version }, 'حُفظ الدور وطُبّق على المستخدمين فورًا.')
    : submit('/roles', 'POST', body, 'أُنشئ الدور. يمكنك إسناده الآن من شاشة المستخدمين.')
}

function restore() {
  if (!historyRole.value || !restoring.value) return
  return submit(`/roles/${historyRole.value.id}/restore`, 'POST', { restore_version: restoring.value.version, version: historyRole.value.version }, 'استُرجعت النسخة السابقة وطُبّقت فورًا.')
}
</script>

<template>
  <div>
    <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
    <p v-if="success" class="notice positive" role="status">{{ success }}</p>

    <section v-if="formOpen" ref="panel" class="panel" tabindex="-1" aria-labelledby="role-form-title">
      <div class="panel-title"><h2 id="role-form-title">{{ editing ? `تعديل الدور: ${editing.name_ar}` : 'دور جديد' }}</h2><button type="button" class="text-button" @click="close">إغلاق</button></div>
      <form class="record-form" @submit.prevent="save">
        <p v-if="locked" class="notice warning">هذا الدور مسند إليك. يمكنك تعديل الاسم والوصف والقسم فقط؛ تغيير الصلاحيات يحتاج مديرًا آخر.</p>
        <div class="form-grid">
          <label>اسم الدور<input v-model="name" required maxlength="255" /></label>
          <label>القسم (للتنظيم فقط)
            <select v-model="departmentId">
              <option value="">بدون قسم</option>
              <option v-for="item in departments.filter(row => row.active || row.id === departmentId)" :key="item.id" :value="item.id">{{ item.name_ar }}</option>
            </select>
          </label>
          <label class="wide">الوصف<input v-model="description" maxlength="1000" /></label>
        </div>
        <div class="permission-groups">
          <fieldset v-for="group in groups" :key="group.title" class="permission-group" :disabled="locked">
            <legend>{{ group.title }}</legend>
            <label v-for="item in group.permissions" :key="item.code" class="checkbox-label"><input v-model="selected" type="checkbox" :value="item.code" /><span>{{ item.label }}</span></label>
          </fieldset>
        </div>
        <label v-if="editing" class="checkbox-label"><input v-model="active" type="checkbox" :disabled="locked" /><span>الدور مفعّل</span></label>
        <div class="change-summary" aria-live="polite">
          <p v-if="editing"><strong>المتأثرون: {{ display(editing.users_count) }} مستخدم</strong></p>
          <p v-if="added.length">ستُضاف: {{ added.map(label).join('، ') }}</p>
          <p v-if="removed.length" class="danger-text">ستُسحب: {{ removed.map(label).join('، ') }}</p>
          <p v-if="editing && !added.length && !removed.length">لا تغيير في الصلاحيات.</p>
          <p v-if="editing?.active && !active" class="danger-text">تعطيل الدور يوقف كل صلاحياته عن حامليه.</p>
        </div>
        <p v-if="conflicts.length" class="notice warning">هذا الدور يجمع الإدخال والاعتماد في المجال نفسه. الأفضل فصلهما بين دورين.</p>
        <label>سبب الحفظ<textarea v-model="reason" required minlength="10" maxlength="2000" rows="2" /><small>عشرة أحرف على الأقل، ويُحفظ في سجل الدور.</small></label>
        <div class="form-footer"><button type="button" class="button secondary" @click="close">إلغاء</button><button class="button primary" :disabled="busy || reason.trim().length < 10">{{ busy ? 'جارٍ الحفظ…' : 'حفظ الدور' }}</button></div>
      </form>
    </section>

    <section v-if="historyRole" ref="panel" class="panel" tabindex="-1" aria-labelledby="role-history-title">
      <div class="panel-title"><h2 id="role-history-title">سجل الدور: {{ historyRole.name_ar }}</h2><button type="button" class="text-button" @click="close">إغلاق</button></div>
      <div class="table-scroll">
        <table>
          <thead><tr><th>النسخة</th><th>الاسم</th><th>الصلاحيات</th><th>عدّلها</th><th>التاريخ (UTC)</th><th>السبب</th><th>الإجراء</th></tr></thead>
          <tbody>
            <tr v-for="item in versions" :key="item.version">
              <td>{{ display(item.version) }}</td><td>{{ item.snapshot.name_ar }}</td><td>{{ display(item.snapshot.permissions.length) }}</td><td>{{ item.actor_name ?? 'النظام' }}</td><td><span class="mono">{{ item.created_at.slice(0, 16) }}</span></td><td class="wrap-cell">{{ item.reason }}</td>
              <td><span v-if="item.version === historyRole.version" class="muted">الحالية</span><button v-else type="button" class="text-button" @click="restoring = item; reason = ''">استرجاع</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <form v-if="restoring" class="record-form" @submit.prevent="restore">
        <h3>استرجاع النسخة {{ display(restoring.version) }}</h3>
        <div class="change-summary">
          <p><strong>المتأثرون: {{ display(historyRole.users_count) }} مستخدم</strong></p>
          <p v-if="added.length">ستُضاف: {{ added.map(label).join('، ') }}</p>
          <p v-if="removed.length" class="danger-text">ستُسحب: {{ removed.map(label).join('، ') }}</p>
          <p v-if="!added.length && !removed.length">لا تغيير في الصلاحيات.</p>
          <p v-if="historyRole.active !== restoring.snapshot.active">حالة الدور بعد الاسترجاع: {{ restoring.snapshot.active ? 'مفعّل' : 'معطّل' }}</p>
        </div>
        <label>سبب الاسترجاع<textarea v-model="reason" required minlength="10" maxlength="2000" rows="2" /></label>
        <div class="form-footer"><button type="button" class="button secondary" @click="restoring = null">إلغاء</button><button class="button primary" :disabled="busy || reason.trim().length < 10">استرجاع النسخة</button></div>
      </form>
    </section>

    <section class="panel">
      <div class="panel-title"><h2>الأدوار</h2><button type="button" class="button primary" :disabled="loading" @click="open(null)">دور جديد</button></div>
      <div v-if="loading" class="empty-state" role="status"><span class="spinner" />جارٍ التحميل…</div>
      <div v-else-if="!roles.length" class="empty-state">لا توجد أدوار. أنشئ أول دور.</div>
      <div v-else class="table-scroll">
        <table>
          <thead><tr><th>الدور</th><th>القسم</th><th>الصلاحيات</th><th>المستخدمون</th><th>الحالة</th><th>الإجراء</th></tr></thead>
          <tbody>
            <tr v-for="role in roles" :key="role.id">
              <td>{{ role.name_ar }}</td><td>{{ departmentName(role.department_id) }}</td><td>{{ display(role.permissions.length) }}</td><td>{{ display(role.users_count) }}</td><td><StatusBadge :value="role.active ? 'active' : 'inactive'" /></td>
              <td><button type="button" class="text-button" :disabled="busy" :aria-label="`تعديل ${role.name_ar}`" @click="open(role)">تعديل</button><button type="button" class="text-button" :disabled="busy" :aria-label="`نسخ ${role.name_ar}`" @click="open(role, true)">نسخ</button><button type="button" class="text-button" :disabled="busy" :aria-label="`سجل ${role.name_ar}`" @click="openHistory(role)">السجل</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>

<style scoped>
.permission-groups { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin: 24px 0; }
.permission-group { border: 1px solid var(--line); border-radius: 8px; padding: 12px 16px; margin: 0; min-width: 0; }
.permission-group legend { font-weight: 700; font-size: 13px; padding: 0 6px; }
.checkbox-label { min-height: 40px; font-weight: 400; }
.checkbox-label input { flex-shrink: 0; }
.change-summary { margin: 16px 0; font-size: 13px; }
.change-summary p { margin: 0 0 6px; }
.wrap-cell { white-space: normal; min-width: 180px; }
</style>
