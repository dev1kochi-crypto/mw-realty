<template>
    <!-- The assistant's face (same AI robot as the website chat). `animated`: blinks, glances, antenna glows. -->
    <svg class="crm-bot-icon" :class="{ 'is-animated': animated }" :width="size" :height="size" viewBox="0 0 48 48" fill="none" aria-hidden="true">
        <line x1="24" y1="7" x2="24" y2="12" stroke="#fff" stroke-width="2.2" stroke-linecap="round" />
        <circle class="crm-bot-antenna" cx="24" cy="5.6" r="3" fill="#7fe3ff" />
        <rect x="5" y="20" width="5" height="11" rx="2.5" fill="#fff" />
        <rect x="38" y="20" width="5" height="11" rx="2.5" fill="#fff" />
        <rect x="9" y="12" width="30" height="27" rx="12" fill="#fff" />
        <rect x="12.5" y="17" width="23" height="14.5" rx="7.25" fill="#1c1b4d" />
        <g class="crm-bot-eyes">
            <rect class="crm-bot-eye" x="17" y="21" width="4.4" height="6" rx="2.2" fill="#7fe3ff" />
            <rect class="crm-bot-eye" x="26.6" y="21" width="4.4" height="6" rx="2.2" fill="#7fe3ff" />
        </g>
        <path d="M20.6 34.6c1 .7 2.1 1 3.4 1s2.4-.3 3.4-1" stroke="#6d5dfc" stroke-width="1.8" stroke-linecap="round" />
        <path v-if="sparkle" class="crm-bot-spark" d="M40 6.5l1 2.6 2.6 1-2.6 1-1 2.6-1-2.6-2.6-1 2.6-1z" fill="#ffd36e" />
    </svg>
</template>

<script setup>
defineProps({
    size: { type: Number, default: 32 },
    animated: { type: Boolean, default: false },
    sparkle: { type: Boolean, default: false },
});
</script>

<style scoped>
.crm-bot-icon { overflow: visible; flex: none; }
.is-animated { animation: crm-bot-float 3s ease-in-out infinite; }
.is-animated .crm-bot-eye { transform-box: fill-box; transform-origin: center; animation: crm-bot-blink 4.2s infinite; }
.is-animated .crm-bot-eyes { animation: crm-bot-look 6.5s ease-in-out infinite; }
.is-animated .crm-bot-antenna { animation: crm-bot-antenna 1.8s ease-in-out infinite; }
.is-animated .crm-bot-spark { transform-box: fill-box; transform-origin: center; animation: crm-bot-spark 2.4s ease-in-out infinite; }
@keyframes crm-bot-float { 50% { transform: translateY(-2px); } }
@keyframes crm-bot-blink { 0%, 44%, 50%, 100% { transform: scaleY(1); } 47% { transform: scaleY(.12); } }
@keyframes crm-bot-look { 0%, 30%, 100% { transform: translateX(0); } 40%, 55% { transform: translateX(2px); } 65%, 80% { transform: translateX(-2px); } }
@keyframes crm-bot-antenna { 50% { opacity: .6; } }
@keyframes crm-bot-spark { 0%, 100% { transform: scale(.6); opacity: .6; } 50% { transform: scale(1.15) rotate(45deg); opacity: 1; } }
@media (prefers-reduced-motion: reduce) { .is-animated, .is-animated * { animation: none !important; } }
</style>
