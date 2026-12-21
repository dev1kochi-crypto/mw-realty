/**
 * Shared helpers of CRM › Ads (ported from LeadSnap's Ads module): the catalog (sections, columns,
 * menus… from GET /ad-manager/catalog, loaded once), number formats (LeadSnap's Metrics::format /
 * display), platform looks, the period in the address bar, and the answers of the change endpoints.
 */
import { reactive } from 'vue';
import http, { errorMessage } from '../../api/http';

/* ---- Catalog ---- */
export const catalog = reactive({ data: null, loading: false, error: '' });
let pending = null;

/** Loads the catalog once; resolves with it. */
export function loadCatalog() {
    if (catalog.data) return Promise.resolve(catalog.data);
    if (!pending) {
        catalog.loading = true;
        pending = http.get('/ad-manager/catalog')
            .then((res) => { catalog.data = res.data; return res.data; })
            .catch((e) => { catalog.error = errorMessage(e); pending = null; throw e; })
            .finally(() => { catalog.loading = false; });
    }
    return pending;
}

/** [label, format] of a column (Catalog::column), for a platform. */
export function column(provider, key) {
    return catalog.data?.columns?.[provider]?.[key] || [key.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()), 'text'];
}

/* ---- Platforms ---- */
export const PROVIDERS = {   // brand looks, one colour each: Facebook blue, Google Ads blue/green/yellow, Microsoft's four colours; fg = text / icon colour on bg
    meta: { short: 'Meta Ads', label: 'Facebook (Meta)', icon: 'fab fa-facebook-f', color: '#1877f2', bg: 'linear-gradient(135deg, #1b67cc, #124fa6)', fg: '#fff' },
    google: { short: 'Google Ads', label: 'Google Ads', icon: 'fab fa-google', color: '#1a73e8', bg: 'linear-gradient(115deg, #1c5cb8 0%, #3567b8 30%, #2f8049 66%, #c9980f 100%)', fg: '#fff' },
    microsoft: { short: 'Microsoft Ads', label: 'Microsoft Advertising (Bing)', icon: 'fab fa-microsoft', color: '#0078d4', bg: 'linear-gradient(115deg, #c4492a 0%, #cf7a1c 24%, #6c9420 54%, #1f85bd 82%, #165f9e 100%)', fg: '#fff' },
};
export const provider = (key) => PROVIDERS[key] || { short: key, label: key, icon: 'fas fa-rectangle-ad', color: '#244373', bg: '#244373', fg: '#fff' };

/* ---- Numbers (LeadSnap Metrics::format / display) ---- */
const nf = (v, digits) => Number(v).toLocaleString(undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits });

/** Display text of a value: int | num | money | pct | text (money with the currency's symbol when given). */
export function fmt(value, format = 'text', currency = null) {
    if (value === null || value === undefined || value === '') return '—';
    switch (format) {
        case 'int': return nf(value, 0);
        case 'num': return nf(value, Math.floor(Number(value)) === Number(value) ? 0 : 2);
        case 'money':
            if (currency) {
                try {
                    return new Intl.NumberFormat(undefined, { style: 'currency', currency: String(currency).toUpperCase() }).format(Number(value));
                } catch (e) { /* unknown currency code */ }
            }
            return nf(value, 2);
        case 'pct': return `${nf(value, 2)}%`;
        default: return String(value);
    }
}

/** % change from before to now; null when there is nothing to compare with (Metrics::change). */
export function change(now, before) {
    if (now === null || now === undefined || !before) return null;
    return ((Number(now) - Number(before)) / Math.abs(Number(before))) * 100;
}

/** Metrics where going up is bad news (costs). */
export const COST_METRICS = ['cost', 'cpc', 'cpm', 'cost_per_conv', 'cost_per_result'];

/* ---- Period (?range=… or ?range=custom&from=&to=) ---- */
export function periodQuery(query) {
    const out = { range: query.range || '30' };
    if (out.range === 'custom') {
        out.from = query.from;
        out.to = query.to;
    }
    return out;
}

/**
 * The plan's ad-account limit on one platform (API `limit`; null = no limit), as one plain line:
 * "1 of 1 Google Ads account in use · more cost 100 credits each".
 */
export function limitLine(limit, short) {
    if (!limit) return '';
    const n = (x, w) => `${x} ${w}${x === 1 ? '' : 's'}`;
    const base = limit.allowed > 0 ? `${limit.used} of ${n(limit.allowed, `${short} account`)} in use` : `Your plan includes no ${short} accounts`;
    const more = !limit.can_spend ? (limit.agency ? 'ask your agency for more' : 'upgrade your plan for more') : `${limit.allowed > 0 ? 'more cost' : 'each costs'} ${limit.credits_per_account} credits${limit.allowed > 0 ? ' each' : ''}`;
    return `${base} · ${more}`;
}

export const formatDate = (iso) => (iso ? new Date(iso.length === 10 ? `${iso}T00:00:00` : iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
export const formatDateTime = (iso) => (iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');

/**
 * Shows a change endpoint's answer ({success, message, error}) as toasts; resolves with the data.
 * Usage: report(http.post(...), toast).then(...)
 */
export function report(promise, { success, error }) {
    return promise
        .then((res) => {
            if (res.data?.message) success(res.data.message);
            if (res.data?.error) error(res.data.error);
            return res.data;
        })
        .catch((e) => {
            error(errorMessage(e));
            throw e;
        });
}
