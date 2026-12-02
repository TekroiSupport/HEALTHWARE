<script setup>
import { Head } from '@inertiajs/vue3';
import AuthCard from '../../Layouts/AuthCard.vue';
import CodeForm from '../../Components/CodeForm.vue';
</script>

<template>
    <Head title="Enter code" />
    <AuthCard title="Enter your code">
        <p class="mb-4 text-sm text-muted">Open your authenticator app and enter the 6-digit code for Healthware CRM.</p>
        <CodeForm action="/two-factor" />
    </AuthCard>
</template>
