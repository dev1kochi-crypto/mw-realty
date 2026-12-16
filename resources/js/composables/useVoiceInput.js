import { ref } from 'vue';
import { useSpeech } from './useSpeech';
import { useVoiceRecorder } from './useVoiceRecorder';

/**
 * One spoken question for the assistant: records the mic (written down on the server, POST
 * /chatbot/transcribe), with the browser's own recognition alongside to show the words live.
 * `listen({ onPreview })` resolves `{ text, error }` once they stop talking (or `stop()` is called).
 * Same hearing as the chat widget, for the other assistant layouts (NoorShell).
 */
export function useVoiceInput(language) {
    const { recognitionSupported, synthesisSupported, startListening, stopListening, abortListening, speak, cancelSpeech } = useSpeech();
    const recorder = useVoiceRecorder();
    const supported = recorder.supported || recognitionSupported;
    const listening = ref(false);
    const transcribing = ref(false);

    async function hear(onPreview) {
        const locale = language()?.speech;
        if (!recorder.supported) {
            return new Promise((resolve) => {
                let heard = '';
                startListening((final) => { heard = final; onPreview(final); }, locale, {
                    onInterim: onPreview,
                    onEnd: ({ error }) => resolve({ text: heard, error: heard ? null : error }),
                });
            });
        }
        let preview = '';
        const live = () => {
            if (!recognitionSupported) return;
            startListening((final) => { recorder.heard(); preview = `${preview} ${final}`.trim(); onPreview(preview); }, locale, {
                onInterim: (words) => { recorder.heard(); onPreview(`${preview} ${words}`.trim()); },
                continuous: true,
            });
        };
        const { blob, error } = await recorder.record({ onStart: live });
        abortListening();
        if (error) return { text: preview, error: preview ? null : error };
        if (!blob) return { text: preview, error: null };
        transcribing.value = true;
        let text = '';
        try { text = await recorder.transcribe(blob, language()?.code || locale); } catch { /* live text instead */ }
        transcribing.value = false;
        return { text: text || preview, error: null };
    }

    async function listen({ onPreview = () => {} } = {}) {
        cancelSpeech();
        listening.value = true;
        try {
            return await hear(onPreview);
        } finally {
            listening.value = false;
        }
    }

    function stop() {
        recorder.stop();
        stopListening();
    }

    function abort() {
        if (listening.value) { recorder.abort(); abortListening(); listening.value = false; }
        cancelSpeech();
    }

    function say(text) {
        if (synthesisSupported && text) speak(text, language()?.speech);
    }

    return { supported, listening, transcribing, level: recorder.level, listen, stop, abort, say };
}
