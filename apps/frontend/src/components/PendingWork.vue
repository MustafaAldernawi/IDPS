<script setup lang="ts">
import { ref } from 'vue'
import { ApiError, type Api } from '../lib/api'
import { display, localTime } from '../lib/presentation'

interface Item { resource: string; count: number; oldest_at?: string }
const props = defineProps<{ api: Api; titleOf: (resource: string) => string }>()
const emit = defineEmits<{ open: [resource: string, status: string]; loaded: [total: number] }>()
const approvals = ref<Item[]>([]), returned = ref<Item[]>([]), loading = ref(true), error = ref('')
async function load() {
  loading.value = true; error.value = ''
  try {
    const { data } = await props.api<{ data: { approvals: Item[]; returned: Item[]; total: number } }>('/pending-work')
    approvals.value = data.approvals; returned.value = data.returned
    emit('loaded', data.total)
  } catch (e) { error.value = e instanceof ApiError ? e.message : 'تعذر تحميل القائمة.' }
  finally { loading.value = false }
}
void load()
</script>
<template>
  <section>
    <p v-if="error" role="alert" class="notice danger">{{ error }}</p>
    <div class="panel">
      <div class="panel-title"><h2>بانتظار اعتمادك</h2><button class="text-button" :disabled="loading" @click="load">↻ تحديث</button></div>
      <div v-if="loading && !approvals.length" role="status" class="empty-state"><span class="spinner" /> جارٍ التحميل…</div>
      <div v-else-if="!approvals.length && !error" class="empty-state"><h3>لا شيء بانتظارك</h3><p>تظهر هنا السجلات المحالة إليك حسب صلاحياتك. سجلاتك أنت يعتمدها غيرك.</p></div>
      <div v-else-if="approvals.length" class="table-scroll"><table>
        <thead><tr><th scope="col">النوع</th><th scope="col">العدد</th><th scope="col">الأقدم منذ</th><th scope="col"><span class="sr-only">فتح</span></th></tr></thead>
        <tbody><tr v-for="item in approvals" :key="item.resource"><td>{{ titleOf(item.resource) }}</td><td>{{ display(item.count) }}</td><td>{{ localTime(item.oldest_at) }}</td><td><button class="text-button" @click="emit('open', item.resource, 'submitted')">مراجعة <span aria-hidden="true">←</span></button></td></tr></tbody>
      </table></div>
    </div>
    <div v-if="returned.length" class="panel">
      <div class="panel-title"><h2>سجلاتك المرفوضة</h2></div>
      <div class="table-scroll"><table>
        <thead><tr><th scope="col">النوع</th><th scope="col">العدد</th><th scope="col"><span class="sr-only">فتح</span></th></tr></thead>
        <tbody><tr v-for="item in returned" :key="item.resource"><td>{{ titleOf(item.resource) }}</td><td>{{ display(item.count) }}</td><td><button class="text-button" @click="emit('open', item.resource, 'rejected')">تصحيح <span aria-hidden="true">←</span></button></td></tr></tbody>
      </table></div>
    </div>
  </section>
</template>
