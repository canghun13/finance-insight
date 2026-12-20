<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppSidebar from './components/AppSidebar.vue';
import AppHeader from './components/AppHeader.vue';
import DashboardView from './components/DashboardView.vue';
import ComparisonView from './components/ComparisonView.vue';
import DisclosuresView from './components/DisclosuresView.vue';
import type { Company } from './company';
import AuthDialog from './components/AuthDialog.vue';
import { useAuth } from './useAuth';
const { user, checking, notice, submit, logout } = useAuth();
const authMode = ref<'login' | 'register' | null>(null);
const loggingOut = ref(false);
async function doLogout() { if (loggingOut.value) return; loggingOut.value = true; try { await logout(); } finally { loggingOut.value = false; } }
const menuOpen = ref(false);
const selectedCompany = ref<Company | null>(null);
const view = ref<'dashboard' | 'compare' | 'disclosures'>('dashboard');
function restoreCompany() {
    const params = new URL(window.location.href).searchParams;
    view.value = params.get('view') === 'compare' ? 'compare' : params.get('view') === 'disclosures' ? 'disclosures' : 'dashboard';
    const code = params.get('company');
    selectedCompany.value = code && /^\d{8}$/.test(code) ? { corp_code: code, corp_name: code, stock_code: '' } : null;
}
function selectCompany(company: Company) {
    const url = new URL(window.location.href);
    url.searchParams.set('company', company.corp_code);
    url.searchParams.delete('view');
    history.pushState({}, '', url);
    selectedCompany.value = company;
    view.value = 'dashboard';
}
function navigate(next: 'dashboard' | 'compare' | 'disclosures') {
    const url = new URL(window.location.href);
    if (next !== 'dashboard') url.searchParams.set('view', next); else url.searchParams.delete('view');
    history.pushState({}, '', url);
    view.value = next; menuOpen.value = false;
}
onMounted(() => { restoreCompany(); window.addEventListener('popstate', restoreCompany); });
onBeforeUnmount(() => window.removeEventListener('popstate', restoreCompany));
watch(menuOpen, (open) => { document.body.classList.toggle('menu-open', open); });
</script>
<template>
    <div class="app-shell" @keydown.esc="menuOpen = false">
        <a class="skip-link" href="#main-content">본문으로 건너뛰기</a>
        <button v-if="menuOpen" class="sidebar-backdrop" aria-label="메뉴 닫기" @click="menuOpen = false"></button>
        <AppSidebar :open="menuOpen" :view="view" @close="menuOpen = false" @navigate="navigate" />
        <div class="main-shell"><AppHeader :view="view" :user="user" :checking="checking" :logging-out="loggingOut" @open-menu="menuOpen = true" @select="selectCompany" @auth="authMode = $event" @logout="doLogout" /><div v-if="notice" class="auth-notice" role="status">{{ notice }} <button type="button" @click="notice = ''">닫기</button></div><main id="main-content" class="main-content" tabindex="-1"><DashboardView v-if="view === 'dashboard'" :selected-company="selectedCompany" @disclosures="navigate('disclosures')" /><ComparisonView v-else-if="view === 'compare'" /><DisclosuresView v-else :initial-company="selectedCompany" /><footer class="footer"><span>© Finance Insight</span><span>더 나은 투자 판단을 위한 시작</span></footer></main></div>
        <AuthDialog v-if="authMode" :initial-mode="authMode" :submit="submit" @close="authMode = null" />
    </div>
</template>
