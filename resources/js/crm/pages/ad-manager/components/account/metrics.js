/**
 * LeadSnap's Metrics::derive / Metrics::total for the account pages: the ratios of a row, and the totals
 * row of a report table (raw counts summed, ratios worked out from the sums; reach is not summed).
 */
export function derive(r) {
    const div = (a, b, x = 1) => (r[a] !== undefined && r[a] !== null && Number(r[b]) > 0 ? (Number(r[a]) / Number(r[b])) * x : null);
    const out = {
        ctr: div('clicks', 'impressions', 100), cpc: div('cost', 'clicks'), cpm: div('cost', 'impressions', 1000),
        conv_rate: div('conversions', 'clicks', 100), cost_per_conv: div('cost', 'conversions'),
        frequency: 'reach' in r ? div('impressions', 'reach') : null,
        cost_per_result: 'results' in r ? div('cost', 'results') : null,
    };
    return { ...Object.fromEntries(Object.entries(out).filter(([, v]) => v !== null)), ...r };
}

export function total(rows) {
    const sum = { impressions: 0, clicks: 0, cost: 0, conversions: 0 };
    for (const r of rows || []) {
        for (const k of ['impressions', 'clicks', 'cost', 'conversions', 'link_clicks', 'leads', 'results']) {
            if (r[k] !== undefined && r[k] !== null && r[k] !== '' && !Number.isNaN(Number(r[k]))) sum[k] = (sum[k] || 0) + Number(r[k]);
        }
    }
    return derive(sum);
}

/** {data,total,per_page,current_page,last_page} → CrmPagination's meta (with from / to). */
export function pageMeta(p) {
    if (!p) return null;
    const from = p.total ? (p.current_page - 1) * p.per_page + 1 : 0;
    return { ...p, from, to: Math.min(p.total, p.current_page * p.per_page) };
}
