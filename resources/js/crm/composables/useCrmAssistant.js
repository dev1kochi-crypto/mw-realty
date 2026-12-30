import { ref } from 'vue';

/** Whether the AI assistant's panel (CrmAssistant.vue) is open — shared, so a screen can close it when it would cover what it opens. */
const open = ref(false);

export function useCrmAssistant() {
    return { open };
}
