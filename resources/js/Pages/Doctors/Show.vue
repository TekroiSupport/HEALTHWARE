<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ActivityPanel from '../../Components/ActivityPanel.vue';
import ConsentBadges from '../../Components/ConsentBadges.vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    doctor: { type: Object, required: true },
    options: { type: Object, required: true },
    canEdit: { type: Boolean, required: true },
    activities: { type: Object, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';

const editing = ref(false);
const form = useForm({
    name: props.doctor.name,
    specialty: props.doctor.specialtyCode,
    focus: props.doctor.focus ?? '',
    kol_level: props.doctor.kolCode ?? '',
    mobile: props.doctor.mobile ?? '',
    email: props.doctor.email ?? '',
    remarks: props.doctor.remarks ?? '',
});
function save() {
    form.transform((d) => ({ ...d, kol_level: d.kol_level || null })).put(`/doctors/${props.doctor.id}`, {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
}

const consent = useForm({ channel: 'whatsapp', granted: true, source: '', remarks: '' });
const recording = ref(false);
function record() {
    consent.post(`/doctors/${props.doctor.id}/consents`, {
        preserveScroll: true,
        onSuccess: () => {
            consent.reset();
            recording.value = false;
        },
    });
}

function makePrimary(h) {
    router.post(`/doctors/${props.doctor.id}/primary/${h.id}`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="doctor.name" />
    <Link href="/doctors" class="text-sm text-muted underline">‹ Doctors</Link>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ doctor.name }}</h1>
            <p class="mt-1 text-muted">
                {{ doctor.specialty }}<template v-if="doctor.focus"> · {{ doctor.focus }}</template><template v-if="doctor.kol"> · {{ doctor.kol }}</template>
            </p>
            <div class="mt-2"><ConsentBadges :whatsapp="doctor.whatsapp" :email="doctor.email" /></div>
        </div>
        <button v-if="canEdit && !editing" type="button" class="rounded-lg border border-line bg-card px-4 py-2 font-medium" @click="editing = true">Edit</button>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <form v-if="editing" class="mt-6 grid max-w-3xl gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2" novalidate @submit.prevent="save">
        <Field id="name" label="Name" :error="form.errors.name" required class="sm:col-span-2">
            <input id="name" v-model="form.name" :class="input" maxlength="120" />
        </Field>
        <Field id="specialty" label="Specialty" :error="form.errors.specialty" required>
            <select id="specialty" v-model="form.specialty" :class="input">
                <option v-for="o in options.specialties" :key="o.code" :value="o.code">{{ o.label }}</option>
            </select>
        </Field>
        <Field id="focus" label="Focus" :error="form.errors.focus" hint="For example: Endourology & stone disease">
            <input id="focus" v-model="form.focus" :class="input" maxlength="120" />
        </Field>
        <Field id="kol_level" label="KOL" :error="form.errors.kol_level">
            <select id="kol_level" v-model="form.kol_level" :class="input">
                <option value="">Not a KOL</option>
                <option v-for="o in options.kolLevels" :key="o.code" :value="o.code">{{ o.label }}</option>
            </select>
        </Field>
        <Field id="mobile" label="Mobile" :error="form.errors.mobile">
            <input id="mobile" v-model="form.mobile" :class="input" type="tel" maxlength="16" />
        </Field>
        <Field id="email" label="Email" :error="form.errors.email">
            <input id="email" v-model="form.email" :class="input" type="email" maxlength="120" />
        </Field>
        <Field id="remarks" label="Remarks" :error="form.errors.remarks" class="sm:col-span-2">
            <textarea id="remarks" v-model="form.remarks" :class="input" rows="2" maxlength="2000" />
        </Field>
        <div class="flex gap-3 sm:col-span-2">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="form.processing">Save</button>
            <button type="button" class="px-3 py-2 text-muted underline" @click="editing = false">Cancel</button>
        </div>
    </form>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="rounded-xl border border-line bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Hospitals</h2>
            <ul class="divide-y divide-line">
                <li v-for="h in doctor.hospitals" :key="h.id" class="flex flex-wrap items-start justify-between gap-2 p-4">
                    <div>
                        <Link v-if="h.visible" :href="`/accounts/${h.id}`" class="font-medium hover:text-brand">{{ h.name }}</Link>
                        <span v-else class="font-medium">{{ h.name }}</span>
                        <span v-if="h.primary" class="ml-2 rounded-full bg-chip px-2 py-0.5 text-xs">Primary</span>
                        <p class="text-sm text-muted">{{ h.city }} · {{ h.cluster }}<template v-if="h.designation"> · {{ h.designation }}</template></p>
                    </div>
                    <button v-if="canEdit && !h.primary" type="button" class="text-sm text-brand underline" @click="makePrimary(h)">Make primary</button>
                </li>
            </ul>
            <p class="border-t border-line p-4 text-sm text-muted">
                Mobile {{ doctor.mobile ?? '—' }} · Email {{ doctor.email ?? '—' }}<template v-if="doctor.remarks"><br />{{ doctor.remarks }}</template>
            </p>
        </section>

        <section class="rounded-xl border border-line bg-card">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <h2 class="font-semibold">Consent</h2>
                <button v-if="canEdit && !recording" type="button" class="text-sm font-medium text-brand underline" @click="recording = true">Record consent</button>
            </div>
            <p class="px-4 pt-3 text-sm text-muted">
                WhatsApp and email go only to doctors whose latest record for that channel is a yes. Records are never changed; a change of mind is a new record.
            </p>

            <form v-if="recording" class="grid gap-3 p-4 sm:grid-cols-2" novalidate @submit.prevent="record">
                <fieldset class="sm:col-span-2">
                    <legend class="text-sm font-medium">Channel</legend>
                    <div class="mt-1 flex gap-4">
                        <label class="flex items-center gap-2"><input v-model="consent.channel" type="radio" value="whatsapp" /> WhatsApp</label>
                        <label class="flex items-center gap-2"><input v-model="consent.channel" type="radio" value="email" /> Email</label>
                    </div>
                </fieldset>
                <fieldset class="sm:col-span-2">
                    <legend class="text-sm font-medium">The doctor</legend>
                    <div class="mt-1 flex gap-4">
                        <label class="flex items-center gap-2"><input v-model="consent.granted" type="radio" :value="true" /> agrees to be contacted</label>
                        <label class="flex items-center gap-2"><input v-model="consent.granted" type="radio" :value="false" /> does not agree / withdraws</label>
                    </div>
                </fieldset>
                <Field id="source" label="How we know" :error="consent.errors.source" required>
                    <select id="source" v-model="consent.source" :class="input">
                        <option value="" disabled>Choose</option>
                        <option v-for="o in options.sources" :key="o.code" :value="o.code">{{ o.label }}</option>
                    </select>
                </Field>
                <Field id="consent-remarks" label="Remarks" :error="consent.errors.remarks" :required="consent.source === 'OTHER'">
                    <input id="consent-remarks" v-model="consent.remarks" :class="input" maxlength="250" />
                </Field>
                <div class="flex gap-3 sm:col-span-2">
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="consent.processing">Record</button>
                    <button type="button" class="px-3 py-2 text-muted underline" @click="recording = false">Cancel</button>
                </div>
            </form>

            <p v-if="doctor.consentHistory.length === 0" class="p-4 text-muted">No consent recorded: no WhatsApp or email to this doctor.</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="(c, i) in doctor.consentHistory" :key="i" class="p-4 text-sm">
                    <p>
                        <span class="font-medium">{{ c.channel }}: {{ c.granted ? 'agreed' : 'did not agree / withdrew' }}</span>
                        <span class="text-muted"> · {{ c.source }}</span>
                    </p>
                    <p class="text-muted">{{ c.at }} · recorded by {{ c.by ?? '—' }}<template v-if="c.remarks"> · {{ c.remarks }}</template></p>
                </li>
            </ul>
        </section>
        <ActivityPanel class="lg:col-span-2" :panel="activities" :can-plan="activities.canPlan" :default-subject="`Call ${doctor.name}`" />
    </div>
</template>
