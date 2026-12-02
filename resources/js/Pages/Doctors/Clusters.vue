<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({
    clusters: { type: Array, required: true },
    total: { type: Number, required: true },
});

const search = ref('');
function find() {
    if (search.value.trim()) {
        router.get('/doctors', { q: search.value.trim() });
    }
}
</script>

<template>
    <Head title="Doctors" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Doctors</h1>
            <p class="mt-1 text-muted">{{ total.toLocaleString('en-IN') }} doctors · consent per channel · pick a cluster</p>
        </div>
        <form class="flex gap-2" role="search" @submit.prevent="find">
            <label for="search" class="sr-only">Find a doctor by name or mobile</label>
            <input id="search" v-model="search" type="search" placeholder="Find by name or mobile" class="rounded-lg border border-line bg-card px-3 py-2" />
            <button type="submit" class="rounded-lg border border-line bg-card px-3 py-2">Find</button>
        </form>
    </div>

    <ul class="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <li v-for="c in clusters" :key="c.id">
            <Link :href="`/doctors?cluster=${c.id}`" class="block rounded-xl border border-line bg-card p-4 hover:border-brand">
                <div class="flex items-center justify-between">
                    <span class="font-semibold">{{ c.name }}</span>
                    <span class="text-muted" aria-hidden="true">›</span>
                </div>
                <p class="text-sm text-muted">{{ c.region }} · {{ c.execs.length ? `Exec ${c.execs.join(', ')}` : 'no Sales Exec assigned' }}</p>
                <p class="mt-3 text-2xl font-semibold">{{ c.doctors.toLocaleString('en-IN') }} <span class="text-base font-normal text-muted">{{ c.doctors === 1 ? 'doctor' : 'doctors' }}</span></p>
                <p class="text-sm text-muted">{{ c.kols }} KOL · {{ c.whatsappPercent }}% WhatsApp consent</p>
            </Link>
        </li>
    </ul>
</template>
