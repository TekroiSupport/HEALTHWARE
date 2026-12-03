<script setup>
import { Head, Link, router } from '@inertiajs/vue3';

defineProps({
    month: { type: Object, required: true },
    days: { type: Array, required: true },
    list: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
});
const go = (m) => router.get('/events', { month: m }, { preserveScroll: true });
</script>

<template>
    <Head title="Events" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Events</h1>
            <p class="mt-1 text-muted">Conferences, workshops, CMEs and exhibitions. Leads are tagged to an event so its cost per lead and per order can be seen.</p>
        </div>
        <Link v-if="canManage" href="/events/new" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">+ New event</Link>
    </div>

    <div class="mt-6 flex items-center justify-between gap-2">
        <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5 text-sm" @click="go(month.prev)">‹ Previous</button>
        <h2 class="font-semibold">{{ month.label }}</h2>
        <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5 text-sm" @click="go(month.next)">Next ›</button>
    </div>

    <div class="mt-3 hidden grid-cols-7 gap-px overflow-hidden rounded-xl border border-line bg-line text-sm md:grid">
        <div v-for="d in ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']" :key="d" class="bg-card px-2 py-1 text-xs text-muted">{{ d }}</div>
        <div v-for="d in days" :key="d.date" class="min-h-24 bg-card p-1.5" :class="d.inMonth ? '' : 'bg-bg text-muted'">
            <p class="text-xs" :class="d.today ? 'font-bold text-brand' : ''">{{ d.day }}</p>
            <Link v-for="e in d.events" :key="e.id" :href="`/events/${e.id}`" class="mt-1 block truncate rounded bg-chip px-1.5 py-0.5 text-xs hover:bg-brand hover:text-brand-ink">{{ e.name }}</Link>
        </div>
    </div>

    <p v-if="list.length === 0" class="mt-4 rounded-xl border border-line bg-card p-6 text-muted">No events this month.</p>
    <ul v-else class="mt-4 divide-y divide-line rounded-xl border border-line bg-card">
        <li v-for="e in list" :key="e.id">
            <Link :href="`/events/${e.id}`" class="flex flex-wrap items-start justify-between gap-2 p-4 hover:bg-bg">
                <span>
                    <span class="block font-medium">{{ e.name }}</span>
                    <span class="block text-sm text-muted">{{ e.type }} · {{ e.dates }} · {{ e.city }}</span>
                </span>
                <span class="text-sm text-muted">{{ e.leads }} {{ e.leads === 1 ? 'lead' : 'leads' }}</span>
            </Link>
        </li>
    </ul>
</template>
