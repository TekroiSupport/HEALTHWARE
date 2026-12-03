<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import VisitDay from './VisitDay.vue';

const props = defineProps({
    plan: { type: Object, required: true },
    coverage: { type: Array, required: true },
    days: { type: Array, required: true },
    unplanned: { type: Array, required: true },
    summary: { type: Object, required: true },
    canDecide: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const returning = ref(false);
const reason = ref('');
const total = computed(() => props.days.reduce((n, d) => n + d.visits.length, 0));
const most = computed(() => Math.max(1, ...props.coverage.map((c) => c.visits)));
const tones = { Approved: 'bg-brand text-brand-ink', Returned: 'bg-bad text-white', 'Waiting for approval': 'bg-warn-soft text-warn' };

function decide(approve) {
    router.post(`/visit-plans/${props.plan.id}/decide`, { approve, reason: approve ? null : reason.value }, { preserveScroll: true, onSuccess: () => (returning.value = false) });
}
</script>

<template>
    <Head :title="`${plan.owner} · ${plan.weekLabel}`" />
    <Link href="/visit-plans" class="text-sm text-muted underline">‹ Visit plans</Link>
    <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-2xl font-semibold">{{ plan.owner }} · {{ plan.weekLabel }}</h1>
        <span class="rounded-full px-3 py-1 text-sm" :class="tones[plan.statusLabel] ?? 'bg-chip'">{{ plan.statusLabel }}</span>
    </div>
    <p class="mt-1 text-muted">
        {{ total }} {{ total === 1 ? 'visit' : 'visits' }}<template v-if="plan.submittedAt"> · submitted {{ plan.submittedAt }}</template><span v-if="plan.submittedLate" class="text-bad"> · after the week began</span>
        <template v-if="plan.decidedBy"> · {{ plan.statusLabel.toLowerCase() }} by {{ plan.decidedBy }} {{ plan.decidedAt }}</template>
    </p>
    <p v-if="plan.returnReason" class="mt-2 text-sm"><b>Returned:</b> {{ plan.returnReason }}</p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="errors.plan" class="mt-4 rounded-lg bg-bad/10 px-3 py-2 text-sm text-bad" role="alert">{{ errors.plan }}</p>

    <div class="mt-6 grid gap-4 md:grid-cols-2">
        <section class="rounded-xl border border-line bg-card p-4">
            <h2 class="font-semibold">Coverage by cluster</h2>
            <p v-if="!coverage.length" class="mt-2 text-sm text-muted">No visit planned.</p>
            <div v-for="c in coverage" :key="c.cluster" class="mt-2 grid grid-cols-[8rem_minmax(0,1fr)_2rem] items-center gap-2 text-sm">
                <span class="truncate">{{ c.cluster }}</span>
                <span class="h-2.5 rounded bg-chip"><span class="block h-full rounded bg-brand" :style="{ width: `${(100 * c.visits) / most}%` }" /></span>
                <span class="text-right">{{ c.visits }}</span>
            </div>
        </section>
        <section class="rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="font-semibold">Plan vs actual</h2>
            <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1">
                <dt class="text-muted">Planned</dt><dd>{{ summary.planned }}</dd>
                <dt class="text-muted">Visited</dt><dd>{{ summary.visited }}</dd>
                <dt class="text-muted">Missed</dt><dd :class="summary.missed ? 'text-bad' : ''">{{ summary.missed }}</dd>
                <dt class="text-muted">Still to come</dt><dd>{{ summary.open }}</dd>
                <dt class="text-muted">Unplanned</dt><dd>{{ summary.unplanned }}</dd>
                <dt class="text-muted">Visits due that were made</dt><dd>{{ summary.compliance === null ? '—' : `${summary.compliance}%` }}</dd>
            </dl>
        </section>
    </div>

    <section v-if="canDecide" class="mt-4 rounded-xl border border-brand bg-card p-4">
        <div class="flex flex-wrap gap-2">
            <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="decide(true)">Approve</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="returning = !returning">Return to change</button>
        </div>
        <div v-if="returning" class="mt-3 max-w-xl">
            <label for="return-reason" class="text-sm font-medium">What to change <span class="text-bad" aria-hidden="true">*</span></label>
            <textarea id="return-reason" v-model="reason" rows="2" maxlength="500" class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2" />
            <p v-if="errors.reason" class="text-sm text-bad">{{ errors.reason }}</p>
            <button type="button" class="mt-2 rounded-lg bg-bad px-4 py-2 font-semibold text-white" @click="decide(false)">Return</button>
        </div>
    </section>

    <div class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        <VisitDay v-for="d in days" :key="d.date" :day="d" />
    </div>

    <section v-if="unplanned.length" class="mt-4 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Unplanned visits · {{ unplanned.length }}</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="v in unplanned" :key="v.id">
                <Link :href="`/activities/${v.id}`" class="flex flex-wrap justify-between gap-2 px-4 py-2 hover:bg-bg">
                    <span><span class="font-medium">{{ v.date }} {{ v.time }} {{ v.account }}</span> <span class="text-muted">· {{ v.purpose }}</span></span>
                    <span class="text-muted">{{ v.state }}</span>
                </Link>
            </li>
        </ul>
    </section>
</template>
