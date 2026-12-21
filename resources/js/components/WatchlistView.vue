<script setup lang="ts">
import type { WatchlistCompany } from '../useWatchlist';
import type { Company } from '../company';
import AppIcon from './AppIcon.vue';
import WatchlistDisclosures from './WatchlistDisclosures.vue';
defineProps<{ authenticated: boolean; userId: number | null; ready: boolean; checking: boolean; companies: WatchlistCompany[]; loading: boolean; error: string; pending: string[] }>();
defineEmits<{ login: []; select: [company: Company]; remove: [company: WatchlistCompany]; retry: [] }>();
</script>

<template>
    <div class="watchlist-view">
        <div class="page-heading"><div><div class="eyebrow"><span></span> WATCHLIST</div><h1>관심기업</h1><p>관심 있는 기업을 한곳에서 살펴보세요.</p></div><span v-if="authenticated" class="heading-badge">{{ companies.length }}개 기업</span></div>
        <section class="panel watchlist-panel" aria-label="관심기업 목록">
            <div v-if="checking || loading" class="watchlist-empty" role="status">관심기업을 불러오는 중입니다.</div>
            <div v-else-if="!authenticated" class="watchlist-empty"><span class="empty-icon"><AppIcon name="star" /></span><strong>로그인이 필요합니다</strong><p>로그인하고 관심기업을 저장해 보세요.</p><button class="compare-button" @click="$emit('login')">로그인</button></div>
            <div v-else-if="error && !companies.length" class="watchlist-empty" role="alert"><strong>{{ error }}</strong><button class="compare-button secondary" @click="$emit('retry')">다시 시도</button></div>
            <div v-else-if="!companies.length" class="watchlist-empty"><span class="empty-icon"><AppIcon name="star" /></span><strong>아직 등록한 관심기업이 없습니다</strong><p>기업을 검색한 뒤 상세 화면에서 관심기업으로 등록해 보세요.</p></div>
            <template v-else><p v-if="error" class="watchlist-error" role="alert">{{ error }} <button class="retry-button" @click="$emit('retry')">다시 불러오기</button></p><ul class="watchlist-list"><li v-for="company in companies" :key="company.corp_code"><button class="watchlist-company" @click="$emit('select', company)"><span class="watchlist-icon"><AppIcon name="star" :size="18" /></span><span><strong>{{ company.corp_name }}</strong><small>{{ company.stock_code || company.corp_code }} <span v-if="!company.is_active"> · 비활성</span></small></span></button><button class="watchlist-remove" :disabled="pending.includes(company.corp_code)" :aria-label="`${company.corp_name} 관심기업 해제`" @click="$emit('remove', company)">{{ pending.includes(company.corp_code) ? '처리 중…' : '해제' }}</button></li></ul></template>
        </section>
        <WatchlistDisclosures v-if="authenticated && !checking && ready && companies.length" :user-id="userId" :companies="companies" :ready="ready" @select="$emit('select', $event)" />
    </div>
</template>
