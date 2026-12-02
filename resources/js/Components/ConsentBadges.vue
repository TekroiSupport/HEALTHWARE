<script setup>
defineProps({
    whatsapp: { type: Boolean, required: true },
    email: { type: Boolean, required: true },
});
</script>

<template>
    <span class="inline-flex gap-1.5 text-xs whitespace-nowrap">
        <span class="rounded-full px-2 py-0.5" :class="whatsapp ? 'bg-chip text-brand' : 'bg-bg text-muted'">
            WhatsApp {{ whatsapp ? '✓' : '—' }}<span class="sr-only">{{ whatsapp ? ' consent given' : ' no consent' }}</span>
        </span>
        <span class="rounded-full px-2 py-0.5" :class="email ? 'bg-chip text-brand' : 'bg-bg text-muted'">
            Email {{ email ? '✓' : '—' }}<span class="sr-only">{{ email ? ' consent given' : ' no consent' }}</span>
        </span>
    </span>
</template>
