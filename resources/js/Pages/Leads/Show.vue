<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ActivityPanel from '../../Components/ActivityPanel.vue';
import Field from '../../Components/Field.vue';
import { localDate } from '../../dates.js';

const props = defineProps({
    lead: { type: Object, required: true },
    moves: { type: Array, required: true },
    assignees: { type: Array, required: true },
    options: { type: Object, required: true },
    canEditProfile: { type: Boolean, required: true },
    profileOptions: { type: Object, required: true },
    profile: { type: Object, required: true },
    activities: { type: Object, required: true },
    event: { type: Object, default: null },
    transfer: { type: Object, default: null },
    transferRegions: { type: Array, default: () => [] },
    routeClusters: { type: Array, default: () => [] },
});

const sendAway = useForm({ to_region_id: '', reason: '' });
const routeTo = useForm({ cluster_id: '' });

const page = usePage();
const status = computed(() => page.props.flash?.status);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';

const tomorrow = localDate(1);
const move = useForm({ status: '', communication_type: '', cold_call_reason: '', closure_reason: '', follow_up_on: '', remarks: '' });
const moveLabel = {
    CONTACTED: 'Record contact',
    PROFILED: 'Mark profiled',
    QUALIFIED: 'Qualify',
    COLD_CALL: 'Mark cold call',
    CLOSED: 'Close lead',
    ASSIGNED: 'Reopen',
};
function startMove(value) {
    move.reset();
    move.clearErrors();
    move.status = value;
}
function submitMove() {
    move.transform((d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]))).post(`/leads/${props.lead.id}/move`, {
        preserveScroll: true,
        onSuccess: () => move.reset(),
    });
}

const assign = useForm({ owner_id: props.assignees[0]?.id ?? '', reason: '' });
function submitAssign() {
    assign.post(`/leads/${props.lead.id}/assign`, { preserveScroll: true, onSuccess: () => assign.reset('reason') });
}

const editing = ref(false);
const prof = useForm({
    who: props.profile.contact_role ? 'other' : 'clinician',
    specialty: props.profile.specialty ?? '',
    contact_role: props.profile.contact_role ?? '',
    hospital_name: props.profile.hospital_name ?? '',
    product_interest: props.profile.product_interest ?? '',
    requirement: props.profile.requirement ?? '',
    email: props.profile.email ?? '',
});
function saveProfile() {
    prof.transform((d) => ({
        ...d,
        specialty: d.who === 'clinician' ? d.specialty || null : null,
        contact_role: d.who === 'other' ? d.contact_role || null : null,
    })).put(`/leads/${props.lead.id}/profile`, { preserveScroll: true, onSuccess: () => (editing.value = false) });
}
</script>

<template>
    <Head :title="lead.name" />
    <Link href="/leads" class="text-sm text-muted underline">‹ Leads</Link>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ lead.name }}</h1>
            <p class="mt-1 text-muted">{{ [lead.who, lead.hospital, lead.city].filter(Boolean).join(' · ') }}</p>
            <p class="mt-1 text-sm">
                <span class="rounded-full bg-chip px-2 py-0.5 font-medium">{{ lead.statusLabel }}</span>
                <span class="text-muted"> · owner {{ lead.owner ?? 'not assigned yet' }} · {{ lead.region }} · {{ lead.cluster }}</span>
                <span v-if="lead.followUp" class="text-muted"> · follow up {{ lead.followUp }}</span>
            </p>
        </div>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="lead.opportunityId" class="mt-4 text-sm">
        Converted · <Link :href="`/opportunities/${lead.opportunityId}`" class="text-brand underline">open the opportunity</Link>
    </p>
    <p v-if="page.props.errors?.status" class="mt-4 text-sm text-bad">{{ page.props.errors.status }}</p>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <section v-if="moves.length" class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">Next step</h2>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button
                        v-for="m in moves"
                        :key="m.value"
                        type="button"
                        class="rounded-lg border px-3 py-1.5 text-sm"
                        :class="move.status === m.value ? 'border-brand bg-brand text-brand-ink' : 'border-line'"
                        :aria-pressed="move.status === m.value"
                        @click="startMove(m.value)"
                    >
                        {{ moveLabel[m.value] ?? m.label }}
                    </button>
                </div>
                <p v-if="move.status === 'PROFILED' && !lead.profileComplete" class="mt-3 text-sm text-bad">
                    Fill the profile first: hospital, specialty or role, product interest and current requirement.
                </p>

                <form v-if="move.status" class="mt-4 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="submitMove">
                    <Field v-if="move.status === 'CONTACTED'" id="communication_type" label="How" :error="move.errors.communication_type" required>
                        <select id="communication_type" v-model="move.communication_type" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="o in options.communication" :key="o.code" :value="o.code">{{ o.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="move.status === 'COLD_CALL'" id="cold_call_reason" label="Reason" :error="move.errors.cold_call_reason" required>
                        <select id="cold_call_reason" v-model="move.cold_call_reason" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="o in options.coldReasons" :key="o.code" :value="o.code">{{ o.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="move.status === 'CLOSED'" id="closure_reason" label="Reason" :error="move.errors.closure_reason" required>
                        <select id="closure_reason" v-model="move.closure_reason" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="o in options.closureReasons" :key="o.code" :value="o.code">{{ o.label }}</option>
                        </select>
                    </Field>
                    <Field
                        v-if="['CONTACTED', 'COLD_CALL'].includes(move.status)"
                        id="follow_up_on"
                        label="Follow up on"
                        :error="move.errors.follow_up_on"
                        :required="move.status === 'COLD_CALL'"
                    >
                        <input id="follow_up_on" v-model="move.follow_up_on" type="date" :min="tomorrow" :class="input" />
                    </Field>
                    <Field id="move-remarks" label="Remarks" :error="move.errors.remarks" :required="move.status === 'ASSIGNED'" class="sm:col-span-2">
                        <textarea id="move-remarks" v-model="move.remarks" :class="input" rows="2" maxlength="2000" />
                    </Field>
                    <div class="flex gap-3 sm:col-span-2">
                        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="move.processing">Save</button>
                        <button type="button" class="px-3 py-2 text-muted underline" @click="move.reset()">Cancel</button>
                    </div>
                </form>
                <Link
                    v-if="lead.status === 'QUALIFIED'"
                    :href="`/opportunities/new?lead=${lead.id}`"
                    class="mt-4 inline-block rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink"
                >
                    Convert to opportunity
                </Link>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Profile</h2>
                    <button v-if="canEditProfile && !editing" type="button" class="text-sm font-medium text-brand underline" @click="editing = true">Edit</button>
                </div>
                <form v-if="editing" class="grid gap-3 p-4 sm:grid-cols-2" novalidate @submit.prevent="saveProfile">
                    <fieldset class="sm:col-span-2">
                        <legend class="text-sm font-medium">Who is it</legend>
                        <div class="mt-1 flex gap-4 text-sm">
                            <label class="flex items-center gap-2"><input v-model="prof.who" type="radio" value="clinician" /> A clinician</label>
                            <label class="flex items-center gap-2"><input v-model="prof.who" type="radio" value="other" /> Not a clinician</label>
                        </div>
                    </fieldset>
                    <Field v-if="prof.who === 'clinician'" id="p-specialty" label="Specialty" :error="prof.errors.specialty" required>
                        <select id="p-specialty" v-model="prof.specialty" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="o in profileOptions.specialties" :key="o.code" :value="o.code">{{ o.label }}</option>
                        </select>
                    </Field>
                    <Field v-else id="p-role" label="Role" :error="prof.errors.contact_role" required>
                        <select id="p-role" v-model="prof.contact_role" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="o in profileOptions.roles" :key="o.code" :value="o.code">{{ o.label }}</option>
                        </select>
                    </Field>
                    <Field id="p-product" label="Product interest" :error="prof.errors.product_interest" required>
                        <select id="p-product" v-model="prof.product_interest" :class="input">
                            <option v-for="o in profileOptions.products" :key="o.code" :value="o.code">{{ o.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="!lead.accountId" id="p-hospital" label="Hospital" :error="prof.errors.hospital_name" required>
                        <input id="p-hospital" v-model="prof.hospital_name" :class="input" maxlength="150" />
                    </Field>
                    <Field id="p-email" label="Email" :error="prof.errors.email">
                        <input id="p-email" v-model="prof.email" type="email" :class="input" maxlength="120" />
                    </Field>
                    <Field id="p-req" label="Current requirement" :error="prof.errors.requirement" class="sm:col-span-2">
                        <textarea id="p-req" v-model="prof.requirement" :class="input" rows="3" maxlength="2000" />
                    </Field>
                    <div class="flex gap-3 sm:col-span-2">
                        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="prof.processing">Save</button>
                        <button type="button" class="px-3 py-2 text-muted underline" @click="editing = false">Cancel</button>
                    </div>
                </form>
                <dl v-else class="grid gap-x-6 gap-y-2 p-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-muted">Mobile</dt><dd>{{ lead.mobile ?? '—' }}</dd></div>
                    <div><dt class="text-muted">Email</dt><dd>{{ lead.email ?? '—' }}</dd></div>
                    <div>
                        <dt class="text-muted">Hospital</dt>
                        <dd>
                            <Link v-if="lead.accountId" :href="`/accounts/${lead.accountId}`" class="text-brand underline">{{ lead.hospital }}</Link>
                            <template v-else>{{ lead.hospital ?? '—' }} <span class="text-muted">(not an account yet)</span></template>
                        </dd>
                    </div>
                    <div><dt class="text-muted">City · PIN</dt><dd>{{ lead.city }}{{ lead.pin ? ` · ${lead.pin}` : '' }}</dd></div>
                    <div><dt class="text-muted">Product interest</dt><dd>{{ lead.interest }}</dd></div>
                    <div><dt class="text-muted">Source</dt><dd>{{ lead.source }}<template v-if="lead.referredBy"> · {{ lead.referredBy }}</template><template v-if="event"> · <Link :href="`/events/${event.id}`" class="text-brand underline">{{ event.name }}</Link></template></dd></div>
                    <div class="sm:col-span-2"><dt class="text-muted">Current requirement</dt><dd>{{ lead.requirement ?? '—' }}</dd></div>
                    <div v-if="lead.coldCallReason"><dt class="text-muted">Cold-call reason</dt><dd>{{ lead.coldCallReason }}</dd></div>
                    <div v-if="lead.closureReason"><dt class="text-muted">Closure reason</dt><dd>{{ lead.closureReason }}</dd></div>
                    <div v-if="lead.remarks" class="sm:col-span-2"><dt class="text-muted">Remarks</dt><dd>{{ lead.remarks }}</dd></div>
                </dl>
            </section>
        </div>

        <aside class="space-y-6">
            <section v-if="routeClusters.length" class="rounded-xl border border-warn bg-card p-4">
                <h2 class="font-semibold">Route this lead</h2>
                <p class="mt-1 text-sm text-muted">Its PIN and city are in no cluster. Choose one; its Regional Manager can then assign it.</p>
                <form class="mt-3 space-y-3" novalidate @submit.prevent="routeTo.post(`/leads/${lead.id}/route`, { preserveScroll: true })">
                    <Field id="route_cluster" label="Cluster" :error="routeTo.errors.cluster_id" required>
                        <select id="route_cluster" v-model="routeTo.cluster_id" class="w-full rounded-lg border border-line bg-card px-3 py-2">
                            <option value="" disabled>Choose</option>
                            <option v-for="c in routeClusters" :key="c.id" :value="c.id">{{ c.label }}</option>
                        </select>
                    </Field>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="routeTo.processing">Route</button>
                </form>
            </section>

            <section v-if="transfer" class="rounded-xl border border-warn bg-warn-soft p-4 text-sm text-warn">
                <p class="font-semibold">Waiting for the Regional Manager of {{ transfer.region }}</p>
                <p class="mt-1">{{ transfer.by }}: {{ transfer.reason }}</p>
            </section>
            <section v-else-if="transferRegions.length" class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">Send to another region</h2>
                <p class="mt-1 text-sm text-muted">Its Regional Manager approves and assigns it.</p>
                <form class="mt-3 space-y-3" novalidate @submit.prevent="sendAway.post(`/leads/${lead.id}/transfer`, { preserveScroll: true })">
                    <Field id="to_region" label="Region" :error="sendAway.errors.to_region_id" required>
                        <select id="to_region" v-model="sendAway.to_region_id" class="w-full rounded-lg border border-line bg-card px-3 py-2">
                            <option value="" disabled>Choose</option>
                            <option v-for="r in transferRegions" :key="r.id" :value="r.id">{{ r.name }}</option>
                        </select>
                    </Field>
                    <Field id="transfer_reason" label="Why" :error="sendAway.errors.reason" required>
                        <input id="transfer_reason" v-model="sendAway.reason" class="w-full rounded-lg border border-line bg-card px-3 py-2" maxlength="250" />
                    </Field>
                    <button type="submit" class="rounded-lg border border-line px-4 py-2 font-medium" :disabled="sendAway.processing">Send for approval</button>
                </form>
            </section>

            <section v-if="assignees.length" class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">{{ lead.ownerId ? 'Reassign' : 'Assign' }}</h2>
                <form class="mt-3 space-y-3" novalidate @submit.prevent="submitAssign">
                    <Field id="owner_id" label="Sales Exec" :error="assign.errors.owner_id">
                        <select id="owner_id" v-model="assign.owner_id" :class="input">
                            <option v-for="a in assignees" :key="a.id" :value="a.id">{{ a.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="lead.ownerId" id="reason" label="Why" :error="assign.errors.reason" required>
                        <input id="reason" v-model="assign.reason" :class="input" maxlength="250" />
                    </Field>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="assign.processing">{{ lead.ownerId ? 'Reassign' : 'Assign' }}</button>
                </form>
            </section>

            <ActivityPanel :panel="activities" :can-plan="activities.canPlan" default-subject="Follow up" />

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">History</h2>
                <ol class="divide-y divide-line">
                    <li v-for="(h, i) in lead.history" :key="i" class="p-4 text-sm">
                        <p class="font-medium">{{ h.text }}</p>
                        <p class="text-muted">{{ h.at }} · {{ h.by }}</p>
                        <p v-if="h.remarks" class="mt-1">{{ h.remarks }}</p>
                    </li>
                </ol>
            </section>
        </aside>
    </div>
</template>
