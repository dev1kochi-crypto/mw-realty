/**
 * Helpers of the ad account tables (LeadSnap's ads/_table, _bulk, _meta_manager and the add dialogs): the address-bar query the
 * filters, sorting and pages live in, CSV exports, row helpers and the submit of a change endpoint with its field errors.
 */
import { ref } from 'vue';
import http from '../../../../api/http';
import { download } from '../../../../utils/download';
import { useToast } from '../../../../composables/useToast';

/** A query without empty values (LeadSnap's array_filter on http_build_query). */
export function clean(query) {
    const out = {};
    Object.entries(query || {}).forEach(([k, v]) => {
        if (v === null || v === undefined || v === '' || (Array.isArray(v) && !v.length)) return;
        out[k] = v;
    });
    return out;
}

/** The current query with `set` merged in, without paging / export / refresh and the `drop` keys. */
export function withQuery(current, set = {}, drop = []) {
    const base = { ...(current || {}) };
    ['page', 'export', 'refresh', ...drop].forEach((k) => { delete base[k]; });
    return clean({ ...base, ...set });
}

/** Query string from an object; arrays repeat their key (keys like "pick[]" keep their brackets). */
export function qs(query) {
    const p = new URLSearchParams();
    Object.entries(clean(query)).forEach(([k, v]) => {
        if (Array.isArray(v)) v.forEach((x) => p.append(k.endsWith('[]') ? k : `${k}[]`, x));
        else p.append(k, v);
    });
    return p.toString();
}

/** Downloads the table as CSV (the same address with export=csv). */
export function exportCsv(path, query) {
    const toast = useToast();
    return download('get', `${path}?${qs({ ...withQuery(query), export: 'csv' })}`).catch(() => toast.error('The CSV file could not be made. Try again.'));
}

/** Meta's Filters menu: f[objective]=… keys of the query as {objective: …}. */
export function filtersOf(query) {
    const out = {};
    Object.entries(query || {}).forEach(([k, v]) => {
        const m = k.match(/^f\[(\w+)\]$/);
        if (m && typeof v === 'string' && v !== '') out[m[1]] = v;
    });
    return out;
}

/** "Leads" → "lead" (the cost-per-result hint). */
export const singular = (word) => String(word || '').toLowerCase().replace(/ies$/, 'y').replace(/s$/, '');

/** "3 minutes ago" from an ISO date or a Unix time in seconds. */
export function ago(when) {
    if (!when) return '';
    const t = typeof when === 'number' ? when * 1000 : new Date(when).getTime();
    const s = Math.round((Date.now() - t) / 1000);
    const units = [[60, 'second'], [60, 'minute'], [24, 'hour'], [7, 'day'], [4.35, 'week'], [12, 'month'], [Infinity, 'year']];
    let n = Math.max(0, s);
    for (const [size, unit] of units) {
        if (n < size) {
            const v = Math.max(1, Math.floor(n));
            return s < 10 ? 'just now' : `${v} ${unit}${v === 1 ? '' : 's'} ago`;
        }
        n /= size;
    }
    return '';
}

/** id => name objects from the API as [{id, name}] lists. */
export const choices = (obj) => Object.entries(obj || {}).map(([id, name]) => ({ id: String(id), name: String(name) }));

/** "Campaign › Ad group" choices grouped by campaign: [{campaign, groups: [{id, name}]}]. */
export function groupedAdGroups(obj) {
    const map = new Map();
    choices(obj).forEach(({ id, name }) => {
        const at = name.indexOf(' › ');
        const camp = at >= 0 ? name.slice(0, at) : name;
        const group = at >= 0 ? name.slice(at + 3) : name;
        if (!map.has(camp)) map.set(camp, []);
        map.get(camp).push({ id, name: group });
    });
    return [...map.entries()].map(([campaign, groups]) => ({ campaign, groups }));
}

/**
 * Sends a change (LeadSnap's form posts): success and partial failures show as toasts, field errors stay in the dialog.
 * submit(method, url, body) resolves true when the change was made.
 */
export function useSubmit() {
    const toast = useToast();
    const busy = ref(false);
    const errors = ref({});
    const error = ref('');

    async function submit(method, url, body) {
        busy.value = true;
        errors.value = {};
        error.value = '';
        try {
            const res = await http.request({ method, url, data: body });
            if (res.data?.message) toast.success(res.data.message);
            if (res.data?.error) toast.error(res.data.error);
            return true;
        } catch (e) {
            const d = e.response?.data || {};
            if (d.errors) {
                errors.value = Object.fromEntries(Object.entries(d.errors).map(([k, v]) => [k.replace(/\.\d+$/, ''), Array.isArray(v) ? v[0] : v]));
                error.value = Object.values(errors.value)[0] || '';
            } else {
                error.value = d.error || d.message || 'Something went wrong. Try again.';
                toast.error(error.value);
            }
            return false;
        } finally {
            busy.value = false;
        }
    }

    const reset = () => { errors.value = {}; error.value = ''; };

    return { busy, errors, error, submit, reset };
}
