<script setup>
/**
 * Check in on the phone, with or without signal: reads the location and emits it; the caller queues it.
 * With no usable fix the user may check in without location, giving the reason.
 */
import { ref } from 'vue';
import { readFix } from '../../geo.js';

const props = defineProps({
    maxAccuracy: { type: Number, required: true },
    label: { type: String, default: 'Check in' },
    disabled: { type: Boolean, default: false },
    idFor: { type: String, required: true },
});
const emit = defineEmits(['fix']);
const state = ref('idle'); // idle | reading | fallback
const problem = ref('');
const note = ref('');
const noteError = ref('');

async function go() {
    state.value = 'reading';
    try {
        emit('fix', await readFix(props.maxAccuracy));
        state.value = 'idle';
    } catch (e) {
        problem.value = e.message;
        state.value = 'fallback';
    }
}
function withoutFix() {
    if (!note.value.trim()) {
        noteError.value = 'Say why there is no location.';
        return;
    }
    emit('fix', { method: 'NO_FIX', note: note.value.trim() });
    state.value = 'idle';
}
</script>

<template>
    <div>
        <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="disabled || state === 'reading'" @click="go">
            {{ state === 'reading' ? 'Reading location…' : label }}
        </button>
        <div v-if="state === 'fallback'" class="mt-3 space-y-2 rounded-lg border border-line bg-bg p-3 text-sm">
            <p class="text-bad">{{ problem }}</p>
            <label :for="`note-${idFor}`" class="block font-medium">Check in without location: why?</label>
            <input :id="`note-${idFor}`" v-model="note" class="w-full rounded-lg border border-line bg-card px-3 py-2" maxlength="250" placeholder="e.g. basement OT, no signal" />
            <p v-if="noteError" class="text-bad">{{ noteError }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="go">Try the location again</button>
                <button type="button" class="rounded-lg border border-brand px-3 py-1.5 font-medium text-brand" @click="withoutFix">Check in without location</button>
            </div>
        </div>
    </div>
</template>
