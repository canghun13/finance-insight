<script setup lang="ts">
import { ref } from 'vue';
import AppIcon from './AppIcon.vue';
defineEmits<{ 'open-menu': [] }>();
const query = ref('');
const notice = ref('');
function search() { notice.value = query.value.trim() ? '기업 검색 기능을 준비하고 있습니다.' : '기업명 또는 종목코드를 입력해 주세요.'; }
</script>
<template>
    <header class="topbar"><div class="topbar-leading"><button class="icon-button menu-button" aria-label="메뉴 열기" @click="$emit('open-menu')"><AppIcon name="menu" /></button><span class="breadcrumb">워크스페이스 <AppIcon name="chevron" :size="14" /> <strong>대시보드</strong></span><span class="mobile-brand">Finance Insight</span></div><div class="header-actions"><form class="search-box" role="search" @submit.prevent="search"><AppIcon name="search" :size="18" /><label class="sr-only" for="company-search">기업명 또는 종목코드 검색</label><input id="company-search" v-model="query" placeholder="기업명 또는 종목코드 검색" autocomplete="off"><button type="submit" class="search-submit">검색</button></form><span class="header-divider"></span><button class="login-button" disabled title="준비 중">로그인</button><button class="signup-button" disabled title="준비 중">회원가입</button></div><p v-if="notice" class="search-notice" role="status">{{ notice }}</p></header>
</template>
