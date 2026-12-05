<script setup>
/**
 * Today on the field app (docs/SPEC.md section 14; prototype "Today"). It works without signal:
 * the plan and Account 360 come from the copy kept on the phone, and check-ins, unplanned visits
 * and outcomes wait in Sync until the phone is back online.
 */
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { enqueue, field, pending, queuedFor, refreshPack, setPack, sync, useField } from '../../field.js';
import { money } from '../../money.js';
import FieldCheckIn from './FieldCheckIn.vue';
import NewLeadForm from './NewLeadForm.vue';
import OutcomeForm from './OutcomeForm.vue';

const props = defineProps({ pack: { type: Object, required: true } });
const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);

useField(props.pack.userId);
setPack(props.pack);
onMounted(() => {
    if (navigator.onLine) {
        refreshPack(); // the page may come from the phone's copy, opened without signal
        sync();
        navigator.serviceWorker?.controller?.postMessage('keep-today');
    }
});

const p = computed(() => field.pack ?? props.pack);
const opts = computed(() => p.value.options);
const savedAt = computed(() => new Date(p.value.generatedAt).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false }));
const stale = computed(() => p.value.today !== localDay());
const greeting = computed(() => {
    const h = new Date().getHours();
    return `${h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening'}, ${(user.value?.name ?? '').split(' ')[0]}`;
});
function localDay() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
const hhmm = (iso) => new Date(iso).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: false });
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

/** Unplanned visits made on the phone that the server has not got yet. */
const offlineVisits = computed(() =>
    field.queue
        .filter((q) => q.kind === 'unplanned' && q.state !== 'synced')
        .map((q) => ({
            id: null,
            localId: q.id,
            type: 'Site visit',
            subject: q.label,
            about: p.value.myAccounts.find((a) => a.id === q.payload.account_id)?.name ?? '',
            accountId: q.payload.account_id,
            date: localDay(),
            time: hhmm(q.madeAt),
            status: 'PLANNED',
            isVisit: true,
            checkedInAt: hhmm(q.madeAt),
            queuedCheckIn: q,
        })),
);
const todays = computed(() => [...p.value.activities.filter((a) => a.date === p.value.today), ...offlineVisits.value].sort((a, b) => a.time.localeCompare(b.time)));
const tomorrow = computed(() => p.value.activities.filter((a) => a.date > p.value.today));

/** Where an activity stands, with what is waiting on the phone. */
function state(a) {
    const checkIn = a.queuedCheckIn ?? (a.id ? queuedFor(a.id, 'check_in') : null);
    const done = a.id ? queuedFor(a.id, 'complete') : field.queue.find((q) => q.kind === 'complete' && q.needs === a.localId && q.state !== 'synced');
    return {
        checkedIn: a.checkedInAt ?? (checkIn ? hhmm(checkIn.madeAt) : null),
        checkInWaiting: !!checkIn && checkIn.state !== 'synced',
        done: a.status === 'COMPLETED' || !!done,
        doneWaiting: !!done,
        problem: [checkIn, done].find((q) => q && (q.state === 'conflict' || q.state === 'failed')) ?? null,
    };
}

const logging = ref(null);
const keyOf = (a) => a.id ?? a.localId;
function checkIn(a, fix) {
    enqueue('check_in', { activity_id: a.id, ...fix }, `Check-in · ${a.about || a.subject}`);
}
function complete(a, data) {
    enqueue('complete', { activity_id: a.id, ...data }, `Outcome · ${a.about || a.subject}`, a.localId ?? null);
    logging.value = null;
}

// unplanned visit
const unplannedOpen = ref(false);
// a new lead, with or without signal (section 7.1)
const leadOpen = ref(false);
function newLead(d) {
    enqueue('new_lead', d, `New lead · ${d.contact_name}`);
    leadOpen.value = false;
}
const search = ref('');
const uAccount = ref(null);
const uReason = ref('');
const matches = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q.length < 2 ? [] : p.value.myAccounts.filter((a) => a.name.toLowerCase().includes(q)).slice(0, 8);
});
function unplanned(fix) {
    const label = opts.value.reasons.find((r) => r.code === uReason.value)?.label ?? '';
    enqueue('unplanned', { account_id: uAccount.value.id, reason: uReason.value, ...fix }, `Unplanned visit · ${uAccount.value.name} · ${label}`);
    unplannedOpen.value = false;
    uAccount.value = null;
    uReason.value = '';
    search.value = '';
}
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
const open360 = ref(null);

// what waits for this approver (prototype "Approvals waiting" and "Plan review"), decided here even offline
const waiting = computed(() => p.value.waiting ?? { quotes: 0, plans: [], followUps: 0 });
const openPlan = ref(null);
const returning = ref(null);
const reason = ref('');
const reasonError = ref('');
const planDecision = (plan) => field.queue.filter((q) => q.kind === 'plan_decision' && q.payload.plan_id === plan.id).pop() ?? null;
function decidePlan(plan, approve) {
    reasonError.value = '';
    if (!approve && !reason.value.trim()) {
        reasonError.value = 'Say what to change.';
        return;
    }
    enqueue('plan_decision', { plan_id: plan.id, approve, reason: approve ? null : reason.value.trim() }, `${approve ? 'Approve' : 'Return'} · ${plan.owner}'s ${plan.week.replace('Week', 'week')}`);
    returning.value = null;
    reason.value = '';
}
</script>

<template>
    <Head title="Today" />
    <div class="mx-auto max-w-2xl">
        <p class="text-sm text-muted">{{ new Date().toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long' }) }}</p>
        <h1 class="text-2xl font-semibold">{{ greeting }}</h1>

        <p v-if="!field.online" class="mt-3 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn" role="status">
            No signal. Working from the copy saved {{ savedAt }}. What you do waits in Sync.
        </p>
        <p v-else-if="stale" class="mt-3 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn">This copy is from {{ savedAt }}. Refreshing…</p>
        <!-- plain links to Sync: a full page load, which the phone can open without signal -->
        <a v-if="pending.length" href="/today/sync" class="mt-3 block rounded-lg bg-chip px-3 py-2 text-sm">
            {{ plural(pending.length, 'change', 'changes') }} waiting in Sync<span v-if="field.syncing"> · sending…</span> ›
        </a>

        <section v-if="waiting.quotes || waiting.plans.length || waiting.followUps" class="mt-4 rounded-xl border border-brand bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Waiting for you</h2>
            <a v-if="waiting.quotes" href="/approvals" class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
                <span><span class="text-xl font-semibold">{{ waiting.quotes }}</span> {{ waiting.quotes === 1 ? 'quotation' : 'quotations' }} to approve</span>
                <span class="text-brand">Open ›</span>
            </a>
            <a v-if="waiting.followUps" href="/follow-ups" class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
                <span><span class="text-xl font-semibold">{{ waiting.followUps }}</span> {{ waiting.followUps === 1 ? 'follow-up' : 'follow-ups' }} drafted for you</span>
                <span class="text-brand">Review ›</span>
            </a>
            <ul class="divide-y divide-line">
                <li v-for="plan in waiting.plans" :key="plan.id" class="px-4 py-3">
                    <button type="button" class="w-full text-left" :aria-expanded="openPlan === plan.id" @click="openPlan = openPlan === plan.id ? null : plan.id">
                        <span class="font-medium">{{ plan.owner }} · {{ plan.week }}</span>
                        <span class="block text-sm text-muted">{{ plural(plan.visits, 'visit', 'visits') }} · submitted {{ plan.submittedAt }}<span v-if="plan.late" class="text-bad"> · after the week began</span></span>
                    </button>
                    <template v-if="planDecision(plan)">
                        <p class="mt-2 text-sm">
                            <template v-if="planDecision(plan).state === 'synced'">{{ planDecision(plan).message }}</template>
                            <template v-else>{{ planDecision(plan).payload.approve ? 'Approved' : 'Returned' }} on the phone · waiting to sync. It applies only if the plan is unchanged.</template>
                        </p>
                        <a v-if="['conflict', 'failed'].includes(planDecision(plan).state)" href="/today/sync" class="text-sm font-medium text-bad underline">Not applied: see Sync</a>
                    </template>
                    <div v-if="openPlan === plan.id" class="mt-3 space-y-2 text-sm">
                        <div v-for="d in plan.days" :key="d.day" class="rounded-lg border border-line bg-bg p-2">
                            <p class="font-medium">{{ d.day }} <span class="font-normal text-muted">· {{ d.clusters.join(' · ') }}</span></p>
                            <p v-for="(v, i) in d.visits" :key="i">{{ v.time }} {{ v.account }} <span class="text-muted">· {{ v.purpose }}</span></p>
                        </div>
                        <div v-if="!planDecision(plan)" class="space-y-2">
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="decidePlan(plan, true)">Approve</button>
                                <button type="button" class="rounded-lg border border-line px-4 py-2" @click="returning = returning === plan.id ? null : plan.id">Return to change</button>
                            </div>
                            <div v-if="returning === plan.id">
                                <label :for="`reason-${plan.id}`" class="font-medium">What to change <span class="text-bad" aria-hidden="true">*</span></label>
                                <textarea :id="`reason-${plan.id}`" v-model="reason" rows="2" maxlength="500" class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2" />
                                <p v-if="reasonError" class="text-bad">{{ reasonError }}</p>
                                <button type="button" class="mt-1 rounded-lg bg-bad px-4 py-2 font-semibold text-white" @click="decidePlan(plan, false)">Return</button>
                            </div>
                        </div>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="p.overdue.length" class="mt-4 rounded-xl border border-bad bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold text-bad">Overdue · {{ p.overdue.length }}</h2>
            <ul class="divide-y divide-line text-sm">
                <li v-for="a in p.overdue.slice(0, 5)" :key="a.id">
                    <Link :href="`/activities/${a.id}`" class="flex justify-between gap-3 px-4 py-2">
                        <span><span class="font-medium">{{ a.subject }}</span> <span class="text-muted">· {{ a.about }}</span></span>
                        <span class="whitespace-nowrap text-muted">{{ a.dateLabel }}</span>
                    </Link>
                </li>
            </ul>
        </section>

        <section class="mt-4 rounded-xl border border-line bg-card">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <h2 class="font-semibold">Today's plan</h2>
                <Link href="/visit-plans" class="text-sm text-brand underline">Week view</Link>
            </div>
            <p v-if="!todays.length" class="px-4 py-3 text-sm text-muted">Nothing planned today.</p>
            <ul class="divide-y divide-line">
                <li v-for="a in todays" :key="keyOf(a)" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-sm text-muted">{{ a.time }} · {{ a.type }}</p>
                            <button v-if="a.accountId && p.accounts360[a.accountId]" type="button" class="text-left font-medium hover:text-brand" :aria-expanded="open360 === keyOf(a)" @click="open360 = open360 === keyOf(a) ? null : keyOf(a)">
                                {{ a.about || a.subject }} <span class="text-sm text-brand">· Account 360</span>
                            </button>
                            <p v-else class="font-medium">{{ a.about || a.subject }}</p>
                            <p class="text-sm text-muted">{{ a.subject }}</p>
                            <p v-if="state(a).checkedIn" class="mt-1 text-sm">Checked in {{ state(a).checkedIn }}<span v-if="state(a).checkInWaiting" class="text-muted"> · waiting to sync</span></p>
                            <p v-if="state(a).done" class="text-sm">Done<template v-if="a.outcome"> · {{ a.outcome }}</template><span v-if="state(a).doneWaiting" class="text-muted"> · waiting to sync</span></p>
                            <a v-if="state(a).problem" href="/today/sync" class="text-sm font-medium text-bad underline">{{ state(a).problem.state === 'conflict' ? 'Conflict' : 'Not saved' }}: see Sync</a>
                        </div>
                        <div class="shrink-0">
                            <FieldCheckIn
                                v-if="a.isVisit && a.status === 'PLANNED' && !state(a).checkedIn && !state(a).done && a.date === localDay()"
                                :id-for="String(keyOf(a))"
                                :max-accuracy="opts.maxAccuracy"
                                @fix="(fix) => checkIn(a, fix)"
                            />
                            <button
                                v-else-if="a.status === 'PLANNED' && !state(a).done && logging !== keyOf(a)"
                                type="button"
                                class="rounded-lg border border-brand px-3 py-1.5 text-sm font-medium text-brand"
                                @click="logging = keyOf(a)"
                            >
                                Log outcome
                            </button>
                        </div>
                    </div>
                    <OutcomeForm v-if="logging === keyOf(a)" :id-for="String(keyOf(a))" :options="opts" @save="(d) => complete(a, d)" @cancel="logging = null" />

                    <div v-if="open360 === keyOf(a)" class="mt-3 space-y-3 rounded-lg border border-line bg-bg p-3 text-sm">
                        <template v-for="acc in [p.accounts360[a.accountId]]" :key="acc.id">
                            <p><span class="font-medium">{{ acc.name }}</span> · {{ acc.classification }}<template v-if="acc.cluster"> · {{ acc.cluster }}</template><br /><span class="text-muted">{{ acc.address }}</span></p>
                            <div>
                                <p class="font-medium">Doctors</p>
                                <p v-if="!acc.doctors.length" class="text-muted">None recorded.</p>
                                <p v-for="d in acc.doctors" :key="d.name">{{ d.name }} <span class="text-muted">· {{ d.specialty }}</span> <a v-if="d.tel" :href="`tel:${d.tel}`" class="text-brand underline">{{ d.mobile }}</a></p>
                            </div>
                            <div>
                                <p class="font-medium">Open opportunities</p>
                                <p v-if="!acc.opportunities.length" class="text-muted">None open.</p>
                                <p v-for="o in acc.opportunities" :key="o.id">{{ o.title }} <span class="text-muted">· {{ o.stage }} · {{ money(o.value) }}</span></p>
                            </div>
                            <div>
                                <p class="font-medium">Recent activity</p>
                                <p v-if="!acc.recent.length" class="text-muted">Nothing logged yet.</p>
                                <p v-for="(r, i) in acc.recent" :key="i">{{ r.date }} · {{ r.what }}: {{ r.subject }}<span class="text-muted"><template v-if="r.outcome"> · {{ r.outcome }}</template> · {{ r.by }}</span></p>
                            </div>
                            <Link :href="`/accounts/${acc.id}`" class="inline-block text-brand underline">Open the account</Link>
                        </template>
                    </div>
                </li>
            </ul>
            <div class="border-t border-line px-4 py-3">
                <button v-if="!unplannedOpen" type="button" class="text-sm font-medium text-brand underline" @click="unplannedOpen = true">Log an unplanned visit</button>
                <div v-else class="grid gap-3 text-sm">
                    <div>
                        <label for="u-search" class="font-medium">Hospital or clinic <span class="text-bad" aria-hidden="true">*</span></label>
                        <div v-if="uAccount" class="mt-1 flex items-center justify-between gap-2 rounded-lg border border-brand bg-card px-3 py-2">
                            <span>{{ uAccount.name }} <span class="text-muted">· {{ uAccount.city }}</span></span>
                            <button type="button" class="text-muted underline" @click="uAccount = null">Change</button>
                        </div>
                        <template v-else>
                            <input id="u-search" v-model="search" type="search" class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2" placeholder="Type the hospital's name" autocomplete="off" />
                            <ul v-if="matches.length" class="mt-1 divide-y divide-line rounded-lg border border-line bg-card" role="listbox">
                                <li v-for="m in matches" :key="m.id">
                                    <button type="button" class="w-full px-3 py-2 text-left" @click="uAccount = m">{{ m.name }} <span class="text-muted">· {{ m.city }}</span></button>
                                </li>
                            </ul>
                            <p v-else-if="search.trim().length >= 2" class="mt-1 text-xs text-muted">No match among your accounts.</p>
                        </template>
                    </div>
                    <fieldset>
                        <legend class="font-medium">Why it was not planned <span class="text-bad" aria-hidden="true">*</span></legend>
                        <div class="mt-1 flex flex-wrap gap-2">
                            <button v-for="r in opts.reasons" :key="r.code" type="button" class="rounded-full border px-3 py-1" :class="chip(uReason === r.code)" :aria-pressed="uReason === r.code" @click="uReason = r.code">{{ r.label }}</button>
                        </div>
                    </fieldset>
                    <div class="flex flex-wrap items-start gap-2">
                        <FieldCheckIn id-for="unplanned" :max-accuracy="opts.maxAccuracy" label="Check in here" :disabled="!uAccount || !uReason" @fix="unplanned" />
                        <button type="button" class="rounded-lg border border-line px-4 py-2" @click="unplannedOpen = false">Cancel</button>
                    </div>
                </div>
            </div>
        </section>

        <section v-if="opts.lead" class="mt-4 rounded-xl border border-line bg-card">
            <div class="flex items-center justify-between px-4 py-3">
                <h2 class="font-semibold">New lead</h2>
                <button v-if="!leadOpen" type="button" class="text-sm font-medium text-brand underline" @click="leadOpen = true">Add a lead</button>
            </div>
            <div v-if="leadOpen" class="border-t border-line px-4 py-3">
                <NewLeadForm :options="opts.lead" :accounts="p.myAccounts ?? []" @save="newLead" @cancel="leadOpen = false" />
            </div>
        </section>

        <section v-if="tomorrow.length" class="mt-4 rounded-xl border border-line bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Tomorrow</h2>
            <ul class="divide-y divide-line text-sm">
                <li v-for="a in tomorrow" :key="a.id" class="px-4 py-2">{{ a.time }} · {{ a.about || a.subject }} <span class="text-muted">· {{ a.subject }}</span></li>
            </ul>
        </section>

        <p class="mt-4 text-xs text-muted">Kept on this phone for working without signal: today's and tomorrow's plan and these accounts. Signing out removes it.</p>
    </div>
</template>
