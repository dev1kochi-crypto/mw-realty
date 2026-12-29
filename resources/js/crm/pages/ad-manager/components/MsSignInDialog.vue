<template>
    <CrmModal :open="!!state.askVia" title="Connect Microsoft Advertising" @close="state.askVia = null">
        <p class="text-muted small">
            Use the same sign-in you use at ads.microsoft.com. In Microsoft Advertising, <strong>Settings → User management</strong>
            shows it as “Signs in with” for each user.
        </p>
        <div class="am-ms-opts">
            <button type="button" class="am-ms-opt" :disabled="state.busy" @click="chooseVia('google')">
                <svg viewBox="0 0 48 48" aria-hidden="true" width="28" height="28"><path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.9 1.2 8 3.1l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.4-.4-3.5z"/><path fill="#FF3D00" d="M6.3 14.7l6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.9 1.2 8 3.1l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z"/><path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-8l-6.5 5C9.5 39.6 16.2 44 24 44z"/><path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.4-.4-3.5z"/></svg>
                <span><strong>Sign in with Google</strong><span class="d-block small text-muted">My Microsoft Advertising login is a Google account</span></span>
            </button>
            <button type="button" class="am-ms-opt" :disabled="state.busy || !msReady" @click="chooseVia('microsoft')">
                <svg viewBox="0 0 24 24" aria-hidden="true" width="26" height="26"><rect x="1" y="1" width="10" height="10" fill="#F25022"/><rect x="13" y="1" width="10" height="10" fill="#7FBA00"/><rect x="1" y="13" width="10" height="10" fill="#00A4EF"/><rect x="13" y="13" width="10" height="10" fill="#FFB900"/></svg>
                <span><strong>Sign in with Microsoft</strong><span class="d-block small text-muted">{{ msReady ? 'A Microsoft, Outlook or work / school account' : 'Not set up on the server yet. Ask your administrator to add the Microsoft app (client ID and secret).' }}</span></span>
            </button>
        </div>
        <div v-if="state.error" class="alert alert-danger small mt-3 mb-0">{{ state.error }}</div>
    </CrmModal>
</template>

<script setup>
/** LeadSnap's ads_ms_signin: Microsoft Advertising logins are a Microsoft or a Google account; the sign-in must match. */
import { computed } from 'vue';
import CrmModal from '../../../components/CrmModal.vue';
import { useAdsConnect } from '../useAdsConnect';

const { chooseVia, state } = useAdsConnect();
const msReady = computed(() => state.askVia?.microsoft !== false);
</script>
