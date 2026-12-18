<template>
    <div class="am-mc-level">
        <section class="portal-card am-bsec am-mc-name">
            <h3>Campaign name</h3>
            <div class="am-mc-row am-mc-row--plain"><p>{{ s.names.campaign }}</p><button type="button" class="am-b-linkbtn" @click="$emit('back')">Change</button></div>
        </section>

        <section v-if="f.mode === 'new'" class="portal-card am-bsec">
            <h3>Buying type</h3>
            <select class="form-select am-b-w320" disabled aria-label="Buying type"><option>Auction</option></select>
        </section>

        <section class="portal-card am-bsec">
            <h3>Campaign objective</h3>
            <div class="am-b-tiles am-mc-objectives" :class="{ 'is-locked': f.mode === 'existing' }">
                <label v-for="k in objectives" :key="k" class="am-b-tile">
                    <input v-model="f.objective" type="radio" name="objective" :value="k"><span><strong>{{ OBJECTIVE_NAMES[k] || k }}</strong></span>
                </label>
                <label class="am-b-tile is-off"><input type="radio" disabled><span><strong>App promotion</strong><small>Create in Ads Manager</small></span></label>
            </div>
            <p v-if="f.mode === 'existing'" class="am-b-help">The objective comes from the campaign you chose.</p>
            <div v-if="ctx.err('objective')" class="invalid-feedback d-block">{{ ctx.err('objective') }}</div>
        </section>

        <template v-if="f.mode === 'new'">
            <section class="portal-card am-bsec">
                <h3>Special Ad Categories</h3>
                <p class="am-b-help">Declare if your ads are related to financial products and services, employment, housing, or social issues, elections or politics. Requirements differ by country.</p>
                <div class="am-b-pick">
                    <label v-for="(t, k) in SPECIAL_CATEGORIES" :key="k"><input v-model="f.special_categories" class="form-check-input" type="checkbox" :value="k"> {{ t }}</label>
                </div>
            </section>

            <section class="portal-card am-bsec">
                <div class="am-mc-row"><h3 class="am-mc-h3-plain">Advantage+ campaign budget</h3>
                    <label class="am-mc-switch"><input v-model="f.cbo" type="checkbox"><span aria-hidden="true"></span><span class="visually-hidden">Advantage+ campaign budget</span></label></div>
                <p class="am-b-help">Meta distributes your budget across ad sets to get more results. With it off, each ad set has its own budget.</p>
                <div v-if="f.cbo" class="d-grid gap-2">
                    <div class="am-mc-pair">
                        <select v-model="f.budget_type" class="form-select" aria-label="Budget type"><option value="daily">Daily budget</option><option value="lifetime">Lifetime budget</option></select>
                        <div class="input-group">
                            <span v-if="ctx.cur" class="input-group-text">{{ ctx.cur }}</span>
                            <input v-model="f.budget" type="number" min="1" step="0.01" class="form-control" required aria-label="Campaign budget" :class="{ 'is-invalid': ctx.err('budget') }">
                        </div>
                    </div>
                    <div v-if="ctx.err('budget', 'budget_type')" class="invalid-feedback d-block">{{ ctx.err('budget', 'budget_type') }}</div>
                    <p class="am-b-help">{{ s.budgetHelp(f.budget_type, f.budget) }}</p>
                </div>
            </section>
        </template>
    </div>
</template>

<script setup>
/** Meta builder, Campaign level: objective (catalog.meta_objectives), special ad categories, Advantage+ campaign budget. */
import { computed } from 'vue';
import { OBJECTIVE_NAMES, SPECIAL_CATEGORIES } from './meta';

const props = defineProps({ f: { type: Object, required: true }, s: { type: Object, required: true }, ctx: { type: Object, required: true } });
defineEmits(['back']);

const objectives = computed(() => Object.keys(props.ctx.catalog.meta_objectives || {}));
</script>
