<script setup>
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    q: { type: String, default: '' },
    priceList: { type: String, default: null },
    sapError: { type: String, default: null },
    items: { type: Array, required: true },
});
const query = ref(props.q);
const search = () => router.get('/dealer/prices', { q: query.value }, { preserveState: true, replace: true });
</script>

<template>
    <Head title="Price list" />
    <h1 class="text-2xl font-semibold">Price list</h1>
    <p class="mt-1 text-muted">Your price from Healthware, and MRP for quoting end users.<span v-if="priceList"> From SAP: {{ priceList }}.</span></p>
    <p v-if="sapError" class="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm" role="alert">{{ sapError }}</p>
    <p v-else-if="!priceList" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">Healthware has not set your prices yet. Ask your Healthware contact.</p>
    <form class="mt-4 flex max-w-xl gap-2" role="search" @submit.prevent="search">
        <label for="q" class="sr-only">Search items</label>
        <input id="q" v-model="query" type="search" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2" placeholder="Name, item code or part number" />
        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Search</button>
    </form>
    <section class="mt-4 rounded-xl border border-line bg-card">
        <p v-if="!items.length" class="p-4 text-muted">No item matches.</p>
        <ul v-else class="divide-y divide-line text-sm">
            <li v-for="i in items" :key="i.itemCode" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                <div class="min-w-0">
                    <p class="font-medium">{{ i.name }}</p>
                    <p class="text-muted">{{ i.partNumber ?? i.itemCode }}<span v-if="i.principal"> · {{ i.principal }}</span></p>
                </div>
                <div class="text-right">
                    <p class="font-medium">{{ i.price === null ? '—' : money(i.price) }}</p>
                    <p class="text-muted">MRP {{ money(i.mrp) }}</p>
                </div>
            </li>
        </ul>
        <p v-if="items.length === 50" class="border-t border-line px-4 py-2 text-sm text-muted">Showing the first 50. Search to narrow.</p>
    </section>
</template>
