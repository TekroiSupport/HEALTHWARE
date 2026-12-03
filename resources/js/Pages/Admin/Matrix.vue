<script setup>
import { Link } from '@inertiajs/vue3';
import AdminFrame from './AdminFrame.vue';

defineProps({ tab: String, tiles: Array, rows: Array });
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Approval matrix">
        <p class="mt-4 text-sm text-muted">Who approves what, as the CRM applies it now. The routing follows the spec; its limits are set under Discount bands and Settings.</p>
        <div class="mt-3 overflow-x-auto rounded-xl border border-line bg-card">
            <table class="w-full text-left text-sm">
                <thead class="text-xs tracking-wide text-muted uppercase"><tr><th class="px-4 py-2">Document</th><th class="px-4 py-2">When</th><th class="px-4 py-2">Approver</th><th class="px-4 py-2">Waiting time</th><th class="px-4 py-2"></th></tr></thead>
                <tbody>
                    <tr v-for="(r, i) in rows" :key="i" class="border-t border-line align-top">
                        <td class="px-4 py-2 font-medium">{{ r.doc }}</td><td class="px-4 py-2">{{ r.rule }}</td><td class="px-4 py-2">{{ r.approver }}</td><td class="px-4 py-2 text-muted">{{ r.sla }}</td>
                        <td class="px-4 py-2"><Link v-if="r.where" :href="r.where" class="text-brand underline">Change</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AdminFrame>
</template>
