<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ConsentBadges from '../../Components/ConsentBadges.vue';

const props = defineProps({
    doctors: { type: Object, required: true },
    filter: { type: String, required: true },
    q: { type: String, default: '' },
    cluster: { type: Object, default: null },
    canPickCluster: { type: Boolean, required: true },
});

const search = ref(props.q);
const filters = [
    ['all', 'All'],
    ['kol', 'KOL'],
    ['whatsapp', 'WhatsApp consent'],
];

let timer;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => go({ q: value || undefined, page: undefined }), 300);
});

function go(params) {
    router.get(
        '/doctors',
        { cluster: props.cluster?.id, filter: props.filter === 'all' ? undefined : props.filter, q: props.q || undefined, ...params },
        { preserveState: true, replace: true },
    );
}

const range = computed(() => {
    const d = props.doctors;
    return d.total === 0 ? '0' : `${d.from}–${d.to} of ${d.total.toLocaleString('en-IN')}`;
});
</script>

<template>
    <Head title="Doctors" />
    <Link v-if="canPickCluster" href="/doctors" class="text-sm text-muted underline">‹ All clusters</Link>
    <h1 class="mt-1 text-2xl font-semibold">Doctors<template v-if="cluster"> · {{ cluster.name }}</template></h1>
    <p class="mt-1 text-muted">{{ cluster ? 'By primary hospital' : 'My territory' }} · {{ doctors.total.toLocaleString('en-IN') }} doctors · consent per channel · add doctors from an account's Doctors tab</p>

    <div class="mt-4 flex flex-wrap items-center gap-3">
        <nav class="flex gap-1 rounded-lg bg-chip p-1 text-sm" aria-label="Filter">
            <button
                v-for="[key, label] in filters"
                :key="key"
                type="button"
                class="rounded-md px-3 py-1.5"
                :class="filter === key ? 'bg-card font-semibold shadow-sm' : ''"
                :aria-pressed="filter === key"
                @click="go({ filter: key === 'all' ? undefined : key, page: undefined })"
            >
                {{ label }}
            </button>
        </nav>
        <label for="search" class="sr-only">Search doctors</label>
        <input id="search" v-model="search" type="search" placeholder="Search name or mobile" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2 sm:max-w-xs" />
        <span class="ml-auto text-sm text-muted">{{ range }}</span>
    </div>

    <div v-if="doctors.data.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">No doctors match.</div>

    <div v-else class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-line text-xs tracking-wide text-muted uppercase">
                <tr>
                    <th class="px-4 py-3 font-medium">Doctor</th>
                    <th class="px-4 py-3 font-medium">Specialty</th>
                    <th class="px-4 py-3 font-medium">Primary hospital · City</th>
                    <th class="px-4 py-3 font-medium">KOL</th>
                    <th class="px-4 py-3 font-medium">Consent</th>
                    <th class="px-4 py-3 font-medium">Last contact</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="d in doctors.data" :key="d.id" class="border-b border-line last:border-0 hover:bg-bg">
                    <td class="px-4 py-3">
                        <Link :href="`/doctors/${d.id}`" class="font-medium hover:text-brand">{{ d.name }}</Link>
                    </td>
                    <td class="px-4 py-3">
                        {{ d.specialty }}<span v-if="d.focus" class="text-muted"> · {{ d.focus }}</span>
                    </td>
                    <td class="px-4 py-3">
                        {{ d.hospital ?? '—' }}<span class="text-muted"> · {{ d.city }}</span>
                        <span v-if="d.otherHospitals" class="text-muted"> +{{ d.otherHospitals }}</span>
                    </td>
                    <td class="px-4 py-3 whitespace-nowrap">{{ d.kol ?? '' }}</td>
                    <td class="px-4 py-3"><ConsentBadges :whatsapp="d.whatsapp" :email="d.email" /></td>
                    <td class="px-4 py-3 whitespace-nowrap text-muted">{{ d.lastContact ?? '—' }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <nav v-if="doctors.last_page > 1" class="mt-4 flex justify-end gap-2" aria-label="Pages">
        <Link v-if="doctors.prev_page_url" :href="doctors.prev_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5" preserve-scroll>‹ Previous</Link>
        <Link v-if="doctors.next_page_url" :href="doctors.next_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5" preserve-scroll>Next ›</Link>
    </nav>
</template>
