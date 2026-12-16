<template>
    <button ref="el" type="button" class="mw-cmp"
            :class="{ 'mw-cmp--pill': standalone, 'mw-cmp--lg': large, 'is-on': on, 'is-pop': pop }"
            :aria-pressed="String(on)" :aria-label="label" :title="standalone ? null : label"
            @click.stop.prevent="onClick">
        <!-- Property page: a checkbox ("Compare" ticked once added). -->
        <span v-if="standalone" class="mw-cmp__box" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
        </span>
        <!-- Cards: comparison icon, two opposite half-arrows (colours in compare.css). -->
        <svg v-else class="mw-cmp__ic" viewBox="0 0 512 512" aria-hidden="true" fill="none" stroke="currentColor"
             stroke-width="34" stroke-linecap="round" stroke-linejoin="round">
            <path d="M48 192h416L336 64" />
            <path d="M464 320H48l128 128" />
        </svg>
        <span v-if="standalone" class="mw-cmp__lbl">{{ on ? t('compare.added', 'Comparing') : t('compare.add', 'Compare') }}</span>
        <template v-else>
            <span class="mw-cmp__tip">{{ label }}</span>
            <span v-if="on" class="mw-cmp__n">{{ items.length }}</span>
        </template>
    </button>
</template>

<script setup>
import { computed, ref } from 'vue';
import { useCompare } from '../../composables/useCompare';
import { useStaticText } from '../../composables/useStaticText';

/**
 * "Compare" button — adds the property to the compare tray.
 * On a card: a round button on the photo, under the save (heart) button, in the same size and colours as
 * that card's heart (see compare.css); hover shows "Add to compare", once added it turns navy with the
 * count. `standalone` (the property page): a labelled pill.
 * Icon: inline SVG (two opposite half-arrows), always white.
 */
const props = defineProps({
    property: { type: Object, required: true }, // { slug, name, image | images }
    large: { type: Boolean, default: false },
    standalone: { type: Boolean, default: false },
});

const { t } = useStaticText();
const { items, has, toggle } = useCompare();

const on = computed(() => has(props.property.slug));
const label = computed(() => (on.value ? t('compare.remove', 'Remove from compare') : t('compare.add_long', 'Add to compare')));

const el = ref(null);
const pop = ref(false);
const reduce = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

// The photo flies from the button down to the compare tray.
function flyToTray() {
    const src = props.property.image || props.property.images?.[0];
    if (reduce || !src || !el.value?.animate) return;
    const r = el.value.getBoundingClientRect();
    const x0 = r.left + r.width / 2 - 26;
    const y0 = r.top + r.height / 2 - 26;
    const tray = document.querySelector('.mw-compare-tray__item--empty, .mw-compare-tray__inner');
    const tr = tray?.getBoundingClientRect();
    const x1 = tr ? tr.left + Math.min(tr.width, 60) / 2 - 26 : window.innerWidth / 2 - 26;
    const y1 = tr ? tr.top + tr.height / 2 - 26 : window.innerHeight - 70;
    const fly = document.createElement('img');
    fly.src = src;
    fly.alt = '';
    fly.className = 'mw-compare-fly';
    document.body.appendChild(fly);
    fly.animate([
        { transform: `translate(${x0}px, ${y0}px) scale(0.3)`, opacity: 0 },
        { transform: `translate(${x0}px, ${y0 - 40}px) scale(1.15)`, opacity: 1, offset: 0.2 },
        { transform: `translate(${(x0 + x1) / 2}px, ${Math.min(y0, y1) - 90}px) scale(1) rotate(8deg)`, opacity: 1, offset: 0.55 },
        { transform: `translate(${x1}px, ${y1}px) scale(0.6)`, opacity: 0.9 },
    ], { duration: 950, easing: 'cubic-bezier(.45,.05,.35,1)', fill: 'forwards' }).onfinish = () => fly.remove();
}

function onClick() {
    const adding = !on.value;
    const ok = toggle(props.property);
    pop.value = false;
    requestAnimationFrame(() => { pop.value = true; });
    window.setTimeout(() => { pop.value = false; }, 600);
    if (adding && ok) flyToTray();
}
</script>
