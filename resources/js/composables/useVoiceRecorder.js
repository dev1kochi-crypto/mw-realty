import { ref } from 'vue';

/**
 * Records one spoken turn from the mic for the chat widget and turns it into text on the server
 * (POST /chatbot/transcribe → Whisper). Works in every modern browser, unlike the browser's own
 * SpeechRecognition (missing in Firefox, silently failing in Brave / on networks that can't reach
 * Google). Stops by itself once the visitor goes quiet after talking, so a turn needs no tap.
 *
 * `level` (0–1) is the live mic volume, for the "it can hear me" meter.
 */
// RMS above this (and clearly above the room's noise) counts as talking. Kept low: laptop / headset
// mics with the browser's noise suppression often peak around 0.01–0.03 RMS for normal speech, and a
// higher bar meant the turn never registered as speech (stuck on "Listening…", nothing transcribed).
const MIN_SPEECH_LEVEL = 0.006;
const END_SILENCE_MS = 2000;   // quiet this long after talking = turn over (short pauses mid-sentence are fine)
const NO_SPEECH_MS = 8000;   // nothing said at all → give up on this turn
const MAX_TURN_MS = 30000;
const DEVICE_KEY = 'mw-chatbot-mic'; // the input that last delivered sound (see openMic)
const LIVE_INPUT_PEAK = 0.001;        // a working mic's room noise reaches this; a dead jack doesn't

export function useVoiceRecorder() {
    const supported = !!(navigator.mediaDevices?.getUserMedia && window.MediaRecorder);
    const recording = ref(false);
    const level = ref(0);

    let turn = 0; // goes up on every record() and abort(): a mic that opens for an older turn is closed again
    let cancelOpening = null; // set while the mic is opening: ends that turn at once
    let active = null; // { recorder, stream, context, frame, heard }

    function mimeType() {
        const types = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
        return types.find((t) => window.MediaRecorder.isTypeSupported?.(t)) || '';
    }

    /**
     * Resolves when the turn ends: `{ blob, quiet }` or `{ blob: null, error }` with error
     * 'not-allowed' | 'no-device' | 'no-signal' | 'unsupported' | 'failed'.
     * `quiet`: the volume check never picked up talking — the recording is still returned (a quiet
     * mic can sit below any threshold) so the server decides; '' back from it means silence.
     * 'no-signal': the mic delivered pure digital silence (muted / wrong Windows input device).
     * `{ blob: null, cancelled: true }`: aborted, restarted, or stopped before the mic was open.
     */
    async function record({ onStart } = {}) {
        if (!supported) return { blob: null, error: 'unsupported' };
        if (active) cleanup(true);
        cancelOpening?.();

        const mine = ++turn;
        const opening = openMic(() => mine !== turn);
        const opened = await Promise.race([opening, new Promise((resolve) => { cancelOpening = () => resolve(null); })]);
        if (mine !== turn) { // closed, stopped or restarted while the mic was opening: it is closed again once it opens
            opening.then(({ stream }) => stream?.getTracks().forEach((track) => track.stop())).catch(() => {});
            return { blob: null, cancelled: true };
        }
        cancelOpening = null;
        if (opened.error) return { blob: null, error: opened.error };
        const { stream } = opened;

        return new Promise(async (resolve) => {
            const type = mimeType();
            const recorder = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
            const parts = [];
            let spoke = false;
            const started = performance.now();
            let lastLoud = started;
            let noiseFloor = 0.003; // follows the quiet parts, so a noisy room doesn't count as talking
            let peak = 0;           // loudest moment — exactly 0 means the mic sends no signal at all
            let measured = false;   // the analyser produced real readings (its context was running)

            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            const context = AudioCtx ? new AudioCtx() : null;
            const analyser = context?.createAnalyser();
            const samples = analyser ? new Float32Array(analyser.fftSize = 1024) : null;
            if (context) context.createMediaStreamSource(stream).connect(analyser);

            active = {
                recorder, stream, context, frame: null,
                // The browser's own recognition hearing words also counts as talking (see heard()).
                heard: () => { spoke = true; lastLoud = performance.now(); },
            };

            const tick = () => {
                if (!active || active.recorder !== recorder) return;
                const now = performance.now();
                if (analyser) {
                    analyser.getFloatTimeDomainData(samples);
                    let sum = 0;
                    for (let i = 0; i < samples.length; i++) sum += samples[i] * samples[i];
                    const rms = Math.sqrt(sum / samples.length);
                    peak = Math.max(peak, rms);
                    if (context.state === 'running') measured = true;
                    level.value = Math.min(1, rms / 0.1);
                    const threshold = Math.max(MIN_SPEECH_LEVEL, noiseFloor * 2.5);
                    if (rms > threshold) {
                        spoke = true;
                        lastLoud = now;
                    } else {
                        noiseFloor = noiseFloor * 0.95 + rms * 0.05;
                    }
                    if ((spoke && now - lastLoud > END_SILENCE_MS) || (!spoke && now - started > NO_SPEECH_MS)) {
                        stop();
                        return;
                    }
                } else {
                    spoke = true; // can't measure volume — rely on the manual stop / max length
                }
                if (now - started > MAX_TURN_MS) {
                    stop();
                    return;
                }
                active.frame = requestAnimationFrame(tick);
            };

            recorder.ondataavailable = (e) => { if (e.data?.size) parts.push(e.data); };
            recorder.onstop = () => {
                if (active?.recorder === recorder) cleanup(false);
                if (mine !== turn) return resolve({ blob: null, cancelled: true });
                if (!parts.length) return resolve({ blob: null });
                if (!spoke && measured && peak === 0) return resolve({ blob: null, error: 'no-signal' });
                resolve({ blob: new Blob(parts, { type: recorder.mimeType || type || 'audio/webm' }), quiet: !spoke });
            };
            recorder.onerror = () => {
                cleanup(false);
                resolve({ blob: null, error: 'failed' });
            };

            recording.value = true;
            recorder.start();
            onStart?.();
            // A context that starts "suspended" (autoplay policy) feeds the analyser silence, so the
            // volume check would never hear the visitor — wait until it is actually running.
            try { await context?.resume?.(); } catch { /* measured stays false → server decides */ }
            if (active?.recorder === recorder) active.frame = requestAnimationFrame(tick);
        });
    }

    /**
     * Opens a mic that actually delivers sound. Laptops often list several inputs (an empty headset
     * jack, the built-in mic array, "Stereo Mix"…) and the browser's default can be one that sends
     * pure digital silence — every recording then reaches the server empty. So the default (or the
     * device that worked last time) is checked for any signal at all, and if it's dead the other
     * inputs are tried in turn; the one that works is remembered for next time.
     * `cancelled()`: true once the turn was aborted, so no further input is tried.
     * → `{ stream }` or `{ error }`.
     */
    async function openMic(cancelled = () => false) {
        const base = { echoCancellation: true, noiseSuppression: true, autoGainControl: true };
        const open = (deviceId) => navigator.mediaDevices.getUserMedia({ audio: deviceId ? { ...base, deviceId: { exact: deviceId } } : base });
        const failure = (e) => {
            const name = e?.name || '';
            console.warn('[chat voice] microphone could not be opened:', name, e?.message);
            return { error: name === 'NotAllowedError' || name === 'SecurityError' ? 'not-allowed' : (name === 'NotFoundError' ? 'no-device' : 'failed') };
        };

        let saved = null;
        try { saved = localStorage.getItem(DEVICE_KEY); } catch { /* storage blocked */ }

        // A busy device (NotReadableError / AbortError — e.g. still being released by the last turn
        // or another listener) usually frees up a moment later, so that's retried once.
        const openRetrying = async (deviceId) => {
            try {
                return await open(deviceId);
            } catch (e) {
                if (!['NotReadableError', 'AbortError', 'TrackStartError'].includes(e?.name)) throw e;
                await new Promise((r) => setTimeout(r, 400));
                return open(deviceId);
            }
        };

        let stream;
        try {
            stream = await openRetrying(saved);
        } catch (e) {
            if (!saved) return failure(e);
            try { localStorage.removeItem(DEVICE_KEY); } catch { /* ignore */ }
            try { stream = await openRetrying(null); } catch (e2) { return failure(e2); } // remembered mic gone
        }
        // A real mic picks up room noise (peak ≳ 0.001); an empty jack only ~1 bit of hiss (≈0.00003).
        const first = await peakLevel(stream);
        if (first >= LIVE_INPUT_PEAK || cancelled()) return { stream };

        // Looks dead — measure the other inputs (labels are available now that permission is granted)
        // and take the liveliest, as long as it's clearly livelier than this one.
        const tried = new Set(stream.getAudioTracks().map((t) => t.getSettings?.().deviceId).filter(Boolean));
        let devices = [];
        try { devices = await navigator.mediaDevices.enumerateDevices(); } catch { /* none to try */ }
        const others = devices.filter((d) => d.kind === 'audioinput'
            && !['default', 'communications'].includes(d.deviceId) && !tried.has(d.deviceId)
            && !/stereo mix|what u hear|loopback/i.test(d.label));

        let best = { stream, peak: first, deviceId: null };
        for (const device of others) {
            if (cancelled()) break;
            let candidate;
            try { candidate = await open(device.deviceId); } catch { continue; }
            const peak = await peakLevel(candidate);
            if (peak > best.peak * 10 && peak > 0.0003) {
                best.stream.getTracks().forEach((t) => t.stop());
                best = { stream: candidate, peak, deviceId: device.deviceId };
                if (peak >= LIVE_INPUT_PEAK) break;
            } else {
                candidate.getTracks().forEach((t) => t.stop());
            }
        }
        if (best.deviceId) {
            try { localStorage.setItem(DEVICE_KEY, best.deviceId); } catch { /* not remembered */ }
            return { stream: best.stream };
        }
        if (first === 0) {
            stream.getTracks().forEach((t) => t.stop());
            try { localStorage.removeItem(DEVICE_KEY); } catch { /* ignore */ }
            return { error: 'no-signal' };
        }
        return { stream }; // nothing better found — use it (maybe just a very quiet room)
    }

    /**
     * The loudest sample over a short listen (stops early once it's clearly a live input).
     * Infinity when it can't be measured (no Web Audio / the context won't start), so it's used as-is.
     */
    async function peakLevel(stream, listenMs = 1200) {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return Infinity;
        const context = new AudioCtx();
        try {
            try { await context.resume(); } catch { /* checked below */ }
            if (context.state !== 'running') return Infinity;
            const analyser = context.createAnalyser();
            const samples = new Float32Array(analyser.fftSize = 2048);
            context.createMediaStreamSource(stream).connect(analyser);
            let peak = 0;
            const until = performance.now() + listenMs;
            while (performance.now() < until && peak < LIVE_INPUT_PEAK) {
                await new Promise((r) => setTimeout(r, 50));
                analyser.getFloatTimeDomainData(samples);
                for (let i = 0; i < samples.length; i++) peak = Math.max(peak, Math.abs(samples[i]));
            }
            return peak;
        } finally {
            context.close?.();
        }
    }

    /** Something else (the browser's SpeechRecognition) heard words — treat as talking right now. */
    function heard() {
        active?.heard?.();
    }

    /** Ends the turn now and keeps what was said (it's still transcribed). Mic not open yet: nothing was said, the turn is cancelled. */
    function stop() {
        if (cancelOpening) return abort();
        if (active?.recorder.state === 'recording') active.recorder.stop();
    }

    /** Ends the turn now and throws the recording away. */
    function abort() {
        turn++;
        cancelOpening?.();
        cancelOpening = null;
        if (!active) return;
        if (active.recorder.state === 'recording') active.recorder.stop();
        else cleanup(false);
    }

    function cleanup(stopRecorder) {
        if (!active) return;
        const { recorder, stream, context, frame } = active;
        if (stopRecorder && recorder.state === 'recording') {
            recorder.stop();
            return;
        }
        cancelAnimationFrame(frame);
        stream.getTracks().forEach((t) => t.stop());
        context?.close?.();
        active = null;
        recording.value = false;
        level.value = 0;
    }

    /**
     * `lang`: the chat language's speech locale ("ar-AE") or code — sent as a hint. Throws on failure.
     * `post`: how to send it (the CRM passes its own client; the site uses window.axios).
     */
    async function transcribe(blob, lang = null, post = (url, form) => window.axios.post(url, form)) {
        const form = new FormData();
        const wav = await toWav(blob);
        if (wav) {
            form.append('audio', wav, 'speech.wav');
        } else {
            const ext = (blob.type.split('/')[1] || 'webm').split(';')[0];
            form.append('audio', blob, `speech.${ext}`);
        }
        if (lang) form.append('language', String(lang).slice(0, 2));
        const { data } = await post('/chatbot/transcribe', form);
        return (data?.text || '').trim();
    }

    /**
     * Re-encodes the recording as 16 kHz mono WAV: browsers record WebM/Opus, which not every
     * speech model accepts (Gemini doesn't list it and can hang on it), while WAV works everywhere.
     * ~32 KB per second, so a 30 s turn stays under 1 MB. Null if the browser can't decode it.
     */
    async function toWav(blob) {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return null;
        const context = new AudioCtx();
        try {
            const decoded = await context.decodeAudioData(await blob.arrayBuffer());
            const rate = 16000;
            const length = Math.ceil(decoded.duration * rate);
            const offline = new OfflineAudioContext(1, length, rate);
            const source = offline.createBufferSource();
            source.buffer = decoded;
            source.connect(offline.destination);
            source.start();
            const samples = (await offline.startRendering()).getChannelData(0);

            const buffer = new ArrayBuffer(44 + samples.length * 2);
            const view = new DataView(buffer);
            const text = (offset, s) => { for (let i = 0; i < s.length; i++) view.setUint8(offset + i, s.charCodeAt(i)); };
            text(0, 'RIFF');
            view.setUint32(4, 36 + samples.length * 2, true);
            text(8, 'WAVE');
            text(12, 'fmt ');
            view.setUint32(16, 16, true);
            view.setUint16(20, 1, true);        // PCM
            view.setUint16(22, 1, true);        // mono
            view.setUint32(24, rate, true);
            view.setUint32(28, rate * 2, true); // byte rate
            view.setUint16(32, 2, true);        // block align
            view.setUint16(34, 16, true);       // bits per sample
            text(36, 'data');
            view.setUint32(40, samples.length * 2, true);
            for (let i = 0; i < samples.length; i++) {
                const s = Math.max(-1, Math.min(1, samples[i]));
                view.setInt16(44 + i * 2, s < 0 ? s * 0x8000 : s * 0x7fff, true);
            }
            return new Blob([buffer], { type: 'audio/wav' });
        } catch {
            return null;
        } finally {
            context.close?.();
        }
    }

    return { supported, recording, level, record, stop, abort, heard, transcribe };
}
