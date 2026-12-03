<script setup>
/**
 * Units delivered on an order, read from SAP: their end user (dealer orders) and installation.
 */
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { localDate } from '../dates.js';

const props = defineProps({
    panel: { type: Object, required: true },
    dealer: { type: Boolean, default: false },
    defaultLocation: { type: String, default: '' },
});
const open = ref(null); // card whose installation form is open
const install = useForm({ installed_on: localDate(), location: props.defaultLocation, report: null });
const allocate = useForm({ end_user_po_line_id: null });
const choice = ref({});
const linesFor = (u) => props.panel.endUserLines.filter((l) => l.item === u.item);
const input = 'w-full rounded-lg border border-line bg-card px-2 py-1.5';

function give(u) {
    allocate.end_user_po_line_id = choice.value[u.card] ?? linesFor(u)[0]?.id ?? null;
    allocate.post(`${props.panel.base}/serials/${u.card}/allocate`, { preserveScroll: true });
}
function startInstall(u) {
    open.value = u.card;
    install.reset();
    install.clearErrors();
}
function saveInstall(u) {
    install.post(`${props.panel.base}/serials/${u.card}/install`, { forceFormData: true, preserveScroll: true, onSuccess: () => (open.value = null) });
}
</script>

<template>
    <section class="rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Serials and installation</h2>
        <p v-if="!panel.ready" class="p-4 text-sm text-muted">Serials show here once the sales order is in SAP and delivered.</p>
        <p v-else-if="panel.sapError" class="m-4 rounded-lg bg-warn-soft px-3 py-2 text-sm" role="alert">{{ panel.sapError }}</p>
        <p v-else-if="!panel.units.length" class="p-4 text-sm text-muted">Nothing delivered with a serial yet.</p>
        <p v-if="allocate.errors.end_user_po_line_id" class="mx-4 mt-3 text-sm text-bad">{{ allocate.errors.end_user_po_line_id }}</p>
        <ul class="divide-y divide-line text-sm">
            <li v-for="u in panel.units" :key="u.card" class="space-y-2 px-4 py-3">
                <div class="flex flex-wrap justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium break-all">Serial {{ u.serial || '—' }} <span class="font-normal text-muted">· {{ u.name }}</span></p>
                        <p class="text-muted">Delivery {{ u.deliveryNo }} · {{ u.deliveredOn }}</p>
                        <p v-if="u.placeholder" class="text-bad">This serial looks like a placeholder: correct it in SAP.</p>
                    </div>
                    <p class="text-right">
                        <span v-if="u.installation">Installed {{ u.installation.on }} · <a :href="`/installations/${u.installation.id}/report`" class="text-brand underline">{{ u.installation.ref }}</a>
                            <span v-if="!u.installation.posted" class="block text-muted">Not yet posted</span></span>
                        <span v-else-if="u.installed" class="text-muted">Installed (recorded in SAP)</span>
                        <span v-else class="text-muted">Not installed</span>
                    </p>
                </div>
                <div v-if="dealer" class="flex flex-wrap items-center gap-2">
                    <span class="text-muted">End user:</span>
                    <span v-if="u.allocation">{{ u.endUser }} · {{ u.allocation.po.poNumber }}
                        <button v-if="panel.canWork && !u.installation" type="button" class="ml-1 text-muted underline" @click="router.delete(`/serial-allocations/${u.allocation.id}`, { preserveScroll: true })">Remove</button></span>
                    <template v-else-if="panel.canWork && linesFor(u).length">
                        <select v-model="choice[u.card]" :aria-label="`End user for serial ${u.serial}`" class="min-w-0 max-w-full rounded-lg border border-line bg-card px-2 py-1">
                            <option v-for="l in linesFor(u)" :key="l.id" :value="l.id">{{ l.label }}</option>
                        </select>
                        <button type="button" class="rounded-lg border border-line px-3 py-1 disabled:opacity-60" :disabled="allocate.processing" @click="give(u)">Give</button>
                    </template>
                    <span v-else class="text-muted">With the dealer · no end-user PO linked for this item</span>
                </div>
                <button v-if="panel.canInstall && !u.installed && open !== u.card && (!dealer || u.allocation)" type="button" class="font-medium text-brand underline" @click="startInstall(u)">Record installation</button>
                <form v-if="open === u.card" class="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2" novalidate @submit.prevent="saveInstall(u)">
                    <label class="grid gap-1"><span class="text-xs text-muted">Installed on</span>
                        <input v-model="install.installed_on" type="date" :max="localDate()" :class="input" /></label>
                    <label class="grid gap-1"><span class="text-xs text-muted">Installation report (PDF or photo)</span>
                        <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm" @change="install.report = $event.target.files[0] ?? null" /></label>
                    <label class="grid gap-1 sm:col-span-2"><span class="text-xs text-muted">Installed at (department, hospital, address)</span>
                        <input v-model="install.location" maxlength="254" :class="input" /></label>
                    <p v-for="e in [install.errors.installed_on, install.errors.location, install.errors.report].filter(Boolean)" :key="e" class="text-bad sm:col-span-2">{{ e }}</p>
                    <div class="flex gap-2 sm:col-span-2">
                        <button type="submit" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink disabled:opacity-60" :disabled="install.processing">Save installation</button>
                        <button type="button" class="px-3 py-1.5 text-muted underline" @click="open = null">Cancel</button>
                    </div>
                </form>
            </li>
        </ul>
    </section>
</template>
