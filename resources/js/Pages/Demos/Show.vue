<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Field from '../../Components/Field.vue';
import { localDate } from '../../dates.js';

const props = defineProps({
    demo: { type: Object, required: true },
    unit: { type: Object, required: true },
    can: { type: Object, required: true },
    engineers: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    pcpndt: { type: Object, default: null },
    feedback: { type: Object, default: null },
    questions: { type: Array, default: () => [] },
    movement: { type: Object, required: true },
    postings: { type: Array, default: () => [] },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const d = computed(() => props.demo);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const mode = ref(null); // approve | reject | cancel | extend | refuse

const approve = useForm({
    cae_id: '',
    change_lines: false,
    lines: props.demo.lines.map((l) => ({ item_code: l.itemCode, quantity: l.quantity })),
    remarks: '',
});
const reject = useForm({ reason: '' });
const cancel = useForm({ reason: '' });
const extend = useForm({ ends_on: '', reason: '' });
const decide = useForm({ action: 'approve', remarks: '' });
const done = { preserveScroll: true, onSuccess: () => (mode.value = null) };

// PCPNDT: one upload form, the document chosen per row
const upload = useForm({ doc_type: '', file: null });
function sendFile(code, event) {
    upload.doc_type = code;
    upload.file = event.target.files[0] ?? null;
    upload.post(`/demos/${d.value.id}/pcpndt/documents`, { preserveScroll: true, forceFormData: true, onFinish: () => (event.target.value = '') });
}
const clear = useForm({ valid_until: '' });

const dispatchForm = useForm({ remarks: '' });
const back = useForm({ returned_on: localDate(0), condition: 'GOOD', remarks: '' });
const fb = useForm({ report: '', given_by: '', remarks: '', scores: {} });
const simple = useForm({});
const postingText = (p) => (p.status === 'posted' ? `In SAP${p.docNum ? ' · no. ' + p.docNum : ''}` : p.status === 'failed' ? 'Failed' : 'Not yet posted');

function sendApprove() {
    approve.transform((f) => (f.change_lines ? f : { cae_id: f.cae_id, remarks: f.remarks || null })).post(`/demos/${d.value.id}/approve`, done);
}
function decideExtension(action) {
    decide.action = action;
    decide.transform((f) => ({ action: f.action, remarks: f.remarks || null })).post(`/demos/${d.value.id}/extension`, done);
}
const nextDay = computed(() => {
    const [y, m, day] = d.value.endsOn.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, day + 1)).toISOString().slice(0, 10);
});
const minExtension = computed(() => (nextDay.value > localDate(0) ? nextDay.value : localDate(0)));
</script>

<template>
    <Head :title="`Demo ${demo.no}`" />
    <Link href="/demos" class="text-sm text-muted underline">‹ Demos</Link>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Demo {{ demo.no }}</h1>
            <p class="mt-1 text-muted">
                <Link :href="`/accounts/${demo.accountId}`" class="hover:text-brand">{{ demo.account }}</Link> ·
                <Link :href="`/opportunities/${demo.opportunity.id}`" class="hover:text-brand">{{ demo.opportunity.title }}</Link>
            </p>
        </div>
        <span class="rounded-full px-3 py-1 text-sm" :class="demo.status === 'REQUESTED' ? 'bg-brand text-brand-ink' : 'bg-chip'">{{ demo.statusLabel }}</span>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="errors.status" class="mt-4 rounded-lg bg-bad px-3 py-2 text-sm text-white" role="alert">{{ errors.status }}</p>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <section class="grid gap-4 rounded-xl border border-line bg-card p-4 text-sm sm:grid-cols-2">
                <div>
                    <p class="text-muted">Dates</p>
                    <p class="font-medium">{{ demo.dates }} · {{ demo.days }} {{ demo.days === 1 ? 'day' : 'days' }}</p>
                    <p v-if="demo.extended" class="text-muted">Extended; first booked to {{ demo.bookedEndsOn }}</p>
                </div>
                <div>
                    <p class="text-muted">Unit</p>
                    <p class="font-medium">{{ unit.serial }} · {{ unit.model }}</p>
                    <p class="text-muted">{{ unit.location }}<template v-if="unit.ultrasound"> · ultrasound: PCPNDT documents before dispatch</template></p>
                </div>
                <div>
                    <p class="text-muted">Requested by</p>
                    <p class="font-medium">{{ demo.requester }}</p>
                </div>
                <div>
                    <p class="text-muted">Clinical Apps Engineer</p>
                    <p class="font-medium">{{ demo.engineer ?? 'Allocated on approval' }}</p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-muted">Site</p>
                    <p>{{ demo.site }}</p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-muted">Why</p>
                    <p class="whitespace-pre-line">{{ demo.reason }}</p>
                </div>
            </section>

            <section v-if="demo.extensionTo" class="rounded-xl border border-warn bg-warn-soft p-4 text-sm text-warn">
                <p class="font-semibold">Extension to {{ demo.extensionTo }} waiting for approval</p>
                <p class="mt-1">{{ demo.extensionReason }}</p>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Bill of material</h2>
                <p v-if="demo.lines.length === 0" class="p-4 text-muted">Only the unit.</p>
                <ul v-else class="divide-y divide-line text-sm">
                    <li v-for="(l, i) in demo.lines" :key="i" class="flex justify-between gap-3 px-4 py-3">
                        <span>{{ l.description }} <span class="text-muted">· {{ l.itemCode }}</span></span>
                        <span class="whitespace-nowrap">× {{ l.quantity }}</span>
                    </li>
                </ul>
            </section>

            <section v-if="pcpndt" class="rounded-xl border bg-card" :class="demo.status === 'PCPNDT_PENDING' ? 'border-warn' : 'border-line'">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                    <h2 class="font-semibold">PCPNDT · {{ demo.account }}</h2>
                    <span v-if="pcpndt.validUntil" class="text-sm" :class="pcpndt.covers ? 'text-brand' : 'text-bad'">
                        Cleared, valid until {{ pcpndt.validUntil }}<template v-if="!pcpndt.covers"> · does not cover this demo</template>
                    </span>
                    <span v-else class="text-sm text-warn">Not cleared yet</span>
                </div>
                <p class="px-4 pt-3 text-sm text-muted">Needed before an ultrasound unit moves. Kept for the site: later demos there reuse them while the clearance is valid.</p>
                <ul class="divide-y divide-line">
                    <li v-for="doc in pcpndt.documents" :key="doc.code" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm">
                        <div class="min-w-0">
                            <p class="font-medium"><span :class="doc.files.length ? 'text-brand' : 'text-bad'">{{ doc.files.length ? '✓' : '✗' }}</span> {{ doc.label }}</p>
                            <p v-for="f in doc.files" :key="f.id" class="text-muted">
                                <a :href="`/pcpndt-documents/${f.id}`" class="text-brand underline">{{ f.name }}</a> · {{ f.at }}<template v-if="f.by"> · {{ f.by }}</template>
                            </p>
                        </div>
                        <label v-if="can.uploadPcpndt" class="cursor-pointer rounded-lg border border-line px-3 py-1.5 hover:border-brand">
                            {{ doc.files.length ? 'Add newer file' : 'Upload' }}
                            <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" :aria-label="`Upload ${doc.label}`" @change="sendFile(doc.code, $event)" />
                        </label>
                    </li>
                </ul>
                <p v-if="upload.errors.file || upload.errors.doc_type" class="px-4 pb-3 text-sm text-bad" role="alert">{{ upload.errors.file || upload.errors.doc_type }}</p>
                <p v-if="upload.progress" class="px-4 pb-3 text-sm text-muted">Uploading {{ upload.progress.percentage }}%</p>
                <form v-if="can.clearPcpndt" class="flex flex-wrap items-end gap-3 border-t border-line p-4" novalidate @submit.prevent="clear.post(`/demos/${demo.id}/pcpndt/clear`, { preserveScroll: true })">
                    <Field id="valid_until" label="Registration valid until" :error="clear.errors.valid_until" required>
                        <input id="valid_until" v-model="clear.valid_until" type="date" :min="demo.endsOn" :class="input" />
                    </Field>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="clear.processing">Clear PCPNDT</button>
                    <p v-if="errors.pcpndt" class="w-full text-sm text-bad" role="alert">{{ errors.pcpndt }}</p>
                </form>
            </section>

            <section v-if="movement.dispatchedAt || can.dispatch" class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">Movement</h2>
                <dl class="mt-2 grid gap-2 sm:grid-cols-3">
                    <div><dt class="text-muted">Dispatched</dt><dd>{{ movement.dispatchedAt ?? '—' }}</dd></div>
                    <div><dt class="text-muted">At site</dt><dd>{{ movement.atSiteAt ?? '—' }}</dd></div>
                    <div><dt class="text-muted">Back</dt><dd>{{ movement.returnedOn ?? '—' }}<template v-if="movement.returnCondition"> · {{ movement.returnCondition }}</template></dd></div>
                </dl>
                <ul v-if="postings.length" class="mt-3 space-y-1">
                    <li v-for="(p, i) in postings" :key="i">
                        <span class="text-muted">{{ p.label }}:&nbsp;</span>
                        <span :class="p.status === 'failed' ? 'font-medium text-bad' : p.status === 'posted' ? 'text-brand' : 'text-warn'">{{ postingText(p) }}</span>
                        <span v-if="p.status === 'failed' && p.error" class="text-bad"> · {{ p.error }}</span>
                    </li>
                </ul>
                <p v-if="errors.dispatch" class="mt-3 rounded-lg bg-bad px-3 py-2 text-white" role="alert">{{ errors.dispatch }}</p>

                <form v-if="can.dispatch" class="mt-4 flex flex-wrap items-end gap-3" novalidate @submit.prevent="dispatchForm.post(`/demos/${demo.id}/dispatch`, { preserveScroll: true })">
                    <Field id="d-remarks" label="Remarks" :error="dispatchForm.errors.remarks" class="min-w-0 flex-1">
                        <input id="d-remarks" v-model="dispatchForm.remarks" :class="input" maxlength="1000" placeholder="Courier, docket no." />
                    </Field>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="dispatchForm.processing">Dispatch</button>
                </form>
                <button v-if="can.arrive" type="button" class="mt-4 rounded-lg border border-line px-4 py-2" :disabled="simple.processing" @click="simple.post(`/demos/${demo.id}/arrive`, { preserveScroll: true })">Mark at site</button>

                <form v-if="can.receive" class="mt-4 grid gap-3 border-t border-line pt-4 sm:grid-cols-2" novalidate @submit.prevent="back.post(`/demos/${demo.id}/return`, { preserveScroll: true })">
                    <Field id="returned_on" label="Back in the warehouse on" :error="back.errors.returned_on" required>
                        <input id="returned_on" v-model="back.returned_on" type="date" :min="movement.dispatchedOn" :max="localDate(0)" :class="input" />
                    </Field>
                    <fieldset>
                        <legend class="text-sm font-medium">Checked on return <span class="text-bad">*</span></legend>
                        <div class="mt-2 flex gap-4">
                            <label class="flex items-center gap-2"><input v-model="back.condition" type="radio" value="GOOD" /> Good, ready</label>
                            <label class="flex items-center gap-2"><input v-model="back.condition" type="radio" value="NEEDS_SERVICE" /> Needs service</label>
                        </div>
                    </fieldset>
                    <Field id="b-remarks" label="Remarks" :error="back.errors.remarks" :required="back.condition === 'NEEDS_SERVICE'" class="sm:col-span-2">
                        <input id="b-remarks" v-model="back.remarks" :class="input" maxlength="1000" placeholder="Kit complete, cleaned, function test" />
                    </Field>
                    <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="back.processing">Record return</button>
                </form>
            </section>

            <section v-if="can.feedback" class="rounded-xl border border-brand bg-card p-4">
                <h2 class="font-semibold">Engineer's report and customer feedback</h2>
                <p class="mt-1 text-sm text-muted">Both are needed to close the demo.</p>
                <form class="mt-4 space-y-4" novalidate @submit.prevent="fb.post(`/demos/${demo.id}/feedback`, { preserveScroll: true })">
                    <Field id="report" label="Engineer's report" :error="fb.errors.report" required>
                        <textarea id="report" v-model="fb.report" :class="input" rows="4" maxlength="5000" placeholder="Cases done, how the unit performed, questions raised" />
                    </Field>
                    <fieldset>
                        <legend class="text-sm font-medium">Customer feedback, 1 (poor) to 5 (excellent) <span class="text-bad">*</span></legend>
                        <p v-if="fb.errors.scores" class="text-sm text-bad" role="alert">{{ fb.errors.scores }}</p>
                        <div v-for="q in questions" :key="q.code" class="mt-2 flex flex-wrap items-center justify-between gap-2">
                            <span class="text-sm">{{ q.label }}</span>
                            <span class="flex gap-1" role="radiogroup" :aria-label="q.label">
                                <button
                                    v-for="n in 5"
                                    :key="n"
                                    type="button"
                                    role="radio"
                                    :aria-checked="fb.scores[q.code] === n"
                                    :aria-label="`${q.label}: ${n}`"
                                    class="size-9 rounded-md border text-sm"
                                    :class="fb.scores[q.code] === n ? 'border-brand bg-brand text-brand-ink' : 'border-line'"
                                    @click="fb.scores[q.code] = n"
                                >
                                    {{ n }}
                                </button>
                            </span>
                        </div>
                    </fieldset>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <Field id="given_by" label="Given by" :error="fb.errors.given_by" required hint="Name and role at the site">
                            <input id="given_by" v-model="fb.given_by" :class="input" maxlength="150" />
                        </Field>
                        <Field id="fb-remarks" label="Customer's remarks" :error="fb.errors.remarks">
                            <input id="fb-remarks" v-model="fb.remarks" :class="input" maxlength="2000" />
                        </Field>
                    </div>
                    <p v-if="fb.errors.status" class="text-sm text-bad" role="alert">{{ fb.errors.status }}</p>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="fb.processing">Save feedback</button>
                </form>
            </section>

            <section v-if="feedback" class="rounded-xl border border-line bg-card p-4 text-sm">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-semibold">Feedback · {{ feedback.score }} / 5</h2>
                    <span class="text-muted">{{ feedback.givenBy }} · {{ feedback.at }}</span>
                </div>
                <ul class="mt-3 space-y-1">
                    <li v-for="a in feedback.answers" :key="a.question" class="flex justify-between gap-3">
                        <span>{{ a.question }}</span><span class="font-medium">{{ a.score }} / 5</span>
                    </li>
                </ul>
                <p v-if="feedback.remarks" class="mt-3"><span class="text-muted">Customer:</span> {{ feedback.remarks }}</p>
                <p class="mt-3 text-muted">Engineer's report</p>
                <p class="whitespace-pre-line">{{ feedback.report }}</p>
                <button v-if="can.close" type="button" class="mt-4 rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="simple.processing" @click="simple.post(`/demos/${demo.id}/close`, { preserveScroll: true })">Close demo</button>
            </section>

            <section v-if="can.approve || can.reject || can.cancel || can.extend || can.decideExtension" class="rounded-xl border border-line bg-card p-4">
                <div class="flex flex-wrap gap-2">
                    <button v-if="can.approve" type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'approve' ? 'border-brand bg-brand text-brand-ink' : 'border-line'" @click="mode = 'approve'">Approve</button>
                    <button v-if="can.reject" type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'reject' ? 'border-bad bg-bad text-white' : 'border-line'" @click="mode = 'reject'">Reject</button>
                    <button v-if="can.decideExtension" type="button" class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink disabled:opacity-60" :disabled="decide.processing" @click="decideExtension('approve')">Approve extension</button>
                    <button v-if="can.decideExtension" type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'refuse' ? 'border-bad bg-bad text-white' : 'border-line'" @click="mode = 'refuse'">Refuse extension</button>
                    <button v-if="can.extend" type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'extend' ? 'border-brand bg-brand text-brand-ink' : 'border-line'" @click="mode = 'extend'">Extend</button>
                    <button v-if="can.cancel" type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'cancel' ? 'border-bad bg-bad text-white' : 'border-line'" @click="mode = 'cancel'">Cancel demo</button>
                </div>
                <p v-if="errors.extension" class="mt-3 text-sm text-bad" role="alert">{{ errors.extension }}</p>

                <form v-if="mode === 'approve'" class="mt-4 space-y-3" novalidate @submit.prevent="sendApprove">
                    <Field id="cae" label="Clinical Apps Engineer" :error="approve.errors.cae_id" required>
                        <select id="cae" v-model="approve.cae_id" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="e in engineers" :key="e.id" :value="e.id">{{ e.name }}</option>
                        </select>
                    </Field>
                    <label class="flex items-center gap-2 text-sm"><input v-model="approve.change_lines" type="checkbox" /> Change the bill of material</label>
                    <div v-if="approve.change_lines">
                        <ul class="space-y-2">
                            <li v-for="(l, i) in approve.lines" :key="i" class="flex flex-wrap items-start gap-2">
                                <div class="min-w-0 flex-1">
                                    <label :for="`a-line-${i}`" class="sr-only">Item {{ i + 1 }}</label>
                                    <select :id="`a-line-${i}`" v-model="l.item_code" :class="input">
                                        <option value="" disabled>Choose an item</option>
                                        <option v-for="it in items" :key="it.code" :value="it.code">{{ it.name }} ({{ it.code }})</option>
                                    </select>
                                    <p v-if="approve.errors[`lines.${i}.item_code`]" class="text-sm text-bad">{{ approve.errors[`lines.${i}.item_code`] }}</p>
                                </div>
                                <div class="w-24">
                                    <label :for="`a-qty-${i}`" class="sr-only">Quantity {{ i + 1 }}</label>
                                    <input :id="`a-qty-${i}`" v-model="l.quantity" type="number" min="1" :class="input" />
                                </div>
                                <button type="button" class="px-2 py-2 text-sm text-muted underline" @click="approve.lines.splice(i, 1)">Remove</button>
                            </li>
                        </ul>
                        <button type="button" class="mt-2 text-sm font-medium text-brand underline" @click="approve.lines.push({ item_code: '', quantity: 1 })">+ Add item</button>
                    </div>
                    <Field id="a-remarks" label="Remarks" :error="approve.errors.remarks">
                        <input id="a-remarks" v-model="approve.remarks" :class="input" maxlength="1000" />
                    </Field>
                    <p v-if="approve.errors.status" class="text-sm text-bad" role="alert">{{ approve.errors.status }}</p>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="approve.processing">Approve and tell everyone</button>
                </form>

                <form v-if="mode === 'reject'" class="mt-4 space-y-3" novalidate @submit.prevent="reject.post(`/demos/${demo.id}/reject`, done)">
                    <Field id="r-reason" label="Why not" :error="reject.errors.reason" required>
                        <input id="r-reason" v-model="reject.reason" :class="input" maxlength="1000" />
                    </Field>
                    <button type="submit" class="rounded-lg bg-bad px-4 py-2 font-semibold text-white" :disabled="reject.processing">Reject</button>
                </form>

                <form v-if="mode === 'refuse'" class="mt-4 space-y-3" novalidate @submit.prevent="decideExtension('reject')">
                    <Field id="x-remarks" label="Why not" :error="decide.errors.remarks" required>
                        <input id="x-remarks" v-model="decide.remarks" :class="input" maxlength="1000" />
                    </Field>
                    <button type="submit" class="rounded-lg bg-bad px-4 py-2 font-semibold text-white" :disabled="decide.processing">Refuse extension</button>
                </form>

                <form v-if="mode === 'extend'" class="mt-4 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="extend.post(`/demos/${demo.id}/extend`, done)">
                    <Field id="e-end" label="New last day" :error="extend.errors.ends_on" required hint="The unit stays blocked until 7 days after it.">
                        <input id="e-end" v-model="extend.ends_on" type="date" :min="minExtension" :class="input" />
                    </Field>
                    <Field id="e-reason" label="Why more days" :error="extend.errors.reason" required>
                        <input id="e-reason" v-model="extend.reason" :class="input" maxlength="1000" />
                    </Field>
                    <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="extend.processing">Ask for the extension</button>
                </form>

                <form v-if="mode === 'cancel'" class="mt-4 space-y-3" novalidate @submit.prevent="cancel.post(`/demos/${demo.id}/cancel`, done)">
                    <Field id="c-reason" label="Why" :error="cancel.errors.reason" required>
                        <input id="c-reason" v-model="cancel.reason" :class="input" maxlength="1000" />
                    </Field>
                    <button type="submit" class="rounded-lg bg-bad px-4 py-2 font-semibold text-white" :disabled="cancel.processing">Cancel demo</button>
                </form>
            </section>
        </div>

        <aside>
            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">History</h2>
                <ol class="divide-y divide-line">
                    <li v-for="(h, i) in demo.history" :key="i" class="p-4 text-sm">
                        <p class="font-medium">{{ h.action }}</p>
                        <p class="text-muted">{{ h.at }} · {{ h.by }}</p>
                        <p v-if="h.remarks" class="mt-1">{{ h.remarks }}</p>
                    </li>
                </ol>
            </section>
        </aside>
    </div>
</template>
