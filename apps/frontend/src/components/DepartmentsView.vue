<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { ApiError, rowsOf, type Api } from '../lib/api'
import { display } from '../lib/presentation'
import StatusBadge from './StatusBadge.vue'

interface Department { id: string; name_ar: string; parent_id: string | null; active: boolean | number; version: number; users_count: number; roles_count: number }

const props = defineProps<{ api: Api }>()
const rows = ref<Department[]>([]), editing = ref<Department | null>(null), formOpen = ref(false)
const name = ref(''), parentId = ref(''), active = ref(true), reason = ref('')
const error = ref(''), success = ref(''), busy = ref(false), loading = ref(true), panel = ref<HTMLElement | null>(null)

const tree = computed(() => {
  const result: { row: Department; depth: number }[] = []
  const visit = (parent: string | null, depth: number) => {
    for (const row of rows.value.filter(item => item.parent_id === parent)) {
      result.push({ row, depth })
      visit(row.id, depth + 1)
    }
  }
  visit(null, 0)
  return result
})
const parents = computed(() => {
  const excluded = new Set(editing.value ? [editing.value.id] : [])
  for (const { row } of tree.value) if (row.parent_id && excluded.has(row.parent_id)) excluded.add(row.id)
  return tree.value.filter(({ row }) => !excluded.has(row.id) && (row.active || row.id === parentId.value))
})

async function load() {
  try {
    rows.value = rowsOf(await props.api('/departments')) as unknown as Department[]
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'تعذر تحميل الأقسام'
  } finally {
    loading.value = false
  }
}
onMounted(load)

async function open(row: Department | null) {
  editing.value = row; name.value = row?.name_ar ?? ''; parentId.value = row?.parent_id ?? ''; active.value = Boolean(row?.active ?? true)
  reason.value = ''; error.value = ''; success.value = ''; formOpen.value = true
  await nextTick()
  panel.value?.focus()
}

async function save() {
  busy.value = true; error.value = ''; success.value = ''
  try {
    const body = { name_ar: name.value.trim(), parent_id: parentId.value || null, reason: reason.value.trim() }
    if (editing.value) await props.api(`/departments/${editing.value.id}`, { method: 'PUT', body: { ...body, active: active.value, version: editing.value.version } })
    else await props.api('/departments', { method: 'POST', body })
    formOpen.value = false
    await load()
    success.value = 'حُفظ القسم.'
  } catch (e) {
    error.value = e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : 'تعذر حفظ القسم'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div>
    <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
    <p v-if="success" class="notice positive" role="status">{{ success }}</p>
    <section v-if="formOpen" ref="panel" class="panel" tabindex="-1" aria-labelledby="department-form-title">
      <div class="panel-title"><h2 id="department-form-title">{{ editing ? `تعديل القسم: ${editing.name_ar}` : 'قسم جديد' }}</h2><button type="button" class="text-button" @click="formOpen = false">إغلاق</button></div>
      <form class="record-form" @submit.prevent="save">
        <div class="form-grid">
          <label>اسم القسم<input v-model="name" required maxlength="255" /></label>
          <label>يتبع إلى
            <select v-model="parentId">
              <option value="">قسم رئيسي</option>
              <option v-for="{ row, depth } in parents" :key="row.id" :value="row.id">{{ '— '.repeat(depth) }}{{ row.name_ar }}</option>
            </select>
          </label>
          <label v-if="editing" class="checkbox-label wide"><input v-model="active" type="checkbox" /><span>القسم مفعّل</span></label>
          <p v-if="editing?.active && !active" class="notice warning wide">يبقى {{ display(editing.users_count) }} مستخدم و{{ display(editing.roles_count) }} دور على هذا القسم، ولا تتغير صلاحياتهم. لن يمكن اختيار القسم لغيرهم.</p>
          <label class="wide">سبب الحفظ<textarea v-model="reason" required minlength="10" maxlength="2000" rows="2" /><small>عشرة أحرف على الأقل، ويُحفظ في سجل التدقيق.</small></label>
        </div>
        <div class="form-footer"><button type="button" class="button secondary" @click="formOpen = false">إلغاء</button><button class="button primary" :disabled="busy || reason.trim().length < 10">{{ busy ? 'جارٍ الحفظ…' : 'حفظ القسم' }}</button></div>
      </form>
    </section>
    <section class="panel">
      <div class="panel-title"><h2>الأقسام</h2><button type="button" class="button primary" :disabled="loading" @click="open(null)">قسم جديد</button></div>
      <div v-if="loading" class="empty-state" role="status"><span class="spinner" />جارٍ التحميل…</div>
      <div v-else-if="!rows.length" class="empty-state">لا توجد أقسام بعد. أضف أقسام المصفاة بأسمائها الفعلية.</div>
      <div v-else class="table-scroll">
        <table>
          <thead><tr><th>القسم</th><th>المستخدمون</th><th>الأدوار</th><th>الحالة</th><th>الإجراء</th></tr></thead>
          <tbody>
            <tr v-for="{ row, depth } in tree" :key="row.id">
              <td :style="{ paddingInlineStart: `${18 + depth * 24}px` }">{{ row.name_ar }}</td><td>{{ display(row.users_count) }}</td><td>{{ display(row.roles_count) }}</td><td><StatusBadge :value="row.active ? 'active' : 'inactive'" /></td>
              <td><button type="button" class="text-button" :disabled="busy" :aria-label="`تعديل ${row.name_ar}`" @click="open(row)">تعديل</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="form-note">القسم للتنظيم فقط. الصلاحيات تأتي من الدور.</p>
    </section>
  </div>
</template>
