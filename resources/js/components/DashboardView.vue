<script setup lang="ts">
import AppIcon from './AppIcon.vue';
import MetricCard from './MetricCard.vue';
import type { Company } from '../company';
defineProps<{ selectedCompany: Company | null }>();
const metrics = [
    { label: '매출액', description: '기업 선택 후 확인할 수 있어요', icon: 'chart' as const },
    { label: '영업이익', description: '기업 선택 후 확인할 수 있어요', icon: 'layers' as const },
    { label: '당기순이익', description: '기업 선택 후 확인할 수 있어요', icon: 'compare' as const },
    { label: '영업이익률', description: '기업 선택 후 확인할 수 있어요', icon: 'dashboard' as const },
];
</script>
<template>
    <div class="dashboard"><div class="page-heading"><div><div class="eyebrow"><span></span> OVERVIEW</div><h1>대시보드</h1><p>기업의 재무 흐름을 한눈에 살펴보세요.</p></div><span class="heading-badge"><span></span> 서비스 준비 중</span></div>
        <section class="welcome-panel" aria-labelledby="welcome-title"><div class="welcome-copy"><span class="welcome-tag">FINANCE INSIGHT</span><h2 id="welcome-title">더 나은 판단을 위한<br>첫 번째 인사이트</h2><p>관심 있는 기업을 찾고, 재무정보와 공시를<br class="desktop-break"> 한곳에서 확인해 보세요.</p><span class="welcome-hint" role="status"><AppIcon name="info" :size="16" /> <template v-if="selectedCompany">선택한 기업: {{ selectedCompany.corp_name }} ({{ selectedCompany.stock_code }})</template><template v-else>기업명 또는 종목코드로 검색해 보세요</template></span></div><div class="welcome-visual" aria-hidden="true"><div class="visual-top"><span class="visual-icon"><AppIcon name="chart" :size="22" /></span><span>FINANCIAL OVERVIEW</span></div><div class="visual-line long"></div><div class="visual-line short"></div><div class="visual-bars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div><div class="visual-bottom"><span>INSIGHT</span><span>01 / 03</span></div></div></section>
        <div class="section-heading"><div><h2>주요 재무지표</h2><p>선택한 기업의 핵심 지표를 확인할 수 있습니다.</p></div><span class="section-meta">{{ selectedCompany ? selectedCompany.corp_name + ' · ' + selectedCompany.stock_code : '기업 미선택' }}</span></div><section class="metrics-grid" aria-label="주요 재무지표"><MetricCard v-for="metric in metrics" :key="metric.label" v-bind="metric" /></section>
        <div class="content-grid"><section class="panel chart-panel" aria-labelledby="chart-title"><div class="panel-heading"><div><h2 id="chart-title">재무 추이</h2><p>기업의 재무 변화를 살펴보세요.</p></div><span class="subtle-badge">준비 중</span></div><div class="chart-empty"><div class="chart-grid" aria-hidden="true"><span></span><span></span><span></span><span></span></div><div class="empty-content"><span class="empty-icon"><AppIcon name="chart" :size="23" /></span><strong>표시할 재무 데이터가 없습니다</strong><p>재무 추이 기능을 준비하고 있습니다.</p></div></div></section><section class="panel disclosure-panel" aria-labelledby="disclosure-title"><div class="panel-heading"><div><h2 id="disclosure-title">최근 공시</h2><p>기업의 새로운 소식을 확인하세요.</p></div><span class="subtle-badge">준비 중</span></div><div class="disclosure-empty"><span class="empty-icon"><AppIcon name="document" :size="23" /></span><strong>아직 표시할 공시가 없습니다</strong><p>공시 정보 서비스를 준비하고 있습니다.</p></div><div class="panel-foot"><span>전자공시</span><span>서비스 준비 중 <AppIcon name="arrow" :size="15" /></span></div></section></div><div class="data-note"><AppIcon name="info" :size="16" /> <span>현재는 서비스 준비 단계로, 실제 재무 및 공시 데이터가 제공되지 않습니다.</span></div>
    </div>
</template>
