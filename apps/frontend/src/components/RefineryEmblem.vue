<script setup lang="ts">
/** The refinery's own emblem redrawn in separate parts, so each can move. Shapes and colours follow zawiya-refinery-logo.png. */
const words: [text: string, x: number, y: number, angle: number][] = [['شركة', 942, 304, 42], ['الزاوية', 768, 168, 27], ['لتكرير', 540, 122, 2], ['النفط', 324, 158, -22], ['ش.م.ل', 124, 302, -44]]
const dots: [x: number, y: number][] = [[516, 962], [405, 947], [628, 947], [302, 910], [730, 910]]
</script>
<template>
  <svg class="emblem" viewBox="-55 -30 1145 1145" role="img" aria-label="شعار شركة الزاوية لتكرير النفط">
    <defs>
      <linearGradient id="emblem-green" gradientUnits="userSpaceOnUse" x1="0" y1="560" x2="0" y2="910"><stop offset="0" stop-color="#00a03c" /><stop offset=".45" stop-color="#007a30" /><stop offset="1" stop-color="#002e18" /></linearGradient>
      <linearGradient id="emblem-steel" gradientUnits="userSpaceOnUse" x1="520" y1="380" x2="500" y2="530"><stop offset="0" stop-color="#050505" /><stop offset=".95" stop-color="#6d6d6d" /><stop offset=".96" stop-color="#050505" /></linearGradient>
      <linearGradient id="emblem-shine"><stop offset="0" stop-color="#fff" stop-opacity="0" /><stop offset=".5" stop-color="#fff" stop-opacity=".75" /><stop offset="1" stop-color="#fff" stop-opacity="0" /></linearGradient>
      <clipPath id="emblem-ground"><path d="M200 200H840V596H200z" /></clipPath>
      <clipPath id="emblem-disc"><circle cx="517" cy="542" r="572" /></clipPath>
    </defs>
    <g fill="none" stroke="#050505" stroke-width="38">
      <path class="outer" pathLength="1" d="M207 849A420 384 0 0 1 365 232" /><path class="outer" pathLength="1" d="M827 849A420 384 0 0 0 669 232" />
    </g>
    <g fill="url(#emblem-green)">
      <path class="column" d="M482 730L549 692V880H482z" /><path class="column" d="M337 680L405 715V866L337 836z" /><path class="column" d="M628 715L695 680V836L628 866z" />
    </g>
    <g fill="none" stroke="url(#emblem-green)" stroke-width="66">
      <path class="ring" pathLength="1" d="M519 879A316 289 0 0 1 400 322" /><path class="ring" pathLength="1" d="M515 879A316 289 0 0 0 635 322" />
    </g>
    <g clip-path="url(#emblem-ground)">
      <path class="plant" fill="url(#emblem-steel)" fill-rule="evenodd" d="M316 600V556Q318 546 342 545V524Q345 508 362 507 378 508 380 522V536H392V502L384 484 394 468 390 452 370 438 404 422V402H428V420L451 437 441 454V468L451 484 438 502V518H452L470 510V268L463 262 472 250H534L541 258H567V280L554 292V446L577 460 556 490 588 497 597 512V542Q608 562 621 542V516L606 490 618 478 614 458 602 438Q606 416 636 416 666 416 670 438L658 446V478L672 490 664 514 686 520 691 547H707V526Q710 506 730 506 744 508 745 517L738 524H726V578L738 600zM483 268H502V446L490 456 483 446zM483 480L497 478V506L483 514z" />
    </g>
    <rect class="ground" x="264" y="591" width="513" height="17" rx="8" fill="#050505" />
    <ellipse v-for="([x, y], index) in dots" :key="x" class="dot" :style="{ animationDelay: `${1.95 + index * .07}s` }" :cx="x" :cy="y" rx="34" ry="31" fill="#00301a" />
    <g fill="#0a0a0a" font-size="72" font-weight="700" text-anchor="middle">
      <g v-for="([text, x, y, angle], index) in words" :key="text" :transform="`translate(${x} ${y}) rotate(${angle})`"><text class="word" :style="{ animationDelay: `${2.05 + index * .09}s` }">{{ text }}</text></g>
    </g>
    <g clip-path="url(#emblem-disc)"><rect class="shine" x="-500" y="-200" width="260" height="1500" fill="url(#emblem-shine)" transform="skewX(-18)" /></g>
  </svg>
</template>
<style scoped>
.emblem { display: block; width: 100%; height: 100%; font-family: Tajawal, Tahoma, sans-serif; }
.ring, .outer { stroke-dasharray: 1 2; animation: draw .95s .85s cubic-bezier(.5, 0, .15, 1) backwards; }
.outer { animation-duration: .8s; animation-delay: 1.5s; }
.column { transform-box: fill-box; transform-origin: 50% 100%; animation: grow .6s 1.1s cubic-bezier(.2, 1.3, .4, 1) backwards; }
.column:nth-child(2) { animation-delay: 1.2s; }
.column:nth-child(3) { animation-delay: 1.3s; }
.plant { animation: build .85s 1.35s cubic-bezier(.16, 1, .3, 1) backwards; }
.ground { transform-box: fill-box; transform-origin: center; animation: extend .5s 1.2s cubic-bezier(.16, 1, .3, 1) backwards; }
.dot { transform-box: fill-box; transform-origin: center; animation: pop .45s cubic-bezier(.3, 1.8, .5, 1) backwards; }
.word { animation: word .5s cubic-bezier(.16, 1, .3, 1) backwards; }
.shine { opacity: 0; animation: shine 1.1s 2.65s cubic-bezier(.5, 0, .3, 1); }
/* 1.05 rather than 1 keeps a round-off sliver from showing before the line starts. */
@keyframes draw { from { stroke-dashoffset: 1.05; } }
@keyframes grow { from { transform: scaleY(0); } }
@keyframes build { from { transform: translateY(360px); } }
@keyframes extend { from { transform: scaleX(0); } }
@keyframes pop { from { transform: scale(0); } }
@keyframes word { from { opacity: 0; transform: translateY(-46px); } }
@keyframes shine { 0% { opacity: 1; transform: skewX(-18deg) translateX(0); } 100% { opacity: 1; transform: skewX(-18deg) translateX(2100px); } }
</style>
