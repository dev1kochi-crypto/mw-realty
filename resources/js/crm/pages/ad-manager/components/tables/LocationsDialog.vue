<template>
    <CrmModal :open="open" :title="exclude ? 'Exclude locations' : 'Add locations'" @close="$emit('close')">
        <form id="am-dlg-loc" class="am-form" @submit.prevent="save">
            <div class="am-f">
                <label for="loc-q">Search for a country, region or city</label>
                <input id="loc-q" v-model="term" type="search" class="form-control form-control-sm" placeholder="e.g. Dubai, Kerala, Ontario" autocomplete="off"
                       aria-describedby="loc-hint" aria-controls="loc-results" @input="search">
                <p id="loc-hint" class="am-muted small mb-0">Tick each place to {{ exclude ? 'exclude' : 'target' }}. Your ticks are kept while you search again.</p>
                <div id="loc-results" class="am-picklist" aria-live="polite">
                    <span v-if="searching" class="am-muted small">Searching…</span>
                    <span v-else-if="searchError" class="am-err">{{ searchError }}</span>
                    <span v-else-if="term.trim().length >= 2 && searched && !results.length" class="am-muted small">No places match.</span>
                    <label v-for="g in results" :key="g.id">
                        <input type="checkbox" :checked="!!picked[g.id]" @change="toggle(g, $event.target.checked)">
                        {{ g.name }}<template v-if="g.type"> · {{ g.type }}</template>
                    </label>
                </div>
                <div v-if="pickedList.length" class="am-picked">
                    <label v-for="g in pickedList" :key="g.id">
                        <input type="checkbox" checked @change="toggle(g, $event.target.checked)"> {{ g.name }}<template v-if="g.type"> · {{ g.type }}</template>
                    </label>
                </div>
                <p v-if="errors.geo_ids" class="am-err">{{ errors.geo_ids }}</p>
            </div>
            <CampaignPick v-model="campaignIds" :campaigns="data.campaignChoices" :error="errors.campaign_ids" />
            <p v-if="error && !Object.keys(errors).length" class="am-err" role="alert">{{ error }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn btn-sm portal-btn-ghost" @click="$emit('close')">Cancel</button>
            <button type="submit" form="am-dlg-loc" class="btn btn-sm btn-primary" :disabled="busy">{{ exclude ? 'Exclude' : 'Add locations' }}</button>
        </template>
    </CrmModal>
</template>

<script setup>
/**
 * LeadSnap's ads/_dialog_locations: Locations > Add / Exclude. Search any country, region or city (Google's place list), tick
 * results (kept aside while searching again), choose campaigns.
 */
import { computed, reactive, ref, watch } from 'vue';
import http, { errorMessage } from '../../../../api/http';
import CrmModal from '../../../../components/CrmModal.vue';
import CampaignPick from './CampaignPick.vue';
import { useSubmit } from './tableUtils';

const props = defineProps({
    open: { type: Boolean, default: false },
    account: { type: Object, required: true },
    data: { type: Object, required: true },
    level: { type: String, required: true },
});
const emit = defineEmits(['close', 'done']);

const exclude = computed(() => props.level === 'location_exclusions');
const { busy, errors, error, submit, reset } = useSubmit();
const term = ref('');
const results = ref([]);
const searching = ref(false);
const searched = ref(false);
const searchError = ref('');
const picked = reactive({});
const campaignIds = ref([]);
const pickedList = computed(() => Object.values(picked).filter((g) => !results.value.some((r) => r.id === g.id)));

watch(() => props.open, (o) => {
    if (!o) return;
    reset();
    term.value = '';
    results.value = [];
    searched.value = false;
    searchError.value = '';
    Object.keys(picked).forEach((k) => delete picked[k]);
    campaignIds.value = props.data.campaignId ? [String(props.data.campaignId)] : [];
}, { immediate: true });

function toggle(g, on) {
    if (on) picked[g.id] = g;
    else delete picked[g.id];
}

let timer = null;
let ctrl = null;
function search() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        const q = term.value.trim();
        searchError.value = '';
        if (q.length < 2) { results.value = []; searched.value = false; return; }
        ctrl?.abort();
        ctrl = new AbortController();
        searching.value = true;
        try {
            const res = await http.get(`/ad-manager/accounts/${props.account.id}/geo-suggest`, { params: { q }, signal: ctrl.signal });
            results.value = (Array.isArray(res.data) ? res.data : []).map((g) => ({ ...g, id: String(g.id) }));
            searched.value = true;
            searching.value = false;
        } catch (e) {
            if (e.name === 'CanceledError' || e.code === 'ERR_CANCELED') return;
            searchError.value = e.response?.data?.error || errorMessage(e, 'Search failed.');
            searching.value = false;
        }
    }, 300);
}

async function save() {
    if (await submit('post', `/ad-manager/accounts/${props.account.id}/${props.level}/add`, { geo_ids: Object.keys(picked), campaign_ids: campaignIds.value })) emit('done');
}
</script>
