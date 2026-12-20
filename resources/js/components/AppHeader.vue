<script setup lang="ts">
import type { Company } from '../company';
import AppIcon from './AppIcon.vue';
import CompanySearch from './CompanySearch.vue';
defineProps<{ view: 'dashboard' | 'compare' | 'disclosures' }>();
defineEmits<{ 'open-menu': []; select: [company: Company] }>();
</script>
<template>
    <header class="topbar">
        <div class="topbar-leading"><button class="icon-button menu-button" aria-label="메뉴 열기" @click="$emit('open-menu')"><AppIcon name="menu" /></button><span class="breadcrumb">워크스페이스 <AppIcon name="chevron" :size="14" /> <strong>{{ view === 'compare' ? '기업 비교' : view === 'disclosures' ? '공시정보' : '대시보드' }}</strong></span><span class="mobile-brand">Finance Insight</span></div>
        <div class="header-actions">
            <CompanySearch id="header-company" @select="$emit('select', $event)" />
            <span class="header-divider"></span><button class="login-button" disabled title="준비 중">로그인</button><button class="signup-button" disabled title="준비 중">회원가입</button>
        </div>
    </header>
</template>
