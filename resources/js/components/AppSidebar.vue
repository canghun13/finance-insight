<script setup lang="ts">
import AppIcon, { type IconName } from './AppIcon.vue';
type View = 'dashboard' | 'compare' | 'disclosures' | 'watchlist' | 'companies' | 'screener' | 'account' | 'admin';
defineProps<{ open: boolean; view: View }>();
defineEmits<{ close: []; navigate: [view: View] }>();
const items: { label: string; icon: IconName; view?: View }[] = [
    { label: '대시보드', icon: 'dashboard', view: 'dashboard' }, { label: '기업 검색', icon: 'search', view: 'companies' }, { label: '재무 스크리너', icon: 'chart', view: 'screener' }, { label: '기업 비교', icon: 'compare', view: 'compare' }, { label: '관심기업', icon: 'star', view: 'watchlist' }, { label: '공시정보', icon: 'document', view: 'disclosures' },
];
</script>
<template>
    <aside class="sidebar" :class="{ 'is-open': open }">
        <div class="brand-row"><a class="brand" href="./" aria-label="Finance Insight 홈"><span class="brand-mark"><AppIcon name="chart" :size="19" /></span><span><strong>Finance Insight</strong><small>기업을 읽는 새로운 기준</small></span></a><button class="icon-button sidebar-close" aria-label="메뉴 닫기" @click="$emit('close')"><AppIcon name="close" /></button></div>
        <div class="nav-label">MENU</div><nav id="main-navigation" aria-label="주 메뉴" class="side-nav"><template v-for="item in items" :key="item.label"><a v-if="item.view" :href="item.view === 'dashboard' ? '?' : `?view=${item.view}`" class="nav-item" :class="{ active: view === item.view }" :aria-current="view === item.view ? 'page' : undefined" @click.prevent="$emit('navigate', item.view)"><AppIcon :name="item.icon" /><span>{{ item.label }}</span></a><div v-else class="nav-item unavailable" :aria-label="`${item.label} 준비 중`"><AppIcon :name="item.icon" /><span>{{ item.label }}</span><small>준비 중</small></div></template></nav>
        <div class="sidebar-bottom"><div class="sidebar-note-icon"><AppIcon name="layers" :size="18" /></div><div><strong>Finance Insight</strong><p>복잡한 재무정보를<br>더 쉽고 명확하게.</p></div></div>
    </aside>
</template>
