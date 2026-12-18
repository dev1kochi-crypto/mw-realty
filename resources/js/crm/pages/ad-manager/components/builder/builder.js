/**
 * Shared by the campaign builders (LeadSnap's ads_campaign_create*.blade.php): reading a saved draft
 * back into the form, turning the form into the multipart body POST /ad-manager/campaigns takes
 * (Laravel's name[] arrays, files), and the validation errors shown under the fields.
 */

/** A draft / old value as a boolean ('1', 1, true, 'on'). */
export const bool = (v, fallback = false) => (v === undefined || v === null ? fallback : v === true || v === 1 || v === '1' || v === 'on' || v === 'true');

/** A draft / old value as an array of strings. */
export const list = (v, fallback = []) => (v === undefined || v === null ? fallback : (Array.isArray(v) ? v : Object.values(v)).map((x) => (x === null ? '' : String(x))));

/** A draft / old value as a string. */
export const str = (v, fallback = '') => (v === undefined || v === null ? fallback : String(v));

/** An array of n strings from a draft list (headlines, sitelinks…), padded with ''. */
export const slots = (v, n) => {
    const out = list(v).slice(0, n);
    while (out.length < n) out.push('');
    return out;
};

/** JSON kept in a draft (names of picked places / interests); {} when missing or broken. */
export const json = (v) => {
    if (!v) return {};
    if (typeof v === 'object') return v;
    try { return JSON.parse(v) || {}; } catch (e) { return {}; }
};

/**
 * The form as multipart: arrays become name[] (Laravel), booleans 1 / 0, null / undefined are left out,
 * files are added as they are (an array of files as name[]).
 */
export function toFormData(fields, files = {}) {
    const fd = new FormData();
    const put = (key, value) => {
        if (value === null || value === undefined) return;
        fd.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
    };
    Object.entries(fields).forEach(([key, value]) => {
        if (Array.isArray(value)) value.forEach((v) => put(`${key}[]`, v));
        else put(key, value);
    });
    Object.entries(files).forEach(([key, value]) => {
        if (!value) return;
        if (Array.isArray(value)) value.forEach((file) => fd.append(`${key}[]`, file));
        else fd.append(key, value);
    });
    return fd;
}

/** The first error for a field ('countries'), its items ('countries.0') included. */
export function fieldError(errors, ...keys) {
    if (!errors) return '';
    for (const key of keys) {
        if (errors[key]) return errors[key][0];
        const item = Object.keys(errors).find((k) => k.startsWith(`${key}.`));
        if (item) return errors[item][0];
    }
    return '';
}

/** The base field name of an error key ('headlines.3' → 'headlines'). */
export const baseKey = (key) => String(key).split('.')[0];

/** The host of a URL, or the fallback when it is not one yet. */
export function hostOf(url, fallback) {
    try { return new URL(url).hostname || fallback; } catch (e) { return fallback; }
}

/**
 * Native checks (required, type=url, min / max…) on the fields inside an element, as LeadSnap's builders
 * did: reports the first problem and answers false. Fields that are not shown (closed <details>) are skipped
 * unless `all`.
 */
export function checkFields(root, all = false) {
    if (!root) return true;
    for (const el of root.querySelectorAll('input, select, textarea')) {
        if (el.disabled || !el.willValidate || (!all && el.offsetParent === null)) continue;
        if (!el.checkValidity()) {
            el.reportValidity();
            return false;
        }
    }
    return true;
}

/** The first field in an element that fails its native checks. */
export function firstInvalid(root) {
    if (!root) return null;
    return [...root.querySelectorAll('input, select, textarea')].find((el) => !el.disabled && el.willValidate && !el.checkValidity()) || null;
}
