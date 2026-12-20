<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { appBase, createDisclosureLoader, defaultFilters, makeDisclosureUrl, type DisclosureResult } from '../disclosures';
import DisclosureItems from './DisclosureItems.vue';
const props = defineProps<{ corpCode?: string }>();
defineEmits<{ more: [] }>();
const state = ref<{ loading: boolean; result: DisclosureResult | null; error: boolean }>({ loading: true, result: null, error: false });
const loader = createDisclosureLoader(value => { state.value = value; });
function load() {
    try { const filters = defaultFilters(); filters.corp_code = props.corpCode ?? ''; void loader.load(makeDisclosureUrl(appBase(), filters)); }
    catch { state.value = { loading: false, result: null, error: true }; }
}
watch(() => props.corpCode, load, { immediate: true, flush: 'sync' });
onBeforeUnmount(loader.cancel);
</script>
<template>
    <section class="panel recent-disclosures" aria-labelledby="recent-disclosure-title"><div class="panel-heading"><div><h2 id="recent-disclosure-title">최근 공시</h2><p>{{ corpCode ? '선택한 기업' : '전체 기업' }} · 최근 30일</p></div><button type="button" class="disclosure-more" @click="$emit('more')">전체 보기 →</button></div>
        <div v-if="state.loading" class="disclosure-skeleton" role="status" aria-label="공시를 불러오는 중"><i v-for="n in 3" :key="n"></i></div>
        <p v-else-if="state.error" class="financial-message" role="alert">공시를 불러오지 못했습니다. <button class="retry-button" @click="load">다시 시도</button></p>
        <p v-else-if="!state.result?.data.length" class="financial-message" role="status">최근 30일 공시가 없습니다.</p>
        <template v-else><p v-if="state.result.meta.stale" class="financial-message stale-label">이전 저장 자료입니다.</p><DisclosureItems :items="state.result.data.slice(0, 5)" /></template>
    </section>
</template>
