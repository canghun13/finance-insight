<script setup lang="ts">
import type { Company } from '../company';
import AppIcon from './AppIcon.vue';
import CompanySearch from './CompanySearch.vue';
import type { AuthUser } from '../auth';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
const accountMenu = ref<HTMLDetailsElement | null>(null);
const headerRoot = ref<HTMLElement | null>(null);
const searchOpen = ref(false);
function toggleSearch() { if (accountMenu.value) accountMenu.value.open = false; searchOpen.value = !searchOpen.value; if (searchOpen.value) void nextTick(() => document.getElementById('header-company-search')?.focus()); }
function closeAccountMenu() { if (accountMenu.value) { accountMenu.value.open = false; accountMenu.value.querySelector('summary')?.focus(); } }
function onOutside(event: PointerEvent) { if (!headerRoot.value?.contains(event.target as Node)) { searchOpen.value = false; if (accountMenu.value) accountMenu.value.open = false; } }
function onEscape(event: KeyboardEvent) { if (event.key === 'Escape' && searchOpen.value) { searchOpen.value = false; void nextTick(() => headerRoot.value?.querySelector<HTMLButtonElement>('.mobile-search-toggle')?.focus()); } }
onMounted(() => document.addEventListener('pointerdown', onOutside));
onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside));
defineProps<{ view: 'dashboard' | 'compare' | 'disclosures' | 'watchlist' | 'companies' | 'screener' | 'account' | 'admin'; user: AuthUser | null; checking: boolean; loggingOut: boolean; menuOpen: boolean }>();
defineEmits<{ 'open-menu': []; select: [company: Company]; auth: [mode: 'login' | 'register']; logout: []; account: []; admin: [] }>();
</script>
<template>
    <header ref="headerRoot" class="topbar" @keydown.esc.capture="onEscape">
        <div class="topbar-leading"><button class="icon-button menu-button" aria-label="메뉴 열기" aria-controls="main-navigation" :aria-expanded="menuOpen" @click="$emit('open-menu')"><AppIcon name="menu" /></button><span class="breadcrumb">워크스페이스 <AppIcon name="chevron" :size="14" /> <strong>{{ view === 'compare' ? '기업 비교' : view === 'disclosures' ? '공시정보' : view === 'watchlist' ? '관심기업' : view === 'companies' ? '기업 검색' : view === 'screener' ? '재무 스크리너' : view === 'account' ? '계정 관리' : view === 'admin' ? '관리자 센터' : '대시보드' }}</strong></span><span class="mobile-brand">Finance Insight</span></div>
        <div class="header-actions">
            <button type="button" class="icon-button mobile-search-toggle" :aria-label="searchOpen ? '검색 닫기' : '기업 검색 열기'" :aria-expanded="searchOpen" aria-controls="mobile-header-search" @click="toggleSearch"><AppIcon :name="searchOpen ? 'close' : 'search'" /></button><div id="mobile-header-search" class="header-search" :class="{ 'is-open': searchOpen }"><CompanySearch id="header-company" @select="searchOpen = false; $emit('select', $event)" /></div>
            <span class="header-divider"></span><span v-if="checking" class="auth-checking" role="status">확인 중</span><template v-else-if="user"><div class="desktop-account"><button v-if="user.is_admin" class="account-link" @click="$emit('admin')">관리자</button><button class="account-link auth-user" @click="$emit('account')">{{ user.name }}님 · 계정 관리</button><button class="login-button" :disabled="loggingOut" @click="$emit('logout')">{{ loggingOut ? '처리 중…' : '로그아웃' }}</button></div></template><template v-else><div class="desktop-account"><button class="login-button" @click="$emit('auth', 'login')">로그인</button><button class="signup-button" @click="$emit('auth', 'register')">회원가입</button></div></template><details v-if="!checking" ref="accountMenu" class="mobile-account" @toggle="searchOpen = false" @keydown.esc.stop="closeAccountMenu"><summary aria-label="계정 메뉴"><AppIcon name="user" /></summary><div class="account-dropdown"><template v-if="user"><button v-if="user.is_admin" @click="closeAccountMenu(); $emit('admin')">관리자</button><button @click="closeAccountMenu(); $emit('account')">계정 관리</button><button :disabled="loggingOut" @click="closeAccountMenu(); $emit('logout')">{{ loggingOut ? '처리 중…' : '로그아웃' }}</button></template><template v-else><button @click="closeAccountMenu(); $emit('auth', 'login')">로그인</button><button @click="closeAccountMenu(); $emit('auth', 'register')">회원가입</button></template></div></details>
        </div>
    </header>
</template>
