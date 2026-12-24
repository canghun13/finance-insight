<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import type { ComparisonConditions } from '../comparisonUrl';

type Preset = { id: number; name: string; version: number; conditions: ComparisonConditions };
const props = defineProps<{ userId: number | null; conditions: ComparisonConditions | null }>();
const emit = defineEmits<{ load: [conditions: ComparisonConditions]; login: [] }>();
const presets = ref<Preset[]>([]), selected = ref(''), name = ref(''), error = ref(''), notice = ref('');
const busy = ref(false), loading = ref(false), stale = ref(true), editor = ref(false), manage = ref(false);
let generation = 0;
let noticeTimer: ReturnType<typeof setTimeout> | undefined;
function clearNotice() {
	clearTimeout(noticeTimer);
	notice.value = '';
}
function showNotice(message: string) {
	clearNotice();
	notice.value = message;
	noticeTimer = setTimeout(clearNotice, 3000);
}
async function request(path = '', method = 'GET', body?: object) {
	const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
	const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
	if (!base || !token) throw new Error('설정을 확인할 수 없습니다.');
	const response = await fetch(new URL('api/comparison-presets' + path, base), { method, credentials: 'same-origin', cache: 'no-store',
		headers: { Accept: 'application/json', ...(method !== 'GET' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token } : {}) },
		...(body ? { body: JSON.stringify(body) } : {}) });
	const data = await response.json().catch(() => ({}));
	if (!response.ok) throw new Error(data.errors?.name?.[0] || '저장 조건 요청에 실패했습니다.');
	return data;
}
async function reload() {
	if (!props.userId) return;
	const current = generation; loading.value = true;
	try {
		const data = await request();
		if (current === generation) { presets.value = data.presets; stale.value = false; if (!presets.value.some(p => String(p.id) === selected.value)) selected.value = ''; }
	} catch { if (current === generation) { stale.value = true; error.value = '저장 조건을 확인하지 못했습니다.'; } }
	finally { if (current === generation) loading.value = false; }
}
watch(() => props.userId, id => {
	generation++; presets.value = []; selected.value = ''; name.value = ''; error.value = ''; clearNotice(); busy.value = false; loading.value = false; stale.value = true; editor.value = false; manage.value = false;
	if (id) void reload();
}, { immediate: true, flush: 'sync' });
onBeforeUnmount(() => { generation++; clearTimeout(noticeTimer); });
async function mutate(action: 'create' | 'rename' | 'overwrite' | 'delete') {
	if (busy.value || loading.value || stale.value) return;
	const item = presets.value.find(p => String(p.id) === selected.value);
	if (action !== 'create' && !item) return;
	if ((action === 'create' || action === 'overwrite') && !props.conditions) return;
	if (action === 'delete' && !window.confirm('선택한 저장 조건을 삭제하시겠습니까?')) return;
	const nextName = action === 'create' ? name.value.trim() : action === 'rename' ? window.prompt('새 조건 이름', item?.name) : item?.name;
	if (nextName == null) return;
	const conditions = action === 'rename' ? item!.conditions : props.conditions;
	const current = generation; busy.value = true; error.value = ''; clearNotice();
	try {
		await request(action === 'create' ? '' : '/' + item!.id, action === 'create' ? 'POST' : action === 'delete' ? 'DELETE' : 'PUT', action === 'delete' ? undefined : { name: nextName, conditions });
		if (current === generation) { showNotice(({ create: '조건을 저장했습니다.', rename: '이름을 변경했습니다.', overwrite: '조건을 덮어썼습니다.', delete: '조건을 삭제했습니다.' })[action]); editor.value = false; manage.value = false; name.value = ''; }
	} catch (e) { if (current === generation) { error.value = (e instanceof Error ? e.message : '요청에 실패했습니다.') + ' 서버 목록을 다시 확인합니다.'; stale.value = true; } }
	finally { if (current === generation) { await reload(); if (current === generation) busy.value = false; } }
}
function load() {
	const item = presets.value.find(p => String(p.id) === selected.value);
	if (item && item.version === 1 && !stale.value && !busy.value && !loading.value) {
		clearNotice(); error.value = ''; editor.value = false; manage.value = false; emit('load', item.conditions);
	}
}
</script>

<template>
	<section class="comparison-presets" aria-label="비교 조건 저장">
		<div v-if="!userId"><button class="account-link" type="button" @click="emit('login')">로그인 후 비교 조건 저장</button></div>
		<template v-else>
			<div class="preset-toolbar">
				<select v-if="presets.length" v-model="selected" aria-label="저장된 비교 조건" :disabled="busy || loading || stale" @change="clearNotice(); manage = false"><option value="">저장 조건 선택</option><option v-for="item in presets" :key="item.id" :value="String(item.id)">{{ item.name }}</option></select>
				<button v-if="presets.length" type="button" class="compare-button secondary" :disabled="!selected || busy || loading || stale" @click="load">불러오기</button>
				<button type="button" class="compare-button secondary" :disabled="!conditions || busy || loading || stale" @click="editor = !editor; manage = false; clearNotice()">조건 저장</button>
				<button v-if="selected" type="button" class="compare-button secondary" :disabled="busy || loading || stale" @click="manage = !manage; editor = false; clearNotice()">조건 관리</button>
			</div>
			<div v-if="editor" class="preset-editor"><input v-model="name" aria-label="조건 이름" maxlength="60" placeholder="저장할 조건 이름"><button type="button" class="compare-button" :disabled="busy || loading || stale || !conditions || !name.trim()" @click="mutate('create')">저장</button></div>
			<div v-if="manage" class="preset-editor"><button type="button" class="compare-button secondary" :disabled="busy || loading || stale" @click="mutate('rename')">이름 변경</button><button type="button" class="compare-button secondary" :disabled="busy || loading || stale || !conditions" @click="mutate('overwrite')">덮어쓰기</button><button type="button" class="compare-button secondary" :disabled="busy || loading || stale" @click="mutate('delete')">삭제</button></div>
			<p v-if="loading" role="status">불러오는 중입니다.</p><p v-if="error" role="alert">{{ error }} <button v-if="stale && !loading" type="button" class="account-link" @click="error = ''; reload()">다시 시도</button></p><p v-if="notice" role="status">{{ notice }}</p>
		</template>
	</section>
</template>

<style scoped>
.comparison-presets { margin-top: 16px; padding-top: 16px; border-top: 1px solid #e5e7eb; }
.preset-toolbar, .preset-editor { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.preset-editor { margin-top: 12px; }
select, input { min-height: 40px; min-width: 0; max-width: 100%; padding: 0 10px; border: 1px solid #cbd7e3; border-radius: 6px; background: white; }
.comparison-presets p { margin: 8px 0 0; font-size: 12px; color: #61758a; }
.comparison-presets [role="alert"] { color: #a34343; }
</style>
