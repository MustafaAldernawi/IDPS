<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ApiError, rowsOf, type Api, type Row } from '../lib/api'
import type { Field } from '../lib/resources'
const props = defineProps<{ fields: Field[]; api: Api; busy: boolean; errors: Record<string, string[]>; initial?: Row; direct?: boolean }>()
const emit = defineEmits<{ save: [value: Row]; cancel: [] }>()
const values = reactive<Record<string, string>>({})
const catalogs = ref<Record<string, Row[]>>({})
const catalogError = ref('')
const shown = (f: Field): boolean => {
  if (!f.when) return true
  const parent = props.fields.find(item => item.key === f.when![0])
  return values[f.when[0]] === f.when[1] && (!parent || shown(parent))
}
const visibleFields = computed(() => props.fields.filter(shown))
/** Blends name the tank each component came from; plan targets have no tank. */
const blending = props.fields.some(f => f.key === 'components')
const componentTanks = computed(() => (catalogs.value.tanks ?? []).filter(row => row.content_kind === 'product'))
/** A used-up approval is not offered, except to the record that already names it. */
const optionsOf = (f: Field) => (f.catalog ? catalogs.value[f.catalog] ?? [] : []).filter(row => (!f.only || String(row[f.only[0]]) === f.only[1]) && (!f.match || !values[f.match] || row[f.match] === values[f.match]) && (row.remaining_quantity == null || Number(row.remaining_quantity) > 0 || String(row.id) === values[f.key]))
const components = reactive([{ product_id: '', quantity: '', unit_code: 't', tank_id: '' }])
const originalTimes: Record<string, { input: string; iso: string }> = {}
if (props.initial) {
  for (const f of props.fields) {
    const value = props.initial[f.key]
    if (f.key === 'notes') continue
    if (f.type === 'datetime-local' && typeof value === 'string') {
      const iso = value.replace(/^(\d{4}-\d{2}-\d{2}) (.+)$/, '$1T$2Z')
      const date = new Date(iso)
      if (Number.isFinite(date.getTime())) {
        const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000).toISOString().slice(0, 16)
        originalTimes[f.key] = { input: local, iso }
        values[f.key] = local
      }
      continue
    }
    if (value !== undefined && value !== null && f.type !== 'json') values[f.key] = String(value)
  }
  const children = props.initial.targets ?? props.initial.components
  if (Array.isArray(children) && children.length) components.splice(0, 1, ...children.map(c => ({ product_id: String(c.product_id), quantity: String(c.quantity), unit_code: String(c.unit_code), tank_id: String(c.tank_id ?? '') })))
}
onMounted(async () => {
  const names = [...new Set(props.fields.flatMap(f => f.catalog ? [f.catalog] : f.type === 'json' ? ['products', ...(blending ? ['tanks'] : [])] : []))]
  await Promise.all(names.map(async name => {
    try { catalogs.value[name] = rowsOf(await props.api(name.startsWith('/') ? name : `/catalogs/${name}`)) }
    catch (e) { catalogError.value = e instanceof ApiError ? e.message : 'تعذر تحميل المرجعيات' }
  }))
})
function submit() {
  const payload: Row = {}
  if (props.initial?.id) payload.replaces_id = props.initial.id
  for (const f of props.fields) {
    const value = visibleFields.value.includes(f) ? values[f.key] : null
    payload[f.key] = f.type === 'json' ? components.map(({ tank_id, ...c }) => blending ? { ...c, tank_id: tank_id || null } : c)
      : value === '' || value === undefined || value === null ? null
        : f.type === 'datetime-local' ? (originalTimes[f.key]?.input === value ? originalTimes[f.key]?.iso : new Date(value).toISOString()) : value
  }
  emit('save', payload)
}
function optionValue(row: Row, field: Field) { return String(field.key.endsWith('_code') ? row.code : row.id ?? row.code) }
</script>
<template>
  <form class="record-form" @submit.prevent="submit">
    <p v-if="catalogError" class="notice warning">{{ catalogError }}. أعد المحاولة قبل الحفظ.</p>
    <div class="form-grid">
      <label v-for="field in visibleFields" :key="field.key" :class="{ wide: field.type === 'textarea' || field.type === 'json' }">
        <span>{{ field.label }} <span v-if="field.required" class="required" aria-label="مطلوب">*</span></span>
        <template v-if="field.type === 'json'">
          <div v-for="(component, index) in components" :key="index" class="component-row">
            <select v-model="component.product_id" aria-label="المنتج أو المكون" required><option value="">اختر المنتج</option><option v-for="product in catalogs.products ?? []" :key="String(product.id)" :value="String(product.id)">{{ product.name_ar ?? product.code }}</option></select>
            <input :value="component.quantity" aria-label="كمية مكون الخلط" placeholder="الكمية" type="number" min="0" step="any" required @input="component.quantity = ($event.target as HTMLInputElement).value" />
            <input v-model="component.unit_code" aria-label="وحدة مكون الخلط" placeholder="الوحدة" required />
            <select v-if="blending" v-model="component.tank_id" aria-label="خزان المكون"><option value="">بدون خزان</option><option v-for="tank in componentTanks" :key="String(tank.id)" :value="String(tank.id)">{{ tank.name_ar }}</option></select>
            <button v-if="components.length > 1" type="button" class="text-button" @click="components.splice(index, 1)">إزالة</button>
          </div>
          <button type="button" class="text-button" @click="components.push({ product_id: '', quantity: '', unit_code: 't', tank_id: '' })">+ إضافة منتج أو مكون</button>
        </template>
        <select v-else-if="field.options || field.catalog" v-model="values[field.key]" :required="field.required" :aria-invalid="!!errors[field.key]">
          <option value="">اختر {{ field.label }}</option>
          <option v-for="option in field.options ?? []" :key="option[0]" :value="option[0]">{{ option[1] }}</option>
          <option v-for="row in optionsOf(field)" :key="String(row.id ?? row.code)" :value="optionValue(row, field)">{{ row.label ?? row.name_ar ?? row.name ?? row.code }}</option>
        </select>
        <textarea v-else-if="field.type === 'textarea'" v-model="values[field.key]" rows="3" :required="field.required" :aria-invalid="!!errors[field.key]" />
        <input v-else :value="values[field.key]" :type="field.type ?? 'text'" :required="field.required" :min="field.type === 'number' ? 0 : undefined" :step="field.type === 'number' ? 'any' : undefined" :aria-invalid="!!errors[field.key]" @input="values[field.key] = ($event.target as HTMLInputElement).value" />
        <small v-if="field.help">{{ field.help }}</small><small v-if="errors[field.key]" class="field-error">{{ errors[field.key]?.join('، ') }}</small>
      </label>
    </div>
    <div class="form-footer"><p>{{ direct ? 'يُحفظ التعديل مباشرة ويُسجّل في سجل التدقيق.' : 'يُحفظ السجل كمسودة للمراجعة قبل الاعتماد.' }}</p><button type="button" class="button secondary" @click="emit('cancel')">إلغاء</button><button class="button primary" :disabled="busy">{{ busy ? 'جارٍ الحفظ…' : 'حفظ السجل' }}</button></div>
  </form>
</template>
