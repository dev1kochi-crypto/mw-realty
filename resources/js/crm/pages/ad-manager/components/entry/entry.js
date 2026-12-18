/**
 * Small helpers of the Ads entry pages (Dashboard, Ad accounts, one platform, choose, import leads).
 */
import { useRoute, useRouter } from 'vue-router';
import { watch } from 'vue';
import { useToast } from '../../../../composables/useToast';
import { offerLeadForms } from '../../offerLeadForms';

/** "3 hours ago" / "in 2 days" (LeadSnap's diffForHumans). */
export function ago(value) {
    if (value === null || value === undefined || value === '') return '';
    const at = typeof value === 'number' ? value * 1000 : new Date(value).getTime();
    if (Number.isNaN(at)) return '';
    const sec = Math.round((at - Date.now()) / 1000);
    const steps = [[60, 'second'], [3600, 'minute'], [86400, 'hour'], [604800, 'day'], [2629800, 'week'], [31557600, 'month'], [Infinity, 'year']];
    const sizes = { second: 1, minute: 60, hour: 3600, day: 86400, week: 604800, month: 2629800, year: 31557600 };
    const [, unit] = steps.find(([limit]) => Math.abs(sec) < limit);
    return new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' }).format(Math.round(sec / sizes[unit]), unit);
}

/** Plural helper: plural(2, 'account') → "2 accounts". */
export const plural = (n, word, many = `${word}s`) => `${Number(n).toLocaleString()} ${Number(n) === 1 ? word : many}`;

/**
 * The sign-in callback comes back with ?ok= or ?error=: shows them as toasts, then takes them out of the
 * address bar so a reload does not show them again. Also when the page is already open (the sign-in
 * window sends this tab to the page it is on, with a new ?ok=).
 */
export function useFlashQuery() {
    const route = useRoute();
    const router = useRouter();
    const toast = useToast();
    watch(() => [route.query.ok, route.query.error, route.query.ask_forms], ([ok, error, askForms]) => {
        if (!ok && !error && !askForms) return;
        const { ok: _o, error: _e, ask_forms: _a, ...rest } = route.query;
        if (ok) toast.success(String(ok));
        if (error) toast.error(String(error));
        router.replace({ query: rest });
        // a Google Ads account was just connected: ask whether to connect its existing lead forms (never done unasked)
        if (askForms) offerLeadForms(String(askForms).split(','));
    }, { immediate: true });
}

/** Copies text; a toast says whether it worked. */
export function copyText(text, what = 'Copied') {
    const toast = useToast();
    const done = () => toast.success(`${what} copied.`);
    if (navigator.clipboard?.writeText) {
        return navigator.clipboard.writeText(text).then(done).catch(() => toast.error('Could not copy. Select the text and copy it by hand.'));
    }
    toast.error('Could not copy. Select the text and copy it by hand.');
    return Promise.resolve();
}
