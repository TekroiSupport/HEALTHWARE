<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import CheckIn from '../../Components/CheckIn.vue';
import Field from '../../Components/Field.vue';
import { localDate } from '../../dates.js';

const props = defineProps({
    activity: { type: Object, required: true },
    options: { type: Object, required: true },
    canWork: { type: Boolean, required: true },
    canCheckIn: { type: Boolean, default: false },
    maxAccuracy: { type: Number, default: 250 },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const a = computed(() => props.activity);
const mode = ref(null); // complete | reschedule | cancel
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const tomorrow = localDate(1);

const done = useForm({ outcome: '', next_action: '', follow_up_on: '', remarks: '' });
const moved = useForm({ starts_at: props.activity.startsAt, reason: '' });
const cancelled = useForm({ reason: '' });
const blank = (d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]));

function complete() {
    done.transform(blank).post(`/activities/${a.value.id}/complete`, { preserveScroll: true, onSuccess: () => (mode.value = null) });
}
function reschedule() {
    moved.post(`/activities/${a.value.id}/reschedule`);
}
function cancel() {
    cancelled.post(`/activities/${a.value.id}/cancel`, { preserveScroll: true, onSuccess: () => (mode.value = null) });
}
const linkHref = { lead: '/leads/', opportunity: '/opportunities/', account: '/accounts/', doctor: '/doctors/' };
</script>

<template>
    <Head :title="a.subject" />
    <Link href="/activities" class="text-sm text-muted underline">‹ Activities</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ a.subject }}</h1>
    <p class="mt-1 text-muted">
        {{ a.type }} · {{ a.date }} {{ a.time }} · {{ a.owner }} ·
        <span class="rounded-full px-2 py-0.5 text-sm" :class="a.overdue ? 'bg-bad text-white' : 'bg-chip text-ink'">{{ a.statusLabel }}</span>
    </p>
    <p class="mt-2 flex flex-wrap gap-2 text-sm">
        <Link v-for="(l, kind) in a.links" :key="kind" :href="linkHref[kind] + l.id" class="rounded-full border border-line px-3 py-1 hover:border-brand">{{ l.name }}</Link>
    </p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <section v-if="canCheckIn" class="mt-6 max-w-2xl rounded-xl border border-brand bg-card p-4">
        <p class="mb-3 text-sm text-muted">At the site? Check in with your location.</p>
        <CheckIn :url="`/activities/${a.id}/check-in`" :max-accuracy="maxAccuracy" />
    </section>
    <p v-if="a.checkedIn" class="mt-4 text-sm"><span class="text-muted">Checked in</span> {{ a.checkedIn }}</p>

    <section v-if="a.status !== 'PLANNED'" class="mt-6 max-w-2xl rounded-xl border border-line bg-card p-4 text-sm">
        <p v-if="a.completedAt"><span class="text-muted">Done</span> {{ a.completedAt }}</p>
        <p v-if="a.outcome"><span class="text-muted">Outcome</span> {{ a.outcome }}</p>
        <p v-if="a.nextAction"><span class="text-muted">Next action</span> {{ a.nextAction }}<template v-if="a.followUpOn"> on {{ a.followUpOn }}</template></p>
        <p v-if="a.followUpActivityId"><Link :href="`/activities/${a.followUpActivityId}`" class="text-brand underline">Open the follow-up</Link></p>
        <p v-if="a.rescheduledToId"><Link :href="`/activities/${a.rescheduledToId}`" class="text-brand underline">Open the rescheduled activity</Link></p>
    </section>
    <p v-if="a.remarks" class="mt-4 max-w-2xl text-sm whitespace-pre-line">{{ a.remarks }}</p>

    <section v-if="canWork" class="mt-6 max-w-2xl rounded-xl border border-line bg-card p-4">
        <div class="flex flex-wrap gap-2">
            <button type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'complete' ? 'border-brand bg-brand text-brand-ink' : 'border-line'" @click="mode = 'complete'">Mark done</button>
            <button type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'reschedule' ? 'border-brand bg-brand text-brand-ink' : 'border-line'" @click="mode = 'reschedule'">Reschedule</button>
            <button type="button" class="rounded-lg border px-3 py-1.5 text-sm" :class="mode === 'cancel' ? 'border-bad bg-bad text-white' : 'border-line'" @click="mode = 'cancel'">Cancel</button>
        </div>

        <form v-if="mode === 'complete'" class="mt-4 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="complete">
            <Field id="outcome" label="Outcome" :error="done.errors.outcome" required>
                <select id="outcome" v-model="done.outcome" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="o in options.outcomes" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
            <Field id="next_action" label="Next action" :error="done.errors.next_action" required>
                <select id="next_action" v-model="done.next_action" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="o in options.nextActions" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
            <Field v-if="done.next_action && done.next_action !== 'NONE'" id="follow_up_on" label="Follow-up date" :error="done.errors.follow_up_on" required hint="A follow-up activity is planned for this date.">
                <input id="follow_up_on" v-model="done.follow_up_on" type="date" :min="tomorrow" :class="input" />
            </Field>
            <Field id="done-remarks" label="Notes" :error="done.errors.remarks" :required="done.outcome === 'OTHER'" class="sm:col-span-2">
                <textarea id="done-remarks" v-model="done.remarks" :class="input" rows="3" maxlength="2000" />
            </Field>
            <p v-if="done.errors.status" class="text-sm text-bad sm:col-span-2">{{ done.errors.status }}</p>
            <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="done.processing">Save</button>
        </form>

        <form v-if="mode === 'reschedule'" class="mt-4 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="reschedule">
            <Field id="new-time" label="New date and time" :error="moved.errors.starts_at" required>
                <input id="new-time" v-model="moved.starts_at" type="datetime-local" :class="input" />
            </Field>
            <Field id="move-reason" label="Why" :error="moved.errors.reason">
                <input id="move-reason" v-model="moved.reason" :class="input" maxlength="250" />
            </Field>
            <button type="submit" class="w-fit rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="moved.processing">Reschedule</button>
        </form>

        <form v-if="mode === 'cancel'" class="mt-4 space-y-3" novalidate @submit.prevent="cancel">
            <Field id="cancel-reason" label="Why" :error="cancelled.errors.reason" required>
                <input id="cancel-reason" v-model="cancelled.reason" :class="input" maxlength="250" />
            </Field>
            <button type="submit" class="rounded-lg bg-bad px-4 py-2 font-semibold text-white" :disabled="cancelled.processing">Cancel activity</button>
        </form>
    </section>
</template>
