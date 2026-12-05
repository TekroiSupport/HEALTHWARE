<script setup>
/**
 * A hospital's site QR sheet (docs/SPEC.md section 14), to print and put up at reception.
 * Scanning it with the phone's camera checks the visit in.
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import QRCode from 'qrcode';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps({ account: Object, url: String, issuedAt: String });
const page = usePage();
const status = computed(() => page.props.flash?.status);
const svg = ref('');
async function draw() {
    svg.value = await QRCode.toString(props.url, { type: 'svg', margin: 1, errorCorrectionLevel: 'M' });
}
onMounted(draw);
watch(() => props.url, draw);
const print = () => window.print();
function reissue() {
    if (confirm('Issue a new code? The sheet already printed will stop working.')) router.post(`/accounts/${props.account.id}/site-qr`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="`Site QR · ${account.name}`" />
    <div class="print:hidden">
        <Link :href="`/accounts/${account.id}`" class="text-sm text-brand underline">‹ {{ account.name }}</Link>
        <p v-if="status" class="mt-3 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" @click="print">Print</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="reissue">Issue a new code</button>
        </div>
        <p class="mt-2 text-sm text-muted">Put it up at reception. Healthware staff scan it with the phone camera on arrival: it checks in their visit. Issued {{ issuedAt }}.</p>
    </div>
    <div class="mx-auto mt-6 max-w-sm rounded-xl border border-line bg-white p-6 text-center text-black print:mt-0 print:border-0">
        <p class="text-sm font-semibold tracking-wide uppercase">Healthware · visit check-in</p>
        <!-- eslint-disable-next-line vue/no-v-html -- an SVG made here from our own link -->
        <div class="mx-auto mt-4 w-64" aria-label="Site QR code" role="img" v-html="svg" />
        <p class="mt-4 text-lg font-semibold">{{ account.name }}</p>
        <p class="text-sm">{{ account.city }}</p>
        <p class="mt-3 text-xs">For Healthware staff only. Scan with your phone camera when you arrive.</p>
    </div>
</template>
