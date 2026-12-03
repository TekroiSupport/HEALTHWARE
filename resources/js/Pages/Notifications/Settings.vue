<script setup>
/**
 * My notifications (docs/SPEC.md section 17): the app always shows them; each person chooses
 * whether they also come by email and WhatsApp.
 */
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({ email: Object, whatsapp: Object, digest: Object, recent: Array });
const toggleDigest = () => router.put('/my-notifications/digest', { on: !props.digest.on }, { preserveScroll: true });
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const status = computed(() => page.props.flash?.status);
const form = ref({ email: props.email.on, whatsapp: props.whatsapp.on });
const saving = ref(false);
function save() {
    saving.value = true;
    router.put('/my-notifications', form.value, { preserveScroll: true, onFinish: () => (saving.value = false) });
}
</script>

<template>
    <Head title="My notifications" />
    <h1 class="text-2xl font-semibold">My notifications</h1>
    <p class="mt-1 text-muted">You always see them in the app. You can also have them sent to you.</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <form class="mt-4 max-w-xl divide-y divide-line rounded-xl border border-line bg-card text-sm" @submit.prevent="save">
        <label class="flex items-start gap-3 px-4 py-3">
            <input v-model="form.email" type="checkbox" class="mt-1" :disabled="!email.address" />
            <span class="min-w-0 flex-1">
                <span class="font-medium">By email</span>
                <span class="block break-all text-muted">{{ email.address ?? 'Your user has no valid email address. Ask Admin to correct it.' }}</span>
                <span v-if="errors.email" class="block text-bad" role="alert">{{ errors.email }}</span>
            </span>
        </label>
        <label class="flex items-start gap-3 px-4 py-3">
            <input v-model="form.whatsapp" type="checkbox" class="mt-1" :disabled="!whatsapp.address || (!whatsapp.available && !form.whatsapp)" />
            <span class="min-w-0 flex-1">
                <span class="font-medium">On WhatsApp</span>
                <span class="block text-muted">
                    <template v-if="!whatsapp.address">Your user has no valid mobile number. Ask Admin to correct it.</template>
                    <template v-else>+{{ whatsapp.address }}</template>
                </span>
                <span v-if="!whatsapp.available" class="block text-muted">Not available yet: Healthware's WhatsApp messages are still being set up.</span>
                <span v-if="errors.whatsapp" class="block text-bad" role="alert">{{ errors.whatsapp }}</span>
            </span>
        </label>
        <div class="px-4 py-3">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="saving">Save</button>
        </div>
    </form>

    <section v-if="digest.available" class="mt-4 flex max-w-xl flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-card px-4 py-3 text-sm">
        <span class="min-w-0">
            <span class="block font-medium">Daily digest · {{ digest.on ? 'on' : 'off' }}</span>
            <span class="block text-muted">Each morning at {{ digest.time }}: today's activities, what is overdue and what waits for you. It comes the ways chosen above, and always in the app.</span>
        </span>
        <button type="button" class="rounded-lg border border-line px-3 py-1.5" @click="toggleDigest">{{ digest.on ? 'Switch off' : 'Switch on' }}</button>
    </section>

    <h2 class="mt-6 text-lg font-semibold">Recent</h2>
    <p v-if="!recent.length" class="mt-2 text-sm text-muted">No notifications yet.</p>
    <ul v-else class="mt-2 max-w-xl divide-y divide-line rounded-xl border border-line bg-card text-sm">
        <li v-for="n in recent" :key="n.id">
            <a :href="`/notifications/${n.id}`" class="block px-4 py-2.5 hover:bg-chip">
                <span class="flex justify-between gap-3">
                    <span class="min-w-0" :class="n.read ? '' : 'font-semibold'">{{ n.title }}</span>
                    <span class="shrink-0 text-muted">{{ n.when }}</span>
                </span>
                <span class="block whitespace-pre-line text-muted">{{ n.body }}</span>
            </a>
        </li>
    </ul>
</template>
