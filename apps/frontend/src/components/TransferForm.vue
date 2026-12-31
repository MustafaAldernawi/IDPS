<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, rowsOf, type Api, type Row } from '../lib/api'

const props = defineProps<{ api: Api; user: Row; roles: Row[]; assignments: Row[]; facilities: Row[]; units: Row[] }>()
const emit = defineEmits<{ done: []; cancel: [] }>()

const current = props.assignments.filter(item => item.user_id === props.user.id)
const scopes = new Set(current.map(item => `${item.facility_id ?? ''}|${item.unit_id ?? ''}`))
const departments = ref<Row[]>([]), departmentId = ref(String(props.user.department_id ?? '')), roleIds = ref([...new Set(current.map(item => String(item.role_id)))])
const facilityId = ref(scopes.size === 1 ? String(current[0]?.facility_id ?? '') : ''), unitId = ref(scopes.size === 1 ? String(current[0]?.unit_id ?? '') : '')
const reason = ref(''), error = ref(''), busy = ref(false), panel = ref<HTMLElement | null>(null)

const available = computed(() => props.roles.filter(role => role.active !== false && role.active !== 0))
const currentIds = new Set(current.map(item => String(item.role_id)))
const names = (ids: string[]) => ids.map(id => props.roles.find(role => role.id === id)?.name_ar ?? id).join('، ')
const chosen = computed(() => roleIds.value.filter(id => available.value.some(role => role.id === id)))
const added = computed(() => chosen.value.filter(id => !currentIds.has(id)))
const removed = computed(() => [...currentIds].filter(id => !chosen.value.includes(id)))

onMounted(async () => {
  panel.value?.focus()
  try {
    departments.value = rowsOf(await props.api('/departments'))
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'تعذر تحميل الأقسام'
  }
})

async function save() {
  busy.value = true; error.value = ''
  try {
    await props.api(`/users/${props.user.id}/transfer`, { method: 'POST', body: { department_id: departmentId.value || null, role_ids: chosen.value, facility_id: facilityId.value || null, unit_id: unitId.value || null, reason: reason.value.trim() } })
    emit('done')
  } catch (e) {
    error.value = e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : 'تعذر نقل المستخدم'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section ref="panel" class="panel" tabindex="-1" aria-labelledby="transfer-title">
    <div class="panel-title"><h2 id="transfer-title">نقل المستخدم: {{ user.name }}</h2><button type="button" class="text-button" @click="emit('cancel')">إغلاق</button></div>
    <form class="record-form" @submit.prevent="save">
      <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
      <p v-if="scopes.size > 1" class="notice warning">لهذا المستخدم أدوار بنطاقات مختلفة. الحفظ هنا يستبدلها كلها بالنطاق الذي تختاره.</p>
      <div class="form-grid">
        <label>القسم
          <select v-model="departmentId">
            <option value="">بدون قسم</option>
            <option v-for="item in departments.filter(row => row.active || row.id === departmentId)" :key="String(item.id)" :value="String(item.id)" :disabled="!item.active">{{ item.name_ar }}{{ item.active ? '' : ' (معطّل)' }}</option>
          </select>
        </label>
        <label>نطاق المرفق
          <select v-model="facilityId" @change="unitId = ''">
            <option value="">كل المرافق — نطاق عام</option>
            <option v-for="item in facilities" :key="String(item.id)" :value="String(item.id)">{{ item.name_ar ?? item.code }}</option>
          </select>
        </label>
        <label>نطاق الوحدة
          <select v-model="unitId" :disabled="!facilityId">
            <option value="">كل وحدات النطاق المختار</option>
            <option v-for="item in units.filter(row => row.facility_id === facilityId)" :key="String(item.id)" :value="String(item.id)">{{ item.name_ar ?? item.code }}</option>
          </select>
        </label>
        <fieldset class="role-choices wide">
          <legend>الأدوار بعد النقل</legend>
          <label v-for="role in available" :key="String(role.id)" class="checkbox-label"><input v-model="roleIds" type="checkbox" :value="String(role.id)" /><span>{{ role.name_ar }}</span></label>
        </fieldset>
        <div class="wide" aria-live="polite">
          <p v-if="added.length">ستُضاف: {{ names(added) }}</p>
          <p v-if="removed.length" class="danger-text">ستُسحب: {{ names(removed) }}</p>
          <p v-if="!chosen.length" class="danger-text">لن تبقى للمستخدم أي صلاحية.</p>
        </div>
        <label class="wide">سبب النقل<textarea v-model="reason" required minlength="10" maxlength="2000" rows="2" /><small>عشرة أحرف على الأقل، ويُحفظ في سجل التدقيق.</small></label>
      </div>
      <div class="form-footer"><button type="button" class="button secondary" @click="emit('cancel')">إلغاء</button><button class="button primary" :disabled="busy || reason.trim().length < 10">{{ busy ? 'جارٍ النقل…' : 'نقل المستخدم' }}</button></div>
    </form>
  </section>
</template>

<style scoped>
.role-choices { border: 1px solid var(--line); border-radius: 8px; padding: 12px 16px; margin: 0; min-width: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0 16px; }
.role-choices legend { font-weight: 700; font-size: 13px; padding: 0 6px; }
.checkbox-label { min-height: 40px; font-weight: 400; }
</style>
