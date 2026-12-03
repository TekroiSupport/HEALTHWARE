<script setup>
/**
 * Search the item list and pick one. Emits "pick" with {itemCode, name, partNumber, mrp, msp}.
 */
import { ref, watch } from 'vue';
import { money } from '../money.js';

const props = defineProps({ url: { type: String, required: true }, label: { type: String, default: 'Add an item' } });
const emit = defineEmits(['pick']);
const search = ref('');
const found = ref([]);
let timer;
watch(search, (q) => {
    clearTimeout(timer);
    if (!q.trim()) {
        found.value = [];
        return;
    }
    timer = setTimeout(async () => {
        const r = await fetch(`${props.url}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
        found.value = r.ok ? await r.json() : [];
    }, 250);
});
function pick(item) {
    emit('pick', item);
    search.value = '';
    found.value = [];
}
</script>

<template>
    <div>
        <label for="item-search" class="text-sm font-medium">{{ label }}</label>
        <input id="item-search" v-model="search" type="search" class="mt-1 w-full max-w-md rounded-lg border border-line bg-card px-3 py-2" placeholder="Name, item code or part number" autocomplete="off" />
        <ul v-if="found.length" class="mt-2 max-w-md divide-y divide-line rounded-lg border border-line bg-card" role="listbox">
            <li v-for="it in found" :key="it.itemCode">
                <button type="button" class="flex w-full justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-bg" @click="pick(it)">
                    <span>{{ it.name }} <span class="text-muted">· {{ it.partNumber ?? it.itemCode }}</span></span>
                    <span class="whitespace-nowrap">{{ money(it.mrp) }}</span>
                </button>
            </li>
        </ul>
        <p v-else-if="search" class="mt-2 text-sm text-muted">No item matches.</p>
    </div>
</template>
