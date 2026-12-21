<script setup>
import { Head, useForm, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { computed, watch } from 'vue';
import { formatNum } from '@/Utils/format.js';

const props = defineProps({
    preRecibo: Object,
    mailPreferences: Object,
    receiptEmailAvailable: Boolean,
    empresasDestino: Array,
    empresaDestinoId: Number,
    comprobantesPendientes: Array,
    aplicacionesIniciales: Array,
    recibosCoincidentes: Array,
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.tt?.flash?.error || page.props.flash?.error || null);
const makeAplicaciones = () => (props.comprobantesPendientes || []).map((comprobante) => ({
    comprobante_id: comprobante.id,
    importe: Number((props.aplicacionesIniciales || []).find((ap) => Number(ap.comprobante_id) === Number(comprobante.id))?.importe || 0),
}));

const confirmForm = useForm({
    send_email: !!props.receiptEmailAvailable && props.mailPreferences?.auto_send_pre_receipts_default !== false,
    empresa_id: props.empresaDestinoId,
    aplicaciones: makeAplicaciones(),
});
const medioPagoLabel = (medio) => ({
    ef: 'Efectivo', efectivo: 'Efectivo', transf: 'Transferencia', transferencia: 'Transferencia',
    cheque: 'Cheque recibido', cheque_tercero: 'Cheque recibido', cheque_propio: 'Cheque propio',
})[String(medio || '').toLowerCase()] || medio || 'Otro';
const paymentForm = useForm({
    items: (props.preRecibo.items || []).map((item) => {
        const detalle = item.detalle || {};
        return {
            id: item.id,
            medio: ({ ef: 'efectivo', transf: 'transferencia', cheque: 'cheque_tercero' })[String(item.medio || '').toLowerCase()] || item.medio,
            importe: item.importe,
            moneda: item.moneda,
            cheque_tipo: detalle.tipo || (String(detalle.numero || '').startsWith('E') ? 'echeq' : 'fisico'),
            cheque_numero: detalle.numero || '',
            cheque_banco: detalle.banco || '',
            cheque_titular: detalle.titular || '',
            cheque_fecha_vencimiento: detalle.fecha_vencimiento || '',
            referencia: detalle.referencia || '',
        };
    }),
});
const vincularForm = useForm({ empresa_id: props.empresaDestinoId, recibo_id: '' });
const totalImputado = computed(() => (confirmForm.aplicaciones || []).reduce((total, aplicacion) => total + Number(aplicacion.importe || 0), 0));
const saldoACuenta = computed(() => Math.max(0, Number(props.preRecibo.total || 0) - totalImputado.value));
const formError = computed(() => Object.values({ ...paymentForm.errors, ...confirmForm.errors, ...vincularForm.errors }).find(Boolean) || null);

watch(() => props.empresaDestinoId, (empresaId) => {
    confirmForm.empresa_id = empresaId;
    confirmForm.aplicaciones = makeAplicaciones();
    vincularForm.empresa_id = empresaId;
});

const cambiarEmpresa = (empresaId) => {
    router.get(route('cobranzas.pre-recibos.show', props.preRecibo.id), { empresa_id: empresaId }, { preserveScroll: true, preserveState: true });
};

const payloadFormaPago = () => ({
    items: paymentForm.items.map((item) => ({
        id: item.id,
        medio: item.medio,
        cheque_tipo: item.cheque_tipo,
        cheque_numero: item.cheque_numero,
        cheque_banco: item.cheque_banco,
        cheque_titular: item.cheque_titular,
        cheque_fecha_vencimiento: item.cheque_fecha_vencimiento,
        referencia: item.referencia,
    })),
});

const guardarMediosPago = () => paymentForm.put(route('cobranzas.pre-recibos.items.update', props.preRecibo.id), {
    preserveScroll: true,
    onSuccess: () => paymentForm.defaults(),
});

const vincularRecibo = (recibo) => {
    if (paymentForm.isDirty || vincularForm.processing) return;
    if (!window.confirm(`¿Vincular el pre-recibo #${props.preRecibo.id} con el recibo #${recibo.numero_interno || recibo.id}? Se conservarán las aplicaciones actuales del recibo.`)) return;
    vincularForm.recibo_id = recibo.id;
    vincularForm.post(route('cobranzas.pre-recibos.vincular-recibo', props.preRecibo.id), { preserveScroll: true });
};

const confirmar = () => {
    confirmForm.transform((data) => ({
        ...data,
        aplicaciones: data.aplicaciones.filter((aplicacion) => Number(aplicacion.importe) > 0),
        ...payloadFormaPago(),
    })).post(route('cobranzas.pre-recibos.confirm', props.preRecibo.id));
};

const formatFecha = (value) => {
    if (!value) return '-';
    const d = new Date(String(value).slice(0, 10));
    const dd = String(d.getDate()).padStart(2, '0'); const mm = String(d.getMonth() + 1).padStart(2, '0'); const yyyy = d.getFullYear(); return `${dd}-${mm}-${yyyy}`;
};
</script>

<template>
    <AppLayout :title="`Cobranzas / Pre-recibo #${preRecibo.id}`">
        <Head :title="`Cobranzas / Pre-recibo #${preRecibo.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Cobranzas / Pre-recibo #{{ preRecibo.id }}</h2>
                    <div class="mt-1 text-sm text-gray-600">
                        {{ formatFecha(preRecibo.fecha) }} · {{ preRecibo.hoja_ruta?.deposito?.nombre || '-' }} · Estado: {{ preRecibo.estado }}
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 justify-end">
                    <a :href="route('cobranzas.pre-recibos.print', preRecibo.id)" target="_blank"><SecondaryButton>Imprimir / PDF</SecondaryButton></a>
                    <Link :href="route('cobranzas.recibos.index')"><SecondaryButton>Recibos</SecondaryButton></Link>
                    <BackLink><SecondaryButton>Volver</SecondaryButton></BackLink>
                    <label v-if="preRecibo.estado !== 'confirmado' && receiptEmailAvailable" class="flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" v-model="confirmForm.send_email" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                        Enviar recibo por email
                    </label>
                    <PrimaryButton v-if="preRecibo.estado !== 'confirmado'" :disabled="confirmForm.processing || totalImputado > Number(preRecibo.total) + 0.001" @click.prevent="confirmar">Confirmar</PrimaryButton>
                </div>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div v-if="flashSuccess" class="bg-green-50 border border-green-200 text-green-900 px-4 py-3 rounded">
                {{ flashSuccess }}
            </div>
            <div v-if="flashError || formError" class="bg-red-50 border border-red-200 text-red-900 px-4 py-3 rounded">
                {{ flashError || formError }}
            </div>

            <div v-if="preRecibo.estado !== 'confirmado'" class="bg-white shadow sm:rounded-lg p-4">
                <label class="block text-sm font-medium text-gray-700">Empresa donde registrar e imputar el recibo</label>
                <select :value="empresaDestinoId" class="mt-1 block w-full max-w-xl border-gray-300 rounded-md shadow-sm" @change="cambiarEmpresa(Number($event.target.value))">
                    <option v-for="empresa in empresasDestino || []" :key="empresa.id" :value="empresa.id">{{ empresa.nombre }}</option>
                </select>
                <p class="mt-1 text-xs text-gray-500">Pre-recibo generado por {{ preRecibo.empresa?.razon_social || 'otra empresa' }}. El recibo definitivo se contabilizará en la empresa seleccionada.</p>
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500">
                            <tr><th class="px-3 py-2">Comprobante pendiente</th><th class="px-3 py-2">Saldo</th><th class="px-3 py-2">Imputar</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr v-for="(comprobante, index) in comprobantesPendientes || []" :key="comprobante.id">
                                <td class="px-3 py-2">{{ comprobante.tipo }} #{{ comprobante.id }} · {{ formatFecha(comprobante.fecha) }}</td>
                                <td class="px-3 py-2">{{ comprobante.moneda }} {{ Number(comprobante.pendiente).toFixed(2) }}</td>
                                <td class="px-3 py-2"><input v-model.number="confirmForm.aplicaciones[index].importe" type="number" min="0" :max="comprobante.pendiente" step="0.01" class="w-36 rounded-md border-gray-300 text-sm" /></td>
                            </tr>
                            <tr v-if="!(comprobantesPendientes || []).length"><td colspan="3" class="px-3 py-3 text-center text-gray-500">No hay comprobantes pendientes en esta empresa.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="mt-3 flex justify-end gap-6 text-sm">
                    <span>Imputado: {{ preRecibo.moneda }} {{ totalImputado.toFixed(2) }}</span>
                    <span class="font-semibold">A cuenta: {{ preRecibo.moneda }} {{ saldoACuenta.toFixed(2) }}</span>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <div class="text-xs font-medium uppercase tracking-wide text-gray-500">Cliente</div>
                        <div class="mt-1 text-base font-semibold text-gray-900">{{ preRecibo.cuenta?.tercero?.razon_social || '-' }}</div>
                        <div class="text-xs text-gray-500">CUIT {{ preRecibo.cuenta?.tercero?.cuit || '-' }} · Cliente {{ preRecibo.cuenta?.numero_cliente || '-' }}</div>
                    </div>
                    <div class="rounded-lg border border-indigo-100 bg-indigo-50 px-4 py-3">
                        <div class="text-xs font-medium uppercase tracking-wide text-indigo-700">Importe del pre-recibo</div>
                        <div class="mt-1 text-2xl font-bold text-indigo-900">{{ preRecibo.moneda }} {{ formatNum(preRecibo.total) }}</div>
                        <div v-if="preRecibo.moneda !== 'ARS'" class="text-xs text-indigo-700">Cotización {{ preRecibo.cotizacion_ars }}</div>
                    </div>
                    <div>
                        <div class="text-xs font-medium uppercase tracking-wide text-gray-500">Origen</div>
                        <div class="mt-1 text-sm font-medium text-gray-900">{{ preRecibo.empresa?.razon_social || '-' }}</div>
                        <div class="text-xs text-gray-500">
                            <Link class="text-indigo-600 hover:text-indigo-800" :href="route('operacion.repartos.hojas.show', preRecibo.hoja_ruta_id)">Hoja #{{ preRecibo.hoja_ruta_id }}</Link>
                            · {{ formatFecha(preRecibo.fecha) }} · {{ preRecibo.hoja_ruta?.deposito?.nombre || 'Sin depósito' }}
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-3">
                    <div>
                        <h3 class="text-base font-semibold text-gray-900">Formas de pago recibidas</h3>
                        <p class="text-xs text-gray-500">Podés corregir el medio y los datos asociados antes de confirmar.</p>
                    </div>
                    <SecondaryButton v-if="preRecibo.estado === 'borrador'" :disabled="paymentForm.processing || confirmForm.processing" @click="guardarMediosPago">
                        {{ paymentForm.processing ? 'Guardando...' : 'Guardar formas de pago' }}
                    </SecondaryButton>
                </div>

                <div class="space-y-3 p-4">
                    <article v-for="(pago, index) in paymentForm.items" :key="pago.id" class="rounded-lg border border-gray-200 bg-gray-50 p-3 sm:p-4">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-[minmax(14rem,1fr),auto] sm:items-end">
                            <label class="block text-xs font-medium text-gray-600">Medio de pago
                                <select v-model="pago.medio" :disabled="preRecibo.estado !== 'borrador'" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                    <option value="efectivo">Efectivo</option>
                                    <option value="transferencia">Transferencia</option>
                                    <option value="cheque_tercero">Cheque recibido</option>
                                    <option value="cheque_propio">Cheque propio</option>
                                </select>
                            </label>
                            <div class="rounded-md bg-white px-3 py-2 text-right">
                                <div class="text-[10px] uppercase tracking-wide text-gray-500">Importe</div>
                                <div class="font-mono text-lg font-semibold text-gray-900">{{ pago.moneda }} {{ formatNum(pago.importe) }}</div>
                            </div>
                        </div>
                        <div v-if="['cheque_tercero', 'cheque_propio'].includes(pago.medio)" class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
                            <label class="text-xs text-gray-600">Tipo
                                <select v-model="pago.cheque_tipo" :disabled="preRecibo.estado !== 'borrador'" class="mt-1 block w-full rounded-md border-gray-300 text-sm"><option value="fisico">Cheque físico</option><option value="echeq">E-cheq</option></select>
                            </label>
                            <label class="text-xs text-gray-600">Número
                                <input v-model="pago.cheque_numero" :disabled="preRecibo.estado !== 'borrador'" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </label>
                            <label class="text-xs text-gray-600">Banco
                                <input v-model="pago.cheque_banco" :disabled="preRecibo.estado !== 'borrador'" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </label>
                            <label class="text-xs text-gray-600">Titular
                                <input v-model="pago.cheque_titular" :disabled="preRecibo.estado !== 'borrador'" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </label>
                            <label class="text-xs text-gray-600">Vencimiento
                                <input v-model="pago.cheque_fecha_vencimiento" :disabled="preRecibo.estado !== 'borrador'" type="date" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                            </label>
                        </div>
                        <label v-else-if="pago.medio === 'transferencia'" class="mt-3 block text-xs text-gray-600">Referencia de transferencia
                            <input v-model="pago.referencia" :disabled="preRecibo.estado !== 'borrador'" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
                        </label>
                        <div v-if="preRecibo.items[index]?.detalle?.foto_remito_firmado || preRecibo.items[index]?.detalle?.foto_comprobante_pago" class="mt-3 flex flex-wrap gap-3 border-t border-gray-200 pt-2">
                            <a v-if="preRecibo.items[index]?.detalle?.foto_remito_firmado" :href="'/storage/' + preRecibo.items[index].detalle.foto_remito_firmado" target="_blank" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Ver remito firmado</a>
                            <a v-if="preRecibo.items[index]?.detalle?.foto_comprobante_pago" :href="'/storage/' + preRecibo.items[index].detalle.foto_comprobante_pago" target="_blank" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Ver comprobante de pago</a>
                        </div>
                    </article>
                    <div v-if="!paymentForm.items.length" class="rounded-md border border-dashed border-gray-300 px-4 py-8 text-center text-sm text-gray-500">Este pre-recibo no tiene formas de pago cargadas.</div>
                </div>
            </div>

            <div v-if="preRecibo.recibo" class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-900">
                Este pre-recibo ya está vinculado al recibo #{{ preRecibo.recibo.numero_interno || preRecibo.recibo.id }}. Se conservaron las aplicaciones que tenía ese recibo.
            </div>
            <section v-else-if="preRecibo.estado === 'borrador' && (recibosCoincidentes || []).length" class="overflow-hidden rounded-lg border border-amber-200 bg-amber-50 shadow-sm">
                <div class="border-b border-amber-200 px-4 py-3">
                    <h3 class="text-sm font-semibold text-amber-950">Posible recibo duplicado</h3>
                    <p class="mt-1 text-xs text-amber-900">Encontramos recibos del mismo cliente, empresa destino, fecha, moneda, importe y formas de pago. Vinculá el correspondiente para evitar generar otro recibo.</p>
                    <p v-if="paymentForm.isDirty" class="mt-1 text-xs font-medium text-amber-900">Guardá primero los cambios de formas de pago para volver a comprobar coincidencias.</p>
                </div>
                <div class="divide-y divide-amber-100">
                    <div v-for="recibo in recibosCoincidentes" :key="recibo.id" class="flex flex-wrap items-center justify-between gap-3 bg-white px-4 py-3">
                        <div>
                            <div class="text-sm font-semibold text-gray-900">Recibo #{{ recibo.numero_interno || recibo.id }}</div>
                            <div class="text-xs text-gray-600">{{ formatFecha(recibo.fecha) }} · {{ recibo.moneda }} {{ formatNum(recibo.total) }}</div>
                        </div>
                        <PrimaryButton :disabled="vincularForm.processing || paymentForm.isDirty" @click="vincularRecibo(recibo)">
                            {{ vincularForm.processing ? 'Vinculando...' : 'Vincular pre-recibo' }}
                        </PrimaryButton>
                    </div>
                </div>
            </section>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-6 border-b border-gray-200">
                    <h3 class="text-base font-semibold text-gray-900">Aplicaciones</h3>
                </div>

                <div class="space-y-3 p-4 sm:hidden">
                    <div v-for="ap in (preRecibo.aplicaciones || [])" :key="ap.id" class="rounded-lg border border-gray-200 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-semibold text-gray-900">{{ ap.modo }}</div>
                                <div class="text-xs text-gray-500">{{ ap.comprobante_id ? ('#' + ap.comprobante_id) : '-' }}</div>
                            </div>
                            <div class="text-sm font-medium text-gray-900">{{ ap.moneda }} {{ ap.importe }}</div>
                        </div>
                        <div class="mt-2 text-xs text-gray-500">Cotizacion: {{ ap.moneda === 'ARS' ? '-' : ap.cotizacion_ars }}</div>
                    </div>
                </div>

                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Modo</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Comprobante</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Importe</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Cotizacion</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="ap in (preRecibo.aplicaciones || [])" :key="ap.id">
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ ap.modo }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ ap.comprobante_id ? ('#' + ap.comprobante_id) : '-' }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ ap.moneda }} {{ ap.importe }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ ap.moneda === 'ARS' ? '-' : ap.cotizacion_ars }}</td>
                            </tr>

                            <tr v-if="!(preRecibo.aplicaciones || []).length">
                                <td colspan="4" class="px-6 py-4 text-center text-sm text-gray-500">Sin aplicaciones.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
