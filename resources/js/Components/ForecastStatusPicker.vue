<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/**
 * One forecast line's status. The owner's choice saves at once; an RM or NSM overriding
 * the Sales Exec gives a reason first (docs/SPEC.md section 10).
 */
const props = defineProps({
    line: { type: Object, required: true },
    statuses: { type: Array, required: true },
});

const form = useForm({ opportunity_id: props.line.opportunityId, item_code: props.line.itemCode, status: props.line.status ?? '', reason: '' });
const asking = ref(false);
const label = computed(() => props.statuses.find((s) => s.code === props.line.status)?.label ?? 'No status');
const id = `fs-${props.line.opportunityId}-${props.line.itemCode}`;

function changed() {
    if (props.line.access === 'override') {
        asking.value = true;
        return;
    }
    save();
}
function save() {
    form.transform((d) => ({ ...d, reason: d.reason || null })).post('/forecast/status', {
        preserveScroll: true,
        onSuccess: () => {
            asking.value = false;
            form.reset('reason');
        },
    });
}
function cancel() {
    asking.value = false;
    form.status = props.line.status ?? '';
    form.clearErrors();
}
</script>

<template>
    <div class="min-w-36">
        <template v-if="line.access">
            <label :for="id" class="sr-only">Forecast status of {{ line.item }}</label>
            <select :id="id" v-model="form.status" class="w-full rounded-lg border bg-card px-2 py-1.5 text-sm" :class="form.status ? 'border-line' : 'border-warn'" :disabled="form.processing" @change="changed">
                <option value="" disabled>Set status</option>
                <option v-for="s in statuses" :key="s.code" :value="s.code">{{ s.label }}</option>
            </select>
            <form v-if="asking" class="mt-1 space-y-1" novalidate @submit.prevent="save">
                <label :for="`${id}-why`" class="text-xs text-muted">Why change the Sales Exec's status?</label>
                <input :id="`${id}-why`" v-model="form.reason" class="w-full rounded-lg border border-line bg-card px-2 py-1 text-sm" maxlength="250" />
                <p v-if="form.errors.reason" class="text-xs text-bad" role="alert">{{ form.errors.reason }}</p>
                <div class="flex gap-2 text-xs">
                    <button type="submit" class="rounded bg-brand px-2 py-1 font-medium text-brand-ink" :disabled="form.processing">Save</button>
                    <button type="button" class="text-muted underline" @click="cancel">Cancel</button>
                </div>
            </form>
            <p v-if="form.errors.item_code" class="text-xs text-bad" role="alert">{{ form.errors.item_code }}</p>
        </template>
        <span v-else class="text-sm" :class="line.status ? '' : 'text-warn'">{{ label }}</span>
        <p v-if="line.overridden" class="text-xs text-muted">changed by the manager</p>
    </div>
</template>
