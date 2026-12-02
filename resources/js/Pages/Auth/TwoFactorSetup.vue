<script setup>
import { Head } from '@inertiajs/vue3';
import AuthCard from '../../Layouts/AuthCard.vue';
import CodeForm from '../../Components/CodeForm.vue';

defineProps({
    secret: { type: String, required: true },
    uri: { type: String, required: true },
});
</script>

<template>
    <Head title="Set up sign-in codes" />
    <AuthCard title="Set up sign-in codes">
        <ol class="mb-4 list-decimal space-y-2 pl-5 text-sm text-muted">
            <li>Install an authenticator app on your phone, for example Google Authenticator or Microsoft Authenticator.</li>
            <li>
                In the app, add an account and choose to enter a setup key. Type this key:
                <span class="mt-1 block rounded-lg bg-chip px-3 py-2 text-center font-mono text-base tracking-wider text-ink select-all">{{ secret }}</span>
                On this phone, you can instead <a :href="uri" class="text-brand underline">open the key in your app</a>.
            </li>
            <li>Enter the 6-digit code the app shows.</li>
        </ol>
        <CodeForm action="/two-factor/setup" button="Confirm and continue" />
    </AuthCard>
</template>
