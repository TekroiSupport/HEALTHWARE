<script setup>
/**
 * My clinical desk (docs/SPEC.md section 23.7; prototype "My clinical desk"): calendar, skills and
 * training, post-installation visits, utilisation and Toumai sites. The installed base is SAP's.
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import AccountPicker from '../../Components/AccountPicker.vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    engineer: Object, self: Boolean, tab: String, kpis: Array, calendar: Array, skills: Array, trainings: Array,
    post: Array, util: Array, toumai: Array, sapError: { type: String, default: null }, options: Object,
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const TABS = [['calendar', 'Calendar'], ['skills', 'Skills & training'], ['post', 'Post-install'], ['util', 'Utilisation'], ['toumai', 'Toumai']];
const go = (tab) => router.get('/clinical', { tab, engineer: props.self ? undefined : props.engineer.id }, { preserveState: true, preserveScroll: true });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const tone = { done: 'bg-brand', missed: 'bg-bad', planned: 'bg-chip border border-brand', demo: 'bg-warn' };

// skills
const skill = useForm({ principal_id: '', level: 'TRAINED', note: '' });
const saveSkill = () => skill.post('/clinical/skills', { preserveScroll: true, onSuccess: () => skill.reset() });
const removeSkill = (s) => router.post('/clinical/skills', { principal_id: s.principalId, level: null }, { preserveScroll: true });

// trainings
const adding = ref(false);
const site = ref(null);
const training = useForm({ account_id: null, principal_id: '', topic: '', trained_on: new Date().toISOString().slice(0, 10), status: 'SCHEDULED', trainees: '', certificates: false, remarks: '' });
function addTraining() {
    training.account_id = site.value?.id ?? null;
    training.transform((d) => ({ ...d, principal_id: d.principal_id || null, trainees: d.trainees || null })).post('/clinical/trainings', { preserveScroll: true, onSuccess: () => { adding.value = false; training.reset(); site.value = null; } });
}
const done = reactive({});
function complete(t) {
    router.put(`/clinical/trainings/${t.id}`, { status: 'COMPLETED', trained_on: new Date().toISOString().slice(0, 10), trainees: done[t.id] || null, certificates: true }, { preserveScroll: true });
}

// utilisation
const util = reactive({});
watch(() => props.util, (rows) => {
    for (const u of rows) util[u.card] = { expected: u.expected ?? '', cases: u.lastMonth ?? '' };
}, { immediate: true });
function saveUtil(u) {
    const r = util[u.card];
    router.post(`/clinical/equipment/${u.card}/usage`, { expected: r.expected || null, ...(r.cases !== '' ? { month: props.options.lastMonth, cases: r.cases } : {}) }, { preserveScroll: true });
}
</script>

<template>
    <Head title="My clinical desk" />
    <h1 class="text-2xl font-semibold">{{ self ? 'My clinical desk' : `${engineer.name} · clinical desk` }}</h1>
    <p class="mt-1 text-muted">{{ engineer.name }}<template v-if="engineer.clusters"> · {{ engineer.clusters }}</template> · demos, training, post-installation, utilisation</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-if="sapError" class="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn" role="status">{{ sapError }}</p>

    <div class="mt-4 grid grid-cols-2 gap-2 lg:grid-cols-4">
        <div v-for="k in kpis" :key="k.label" class="rounded-xl border border-line bg-card p-3">
            <p class="text-xs text-muted">{{ k.label }}</p>
            <p class="text-xl font-semibold">{{ k.value }}</p>
            <p class="text-xs" :class="k.bad ? 'text-bad' : k.warn ? 'text-warn' : 'text-muted'">{{ k.sub }}</p>
        </div>
    </div>
    <nav class="mt-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="Desk">
        <button v-for="[k, l] in TABS" :key="k" type="button" class="border-b-2 px-3 py-2 text-sm whitespace-nowrap" :class="k === tab ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted'" :aria-current="k === tab ? 'page' : undefined" @click="go(k)">{{ l }}</button>
    </nav>

    <section v-if="tab === 'calendar'" class="mt-4">
        <p v-if="!calendar.length" class="text-muted">Nothing from three days ago to ten days ahead.</p>
        <ul class="divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="(v, i) in calendar" :key="i">
                <Link :href="v.href" class="flex items-start gap-3 px-4 py-2 hover:bg-bg">
                    <span class="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full" :class="tone[v.state]" />
                    <span class="min-w-0 flex-1"><span class="font-medium">{{ v.site }}</span><span class="block text-muted">{{ v.what }}<template v-if="v.state === 'missed'"> · missed</template><template v-else-if="v.state === 'done'"> · done</template></span></span>
                    <span class="text-xs whitespace-nowrap text-muted">{{ v.when }}</span>
                </Link>
            </li>
        </ul>
        <Link v-if="self" href="/clinical/visit-plans" class="mt-3 inline-block rounded-lg border border-brand px-3 py-1.5 text-sm font-medium text-brand">Open clinical visit plan</Link>
    </section>

    <section v-if="tab === 'skills'" class="mt-4 grid gap-4 lg:grid-cols-[20rem_minmax(0,1fr)]">
        <div class="rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="font-semibold">Skills by product</h2>
            <p v-if="!skills.length" class="mt-2 text-muted">None recorded.</p>
            <p v-for="s in skills" :key="s.id" class="mt-1 flex justify-between gap-2"><span>{{ s.principal }} · <b>{{ s.levelLabel }}</b><template v-if="s.note"> · {{ s.note }}</template></span><button v-if="self" type="button" class="text-xs text-muted underline" @click="removeSkill(s)">Remove</button></p>
            <form v-if="self" class="mt-3 grid gap-2" @submit.prevent="saveSkill">
                <select v-model="skill.principal_id" :class="input" aria-label="Principal"><option value="" disabled>Principal</option><option v-for="p in options.principals" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                <select v-model="skill.level" :class="input" aria-label="Level"><option v-for="l in options.levels" :key="l.value" :value="l.value">{{ l.label }}</option></select>
                <input v-model="skill.note" :class="input" placeholder="Note, e.g. console" maxlength="120" aria-label="Note" />
                <button type="submit" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink">Save skill</button>
            </form>
        </div>
        <div class="min-w-0 rounded-xl border border-line bg-card p-4 text-sm">
            <div class="flex items-center justify-between gap-2"><h2 class="font-semibold">Training at customer sites</h2><button v-if="self && !adding" type="button" class="text-brand underline" @click="adding = true">+ Training</button></div>
            <p class="text-xs text-muted">A refresher is due {{ options.refresherMonths }} months after a training.</p>
            <form v-if="adding" class="mt-3 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="addTraining">
                <Field id="t-site" label="Site" :error="training.errors.account_id" required class="sm:col-span-2"><AccountPicker id="t-site" v-model="site" /></Field>
                <Field id="t-topic" label="What" :error="training.errors.topic" required><input id="t-topic" v-model="training.topic" :class="input" maxlength="150" /></Field>
                <Field id="t-principal" label="Principal"><select id="t-principal" v-model="training.principal_id" :class="input"><option value="">—</option><option v-for="p in options.principals" :key="p.id" :value="p.id">{{ p.name }}</option></select></Field>
                <Field id="t-date" label="Date" :error="training.errors.trained_on" required><input id="t-date" v-model="training.trained_on" type="date" :class="input" /></Field>
                <Field id="t-status" label="Status"><select id="t-status" v-model="training.status" :class="input"><option value="SCHEDULED">Scheduled</option><option value="COMPLETED">Done</option></select></Field>
                <Field v-if="training.status === 'COMPLETED'" id="t-trainees" label="People trained" :error="training.errors.trainees"><input id="t-trainees" v-model="training.trainees" type="number" min="1" :class="input" /></Field>
                <label v-if="training.status === 'COMPLETED'" class="flex items-center gap-2"><input v-model="training.certificates" type="checkbox" /> Certificates issued</label>
                <div class="flex gap-2 sm:col-span-2"><button type="submit" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink">Save</button><button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="adding = false">Cancel</button></div>
            </form>
            <p v-if="!trainings.length" class="mt-2 text-muted">No training recorded.</p>
            <ul class="mt-2 divide-y divide-line">
                <li v-for="t in trainings" :key="t.id" class="py-2">
                    <p class="flex flex-wrap justify-between gap-2"><span class="font-medium">{{ t.site }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs" :class="['Refresher due', 'Overdue'].includes(t.statusLabel) ? 'bg-warn-soft text-warn' : t.statusLabel === 'Completed' ? 'bg-chip text-brand' : 'bg-chip'">{{ t.statusLabel }}</span></p>
                    <p class="text-muted">{{ t.topic }}<template v-if="t.principal"> · {{ t.principal }}</template> · {{ t.date }}<template v-if="t.trainees"> · {{ t.trainees }} {{ t.trainees === 1 ? 'person' : 'people' }} trained</template> · {{ t.certificates ? 'certificates issued' : 'no certificate' }}</p>
                    <div v-if="self && t.status === 'SCHEDULED'" class="mt-1 flex flex-wrap items-center gap-2">
                        <input v-model="done[t.id]" type="number" min="1" class="w-28 rounded-lg border border-line bg-card px-2 py-1" placeholder="People" :aria-label="`People trained at ${t.site}`" />
                        <button type="button" class="rounded-lg border border-brand px-2 py-1 text-brand" @click="complete(t)">Mark done</button>
                    </div>
                </li>
            </ul>
            <p v-if="errors.trainees || errors.trained_on" class="text-bad">{{ errors.trainees ?? errors.trained_on }}</p>
        </div>
    </section>

    <section v-if="tab === 'post'" class="mt-4">
        <p class="text-sm text-muted">Capital equipment delivered to customers in {{ self ? 'your' : 'their' }} clusters (from SAP). Visits are owed {{ options.postDays }} days after installation; a completed "Post-installation visit" at the site counts.</p>
        <p v-if="!post.length && !sapError" class="mt-3 text-muted">No post-installation visit owed.</p>
        <ul class="mt-3 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="p in post" :key="p.card" class="flex flex-wrap items-start justify-between gap-2 px-4 py-2">
                <div class="min-w-0"><p class="font-medium">{{ p.site }}</p><p class="text-muted">{{ p.item }}<template v-if="p.serial"> · {{ p.serial }}</template> · {{ p.dateFrom }} {{ p.date }} · {{ p.done }} of {{ p.owed }} visits</p></div>
                <span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="p.overdue ? 'bg-bad text-white' : 'bg-chip'">{{ p.overdue ? `Overdue ${p.daysLate} d · ` : 'Due ' }}{{ p.next }}</span>
            </li>
        </ul>
    </section>

    <section v-if="tab === 'util'" class="mt-4">
        <p class="text-sm text-muted">Cases a month against what the site expected · flagged under 60% · {{ options.lastMonthLabel }}.</p>
        <ul class="mt-3 divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="u in util" :key="u.card" class="px-4 py-2">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0"><p class="font-medium">{{ u.site }}</p><p class="text-muted">{{ u.item }}<template v-if="u.serial"> · {{ u.serial }}</template></p></div>
                    <span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="u.low ? 'bg-bad text-white' : u.percent === null ? 'bg-chip text-muted' : 'bg-chip'">{{ u.percent === null ? 'not measured' : `${u.percent}% · ${u.lastMonth} / ${u.expected} cases` }}</span>
                </div>
                <div v-if="self" class="mt-1 flex flex-wrap items-center gap-2">
                    <label class="flex items-center gap-1">Expected <input v-model="util[u.card].expected" type="number" min="1" class="w-20 rounded-lg border border-line bg-card px-2 py-1" :aria-label="`Expected cases a month at ${u.site}`" /> / month</label>
                    <label class="flex items-center gap-1">{{ options.lastMonthLabel }} <input v-model="util[u.card].cases" type="number" min="0" class="w-20 rounded-lg border border-line bg-card px-2 py-1" :aria-label="`Cases in ${options.lastMonthLabel} at ${u.site}`" /> cases</label>
                    <button type="button" class="rounded-lg border border-line px-2 py-1" @click="saveUtil(u)">Save</button>
                </div>
            </li>
            <li v-if="!util.length && !sapError" class="px-4 py-3 text-muted">No installed equipment in these clusters.</li>
        </ul>
    </section>

    <section v-if="tab === 'toumai'" class="mt-4">
        <p v-if="!toumai.length" class="text-muted">No Toumai site assigned.</p>
        <ul class="divide-y divide-line rounded-xl border border-line bg-card text-sm">
            <li v-for="t in toumai" :key="t.id"><Link :href="`/toumai/${t.id}`" class="flex justify-between gap-2 px-4 py-2 hover:bg-bg"><span class="font-medium">{{ t.site }}</span><span class="text-muted">{{ t.step }}</span></Link></li>
        </ul>
    </section>
</template>
