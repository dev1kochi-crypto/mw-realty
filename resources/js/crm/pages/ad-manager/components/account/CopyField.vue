<template>
    <div>
        <label class="small fw-semibold d-block" :for="id">{{ label }}</label>
        <div class="input-group input-group-sm">
            <input :id="id" class="form-control" readonly :value="value" @focus="$event.target.select()">
            <button type="button" class="btn portal-btn-ghost" :disabled="!value" @click="copy"><i class="fas fa-copy me-1" aria-hidden="true"></i>{{ copied ? 'Copied' : 'Copy' }}</button>
        </div>
    </div>
</template>

<script setup>
/** A read-only value (a webhook URL or key) with a Copy button. */
import { ref } from 'vue';

const props = defineProps({ label: { type: String, required: true }, value: { type: String, default: '' } });
const id = `am-copy-${Math.random().toString(36).slice(2, 9)}`;
const copied = ref(false);
function copy() {
    const done = () => { copied.value = true; setTimeout(() => { copied.value = false; }, 1500); };
    if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(props.value).then(done).catch(() => {});
    } else {
        const el = document.getElementById(id);
        el?.select();
        document.execCommand?.('copy');
        done();
    }
}
</script>
