<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';
import { money } from '../../money.js';

const props = defineProps({
    event: { type: Object, required: true },
    report: { type: Object, required: true },
    leads: { type: Array, required: true },
    uploads: { type: Array, required: true },
    sources: { type: Array, required: true },
    defaultSource: { type: String, default: null },
    canManage: { type: Boolean, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const upload = useForm({ file: null, source: props.defaultSource ?? '' });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
function send() {
    upload.post(`/events/${props.event.id}/uploads`, { forceFormData: true, preserveScroll: true, onSuccess: () => upload.reset('file') });
}
const r = computed(() => props.report);
const tiles = computed(() => [
    ['Leads', r.value.leads], ['Assigned', r.value.assigned], ['Qualified', r.value.qualified], ['Opportunities', r.value.opportunities],
    ['Quotations', r.value.quotations], ['Won', r.value.won], ['Lost', r.value.lost],
]);
</script>

<template>
    <Head :title="event.name" />
    <Link href="/events" class="text-sm text-muted underline">‹ Events</Link>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ event.name }}</h1>
            <p class="mt-1 text-muted">{{ event.type }} · {{ event.dates }} · {{ event.city }}<template v-if="event.venue"> · {{ event.venue }}</template></p>
            <p v-if="event.organiser || event.products.length" class="text-sm text-muted">
                <template v-if="event.organiser">{{ event.organiser }}</template><template v-if="event.organiser && event.products.length"> · </template>{{ event.products.join(', ') }}
            </p>
        </div>
        <Link v-if="canManage" :href="`/events/${event.id}/edit`" class="rounded-lg border border-line bg-card px-4 py-2 font-medium">Edit</Link>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <section class="mt-6">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
            <div v-for="[label, n] in tiles" :key="label" class="rounded-xl border border-line bg-card p-3">
                <p class="text-2xl font-semibold">{{ n }}</p>
                <p class="text-sm text-muted">{{ label }}</p>
            </div>
        </div>
        <p class="mt-3 text-sm text-muted">
            Won {{ money(report.wonValue) }} · open pipeline {{ money(report.pipeline) }}
            <template v-if="event.cost !== null"> · cost {{ money(event.cost) }}<template v-if="report.perLead !== null"> · {{ money(report.perLead) }} per lead</template><template v-if="report.perOrder !== null"> · {{ money(report.perOrder) }} per order</template></template>
            <template v-if="report.unrouted"> · <span class="text-warn">{{ report.unrouted }} waiting for Sales Ops to route</span></template>
        </p>
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <section class="rounded-xl border border-line bg-card lg:col-span-2">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Leads from this event</h2>
            <p v-if="leads.length === 0" class="p-4 text-muted">None yet. Add them one by one (choose this event on the lead) or upload the file below.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="l in leads" :key="l.id">
                    <Link :href="`/leads/${l.id}`" class="flex flex-wrap justify-between gap-2 px-4 py-3 hover:bg-bg">
                        <span><span class="font-medium">{{ l.name }}</span> <span class="text-muted">· {{ l.hospital }} · {{ l.city }}</span></span>
                        <span class="text-muted">{{ l.status }}<template v-if="l.owner"> · {{ l.owner }}</template><template v-if="!l.routed"> · <span class="text-warn">not routed</span></template></span>
                    </Link>
                </li>
            </ul>
        </section>

        <aside v-if="canManage" class="space-y-4">
            <section class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">Upload leads</h2>
                <p class="mt-1 text-sm text-muted">Every row is checked first. Known people are returned with the reason; rows whose PIN and city are in no cluster wait for Sales Ops.</p>
                <a href="/events/lead-file" class="mt-2 inline-block text-sm text-brand underline">Download the file layout</a>
                <form class="mt-3 space-y-3" novalidate @submit.prevent="send">
                    <Field id="source" label="Lead source" :error="upload.errors.source" required>
                        <select id="source" v-model="upload.source" :class="input">
                            <option value="" disabled>Choose</option>
                            <option v-for="s in sources" :key="s.code" :value="s.code">{{ s.label }}</option>
                        </select>
                    </Field>
                    <Field id="file" label="CSV file" :error="upload.errors.file" required>
                        <input id="file" type="file" accept=".csv,text/csv" class="w-full text-sm" @input="upload.file = $event.target.files[0]" />
                    </Field>
                    <p v-if="upload.progress" class="text-sm text-muted">Uploading {{ upload.progress.percentage }}%</p>
                    <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="upload.processing || !upload.file">Upload</button>
                </form>
            </section>

            <section v-if="uploads.length" class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Uploads</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="u in uploads" :key="u.id" class="px-4 py-3">
                        <p class="font-medium">{{ u.file }}</p>
                        <p class="text-muted">{{ u.at }} · {{ u.by }}</p>
                        <p>{{ u.saved }} of {{ u.rows }} saved<template v-if="u.unrouted"> · {{ u.unrouted }} not routed</template></p>
                        <a v-if="u.rejected" :href="`/events/${event.id}/uploads/${u.id}/rejected`" class="text-bad underline">{{ u.rejected }} rejected: download with reasons</a>
                    </li>
                </ul>
            </section>
        </aside>
    </div>
</template>
