<script setup lang="ts">
export type IconName = 'dashboard' | 'search' | 'compare' | 'star' | 'document' | 'menu' | 'close' | 'arrow' | 'chart' | 'info' | 'chevron' | 'layers' | 'user';
defineProps<{ name: IconName; size?: number }>();
</script>
<template>
    <svg :width="size ?? 20" :height="size ?? 20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <template v-if="name === 'dashboard'"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></template>
        <template v-else-if="name === 'search'"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></template>
        <template v-else-if="name === 'user'"><circle cx="12" cy="8" r="4"/><path d="M5 21a7 7 0 0 1 14 0"/></template>
        <template v-else-if="name === 'compare'"><path d="M4 7h14m-3-3 3 3-3 3M20 17H6m3-3-3 3 3 3"/></template>
        <template v-else-if="name === 'star'"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-3-5.6 3 1.1-6.2L3 9.6l6.2-.9L12 3Z"/></template>
        <template v-else-if="name === 'document'"><path d="M6 3h8l4 4v14H6z"/><path d="M14 3v5h5M9 12h6M9 16h6"/></template>
        <template v-else-if="name === 'menu'"><path d="M4 6h16M4 12h16M4 18h16"/></template>
        <template v-else-if="name === 'close'"><path d="m5 5 14 14M19 5 5 19"/></template>
        <template v-else-if="name === 'arrow'"><path d="M5 12h14m-5-5 5 5-5 5"/></template>
        <template v-else-if="name === 'chart'"><path d="M4 4v16h16M8 15l3-3 3 2 5-6"/></template>
        <template v-else-if="name === 'info'"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/></template>
        <template v-else-if="name === 'chevron'"><path d="m9 18 6-6-6-6"/></template>
        <template v-else><path d="m12 3 9 5-9 5-9-5 9-5ZM3 12l9 5 9-5M3 16l9 5 9-5"/></template>
    </svg>
</template>
