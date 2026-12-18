import axios from 'axios';
import { installEnvelopeUnwrap } from './utils/apiEnvelope';
import { installCloudinaryOptimizer } from './utils/cloudinary';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
window.axios.defaults.headers.common['Accept'] = 'application/json';

// Every /api/* reply is {success, message, data}; hand the pages the shapes they were written for.
installEnvelopeUnwrap(window.axios);

// Cloudinary originals are full-size (MBs each) — serve resized, WebP/AVIF copies instead.
installCloudinaryOptimizer(window.axios);

// Spam checks on the public forms (App\Services\Spam\SpamGuard): every form post carries when the page
// opened (window.MW_FORM_TS, encrypted by the server) and whether a hidden trap field (<HoneyField />)
// was filled in — something only bots do.
const GUARDED_FORMS = /^\/?api\/(contact|leads\/|careers\/apply|newsletter\/subscribe)/;
window.axios.interceptors.request.use((config) => {
    if (String(config.method || '').toLowerCase() !== 'post') return config;
    const path = String(config.url || '').replace(/^https?:\/\/[^/]+/, '');
    if (!GUARDED_FORMS.test(path)) return config;
    const extra = { _ts: window.MW_FORM_TS || '' };
    if ([...document.querySelectorAll('input.mw-hp')].some((input) => input.value)) extra._hp = '1';
    if (typeof FormData !== 'undefined' && config.data instanceof FormData) {
        Object.entries(extra).forEach(([key, value]) => { if (!config.data.has(key)) config.data.append(key, value); });
    } else if (!config.data || (typeof config.data === 'object' && !Array.isArray(config.data))) {
        config.data = { ...extra, ...(config.data || {}) };
    }
    return config;
});
