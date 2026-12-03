<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AccountPicker from '../../Components/AccountPicker.vue';
import CheckIn from '../../Components/CheckIn.vue';
import Field from '../../Components/Field.vue';
import VisitDay from './VisitDay.vue';

const props = defineProps({
    week: { type: Object, required: true },
    mayPlan: { type: Boolean, required: true },
    mine: { type: Object, default: null },
    team: { type: Array, default: null },
    options: { type: Object, required: true },
    base: { type: String, default: '/visit-plans' }, // Clinical Apps reach it as "Clinical visit plans"
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const isThisWeek = computed(() => props.week.start === props.week.thisWeek);
const today = computed(() => props.mine?.days.find((d) => d.today) ?? null);
const plan = computed(() => props.mine?.plan ?? null);
const visitCount = computed(() => (props.mine?.days ?? []).reduce((n, d) => n + d.visits.length, 0));
const s = computed(() => props.mine?.summary ?? null);
const waiting = computed(() => (props.team ?? []).some((t) => t.toDecide));
const plural = (n, one, many) => `${n.toLocaleString('en-IN')} ${n === 1 ? one : many}`;

function go(week) {
    router.get(props.base, { week }, { preserveScroll: true });
}

// adding a visit to a day
const addingOn = ref(null);
const account = ref(null);
const form = useForm({ date: '', time: '10:00', account_id: null, purpose: '' });
function openAdd(day) {
    addingOn.value = day.date;
    account.value = null;
    form.reset();
    form.clearErrors();
    form.date = day.date;
}
function add() {
    form.account_id = account.value?.id ?? null;
    form.post('/visit-plans/visits', { preserveScroll: true, onSuccess: () => (addingOn.value = null) });
}

function submit() {
    router.post(`/visit-plans/${plan.value.id}/submit`, {}, { preserveScroll: true });
}

// unplanned visit
const unplannedOpen = ref(false);
const uAccount = ref(null);
const uReason = ref('');
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
const tones = { Approved: 'bg-brand text-brand-ink', Returned: 'bg-bad text-white', 'Waiting for approval': 'bg-warn-soft text-warn' };
</script>

<template>
    <Head title="Visit plans" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ base === '/visit-plans' ? 'Visit plans' : 'Clinical visit plans' }}</h1>
            <p class="mt-1 text-muted">Week of {{ week.label }}</p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go(week.prev)">‹ Previous</button>
            <button v-if="!isThisWeek" type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go(undefined)">This week</button>
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go(week.next)">Next ›</button>
        </div>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="errors.plan" class="mt-4 rounded-lg bg-bad/10 px-3 py-2 text-sm text-bad" role="alert">{{ errors.plan }}</p>

    <section v-if="team && waiting" class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Team plans · week of {{ week.label }}</h2>
        <p v-if="!team.length" class="p-4 text-sm text-muted">No one in your team plans visits.</p>
        <ul class="divide-y divide-line">
            <li v-for="t in team" :key="t.owner" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                <span>
                    <span class="font-medium">{{ t.owner }}</span>
                    <span class="text-muted"> · {{ plural(t.visits, 'visit', 'visits') }}<template v-if="t.submittedAt"> · submitted {{ t.submittedAt }}</template></span>
                    <span v-if="t.late" class="text-bad"> · after the week began</span>
                </span>
                <span class="flex items-center gap-3">
                    <span class="rounded-full px-2 py-0.5" :class="tones[t.statusLabel] ?? 'bg-chip'">{{ t.statusLabel }}</span>
                    <Link v-if="t.planId" :href="`/visit-plans/${t.planId}`" class="font-medium text-brand underline">{{ t.toDecide ? 'Review' : 'Open' }}</Link>
                </span>
            </li>
        </ul>
    </section>

    <template v-if="mine">
        <section class="mt-6 rounded-xl border border-line bg-card p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-semibold">My week · {{ plural(visitCount, 'visit', 'visits') }}</h2>
                <span class="rounded-full px-3 py-1 text-sm" :class="tones[plan?.statusLabel] ?? 'bg-chip'">{{ plan?.statusLabel ?? 'Not started' }}</span>
            </div>
            <p v-if="plan?.status === 'RETURNED'" class="mt-2 text-sm"><b>Returned by {{ plan.decidedBy }}:</b> {{ plan.returnReason }}</p>
            <p v-else-if="plan?.status === 'APPROVED'" class="mt-2 text-sm text-muted">Approved by {{ plan.decidedBy }} · {{ plan.decidedAt }}<template v-if="plan.decidedLate"> · after the week began</template></p>
            <p v-else-if="plan?.status === 'SUBMITTED'" class="mt-2 text-sm text-muted">Submitted {{ plan.submittedAt }} · {{ mine.approver }} reviews it before Monday.</p>
            <p v-if="s && (s.visited || s.missed || s.unplanned)" class="mt-2 text-sm">
                Visited {{ s.visited }} of {{ s.planned }} planned<template v-if="s.missed"> · <span class="text-bad">missed {{ s.missed }}</span></template> · unplanned {{ s.unplanned }}<template v-if="s.compliance !== null"> · {{ s.compliance }}% of visits due were made</template>
            </p>
            <button v-if="mine.editable && plan && visitCount" type="button" class="mt-3 rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="submit">
                {{ plan.status === 'RETURNED' ? 'Submit again' : 'Submit' }} to {{ mine.approver }}
            </button>
        </section>

        <section v-if="isThisWeek && today" class="mt-4 rounded-xl border border-brand bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Today</h2>
            <ul class="divide-y divide-line">
                <li v-for="v in today.visits" :key="v.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <Link :href="`/activities/${v.id}`" class="min-w-0 flex-1">
                        <span class="font-medium">{{ v.time }} {{ v.account }}</span>
                        <span class="block text-sm text-muted">{{ v.purpose }} · {{ v.state }}</span>
                    </Link>
                    <CheckIn v-if="v.canCheckIn" :url="`/activities/${v.id}/check-in`" :max-accuracy="options.maxAccuracy" />
                    <Link v-else-if="v.state.startsWith('Checked in')" :href="`/activities/${v.id}`" class="rounded-lg border border-brand px-3 py-1.5 text-sm font-medium text-brand">Log the outcome</Link>
                </li>
                <li v-if="!today.visits.length" class="px-4 py-3 text-sm text-muted">No visit planned today.</li>
            </ul>
            <div class="border-t border-line px-4 py-3">
                <button v-if="!unplannedOpen" type="button" class="text-sm font-medium text-brand underline" @click="unplannedOpen = true">Log an unplanned visit</button>
                <div v-else class="grid max-w-xl gap-3">
                    <Field id="u-account" label="Hospital or clinic" :error="errors.account_id" required>
                        <AccountPicker id="u-account" v-model="uAccount" />
                    </Field>
                    <fieldset>
                        <legend class="text-sm font-medium">Why it was not planned <span class="text-bad" aria-hidden="true">*</span></legend>
                        <div class="mt-1 flex flex-wrap gap-2">
                            <button v-for="r in options.reasons" :key="r.code" type="button" class="rounded-full border px-3 py-1 text-sm" :class="chip(uReason === r.code)" :aria-pressed="uReason === r.code" @click="uReason = r.code">{{ r.label }}</button>
                        </div>
                        <p v-if="errors.reason" class="mt-1 text-sm text-bad">{{ errors.reason }}</p>
                    </fieldset>
                    <CheckIn url="/visits/unplanned" :max-accuracy="options.maxAccuracy" :extra="{ account_id: uAccount?.id ?? null, reason: uReason }" label="Check in here" :disabled="!uAccount || !uReason" />
                </div>
            </div>
        </section>

        <div class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <VisitDay v-for="d in mine.days" :key="d.date" :day="d">
                <div v-if="mine.editable && !d.past" class="border-t border-line px-3 py-2">
                    <button v-if="addingOn !== d.date" type="button" class="text-sm font-medium text-brand" @click="openAdd(d)">+ Add visit</button>
                    <form v-else class="grid gap-3 py-1" novalidate @submit.prevent="add">
                        <Field :id="`acc-${d.date}`" label="Hospital or clinic" :error="form.errors.account_id" required>
                            <AccountPicker :id="`acc-${d.date}`" v-model="account" />
                        </Field>
                        <fieldset>
                            <legend class="text-sm font-medium">Purpose <span class="text-bad" aria-hidden="true">*</span></legend>
                            <div class="mt-1 flex flex-wrap gap-2">
                                <button v-for="p in options.purposes" :key="p.code" type="button" class="rounded-full border px-3 py-1 text-sm" :class="chip(form.purpose === p.code)" :aria-pressed="form.purpose === p.code" @click="form.purpose = p.code">{{ p.label }}</button>
                            </div>
                            <p v-if="form.errors.purpose" class="mt-1 text-sm text-bad">{{ form.errors.purpose }}</p>
                        </fieldset>
                        <Field :id="`time-${d.date}`" label="Time" :error="form.errors.time">
                            <input :id="`time-${d.date}`" v-model="form.time" type="time" class="rounded-lg border border-line bg-card px-3 py-2" />
                        </Field>
                        <p v-if="form.errors.date" class="text-sm text-bad">{{ form.errors.date }}</p>
                        <div class="flex gap-2">
                            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="form.processing">Add to plan</button>
                            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="addingOn = null">Cancel</button>
                        </div>
                    </form>
                </div>
            </VisitDay>
        </div>

        <section v-if="mine.unplanned.length" class="mt-4 rounded-xl border border-line bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Unplanned visits · {{ mine.unplanned.length }}</h2>
            <ul class="divide-y divide-line text-sm">
                <li v-for="v in mine.unplanned" :key="v.id">
                    <Link :href="`/activities/${v.id}`" class="flex flex-wrap justify-between gap-2 px-4 py-2 hover:bg-bg">
                        <span><span class="font-medium">{{ v.date }} {{ v.time }} {{ v.account }}</span> <span class="text-muted">· {{ v.purpose }}</span></span>
                        <span class="text-muted">{{ v.state }}</span>
                    </Link>
                </li>
            </ul>
        </section>
    </template>


    <section v-if="team && !waiting" class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Team plans · week of {{ week.label }}</h2>
        <p v-if="!team.length" class="p-4 text-sm text-muted">No one in your team plans visits.</p>
        <ul class="divide-y divide-line">
            <li v-for="t in team" :key="t.owner" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                <span>
                    <span class="font-medium">{{ t.owner }}</span>
                    <span class="text-muted"> · {{ plural(t.visits, 'visit', 'visits') }}<template v-if="t.submittedAt"> · submitted {{ t.submittedAt }}</template></span>
                    <span v-if="t.late" class="text-bad"> · after the week began</span>
                </span>
                <span class="flex items-center gap-3">
                    <span class="rounded-full px-2 py-0.5" :class="tones[t.statusLabel] ?? 'bg-chip'">{{ t.statusLabel }}</span>
                    <Link v-if="t.planId" :href="`/visit-plans/${t.planId}`" class="font-medium text-brand underline">{{ t.toDecide ? 'Review' : 'Open' }}</Link>
                </span>
            </li>
        </ul>
    </section>

    <p v-if="!mine && !team" class="mt-6 text-muted">Visit plans are made by the Sales Execs, the RMs and Clinical Apps.</p>
</template>
