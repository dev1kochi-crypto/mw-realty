/**
 * The Meta builder's own choices and state (LeadSnap's ads_campaign_create_meta.blade.php + ads-meta-builder.js).
 * Objectives, conversion locations and performance goals come from catalog.meta_objectives; countries and
 * lead form questions from the catalog. The values below are the ones AdCampaignController::metaStore accepts.
 */
import { bool, json, list, str } from './builder';

export const OBJECTIVE_NAMES = { awareness: 'Awareness', traffic: 'Traffic', engagement: 'Engagement', leads: 'Leads', sales: 'Sales' };
export const LOCATION_LABELS = { instant_forms: 'Instant forms', website: 'Website', none: 'On your ad' };
export const SPECIAL_CATEGORIES = {
    FINANCIAL_PRODUCTS_SERVICES: 'Financial products and services', EMPLOYMENT: 'Employment', HOUSING: 'Housing', ISSUES_ELECTIONS_POLITICS: 'Social issues, elections or politics',
};
export const BID_STRATEGIES = { LOWEST_COST_WITHOUT_CAP: 'Highest volume', COST_CAP: 'Cost per result goal', LOWEST_COST_WITH_BID_CAP: 'Bid cap' };
export const BID_HELP = {
    LOWEST_COST_WITHOUT_CAP: 'Meta will aim to spend your entire budget and get the most results using the highest-volume bid strategy. If keeping the average cost per result around a certain amount is important, choose a cost per result goal.',
    COST_CAP: 'Meta aims to keep the average cost per result around this amount.',
    LOWEST_COST_WITH_BID_CAP: 'Meta will not bid more than this amount in any auction.',
};
export const GENDERS = { all: 'All genders', men: 'Men', women: 'Women' };
export const PLATFORMS = { facebook: 'Facebook', instagram: 'Instagram', messenger: 'Messenger', audience_network: 'Audience Network' };
export const CTAS = {
    LEARN_MORE: 'Learn more', SIGN_UP: 'Sign up', APPLY_NOW: 'Apply now', GET_QUOTE: 'Get quote', CONTACT_US: 'Contact us', DOWNLOAD: 'Download',
    SUBSCRIBE: 'Subscribe', BOOK_TRAVEL: 'Book now', SHOP_NOW: 'Shop now', ORDER_NOW: 'Order now', GET_OFFER: 'Get offer',
};

/** The objective key of an existing campaign, from its objective words ("Outcome leads" → leads). */
export const objectiveFor = (words) => Object.keys(OBJECTIVE_NAMES).find((k) => String(words || '').toLowerCase().includes(k)) || 'leads';

/** Where a field the server refused lives: the start card or a level of the tree. */
const FIELD_LEVELS = {
    campaign: ['campaign_name', 'target_campaign', 'objective', 'special_categories', 'cbo', 'budget_type', 'budget'],
    adset: ['adset_name', 'adset_mode', 'target_adset', 'conversion_location', 'performance_goal', 'pixel_id', 'bid_strategy', 'bid_amount', 'adset_budget_type', 'adset_budget',
        'start_time', 'end_time', 'countries', 'regions', 'cities', 'age_min', 'age_max', 'gender', 'interests', 'custom_audiences', 'advantage_audience', 'placements', 'platforms'],
};
export const levelOfField = (key) => Object.keys(FIELD_LEVELS).find((l) => FIELD_LEVELS[l].includes(key)) || 'ad';

/** The form's state, from a draft (old) when continuing one. */
export function metaState(data, catalog) {
    const o = data.old || null;
    const labels = json(o?.picked_labels);
    const named = (ids, kind) => list(ids).map((key) => ({ key, name: labels[key] || key, type: '', kind }));
    const known = catalog.countries || {};
    const countries = o ? list(o.countries) : ['AE'];
    const pixel = data.pixels?.[0]?.id || '';

    return {
        mode: str(o?.mode, 'new'),
        campaign_name: str(o?.campaign_name),
        target_campaign: str(o?.target_campaign),
        adset_mode: str(o?.adset_mode, 'create'),
        adset_name: str(o?.adset_name),
        target_adset: str(o?.target_adset),
        ad_name: str(o?.ad_name),

        objective: str(o?.objective, 'leads'),
        special_categories: list(o?.special_categories),
        cbo: o ? bool(o.cbo) : true,
        budget_type: str(o?.budget_type, 'daily'),
        budget: str(o?.budget),

        conversion_location: str(o?.conversion_location, 'instant_forms'),
        pixel_id: str(o?.pixel_id, pixel),
        performance_goal: str(o?.performance_goal),
        bid_strategy: str(o?.bid_strategy, 'LOWEST_COST_WITHOUT_CAP'),
        bid_amount: str(o?.bid_amount),
        adset_budget_type: str(o?.adset_budget_type, 'daily'),
        adset_budget: str(o?.adset_budget),
        start_time: str(o?.start_time, data.now || ''),
        end_time: str(o?.end_time),
        countries: countries.filter((iso) => known[iso]),
        places: [
            ...countries.filter((iso) => !known[iso]).map((key) => ({ key, name: labels[key] || key, type: 'Country', kind: 'country' })),
            ...named(o?.regions, 'region'), ...named(o?.cities, 'city'),
        ],
        custom_audiences: list(o?.custom_audiences),
        age_min: Number(str(o?.age_min, '18')),
        age_max: Number(str(o?.age_max, '65')),
        gender: str(o?.gender, 'all'),
        advantage_audience: o ? bool(o.advantage_audience) : true,
        interests: named(o?.interests, 'interest'),
        placements: str(o?.placements, 'advantage'),
        platforms: o ? list(o.platforms) : ['facebook', 'instagram'],

        page_id: str(o?.page_id, data.pages?.[0]?.id || ''),
        instagram_id: str(o?.instagram_id),
        multi_advertiser: o ? bool(o.multi_advertiser) : true,
        image: null,
        primary_text: str(o?.primary_text),
        headline: str(o?.headline),
        description: str(o?.description),
        cta: str(o?.cta, 'SIGN_UP'),
        destination: str(o?.destination, 'instant_form'),
        website: str(o?.website),
        form_mode: str(o?.form_mode, 'new'),
        form_id: str(o?.form_id),
        form_name: str(o?.form_name),
        higher_intent: str(o?.higher_intent, '0'),
        intro_headline: str(o?.intro_headline),
        intro_text: str(o?.intro_text),
        questions: list(o?.questions),
        privacy_url: str(o?.privacy_url),
        thanks_title: str(o?.thanks_title),
        thanks_body: str(o?.thanks_body),
        thanks_button: str(o?.thanks_button),
        track_website: bool(o?.track_website),
        track_pixel: str(o?.track_pixel, pixel),
        url_tags: str(o?.url_tags),
        start_now: bool(o?.start_now),
        confirm: false,
    };
}

/**
 * What the builder sends: only the fields of the parts in use (LeadSnap disabled the hidden ones). `s` holds the
 * derived switches (newAdset, cboOn, existingCbo, pixelShown, hasPixels).
 */
export function metaPayload(f, s, accountId) {
    const existing = f.mode === 'existing';
    const form = f.destination === 'instant_form';
    const kindName = (p) => ({ country: 'countries', region: 'regions', city: 'cities' }[p.kind] || 'regions');
    const places = (name) => f.places.filter((p) => kindName(p) === name).map((p) => p.key);

    return {
        account: accountId, flow: 'meta', existing_cbo: s.existingCbo, mode: f.mode, ad_name: f.ad_name, objective: f.objective,
        ...(existing ? { target_campaign: f.target_campaign, adset_mode: f.adset_mode } : {
            campaign_name: f.campaign_name, special_categories: f.special_categories, cbo: f.cbo,
            ...(f.cbo ? { budget_type: f.budget_type, budget: f.budget } : {}),
        }),
        ...(existing && f.adset_mode === 'existing' ? { target_adset: f.target_adset } : {}),
        bid_strategy: f.bid_strategy, // always sent: the server asks for it even when the ad goes into an existing ad set
        ...(s.newAdset ? {
            adset_name: f.adset_name, conversion_location: f.conversion_location, performance_goal: f.performance_goal,
            ...(s.pixelShown && s.hasPixels ? { pixel_id: f.pixel_id } : {}),
            ...(f.bid_strategy !== 'LOWEST_COST_WITHOUT_CAP' ? { bid_amount: f.bid_amount } : {}),
            ...(!s.cboOn ? { adset_budget_type: f.adset_budget_type, adset_budget: f.adset_budget } : {}),
            start_time: f.start_time, end_time: f.end_time,
            countries: [...f.countries, ...places('countries')], regions: places('regions'), cities: places('cities'),
            custom_audiences: f.custom_audiences, age_min: f.age_min, age_max: f.age_max, gender: f.gender,
            advantage_audience: f.advantage_audience, interests: f.interests.map((i) => i.key), placements: f.placements,
            ...(f.placements === 'manual' ? { platforms: f.platforms } : {}),
        } : {}),
        page_id: f.page_id, instagram_id: f.instagram_id, multi_advertiser: f.multi_advertiser,
        primary_text: f.primary_text, headline: f.headline, description: f.description, cta: f.cta, destination: f.destination, website: f.website,
        ...(form ? { form_mode: f.form_mode } : {}),
        ...(form && f.form_mode === 'existing' ? { form_id: f.form_id } : {}),
        ...(form && f.form_mode === 'new' ? {
            form_name: f.form_name, higher_intent: f.higher_intent, intro_headline: f.intro_headline, intro_text: f.intro_text, questions: f.questions,
            privacy_url: f.privacy_url, thanks_title: f.thanks_title, thanks_body: f.thanks_body, thanks_button: f.thanks_button,
        } : {}),
        ...(s.hasPixels ? { track_website: f.track_website } : {}),
        ...(s.hasPixels && f.track_website ? { track_pixel: f.track_pixel } : {}),
        url_tags: f.url_tags, start_now: f.start_now, confirm: f.confirm,
        // names of searched places and interests, so a draft shows them again
        picked_labels: JSON.stringify(Object.fromEntries([...f.places, ...f.interests].map((p) => [p.key, p.name]))),
    };
}
