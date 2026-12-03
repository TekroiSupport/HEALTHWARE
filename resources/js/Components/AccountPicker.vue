<script setup>
/**
 * Find a hospital or clinic the user may see, by name. v-model is the chosen {id, name, sub} or null.
 */
import { ref, watch } from 'vue';

const model = defineModel({ type: Object, default: null });
defineProps({ id: { type: String, required: true } });
const search = ref('');
const found = ref([]);
let timer;
watch(search, (q) => {
    clearTimeout(timer);
    if (q.trim().length < 2) {
        found.value = [];
        return;
    }
    timer = setTimeout(async () => {
        const r = await fetch(`/visit-plans/accounts?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
        found.value = r.ok ? await r.json() : [];
    }, 250);
});
function pick(a) {
    model.value = a;
    search.value = '';
    found.value = [];
}
</script>

<template>
    <div>
        <div v-if="model" class="flex items-center justify-between gap-2 rounded-lg border border-brand bg-card px-3 py-2">
            <span><span class="font-medium">{{ model.name }}</span> <span class="text-sm text-muted">{{ model.sub }}</span></span>
            <button type="button" class="text-sm text-muted underline" @click="model = null">Change</button>
        </div>
        <template v-else>
            <input :id="id" v-model="search" type="search" class="w-full rounded-lg border border-line bg-card px-3 py-2" placeholder="Type the hospital's name" autocomplete="off" />
            <ul v-if="found.length" class="mt-1 divide-y divide-line rounded-lg border border-line bg-card" role="listbox">
                <li v-for="a in found" :key="a.id">
                    <button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-bg" @click="pick(a)">
                        {{ a.name }} <span class="text-muted">· {{ a.sub }}</span>
                    </button>
                </li>
            </ul>
            <p v-else-if="search.trim().length >= 2" class="mt-1 text-xs text-muted">No match among your accounts.</p>
        </template>
    </div>
</template>
