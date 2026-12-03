<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({ reports: { type: Array, required: true }, subscriptions: { type: Array, default: () => [] } });
const page = usePage();
const status = computed(() => page.props.flash?.status);
const groups = computed(() => {
    const out = {};
    for (const r of props.reports) (out[r.group] ??= []).push(r);
    return Object.entries(out);
});
</script>

<template>
    <Head title="Reports" />
    <h1 class="text-2xl font-semibold">Reports</h1>
    <p class="mt-1 text-muted">Each report shows your own data, your team's or everyone's, by your role. Filter by period, area, principal and person; export to Excel or print to PDF.</p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <section v-if="subscriptions.length" class="mt-6 max-w-5xl rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Sent to you</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="s in subscriptions" :key="s.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                <span><Link :href="`/reports/${s.code}`" class="font-medium hover:text-brand">{{ s.code }} · {{ s.title }}</Link> <span class="text-muted">· {{ s.frequency }}<span v-if="s.lastSent"> · last sent {{ s.lastSent }}</span></span></span>
                <button type="button" class="text-muted underline" @click="router.delete(`/report-subscriptions/${s.id}`, { preserveScroll: true })">Stop</button>
            </li>
        </ul>
    </section>

    <section v-for="[group, items] in groups" :key="group" class="mt-6 max-w-5xl rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">{{ group }}</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="r in items" :key="r.code" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                <div class="min-w-0">
                    <Link v-if="r.href" :href="r.href" class="font-medium hover:text-brand">{{ r.code }} · {{ r.title }}</Link>
                    <span v-else class="font-medium text-muted">{{ r.code }} · {{ r.title }}</span>
                    <p v-if="r.note" class="text-muted">{{ r.note }}</p>
                </div>
                <span v-if="!r.href" class="rounded-full bg-chip px-2 py-0.5 text-xs text-muted">Coming</span>
            </li>
        </ul>
    </section>
</template>
