<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { formatFecha, formatNum } from '@/Utils/format.js';

const parsePv = (num) => {
    if (!num) return '-';
    const parts = String(num).split('-');
    return parts[0] ? String(parseInt(parts[0], 10)) : '-';
};
const parseNro = (num) => {
    if (!num) return '-';
    const parts = String(num).split('-');
    return parts[1] ? parts[1] : num;
};

const tipoLabel = (t) => {
    if (!t) return '-';
    const map = {
        '1': 'Factura A', '2': 'ND A', '3': 'NC A',
        '6': 'Factura B', '7': 'ND B', '8': 'NC B',
        '11': 'Factura C', '12': 'ND C', '13': 'NC C',
        '51': 'Factura M', '52': 'ND M', '53': 'NC M',
        'FA': 'Factura A', 'FB': 'Factura B', 'FC': 'Factura C',
        'FCA': 'Factura Crédito A', 'FCB': 'Factura Crédito B', 'FCC': 'Factura Crédito C',
        'NDA': 'ND A', 'NDB': 'ND B', 'NDC': 'ND C',
        'NCA': 'NC A', 'NCB': 'NC B', 'NCC': 'NC C',
        'FM': 'Factura M', 'NDM': 'ND M', 'NCM': 'NC M',
        'FACTURA_A': 'Factura A', 'FACTURA_B': 'Factura B', 'FACTURA_C': 'Factura C',
        'FACTURA_E': 'Factura E', 'FACTURA_M': 'Factura M',
        'FACTURA_CREDITO_A': 'Factura Crédito A', 'FACTURA_CREDITO_B': 'Factura Crédito B', 'FACTURA_CREDITO_C': 'Factura Crédito C',
        'NOTA_DEBITO_A': 'ND A', 'NOTA_DEBITO_B': 'ND B', 'NOTA_DEBITO_C': 'ND C',
        'NOTA_DEBITO_E': 'ND E', 'NOTA_DEBITO_M': 'ND M',
        'NOTA_CREDITO_A': 'NC A', 'NOTA_CREDITO_B': 'NC B', 'NOTA_CREDITO_C': 'NC C',
        'NOTA_CREDITO_E': 'NC E', 'NOTA_CREDITO_M': 'NC M',
    };
    return map[String(t).trim().toUpperCase()] || t;
};

defineProps({
    comprobante: Object,
    ordenesPago: Array,
    pagado: Number,
    saldo: Number,
});

</script>

<template>
    <AppLayout :title="`Comprobante proveedor #${comprobante.id}`">
        <Head :title="`Comprobante proveedor #${comprobante.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Comprobante proveedor #{{ comprobante.id }}</h2>
                    <div class="mt-1 text-sm text-gray-600">{{ comprobante.cuenta?.tercero?.razon_social || '-' }}</div>
                </div>
                <div class="flex items-center gap-2">
                    <a :href="route('compras.proveedores.comprobantes.print', comprobante.id)" target="_blank"><SecondaryButton>Imprimir / PDF</SecondaryButton></a>
                    <BackLink><SecondaryButton>Volver</SecondaryButton></BackLink>
                </div>
            </div>
        </template>

        <div class="max-w-5xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div class="bg-white shadow sm:rounded-lg p-4 grid grid-cols-1 sm:grid-cols-4 gap-4">
                <div><div class="text-xs text-gray-500">Tipo</div><div class="text-sm font-medium text-gray-900">{{ tipoLabel(comprobante.tipo) }}</div></div>
                <div><div class="text-xs text-gray-500">PV / Nro</div><div class="text-sm font-medium text-gray-900 font-mono">{{ parsePv(comprobante.numero) }} · {{ parseNro(comprobante.numero) }}</div></div>
                <div><div class="text-xs text-gray-500">Fecha / Vto</div><div class="text-sm font-medium text-gray-900">{{ formatFecha(comprobante.fecha_emision) }} · {{ formatFecha(comprobante.fecha_vencimiento) }}</div></div>
                <div><div class="text-xs text-gray-500">Subtotal</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(comprobante.subtotal) }}</div></div>
                <div><div class="text-xs text-gray-500">IVA</div><div class="text-sm font-medium text-green-700">$ {{ formatNum(comprobante.iva_total) }}</div></div>
                <div v-if="Number(comprobante.detalle?.neto_no_gravado || 0) > 0"><div class="text-xs text-gray-500">Neto no gravado</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(comprobante.detalle.neto_no_gravado) }}</div></div>
                <div v-if="Number(comprobante.detalle?.op_exentas || 0) > 0"><div class="text-xs text-gray-500">Op. exentas</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(comprobante.detalle.op_exentas) }}</div></div>
                <div><div class="text-xs text-gray-500">Tributos</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(comprobante.tributos_total) }}</div></div>
                <div><div class="text-xs text-gray-500">Total</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(comprobante.total) }}</div></div>
                <div><div class="text-xs text-gray-500">Pagado</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(pagado) }}</div></div>
                <div><div class="text-xs text-gray-500">Saldo</div><div class="text-sm font-medium text-gray-900">$ {{ formatNum(saldo) }}</div></div>
                <div><div class="text-xs text-gray-500">Obs.</div><div class="text-sm font-medium text-gray-900">{{ comprobante.observacion || '-' }}</div></div>
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-base font-semibold text-gray-900">Detalle fiscal</h3>
                <div class="mt-4 grid grid-cols-1 lg:grid-cols-3 gap-3 text-sm">
                    <div>
                        <div class="text-sm font-medium text-gray-900">IVA</div>
                        <div class="mt-3 space-y-2">
                            <div v-for="(item, index) in (comprobante.detalle?.iva_items || [])" :key="index" class="rounded border border-gray-200 px-3 py-2">
                                {{ item.alicuota }}% · Base {{ item.base_imponible }} · IVA {{ item.importe }}
                            </div>
                        </div>
                    </div>
                    <div>
                        <div class="text-sm font-medium text-gray-900">Percepciones / Combustible</div>
                        <div class="mt-3 space-y-2">
                            <div v-for="(item, index) in (comprobante.detalle?.percepciones || [])" :key="index" class="rounded border border-gray-200 px-3 py-2">
                                {{ item.concepto || 'Percepcion' }} · {{ item.importe }}
                            </div>
                            <div v-if="Number(comprobante.detalle?.combustible?.impuestos_combustible || 0) > 0" class="rounded border border-gray-200 px-3 py-2">
                                Impuestos combustible · {{ comprobante.detalle?.combustible?.impuestos_combustible }}
                            </div>
                            <div v-if="Number(comprobante.detalle?.combustible?.impuestos_combustible || 0) > 0" class="rounded border border-gray-200 px-3 py-2">
                                Impuesto acumulado al costo (55%) · {{ comprobante.detalle?.combustible?.impuestos_acumulados_combustible ?? (Number(comprobante.detalle?.combustible?.impuestos_combustible || 0) - Number(comprobante.detalle?.combustible?.pago_cuenta_combustible || 0)).toFixed(2) }}
                            </div>
                        </div>
                    </div>
                    <div>
                        <div class="text-sm font-medium text-gray-900">Retenciones informativas / Pago a cuenta</div>
                        <p class="text-xs text-gray-500">No reducen el saldo de esta factura. Las retenciones efectivamente aplicadas se registran en la orden de pago.</p>
                        <div class="mt-3 space-y-2">
                            <div v-for="(item, index) in (comprobante.detalle?.retenciones || [])" :key="index" class="rounded border border-gray-200 px-3 py-2">
                                {{ item.concepto || 'Retencion' }} · {{ item.importe }}
                            </div>
                            <div v-if="Number(comprobante.detalle?.combustible?.pago_cuenta_combustible || 0) > 0" class="rounded border border-gray-200 px-3 py-2">
                                Pago a cuenta combustible · {{ comprobante.detalle?.combustible?.pago_cuenta_combustible }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-6 border-b border-gray-200"><h3 class="text-base font-semibold text-gray-900">Ordenes de pago aplicadas</h3></div>
                <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200"><thead class="bg-gray-50"><tr><th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th><th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Medio</th><th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Aplicado a este comprobante</th><th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Obs.</th></tr></thead><tbody class="bg-white divide-y divide-gray-200"><tr v-for="o in ordenesPago" :key="o.id"><td class="px-6 py-4 text-sm text-gray-700">{{ formatFecha(o.fecha) }}</td><td class="px-6 py-4 text-sm text-gray-700">{{ o.medio || '-' }}</td><td class="px-6 py-4 text-sm text-gray-700">$ {{ formatNum(o.importe_aplicado) }}</td><td class="px-6 py-4 text-sm text-gray-700">{{ o.observacion || '-' }}</td></tr></tbody></table></div>
            </div>
        </div>
    </AppLayout>
</template>
