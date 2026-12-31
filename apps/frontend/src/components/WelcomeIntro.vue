<script setup lang="ts">
import { onMounted, ref } from 'vue'
import RefineryEmblem from './RefineryEmblem.vue'
defineProps<{ demo?: boolean }>()
const emit = defineEmits<{ enter: [] }>()
const button = ref<HTMLButtonElement>(), intro = ref<HTMLElement>()
/** Enter continues at once, and a click anywhere completes the picture; nobody has to wait. */
onMounted(() => button.value?.focus({ preventScroll: true }))
function complete() { for (const animation of intro.value?.getAnimations?.({ subtree: true }) ?? []) if (animation.effect?.getComputedTiming().iterations !== Infinity) animation.finish() }
/** Splash droplets: evenly fanned, with fixed variation so every opening looks the same. */
const splash = Array.from({ length: 26 }, (_, index) => {
  const angle = (index / 26) * 2 * Math.PI, reach = 190 + (index * 73) % 170
  return { '--x': `${Math.round(Math.cos(angle) * reach)}px`, '--y': `${Math.round(Math.sin(angle) * reach)}px`, '--size': `${5 + (index * 5) % 9}px`, '--tint': ['#d6ac60', '#2fbf6b', '#fff'][index % 3] }
})
</script>
<template>
  <section ref="intro" class="intro" role="dialog" aria-modal="true" aria-label="مرحبًا بك في IDPS" dir="rtl" @click="complete" @keydown.esc="emit('enter')">
    <div class="intro-glow" aria-hidden="true" />
    <div class="intro-stage">
      <span class="wave" /><span class="wave" /><span class="wave" />
      <span v-for="(style, index) in splash" :key="index" class="splash" :style="style" />
      <span class="orbit" /><span class="orbit reverse" />
      <div class="disc"><RefineryEmblem /></div>
      <svg class="falling" viewBox="0 0 100 136" aria-hidden="true"><defs><linearGradient id="oil" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f3d79c" /><stop offset=".5" stop-color="#c0923f" /><stop offset="1" stop-color="#6d4a14" /></linearGradient></defs><path d="M50 2C64 28 98 58 98 87a48 47 0 0 1-96 0C2 58 36 28 50 2z" fill="url(#oil)" /><path d="M24 78c-4 18 6 34 20 38" fill="none" stroke="#fff" stroke-opacity=".65" stroke-width="6" stroke-linecap="round" /></svg>
    </div>
    <p class="intro-title">بيانات موثّقة. رؤية أوضح للإنتاج.</p>
    <p class="intro-text">منظومة تكامل البيانات والإنتاج · <bdi>IDPS</bdi></p>
    <span class="intro-line" />
    <button ref="button" type="button" class="intro-button" @click.stop="emit('enter')">تسجيل الدخول</button>
    <p v-if="demo" class="intro-demo">نسخة تجربة: كل الأرقام هنا تجريبية.</p>
  </section>
</template>
<style scoped>
/* Resting styles are the finished picture, so reduced motion simply shows it. */
.intro {
  --gold: #c79f56;
  --disc: clamp(200px, min(44vh, 74vw), 380px);
  position: fixed; inset: 0; z-index: 200; overflow: hidden;
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  padding: 24px 20px; text-align: center; color: #fff; background: #06211b;
}
.intro p { margin: 0; position: relative; }
.intro-glow { position: absolute; inset: -20%; background: radial-gradient(38rem 32rem at 50% 42%, #1b7a5f 0%, transparent 70%), radial-gradient(60rem 40rem at 76% 90%, #7c5a1f66 0%, transparent 65%), radial-gradient(60rem 40rem at 20% 8%, #0f5a6b80 0%, transparent 65%); animation: ignite 1.6s .5s ease-out backwards, breathe 9s 3s ease-in-out infinite alternate; }
.intro-stage { position: relative; flex-shrink: 0; width: var(--disc); height: var(--disc); margin-bottom: 40px; animation: settle 2.4s .55s cubic-bezier(.16, 1, .3, 1) backwards; }
.intro-stage > * { position: absolute; }
.disc { inset: 0; border-radius: 50%; overflow: hidden; background: radial-gradient(circle at 50% 35%, #fff 55%, #e6efea); box-shadow: 0 0 0 1px #ffffff80, 0 0 90px #5fe0ad59, 0 30px 80px #0008; animation: burst .75s .56s cubic-bezier(.2, 1.35, .4, 1) backwards; }
.falling { left: 50%; top: 50%; width: 64px; margin: -56px 0 0 -32px; opacity: 0; filter: drop-shadow(0 0 22px #e7bd6bb3); animation: fall .62s cubic-bezier(.45, 0, .85, .75); }
.wave { inset: 0; border: 2px solid #8ff0c8; border-radius: 50%; opacity: 0; animation: wave 1.5s .56s cubic-bezier(.1, .6, .3, 1); }
.wave:nth-child(2) { border-color: var(--gold); animation-delay: .7s; }
.wave:nth-child(3) { animation-delay: .86s; }
.splash { left: 50%; top: 50%; width: var(--size); height: var(--size); margin: calc(var(--size) / -2); border-radius: 50%; background: var(--tint); box-shadow: 0 0 12px var(--tint); opacity: 0; animation: splash 1.15s .57s cubic-bezier(.12, .75, .3, 1); }
/* Two comets of light keep circling the emblem while the page waits. */
.orbit { inset: -20px; border-radius: 50%; background: conic-gradient(transparent 55%, var(--gold)); -webkit-mask: radial-gradient(closest-side, transparent calc(100% - 3px), #000 calc(100% - 2px)); mask: radial-gradient(closest-side, transparent calc(100% - 3px), #000 calc(100% - 2px)); animation: appear .8s 1.9s ease-out backwards, orbit 5s linear infinite; }
.orbit.reverse { inset: -34px; opacity: .6; background: conic-gradient(#58dba6, transparent 40%); animation: appear .8s 2.1s ease-out backwards, orbit 8s linear infinite reverse; }
.intro .intro-title { font-size: clamp(23px, 5.8vw, 38px); font-weight: 700; line-height: 1.4; animation: focus .9s 2.1s cubic-bezier(.16, 1, .3, 1) backwards; }
.intro .intro-text { margin-top: 6px; font-size: 18px; color: #bdd3cb; animation: focus .9s 2.25s cubic-bezier(.16, 1, .3, 1) backwards; }
.intro-line { position: relative; flex-shrink: 0; width: min(280px, 70vw); height: 2px; margin: 24px 0; background: linear-gradient(90deg, transparent, var(--gold), transparent); animation: widen .9s 2.35s cubic-bezier(.16, 1, .3, 1) backwards; }
.intro-button { position: relative; flex-shrink: 0; min-height: 56px; min-width: min(300px, 80vw); padding: 10px 32px; border-radius: 999px; background: linear-gradient(180deg, #dcb873, #bd9145); color: #0b2f28; font-size: 19px; font-weight: 700; box-shadow: inset 0 1px 0 #ffffff80, 0 12px 40px #c79f5659; transition: filter .2s, transform .2s cubic-bezier(.16, 1, .3, 1); animation: focus .8s 2.45s cubic-bezier(.16, 1, .3, 1) backwards; }
.intro-button:hover { filter: brightness(1.1); transform: translateY(-2px); }
.intro-button:active { transform: scale(.97); }
.intro-button:focus-visible { outline: 2px solid #ffffff8c; outline-offset: 4px; }
.intro .intro-demo { margin-top: 18px; font-size: 15px; color: #f0d9a8; animation: focus .8s 2.55s cubic-bezier(.16, 1, .3, 1) backwards; }
@keyframes fall { from { opacity: 1; transform: translateY(-42vh) scale(.7, 1.45); } 92% { opacity: 1; } to { opacity: 1; transform: scale(.85, 1.2); } }
@keyframes ignite { 0% { opacity: .12; } 18% { opacity: 1; filter: brightness(2.1); } }
@keyframes breathe { to { transform: scale(1.12) translateY(-2%); } }
@keyframes settle { from { transform: scale(1.22); } }
@keyframes burst { from { transform: scale(0); } }
@keyframes wave { from { opacity: 1; transform: scale(.1); } to { opacity: 0; transform: scale(3.6); } }
@keyframes splash { 0% { opacity: 1; transform: scale(1.8); } 60% { opacity: 1; } 100% { opacity: 0; transform: translate(var(--x), calc(var(--y) + 40px)) scale(.3); } }
@keyframes appear { from { opacity: 0; } }
@keyframes orbit { to { transform: rotate(1turn); } }
@keyframes focus { from { opacity: 0; transform: translateY(24px); filter: blur(12px); } }
@keyframes widen { from { transform: scaleX(0); } }

/* Leaving: the scene closes into the emblem and uncovers the sign-in card. */
.intro-leave-active { transition: clip-path .75s cubic-bezier(.7, 0, .2, 1); clip-path: circle(150vmax at 50% 34%); }
.intro-leave-to { clip-path: circle(0 at 50% 34%); }
@media (max-height: 640px) { .intro { --disc: min(38vh, 200px); overflow-y: auto; justify-content: safe center; } .intro-stage { margin-bottom: 26px; } .orbit { inset: -10px; } .orbit.reverse { inset: -17px; } .intro-line { margin: 12px 0; } }
@media print { .intro { display: none; } }
</style>
