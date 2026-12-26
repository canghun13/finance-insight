//
import { createApp } from 'vue';
import App from './App.vue';
import { installBuildRecovery } from './buildRecovery';

installBuildRecovery();
createApp(App).mount('#app');
