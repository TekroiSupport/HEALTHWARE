<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AccountFinancials from '../../Components/AccountFinancials.vue';
import AccountSummaryCard from '../../Components/AccountSummaryCard.vue';
import ActivityPanel from '../../Components/ActivityPanel.vue';
import ConsentBadges from '../../Components/ConsentBadges.vue';
import Field from '../../Components/Field.vue';
import { money } from '../../money.js';

const props = defineProps({
    account: { type: Object, required: true },
    doctors: { type: Array, required: true },
    opportunities: { type: Array, default: () => [] },
    specialties: { type: Array, required: true },
    kolLevels: { type: Array, required: true },
    existingDoctor: { type: Object, default: null },
    canEdit: { type: Boolean, required: true },
    canSiteQr: { type: Boolean, default: false },
    activities: { type: Object, required: true },
    sap: { type: Object, required: true },
    financials: { type: Object, default: null },
    summary: { type: Object, default: undefined },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const tabs = [
    ['overview', 'Overview'],
    ['doctors', 'Doctors'],
    ['installed', 'Installed'],
    ['opportunities', 'Opportunities'],
    ['activity', 'Activity'],
    ['financials', 'Financials'],
    ['service', 'Service'],
];
const comesWith = {
    installed: 'the installed-base module (equipment cards from SAP)',
    financials: 'linking the account to its SAP customer: Sales Support or Finance does that from Overview',
    service: 'the service integration',
};
const tab = ref(props.existingDoctor || page.props.errors?.doctor ? 'doctors' : 'overview');

// Financials are read live from SAP, only when the tab is opened
const loadingFinancials = ref(false);
function openTab(key) {
    tab.value = key;
    if (key === 'financials' && props.sap.code && !props.financials) {
        loadingFinancials.value = true;
        router.reload({ only: ['financials'], onFinish: () => (loadingFinancials.value = false) });
    }
}
const link = useForm({ card_code: '' });
function linkTo(code) {
    link.card_code = code;
    link.post(`/accounts/${props.account.id}/sap-link`, { preserveScroll: true });
}

const addingDoctor = ref(false);
const doc = useForm({ name: '', specialty: '', focus: '', kol_level: '', mobile: '', email: '', designation: '' });
function addDoctor() {
    doc.transform((d) => ({ ...d, kol_level: d.kol_level || null })).post(`/accounts/${props.account.id}/doctors`, {
        preserveScroll: true,
        onSuccess: () => {
            if (!page.props.existingDoctor) {
                doc.reset();
                addingDoctor.value = false;
            }
        },
    });
}
function linkExisting() {
    router.post(
        `/accounts/${props.account.id}/doctors/link`,
        { mobile: props.existingDoctor.mobile, designation: doc.designation || null },
        { preserveScroll: true, onSuccess: () => { doc.reset(); addingDoctor.value = false; } },
    );
}
function unlinkDoctor(d) {
    if (confirm(`Remove ${d.name} from ${props.account.name}? The doctor stays at their other hospitals.`)) {
        router.delete(`/accounts/${props.account.id}/doctors/${d.id}`, { preserveScroll: true });
    }
}

const editing = ref(null); // department id, 'new', or null
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const dept = useForm({ specialty: '', beds: '', ots: '', cases: '', equipment: '' });
const used = computed(() => new Set(props.account.departments.map((d) => d.specialty)));

function startNew() {
    dept.reset();
    dept.clearErrors();
    editing.value = 'new';
}

function startEdit(d) {
    dept.clearErrors();
    Object.assign(dept, { specialty: d.specialty, beds: d.beds ?? '', ots: d.ots ?? '', cases: d.cases ?? '', equipment: d.equipment ?? '' });
    editing.value = d.id;
}

function save() {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    const data = (d) => ({ ...d, beds: d.beds === '' ? null : d.beds, ots: d.ots === '' ? null : d.ots });
    if (editing.value === 'new') {
        dept.transform(data).post(`/accounts/${props.account.id}/departments`, opts);
    } else {
        dept.transform(data).put(`/accounts/${props.account.id}/departments/${editing.value}`, opts);
    }
}

function remove(d) {
    if (confirm(`Remove ${d.specialtyLabel} from this account?`)) {
        router.delete(`/accounts/${props.account.id}/departments/${d.id}`, { preserveScroll: true });
    }
}

const facts = computed(() => [
    ['Beds', props.account.beds],
    ['OTs', props.account.ots],
    ['Departments', props.account.departments.length],
]);
</script>

<template>
    <Head :title="account.name" />
    <Link href="/accounts" class="text-sm text-muted underline">‹ Accounts</Link>

    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">
                {{ account.name }}
                <span v-if="account.tag" class="ml-1 align-middle rounded-full bg-chip px-2 py-0.5 text-sm font-normal">{{ account.tag }}</span>
            </h1>
            <p class="mt-1 text-muted">
                {{ account.classification }} · {{ account.region }} · {{ account.cluster }} · Owner {{ account.owner ?? 'none' }} ·
                {{ account.sapCode ? `SAP ${account.sapCode}` : 'no SAP code yet' }}
            </p>
        </div>
        <div class="flex gap-2">
            <Link v-if="canSiteQr" :href="`/accounts/${account.id}/site-qr`" class="rounded-lg border border-line bg-card px-4 py-2 font-medium">Site QR</Link>
            <Link v-if="canEdit" :href="`/accounts/${account.id}/edit`" class="rounded-lg border border-line bg-card px-4 py-2 font-medium">Edit</Link>
        </div>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <nav class="mt-5 flex gap-1 overflow-x-auto border-b border-line" aria-label="Account sections">
        <button
            v-for="[key, label] in tabs"
            :key="key"
            type="button"
            class="-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap"
            :class="tab === key ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted'"
            :aria-current="tab === key ? 'page' : undefined"
            @click="openTab(key)"
        >
            {{ label }}
        </button>
    </nav>

    <section v-if="tab === 'doctors'" class="mt-6 rounded-xl border border-line bg-card">
        <div class="flex items-center justify-between border-b border-line px-4 py-3">
            <h2 class="font-semibold">Doctors at {{ account.name }}</h2>
            <button v-if="canEdit && !addingDoctor" type="button" class="text-sm font-medium text-brand underline" @click="addingDoctor = true">+ Add doctor</button>
        </div>
        <p v-if="page.props.errors?.doctor" class="mx-4 mt-3 text-sm text-bad">{{ page.props.errors.doctor }}</p>

        <div v-if="existingDoctor" class="m-4 rounded-xl border border-bad p-4" role="alert">
            <p class="font-semibold">{{ existingDoctor.name }} already has this mobile number</p>
            <p class="text-sm text-muted">{{ existingDoctor.specialty }} · primary hospital {{ existingDoctor.hospital ?? '—' }}</p>
            <p class="mt-2 text-sm">One doctor can work at many hospitals. Link this doctor to {{ account.name }} instead of adding a copy.</p>
            <button type="button" class="mt-3 rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="linkExisting">Link {{ existingDoctor.name }}</button>
        </div>

        <form v-if="addingDoctor" class="grid gap-3 border-b border-line p-4 sm:grid-cols-2" novalidate @submit.prevent="addDoctor">
            <Field id="doc-name" label="Name" :error="doc.errors.name" required>
                <input id="doc-name" v-model="doc.name" :class="input" maxlength="120" placeholder="Dr. " />
            </Field>
            <Field id="doc-specialty" label="Specialty" :error="doc.errors.specialty" required>
                <select id="doc-specialty" v-model="doc.specialty" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="s in specialties" :key="s.code" :value="s.code">{{ s.label }}</option>
                </select>
            </Field>
            <Field id="doc-mobile" label="Mobile" :error="doc.errors.mobile" hint="Used to find the doctor at other hospitals.">
                <input id="doc-mobile" v-model="doc.mobile" :class="input" type="tel" maxlength="16" />
            </Field>
            <Field id="doc-email" label="Email" :error="doc.errors.email">
                <input id="doc-email" v-model="doc.email" :class="input" type="email" maxlength="120" />
            </Field>
            <Field id="doc-designation" label="Role here" :error="doc.errors.designation" hint="For example: HOD Urology, visiting consultant">
                <input id="doc-designation" v-model="doc.designation" :class="input" maxlength="80" />
            </Field>
            <Field id="doc-kol" label="KOL" :error="doc.errors.kol_level">
                <select id="doc-kol" v-model="doc.kol_level" :class="input">
                    <option value="">Not a KOL</option>
                    <option v-for="o in kolLevels" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
            <p class="text-sm text-muted sm:col-span-2">Record WhatsApp and email consent on the doctor's page after adding.</p>
            <div class="flex gap-3 sm:col-span-2">
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="doc.processing">Add doctor</button>
                <button type="button" class="px-3 py-2 text-muted underline" @click="addingDoctor = false">Cancel</button>
            </div>
        </form>

        <p v-if="doctors.length === 0 && !addingDoctor" class="p-4 text-muted">No doctors yet.</p>
        <ul v-else class="divide-y divide-line">
            <li v-for="d in doctors" :key="d.id" class="flex flex-wrap items-start justify-between gap-2 p-4">
                <div>
                    <Link :href="`/doctors/${d.id}`" class="font-medium hover:text-brand">{{ d.name }}</Link>
                    <span v-if="d.kol" class="ml-2 rounded-full bg-chip px-2 py-0.5 text-xs">KOL</span>
                    <p class="text-sm text-muted">{{ d.specialty }}<template v-if="d.designation"> · {{ d.designation }}</template><template v-if="!d.primary"> · primary hospital elsewhere</template></p>
                    <div class="mt-1"><ConsentBadges :whatsapp="d.whatsapp" :email="d.email" /></div>
                </div>
                <button v-if="canEdit" type="button" class="text-sm text-muted underline" @click="unlinkDoctor(d)">Remove from account</button>
            </li>
        </ul>
    </section>

    <section v-else-if="tab === 'opportunities'" class="mt-6 rounded-xl border border-line bg-card">
        <div class="flex items-center justify-between border-b border-line px-4 py-3">
            <h2 class="font-semibold">Opportunities</h2>
            <Link v-if="canEdit" :href="`/opportunities/new?account=${account.id}`" class="text-sm font-medium text-brand underline">+ New opportunity</Link>
        </div>
        <p v-if="opportunities.length === 0" class="p-4 text-muted">No opportunities yet.</p>
        <ul v-else class="divide-y divide-line">
            <li v-for="o in opportunities" :key="o.id" class="flex flex-wrap items-start justify-between gap-2 p-4">
                <div>
                    <Link :href="`/opportunities/${o.id}`" class="font-medium hover:text-brand">{{ o.title }}</Link>
                    <p class="text-sm text-muted">{{ o.principal }} · close {{ o.closeOn }} · {{ o.owner ?? '—' }}</p>
                </div>
                <div class="text-right">
                    <p class="font-medium">{{ money(o.value) }}</p>
                    <span class="rounded-full bg-chip px-2 py-0.5 text-xs">{{ o.stage }} · {{ o.stageLabel }}</span>
                </div>
            </li>
        </ul>
    </section>

    <ActivityPanel v-else-if="tab === 'activity'" class="mt-6" :panel="activities" :can-plan="activities.canPlan" :default-subject="`Visit ${account.name}`" />

    <AccountFinancials v-else-if="tab === 'financials' && sap.code" :data="financials" :loading="loadingFinancials" />

    <div v-else-if="tab !== 'overview'" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">
        This section arrives with {{ comesWith[tab] }}.
    </div>

    <AccountSummaryCard v-if="tab === 'overview'" :account-id="account.id" :summary="summary" />
    <div v-if="tab === 'overview'" class="mt-6 grid gap-6 lg:grid-cols-3">
        <section class="space-y-6 lg:col-span-2">
            <div class="grid grid-cols-3 gap-3">
                <div v-for="[label, value] in facts" :key="label" class="rounded-xl border border-line bg-card p-4">
                    <p class="text-2xl font-semibold">{{ value ?? '—' }}</p>
                    <p class="text-sm text-muted">{{ label }}</p>
                </div>
            </div>

            <div class="rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Departments</h2>
                    <button v-if="canEdit && editing === null" type="button" class="text-sm font-medium text-brand underline" @click="startNew">+ Add department</button>
                </div>

                <form v-if="editing !== null" class="grid gap-3 border-b border-line p-4 sm:grid-cols-2" novalidate @submit.prevent="save">
                    <Field id="specialty" label="Department" :error="dept.errors.specialty" required class="sm:col-span-2">
                        <select id="specialty" v-model="dept.specialty" :class="input">
                            <option value="" disabled>Choose</option>
                            <option
                                v-for="s in specialties"
                                :key="s.code"
                                :value="s.code"
                                :disabled="used.has(s.code) && (editing === 'new' || account.departments.find((d) => d.id === editing)?.specialty !== s.code)"
                            >
                                {{ s.label }}
                            </option>
                        </select>
                    </Field>
                    <Field id="dept-beds" label="Beds" :error="dept.errors.beds">
                        <input id="dept-beds" v-model="dept.beds" type="number" min="0" :class="input" />
                    </Field>
                    <Field id="dept-ots" label="OTs" :error="dept.errors.ots">
                        <input id="dept-ots" v-model="dept.ots" type="number" min="0" :class="input" />
                    </Field>
                    <Field id="cases" label="Cases" :error="dept.errors.cases" hint="For example: ~120 PCNL / URS per month" class="sm:col-span-2">
                        <input id="cases" v-model="dept.cases" maxlength="250" :class="input" />
                    </Field>
                    <Field id="equipment" label="Equipment" :error="dept.errors.equipment" class="sm:col-span-2">
                        <input id="equipment" v-model="dept.equipment" maxlength="250" :class="input" />
                    </Field>
                    <div class="flex gap-3 sm:col-span-2">
                        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="dept.processing">Save</button>
                        <button type="button" class="px-3 py-2 text-muted underline" @click="editing = null">Cancel</button>
                    </div>
                </form>

                <p v-if="account.departments.length === 0 && editing === null" class="p-4 text-muted">No departments yet.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="d in account.departments" :key="d.id" class="flex flex-wrap items-start justify-between gap-2 p-4">
                        <div>
                            <p class="font-medium">{{ d.specialtyLabel }}</p>
                            <p class="text-sm text-muted">
                                {{ d.beds ?? '—' }} beds · {{ d.ots ?? '—' }} OTs<template v-if="d.cases"> · {{ d.cases }}</template>
                            </p>
                            <p v-if="d.equipment" class="text-sm text-muted">{{ d.equipment }}</p>
                        </div>
                        <div v-if="canEdit && editing === null" class="flex gap-3 text-sm">
                            <button type="button" class="text-brand underline" @click="startEdit(d)">Edit</button>
                            <button type="button" class="text-muted underline" @click="remove(d)">Remove</button>
                        </div>
                    </li>
                </ul>
            </div>
        </section>

        <aside class="h-fit space-y-2 rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="mb-2 font-semibold">Details</h2>
            <p>{{ [account.address, account.area].filter(Boolean).join(', ') }}</p>
            <p>{{ [account.city, [account.state, account.pin].filter(Boolean).join(' ')].filter(Boolean).join(', ') }}</p>
            <p v-if="account.phone">Phone {{ account.phone }}</p>
            <p v-if="account.email">{{ account.email }}</p>
            <p v-if="account.website">{{ account.website }}</p>
            <p v-if="account.gstin">GSTIN {{ account.gstin }}</p>
            <p v-if="account.remarks" class="border-t border-line pt-2 text-muted">{{ account.remarks }}</p>

            <div class="border-t border-line pt-3">
                <h3 class="font-semibold">In SAP</h3>
                <template v-if="sap.code">
                    <p>{{ sap.code }}<template v-if="sap.name"> · {{ sap.name }}</template><template v-if="sap.type"> · {{ sap.type }}</template></p>
                    <p v-if="sap.linkedBy" class="text-muted">Linked by {{ sap.linkedBy }}, {{ sap.linkedAt }}</p>
                </template>
                <p v-else class="text-muted">Not in SAP yet. It is created there with the first quotation, unless it is linked to an existing SAP customer.</p>

                <div v-if="sap.canLink" class="mt-2 space-y-2">
                    <p v-if="sap.candidates.length" class="font-medium">Possible SAP customers</p>
                    <ul class="space-y-2">
                        <li v-for="c in sap.candidates" :key="c.code" class="rounded-lg border border-line p-2">
                            <p class="font-medium">{{ c.code }} · {{ c.name }}</p>
                            <p class="text-muted">{{ c.type }} · {{ c.city ?? '—' }}<template v-if="c.gstin"> · {{ c.gstin }}</template> · {{ c.reasons.join(', ') }}</p>
                            <button type="button" class="mt-1 text-brand underline" :disabled="link.processing" @click="linkTo(c.code)">Link to {{ c.code }}</button>
                        </li>
                    </ul>
                    <form class="flex gap-2" novalidate @submit.prevent="linkTo(link.card_code)">
                        <label for="card_code" class="sr-only">SAP customer code</label>
                        <input id="card_code" v-model="link.card_code" class="w-32 rounded-lg border border-line bg-card px-2 py-1.5 uppercase" maxlength="15" placeholder="C00320" />
                        <button type="submit" class="rounded-lg border border-line px-3 py-1.5" :disabled="link.processing">Link</button>
                    </form>
                    <p v-if="link.errors.card_code" class="text-bad" role="alert">{{ link.errors.card_code }}</p>
                </div>
            </div>
        </aside>
    </div>
</template>
