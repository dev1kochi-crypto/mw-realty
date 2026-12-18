<template>
    <div class="am-b-search">
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-magnifying-glass"></i></span>
            <input v-model="q" type="search" class="form-control" :placeholder="placeholder" :aria-label="placeholder" autocomplete="off" data-skip-check>
        </div>
        <div class="am-b-ideas" aria-live="polite">
            <span v-if="note" class="text-muted small">{{ note }}</span>
            <button v-for="item in shown" :key="item[idKey]" type="button" class="am-b-idea" @click="add(item)">
                + {{ item.name }}<template v-if="item.type"> · {{ item.type }}</template>
            </button>
        </div>
    </div>
</template>

<script setup>
/**
 * LeadSnap's place / interest search: type 2+ letters, the platform's matches show as "+ name · type"
 * buttons; clicking one adds it (the parent keeps the chosen ones as chips). `endpoint` answers a plain
 * list ([{id|key, name, type}]) or {error}.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import http, { errorMessage } from '../../../../api/http';

const props = defineProps({
    endpoint: { type: String, required: true },
    placeholder: { type: String, default: 'Search' },
    idKey: { type: String, default: 'id' },
    // ids already chosen: not offered again
    picked: { type: Array, default: () => [] },
});
const emit = defineEmits(['add']);

const q = ref('');
const results = ref([]);
const note = ref('');
let timer = null;
let seq = 0;

const shown = computed(() => results.value.filter((x) => !props.picked.map(String).includes(String(x[props.idKey]))));

watch(q, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => search(value.trim()), 300);
});

async function search(term) {
    const id = ++seq;
    if (term.length < 2) {
        results.value = [];
        note.value = '';
        return;
    }
    note.value = 'Searching…';
    try {
        const res = await http.get(props.endpoint, { params: { q: term } });
        if (id !== seq) return;
        results.value = Array.isArray(res.data) ? res.data : [];
        note.value = results.value.length ? '' : 'Nothing found.';
    } catch (e) {
        if (id !== seq) return;
        results.value = [];
        note.value = e.response?.data?.error || errorMessage(e, 'Search failed.');
    }
}

function add(item) {
    emit('add', item);
    results.value = results.value.filter((x) => x !== item);
}

onBeforeUnmount(() => clearTimeout(timer));
</script>
