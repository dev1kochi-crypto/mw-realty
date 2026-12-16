import { ref } from 'vue';

/**
 * Where the Noor chat panel (NoorShell) is shown: null = its usual place (full height on the right);
 * an element = moved inside that element instead (e.g. the home banner card after "Ask AI").
 * The conversation is the same either way — only the panel moves. Module-level, so NoorShell and the
 * page share it. Closing the chat puts it back (NoorShell clears the target).
 */
const embedTarget = ref(null);

export function useChatEmbed() {
    return {
        embedTarget,
        embedIn: (el) => { embedTarget.value = el || null; },
        unembed: () => { embedTarget.value = null; },
    };
}
