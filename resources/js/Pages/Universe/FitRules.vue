<script setup>
/**
 * Fit rules per principal (docs/SPEC.md section 23.2): set by Admin, in versions. Saving makes a
 * new version and every hospital is scored again.
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    principals: { type: Array, required: true },
    kinds: { type: Array, required: true },
    options: { type: Object, required: true },
    canEdit: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const KIND_LABELS = {
    DEPARTMENT: 'Has a department in…', PROCEDURES: 'Procedures a month, at least…', OTS: 'Operating theatres, at least…',
    BEDS: 'Beds, at least…', KOL: 'A KOL among its doctors', NO_INSTALL: 'Nothing of this installed', NO_COMPETITOR: 'No competitor’s… installed',
};
const label = (list, code) => props.options[list].find((o) => o.code === code)?.label ?? code;
function describe(f) {
    const p = f.params ?? {};
    return {
        DEPARTMENT: (p.specialties ?? []).map((c) => label('specialties', c)).join(', '),
        PROCEDURES: `${(p.procedures ?? []).map((c) => label('procedures', c)).join(' + ')} ≥ ${p.min} a month`,
        OTS: `≥ ${p.min}`, BEDS: `≥ ${p.min}`, KOL: '',
        NO_INSTALL: label('equipment', p.category), NO_COMPETITOR: label('equipment', p.category),
    }[f.kind];
}

const editing = ref(null);
const draft = ref(null);
function edit(p) {
    editing.value = p.id;
    draft.value = p.current
        ? { factors: JSON.parse(JSON.stringify(p.current.factors)), prospect_at: p.current.prospectAt, watch_at: p.current.watchAt }
        : { factors: [{ kind: 'DEPARTMENT', label: '', weight: 30, params: { specialties: [] } }], prospect_at: 60, watch_at: 40 };
}
const total = computed(() => (draft.value?.factors ?? []).reduce((s, f) => s + (Number(f.weight) || 0), 0));
function addFactor() {
    draft.value.factors.push({ kind: 'OTS', label: '', weight: 10, params: { min: 3 } });
}
function setKind(f, kind) {
    f.kind = kind;
    f.params = { DEPARTMENT: { specialties: [] }, PROCEDURES: { procedures: [], min: 20 }, OTS: { min: 3 }, BEDS: { min: 100 }, KOL: {}, NO_INSTALL: { category: '' }, NO_COMPETITOR: { category: '' } }[kind];
}
function toggleIn(arr, code) {
    const i = arr.indexOf(code);
    i === -1 ? arr.push(code) : arr.splice(i, 1);
}
function save(p) {
    const factors = draft.value.factors.map((f) => ({ ...f, weight: Number(f.weight), params: { ...f.params, ...(f.params.min !== undefined ? { min: Number(f.params.min) } : {}) } }));
    router.post(`/universe/fit-rules/${p.id}`, { factors, prospect_at: Number(draft.value.prospect_at), watch_at: Number(draft.value.watch_at) }, {
        preserveScroll: true,
        onSuccess: () => (editing.value = null),
    });
}
function suggested(p) {
    router.post(`/universe/fit-rules/${p.id}`, { suggested: true }, { preserveScroll: true });
}
const input = 'rounded-lg border border-line bg-card px-2 py-1.5';
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
</script>

<template>
    <Head title="Fit rules" />
    <Link href="/universe" class="text-sm text-muted underline">‹ Universe</Link>
    <h1 class="mt-2 text-2xl font-semibold">Fit rules</h1>
    <p class="mt-1 text-muted">How well a hospital fits each principal: the sum of the weights of the factors it meets, at most 100. {{ canEdit ? 'Saving makes a new version and every hospital is scored again.' : 'Admin sets them.' }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <section v-for="p in principals" :key="p.id" class="mt-4 rounded-xl border border-line bg-card p-4 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold">{{ p.name }}<span v-if="p.current" class="font-normal text-muted"> · v{{ p.current.version }} from {{ p.current.from }}</span></h2>
            <div v-if="canEdit && editing !== p.id" class="flex gap-2">
                <button v-if="!p.current && p.hasSuggestion" type="button" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" @click="suggested(p)">Start from the suggested rule</button>
                <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="edit(p)">{{ p.current ? 'Change' : 'Write a rule' }}</button>
            </div>
        </div>

        <template v-if="editing !== p.id">
            <p v-if="!p.current" class="mt-2 text-muted">No rule yet: its hospitals have no score.</p>
            <ul v-else class="mt-2 space-y-1">
                <li v-for="(f, i) in p.current.factors" :key="i" class="flex justify-between gap-3">
                    <span>{{ f.label }} <span class="text-muted">· {{ describe(f) }}</span></span><b>{{ f.weight }}</b>
                </li>
                <li class="text-muted">Prospect ≥ {{ p.current.prospectAt }} · Watch list {{ p.current.watchAt }}–{{ p.current.prospectAt - 1 }}</li>
            </ul>
            <p v-if="p.history.length" class="mt-2 text-xs text-muted">Earlier: {{ p.history.map((h) => `v${h.version} from ${h.from}${h.by ? ' by ' + h.by : ''}`).join(' · ') }}</p>
        </template>

        <form v-else class="mt-3 space-y-3" @submit.prevent="save(p)">
            <div v-for="(f, i) in draft.factors" :key="i" class="space-y-2 rounded-lg border border-line bg-bg p-3">
                <div class="flex flex-wrap items-center gap-2">
                    <select :value="f.kind" :class="input" :aria-label="`Factor ${i + 1}: what it checks`" @change="setKind(f, $event.target.value)">
                        <option v-for="k in kinds" :key="k" :value="k">{{ KIND_LABELS[k] }}</option>
                    </select>
                    <input v-model="f.label" :class="input" class="min-w-0 flex-1" maxlength="80" placeholder="Label shown as the reason" :aria-label="`Factor ${i + 1}: label`" />
                    <input v-model="f.weight" type="number" min="1" max="100" :class="input" class="w-20" :aria-label="`Factor ${i + 1}: weight`" />
                    <button type="button" class="text-muted underline" @click="draft.factors.splice(i, 1)">Remove</button>
                </div>
                <div v-if="f.kind === 'DEPARTMENT'" class="flex flex-wrap gap-1.5">
                    <button v-for="o in options.specialties" :key="o.code" type="button" class="rounded-full border px-2.5 py-0.5 text-xs" :class="chip(f.params.specialties.includes(o.code))" @click="toggleIn(f.params.specialties, o.code)">{{ o.label }}</button>
                </div>
                <div v-if="f.kind === 'PROCEDURES'" class="flex flex-wrap items-center gap-1.5">
                    <button v-for="o in options.procedures" :key="o.code" type="button" class="rounded-full border px-2.5 py-0.5 text-xs" :class="chip(f.params.procedures.includes(o.code))" @click="toggleIn(f.params.procedures, o.code)">{{ o.label }}</button>
                    <label class="ml-2 flex items-center gap-1">together ≥ <input v-model="f.params.min" type="number" min="1" :class="input" class="w-20" /> a month</label>
                </div>
                <label v-if="['OTS', 'BEDS'].includes(f.kind)" class="flex items-center gap-2">At least <input v-model="f.params.min" type="number" min="1" :class="input" class="w-24" /></label>
                <select v-if="['NO_INSTALL', 'NO_COMPETITOR'].includes(f.kind)" v-model="f.params.category" :class="input" aria-label="Equipment">
                    <option value="" disabled>Choose the equipment</option>
                    <option v-for="o in options.equipment" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </div>
            <button type="button" class="text-brand underline" @click="addFactor">+ Add a factor</button>
            <div class="flex flex-wrap items-center gap-4">
                <span :class="total > 100 ? 'text-bad' : 'text-muted'">Weights add up to {{ total }} of 100</span>
                <label class="flex items-center gap-2">Prospect from <input v-model="draft.prospect_at" type="number" min="1" max="100" :class="input" class="w-20" /></label>
                <label class="flex items-center gap-2">Watch list from <input v-model="draft.watch_at" type="number" min="1" max="100" :class="input" class="w-20" /></label>
            </div>
            <ul v-if="errors.factors" class="list-disc pl-5 text-bad"><li v-for="(e, n) in [].concat(errors.factors)" :key="n">{{ e }}</li></ul>
            <div class="flex gap-2">
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Save as a new version</button>
                <button type="button" class="rounded-lg border border-line px-4 py-2" @click="editing = null">Cancel</button>
            </div>
        </form>
    </section>
</template>
