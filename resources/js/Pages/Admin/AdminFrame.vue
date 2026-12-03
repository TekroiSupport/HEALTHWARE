<script setup>
/**
 * The Admin page frame (docs/SPEC.md section 23.8; prototype "Admin"): header tiles and tabs.
 */
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({ tab: { type: String, required: true }, tiles: { type: Array, required: true }, title: { type: String, required: true } });
const page = usePage();
const status = computed(() => page.props.flash?.status);
const TABS = [
    ['users', 'Users & territory', '/admin'],
    ['bands', 'Discount bands / MSP', '/admin/bands'],
    ['matrix', 'Approval matrix', '/admin/approvals'],
    ['catalog', 'Product catalog', '/admin/catalog'],
    ['picklists', 'Picklists', '/admin/picklists'],
    ['settings', 'Settings', '/admin/settings'],
    ['messages', 'Messages', '/admin/messages'],
    ['audit', 'Audit log', '/admin/audit'],
];
const n = (v) => (typeof v === 'number' ? v.toLocaleString('en-IN') : v);
</script>

<template>
    <Head :title="`${title} · Admin`" />
    <h1 class="text-2xl font-semibold">Admin</h1>
    <p class="mt-1 text-muted">Every change is written to the audit log.</p>
    <div class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
        <div v-for="t in tiles" :key="t.label" class="rounded-xl border border-line bg-card p-3">
            <p class="text-xs text-muted">{{ t.label }}</p>
            <p class="text-xl font-semibold">{{ n(t.value) }}</p>
            <p class="text-xs" :class="t.bad ? 'text-bad' : 'text-muted'">{{ t.sub }}</p>
        </div>
    </div>
    <nav class="mt-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="Admin">
        <template v-for="[key, label, href] in TABS" :key="key">
            <Link v-if="href" :href="href" class="border-b-2 px-3 py-2 text-sm whitespace-nowrap" :class="key === tab ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted'" :aria-current="key === tab ? 'page' : undefined">{{ label }}</Link>
            <span v-else class="px-3 py-2 text-sm whitespace-nowrap text-muted/60" title="Coming next">{{ label }}</span>
        </template>
    </nav>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <slot />
</template>
