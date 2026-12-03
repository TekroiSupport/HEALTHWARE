<script setup>
/**
 * Tenders (docs/SPEC.md section 23.4; prototype "Tenders"): by bid due date, with the views by
 * region (NSM) or by person (RM).
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import TenderFields from '../../Components/TenderFields.vue';
import { money } from '../../money.js';

const props = defineProps({
    tenders: { type: Array, required: true },
    groups: { type: Array, required: true },
    groupBy: { type: String, required: true },
    filters: { type: Object, required: true },
    canCapture: { type: Boolean, required: true },
    options: { type: Object, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const q = ref(props.filters.q);
const capturing = ref(false);
const buyer = ref(null);
const form = useForm({ portal: 'GEM', reference: '', title: '', account_id: null, item: '', quantity: 1, estimated_value: '', principal_id: '', product: '', owner_id: '',
    published_on: '', pre_bid_on: '', query_close_on: '', bid_due_on: '', technical_opening_on: '', financial_opening_on: '' });
function capture() {
    form.transform((d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]))).post('/tenders');
}
function go(params) {
    router.get('/tenders', { ...props.filters, q: q.value || undefined, ...params }, { preserveState: true, preserveScroll: true });
}
const tone = (s) => (['WON'].includes(s) ? 'bg-brand text-brand-ink' : ['LOST', 'NO_GO', 'CANCELLED'].includes(s) ? 'bg-chip text-muted' : s === 'GO_PENDING' ? 'bg-warn-soft text-warn' : 'bg-chip');
const dueText = (t) => (t.dueInDays === null ? 'no bid due date' : t.dueInDays < 0 ? `bid was due ${t.due}` : t.dueInDays === 0 ? 'bid due today' : `bid due ${t.due} · ${t.dueInDays} ${t.dueInDays === 1 ? 'day' : 'days'}`);
</script>

<template>
    <Head title="Tenders" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Tenders</h1>
            <p class="mt-1 text-muted">{{ tenders.length }} {{ filters.view === 'open' ? 'open' : filters.view === 'closed' ? 'closed' : '' }} · GeM, CPPP and state portals · go / no-go, compliance, EMD and result</p>
        </div>
        <button v-if="canCapture" type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="capturing = !capturing">+ Capture</button>
    </div>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <form v-if="capturing" class="mt-4 rounded-xl border border-line bg-card p-4" novalidate @submit.prevent="capture">
        <TenderFields v-model:buyer="buyer" :form="form" :options="options" />
        <div class="mt-3 flex gap-2">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="form.processing">Capture</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="capturing = false">Cancel</button>
        </div>
    </form>

    <div class="mt-4 flex flex-wrap items-center gap-2 text-sm">
        <nav class="flex gap-1 rounded-lg bg-chip p-1" aria-label="Which">
            <button v-for="v in [['open', 'Open'], ['closed', 'Closed'], ['all', 'All']]" :key="v[0]" type="button" class="rounded-md px-3 py-1.5" :class="filters.view === v[0] ? 'bg-card font-semibold shadow-sm' : ''" @click="go({ view: v[0] })">{{ v[1] }}</button>
        </nav>
        <form class="flex min-w-0 flex-1 gap-2" @submit.prevent="go({})">
            <input v-model="q" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-1.5" placeholder="Reference or title" aria-label="Search tenders" />
        </form>
        <button v-if="filters.owner || filters.region" type="button" class="text-muted underline" @click="go({ owner: undefined, region: undefined })">All {{ groupBy === 'region' ? 'regions' : 'people' }}</button>
    </div>

    <div v-if="groups.length > 1" class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
        <div v-for="g in groups" :key="g.name" class="rounded-xl border border-line bg-card p-3 text-sm">
            <p class="font-medium">{{ g.name }}</p>
            <p class="text-muted">{{ g.count }} {{ g.count === 1 ? 'tender' : 'tenders' }} · {{ money(g.value) }}<template v-if="g.dueSoon"> · <span class="text-warn">{{ g.dueSoon }} due in 7 days</span></template></p>
        </div>
    </div>

    <ul class="mt-4 space-y-2">
        <li v-for="t in tenders" :key="t.id">
            <Link :href="`/tenders/${t.id}`" class="block rounded-xl border bg-card p-3 hover:border-brand" :class="t.waitsForMe ? 'border-brand' : 'border-line'">
                <p class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="rounded-full bg-chip px-2 py-0.5">{{ t.portal }}</span>
                    <span class="rounded-full px-2 py-0.5" :class="tone(t.stage)">{{ t.stageLabel }}</span>
                    <span v-if="t.waitsForMe" class="font-semibold text-brand">waits for you</span>
                </p>
                <p class="mt-1 font-medium">{{ t.title }}</p>
                <p class="text-sm text-muted">{{ t.buyer }} · {{ money(t.value) }} · {{ t.owner }}</p>
                <p class="text-sm"><span class="text-muted">{{ t.reference }}</span> · <span :class="t.dueInDays !== null && t.dueInDays >= 0 && t.dueInDays <= 7 ? 'text-warn' : 'text-muted'">{{ dueText(t) }}</span></p>
            </Link>
        </li>
    </ul>
    <p v-if="!tenders.length" class="mt-6 text-muted">No tender here.</p>
</template>
