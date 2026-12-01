<script setup lang="ts">
import { computed } from 'vue';

// The allocation meter (UI-SPEC UI-D25) of the Occupancy tab and the Dashboard card: assigned hours
// against available hours. The track is scaled to max(value, capacity), so it equals the capacity
// while everything fits. The accent fill runs up to the capacity; anything beyond it is the red over
// portion, and only then a 2px tick marks where the capacity ends. Colour is never the only cue: the
// caller always writes the same figures as text, and `valueText` carries them to assistive tech.
// Unit-agnostic: `value` and `capacity` are in the same unit (the callers pass seconds).
const props = defineProps<{
    value: number;
    capacity: number;
    valueText: string;
    size: 'sm' | 'md';
}>();

const value = computed(() => Math.max(0, props.value));
const capacity = computed(() => Math.max(0, props.capacity));
const scale = computed(() => Math.max(value.value, capacity.value));
const over = computed(() => value.value > capacity.value);

function percent(amount: number): number {
    return scale.value > 0 ? (amount / scale.value) * 100 : 0;
}

function css(amount: number): string {
    return `${Number(amount.toFixed(3))}%`;
}

const fillPct = computed(() => percent(Math.min(value.value, capacity.value)));
const capacityPct = computed(() => percent(capacity.value));
const overPct = computed(() => (over.value ? percent(value.value - capacity.value) : 0));
</script>

<template>
    <div
        role="meter"
        class="relative w-full"
        aria-valuemin="0"
        :aria-valuemax="capacity"
        :aria-valuenow="value"
        :aria-valuetext="valueText"
        :data-size="size"
        :data-over="over ? 'true' : 'false'"
        data-testid="profitability-allocation-meter">
        <div
            data-testid="profitability-allocation-meter-track"
            class="relative w-full overflow-hidden rounded-full bg-quaternary"
            :class="size === 'sm' ? 'h-1' : 'h-2'">
            <div
                data-testid="profitability-allocation-meter-fill"
                class="absolute inset-y-0 left-0 rounded-l-full bg-accent-400 dark:bg-accent-200 motion-safe:transition-[width] duration-200"
                :style="{ width: css(fillPct) }"></div>
            <div
                v-if="overPct > 0"
                data-testid="profitability-allocation-meter-over"
                class="absolute inset-y-0 bg-red-700 dark:bg-red-400 motion-safe:transition-[width] duration-200"
                :style="{ left: css(capacityPct), width: css(overPct) }"></div>
        </div>
        <div
            v-if="over"
            data-testid="profitability-allocation-meter-tick"
            class="absolute top-1/2 -translate-y-1/2 w-0.5 bg-text-primary"
            :class="size === 'sm' ? 'h-3' : 'h-4'"
            :style="{ left: `calc(${css(capacityPct)} - 1px)` }"
            aria-hidden="true"></div>
    </div>
</template>
