<script setup lang="ts">
import { ref } from 'vue'
import { ApiError, type Api } from '../lib/api'

const props = defineProps<{ api: Api; forced?: boolean }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const current = ref(''), password = ref(''), confirmation = ref(''), error = ref(''), done = ref(false), busy = ref(false)
async function save() {
  error.value = ''
  if (password.value !== confirmation.value) { error.value = 'تأكيد كلمة المرور غير مطابق.'; return }
  busy.value = true
  try {
    await props.api('/auth/password', { method: 'POST', body: { current_password: current.value, password: password.value, password_confirmation: confirmation.value } })
    current.value = password.value = confirmation.value = ''
    done.value = true
    emit('changed')
  } catch (e) {
    error.value = e instanceof ApiError ? Object.values(e.fields)[0]?.[0] ?? e.message : 'تعذر تغيير كلمة المرور.'
  } finally { busy.value = false }
}
</script>
<template>
  <div class="panel">
    <div class="panel-title"><h2>تغيير كلمة المرور</h2><button v-if="!forced" class="text-button" @click="emit('close')">إغلاق ×</button></div>
    <p v-if="done" role="status" class="notice positive">تغيّرت كلمة المرور، وانتهت جلساتك على الأجهزة الأخرى.</p>
    <form v-else class="record-form" @submit.prevent="save">
      <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
      <div class="form-grid">
        <label>{{ forced ? 'كلمة المرور المؤقتة' : 'كلمة المرور الحالية' }}<input v-model="current" type="password" autocomplete="current-password" dir="ltr" required /></label>
        <label>كلمة المرور الجديدة<input v-model="password" type="password" autocomplete="new-password" dir="ltr" minlength="12" maxlength="128" required /><small>12 حرفًا على الأقل</small></label>
        <label>تأكيد كلمة المرور الجديدة<input v-model="confirmation" type="password" autocomplete="new-password" dir="ltr" required /></label>
      </div>
      <div class="form-footer"><p>تبقى جلستك الحالية مفتوحة.</p><button class="button primary" :disabled="busy">{{ busy ? 'جارٍ الحفظ…' : 'تغيير كلمة المرور' }}</button></div>
    </form>
  </div>
</template>
