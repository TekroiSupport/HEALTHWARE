<script setup>
/**
 * One day of a week plan: its clusters and visits, each with where it stands.
 */
import { Link, router } from '@inertiajs/vue3';

defineProps({ day: { type: Object, required: true } });
defineEmits(['add']);
const tones = { good: 'bg-brand text-brand-ink', bad: 'bg-bad text-white', brand: 'border border-brand text-brand', plain: 'bg-chip text-ink' };

function remove(v) {
    if (confirm(`Take ${v.account} out of the plan?`)) {
        router.delete(`/visit-plans/visits/${v.id}`, { preserveScroll: true });
    }
}
</script>

<template>
    <section class="rounded-xl border bg-card" :class="day.today ? 'border-brand' : 'border-line'">
        <h3 class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line px-3 py-2 text-sm">
            <span class="font-semibold" :class="day.today ? 'text-brand' : ''">{{ day.label }}<span v-if="day.today" class="font-normal"> · today</span></span>
            <span class="text-xs text-muted">{{ day.clusters.join(' · ') }}</span>
        </h3>
        <ul class="divide-y divide-line">
            <li v-for="v in day.visits" :key="v.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                <Link :href="`/activities/${v.id}`" class="min-w-0 flex-1 hover:underline">
                    <span class="font-medium">{{ v.time }} {{ v.account }}</span>
                    <span class="block text-xs text-muted">{{ v.purpose }}<template v-if="v.checkIn"> · {{ v.checkIn }}</template></span>
                </Link>
                <span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="tones[v.tone]">{{ v.state }}</span>
                <button v-if="v.canRemove" type="button" class="text-xs text-muted underline" @click="remove(v)">Remove</button>
            </li>
            <li v-if="!day.visits.length" class="px-3 py-2 text-xs text-muted">No visit</li>
        </ul>
        <slot />
    </section>
</template>
