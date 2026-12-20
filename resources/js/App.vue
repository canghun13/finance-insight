<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppSidebar from './components/AppSidebar.vue';
import AppHeader from './components/AppHeader.vue';
import DashboardView from './components/DashboardView.vue';
import type { Company } from './company';
const menuOpen = ref(false);
const selectedCompany = ref<Company | null>(null);
function restoreCompany() {
    const code = new URL(window.location.href).searchParams.get('company');
    selectedCompany.value = code && /^\d{8}$/.test(code) ? { corp_code: code, corp_name: code, stock_code: '' } : null;
}
function selectCompany(company: Company) {
    const url = new URL(window.location.href);
    url.searchParams.set('company', company.corp_code);
    history.pushState({}, '', url);
    selectedCompany.value = company;
}
onMounted(() => { restoreCompany(); window.addEventListener('popstate', restoreCompany); });
onBeforeUnmount(() => window.removeEventListener('popstate', restoreCompany));
watch(menuOpen, (open) => { document.body.classList.toggle('menu-open', open); });
</script>
<template>
    <div class="app-shell" @keydown.esc="menuOpen = false">
        <a class="skip-link" href="#main-content">본문으로 건너뛰기</a>
        <button v-if="menuOpen" class="sidebar-backdrop" aria-label="메뉴 닫기" @click="menuOpen = false"></button>
        <AppSidebar :open="menuOpen" @close="menuOpen = false" />
        <div class="main-shell"><AppHeader @open-menu="menuOpen = true" @select="selectCompany" /><main id="main-content" class="main-content" tabindex="-1"><DashboardView :selected-company="selectedCompany" /><footer class="footer"><span>© Finance Insight</span><span>더 나은 투자 판단을 위한 시작</span></footer></main></div>
    </div>
</template>
