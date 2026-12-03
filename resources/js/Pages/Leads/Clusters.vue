<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

const props = defineProps({
    counts: { type: Object, required: true },
    clusters: { type: Array, required: true },
    inbox: { type: Array, required: true },
    queues: { type: Object, default: () => ({}) },
    canCreate: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
// preselect the first suggestion (an Exec who covers the lead's cluster)
const choice = reactive(Object.fromEntries(props.inbox.map((l) => [l.id, l.assignees[0]?.id ?? ''])));

function assign(lead) {
    router.post(`/leads/${lead.id}/assign`, { owner_id: choice[lead.id] }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Leads" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Leads</h1>
            <p class="mt-1 text-muted">
                {{ counts.open_leads }} open · {{ counts.total }} total · {{ counts.unassigned }} unassigned · {{ counts.from_service }} from Service
            </p>
        </div>
        <div class="flex gap-2">
            <Link v-if="queues.transfers" href="/leads?queue=transfers" class="rounded-lg border border-warn bg-warn-soft px-4 py-2 text-warn">{{ queues.transfers }} from other regions</Link>
            <Link v-if="queues.unrouted" href="/leads?queue=unrouted" class="rounded-lg border border-warn bg-warn-soft px-4 py-2 text-warn">{{ queues.unrouted }} not routed</Link>
            <Link href="/leads?view=list" class="rounded-lg border border-line bg-card px-4 py-2">List view</Link>
            <Link v-if="canCreate" href="/leads/new" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">+ New lead</Link>
        </div>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid gap-6 xl:grid-cols-5">
        <section class="xl:col-span-3">
            <h2 class="mb-3 font-semibold">By cluster · pick a cluster</h2>
            <ul class="grid gap-3 sm:grid-cols-2">
                <li v-for="c in clusters" :key="c.id">
                    <Link :href="`/leads?cluster=${c.id}`" class="block rounded-xl border border-line bg-card p-4 hover:border-brand">
                        <div class="flex items-center justify-between">
                            <span class="font-semibold">{{ c.name }}</span><span class="text-muted" aria-hidden="true">›</span>
                        </div>
                        <p class="text-sm text-muted">{{ c.region }} · {{ c.execs.length ? `Exec ${c.execs.join(', ')}` : 'no Sales Exec assigned' }}</p>
                        <p class="mt-2 text-xl font-semibold">{{ c.leads }} <span class="text-base font-normal text-muted">{{ c.leads === 1 ? 'lead' : 'leads' }}</span></p>
                        <p class="text-sm" :class="c.unassigned ? 'font-medium text-bad' : 'text-muted'">{{ c.unassigned }} unassigned</p>
                    </Link>
                </li>
            </ul>
        </section>

        <section class="h-fit rounded-xl border border-line bg-card xl:col-span-2">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Assignment inbox · {{ inbox.length }} unassigned</h2>
            <p v-if="inbox.length === 0" class="p-4 text-muted">Every lead has an owner.</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="l in inbox" :key="l.id" class="p-4">
                    <Link :href="`/leads/${l.id}`" class="font-medium hover:text-brand">{{ l.name }}</Link>
                    <span class="ml-2 rounded-full bg-chip px-2 py-0.5 text-xs">{{ l.source }}</span>
                    <p class="text-sm text-muted">{{ [l.hospital, l.interest, l.city].filter(Boolean).join(' · ') }} · {{ l.age }}</p>
                    <div class="mt-2 flex gap-2">
                        <label :for="`assign-${l.id}`" class="sr-only">Assign {{ l.name }} to</label>
                        <select :id="`assign-${l.id}`" v-model="choice[l.id]" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-2 py-1.5 text-sm">
                            <option v-if="l.assignees.length === 0" value="" disabled>No Sales Exec in your team</option>
                            <option v-for="a in l.assignees" :key="a.id" :value="a.id">{{ a.label }}</option>
                        </select>
                        <button type="button" class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink disabled:opacity-50" :disabled="!choice[l.id]" @click="assign(l)">Assign</button>
                    </div>
                </li>
            </ul>
            <p v-if="errors.owner_id" class="px-4 pb-4 text-sm text-bad">{{ errors.owner_id }}</p>
        </section>
    </div>
</template>
