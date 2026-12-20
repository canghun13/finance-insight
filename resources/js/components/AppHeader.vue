<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Company } from '../company';
import AppIcon from './AppIcon.vue';

const emit = defineEmits<{ 'open-menu': []; select: [company: Company] }>();
const query = ref('');
const results = ref<Company[]>([]);
const open = ref(false);
const loading = ref(false);
const error = ref('');
const active = ref(-1);
const searchRoot = ref<HTMLElement | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;
let controller: AbortController | undefined;
let generation = 0;
const status = computed(() => loading.value ? '검색 중입니다.' : error.value || (open.value && !results.value.length ? '검색 결과가 없습니다.' : ''));

function cancel() {
    generation++;
    clearTimeout(timer);
    controller?.abort();
    controller = undefined;
    loading.value = false;
}
function close() {
    cancel();
    open.value = false;
    active.value = -1;
}
function search(value: string) {
    cancel();
    results.value = [];
    error.value = '';
    active.value = -1;
    const term = value.trim();
    if (!term) { open.value = false; return; }
    open.value = true;
    if (Array.from(term).length > 100) { error.value = '검색어는 100자 이내로 입력해 주세요.'; return; }
    loading.value = true;
    const current = generation;
    timer = setTimeout(async () => {
        controller = new AbortController();
        try {
            const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
            if (!base) throw new Error('Missing app base URL');
            const url = new URL('api/companies/search', base);
            url.searchParams.set('q', term);
            const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Search failed');
            const body = await response.json() as { data: Company[] };
            if (current === generation) results.value = body.data;
        } catch (exception) {
            if (current === generation && !(exception instanceof DOMException && exception.name === 'AbortError')) error.value = '검색 중 오류가 발생했습니다. 다시 시도해 주세요.';
        } finally {
            if (current === generation) loading.value = false;
        }
    }, 300);
}
watch(query, search, { flush: 'sync' });
function select(company: Company) {
    emit('select', company);
    query.value = '';
    close();
}
function move(direction: number) {
    if (!open.value || !results.value.length) return;
    active.value = active.value < 0 ? (direction > 0 ? 0 : results.value.length - 1) : (active.value + direction + results.value.length) % results.value.length;
    document.getElementById(`company-option-${active.value}`)?.scrollIntoView({ block: 'nearest' });
}
function submit() {
    const company = results.value[active.value < 0 ? 0 : active.value];
    if (company) select(company);
}
function outside(event: PointerEvent) {
    if (!searchRoot.value?.contains(event.target as Node)) close();
}
onMounted(() => document.addEventListener('pointerdown', outside));
onBeforeUnmount(() => { document.removeEventListener('pointerdown', outside); cancel(); });
</script>

<template>
    <header class="topbar">
        <div class="topbar-leading"><button class="icon-button menu-button" aria-label="메뉴 열기" @click="$emit('open-menu')"><AppIcon name="menu" /></button><span class="breadcrumb">워크스페이스 <AppIcon name="chevron" :size="14" /> <strong>대시보드</strong></span><span class="mobile-brand">Finance Insight</span></div>
        <div class="header-actions">
            <div ref="searchRoot" class="search-container">
                <form class="search-box" role="search" @submit.prevent="submit">
                    <AppIcon name="search" :size="18" />
                    <label class="sr-only" for="company-search">기업명 또는 종목코드 검색</label>
                    <input id="company-search" v-model="query" role="combobox" aria-autocomplete="list" aria-controls="company-results" :aria-expanded="open" :aria-activedescendant="active >= 0 ? `company-option-${active}` : undefined" placeholder="기업명 또는 종목코드 검색" autocomplete="off" @focus="!open && query.trim() && search(query)" @click="!open && query.trim() && search(query)" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" @keydown.esc.stop.prevent="close">
                    <button type="submit" class="search-submit">검색</button>
                </form>
                <div v-if="open" class="search-dropdown">
                    <p v-if="status" class="search-status" role="status">{{ status }}</p>
                    <ul id="company-results" role="listbox" aria-label="기업 검색 결과" :aria-busy="loading">
                        <li v-for="(company, index) in results" :id="`company-option-${index}`" :key="company.corp_code" role="option" :aria-selected="active === index" :class="{ 'is-active': active === index }" @pointermove="active = index" @click="select(company)"><span>{{ company.corp_name }}</span><small>{{ company.stock_code }}</small></li>
                    </ul>
                </div>
            </div>
            <span class="header-divider"></span><button class="login-button" disabled title="준비 중">로그인</button><button class="signup-button" disabled title="준비 중">회원가입</button>
        </div>
    </header>
</template>
