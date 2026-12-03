<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

/**
 * Sales Ops' queue of leads in no cluster, or the transfers from other regions waiting
 * for this Regional Manager (docs/SPEC.md section 7.2).
 */
const props = defineProps({
    queue: { type: String, required: true },
    rows: { type: Array, required: true },
    clusters: { type: Array, default: () => [] },
    assignees: { type: Array, default: () => [] },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const select = 'w-full rounded-lg border border-line bg-card px-2 py-1.5 text-sm';

const routeForm = useForm({ cluster_id: '' });
const chosenCluster = reactive({});
function route(id) {
    routeForm.cluster_id = chosenCluster[id] ?? '';
    routeForm.post(`/leads/${id}/route`, { preserveScroll: true });
}

const decide = useForm({ action: 'approve', owner_id: '', remarks: '' });
const chosenExec = reactive({});
const refusing = reactive({});
const why = reactive({});
function take(t) {
    decide.action = 'approve';
    decide.owner_id = chosenExec[t.id] ?? '';
    decide.remarks = '';
    decide.post(`/lead-transfers/${t.id}`, { preserveScroll: true });
}
function refuse(t) {
    decide.action = 'reject';
    decide.owner_id = '';
    decide.remarks = why[t.id] ?? '';
    decide.post(`/lead-transfers/${t.id}`, { preserveScroll: true });
}
</script>

<template>
    <Head :title="queue === 'unrouted' ? 'Leads not routed' : 'Leads from other regions'" />
    <Link href="/leads" class="text-sm text-muted underline">‹ Leads</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ queue === 'unrouted' ? 'Leads not routed' : 'Leads from other regions' }}</h1>
    <p class="mt-1 text-muted">
        {{ queue === 'unrouted' ? 'Their PIN and city are in no cluster. Choose the cluster; its Regional Manager then assigns them.' : 'Another Regional Manager asks you to take these. Take one by giving it to a Sales Exec, or refuse with a reason.' }}
    </p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-for="(e, k) in errors" :key="k" class="mt-2 text-sm text-bad" role="alert">{{ e }}</p>

    <p v-if="rows.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">Nothing waiting.</p>

    <ul v-else-if="queue === 'unrouted'" class="mt-6 divide-y divide-line rounded-xl border border-line bg-card">
        <li v-for="l in rows" :key="l.id" class="grid gap-3 p-4 sm:grid-cols-[1fr_16rem_auto] sm:items-center">
            <div>
                <Link :href="`/leads/${l.id}`" class="font-medium hover:text-brand">{{ l.name }}</Link>
                <p class="text-sm text-muted">{{ l.hospital }} · {{ l.city }}<template v-if="l.pin"> · PIN {{ l.pin }}</template><template v-if="l.event"> · {{ l.event }}</template> · {{ l.age }}</p>
            </div>
            <label :for="`c-${l.id}`" class="sr-only">Cluster for {{ l.name }}</label>
            <select :id="`c-${l.id}`" v-model="chosenCluster[l.id]" :class="select">
                <option :value="undefined" disabled>Choose the cluster</option>
                <option v-for="c in clusters" :key="c.id" :value="c.id">{{ c.label }}</option>
            </select>
            <button type="button" class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink disabled:opacity-60" :disabled="!chosenCluster[l.id] || routeForm.processing" @click="route(l.id)">Route</button>
        </li>
    </ul>

    <ul v-else class="mt-6 divide-y divide-line rounded-xl border border-line bg-card">
        <li v-for="t in rows" :key="t.id" class="space-y-3 p-4">
            <div>
                <p class="font-medium">{{ t.name }} <span class="font-normal text-muted">· {{ t.hospital }} · {{ t.city }}</span></p>
                <p class="text-sm text-muted">From {{ t.from ?? 'no region' }} to {{ t.to }} · asked by {{ t.by }} {{ t.age }}<template v-if="t.owner"> · now with {{ t.owner }}</template></p>
                <p class="text-sm">{{ t.reason }}</p>
            </div>
            <div class="grid gap-2 sm:grid-cols-[16rem_auto_1fr_auto] sm:items-center">
                <label :for="`e-${t.id}`" class="sr-only">Sales Exec for {{ t.name }}</label>
                <select :id="`e-${t.id}`" v-model="chosenExec[t.id]" :class="select">
                    <option :value="undefined" disabled>Give it to</option>
                    <option v-for="a in assignees" :key="a.id" :value="a.id">{{ a.name }}</option>
                </select>
                <button type="button" class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink disabled:opacity-60" :disabled="!chosenExec[t.id] || decide.processing" @click="take(t)">Take</button>
                <template v-if="refusing[t.id]">
                    <label :for="`w-${t.id}`" class="sr-only">Why not</label>
                    <input :id="`w-${t.id}`" v-model="why[t.id]" class="w-full rounded-lg border border-line bg-card px-2 py-1.5 text-sm" placeholder="Why not" maxlength="250" />
                    <button type="button" class="rounded-lg bg-bad px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-60" :disabled="!why[t.id] || decide.processing" @click="refuse(t)">Refuse</button>
                </template>
                <button v-else type="button" class="w-fit text-sm text-muted underline" @click="refusing[t.id] = true">Refuse…</button>
            </div>
        </li>
    </ul>
</template>
