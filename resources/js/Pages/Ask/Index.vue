<script setup>
/**
 * Ask TEKAI on a phone, where the top bar has no room (docs/SPEC.md section 17).
 */
import { Head } from '@inertiajs/vue3';
import AskTekai from '../../Components/AskTekai.vue';

defineProps({ examples: Array });
</script>

<template>
    <Head title="Ask TEKAI" />
    <h1 class="text-2xl font-semibold">Ask TEKAI</h1>
    <p class="mt-1 text-muted">Questions about your own records. For example: {{ examples.slice(0, 3).join(' · ') }}.</p>
    <div class="mt-4 max-w-xl"><AskTekai wide /></div>
</template>
