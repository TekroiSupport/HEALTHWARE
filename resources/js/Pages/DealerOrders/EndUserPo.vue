<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    po: { type: Object, required: true },
    canLink: { type: Boolean, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const forms = reactive(Object.fromEntries(props.po.lines.map((l) => [l.id, useForm({ order_line_id: l.candidates[0]?.id ?? null, quantity: Math.min(l.unlinked, l.candidates[0]?.left ?? 0) || 1 })])));
const link = (l) => forms[l.id].post(`/end-user-pos/${props.po.id}/lines/${l.id}/link`, { preserveScroll: true });
const unlink = (k) => router.delete(`/dealer-order-links/${k.id}`, { preserveScroll: true });
const input = 'rounded-lg border border-line bg-card px-2 py-1.5';
</script>

<template>
    <Head :title="po.ref" />
    <Link :href="po.opportunity ? `/opportunities/${po.opportunity.id}` : '/dealer-orders'" class="text-sm text-muted underline">‹ {{ po.opportunity?.title ?? 'Dealer orders' }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">End-user PO {{ po.ref }}</h1>
    <p class="mt-1 text-muted">{{ po.organisation }} · via {{ po.dealer }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <section class="mt-6 max-w-5xl rounded-xl border border-line bg-card p-4 text-sm">
        <dl class="grid gap-3 sm:grid-cols-3">
            <div><dt class="text-muted">End user</dt><dd class="font-medium">{{ po.endUser }}</dd></div>
            <div><dt class="text-muted">PO</dt><dd class="font-medium">{{ po.poNumber }} · {{ po.poDate }}</dd></div>
            <div><dt class="text-muted">Total before GST</dt><dd class="font-medium">{{ money(po.total) }}</dd></div>
            <div v-if="po.address" class="sm:col-span-2"><dt class="text-muted">Address</dt><dd>{{ po.address }}</dd></div>
            <div><dt class="text-muted">Recorded</dt><dd>{{ po.by }} · {{ po.at }}</dd></div>
            <div class="sm:col-span-3"><dt class="text-muted">PO file</dt><dd><a :href="`/end-user-pos/${po.id}/po-file`" class="break-all text-brand underline">{{ po.fileName }}</a></dd></div>
        </dl>
    </section>

    <section class="mt-6 max-w-5xl rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Items and dealer orders</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="l in po.lines" :key="l.id" class="space-y-2 px-4 py-3">
                <div class="flex flex-wrap justify-between gap-2">
                    <p class="font-medium">{{ l.quantity }} × {{ l.name }} <span class="font-normal text-muted">· {{ l.itemCode }}</span></p>
                    <p>{{ money(l.price) }} · <span :class="l.unlinked > 0 ? 'text-bad' : 'text-muted'">{{ l.unlinked > 0 ? `${l.unlinked} not linked` : 'Fully linked' }}</span></p>
                </div>
                <ul v-if="l.links.length" class="space-y-1">
                    <li v-for="k in l.links" :key="k.id" class="flex flex-wrap items-center gap-2">
                        <Link :href="`/dealer-orders/${k.order.id}`" class="text-brand underline">{{ k.order.ref }}</Link>
                        <span class="text-muted">{{ k.quantity }} · {{ k.order.status }}</span>
                        <button v-if="k.canUnlink" type="button" class="text-muted underline" @click="unlink(k)">Unlink</button>
                    </li>
                </ul>
                <form v-if="canLink && l.unlinked > 0" class="flex flex-wrap items-end gap-2" @submit.prevent="link(l)">
                    <template v-if="l.candidates.length">
                        <label class="grid w-full min-w-0 grid-cols-[minmax(0,1fr)] gap-1 sm:w-auto sm:max-w-md">
                            <span class="text-xs text-muted">Dealer order</span>
                            <select v-model="forms[l.id].order_line_id" :class="input" class="w-full min-w-0 truncate">
                                <option v-for="c in l.candidates" :key="c.id" :value="c.id">{{ c.label }} · {{ c.left }} left</option>
                            </select>
                        </label>
                        <label class="grid gap-1">
                            <span class="text-xs text-muted">Quantity</span>
                            <input v-model="forms[l.id].quantity" type="number" min="1" step="1" :class="input" class="w-20" />
                        </label>
                        <button type="submit" class="rounded-lg border border-line px-3 py-1.5 disabled:opacity-60" :disabled="forms[l.id].processing">Link</button>
                    </template>
                    <p v-else class="text-muted">No open order of {{ po.dealer }} has this item left to link.</p>
                    <p v-if="forms[l.id].errors.quantity || forms[l.id].errors.order_line_id" class="w-full text-bad">{{ forms[l.id].errors.quantity || forms[l.id].errors.order_line_id }}</p>
                </form>
            </li>
        </ul>
    </section>
</template>
