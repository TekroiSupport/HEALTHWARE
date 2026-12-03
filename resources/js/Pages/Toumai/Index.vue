<script setup>
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    programmes: { type: Array, required: true },
    steps: { type: Array, required: true },
});
</script>

<template>
    <Head title="Toumai programme" />
    <h1 class="text-2xl font-semibold">Toumai programme · MicroPort</h1>
    <p class="mt-1 text-muted">{{ programmes.length }} site{{ programmes.length === 1 ? '' : 's' }} · {{ programmes.filter((p) => p.step === 'LIVE').length }} live · {{ steps.join(' → ') }}</p>
    <p class="mt-1 text-sm text-muted">A site's programme opens when its robotic deal reaches C5 Close.</p>

    <section class="mt-6 rounded-xl border border-line bg-card">
        <p v-if="!programmes.length" class="p-4 text-muted">No Toumai sites yet.</p>
        <ul v-else class="divide-y divide-line text-sm">
            <li v-for="p in programmes" :key="p.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                <div class="min-w-0">
                    <Link :href="`/toumai/${p.id}`" class="font-medium hover:text-brand">{{ p.ref }} · {{ p.site }}</Link>
                    <p class="text-muted">{{ p.place }} · {{ p.owner ?? '—' }} · engineer {{ p.cae ?? 'not assigned' }}</p>
                </div>
                <div class="ml-auto text-right">
                    <span class="rounded-full px-2 py-0.5" :class="p.step === 'LIVE' ? 'bg-brand text-brand-ink' : 'bg-chip'">{{ p.stepLabel }}</span>
                    <p class="mt-1 text-muted">{{ p.cases }}</p>
                    <p v-if="p.nearEnd" class="text-bad">{{ p.nearEnd }} instrument{{ p.nearEnd === 1 ? '' : 's' }} near end of life</p>
                </div>
            </li>
        </ul>
    </section>
</template>
