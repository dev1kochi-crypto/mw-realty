<template>
    <!-- Google Ads: yellow and blue legs with the green dot -->
    <svg v-if="provider === 'google'" class="am-brand" viewBox="0 0 192 192" aria-hidden="true" focusable="false">
        <line x1="98" y1="46" x2="52" y2="132" stroke="#fbbc04" stroke-width="44" stroke-linecap="round" />
        <line x1="98" y1="46" x2="146" y2="142" stroke="#4285f4" stroke-width="44" stroke-linecap="round" />
        <circle cx="48" cy="144" r="24" fill="#34a853" />
    </svg>
    <!-- Microsoft Advertising: the four Microsoft squares -->
    <svg v-else-if="provider === 'microsoft'" class="am-brand" viewBox="0 0 23 23" aria-hidden="true" focusable="false">
        <rect x="1" y="1" width="10" height="10" fill="#f25022" />
        <rect x="12" y="1" width="10" height="10" fill="#7fba00" />
        <rect x="1" y="12" width="10" height="10" fill="#00a4ef" />
        <rect x="12" y="12" width="10" height="10" fill="#ffb900" />
    </svg>
    <!-- Facebook: the blue circle with the white f -->
    <svg v-else-if="provider === 'meta'" class="am-brand" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <circle cx="12" cy="12" r="11.6" fill="#fff" />
        <path fill="#1877f2" d="M9.101 23.691v-7.98H6.627v-3.667h2.474v-1.58c0-4.085 1.848-5.978 5.858-5.978.401 0 .955.042 1.468.103a8.68 8.68 0 0 1 1.141.195v3.325a8.623 8.623 0 0 0-.653-.036 26.805 26.805 0 0 0-.733-.009c-.707 0-1.259.096-1.675.309a1.686 1.686 0 0 0-.679.622c-.258.42-.374.995-.374 1.752v1.297h3.919l-.386 2.103-.287 1.564h-3.246v8.245C19.396 23.238 24 18.179 24 12.044c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.628 3.874 10.35 9.101 11.647Z" />
    </svg>
    <i v-else class="fas fa-rectangle-ad" aria-hidden="true"></i>
</template>

<script setup>
/** A platform's real logo, drawn in its own colours (sits on a white tile). */
defineProps({ provider: { type: String, required: true } });
</script>
