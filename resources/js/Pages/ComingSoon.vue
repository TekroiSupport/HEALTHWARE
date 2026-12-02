<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({ label: { type: String, required: true } });
</script>

<template>
    <Head :title="label" />
    <h1 class="text-2xl font-semibold">{{ label }}</h1>
    <p class="mt-2 text-muted">This screen is not built yet.</p>
</template>
