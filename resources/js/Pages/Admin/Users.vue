<script setup>
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminFrame from './AdminFrame.vue';
import UserForm from './UserForm.vue';

const props = defineProps({
    tab: String, tiles: Array, users: Array, pages: Object, filters: Object, options: Object,
    created: { type: Object, default: null },
});
const q = ref(props.filters.q);
const adding = ref(false);
const editing = ref(null);
function go(params) {
    router.get('/admin', { ...props.filters, q: q.value || undefined, ...params }, { preserveState: true, preserveScroll: true });
}
function reset(u) {
    if (confirm(`Give ${u.name} a new temporary password? They are signed out everywhere.`)) router.post(`/admin/users/${u.id}/password`, {}, { preserveScroll: true });
}
async function copy(text) {
    try { await navigator.clipboard.writeText(text); } catch { /* shown on screen to copy by hand */ }
}
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Users & territory">
        <div v-if="created" class="mt-4 rounded-xl border border-brand bg-card p-4 text-sm" role="alert">
            <p class="font-semibold">Temporary password for {{ created.name }} ({{ created.email }})</p>
            <p class="mt-1 font-mono text-base">{{ created.password }} <button type="button" class="ml-2 text-sm text-brand underline" @click="copy(created.password)">Copy</button></p>
            <p class="mt-1 text-muted">Shown this once. Give it to them in person or by phone; they also need the code sent to their mobile to sign in.</p>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-2 text-sm">
            <form class="flex min-w-0 flex-1 gap-2" @submit.prevent="go({ page: undefined })"><input v-model="q" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-1.5" placeholder="Name or email" aria-label="Search users" /></form>
            <select class="rounded-lg border border-line bg-card px-2 py-1.5" :value="filters.role ?? ''" aria-label="Role" @change="go({ role: $event.target.value || undefined, page: undefined })">
                <option value="">All roles</option><option v-for="r in options.roles" :key="r.value" :value="r.value">{{ r.label }}</option>
            </select>
            <select class="rounded-lg border border-line bg-card px-2 py-1.5" :value="filters.show" aria-label="Status" @change="go({ show: $event.target.value, page: undefined })">
                <option value="active">Active</option><option value="off">Switched off</option><option value="all">All</option>
            </select>
            <button type="button" class="rounded-lg bg-brand px-4 py-1.5 font-semibold text-brand-ink" @click="adding = !adding">+ New user</button>
        </div>
        <div v-if="adding" class="mt-3 rounded-xl border border-line bg-card p-4"><UserForm :options="options" @done="adding = false" /></div>

        <p class="mt-3 text-sm text-muted">{{ pages.total }} {{ pages.total === 1 ? 'user' : 'users' }}</p>
        <ul class="mt-2 divide-y divide-line rounded-xl border border-line bg-card">
            <li v-for="u in users" :key="u.id" class="px-4 py-3 text-sm">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p><span class="font-medium">{{ u.name }}</span> <span class="text-muted">· {{ u.roleLabel }}</span><span v-if="!u.active" class="ml-2 rounded-full bg-chip px-2 py-0.5 text-xs">Switched off</span><span v-if="u.self" class="ml-2 text-xs text-muted">(you)</span></p>
                        <p class="text-muted">{{ u.email }} · {{ u.mobile ?? 'no mobile' }}<template v-if="u.manager"> · reports to {{ u.manager }}</template></p>
                        <p v-if="u.territory" class="text-muted">Covers {{ u.territory }}</p>
                        <p class="text-xs text-muted">Last sign-in {{ u.lastLogin ?? 'never' }}<template v-if="u.slp"> · SAP sales employee {{ u.slp }}</template><template v-if="u.dealer"> · SAP {{ u.dealer }}</template></p>
                    </div>
                    <div class="flex gap-2">
                        <button type="button" class="rounded-lg border border-line px-3 py-1" @click="editing = editing === u.id ? null : u.id">Edit</button>
                        <button v-if="!u.self" type="button" class="rounded-lg border border-line px-3 py-1" @click="reset(u)">New password</button>
                    </div>
                </div>
                <div v-if="editing === u.id" class="mt-3 rounded-lg border border-line bg-bg p-3"><UserForm :user="u" :options="options" @done="editing = null" /></div>
            </li>
        </ul>
        <div v-if="pages.last > 1" class="mt-3 flex items-center gap-3 text-sm">
            <Link v-if="pages.prev" :href="pages.prev" class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Previous</Link>
            <span class="text-muted">Page {{ pages.current }} of {{ pages.last }}</span>
            <Link v-if="pages.next" :href="pages.next" class="rounded-lg border border-line bg-card px-3 py-1.5">Next ›</Link>
        </div>
    </AdminFrame>
</template>
