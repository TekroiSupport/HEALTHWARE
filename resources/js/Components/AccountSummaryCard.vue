<script setup>
/**
 * The Account 360 summary (docs/SPEC.md section 17): the standard summary, or the AI's when it is
 * on. It holds only what the viewer may see, never amounts.
 */
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ accountId: { type: Number, required: true }, summary: { type: Object, default: undefined } });
const busy = ref(false);
function summarise() {
    busy.value = true;
    router.post(`/accounts/${props.accountId}/summary`, {}, { preserveScroll: true, only: ['summary'], onFinish: () => (busy.value = false) });
}
</script>

<template>
    <section class="mt-6 rounded-xl border border-line bg-card p-4" aria-labelledby="summary-title">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="summary-title" class="font-semibold">Summary</h2>
            <span v-if="summary" class="rounded-full bg-chip px-2 py-0.5 text-xs" :title="summary.byAi ? 'Written by AI from the facts on this page. Check before relying on it.' : 'Put together from this account\'s records.'">
                {{ summary.byAi ? `AI summary · ${summary.at}` : 'From the records' }}
            </span>
        </div>
        <p v-if="summary === undefined" class="mt-2 text-sm text-muted">Putting the summary together…</p>
        <div v-else-if="summary === null" class="mt-2 text-sm">
            <p class="text-muted">An AI summary of this account: where things stand and what is pending.</p>
            <button type="button" class="mt-2 rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" :disabled="busy" @click="summarise">{{ busy ? 'Writing…' : 'Summarise' }}</button>
        </div>
        <template v-else>
            <p v-if="summary.byAi" class="mt-2 text-sm whitespace-pre-line">{{ summary.lines[0] }}</p>
            <ul v-else class="mt-2 space-y-1 text-sm">
                <li v-for="(l, i) in summary.lines" :key="i" :class="i === 0 ? 'font-medium' : ''">{{ l }}</li>
            </ul>
            <p v-if="summary.nextStep" class="mt-3 rounded-lg bg-chip px-3 py-2 text-sm"><span class="font-medium">Next step:</span> {{ summary.nextStep }}</p>
            <button v-if="summary.aiAvailable" type="button" class="mt-2 text-sm text-muted underline" :disabled="busy" @click="summarise">{{ busy ? 'Writing…' : 'Write again' }}</button>
        </template>
    </section>
</template>
