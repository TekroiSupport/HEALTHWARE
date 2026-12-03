<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { localDate } from '../../dates.js';

const props = defineProps({
    programme: { type: Object, required: true },
    surveyItems: { type: Array, required: true },
    canWork: { type: Boolean, required: true },
    engineers: { type: Array, default: () => [] },
});
// follows the page's props, so a save shows the programme as it now stands
const p = computed(() => props.programme);
const page = usePage();
const status = computed(() => page.props.flash?.status);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2 disabled:bg-bg disabled:text-muted';

const site = useForm({
    survey: Object.fromEntries(props.surveyItems.map((i) => [i.code, props.programme.survey[i.code] ?? 'PENDING'])),
    first_case_on: props.programme.firstCaseOn ?? '',
    surgeons_trained: props.programme.surgeonsTrained,
    theatre_trained: props.programme.theatreTrained,
    committed_cases: props.programme.committedCases ?? '',
});
const saveSite = () => site.transform((d) => ({ ...d, first_case_on: d.first_case_on || null, committed_cases: d.committed_cases === '' ? null : d.committed_cases })).put(`/toumai/${p.value.id}/site`, { preserveScroll: true });
const step = useForm({ note: '' });
const completeStep = () => step.post(`/toumai/${p.value.id}/step`, { preserveScroll: true, onSuccess: () => step.reset() });
const cae = useForm({ cae_id: props.programme.caeId });
const instrument = useForm({ name: '', serial: '', max_uses: 30 });
const addInstrument = () => instrument.post(`/toumai/${p.value.id}/instruments`, { preserveScroll: true, onSuccess: () => instrument.reset() });
const kase = useForm({ done_on: localDate(), surgeon: '', procedure: '', remarks: '', instruments: [] });
const logCase = () => kase.post(`/toumai/${p.value.id}/cases`, { preserveScroll: true, onSuccess: () => kase.reset() });
const stepStyle = { Done: 'bg-chip text-muted', 'In progress': 'border border-brand bg-card font-semibold', 'Not started': 'bg-card text-muted border border-line' };
</script>

<template>
    <Head :title="p.ref" />
    <Link href="/toumai" class="text-sm text-muted underline">‹ Toumai programme</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ p.site }}</h1>
    <p class="mt-1 text-muted">{{ p.ref }} · {{ p.place }} · <Link :href="`/opportunities/${p.opportunity.id}`" class="underline">{{ p.opportunity.title }}</Link> · owner {{ p.owner ?? '—' }} · engineer {{ p.cae ?? 'not assigned' }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <ol class="mt-5 grid gap-2 sm:grid-cols-5" aria-label="Steps">
        <li v-for="s in p.steps" :key="s.code" class="rounded-lg px-3 py-2 text-sm" :class="stepStyle[s.status]" :aria-current="s.status === 'In progress' ? 'step' : undefined">
            <p>{{ s.code }} {{ s.name }}</p>
            <p class="text-xs">{{ s.status }}<span v-if="s.on"> · {{ s.on }}</span></p>
        </li>
    </ol>
    <p v-if="p.step === 'LIVE'" class="mt-3 rounded-lg bg-brand px-3 py-2 text-sm font-semibold text-brand-ink">Live since {{ p.liveOn }}</p>

    <div class="mt-6 grid max-w-6xl gap-6 lg:grid-cols-[1fr_22rem]">
        <div class="min-w-0 space-y-6">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">Site</h2>
                <form class="mt-3 space-y-4" novalidate @submit.prevent="saveSite">
                    <fieldset :disabled="!canWork">
                        <legend class="mb-2 text-muted">R1 site survey</legend>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <label v-for="i in surveyItems" :key="i.code" class="flex items-center justify-between gap-2 rounded-lg border border-line px-3 py-2">
                                <span>{{ i.label }}</span>
                                <select v-model="site.survey[i.code]" class="rounded-md border border-line bg-card px-2 py-1">
                                    <option value="OK">OK</option><option value="PENDING">Pending</option><option value="ACTION">Action needed</option>
                                </select>
                            </label>
                        </div>
                    </fieldset>
                    <fieldset class="grid gap-3 sm:grid-cols-2" :disabled="!canWork">
                        <label class="grid gap-1"><span class="text-muted">First case (R2)</span><input v-model="site.first_case_on" type="date" :class="input" /></label>
                        <label class="grid gap-1"><span class="text-muted">Committed cases a month</span><input v-model="site.committed_cases" type="number" min="0" :class="input" /></label>
                        <label class="grid gap-1"><span class="text-muted">Surgeons trained (R3)</span><input v-model="site.surgeons_trained" type="number" min="0" :class="input" /></label>
                        <label class="grid gap-1"><span class="text-muted">Theatre staff trained (R4)</span><input v-model="site.theatre_trained" type="number" min="0" :class="input" /></label>
                    </fieldset>
                    <button v-if="canWork" type="submit" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="site.processing">Save</button>
                </form>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Cases done</h2>
                <form v-if="canWork && p.step !== 'R1' && p.step !== 'R2'" class="grid gap-3 border-b border-line p-4 text-sm sm:grid-cols-2" novalidate @submit.prevent="logCase">
                    <label class="grid gap-1"><span class="text-muted">Done on</span><input v-model="kase.done_on" type="date" :max="localDate()" :class="input" /></label>
                    <label class="grid gap-1"><span class="text-muted">Surgeon</span><input v-model="kase.surgeon" maxlength="120" :class="input" /></label>
                    <label class="grid gap-1 sm:col-span-2"><span class="text-muted">Procedure</span><input v-model="kase.procedure" maxlength="150" :class="input" /></label>
                    <div v-if="p.instruments.length" class="grid gap-1 sm:col-span-2"><span class="text-muted">Instruments used</span>
                        <div class="flex flex-wrap gap-2">
                            <label v-for="i in p.instruments" :key="i.id" class="flex items-center gap-1.5 rounded-lg border border-line px-2 py-1" :class="i.usable ? '' : 'opacity-50'">
                                <input v-model="kase.instruments" type="checkbox" :value="i.id" :disabled="!i.usable" /> {{ i.name }}
                            </label>
                        </div>
                    </div>
                    <p v-for="e in [kase.errors.done_on, kase.errors.surgeon, kase.errors.procedure, kase.errors.instruments].filter(Boolean)" :key="e" class="text-bad sm:col-span-2">{{ e }}</p>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60 sm:w-fit" :disabled="kase.processing">Log case</button>
                </form>
                <p v-if="!p.cases.length" class="p-4 text-sm text-muted">No cases yet{{ p.step === 'R1' || p.step === 'R2' ? ': cases are logged from R3.' : '.' }}</p>
                <ul v-else class="divide-y divide-line text-sm">
                    <li v-for="c in p.cases" :key="c.id" class="px-4 py-2">
                        <p class="font-medium">{{ c.on }} · {{ c.procedure }}</p>
                        <p class="text-muted">{{ c.surgeon }}<span v-if="c.instruments.length"> · {{ c.instruments.join(', ') }}</span> · logged by {{ c.by }}</p>
                    </li>
                </ul>
            </section>
        </div>

        <aside class="min-w-0 space-y-4">
            <section v-if="canWork && p.step !== 'LIVE'" class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">{{ p.stepLabel }}</h2>
                <ul v-if="p.missing.length" class="mt-2 list-disc pl-5 text-muted">
                    <li v-for="m in p.missing" :key="m">{{ m }}</li>
                </ul>
                <p v-else class="mt-2 text-muted">Everything is in place.</p>
                <label class="mt-3 grid gap-1"><span class="text-muted">Note</span><input v-model="step.note" maxlength="500" :class="input" /></label>
                <p v-if="step.errors.step" class="mt-2 text-bad">{{ step.errors.step }}</p>
                <button type="button" class="mt-3 w-full rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="step.processing || p.missing.length > 0" @click="completeStep">Mark {{ p.step }} done</button>
            </section>

            <section v-if="engineers.length" class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">Clinical Apps engineer</h2>
                <div class="mt-2 flex gap-2">
                    <select v-model="cae.cae_id" :class="input" aria-label="Engineer"><option :value="null" disabled>Choose</option><option v-for="e in engineers" :key="e.id" :value="e.id">{{ e.name }}</option></select>
                    <button type="button" class="rounded-lg border border-line px-3 py-2" :disabled="cae.processing" @click="cae.post(`/toumai/${p.id}/cae`, { preserveScroll: true })">Assign</button>
                </div>
            </section>

            <section class="rounded-xl border border-line bg-card text-sm">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Instruments</h2>
                <p v-if="!p.instruments.length" class="px-4 py-3 text-muted">None yet.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="i in p.instruments" :key="i.id" class="flex justify-between gap-2 px-4 py-2">
                        <span>{{ i.name }}<span v-if="i.serial" class="text-muted"> · {{ i.serial }}</span></span>
                        <span :class="i.warn ? 'font-medium text-bad' : 'text-muted'">{{ i.status }} · {{ i.used }}/{{ i.maxUses }}</span>
                    </li>
                </ul>
                <form v-if="canWork" class="grid grid-cols-[1fr_5rem] gap-2 border-t border-line p-4" novalidate @submit.prevent="addInstrument">
                    <input v-model="instrument.name" maxlength="120" placeholder="Instrument" aria-label="Instrument" :class="input" />
                    <input v-model="instrument.max_uses" type="number" min="1" aria-label="Uses" title="Uses" :class="input" />
                    <input v-model="instrument.serial" maxlength="50" placeholder="Serial (optional)" aria-label="Serial" :class="input" class="col-span-2" />
                    <p v-if="instrument.errors.name || instrument.errors.max_uses" class="col-span-2 text-bad">{{ instrument.errors.name || instrument.errors.max_uses }}</p>
                    <button type="submit" class="col-span-2 rounded-lg border border-line px-3 py-2" :disabled="instrument.processing">Add instrument</button>
                </form>
            </section>
        </aside>
    </div>
</template>
