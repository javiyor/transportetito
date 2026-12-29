<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { formatNum } from '@/Utils/format.js';

const props = defineProps({
    empresa: Object,
    filtros: Object,
    resumenPorRazonSocial: Array,
    totalesPorMoneda: Array,
    documentos: Array,
});

const form = useForm({ desde: props.filtros?.desde || '', hasta: props.filtros?.hasta || '' });

const aplicar = () => router.get(route('finanzas.facturacion-por-cliente.index'), {
    desde: form.desde || null,
    hasta: form.hasta || null,
}, { preserveState: true, preserveScroll: true, replace: true });

const limpiar = () => {
    form.desde = '';
    form.hasta = '';
    aplicar();
};

const fecha = (value) => value ? String(value).slice(0, 10).split('-').reverse().join('/') : '-';
const urlPdf = () => route('finanzas.facturacion-por-cliente.print', { desde: form.desde || null, hasta: form.hasta || null });
</script>

<template>
    <AppLayout title="Finanzas / Facturación por cliente">
        <Head title="Facturación por razón social" />
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Facturación por razón social</h2>
                    <p class="mt-0.5 text-xs text-gray-500">{{ empresa?.razon_social }}</p>
                </div>
                <a :href="urlPdf()" target="_blank" rel="noopener"><SecondaryButton>Reporte PDF</SecondaryButton></a>
            </div>
        </template>

        <div class="mx-auto max-w-7xl space-y-3 px-3 py-3 sm:px-6 lg:px-8">
            <form class="flex flex-wrap items-end gap-2 rounded-lg bg-white p-3 shadow" @submit.prevent="aplicar">
                <label class="text-xs font-medium text-gray-600">Desde
                    <input v-model="form.desde" type="date" class="mt-1 block rounded-md border-gray-300 py-1.5 text-sm" />
                </label>
                <label class="text-xs font-medium text-gray-600">Hasta
                    <input v-model="form.hasta" type="date" class="mt-1 block rounded-md border-gray-300 py-1.5 text-sm" />
                </label>
                <PrimaryButton class="!px-3 !py-1.5 !text-xs">Aplicar fechas</PrimaryButton>
                <SecondaryButton type="button" class="!px-3 !py-1.5 !text-xs" @click="limpiar">Todas las fechas</SecondaryButton>
            </form>

            <div v-if="totalesPorMoneda?.length" class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="total in totalesPorMoneda" :key="total.moneda" class="rounded-lg border border-gray-200 bg-white p-3 shadow-sm">
                    <div class="text-xs font-semibold uppercase tracking-wide text-gray-500">Total {{ total.moneda }}</div>
                    <div class="mt-1 text-lg font-bold text-gray-900">{{ total.moneda }} {{ formatNum(total.total) }}</div>
                    <div class="mt-1 text-xs text-gray-600">Facturas: {{ total.facturas_cantidad }} · {{ formatNum(total.facturas_total) }}</div>
                    <div class="text-xs text-gray-600">Guías: {{ total.guias_cantidad }} · {{ formatNum(total.guias_total) }}</div>
                </div>
            </div>

            <section class="overflow-hidden rounded-lg bg-white shadow">
                <div class="border-b border-gray-200 px-3 py-2">
                    <h3 class="text-sm font-semibold text-gray-900">Resumen por razón social</h3>
                    <p class="text-[11px] text-gray-500">Importes separados por moneda para no sumar monedas distintas.</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-xs">
                        <thead class="bg-gray-50 text-[10px] uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="px-3 py-2 text-left">Razón social</th>
                                <th class="px-3 py-2 text-left">CUIT</th>
                                <th class="px-3 py-2 text-left">Moneda</th>
                                <th class="px-3 py-2 text-right">Facturas (#)</th>
                                <th class="px-3 py-2 text-right">Facturas ($)</th>
                                <th class="px-3 py-2 text-right">Guías (#)</th>
                                <th class="px-3 py-2 text-right">Guías ($)</th>
                                <th class="px-3 py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in resumenPorRazonSocial" :key="`${row.razon_social}-${row.cuit}-${row.moneda}`">
                                <td class="px-3 py-2 font-medium text-gray-900">{{ row.razon_social }}</td>
                                <td class="px-3 py-2 text-gray-600">{{ row.cuit || '-' }}</td>
                                <td class="px-3 py-2 text-gray-700">{{ row.moneda }}</td>
                                <td class="px-3 py-2 text-right">{{ row.facturas_cantidad }}</td>
                                <td class="px-3 py-2 text-right">{{ formatNum(row.facturas_total) }}</td>
                                <td class="px-3 py-2 text-right">{{ row.guias_cantidad }}</td>
                                <td class="px-3 py-2 text-right">{{ formatNum(row.guias_total) }}</td>
                                <td class="px-3 py-2 text-right font-semibold">{{ formatNum(row.total) }}</td>
                            </tr>
                            <tr v-if="!resumenPorRazonSocial?.length">
                                <td colspan="8" class="px-3 py-8 text-center text-gray-500">No hay facturas ni guías para esas fechas.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="overflow-hidden rounded-lg bg-white shadow">
                <div class="border-b border-gray-200 px-3 py-2"><h3 class="text-sm font-semibold text-gray-900">Comprobantes incluidos ({{ documentos?.length || 0 }})</h3></div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-xs">
                        <thead class="bg-gray-50 text-[10px] uppercase tracking-wide text-gray-500">
                            <tr><th class="px-3 py-2 text-left">Fecha</th><th class="px-3 py-2 text-left">Razón social</th><th class="px-3 py-2 text-left">CUIT</th><th class="px-3 py-2 text-left">Tipo</th><th class="px-3 py-2 text-left">Número</th><th class="px-3 py-2 text-right">Importe</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="(doc, idx) in documentos" :key="`${doc.tipo}-${doc.numero}-${idx}`">
                                <td class="px-3 py-2">{{ fecha(doc.fecha) }}</td><td class="px-3 py-2">{{ doc.razon_social }}</td><td class="px-3 py-2">{{ doc.cuit || '-' }}</td><td class="px-3 py-2">{{ doc.tipo }}</td><td class="px-3 py-2 font-mono">{{ doc.numero }}</td><td class="px-3 py-2 text-right">{{ doc.moneda }} {{ formatNum(doc.total) }}</td>
                            </tr>
                            <tr v-if="!documentos?.length"><td colspan="6" class="px-3 py-6 text-center text-gray-500">Sin comprobantes.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
