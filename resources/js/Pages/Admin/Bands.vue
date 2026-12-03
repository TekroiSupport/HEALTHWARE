<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import AdminFrame from './AdminFrame.vue';

const props = defineProps({ tab: String, tiles: Array, principals: Array, approvers: Array, mspLimit: Number });
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const draft = reactive({});
watch(() => props.principals, (ps) => {
    for (const p of ps) draft[p.id] = p.bands.map((b) => ({ upTo: b.upTo ?? '', approver: b.approver }));
}, { immediate: true });
function save(p) {
    router.put(`/admin/bands/${p.id}`, { bands: draft[p.id].map((b) => ({ upTo: b.upTo === '' ? null : b.upTo, approver: b.approver })) }, { preserveScroll: true });
}
</script>

<template>
    <AdminFrame :tab="tab" :tiles="tiles" title="Discount bands / MSP">
        <p class="mt-4 text-sm text-muted">Each principal's discount policy [D6]: a line's discount falls in a band, and the highest band across the quotation decides who approves. Leave the last band's limit empty for "above". A principal without bands cannot send discounted quotations.</p>
        <p v-if="errors.bands" class="mt-2 rounded-lg bg-bad/10 px-3 py-2 text-sm text-bad" role="alert">{{ errors.bands }}</p>
        <div class="mt-4 grid gap-3 lg:grid-cols-2">
            <section v-for="p in principals" :key="p.id" class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">{{ p.name }}</h2>
                <p class="text-muted">Now: {{ p.rule }}</p>
                <div v-for="(b, i) in draft[p.id]" :key="i" class="mt-2 flex flex-wrap items-center gap-2">
                    <label class="flex items-center gap-1">{{ i === draft[p.id].length - 1 && b.upTo === '' ? 'Above' : 'Up to' }}
                        <input v-model="b.upTo" type="number" min="0" max="100" step="0.01" class="w-20 rounded-lg border border-line bg-card px-2 py-1" :aria-label="`${p.name} band ${i + 1} limit`" />%</label>
                    <select v-model="b.approver" class="rounded-lg border border-line bg-card px-2 py-1" :aria-label="`${p.name} band ${i + 1} approver`">
                        <option v-for="a in approvers" :key="a.label" :value="a.value">{{ a.label }}</option>
                    </select>
                    <button type="button" class="text-xs text-muted underline" @click="draft[p.id].splice(i, 1)">Remove</button>
                </div>
                <div class="mt-2 flex gap-2">
                    <button type="button" class="text-brand underline" @click="draft[p.id].push({ upTo: '', approver: 'RM' })">+ Band</button>
                    <button type="button" class="ml-auto rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" @click="save(p)">Save</button>
                </div>
            </section>
        </div>
        <section class="mt-4 rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="font-semibold">MSP</h2>
            <p class="mt-1">Any line below MSP needs the RM, who sees MSP. A line more than <b>{{ mspLimit }}%</b> below MSP also needs the NSM [D4]: <Link href="/admin/settings" class="text-brand underline">change it in Settings</Link>.</p>
            <p class="mt-1 text-muted">MSP itself is SAP's: the principal's MSP price lists [D23]. The Product catalog shows items with no MSP yet.</p>
        </section>
    </AdminFrame>
</template>
