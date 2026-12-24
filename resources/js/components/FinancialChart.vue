<script setup lang="ts">
import { Chart, BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend } from 'chart.js';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend);

type Series = {
	label: string;
	values: (number | null)[];
	exact: string[];
	color: string;
};

const props = defineProps<{
	title: string;
	unit: string;
	kind: 'bar' | 'line';
	labels: string[];
	series: Series[];
}>();

const canvas = ref<HTMLCanvasElement | null>(null);
const hiddenSeries = ref<number[]>([]);
const formatter = new Intl.NumberFormat('ko-KR', {
	maximumFractionDigits: 2
});

let chart: Chart | undefined;

function formatTick(value: string | number): string {
	const number = Number(value);

	if (!Number.isFinite(number)) return String(value);
	if (number === 0) return '0';

	if (props.unit.startsWith('억원')) {
		if (Math.abs(number) >= 10000) {
			return `${formatter.format(number / 10000)}조`;
		}

		return `${formatter.format(number)}억`;
	}

	return formatter.format(number);
}

function toggleSeries(index: number) {
	if (!chart) return;

	const visible = !chart.isDatasetVisible(index);

	chart.setDatasetVisibility(index, visible);

	hiddenSeries.value = visible
		? hiddenSeries.value.filter(item => item !== index)
		: [...hiddenSeries.value, index];

	chart.update();
}

function draw() {
	chart?.destroy();
	hiddenSeries.value = [];

	if (!canvas.value) return;

	chart = new Chart(canvas.value, {
		type: props.kind,
		data: {
			labels: props.labels,
			datasets: props.series.map(item => ({
				label: item.label,
				data: item.values,
				backgroundColor: item.color,
				borderColor: item.color,
				borderRadius: 4,
				borderWidth: props.kind === 'bar' ? 0 : 2,
				pointRadius: 3,
				pointHoverRadius: 5,
				tension: .25,
				spanGaps: false
			}))
		},
		options: {
			responsive: true,
			maintainAspectRatio: false,
			animation: false,
			interaction: {
				mode: 'index',
				intersect: false
			},
			layout: {
				padding: {
					top: 8,
					right: 4,
					bottom: 0
				}
			},
			plugins: {
				legend: {
					display: false
				},
				tooltip: {
					padding: 12,
					cornerRadius: 6,
					boxWidth: 8,
					boxHeight: 8,
					boxPadding: 6,
					titleMarginBottom: 8,
					bodySpacing: 6,
					callbacks: {
						label: context =>
							`${context.dataset.label}: ${props.series[context.datasetIndex]?.exact[context.dataIndex] ?? '—'}`
					}
				}
			},
			scales: {
				x: {
					grid: {
						display: false
					},
					ticks: {
						color: '#71839a',
						padding: 6
					}
				},
				y: {
					ticks: {
						color: '#8a98a9',
						maxTicksLimit: 5,
						padding: 8,
						callback: formatTick
					},
					grid: {
						color: '#edf1f5'
					}
				}
			}
		}
	});

	canvas.value.dataset.chartValues = JSON.stringify(
		chart.data.datasets.map(dataset => dataset.data)
	);
}

onMounted(draw);

watch(
	() => [props.labels, props.series, props.kind, props.unit],
	draw,
	{ deep: true }
);

onBeforeUnmount(() => chart?.destroy());
</script>

<template>
	<article class="trend-chart">
		<div class="trend-chart-heading">
			<h3>{{ title }}</h3>
			<span>
				{{ unit.startsWith('억원') ? '금액 · 그래프 근삿값' : unit }}
			</span>
		</div>

		<div class="trend-canvas">
			<canvas
				ref="canvas"
				:aria-label="`${title} 차트. 자세한 값은 아래 표를 참고하세요.`"
				role="img"
			></canvas>
		</div>

		<div
			v-if="series.length > 1"
			class="chart-legend"
			aria-label="차트 범례"
		>
			<button
				v-for="(item, index) in series"
				:key="index"
				type="button"
				class="chart-legend-item"
				:class="{ 'is-hidden': hiddenSeries.includes(index) }"
				:aria-pressed="!hiddenSeries.includes(index)"
				@click="toggleSeries(index)"
			>
				<span
					class="chart-legend-dot"
					:style="{ backgroundColor: item.color }"
					aria-hidden="true"
				></span>
				<span>{{ item.label }}</span>
			</button>
		</div>
	</article>
</template>

<style scoped>
.chart-legend {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: center;
	gap: 8px 20px;
	margin-top: 12px;
}

.chart-legend-item {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	gap: 6px;
	padding: 4px 0;
	border: 0;
	background: transparent;
	color: #526579;
	font: inherit;
	font-size: 12px;
	line-height: 1.5;
	cursor: pointer;
}

.chart-legend-dot {
	display: inline-block;
	flex: 0 0 8px;
	width: 8px;
	height: 8px;
	border-radius: 50%;
}

.chart-legend-item.is-hidden {
	opacity: .45;
	text-decoration: line-through;
}

.chart-legend-item:focus-visible {
	outline: 2px solid #315b82;
	outline-offset: 4px;
	border-radius: 3px;
}

@media (max-width: 640px) {
	.chart-legend {
		gap: 6px 12px;
	}
}
</style>