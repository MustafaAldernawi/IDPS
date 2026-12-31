<script setup lang="ts">
import { ref, watch } from 'vue'
import { amount, plainNumber } from '../lib/presentation'
defineProps<{ name: string; label: string; disabled?: boolean; placeholder?: string }>()
const value = defineModel<string>({ required: true })
/** Accepts what people type or paste from the report: Arabic digits and thousands separators. */
function check(event: Event) {
  const input = event.target as HTMLInputElement
  value.value = plainNumber(input.value)
  input.value = shown(value.value)
}
const input = ref<HTMLInputElement>()
const shown = (text: string) => /^\d+(\.\d+)?$/.test(text) ? amount(text) : text
watch(value, text => input.value?.setCustomValidity(/^(\d{1,11}(\.\d{1,6})?)?$/.test(text) ? '' : 'اكتب رقمًا موجبًا فقط.'))
</script>
<template><input ref="input" class="sheet-input" :name="name" :aria-label="label" :value="shown(value)" :disabled="disabled" :placeholder="placeholder" inputmode="decimal" autocomplete="off" dir="ltr" @change="check" /></template>
