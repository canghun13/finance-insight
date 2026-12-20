<script setup lang="ts">
import { disclosureUrl, displayDate, marketName, type Disclosure } from '../disclosures';
defineProps<{ items: Disclosure[] }>();
</script>
<template>
    <ul class="disclosure-list"><li v-for="item in items" :key="item.rcept_no"><div class="disclosure-company"><span class="disclosure-market">{{ marketName(item.corp_cls) }}</span><strong>{{ item.corp_name }}</strong><small v-if="item.stock_code">{{ item.stock_code }}</small></div><div class="disclosure-body"><a v-if="disclosureUrl(item.rcept_no)" :href="disclosureUrl(item.rcept_no) ?? undefined" target="_blank" rel="noopener noreferrer">{{ item.report_nm }} <span aria-label="새 창">↗</span></a><span v-else>{{ item.report_nm }}</span><small>{{ item.flr_nm || '제출인 미상' }} · {{ displayDate(item.rcept_dt) }}</small></div></li></ul>
</template>
