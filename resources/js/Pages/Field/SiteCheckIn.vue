<script setup>
/**
 * Arriving at a hospital and scanning its site QR (docs/SPEC.md section 14): check in today's visit
 * there, or log an unplanned one. The phone's location is added when it gives a good one.
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

const props = defineProps({ token: String, account: Object, visits: Array, mayLog: Boolean, reasons: Array });
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const fix = ref({});
const locating = ref(true);
const reason = ref('');
const busy = ref(false);
onMounted(() => {
    if (!navigator.geolocation) return (locating.value = false);
    navigator.geolocation.getCurrentPosition(
        (p) => { fix.value = { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy }; locating.value = false; },
        () => (locating.value = false),
        { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 },
    );
});
const open = computed(() => props.visits.filter((v) => v.open));
function send(data) {
    busy.value = true;
    router.post(`/c/${props.token}`, { ...data, ...fix.value }, { onFinish: () => (busy.value = false) });
}
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
</script>

<template>
    <Head title="Check in" />
    <div class="mx-auto max-w-md">
        <template v-if="!account">
            <h1 class="text-2xl font-semibold">Code not recognised</h1>
            <p class="mt-2 text-muted">This site QR is no longer valid: a new one may have been printed. Check in from Today instead.</p>
            <Link href="/today" class="mt-4 inline-block rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Open Today</Link>
        </template>
        <template v-else>
            <p class="text-sm text-muted">Site QR</p>
            <h1 class="text-2xl font-semibold">{{ account.name }}</h1>
            <p class="text-muted">{{ account.city }}</p>
            <p class="mt-2 text-xs text-muted">{{ locating ? 'Reading the location (optional)…' : fix.lat ? `Location found, to ${Math.round(fix.accuracy)} m.` : 'No location: the code is enough.' }}</p>
            <p v-for="(m, k) in errors" :key="k" class="mt-3 rounded-lg border border-bad px-3 py-2 text-sm text-bad" role="alert">{{ m }}</p>

            <section v-if="visits.length" class="mt-4 rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Your visits here today</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="v in visits" :key="v.id" class="flex items-center justify-between gap-3 px-4 py-3">
                        <span><span class="font-semibold">{{ v.time }}</span> · {{ v.subject }}</span>
                        <button v-if="v.open" type="button" class="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink" :disabled="busy" @click="send({ activity_id: v.id })">Check in</button>
                        <span v-else-if="v.checkedIn" class="text-muted">Checked in {{ v.checkedIn }}</span>
                        <span v-else class="text-muted">Done</span>
                    </li>
                </ul>
            </section>

            <section v-if="mayLog && !open.length" class="mt-4 rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="font-semibold">{{ visits.length ? 'Another visit?' : 'No visit planned here today' }}</h2>
                <p class="mt-1 text-muted">Log an unplanned visit: why was it not planned?</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    <button v-for="r in reasons" :key="r.code" type="button" class="rounded-full border px-3 py-1" :class="chip(reason === r.code)" :aria-pressed="reason === r.code" @click="reason = r.code">{{ r.label }}</button>
                </div>
                <button type="button" class="mt-3 rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="!reason || busy" @click="send({ reason })">Check in here</button>
            </section>
            <p v-else-if="!visits.length" class="mt-4 text-sm text-muted">You have no visit here today, and this hospital is not one of yours.</p>
        </template>
    </div>
</template>
