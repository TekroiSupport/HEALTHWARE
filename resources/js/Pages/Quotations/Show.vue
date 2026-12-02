<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    version: { type: Object, required: true },
    seesMsp: { type: Boolean, required: true },
    seesMargin: { type: Boolean, required: true },
    canEdit: { type: Boolean, required: true },
    canSubmit: { type: Boolean, default: false },
    canIssue: { type: Boolean, default: false },
    canDecide: { type: Boolean, default: false },
    history: { type: Array, default: () => [] },
    validUntil: { type: String, default: null },
    rmMspLimit: { type: Number, required: true },
});
const submitErrors = computed(() => {
    const e = page.props.errors?.submit;
    return e ? (Array.isArray(e) ? e : [e]) : [];
});
function submitForApproval() {
    router.post(`/quotations/${props.version.id}/submit`, {}, { preserveScroll: true });
}
function issueIt() {
    if (confirm('Issue this quotation? It goes to SAP and earlier issued versions are superseded.')) {
        router.post(`/quotations/${props.version.id}/issue`, {}, { preserveScroll: true });
    }
}

const page = usePage();
const status = computed(() => page.props.flash?.status);
const v = computed(() => props.version);
const budgetary = computed(() => v.value.category === 'BQ');

const form = useForm({
    lines: props.version.lines.map((l) => ({ ...l, item_code: l.itemCode, discount_percent: l.discountPercent, msp_reason: l.mspReason ?? '' })),
    remarks: props.version.remarks ?? '',
});
watch(() => props.version, (nv) => {
    form.lines = nv.lines.map((l) => ({ ...l, item_code: l.itemCode, discount_percent: l.discountPercent, msp_reason: l.mspReason ?? '' }));
    form.defaults();
});

// on-screen arithmetic only, so the user sees the effect while typing; the server
// recalculates everything when the draft is saved
const net = (l) => Math.round(l.mrp * (1 - Math.min(100, Math.max(0, Number(l.discount_percent) || 0)) / 100) * 100) / 100;
const below = (l) => (l.msp && net(l) < l.msp ? Math.round(((l.msp - net(l)) / l.msp) * 10000) / 100 : 0);
const total = computed(() => form.lines.reduce((t, l) => t + net(l) * (Number(l.quantity) || 0), 0));
const lineError = (i, f) => form.errors[`lines.${i}.${f}`];

const search = ref('');
const found = ref([]);
let timer;
watch(search, (q) => {
    clearTimeout(timer);
    if (!q.trim()) {
        found.value = [];
        return;
    }
    timer = setTimeout(async () => {
        const r = await fetch(`/quotations/${v.value.id}/items?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
        found.value = r.ok ? await r.json() : [];
    }, 250);
});
function add(item) {
    if (form.lines.some((l) => l.item_code === item.itemCode)) return;
    form.lines.push({ ...item, item_code: item.itemCode, quantity: 1, discount_percent: 0, msp_reason: '' });
    search.value = '';
    found.value = [];
}
function save() {
    form.transform((d) => ({
        remarks: d.remarks || null,
        lines: d.lines.map((l) => ({ item_code: l.item_code, quantity: l.quantity, discount_percent: budgetary.value ? 0 : l.discount_percent, msp_reason: l.msp_reason || null })),
    })).put(`/quotations/${v.value.id}`, { preserveScroll: true });
}
const input = 'w-full rounded-lg border border-line bg-card px-2 py-1.5';
</script>

<template>
    <Head :title="`${v.number} v${v.version}`" />
    <Link :href="`/opportunities/${v.opportunity.id}`" class="text-sm text-muted underline">‹ {{ v.opportunity.title }}</Link>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ v.number }} <span class="text-muted">v{{ v.version }}</span> · {{ v.categoryLabel }}</h1>
            <p class="mt-1 text-muted">
                {{ v.opportunity.account }} · {{ v.opportunity.principal }} ·
                <span class="rounded-full bg-chip px-2 py-0.5 font-medium text-ink">{{ v.statusLabel }}</span>
                <template v-if="validUntil"> · valid until {{ validUntil }}</template>
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a :href="`/quotations/${v.id}/print`" target="_blank" rel="noopener" class="rounded-lg border border-line bg-card px-4 py-2 text-sm font-medium">Print</a>
            <Link v-if="canDecide" :href="`/approvals?version=${v.id}`" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink">Decide</Link>
            <button v-if="canIssue" type="button" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink" @click="issueIt">Issue</button>
        </div>
        <nav v-if="v.others.length > 1" aria-label="Versions">
            <label for="ver" class="sr-only">Version</label>
            <select id="ver" class="rounded-lg border border-line bg-card px-3 py-2 text-sm" @change="(e) => $inertia.visit(`/quotations/${e.target.value}`)">
                <option v-for="o in v.others" :key="o.id" :value="o.id" :selected="o.current">{{ o.label }}</option>
            </select>
        </nav>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <section class="mt-4 grid gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-line bg-card p-4"><p class="text-xl font-semibold">{{ money(canEdit ? total : v.totalNet) }}</p><p class="text-sm text-muted">Net value · MRP {{ money(v.totalMrp) }}</p></div>
        <div class="rounded-xl border bg-card p-4 sm:col-span-2" :class="v.blocked ? 'border-bad' : 'border-line'">
            <p class="font-semibold">{{ v.blocked ? 'Cannot be routed' : v.route }}</p>
            <p v-if="v.blocked" class="text-sm text-bad">{{ v.blocked }}</p>
            <p v-else class="text-sm text-muted">
                Bands for {{ v.opportunity.principal }}: {{ v.bands || 'none set' }}<template v-if="seesMsp"> · below MSP goes to the RM; more than {{ rmMspLimit }}% below also to the NSM</template>
            </p>
            <p v-if="canEdit && form.isDirty" class="mt-1 text-sm font-medium">Save to recalculate the route.</p>
        </div>
    </section>

    <section class="mt-6 rounded-xl border border-line bg-card">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
            <h2 class="font-semibold">Lines</h2>
            <span v-if="budgetary" class="text-sm text-muted">A budgetary quote is at MRP: no discounts.</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs tracking-wide text-muted uppercase">
                    <tr>
                        <th class="px-3 py-2 font-medium">Item</th>
                        <th class="px-3 py-2 text-right font-medium">Qty</th>
                        <th class="px-3 py-2 text-right font-medium">MRP</th>
                        <th class="px-3 py-2 text-right font-medium">Disc %</th>
                        <th class="px-3 py-2 text-right font-medium">Net / unit</th>
                        <th class="px-3 py-2 text-right font-medium">Net total</th>
                        <th v-if="seesMsp" class="px-3 py-2 text-right font-medium">MSP <span class="normal-case">(screen only)</span></th>
                        <th v-if="seesMargin" class="px-3 py-2 text-right font-medium">GM %</th>
                        <th v-if="canEdit" class="px-3 py-2"><span class="sr-only">Remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="(l, i) in form.lines" :key="l.item_code">
                        <tr class="border-t border-line align-top">
                            <td class="px-3 py-2">
                                <p class="font-medium">{{ l.name }}</p>
                                <p class="text-xs text-muted">{{ l.partNumber ?? l.item_code }}</p>
                                <p v-if="lineError(i, 'item_code')" class="text-xs text-bad">{{ lineError(i, 'item_code') }}</p>
                            </td>
                            <td class="w-20 px-3 py-2 text-right">
                                <input v-if="canEdit" v-model="l.quantity" type="number" min="0" step="any" :class="input" class="text-right" :aria-label="`Quantity of ${l.name}`" />
                                <span v-else>{{ l.quantity }}</span>
                            </td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">{{ money(l.mrp) }}</td>
                            <td class="w-24 px-3 py-2 text-right">
                                <input
                                    v-if="canEdit && !budgetary"
                                    v-model="l.discount_percent"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    :class="input"
                                    class="text-right"
                                    :aria-label="`Discount on ${l.name}`"
                                />
                                <span v-else>{{ l.discount_percent }}%</span>
                            </td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">{{ money(net(l)) }}</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">{{ money(net(l) * (Number(l.quantity) || 0)) }}</td>
                            <td v-if="seesMsp" class="px-3 py-2 text-right whitespace-nowrap">
                                {{ l.msp ? money(l.msp) : '—' }}
                                <span v-if="below(l)" class="mt-1 block rounded-full bg-bad px-2 py-0.5 text-xs text-white">{{ below(l) }}% below</span>
                            </td>
                            <td v-if="seesMargin" class="px-3 py-2 text-right">{{ l.marginPercent ?? '—' }}</td>
                            <td v-if="canEdit" class="px-3 py-2 text-right">
                                <button type="button" class="text-sm text-muted underline" @click="form.lines.splice(i, 1)">Remove</button>
                            </td>
                        </tr>
                        <tr v-if="seesMsp && below(l)" class="bg-bg">
                            <td :colspan="seesMargin ? 9 : 8" class="px-3 pb-3">
                                <label :for="`reason-${i}`" class="text-sm font-medium">Why below MSP <span class="text-bad">*</span></label>
                                <input v-if="canEdit" :id="`reason-${i}`" v-model="l.msp_reason" :class="input" class="mt-1" maxlength="250" placeholder="Needed before the quotation goes for approval" />
                                <p v-else class="text-sm">{{ l.msp_reason || '—' }}</p>
                            </td>
                        </tr>
                    </template>
                    <tr v-if="form.lines.length === 0"><td class="px-3 py-4 text-muted" colspan="9">No lines yet.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="canEdit" class="border-t border-line p-4">
            <label for="item-search" class="text-sm font-medium">Add an item ({{ v.opportunity.principal }})</label>
            <input id="item-search" v-model="search" type="search" class="mt-1 w-full max-w-md rounded-lg border border-line bg-card px-3 py-2" placeholder="Name, item code or part number" autocomplete="off" />
            <ul v-if="found.length" class="mt-2 max-w-md divide-y divide-line rounded-lg border border-line" role="listbox">
                <li v-for="it in found" :key="it.itemCode">
                    <button type="button" class="flex w-full justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-bg" @click="add(it)">
                        <span>{{ it.name }} <span class="text-muted">· {{ it.partNumber ?? it.itemCode }}</span></span>
                        <span class="whitespace-nowrap">{{ money(it.mrp) }}</span>
                    </button>
                </li>
            </ul>
            <p v-else-if="search" class="mt-2 text-sm text-muted">No {{ v.opportunity.principal }} item matches.</p>
        </div>
    </section>

    <section class="mt-6 max-w-3xl">
        <label for="remarks" class="text-sm font-medium">Remarks</label>
        <textarea v-if="canEdit" id="remarks" v-model="form.remarks" class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2" rows="2" maxlength="2000" />
        <p v-else id="remarks" class="mt-1">{{ v.remarks || '—' }}</p>
    </section>

    <div v-if="canEdit" class="mt-6 flex flex-wrap items-center gap-3">
        <button type="button" class="rounded-lg border border-line bg-card px-5 py-2.5 font-semibold disabled:opacity-60" :disabled="form.processing" @click="save">Save draft</button>
        <button
            v-if="canSubmit"
            type="button"
            class="rounded-lg bg-brand px-5 py-2.5 font-semibold text-brand-ink disabled:opacity-60"
            :disabled="form.isDirty || form.processing"
            :title="form.isDirty ? 'Save first' : ''"
            @click="submitForApproval"
        >
            {{ v.route === 'No approval needed' ? 'Mark approved (no approval needed)' : 'Submit for approval' }}
        </button>
        <span v-if="v.missingMspReasons.length" class="text-sm text-bad">{{ v.missingMspReasons.length }} line(s) below MSP still need a reason.</span>
        <span v-if="form.isDirty" class="text-sm text-muted">Save before submitting.</span>
    </div>
    <ul v-if="submitErrors.length" class="mt-3 list-disc pl-5 text-sm text-bad" role="alert">
        <li v-for="e in submitErrors" :key="e">{{ e }}</li>
    </ul>

    <section v-if="history.length" class="mt-8 max-w-3xl rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Approval history</h2>
        <ol class="divide-y divide-line">
            <li v-for="(h, i) in history" :key="i" class="p-4 text-sm">
                <p class="font-medium">{{ h.text }}</p>
                <p class="text-muted">{{ h.at }} · {{ h.by }}</p>
                <p v-if="h.remarks" class="mt-1">“{{ h.remarks }}”</p>
            </li>
        </ol>
    </section>
</template>
