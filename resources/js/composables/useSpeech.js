import { ref } from 'vue';

/**
 * Browser-native voice I/O for the chat widget — Web Speech API (SpeechRecognition for mic
 * input, SpeechSynthesis for reading replies aloud). Both are free and run entirely client-side,
 * no server round-trip and no effect on the AI token cost of a conversation. Not universally
 * supported (notably Firefox lacks SpeechRecognition), so every export is feature-detected and
 * the caller decides whether to show the corresponding button at all.
 *
 * Used two ways: the input row's mic (dictate into the text box) and read-aloud toggle, and the
 * hands-free voice chat mode, which also needs the live (interim) transcript and to know when
 * listening / speaking has finished so it can take the next turn.
 */
export function useSpeech() {
    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    const recognitionSupported = !!SpeechRecognition;
    const synthesisSupported = 'speechSynthesis' in window;

    const listening = ref(false);
    const speaking = ref(false);
    let recognition = null;
    // Bumped on every speak()/cancelSpeech() so callbacks from a cancelled utterance (Chrome fires
    // `end`/`error` for those too) never start the next turn.
    let speechRun = 0;

    /**
     * `lang`: BCP-47 locale to listen for (the chat language's), else the page's language.
     * `options.onInterim(text)` gets the words so far while the visitor is still talking;
     * `options.onEnd({ heard, error })` runs once listening stops for any reason.
     */
    function startListening(onResult, lang = null, options = {}) {
        if (!recognitionSupported || listening.value) return;

        let heard = false;
        let error = null;
        recognition = new SpeechRecognition();
        recognition.lang = lang || document.documentElement.lang || 'en-US';
        recognition.interimResults = !!options.onInterim;
        // Default: stops by itself after a pause (that pause is "my turn is over"). `options.continuous`
        // keeps it going through pauses — used when the recorder decides when the turn ends.
        recognition.continuous = !!options.continuous;
        recognition.maxAlternatives = 1;

        recognition.onresult = (event) => {
            let finalText = '';
            let interimText = '';
            for (let i = event.resultIndex; i < event.results.length; i++) {
                const piece = event.results[i][0]?.transcript || '';
                event.results[i].isFinal ? (finalText += piece) : (interimText += piece);
            }
            if (interimText && options.onInterim) options.onInterim(interimText);
            if (finalText.trim()) {
                heard = true;
                onResult(finalText.trim());
            }
        };
        recognition.onerror = (event) => { error = event.error || 'error'; };
        recognition.onend = () => {
            listening.value = false;
            recognition = null;
            options.onEnd?.({ heard, error });
        };

        listening.value = true;
        try {
            recognition.start();
        } catch {
            listening.value = false;
            recognition = null;
            options.onEnd?.({ heard: false, error: 'start-failed' });
        }
    }

    function stopListening() {
        recognition?.stop();
        listening.value = false;
    }

    /** Drops the current recognition without delivering what was heard (and without onEnd). */
    function abortListening() {
        if (recognition) {
            recognition.onresult = null;
            recognition.onend = null;
            recognition.abort();
            recognition = null;
        }
        listening.value = false;
    }

    /** Markdown, links and emoji read out loud sound wrong ("asterisk asterisk…"). */
    function speakable(text) {
        return String(text)
            .replace(/https?:\/\/\S+/g, '')
            .replace(/[*_#`>~|]+/g, ' ')
            .replace(/\[(.*?)\]\(.*?\)/g, '$1')
            .replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}\u{FE0F}]/gu, '')
            .replace(/\s+/g, ' ')
            .trim();
    }

    /**
     * Sentence-sized pieces: Chrome silently stops an utterance after ~15 seconds, so a long reply
     * read as one would be cut off mid-way.
     */
    function chunks(text, max = 200) {
        const sentences = text.match(/[^.!?؟。\n]+[.!?؟。]*\s*/g) || [text];
        const out = [];
        let current = '';
        for (const sentence of sentences) {
            if ((current + sentence).length > max && current) {
                out.push(current.trim());
                current = '';
            }
            current += sentence;
        }
        if (current.trim()) out.push(current.trim());
        return out;
    }

    /** The installed voice that best matches the locale ("ar-AE" → any "ar-*" voice if needed). */
    function voiceFor(lang) {
        if (!lang) return null;
        const voices = window.speechSynthesis.getVoices();
        const lower = lang.toLowerCase();
        const base = lower.split('-')[0];
        return voices.find((v) => v.lang.toLowerCase() === lower)
            || voices.find((v) => v.lang.toLowerCase().replace('_', '-').startsWith(base))
            || null;
    }

    /** `options.onEnd()` runs once the whole text has been read (not when it is cancelled). */
    function speak(text, lang = null, options = {}) {
        if (!synthesisSupported) return;
        window.speechSynthesis.cancel(); // don't let replies queue up and read out of order
        const run = ++speechRun;
        const clean = speakable(text || '');
        if (!clean) {
            speaking.value = false;
            options.onEnd?.();
            return;
        }

        const pieces = chunks(clean);
        const voice = voiceFor(lang);
        speaking.value = true;
        pieces.forEach((piece, index) => {
            const utterance = new SpeechSynthesisUtterance(piece);
            if (lang) utterance.lang = lang; // picks a voice for the chat language, not the browser's default
            if (voice) utterance.voice = voice;
            utterance.rate = 1;
            if (index === pieces.length - 1) {
                const finish = () => {
                    if (run !== speechRun) return;
                    speaking.value = false;
                    options.onEnd?.();
                };
                utterance.onend = finish;
                utterance.onerror = finish;
            }
            window.speechSynthesis.speak(utterance);
        });
    }

    function cancelSpeech() {
        speechRun++;
        speaking.value = false;
        if (synthesisSupported) window.speechSynthesis.cancel();
    }

    // Chrome loads its voice list asynchronously; touching it early makes voiceFor() work on the first reply.
    if (synthesisSupported) window.speechSynthesis.getVoices();

    return {
        recognitionSupported,
        synthesisSupported,
        listening,
        speaking,
        startListening,
        stopListening,
        abortListening,
        speak,
        cancelSpeech,
    };
}
