<script setup>
/**
 * A labelled form field with its error. The input goes in the slot and must use :id="id".
 */
defineProps({
    id: { type: String, required: true },
    label: { type: String, required: true },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    required: { type: Boolean, default: false },
});
</script>

<template>
    <div>
        <label :for="id" class="block text-sm font-medium">
            {{ label }}<span v-if="required" class="text-bad" aria-hidden="true"> *</span>
        </label>
        <div class="mt-1">
            <slot />
        </div>
        <p v-if="hint && !error" class="mt-1 text-xs text-muted">{{ hint }}</p>
        <p v-if="error" :id="`${id}-error`" class="mt-1 text-sm text-bad">{{ error }}</p>
    </div>
</template>
