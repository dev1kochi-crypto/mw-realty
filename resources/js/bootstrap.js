import axios from 'axios';
import { installEnvelopeUnwrap } from './utils/apiEnvelope';
import { installCloudinaryOptimizer } from './utils/cloudinary';
import { installMethodOverride } from './utils/methodOverride';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
window.axios.defaults.headers.common['Accept'] = 'application/json';

// Every /api/* reply is {success, message, data}; hand the pages the shapes they were written for.
installEnvelopeUnwrap(window.axios);

// Cloudinary originals are full-size (MBs each) — serve resized, WebP/AVIF copies instead.
installCloudinaryOptimizer(window.axios);

// PUT / PATCH / DELETE go out as POST + override header (hosts that block those methods).
installMethodOverride(window.axios);

// Spam checks on the public forms (App\Services\Spam\SpamGuard): every post to our own server says when
// the page opened (window.MW_FORM_TS, encrypted by the server) and whether a hidden trap field
// (<HoneyField />) was filled in — something only bots do. Sent as headers on every post, whatever its
// address, so no form can be missed and nothing is added to what the visitor typed.
window.axios.interceptors.request.use((config) => {
    if (String(config.method || '').toLowerCase() !== 'post') return config;
    if (new URL(config.url || '', window.location.href).origin !== window.location.origin) return config;
    if (window.MW_FORM_TS) config.headers.set('X-Form-Token', window.MW_FORM_TS);
    if ([...document.querySelectorAll('input.mw-hp')].some((input) => input.value)) config.headers.set('X-Form-Trap', '1');
    return config;
});
