<script setup lang="ts">
import AppIcon, { type IconName } from './AppIcon.vue';
defineProps<{ label: string; description: string; icon: IconName; value?: string }>();
</script>
<template><article class="metric-card"><div class="metric-top"><span>{{ label }}</span><span class="metric-icon"><AppIcon :name="icon" :size="17" /></span></div><div class="metric-value metric-number">{{ value ?? '—' }}</div><p>{{ description }}</p></article></template>
