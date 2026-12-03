<script setup>
/**
 * Check in to a visit with the phone's location (docs/SPEC.md section 14). The location is read
 * when the button is pressed. With no usable fix (no permission, a basement, a weak fix) the visit
 * can be checked in without it, with the reason.
 *
 * Posts {method, lat, lng, accuracy, note} plus `extra` to `url`.
 */
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    url: { type: String, required: true },
    maxAccuracy: { type: Number, required: true },
    extra: { type: Object, default: () => ({}) },
    label: { type: String, default: 'Check in' },
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['done']);

const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const state = ref('idle'); // idle | reading | fallback | sending
const problem = ref('');
const note = ref('');

function send(data) {
    state.value = 'sending';
    router.post(props.url, { ...props.extra, ...data }, {
        preserveScroll: true,
        onSuccess: () => {
            state.value = 'idle';
            emit('done');
        },
        onError: (e) => {
            state.value = e.location || e.note || e.method ? 'fallback' : 'idle';
            problem.value = e.location ?? '';
        },
    });
}

function checkIn() {
    if (!('geolocation' in navigator)) {
        problem.value = 'This browser cannot read the location.';
        state.value = 'fallback';
        return;
    }
    state.value = 'reading';
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            const { latitude, longitude, accuracy } = pos.coords;
            if (accuracy > props.maxAccuracy) {
                problem.value = `The location is only good to ${Math.round(accuracy).toLocaleString('en-IN')} m. Step outside or try again, or check in without it.`;
                state.value = 'fallback';
                return;
            }
            send({ method: 'GPS', lat: latitude, lng: longitude, accuracy: Math.round(accuracy) });
        },
        (err) => {
            problem.value = err.code === 1 ? 'Location is not allowed for this site. Allow it in the browser settings, or check in without it.' : 'The location could not be read. Try again, or check in without it.';
            state.value = 'fallback';
        },
        { enableHighAccuracy: true, timeout: 20000, maximumAge: 30000 },
    );
}
</script>

<template>
    <div>
        <button
            type="button"
            class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60"
            :disabled="disabled || state === 'reading' || state === 'sending'"
            @click="checkIn"
        >
            {{ state === 'reading' ? 'Reading location…' : state === 'sending' ? 'Checking in…' : label }}
        </button>
        <p v-if="errors.visit" class="mt-2 text-sm text-bad">{{ errors.visit }}</p>
        <div v-if="state === 'fallback'" class="mt-3 space-y-2 rounded-lg border border-line bg-bg p-3 text-sm">
            <p class="text-bad">{{ problem }}</p>
            <label for="no-fix-note" class="block font-medium">Check in without location: why?</label>
            <input id="no-fix-note" v-model="note" class="w-full rounded-lg border border-line bg-card px-3 py-2" maxlength="250" placeholder="e.g. basement OT, no signal" />
            <p v-if="errors.note" class="text-bad">{{ errors.note }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="checkIn">Try the location again</button>
                <button type="button" class="rounded-lg border border-brand px-3 py-1.5 font-medium text-brand" @click="send({ method: 'NO_FIX', note })">Check in without location</button>
            </div>
        </div>
    </div>
</template>
