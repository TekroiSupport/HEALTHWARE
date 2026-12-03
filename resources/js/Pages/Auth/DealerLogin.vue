<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthCard from '../../Layouts/AuthCard.vue';

const form = useForm({ mobile: '' });
const submit = () => form.post('/dealer/login');
</script>

<template>
    <Head title="Dealer sign in" />
    <AuthCard title="Dealer sign in">
        <form class="space-y-4" novalidate @submit.prevent="submit">
            <div>
                <label for="mobile" class="block text-sm font-medium">Registered mobile</label>
                <input
                    id="mobile"
                    v-model="form.mobile"
                    type="tel"
                    inputmode="numeric"
                    autocomplete="tel"
                    required
                    autofocus
                    placeholder="98480 12345"
                    class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2"
                    :aria-invalid="!!form.errors.mobile"
                    aria-describedby="mobile-error"
                />
                <p v-if="form.errors.mobile" id="mobile-error" class="mt-1 text-sm text-bad">{{ form.errors.mobile }}</p>
            </div>
            <button type="submit" class="w-full rounded-lg bg-brand px-4 py-2.5 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Send me a code</button>
            <p class="text-sm text-muted">Healthware staff: <Link href="/login" class="underline">sign in here</Link>.</p>
        </form>
    </AuthCard>
</template>
