<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 40 40"
        :class="className"
        v-bind="$attrs"
        aria-hidden="true"
    >
        <g fill="currentColor">
            <rect x="7" y="3" width="8" height="8" rx="2" />
            <rect x="16" y="3" width="8" height="8" rx="2" />
            <rect x="25" y="3" width="8" height="8" rx="2" />
            <rect x="7" y="12" width="8" height="8" rx="2" />
            <rect x="16" y="12" width="8" height="8" rx="2" />
            <rect x="25" y="12" width="8" height="8" rx="2" />
            <rect x="7" y="21" width="8" height="8" rx="2" />
            <rect x="16" y="21" width="8" height="8" rx="2" />
            <rect x="7" y="30" width="8" height="8" rx="2" />
        </g>
    </svg>
</template>
