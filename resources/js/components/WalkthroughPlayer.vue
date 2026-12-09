<template>
    <div ref="root" class="wt-player" :class="{ 'is-playing': playing, 'is-started': started }" @click="toggle">
        <video v-for="(slot, i) in slots" :key="i" :ref="(el) => (videos[i] = el)" class="wt-player-video" :class="{ 'is-front': front === i }"
               muted playsinline preload="auto" :poster="i === 0 ? poster : undefined"
               @timeupdate="onTime(i)" @ended="onEnded(i)" @error="onError(i)"></video>

        <div v-if="failed" class="wt-player-cover wt-player-failed" @click.stop>
            <img v-if="poster" :src="poster" alt="">
            <div class="wt-player-cover-text"><slot name="error">The video could not be loaded.</slot></div>
        </div>

        <div v-if="!started" class="wt-player-cover">
            <img v-if="poster" :src="poster" alt="">
            <button type="button" class="wt-player-play" :aria-label="label"><svg viewBox="0 0 24 24" width="1em" height="1em" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z"/></svg></button>
            <div class="wt-player-cover-text"><slot name="cover">{{ label }}</slot></div>
        </div>

        <div class="wt-player-bar" @click.stop>
            <button type="button" class="wt-player-btn" :aria-label="playing ? 'Pause' : 'Play'" @click="toggle">
                <template v-if="playing"><svg viewBox="0 0 24 24" width="1em" height="1em" fill="currentColor" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/></svg></template><template v-else><svg viewBox="0 0 24 24" width="1em" height="1em" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z"/></svg></template>
            </button>
            <div class="wt-player-scenes">
                <span v-for="(c, i) in clips" :key="i" class="wt-player-scene" :class="{ 'is-done': i < current }">
                    <span v-if="i === current" class="wt-player-scene-fill" :style="{ width: sceneProgress + '%' }"></span>
                </span>
            </div>
            <button type="button" class="wt-player-btn" aria-label="Full screen" @click="fullscreen"><svg viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
        </div>
    </div>
</template>

<script setup>
/**
 * Plays a cinematic walkthrough: the clips (each ending on the photo the next one starts from) back
 * to back as one film. Two stacked <video>s take turns — the next clip is preloaded and starts just
 * before the current one ends, then a short cross-fade hides the hand-over. Loops; silent.
 */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    clips: { type: Array, default: () => [] },
    poster: { type: String, default: '' },
    label: { type: String, default: 'Play the walkthrough' },
    autoplay: { type: Boolean, default: false }, // start (muted) when scrolled into view
});
const emit = defineEmits(['started']);

const root = ref(null);
const videos = [];
const slots = [0, 1];
const front = ref(0);
const current = ref(0);
const playing = ref(false);
const started = ref(false);
const sceneProgress = ref(0);
const failed = ref(false); // a clip would not load (missing file / network)
let handing = false;
let observer = null;

function load(slot, index) {
    const v = videos[slot];
    if (!v || !props.clips.length) return;
    const src = props.clips[index % props.clips.length];
    if (v.getAttribute('src') !== src) {
        v.setAttribute('src', src);
        v.load();
    }
}

function play() {
    if (!props.clips.length) return;
    if (!started.value) {
        started.value = true;
        emit('started');
        load(front.value, current.value);
        load(1 - front.value, current.value + 1);
    }
    videos[front.value]?.play().then(() => (playing.value = true)).catch(() => (playing.value = false));
}
function pause() {
    videos.forEach((v) => v?.pause());
    playing.value = false;
}
function toggle() {
    playing.value ? pause() : play();
}

function onTime(slot) {
    if (slot !== front.value) return;
    const v = videos[slot];
    if (!v?.duration) return;
    sceneProgress.value = Math.min(100, (v.currentTime / v.duration) * 100);
    // Hand over a moment early so there is no frozen frame between clips.
    if (!handing && props.clips.length > 1 && v.duration - v.currentTime < 0.3) handOver();
}
function onError(slot) {
    // Only a clip that has a source counts (removeAttribute('src') on reset fires no error worth showing).
    if (!videos[slot]?.getAttribute('src')) return;
    failed.value = true;
    pause();
}
function onEnded(slot) {
    if (slot === front.value) {
        if (props.clips.length > 1) handOver();
        else { videos[slot].currentTime = 0; videos[slot].play(); }
    }
}
function handOver() {
    handing = true;
    const next = 1 - front.value;
    const v = videos[next];
    v.currentTime = 0;
    v.play().catch(() => {});
    const old = front.value;
    front.value = next;
    current.value = (current.value + 1) % props.clips.length;
    sceneProgress.value = 0;
    setTimeout(() => {
        videos[old]?.pause();
        load(old, current.value + 1); // preload the one after
        handing = false;
    }, 450);
}

function fullscreen() {
    const el = root.value;
    if (document.fullscreenElement) document.exitFullscreen?.();
    else (el.requestFullscreen || el.webkitRequestFullscreen)?.call(el);
}

watch(() => props.clips, () => {
    pause();
    started.value = false;
    failed.value = false;
    current.value = 0;
    front.value = 0;
    videos.forEach((v) => v?.removeAttribute('src'));
});

onMounted(() => {
    if (!props.autoplay || !('IntersectionObserver' in window)) return;
    observer = new IntersectionObserver(([entry]) => {
        if (entry.isIntersecting && entry.intersectionRatio > 0.6) play();
        else if (playing.value) pause();
    }, { threshold: [0, 0.6] });
    observer.observe(root.value);
});
onBeforeUnmount(() => {
    observer?.disconnect();
    pause();
});

defineExpose({ play, pause });
</script>

<style scoped>
.wt-player { position: relative; aspect-ratio: 16 / 9; background: #0b1020; border-radius: 14px; overflow: hidden; cursor: pointer; isolation: isolate; }
.wt-player:fullscreen { border-radius: 0; }
.wt-player-video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transition: opacity .4s ease; }
.wt-player-video.is-front { opacity: 1; z-index: 1; }
.wt-player-cover { position: absolute; inset: 0; z-index: 3; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .75rem; color: #fff; background: rgba(8, 12, 28, .35); }
.wt-player-cover img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; z-index: -1; filter: saturate(1.05); }
.wt-player-play { width: 68px; height: 68px; border-radius: 50%; border: none; background: rgba(255, 255, 255, .95); color: #14142b; font-size: 1.6rem; padding-left: 4px; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 0 0 10px rgba(255, 255, 255, .22), 0 10px 30px rgba(0, 0, 0, .35); animation: wt-pulse 2.2s ease-in-out infinite; }
.wt-player-failed { cursor: default; background: rgba(8, 12, 28, .7); }
.wt-player-cover-text { font-weight: 700; letter-spacing: .02em; text-shadow: 0 2px 10px rgba(0, 0, 0, .5); }
.wt-player-bar { position: absolute; left: 0; right: 0; bottom: 0; z-index: 4; display: flex; align-items: center; gap: .6rem; padding: .55rem .7rem; background: linear-gradient(to top, rgba(0, 0, 0, .6), transparent); opacity: 0; transition: opacity .25s; }
.wt-player.is-started .wt-player-bar { opacity: 1; }
.wt-player.is-playing:not(:hover) .wt-player-bar { opacity: 0; }
.wt-player-btn { border: none; background: transparent; color: #fff; width: 30px; height: 30px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 1rem; }
.wt-player-btn:hover { background: rgba(255, 255, 255, .18); }
.wt-player-scenes { flex: 1; display: flex; gap: 4px; }
.wt-player-scene { position: relative; flex: 1; height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .3); overflow: hidden; }
.wt-player-scene.is-done { background: #fff; }
.wt-player-scene-fill { position: absolute; inset: 0 auto 0 0; background: #fff; transition: width .25s linear; }
@keyframes wt-pulse { 50% { box-shadow: 0 0 0 16px rgba(255, 255, 255, .1), 0 10px 30px rgba(0, 0, 0, .35); } }
@media (prefers-reduced-motion: reduce) { .wt-player-play { animation: none; } }
</style>
