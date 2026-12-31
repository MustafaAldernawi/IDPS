<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AppIcon from './AppIcon.vue'

interface Page { key: string; title: string; subtitle: string; group: string }
const props = defineProps<{ pages: Page[] }>()
const emit = defineEmits<{ select: [key: string]; close: [] }>()
const query = ref(''), index = ref(0), input = ref<HTMLInputElement>(), list = ref<HTMLElement>()
/** Arabic is typed with and without hamza, taa marbuta and diacritics; all spellings must match. */
const plain = (text: string) => text.toLowerCase().replace(/[\u064B-\u0652]/g, '').replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي')
const matches = computed(() => {
  const words = plain(query.value).split(/\s+/).filter(Boolean)
  const found = props.pages.filter(page => words.every(word => plain(`${page.title} ${page.subtitle} ${page.group}`).includes(word)))
  const inTitle = (page: Page) => words.every(word => plain(page.title).includes(word)) ? 0 : 1
  return found.sort((a, b) => inTitle(a) - inTitle(b))
})
watch(query, () => { index.value = 0 })
function move(step: number) {
  if (!matches.value.length) return
  index.value = (index.value + step + matches.value.length) % matches.value.length
  void nextTick(() => list.value?.querySelector('[aria-selected=true]')?.scrollIntoView?.({ block: 'nearest' }))
}
function choose() { const page = matches.value[index.value]; if (page) emit('select', page.key) }
let opener: Element | null = null
onMounted(() => { opener = document.activeElement; input.value?.focus() })
onBeforeUnmount(() => { if (opener instanceof HTMLElement && opener.isConnected) opener.focus({ preventScroll: true }) })
</script>
<template>
  <div class="palette-layer">
    <div class="sheet-backdrop" @click="emit('close')" />
    <div class="palette" role="dialog" aria-modal="true" aria-label="البحث عن صفحة" @keydown.esc.stop="emit('close')" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" @keydown.enter.prevent="choose" @keydown.tab.prevent>
      <div class="palette-field"><AppIcon name="search" /><input ref="input" v-model="query" type="text" role="combobox" aria-expanded="true" aria-controls="palette-list" :aria-activedescendant="matches.length ? `palette-${index}` : undefined" aria-label="ابحث عن صفحة" placeholder="إلى أين تريد الذهاب؟" autocomplete="off" /><kbd>Esc</kbd></div>
      <ul v-if="matches.length" id="palette-list" ref="list" role="listbox" aria-label="الصفحات">
        <li v-for="(page, position) in matches" :id="`palette-${position}`" :key="page.key" role="option" :aria-selected="position === index" @mousemove="index = position" @click="emit('select', page.key)">
          <span class="nav-icon"><AppIcon :name="page.key" /></span><span class="palette-text"><strong>{{ page.title }}</strong><small>{{ page.subtitle }}</small></span><small class="palette-group">{{ page.group }}</small>
        </li>
      </ul>
      <p v-else class="empty-state">لا توجد صفحة بهذا الاسم ضمن صلاحياتك.</p>
    </div>
  </div>
</template>
