<script setup>
/**
 * A tender (docs/SPEC.md section 23.4; prototype "Tenders" detail): go / no-go, key dates, the
 * compliance matrix, the log of queries and representations, EMD and the result.
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import TenderFields from '../../Components/TenderFields.vue';
import { money } from '../../money.js';

const props = defineProps({
    tender: { type: Object, required: true },
    canWork: { type: Boolean, required: true },
    canDecide: { type: Boolean, required: true },
    options: { type: Object, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const t = computed(() => props.tender);
const work = computed(() => props.canWork && t.value.open);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const post = (url, data, extra = {}) => router.post(url, data, { preserveScroll: true, ...extra });

// details
const editing = ref(false);
const buyer = ref({ id: t.value.buyer.id, name: t.value.buyer.name, sub: '' });
const details = useForm({});
function edit() {
    const d = props.tender;
    Object.assign(details, { portal: props.options.portals.find((p) => p.label === d.portal)?.code ?? '', reference: d.reference, title: d.title, account_id: d.buyer.id, item: d.item,
        quantity: d.quantity, estimated_value: d.value, principal_id: props.options.principals.find((p) => p.name === d.principal)?.id ?? '',
        product: props.options.products.find((p) => p.label === d.product)?.code ?? '', owner_id: '',
        ...Object.fromEntries(d.dates.map((x) => [x.field, x.value ?? ''])) });
    editing.value = true;
}
function saveDetails() {
    details.transform((d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]))).put(`/tenders/${t.value.id}`, { preserveScroll: true, onSuccess: () => (editing.value = false) });
}

// go / no-go
const rec = reactive({ recommendation: 'GO', reason: '', ...props.tender.checklistAnswers });
const approver = computed(() => (Number(t.value.value) > t.value.nsmAbove ? 'NSM' : 'RM'));
const decision = ref('');

// moves
const reason = ref('');
const result = reactive({ our_price: t.value.result.ourPrice ?? '', our_rank: t.value.result.ourRank ?? '', bids: t.value.result.bids.length ? [...t.value.result.bids] : [{ bidder: '', price: '', rank: 2 }] });
function move(to, extra = {}) {
    post(`/tenders/${t.value.id}/move`, { to, reason: reason.value || null, ...extra });
}
function recordResult() {
    const bids = result.bids.filter((b) => b.bidder && b.price !== '');
    move(Number(result.our_rank) === 1 ? 'WON' : 'LOST', { our_price: result.our_price, our_rank: result.our_rank, bids });
}

// compliance matrix
const paste = ref('');
const rows = reactive({});
// each clause's edit state, kept for clauses already open and added for new ones
watch(() => props.tender.clauses, (cs) => {
    for (const c of cs) {
        rows[c.id] ??= { response: c.response ?? '', status: c.status, source_library_item_id: c.sourceId ?? '', source_note: c.sourceNote ?? '' };
    }
}, { immediate: true });
function saveClause(c) {
    const r = rows[c.id];
    router.put(`/tenders/${t.value.id}/clauses/${c.id}`, { ...r, source_library_item_id: r.source_library_item_id || null }, { preserveScroll: true });
}
function addClauses() {
    post(`/tenders/${t.value.id}/clauses`, { paste: paste.value }, { onSuccess: () => (paste.value = '') });
}
const STATUS = { PENDING: 'No answer yet', COMPLIED: 'Complied', DEVIATION: 'Deviation', NOT_COMPLIED: 'Not complied' };
const statusTone = { COMPLIED: 'text-brand', DEVIATION: 'text-warn', NOT_COMPLIED: 'text-bad', PENDING: 'text-muted' };

// log
const KINDS = { PRE_BID_QUERY: 'Pre-bid query', REPRESENTATION: 'Competitor representation', CORRIGENDUM: 'Corrigendum' };
const logForm = useForm({ kind: 'PRE_BID_QUERY', logged_on: new Date().toISOString().slice(0, 10), clause_no: '', raised_by: 'Healthware', summary: '', response_due_on: '' });
const logging = ref(false);
function addLog() {
    logForm.transform((d) => ({ ...d, clause_no: d.clause_no || null, response_due_on: d.response_due_on || null })).post(`/tenders/${t.value.id}/log`, { preserveScroll: true, onSuccess: () => { logForm.reset('summary', 'clause_no'); logging.value = false; } });
}
function setLog(l, st) {
    router.put(`/tenders/${t.value.id}/log/${l.id}`, { status: st, response: l.response }, { preserveScroll: true });
}

// EMD
const emd = reactive({ emd_amount: t.value.emd.amount ?? '', emd_instrument: t.value.emd.instrument ?? 'BG', emd_reference: t.value.emd.reference ?? '', emd_valid_until: t.value.emd.validUntil ?? '' });
function setEmd(to) {
    post(`/tenders/${t.value.id}/emd`, { emd_status: to, ...Object.fromEntries(Object.entries(emd).map(([k, v]) => [k, v === '' ? null : v])) });
}
const EMD = { NOT_ISSUED: 'Not issued', SUBMITTED: 'Submitted', REFUNDED: 'Refunded', FORFEITED: 'Forfeited', EXEMPT: 'Exempt (MSE / startup)' };
const opp = ref(t.value.opportunity?.id ?? '');
</script>

<template>
    <Head :title="`${tender.reference} · Tender`" />
    <Link href="/tenders" class="text-sm text-muted underline">‹ Tenders</Link>
    <p class="mt-2 flex flex-wrap items-center gap-2 text-sm">
        <span class="rounded-full bg-chip px-2 py-0.5">{{ tender.portal }}</span><span class="text-muted">{{ tender.reference }}</span>
        <span class="rounded-full px-2 py-0.5" :class="tender.stage === 'WON' ? 'bg-brand text-brand-ink' : tender.stage === 'GO_PENDING' ? 'bg-warn-soft text-warn' : 'bg-chip'">{{ tender.stageLabel }}</span>
    </p>
    <h1 class="mt-1 text-2xl font-semibold">{{ tender.title }}</h1>
    <p class="mt-1 text-muted">
        Buyer: {{ tender.buyer.name }} · {{ tender.quantity }} × {{ tender.item }} · est. {{ money(tender.value) }}<template v-if="tender.principal"> · {{ tender.principal }}</template><template v-if="tender.product"> · {{ tender.product }}</template> · owner {{ tender.owner }}
        <template v-if="tender.opportunity"> · <Link :href="`/opportunities/${tender.opportunity.id}`" class="text-brand underline">{{ tender.opportunity.title }}</Link></template>
    </p>
    <p v-if="tender.closedReason" class="mt-1 text-sm">{{ tender.stageLabel }} on {{ tender.closedOn }}: {{ tender.closedReason }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-for="k in ['stage', 'bid_due_on', 'clauses', 'emd', 'result', 'reason', 'emd_status', 'emd_amount', 'paste', 'response', 'recommendation', 'remarks']" v-show="errors[k]" :key="k" class="mt-2 rounded-lg bg-bad/10 px-3 py-2 text-sm text-bad" role="alert">{{ errors[k] }}</p>

    <div class="mt-3 flex flex-wrap gap-2 text-sm">
        <button v-if="work && !editing" type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="edit">Edit details and dates</button>
        <template v-if="canWork">
            <select v-model="opp" class="rounded-lg border border-line bg-card px-2 py-1.5" aria-label="Linked opportunity">
                <option value="">No linked opportunity</option>
                <option v-for="o in options.opportunities" :key="o.id" :value="o.id">{{ o.title }}</option>
            </select>
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="post(`/tenders/${tender.id}/opportunity`, { opportunity_id: opp || null })">Link</button>
        </template>
    </div>
    <form v-if="editing" class="mt-3 rounded-xl border border-line bg-card p-4" novalidate @submit.prevent="saveDetails">
        <TenderFields v-model:buyer="buyer" :form="details" :options="options" />
        <div class="mt-3 flex gap-2"><button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Save</button><button type="button" class="rounded-lg border border-line px-4 py-2" @click="editing = false">Cancel</button></div>
    </form>

    <!-- what happens next -->
    <section class="mt-4 rounded-xl border border-brand bg-card p-4 text-sm">
        <template v-if="tender.stage === 'CAPTURED' || (tender.stage === 'GO_PENDING' && !canDecide)">
            <p v-if="tender.decisionRemarks" class="mb-2"><b>Sent back by {{ tender.decidedBy }}:</b> {{ tender.decisionRemarks }}</p>
            <template v-if="tender.stage === 'GO_PENDING'">
                <p><b>{{ tender.recommendation === 'GO' ? 'Go' : 'No-go' }}</b> recommended by {{ tender.recommendedBy }}: {{ tender.recommendationReason }}</p>
                <p class="text-muted">Waiting for the {{ tender.approverRole }}.</p>
            </template>
            <form v-else-if="work" class="grid gap-3" @submit.prevent="post(`/tenders/${tender.id}/recommend`, rec)">
                <p class="font-semibold">Recommend go or no-go · decided by the {{ approver }}{{ approver === 'NSM' ? ' (above ' + money(tender.nsmAbove) + ')' : '' }}</p>
                <div class="flex gap-4"><label class="flex items-center gap-2"><input v-model="rec.recommendation" type="radio" value="GO" /> Go</label><label class="flex items-center gap-2"><input v-model="rec.recommendation" type="radio" value="NO_GO" /> No-go</label></div>
                <div class="flex flex-wrap gap-4">
                    <label class="flex items-center gap-2"><input v-model="rec.eligible" type="checkbox" /> Eligibility and turnover met</label>
                    <label class="flex items-center gap-2"><input v-model="rec.emdCapacity" type="checkbox" /> EMD and BG capacity available</label>
                    <label class="flex items-center gap-2"><input v-model="rec.l1Realistic" type="checkbox" /> L1 realistic</label>
                </div>
                <label for="rec-reason" class="font-medium">Why <span class="text-bad" aria-hidden="true">*</span></label>
                <textarea id="rec-reason" v-model="rec.reason" rows="2" :class="input" maxlength="2000" />
                <p v-if="errors.reason" class="text-bad">{{ errors.reason }}</p>
                <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Send to the {{ approver }}</button>
            </form>
        </template>
        <template v-else-if="tender.stage === 'GO_PENDING' && canDecide">
            <p><b>{{ tender.recommendation === 'GO' ? 'Go' : 'No-go' }}</b> recommended by {{ tender.recommendedBy }}: {{ tender.recommendationReason }}</p>
            <textarea v-model="decision" rows="2" :class="input" class="mt-2" placeholder="Remarks (needed to send back)" aria-label="Remarks" />
            <div class="mt-2 flex gap-2">
                <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="post(`/tenders/${tender.id}/decide`, { agree: true, remarks: decision || null })">Agree · {{ tender.recommendation === 'GO' ? 'go' : 'no-go' }}</button>
                <button type="button" class="rounded-lg border border-line px-4 py-2" @click="post(`/tenders/${tender.id}/decide`, { agree: false, remarks: decision })">Send back</button>
            </div>
        </template>
        <template v-else-if="tender.stage === 'GO' && work">
            <p>Go<template v-if="tender.decidedBy"> · by {{ tender.decidedBy }}</template>. When the bid is in, with the compliance matrix answered and the EMD submitted:</p>
            <button type="button" class="mt-2 rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="move('SUBMITTED')">Bid submitted</button>
        </template>
        <template v-else-if="tender.stage === 'SUBMITTED' && work">
            <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="move('TECHNICAL')">Technical bid opened</button>
        </template>
        <template v-else-if="tender.stage === 'TECHNICAL' && work">
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="move('FINANCIAL')">Qualified · financial bid opened</button>
                <input v-model="reason" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2" placeholder="Why not qualified" aria-label="Why not qualified" />
                <button type="button" class="rounded-lg border border-bad px-4 py-2 text-bad" @click="move('LOST')">Not qualified</button>
            </div>
        </template>
        <template v-else-if="tender.stage === 'FINANCIAL' && work">
            <p class="font-semibold">Result of the financial opening</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <label class="flex items-center gap-2">Our price ₹ <input v-model="result.our_price" type="number" min="0" class="w-36 rounded-lg border border-line bg-card px-2 py-1.5" /></label>
                <label class="flex items-center gap-2">Our rank L <input v-model="result.our_rank" type="number" min="1" class="w-16 rounded-lg border border-line bg-card px-2 py-1.5" /></label>
            </div>
            <p class="mt-2 font-medium">Other bidders</p>
            <div v-for="(b, i) in result.bids" :key="i" class="mt-1 flex flex-wrap gap-2">
                <input v-model="b.bidder" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-2 py-1.5" placeholder="Bidder" :aria-label="`Bidder ${i + 1}`" />
                <input v-model="b.price" type="number" min="0" class="w-32 rounded-lg border border-line bg-card px-2 py-1.5" placeholder="Price" :aria-label="`Price ${i + 1}`" />
                <input v-model="b.rank" type="number" min="1" class="w-16 rounded-lg border border-line bg-card px-2 py-1.5" :aria-label="`Rank ${i + 1}`" />
            </div>
            <button type="button" class="mt-1 text-brand underline" @click="result.bids.push({ bidder: '', price: '', rank: result.bids.length + 2 })">+ Another bidder</button>
            <div class="mt-2"><button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="recordResult">Record result · {{ Number(result.our_rank) === 1 ? 'won (L1)' : 'lost' }}</button></div>
        </template>
        <p v-else>{{ tender.stageLabel }}<template v-if="tender.decidedBy && tender.stage === 'NO_GO'"> · by {{ tender.decidedBy }}<template v-if="tender.recommendationReason"> · {{ tender.recommendationReason }}</template></template></p>
        <div v-if="work" class="mt-3 flex flex-wrap items-center gap-2 border-t border-line pt-3">
            <input v-model="reason" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-1.5" placeholder="Why the buyer cancelled" aria-label="Why the buyer cancelled" />
            <button type="button" class="rounded-lg border border-line px-3 py-1.5 text-muted" @click="move('CANCELLED')">Cancelled by buyer</button>
        </div>
    </section>

    <div class="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div class="min-w-0 space-y-4">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">Key dates</h2>
                <ol class="mt-2 grid gap-2 sm:grid-cols-3">
                    <li v-for="d in tender.dates" :key="d.field" class="rounded-lg border p-2" :class="d.past ? 'border-line text-muted' : d.date ? 'border-brand' : 'border-dashed border-line text-muted'">
                        <p class="text-xs">{{ d.label }}</p><p class="font-medium">{{ d.date ?? 'not set' }}</p>
                    </li>
                </ol>
                <p class="mt-2 text-xs text-muted">Reminders go to the owner before each date (and the bid due date to their manager too).</p>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Compliance matrix · clause by clause</h2>
                    <span class="text-sm" :class="tender.compliance.percent >= 80 ? 'text-brand' : 'text-warn'">
                        <template v-if="tender.compliance.total">{{ tender.compliance.percent }}% complied · {{ tender.compliance.complied }} of {{ tender.compliance.total }}<template v-if="tender.compliance.deviation"> · {{ tender.compliance.deviation }} deviation</template><template v-if="tender.compliance.notComplied"> · {{ tender.compliance.notComplied }} not complied</template><template v-if="tender.compliance.pending"> · {{ tender.compliance.pending }} no answer</template></template>
                        <template v-else>no clauses yet</template>
                    </span>
                </div>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="c in tender.clauses" :key="c.id" class="grid gap-2 px-4 py-3 md:grid-cols-[4rem_minmax(0,1fr)_minmax(0,1fr)]">
                        <span class="font-medium">{{ c.no }}</span>
                        <span>{{ c.requirement }}</span>
                        <div v-if="work" class="grid gap-1">
                            <textarea v-model="rows[c.id].response" rows="2" class="rounded-lg border border-line bg-card px-2 py-1" placeholder="Our response" :aria-label="`Response to ${c.no}`" />
                            <select v-model="rows[c.id].source_library_item_id" class="rounded-lg border border-line bg-card px-2 py-1" :aria-label="`Source document for ${c.no}`">
                                <option value="">Source: from the Library…</option>
                                <option v-for="s in options.sources" :key="s.id" :value="s.id">{{ s.title }}</option>
                            </select>
                            <input v-if="!rows[c.id].source_library_item_id" v-model="rows[c.id].source_note" class="rounded-lg border border-line bg-card px-2 py-1" placeholder="…or name the source" maxlength="150" :aria-label="`Source note for ${c.no}`" />
                            <div class="flex flex-wrap items-center gap-2">
                                <select v-model="rows[c.id].status" class="rounded-lg border border-line bg-card px-2 py-1" :aria-label="`Status of ${c.no}`"><option v-for="(l, k) in STATUS" :key="k" :value="k">{{ l }}</option></select>
                                <button type="button" class="rounded-lg border border-brand px-3 py-1 text-brand" @click="saveClause(c)">Save</button>
                                <button type="button" class="text-xs text-muted underline" @click="router.delete(`/tenders/${tender.id}/clauses/${c.id}`, { preserveScroll: true })">Remove</button>
                            </div>
                        </div>
                        <div v-else>
                            <p>{{ c.response ?? '—' }}<span v-if="c.source" class="text-muted"> · {{ c.source }}</span></p>
                            <p :class="statusTone[c.status]">{{ STATUS[c.status] }}</p>
                        </div>
                    </li>
                </ul>
                <div v-if="work" class="border-t border-line p-4 text-sm">
                    <label for="paste" class="font-medium">Add clauses: paste from the tender document, one a line, "number | requirement"</label>
                    <textarea id="paste" v-model="paste" rows="3" :class="input" class="mt-1" placeholder="3.1 | Transducers: convex, linear, laparoscopic&#10;3.2 | Needle guidance software" />
                    <button type="button" class="mt-2 rounded-lg border border-brand px-3 py-1.5 text-brand" @click="addClauses">Add clauses</button>
                    <Link href="/library?type=TENDER_TEMPLATE" class="ml-3 text-brand underline">Tender templates in the Library</Link>
                </div>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Pre-bid queries, representations and corrigenda</h2>
                    <button v-if="work && !logging" type="button" class="text-sm text-brand underline" @click="logging = true">+ Log</button>
                </div>
                <form v-if="logging" class="grid gap-2 border-b border-line p-4 text-sm sm:grid-cols-3" novalidate @submit.prevent="addLog">
                    <select v-model="logForm.kind" :class="input" aria-label="Kind"><option v-for="(l, k) in KINDS" :key="k" :value="k">{{ l }}</option></select>
                    <input v-model="logForm.logged_on" type="date" :class="input" aria-label="Date" />
                    <input v-model="logForm.clause_no" :class="input" placeholder="Clause" aria-label="Clause" maxlength="20" />
                    <input v-model="logForm.raised_by" :class="input" placeholder="Raised by" aria-label="Raised by" maxlength="100" />
                    <input v-model="logForm.response_due_on" type="date" :class="input" aria-label="Response due" />
                    <span class="self-center text-xs text-muted">← response due</span>
                    <textarea v-model="logForm.summary" rows="2" :class="input" class="sm:col-span-3" placeholder="Summary" aria-label="Summary" />
                    <p v-for="k in ['summary', 'raised_by', 'logged_on']" v-show="logForm.errors[k]" :key="k" class="text-bad sm:col-span-3">{{ logForm.errors[k] }}</p>
                    <div class="flex gap-2 sm:col-span-3"><button type="submit" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink">Log</button><button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="logging = false">Cancel</button></div>
                </form>
                <p v-if="!tender.log.length" class="p-4 text-sm text-muted">Nothing logged.</p>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="l in tender.log" :key="l.id" class="px-4 py-3">
                        <p><span class="font-medium">{{ KINDS[l.kind] }}</span> · {{ l.on }}<template v-if="l.clause"> · clause {{ l.clause }}</template> · {{ l.by }} · <span :class="l.overdue ? 'text-bad' : 'text-muted'">{{ l.status.toLowerCase() }}<template v-if="l.due"> · response due {{ l.due }}</template></span></p>
                        <p>{{ l.summary }}</p>
                        <p v-if="l.response" class="text-muted">Response: {{ l.response }}</p>
                        <div v-if="work && l.status === 'OPEN'" class="mt-1 flex flex-wrap gap-2">
                            <input v-model="l.response" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-2 py-1" placeholder="Response" :aria-label="`Response to ${l.summary}`" />
                            <button type="button" class="rounded-lg border border-line px-2 py-1" @click="setLog(l, 'ANSWERED')">Answered</button>
                            <button type="button" class="rounded-lg border border-line px-2 py-1" @click="setLog(l, 'CLOSED')">Close</button>
                        </div>
                    </li>
                </ul>
            </section>
        </div>

        <aside class="min-w-0 space-y-4 text-sm">
            <section class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">EMD · {{ EMD[tender.emd.status] }}</h2>
                <p class="text-muted"><template v-if="tender.emd.amount">{{ money(tender.emd.amount) }} · {{ tender.emd.instrument }}<template v-if="tender.emd.reference"> · {{ tender.emd.reference }}</template><template v-if="tender.emd.validUntil"> · valid till {{ tender.emd.validUntil }}</template></template><template v-if="tender.emd.statusOn"> · since {{ tender.emd.statusOn }}</template></p>
                <div v-if="canWork && tender.stage !== 'NO_GO'" class="mt-2 grid gap-2">
                    <input v-model="emd.emd_amount" type="number" min="0" :class="input" placeholder="Amount ₹" aria-label="EMD amount" />
                    <select v-model="emd.emd_instrument" :class="input" aria-label="Instrument"><option value="BG">Bank guarantee</option><option value="DD">Demand draft</option><option value="ONLINE">Online payment</option><option value="FDR">FDR</option></select>
                    <input v-model="emd.emd_reference" :class="input" placeholder="Reference / bank" aria-label="EMD reference" maxlength="100" />
                    <input v-model="emd.emd_valid_until" type="date" :class="input" aria-label="Valid until" />
                    <div class="flex flex-wrap gap-2">
                        <button v-if="tender.emd.status === 'NOT_ISSUED'" type="button" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" @click="setEmd('SUBMITTED')">Submitted</button>
                        <button v-if="tender.emd.status === 'NOT_ISSUED'" type="button" class="rounded-lg border border-line px-3 py-1.5" @click="setEmd('EXEMPT')">Exempt</button>
                        <template v-if="tender.emd.status === 'SUBMITTED'">
                            <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="setEmd('SUBMITTED')">Save</button>
                            <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="setEmd('REFUNDED')">Refunded</button>
                            <button type="button" class="rounded-lg border border-bad px-3 py-1.5 text-bad" @click="setEmd('FORFEITED')">Forfeited</button>
                        </template>
                    </div>
                </div>
            </section>
            <section class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">Go / no-go checklist</h2>
                <ul class="mt-2 space-y-1">
                    <li v-for="c in tender.checklist" :key="c.item" class="flex gap-2"><span :class="c.ok ? 'text-brand' : 'text-warn'">{{ c.ok ? '✓' : '!' }}</span><span>{{ c.item }}</span></li>
                </ul>
                <p class="mt-2 text-xs text-muted">Approver: RM · NSM above {{ money(tender.nsmAbove) }}. The Sales Exec recommends; the approver is told in the app.</p>
            </section>
            <section class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">Result</h2>
                <template v-if="tender.result.ourRank">
                    <p class="mt-1">Healthware · L{{ tender.result.ourRank }} · {{ money(tender.result.ourPrice) }}</p>
                    <p v-for="b in tender.result.bids" :key="b.bidder">{{ b.bidder }} · L{{ b.rank }} · {{ money(b.price) }}</p>
                </template>
                <p v-else class="mt-1 text-muted">Recorded after the financial opening: L1 and the competitors' prices.</p>
            </section>
        </aside>
    </div>
</template>
