<script setup>
/**
 * Universe, the market master (docs/SPEC.md section 23.2; prototype "Universe"): every hospital in
 * scope, customer or prospect, by fit for a principal. Options in a group are alternatives; groups
 * combine (AND across groups).
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    steward: { type: Boolean, default: false },
    counts: { type: Object, required: true },
    groups: { type: Array, required: true },
    filters: { type: Object, required: true },
    search: { type: String, default: '' },
    principals: { type: Array, required: true },
    principal: { type: Object, default: null },
    rule: { type: Object, default: null },
    rows: { type: Array, required: true },
    pages: { type: Object, required: true },
    segments: { type: Array, required: true },
    canEditRules: { type: Boolean, required: true },
    canProfile: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const q = ref(props.search);
const showFilters = ref(false);
const segmentName = ref('');
const naming = ref(false);
const n = (v) => Number(v).toLocaleString('en-IN');
const active = computed(() => props.groups.flatMap((g) => g.options.filter((o) => (props.filters[g.key] ?? []).includes(o.value)).map((o) => `${g.label}: ${o.label}`)));

function go(params) {
    router.get('/universe', { ...props.filters, principal: props.principal?.id, q: q.value || undefined, ...params }, { preserveState: true, preserveScroll: true });
}
function toggle(group, value) {
    const now = props.filters[group] ?? [];
    go({ [group]: now.includes(value) ? now.filter((v) => v !== value) : [...now, value], page: undefined });
}
function clearAll() {
    router.get('/universe', { principal: props.principal?.id }, { preserveState: true });
}
function applySegment(s) {
    router.get('/universe', { ...s.filters, principal: s.principal_id ?? props.principal?.id });
}
function saveSegment() {
    router.post('/universe/segments', { name: segmentName.value, filters: props.filters, principal_id: props.principal?.id }, {
        preserveScroll: true,
        onSuccess: () => { naming.value = false; segmentName.value = ''; },
    });
}
function removeSegment(s) {
    router.delete(`/universe/segments/${s.id}`, { preserveScroll: true });
}
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
const bandTone = { Prospect: 'bg-brand text-brand-ink', 'Watch list': 'bg-warn-soft text-warn', 'Low fit': 'bg-chip text-muted' };
</script>

<template>
    <Head title="Universe" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Universe</h1>
            <p class="mt-1 text-muted">{{ n(counts.hospitals) }} {{ counts.hospitals === 1 ? 'hospital' : 'hospitals' }} · {{ n(counts.doctors) }} {{ counts.doctors === 1 ? 'doctor' : 'doctors' }} in your scope · filters combine (AND across groups)<template v-if="steward"> · <Link href="/universe/steward" class="text-brand underline">Steward queue: possible duplicates</Link></template></p>
        </div>
        <label class="flex items-center gap-2 text-sm">Fit for
            <select class="rounded-lg border border-line bg-card px-2 py-1.5" :value="principal?.id" @change="go({ principal: $event.target.value, page: undefined })">
                <option v-for="p in principals" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
        </label>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-4 grid gap-4 lg:grid-cols-[15rem_minmax(0,1fr)_17rem]">
        <aside class="min-w-0">
            <button type="button" class="mb-2 w-full rounded-lg border border-line bg-card px-3 py-2 text-left text-sm lg:hidden" :aria-expanded="showFilters" @click="showFilters = !showFilters">
                Filters{{ active.length ? ` · ${active.length}` : '' }} {{ showFilters ? '▴' : '▾' }}
            </button>
            <div class="space-y-3 rounded-xl border border-line bg-card p-3" :class="showFilters ? '' : 'hidden lg:block'">
                <div v-for="g in groups" :key="g.key">
                    <p class="text-xs font-semibold tracking-wide text-muted uppercase">{{ g.label }}</p>
                    <div class="mt-1 flex flex-wrap gap-1.5">
                        <button v-for="o in g.options" :key="o.value" type="button" class="rounded-full border px-2.5 py-0.5 text-xs" :class="chip((filters[g.key] ?? []).includes(o.value))" :aria-pressed="(filters[g.key] ?? []).includes(o.value)" @click="toggle(g.key, o.value)">{{ o.label }}</button>
                    </div>
                </div>
                <div class="border-t border-line pt-3 text-sm">
                    <button v-if="active.length && !naming" type="button" class="w-full rounded-lg border border-brand px-3 py-1.5 font-medium text-brand" @click="naming = true">Save as segment</button>
                    <form v-if="naming" class="space-y-2" @submit.prevent="saveSegment">
                        <label for="seg-name" class="font-medium">Segment name</label>
                        <input id="seg-name" v-model="segmentName" class="w-full rounded-lg border border-line bg-card px-3 py-1.5" maxlength="120" />
                        <p v-if="page.props.errors?.name" class="text-bad">{{ page.props.errors.name }}</p>
                        <button type="submit" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink">Save</button>
                    </form>
                    <button v-if="active.length" type="button" class="mt-2 text-muted underline" @click="clearAll">Clear filters</button>
                    <template v-if="segments.length">
                        <p class="mt-3 text-xs font-semibold tracking-wide text-muted uppercase">My segments</p>
                        <ul class="mt-1 space-y-1">
                            <li v-for="s in segments" :key="s.id" class="flex items-center justify-between gap-2">
                                <button type="button" class="truncate text-left text-brand underline" @click="applySegment(s)">{{ s.name }}</button>
                                <button type="button" class="text-xs text-muted" :aria-label="`Remove ${s.name}`" @click="removeSegment(s)">✕</button>
                            </li>
                        </ul>
                    </template>
                </div>
            </div>
        </aside>

        <section class="min-w-0">
            <form class="flex gap-2" @submit.prevent="go({ page: undefined })">
                <input v-model="q" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2" placeholder="Hospital name or city" aria-label="Search hospitals" />
                <button type="submit" class="rounded-lg border border-line bg-card px-3 py-2">Search</button>
            </form>
            <p class="mt-3 text-sm text-muted">{{ n(counts.matching) }} {{ counts.matching === 1 ? 'hospital' : 'hospitals' }}<template v-if="active.length"> · {{ active.join(' · ') }}</template></p>
            <p v-if="!rule && principal" class="mt-2 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn">{{ principal.name }} has no fit rule yet, so there are no scores. {{ canEditRules ? 'Set one under Fit rules.' : 'Admin sets it.' }}</p>
            <ul class="mt-3 space-y-2">
                <li v-for="h in rows" :key="h.id" class="flex gap-3 rounded-xl border border-line bg-card p-3">
                    <span class="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-lg font-semibold" :class="h.score === null ? 'bg-chip text-muted' : h.band === 'Prospect' ? 'bg-brand text-brand-ink' : 'bg-chip'">{{ h.score ?? '—' }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-2">
                            <Link :href="`/universe/${h.id}`" class="font-medium hover:text-brand">{{ h.name }}</Link>
                            <span class="rounded-full bg-chip px-2 py-0.5 text-xs">{{ h.classification }}</span>
                            <span v-if="h.customer" class="rounded-full border border-brand px-2 py-0.5 text-xs text-brand">Customer · {{ h.customer }}</span>
                        </p>
                        <p class="text-sm text-muted">{{ h.meta }}</p>
                        <p v-if="h.reasons.length" class="mt-1 flex flex-wrap gap-1">
                            <span v-for="r in h.reasons" :key="r" class="rounded-full bg-chip px-2 py-0.5 text-xs">{{ r }}</span>
                        </p>
                        <p class="mt-1 text-xs" :class="h.verified ? 'text-muted' : 'text-warn'">{{ h.source }}</p>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-2">
                        <span v-if="h.band" class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="bandTone[h.band]">{{ h.band }}</span>
                        <span v-if="h.alsoFits.length" class="max-w-32 text-right text-xs text-muted">also fits {{ h.alsoFits.join(', ') }}</span>
                        <Link v-if="canProfile" :href="`/leads/new?account_id=${h.id}`" class="rounded-lg border border-brand px-3 py-1 text-sm font-medium text-brand">+ Lead</Link>
                    </div>
                </li>
            </ul>
            <p v-if="!rows.length" class="mt-4 text-muted">No hospital matches these filters.</p>
            <div v-if="pages.last > 1" class="mt-4 flex items-center gap-3 text-sm">
                <Link v-if="pages.prev" :href="pages.prev" preserve-scroll class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Previous</Link>
                <span class="text-muted">Page {{ pages.current }} of {{ n(pages.last) }}</span>
                <Link v-if="pages.next" :href="pages.next" preserve-scroll class="rounded-lg border border-line bg-card px-3 py-1.5">Next ›</Link>
            </div>
        </section>

        <aside class="min-w-0">
            <div class="rounded-xl border border-line bg-card p-3 text-sm">
                <p class="font-semibold">Fit rule · {{ principal?.name }}</p>
                <template v-if="rule">
                    <p class="mt-1 text-xs text-muted">v{{ rule.version }} effective {{ rule.from }} · score = sum of earned factors</p>
                    <ul class="mt-2 space-y-1">
                        <li v-for="(f, i) in rule.factors" :key="i" class="flex justify-between gap-2"><span>{{ f.label }}</span><b>{{ f.weight }}</b></li>
                    </ul>
                    <p class="mt-2 text-xs text-muted">Prospect ≥ {{ rule.prospectAt }} · Watch list {{ rule.watchAt }}–{{ rule.prospectAt - 1 }} · max 100</p>
                </template>
                <p v-else class="mt-1 text-muted">No rule yet.</p>
                <Link href="/universe/fit-rules" class="mt-2 inline-block text-brand underline">{{ canEditRules ? 'Set fit rules' : 'All fit rules' }}</Link>
            </div>
        </aside>
    </div>
</template>
