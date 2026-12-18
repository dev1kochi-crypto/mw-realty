/**
 * The Google builder's own choices (LeadSnap's ads_campaign_create_google.blade.php): Google Ads' wording for
 * the options its form offers. The values are the ones AdCampaignController::googleStore accepts; countries,
 * languages, days and lead-form calls to action come from the catalog.
 */
import { bool, json, list, slots, str } from './builder';

/** The steps (rail on the left) and the parts of each, by element id. */
export const STEPS = [
    { key: 'start', title: 'Search', parts: [['g-objective', 'Objective'], ['g-goal', 'Ways to reach your goal'], ['g-type', 'Campaign type'], ['g-name', 'Campaign name']] },
    { key: 'bidding', title: 'Bidding', parts: [['g-bid', 'Bidding'], ['g-acq', 'Customer acquisition'], ['g-ret', 'Customer retention']] },
    { key: 'settings', title: 'Campaign settings', parts: [['g-net', 'Network'], ['g-loc', 'Locations'], ['g-eu', 'EU political ads'], ['g-aud', 'Audiences'], ['g-sched', 'Ad schedule'], ['g-url', 'Campaign URL options'], ['g-more', 'More settings']] },
    { key: 'aimax', title: 'AI Max', parts: [['g-ai', 'AI Max']] },
    { key: 'ads', title: 'Keywords and ads', parts: [['g-final', 'Final URL'], ['g-kw', 'Keywords'], ['g-adsx', 'Ads']] },
    { key: 'budget', title: 'Budget', parts: [['g-budget', 'Budget'], ['g-promo', 'Promotion mode'], ['g-chan', 'Channel prioritisation']] },
    { key: 'review', title: 'Review', parts: [] },
];

/** Which step a field the server refused is on. */
const FIELD_STEPS = {
    start: ['objective', 'goals', 'call_country', 'call_phone', 'type', 'name', 'lf_business', 'lf_headline', 'lf_description', 'lf_privacy', 'lf_cta', 'lf_cta_text', 'lf_questions'],
    bidding: ['bid_focus', 'target_cpa', 'target_roas', 'max_cpc', 'is_location', 'is_percent', 'new_customers'],
    settings: ['search_partners', 'display_network', 'location_mode', 'countries', 'geo_ids', 'location_option', 'languages', 'eu_political', 'audience_lists', 'sched_day', 'sched_start', 'sched_end',
        'tracking', 'url_suffix', 'param_key', 'param_value', 'ad_rotation', 'start_date', 'end_date'],
    aimax: ['ai_max', 'ai_text', 'ai_url'],
    ads: ['website', 'ad_group_name', 'keywords', 'match', 'path1', 'path2', 'headlines', 'descriptions', 'images', 'business_name', 'business_logo', 'sl_text', 'sl_url', 'sl_d1', 'sl_d2', 'callouts'],
    budget: ['budget', 'budget_type'],
};
export const stepOfField = (key) => Object.keys(FIELD_STEPS).find((s) => FIELD_STEPS[s].includes(key)) || 'review';

export const OBJECTIVES = [
    { value: 'sales', title: 'Sales', sub: 'Drive sales online, in app, by phone or in store' },
    { value: 'leads', title: 'Leads', sub: 'Get leads and other conversions by encouraging customers to take action' },
    { value: 'traffic', title: 'Website traffic', sub: 'Get the right people to visit your website' },
    { value: 'none', title: 'Create a campaign without guidance', sub: 'Choose a campaign type and settings yourself' },
];

/** Campaign types made in Google Ads itself (shown, not offered). */
export const OTHER_TYPES = [
    ['Performance Max', 'Reach audiences across all of Google with a single campaign'], ['Demand Gen', 'Run ads on YouTube, Gmail, Discover and more'],
    ['Video', 'Reach viewers on YouTube and get conversions'], ['Display', 'Reach potential customers across 3 million sites and apps with your creative'],
    ['Shopping', 'Promote your products from Merchant Center on Google Search with Shopping ads'],
];

export const FOCUS = { conversions: 'Conversions', conversion_value: 'Conversion value', clicks: 'Clicks', impression_share: 'Impression share' };
export const FOCUS_HELP = {
    conversions: 'Maximise conversions: Google bids to get you the most conversions for your budget.',
    conversion_value: 'Maximise conversion value: Google bids to get the most conversion value for your budget.',
    clicks: 'Maximise clicks: Google bids to get the most clicks for your budget.',
    impression_share: 'Target impression share: Google bids to show your ad in the chosen spot as often as you ask.',
};
export const IS_LOCATIONS = { anywhere: 'Anywhere on results page', top: 'Top of results page', absolute_top: 'Absolute top of results page' };
export const MATCH = { broad: 'Broad match', phrase: 'Phrase match', exact: 'Exact match' };
export const ROTATION = { optimize: 'Optimise: Prefer best performing ads', rotate: 'Do not optimise: Rotate ads indefinitely' };
export const EU = { yes: 'Yes, this campaign has EU political ads', no: "No, this campaign doesn't have EU political ads" };
export const LOCATION_OPTIONS = {
    presence_or_interest: ['Presence or interest', "People in, regularly in, or who've shown interest in your targeted locations (recommended)"],
    presence: ['Presence', 'People in or regularly in your targeted locations'],
};
/** Lead form questions Google offers besides name, email and phone (googleStore: CITY, COMPANY_NAME, JOB_TITLE). */
export const LEAD_FORM_QUESTIONS = ['CITY', 'COMPANY_NAME', 'JOB_TITLE'];
/** Ad schedule rows: whole groups of days, then each day (catalog.days). */
export const SCHEDULE_GROUPS = { ALL: 'All days', WEEKDAYS: 'Monday – Friday', WEEKEND: 'Saturday – Sunday' };

export const hourLabel = (h) => `${String(h).padStart(2, '0')}:00`;

/** The form's state, from a draft (old) when continuing one. */
export function googleState(data) {
    const o = data.old || null;
    const has = (k) => o && o[k] !== undefined && o[k] !== null;
    const today = data.today || new Date().toISOString().slice(0, 10);
    const heads = slots(o?.headlines, 15);
    const descs = slots(o?.descriptions, 4);
    const geoNames = json(o?.geo_labels);
    const sched = o?.sched_day ? list(o.sched_day).map((day, i) => ({ day, start: Number(list(o.sched_start)[i] ?? 0), end: Number(list(o.sched_end)[i] ?? 24) })) : [];
    const keys = slots(o?.param_key, 3);
    const values = slots(o?.param_value, 3);
    const sl = [slots(o?.sl_text, 4), slots(o?.sl_url, 4), slots(o?.sl_d1, 4), slots(o?.sl_d2, 4)];

    return {
        objective: str(o?.objective, 'leads'),
        goals: o ? list(o.goals) : ['website'],
        call_country: str(o?.call_country, 'AE'),
        call_phone: str(o?.call_phone),
        lf_business: str(o?.lf_business, (data.c?.name || '').slice(0, 25)),
        lf_headline: str(o?.lf_headline),
        lf_description: str(o?.lf_description),
        lf_questions: list(o?.lf_questions),
        lf_cta: str(o?.lf_cta, 'GET_QUOTE'),
        lf_cta_text: str(o?.lf_cta_text),
        lf_privacy: str(o?.lf_privacy),
        name: str(o?.name, `Leads-Search-${today.slice(2).replace(/-/g, '')}`),

        bid_focus: str(o?.bid_focus, 'conversions'),
        target_cpa: str(o?.target_cpa),
        target_roas: str(o?.target_roas),
        is_location: str(o?.is_location, 'top'),
        is_percent: str(o?.is_percent, '70'),
        max_cpc: str(o?.max_cpc),
        new_customers: bool(o?.new_customers),

        search_partners: o ? bool(o.search_partners) : true,
        display_network: bool(o?.display_network),
        location_mode: str(o?.location_mode, 'custom'),
        countries: list(o?.countries),
        geo: list(o?.geo_ids).map((id) => ({ id, name: geoNames[id] || `Location ${id}`, type: '' })),
        location_option: str(o?.location_option, 'presence_or_interest'),
        languages: has('languages') ? list(o.languages) : (o ? [] : ['1000']),
        eu_political: str(o?.eu_political, 'no'),
        audience_lists: list(o?.audience_lists),
        schedule: sched.length ? sched : [{ day: '', start: 0, end: 24 }],
        tracking: str(o?.tracking),
        url_suffix: str(o?.url_suffix),
        params: keys.map((key, i) => ({ key, value: values[i] })),
        ad_rotation: str(o?.ad_rotation, 'optimize'),
        start_date: str(o?.start_date, today) < today ? today : str(o?.start_date, today),
        end_date: str(o?.end_date),

        ai_max: bool(o?.ai_max),
        ai_text: o ? bool(o.ai_text) : true,
        ai_url: o ? bool(o.ai_url) : true,

        website: str(o?.website),
        ad_group_name: str(o?.ad_group_name, 'Ad group 1'),
        keywords: str(o?.keywords),
        match: str(o?.match, 'broad'),
        path1: str(o?.path1),
        path2: str(o?.path2),
        headlines: heads,
        headlinesShown: Math.max(7, heads.filter(Boolean).length + 1),
        descriptions: descs,
        descriptionsShown: Math.max(2, descs.filter(Boolean).length + 1),
        images: [],
        business_name: str(o?.business_name),
        business_logo: null,
        sitelinks: sl[0].map((text, i) => ({ text, url: sl[1][i], d1: sl[2][i], d2: sl[3][i] })),
        callouts: slots(o?.callouts, 4),

        budget_type: str(o?.budget_type, 'daily'),
        budget: str(o?.budget),
        start_now: bool(o?.start_now),
        confirm: false,
    };
}

/** What the builder sends: only the fields of the parts in use, like LeadSnap's form (hidden parts were disabled). */
export function googlePayload(f, accountId) {
    const goalsOn = f.objective !== 'none';
    const goal = (g) => goalsOn && f.goals.includes(g);
    const focus = f.bid_focus;
    const custom = f.location_mode === 'custom';

    return {
        account: accountId, flow: 'google', objective: f.objective, type: 'search', name: f.name,
        ...(goalsOn ? { goals: f.goals } : {}),
        ...(goal('calls') ? { call_country: f.call_country, call_phone: f.call_phone } : {}),
        ...(goal('lead_form') ? {
            lf_business: f.lf_business, lf_headline: f.lf_headline, lf_description: f.lf_description, lf_questions: f.lf_questions,
            lf_cta: f.lf_cta, lf_cta_text: f.lf_cta_text, lf_privacy: f.lf_privacy,
        } : {}),
        bid_focus: focus,
        ...(focus === 'conversions' ? { target_cpa: f.target_cpa } : {}),
        ...(focus === 'conversion_value' ? { target_roas: f.target_roas } : {}),
        ...(focus === 'impression_share' ? { is_location: f.is_location, is_percent: f.is_percent } : {}),
        ...(['clicks', 'impression_share'].includes(focus) ? { max_cpc: f.max_cpc } : {}),
        new_customers: f.new_customers, search_partners: f.search_partners, display_network: f.display_network,
        location_mode: f.location_mode,
        ...(custom ? { countries: f.countries, geo_ids: f.geo.map((g) => g.id) } : {}),
        geo_labels: JSON.stringify(Object.fromEntries(f.geo.map((g) => [g.id, g.name]))), // names of searched places, so a draft shows them again
        location_option: f.location_option, languages: f.languages, eu_political: f.eu_political, audience_lists: f.audience_lists,
        sched_day: f.schedule.map((r) => r.day), sched_start: f.schedule.map((r) => r.start), sched_end: f.schedule.map((r) => r.end),
        tracking: f.tracking, url_suffix: f.url_suffix, param_key: f.params.map((p) => p.key), param_value: f.params.map((p) => p.value),
        ad_rotation: f.ad_rotation, start_date: f.start_date, end_date: f.end_date,
        ai_max: f.ai_max, ...(f.ai_max ? { ai_text: f.ai_text, ai_url: f.ai_url } : {}),
        website: f.website, ad_group_name: f.ad_group_name, keywords: f.keywords, match: f.match, path1: f.path1, path2: f.path2,
        headlines: f.headlines, descriptions: f.descriptions, business_name: f.business_name,
        sl_text: f.sitelinks.map((s) => s.text), sl_url: f.sitelinks.map((s) => s.url), sl_d1: f.sitelinks.map((s) => s.d1), sl_d2: f.sitelinks.map((s) => s.d2),
        callouts: f.callouts,
        budget_type: f.budget_type, budget: f.budget, start_now: f.start_now, confirm: f.confirm,
    };
}
