<script setup lang="ts">
import { Chart, BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend } from 'chart.js';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend);
type Series = { label: string; values: (number | null)[]; exact: string[]; color: string };
const props = defineProps<{ title: string; unit: string; kind: 'bar' | 'line'; labels: string[]; series: Series[] }>();
const canvas = ref<HTMLCanvasElement | null>(null);
let chart: Chart | undefined;
function draw() {
    chart?.destroy();
    if (!canvas.value) return;
    chart = new Chart(canvas.value, {
        type: props.kind,
        data: { labels: props.labels, datasets: props.series.map(item => ({ label: item.label, data: item.values, backgroundColor: item.color, borderColor: item.color, borderRadius: 4, borderWidth: 2, pointRadius: 4, pointHoverRadius: 6, tension: .25, spanGaps: false })) },
        options: { responsive: true, maintainAspectRatio: false, animation: false,
            plugins: { legend: { display: props.series.length > 1, position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, padding: 18 } },
                tooltip: { callbacks: { label: context => `${context.dataset.label}: ${props.series[context.datasetIndex]?.exact[context.dataIndex] ?? '—'}` } } },
            scales: { x: { grid: { display: false }, ticks: { color: '#71839a' } }, y: { ticks: { color: '#8a98a9', maxTicksLimit: 5 }, grid: { color: '#edf1f5' } } } },
    });
    canvas.value.dataset.chartValues = JSON.stringify(chart.data.datasets.map(dataset => dataset.data));
}
onMounted(draw);
watch(() => [props.labels, props.series, props.kind], draw, { deep: true });
onBeforeUnmount(() => chart?.destroy());
</script>

<template>
    <article class="trend-chart"><div class="trend-chart-heading"><h3>{{ title }}</h3><span>{{ unit }}</span></div><div class="trend-canvas"><canvas ref="canvas" :aria-label="`${title} 차트. 자세한 값은 아래 표를 참고하세요.`" role="img"></canvas></div></article>
</template>
