<script setup>
/**
 * Ask TEKAI (docs/SPEC.md section 17; the prototype's top-bar question box): set questions,
 * answered from the records the person may see.
 */
import { Link } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({ wide: { type: Boolean, default: false } });
const q = ref('');
const answer = ref(null);
const busy = ref(false);
const failed = ref(null);

async function ask(text) {
    if (text !== undefined) q.value = text;
    if (!q.value.trim()) return;
    busy.value = true;
    failed.value = null;
    try {
        const res = await fetch(`/ask/answer?q=${encodeURIComponent(q.value.trim())}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.status === 429) throw new Error('Too many questions in a minute: try again shortly.');
        if (!res.ok) throw new Error('No answer just now: try again.');
        answer.value = await res.json();
    } catch (e) {
        failed.value = e.message === 'Failed to fetch' ? 'No signal: questions need a connection.' : e.message;
        answer.value = null;
    } finally {
        busy.value = false;
    }
}
const close = () => { answer.value = null; failed.value = null; };
</script>

<template>
    <div class="relative" :class="wide ? 'w-full' : 'w-full max-w-md'">
        <form role="search" @submit.prevent="ask()">
            <label class="sr-only" :for="wide ? 'ask-tekai-page' : 'ask-tekai'">Ask TEKAI</label>
            <input :id="wide ? 'ask-tekai-page' : 'ask-tekai'" v-model="q" type="search" maxlength="300" autocomplete="off" placeholder="Ask TEKAI · e.g. what should I follow up today"
                class="h-9 w-full rounded-lg border border-line bg-bg px-3 text-sm" @keydown.escape="close" />
        </form>
        <div v-if="busy || answer || failed" class="z-40 mt-2 rounded-xl border border-line bg-card p-4 text-sm shadow-lg" :class="wide ? '' : 'absolute inset-x-0 top-full'" role="region" aria-live="polite" aria-label="Answer">
            <p v-if="busy" class="text-muted">Looking…</p>
            <p v-else-if="failed" class="text-bad">{{ failed }}</p>
            <template v-else>
                <div class="flex items-start justify-between gap-3">
                    <p class="font-semibold">{{ answer.title }}</p>
                    <button type="button" class="text-muted underline" @click="close">Close</button>
                </div>
                <ul class="mt-2 space-y-1">
                    <li v-for="(l, i) in answer.lines" :key="i">{{ l }}</li>
                </ul>
                <p v-if="answer.more" class="mt-1 text-muted">and {{ answer.more }} more</p>
                <div v-if="answer.examples.length" class="mt-2 flex flex-wrap gap-1.5">
                    <button v-for="e in answer.examples" :key="e" type="button" class="rounded-full bg-chip px-2.5 py-1 text-xs" @click="ask(e)">{{ e }}</button>
                </div>
                <Link v-if="answer.link" :href="answer.link.href" class="mt-3 inline-block font-medium text-brand underline" @click="close">{{ answer.link.label }} ›</Link>
            </template>
        </div>
    </div>
</template>
