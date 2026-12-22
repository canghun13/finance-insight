<script setup lang="ts">
import type { Company } from '../company';
import AppIcon from './AppIcon.vue';
import CompanySearch from './CompanySearch.vue';
import type { AuthUser } from '../auth';
defineProps<{ view: 'dashboard' | 'compare' | 'disclosures' | 'watchlist' | 'companies' | 'screener' | 'account' | 'admin'; user: AuthUser | null; checking: boolean; loggingOut: boolean }>();
defineEmits<{ 'open-menu': []; select: [company: Company]; auth: [mode: 'login' | 'register']; logout: []; account: []; admin: [] }>();
</script>
<template>
    <header class="topbar">
        <div class="topbar-leading"><button class="icon-button menu-button" aria-label="메뉴 열기" @click="$emit('open-menu')"><AppIcon name="menu" /></button><span class="breadcrumb">워크스페이스 <AppIcon name="chevron" :size="14" /> <strong>{{ view === 'compare' ? '기업 비교' : view === 'disclosures' ? '공시정보' : view === 'watchlist' ? '관심기업' : view === 'companies' ? '기업 검색' : view === 'screener' ? '재무 스크리너' : view === 'account' ? '계정 관리' : '대시보드' }}</strong></span><span class="mobile-brand">Finance Insight</span></div>
        <div class="header-actions">
            <CompanySearch id="header-company" @select="$emit('select', $event)" />
            <span class="header-divider"></span><span v-if="checking" class="auth-checking" role="status">확인 중</span><template v-else-if="user"><button v-if="user.is_admin" class="account-link" @click="$emit('admin')">관리자</button><button class="account-link auth-user" @click="$emit('account')">{{ user.name }}님 · 계정 관리</button><button class="login-button" :disabled="loggingOut" @click="$emit('logout')">{{ loggingOut ? '처리 중…' : '로그아웃' }}</button></template><template v-else><button class="login-button" @click="$emit('auth', 'login')">로그인</button><button class="signup-button" @click="$emit('auth', 'register')">회원가입</button></template>
        </div>
    </header>
</template>
