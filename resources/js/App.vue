<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppSidebar from './components/AppSidebar.vue';
import AppHeader from './components/AppHeader.vue';
import DashboardView from './components/DashboardView.vue';
import ComparisonView from './components/ComparisonView.vue';
import DisclosuresView from './components/DisclosuresView.vue';
import WatchlistView from './components/WatchlistView.vue';
import CompanyDirectoryView from './components/CompanyDirectoryView.vue';
import FinancialScreenerView from './components/FinancialScreenerView.vue';
import type { Company } from './company';
import AuthDialog from './components/AuthDialog.vue';
import AccountView from './components/AccountView.vue';
import AdminView from './components/AdminView.vue';
import EmailVerificationView from './components/EmailVerificationView.vue';
import PasswordResetView from './components/PasswordResetView.vue';
import { useAuth } from './useAuth';
import { useWatchlist } from './useWatchlist';
const { user, checking, notice, submit, logout, refresh, account } = useAuth();
const watchlist = useWatchlist(user, refresh);
const { companies: watchedCompanies, loading: watchLoading, loaded: watchLoaded, error: watchError, pending: watchPending, reload: reloadWatchlist, toggle: toggleWatchlist } = watchlist;
const authMode = ref<'login' | 'register' | null>(null);
const resetUrl = new URL(window.location.href);
const resetPassword = ref(resetUrl.searchParams.get('view') === 'reset-password' ? { token: resetUrl.searchParams.get('token') ?? '', email: resetUrl.searchParams.get('email') ?? '' } : null);
if (resetPassword.value) {
    resetUrl.searchParams.delete('token'); resetUrl.searchParams.delete('email'); resetUrl.searchParams.delete('view');
    history.replaceState(history.state, '', resetUrl);
}
const loggingOut = ref(false);
async function doLogout() { if (loggingOut.value) return; loggingOut.value = true; try { await logout(); } finally { loggingOut.value = false; } }
const menuOpen = ref(false);
function closeMenu() {
    if (!menuOpen.value) return;
    menuOpen.value = false;
    void nextTick(() => document.querySelector<HTMLButtonElement>('.menu-button')?.focus());
}
function trapMenuFocus(event: KeyboardEvent) {
    if (!menuOpen.value) return;
    const links = Array.from(document.querySelectorAll<HTMLElement>('.sidebar a[href], .sidebar button:not([disabled])'));
    const first = links[0];
    const last = links[links.length - 1];
    if (!first || !last) return;
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
}
const selectedCompany = ref<Company | null>(null);
const view = ref<'dashboard' | 'compare' | 'disclosures' | 'watchlist' | 'companies' | 'screener' | 'account' | 'admin'>('dashboard');
function restoreCompany() {
    const params = new URL(window.location.href).searchParams;
    view.value = params.get('view') === 'compare' ? 'compare' : params.get('view') === 'disclosures' ? 'disclosures' : params.get('view') === 'watchlist' ? 'watchlist' : params.get('view') === 'companies' ? 'companies' : params.get('view') === 'screener' ? 'screener' : params.get('view') === 'account' ? 'account' : params.get('view') === 'admin' ? 'admin' : 'dashboard';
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
    if (menuOpen.value) { menuOpen.value = false; void nextTick(() => document.getElementById('main-content')?.focus()); }
}
function navigate(next: 'dashboard' | 'compare' | 'disclosures' | 'watchlist' | 'companies' | 'screener' | 'account' | 'admin') {
    resetPassword.value = null;
    const url = new URL(window.location.href);
    if (next !== 'dashboard') url.searchParams.set('view', next); else url.searchParams.delete('view');
    history.pushState({}, '', url);
    view.value = next;
    if (menuOpen.value) { menuOpen.value = false; void nextTick(() => document.getElementById('main-content')?.focus()); }
}
onMounted(() => {
    const url = new URL(window.location.href);
    if (url.searchParams.get('email_verified') === '1') {
        notice.value = '이메일 인증이 완료되었습니다.';
        url.searchParams.delete('email_verified');
        history.replaceState(history.state, '', url);
    }
    restoreCompany(); window.addEventListener('popstate', restoreCompany);
});
onBeforeUnmount(() => window.removeEventListener('popstate', restoreCompany));
watch(menuOpen, (open) => {
    document.body.classList.toggle('menu-open', open);
    if (open) void nextTick(() => document.querySelector<HTMLButtonElement>('.sidebar-close')?.focus());
});
</script>
<template>
    <div class="app-shell" @keydown.esc="closeMenu" @keydown.tab="trapMenuFocus">
        <a class="skip-link" href="#main-content">본문으로 건너뛰기</a>
        <button v-if="menuOpen" class="sidebar-backdrop" aria-label="메뉴 닫기" @click="closeMenu"></button>
        <AppSidebar :open="menuOpen" :view="view" @close="closeMenu" @navigate="navigate" />
        <div class="main-shell"><AppHeader :view="view" :menu-open="menuOpen" :user="user" :checking="checking" :logging-out="loggingOut" @open-menu="menuOpen = true" @select="selectCompany" @auth="authMode = $event" @logout="doLogout" @account="navigate('account')" @admin="navigate('admin')" /><div v-if="notice" class="auth-notice" role="status">{{ notice }} <button type="button" @click="notice = ''">닫기</button></div><main id="main-content" class="main-content" tabindex="-1"><PasswordResetView v-if="resetPassword" :token="resetPassword.token" :email="resetPassword.email" /><EmailVerificationView v-else-if="user?.verification_pending && view !== 'account'" :email="user.email" /><DashboardView v-else-if="view === 'dashboard'" :selected-company="selectedCompany" :authenticated="!!user" :auth-checking="checking" :watch-loaded="watchLoaded" :watch-loading="watchLoading" :watched="watchedCompanies.some(c => c.corp_code === selectedCompany?.corp_code)" :watch-pending="watchPending.includes(selectedCompany?.corp_code ?? '')" :watch-error="watchError" @watch-toggle="selectedCompany && toggleWatchlist(selectedCompany, watchedCompanies.some(c => c.corp_code === selectedCompany?.corp_code))" @watch-retry="reloadWatchlist" @login="authMode = 'login'" @disclosures="navigate('disclosures')" /><ComparisonView v-else-if="view === 'compare'" :user-id="user?.id ?? null" @login="authMode = 'login'" /><CompanyDirectoryView v-else-if="view === 'companies'" :authenticated="!!user" :auth-checking="checking" :watched-companies="watchedCompanies" :watch-loaded="watchLoaded" :watch-loading="watchLoading" :watch-pending="watchPending" :watch-error="watchError" @select="selectCompany" @login="authMode = 'login'" @toggle="toggleWatchlist" @watch-retry="reloadWatchlist" /><FinancialScreenerView v-else-if="view === 'screener'" :user-id="user?.id ?? null" :authenticated="!!user" :auth-checking="checking" :watched-companies="watchedCompanies" :watch-loaded="watchLoaded" :watch-loading="watchLoading" :watch-pending="watchPending" :watch-error="watchError" @select="selectCompany" @login="authMode = 'login'" @toggle="toggleWatchlist" @watch-retry="reloadWatchlist" /><WatchlistView v-else-if="view === 'watchlist'" :authenticated="!!user" :user-id="user?.id ?? null" :ready="watchLoaded" :checking="checking" :companies="watchedCompanies" :loading="watchLoading" :error="watchError" :pending="watchPending" @login="authMode = 'login'" @select="selectCompany" @remove="toggleWatchlist($event, true)" @retry="reloadWatchlist" /><AdminView v-else-if="view === 'admin'" :user="user" :checking="checking" @refresh-auth="refresh" /><AccountView v-else-if="view === 'account'" :user="user" :checking="checking" :account="account" @login="authMode = 'login'" @deleted="navigate('dashboard'); notice = '회원 탈퇴가 완료되었습니다.'" /><DisclosuresView v-else :initial-company="selectedCompany" /><footer class="footer"><span>© Finance Insight</span><span>더 나은 투자 판단을 위한 시작</span></footer></main></div>
        <AuthDialog v-if="authMode" :initial-mode="authMode" :submit="submit" @close="authMode = null" />
    </div>
</template>
