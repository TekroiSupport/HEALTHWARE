<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    request: { type: Object, required: true },
    moves: { type: Array, required: true },
    engineers: { type: Array, default: () => [] },
    isDealer: { type: Boolean, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const form = useForm({ to: props.moves[0]?.value ?? '', note: '', engineer_id: null });
const submit = () => form.post(`/service-requests/${props.request.id}/move`, { preserveScroll: true, onSuccess: () => form.reset('note') });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
</script>

<template>
    <Head :title="request.ref" />
    <Link href="/service-requests" class="text-sm text-muted underline">‹ Service requests</Link>
    <h1 class="mt-2 text-2xl font-semibold">Service request {{ request.ref }}</h1>
    <p class="mt-1 text-muted">{{ request.hospital }}<span v-if="!isDealer"> · {{ request.dealer }}</span></p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid max-w-5xl gap-6 lg:grid-cols-[1fr_22rem]">
        <div class="min-w-0 space-y-6">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div><dt class="text-muted">Status</dt><dd class="font-medium">{{ request.statusLabel }}<span v-if="request.overdue" class="text-bad"> · response overdue</span></dd></div>
                    <div><dt class="text-muted">Assigned to</dt><dd>{{ request.engineer ?? 'Not assigned' }}</dd></div>
                    <div><dt class="text-muted">Unit</dt><dd>{{ request.item }}<span v-if="request.serial"> · serial {{ request.serial }}</span></dd></div>
                    <div><dt class="text-muted">Raised · respond by</dt><dd>{{ request.at }} · {{ request.respondBy }}</dd></div>
                    <div class="sm:col-span-2"><dt class="text-muted">Issue</dt><dd class="whitespace-pre-line">{{ request.issue }}</dd></div>
                </dl>
            </section>
            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">History</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="(h, i) in request.history" :key="i" class="px-4 py-2">
                        <span class="font-medium">{{ h.status }}</span><span v-if="h.engineer"> · assigned to {{ h.engineer }}</span>
                        <span class="text-muted"> · {{ h.by }} · {{ h.at }}</span>
                        <p v-if="h.note" class="whitespace-pre-line text-muted">{{ h.note }}</p>
                    </li>
                </ul>
            </section>
        </div>
        <aside v-if="moves.length" class="min-w-0">
            <form class="space-y-3 rounded-xl border border-line bg-card p-4" novalidate @submit.prevent="submit">
                <h2 class="font-semibold">{{ isDealer ? 'Is it fixed?' : 'Update' }}</h2>
                <Field id="to" label="Move to" :error="form.errors.to">
                    <select id="to" v-model="form.to" :class="input"><option v-for="m in moves" :key="m.value" :value="m.value">{{ isDealer && m.value === 'OPEN' ? 'Reopen: still not working' : m.label }}</option></select>
                </Field>
                <Field v-if="!isDealer" id="engineer_id" label="Assign to" :error="form.errors.engineer_id">
                    <select id="engineer_id" v-model="form.engineer_id" :class="input"><option :value="null">Keep as is</option><option v-for="e in engineers" :key="e.id" :value="e.id">{{ e.label }}</option></select>
                </Field>
                <Field id="note" label="Note" :error="form.errors.note" :hint="form.to === 'RESOLVED' ? 'What was done' : null">
                    <textarea id="note" v-model="form.note" rows="3" maxlength="2000" :class="input" />
                </Field>
                <button type="submit" class="w-full rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Save</button>
            </form>
        </aside>
    </div>
</template>
