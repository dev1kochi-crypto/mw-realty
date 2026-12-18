import './bootstrap';
import { createApp } from 'vue';
import HoneyField from './components/HoneyField.vue';
import App from './App.vue';
import router from './router';
import { installVisitorTracking } from './composables/useVisitorTracking';
import { vTrackImpression } from './composables/useListingImpressions';
import { vAiGuide } from './composables/useGuide';

installVisitorTracking(router);

createApp(App).component('HoneyField', HoneyField).use(router).directive('track-impression', vTrackImpression).directive('ai-guide', vAiGuide).mount('#app');
