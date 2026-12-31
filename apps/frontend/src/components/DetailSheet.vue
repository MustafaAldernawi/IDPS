<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import AppIcon from './AppIcon.vue'

defineProps<{ title: string; error?: string }>()
const emit = defineEmits<{ close: [] }>()
const sheet = ref<HTMLElement>()
/** Once something was typed, only the close button leaves, so a stray click never discards it. */
const dirty = ref(false)
let opener: Element | null = null

function dismiss() { if (!dirty.value) emit('close') }
function keepFocusInside(event: KeyboardEvent) {
  const items = [...sheet.value?.querySelectorAll<HTMLElement>('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), a[href], summary') ?? []].filter(item => item.offsetParent)
  const first = items[0], last = items[items.length - 1]
  if (!first || !last) return
  if (event.shiftKey && [first, sheet.value].includes(document.activeElement as HTMLElement)) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}
onMounted(() => { opener = document.activeElement; document.documentElement.classList.add('sheet-open'); sheet.value?.focus() })
onBeforeUnmount(() => { document.documentElement.classList.remove('sheet-open'); if (opener instanceof HTMLElement && opener.isConnected) opener.focus({ preventScroll: true }) })
</script>
<template>
  <div class="sheet-layer">
    <div class="sheet-backdrop" @click="dismiss" />
    <aside ref="sheet" class="detail-sheet detail-panel" role="dialog" aria-modal="true" :aria-label="title" tabindex="-1" @input="dirty = true" @keydown.esc.stop="dismiss" @keydown.tab="keepFocusInside">
      <header class="sheet-header"><h2>{{ title }}</h2><button type="button" class="icon-button" aria-label="إغلاق" @click="emit('close')"><AppIcon name="close" /></button></header>
      <div class="sheet-body"><p v-if="error" role="alert" class="notice danger">{{ error }}</p><slot /></div>
    </aside>
  </div>
</template>
