<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { nextTick, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { formatFecha } from '@/Utils/format.js';

const props = defineProps({
    comprobante: Object,
    returnTo: String,
    arcaMotivo: String,
    cuentas: Array,
    creditSummary: Object,
    motivoOptions: Array,
    arcaTipoOpciones: Array,
    fechaMaximaNotaCredito: String,
});

const notaCreditoForm = useForm({
    motivo_tipo: 'devolucion_parcial',
    motivo_detalle: '',
    importe: '',
    fecha: props.fechaMaximaNotaCredito || new Date().toISOString().slice(0, 10),
});
const notaDebitoForm = useForm({ motivo: '', importe: '' });
const autorizarForm = useForm({ tipo: '' });
const cuentaForm = useForm({ facturar_cuenta_id: '', motivo: '' });
const editandoCliente = ref(false);

const submitCuenta = () => {
    cuentaForm.put(route('operacion.comprobantes.update', props.comprobante.id), { preserveScroll: true, onSuccess: () => { editandoCliente.value = false; } });
};

const imprimir = () => window.open(route('operacion.comprobantes.print', props.comprobante.id), '_blank');
const anular = () => {
    if (!window.confirm('Se anulara el comprobante y se revertiran sus movimientos. Continuar?')) return;
    router.post(route('operacion.comprobantes.anular', props.comprobante.id), {}, { preserveScroll: true });
};

const generarNotaCredito = () => {
    notaCreditoForm.post(route('operacion.comprobantes.nota-credito', props.comprobante.id), { preserveScroll: true });
};

const generarNotaDebito = () => {
    notaDebitoForm.post(route('operacion.comprobantes.nota-debito', props.comprobante.id), { preserveScroll: true });
};

const autorizarArca = () => {
    const tipo = autorizarForm.tipo || props.comprobante.comprobante_origen?.arca_tipo_cbte || props.arcaTipoOpciones?.[0]?.code || 'FC';
    autorizarForm.tipo = tipo;
    autorizarForm.post(route('operacion.comprobantes.autorizar-arca', props.comprobante.id), { preserveScroll: true });
};

if (props.arcaTipoOpciones?.length) {
    autorizarForm.tipo = props.arcaTipoOpciones[0].code;
}

const recepcionErrorLabels = {
    bultos: 'Bultos',
    palets: 'Palets',
    roturas: 'Roturas',
    bultos_abiertos: 'Bultos abiertos',
};
const formatRecepcionErrores = (errores) => (errores || []).map((e) => recepcionErrorLabels[e] || e).join(', ');

const arcaTipoLabel = (arca_tipo_cbte) => {
    const map = {
        '01': 'Factura A', '02': 'Nota debito A', '03': 'Nota credito A',
        '06': 'Factura B', '07': 'Nota debito B', '08': 'Nota credito B',
        '11': 'Factura C', '12': 'Nota debito C', '13': 'Nota credito C',
        '15': 'Factura E', '16': 'Nota debito E', '17': 'Nota credito E',
        '51': 'Factura M', '52': 'Nota debito M', '53': 'Nota credito M',
    };
    return map[String(arca_tipo_cbte)] || null;
};
const tipoLabel = (tipo, comprobante) => {
    const c = comprobante || props.comprobante;
    if (c?.arca_tipo_cbte) {
        const arc = arcaTipoLabel(c.arca_tipo_cbte);
        if (arc) return arc;
    }
    const map = {
        guia_envio: 'Guia no fiscal',
        factura_interna: 'Factura',
        nota_credito_interna: 'Nota de credito',
        nota_debito_interna: 'Nota de debito',
        nota_debito_manual: 'Nota de debito',
        nota_credito_manual: 'Nota de credito manual',
        factura_a: 'Factura A',
        factura_b: 'Factura B',
        factura_c: 'Factura C',
        factura_e: 'Factura E',
        factura_m: 'Factura M',
        factura_credito_a: 'Factura Crédito A',
        factura_credito_b: 'Factura Crédito B',
        factura_credito_c: 'Factura Crédito C',
        nota_debito_a: 'Nota de Débito A',
        nota_debito_b: 'Nota de Débito B',
        nota_debito_c: 'Nota de Débito C',
        nota_debito_e: 'Nota de Débito E',
        nota_debito_m: 'Nota de Débito M',
        nota_credito_a: 'Nota de Crédito A',
        nota_credito_b: 'Nota de Crédito B',
        nota_credito_c: 'Nota de Crédito C',
        nota_credito_e: 'Nota de Crédito E',
        nota_credito_m: 'Nota de Crédito M',
    };
    return map[tipo] || tipo || '-';
};

const cotizacion = props.comprobante?.detalle_facturacion?.calculo?.cotizacion || props.comprobante?.detalle_facturacion?.cotizacion || null;

onMounted(async () => {
    if (window.location.hash === '#nota-credito') {
        await nextTick();
        document.getElementById('nota-credito')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
});
</script>

<template>
    <AppLayout :title="`Comprobante #${comprobante.id}`">
        <Head :title="`Comprobante #${comprobante.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Comprobante #{{ comprobante.id }}</h2>
                    <div class="mt-1 text-sm text-gray-600">{{ tipoLabel(comprobante.tipo, comprobante) }} · {{ comprobante.estado }}</div>
                </div>
                <div class="flex flex-wrap items-center gap-2 justify-end">
                    <SecondaryButton @click="imprimir">Imprimir / PDF</SecondaryButton>
                    <div v-if="comprobante.tipo === 'factura_interna' && !comprobante.arca_cae && arcaTipoOpciones?.length" class="flex items-center gap-2">
                        <select v-model="autorizarForm.tipo" class="rounded-md border-gray-300 text-xs shadow-sm" aria-label="Tipo comprobante ARCA">
                            <option v-for="tipo in arcaTipoOpciones" :key="tipo.code" :value="tipo.code">{{ tipo.label }}</option>
                        </select>
                        <PrimaryButton :disabled="autorizarForm.processing" @click="autorizarArca">Reintentar ARCA</PrimaryButton>
                    </div>
                    <PrimaryButton v-if="['nota_credito_interna', 'nota_debito_interna'].includes(comprobante.tipo) && !comprobante.arca_cae && comprobante.comprobante_origen?.arca_tipo_cbte" :disabled="autorizarForm.processing" @click="autorizarArca">Autorizar ARCA</PrimaryButton>
                    <PrimaryButton v-if="comprobante.estado === 'emitida' && !comprobante.arca_cae" @click="anular">Anular</PrimaryButton>
                    <Link :href="returnTo || route('operacion.comprobantes.index')"><SecondaryButton>Volver</SecondaryButton></Link>
                </div>
            </div>
        </template>

        <div class="max-w-5xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div v-if="comprobante.requiere_autorizacion_arca && !comprobante.arca_cae" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <div class="font-semibold">Pendiente de autorización ARCA</div>
                <div v-if="arcaMotivo" class="mt-1"><strong>Causa del rechazo:</strong> {{ arcaMotivo }}</div>
            </div>
            <div class="bg-white shadow sm:rounded-lg p-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <div class="text-xs uppercase tracking-wider text-gray-500">Empresa</div>
                    <div class="mt-1 text-sm text-gray-900">{{ comprobante.empresa?.razon_social || '-' }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wider text-gray-500">Deposito</div>
                    <div class="mt-1 text-sm text-gray-900">{{ comprobante.deposito?.nombre || '-' }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wider text-gray-500">Facturar a</div>
                    <div class="mt-1 text-sm text-gray-900">{{ comprobante.facturar_cuenta?.tercero?.razon_social || '-' }}
                        <button v-if="!editandoCliente && comprobante.arca_resultado === 'importado'" class="ml-2 text-xs text-indigo-600 hover:text-indigo-800" @click="editandoCliente = true; cuentaForm.facturar_cuenta_id = String(comprobante.facturar_cuenta_id || '')">[Cambiar]</button>
                    </div>
                    <div v-if="editandoCliente" class="mt-2 space-y-2">
                        <select v-model="cuentaForm.facturar_cuenta_id" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                            <option value="">Seleccionar cliente...</option>
                            <option v-for="c in cuentas" :key="c.id" :value="String(c.id)">{{ c.tercero?.razon_social || '?' }} ({{ c.tercero?.cuit || '?' }})</option>
                        </select>
                        <div class="flex gap-2">
                            <PrimaryButton class="!text-xs" :disabled="cuentaForm.processing || !cuentaForm.facturar_cuenta_id" @click="submitCuenta">Guardar</PrimaryButton>
                            <SecondaryButton class="!text-xs" @click="editandoCliente = false">Cancelar</SecondaryButton>
                        </div>
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wider text-gray-500">Entrega</div>
                    <div class="mt-1 text-sm text-gray-900">{{ comprobante.entrega_cuenta?.tercero?.razon_social || '-' }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wider text-gray-500">Fecha</div>
                    <div class="mt-1 text-sm text-gray-900">{{ formatFecha(comprobante.fecha_emision) }}</div>
                </div>
                <div v-if="comprobante.arca_cae">
                    <div class="text-xs uppercase tracking-wider text-gray-500">Comprobante ARCA</div>
                    <div class="mt-1 text-sm font-mono text-gray-900">{{ comprobante.arca_tipo_cbte || comprobante.tipo }} · {{ String(parseInt(comprobante.arca_punto_venta || 0)) + '-' + String(comprobante.arca_numero || 0).padStart(8,'0') }} · CAE: {{ comprobante.arca_cae }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wider text-gray-500">Total</div>
                    <div class="mt-1 text-sm text-gray-900">{{ comprobante.moneda }} {{ comprobante.total }}</div>
                </div>
                <div v-if="cotizacion && comprobante.moneda !== 'ARS'">
                    <div class="text-xs uppercase tracking-wider text-gray-500">Cotizacion usada</div>
                    <div class="mt-1 text-sm text-gray-900">1 {{ comprobante.moneda }} = {{ cotizacion.tasa_ars }} ARS</div>
                </div>
                <div v-if="comprobante.iva_total > 0 || comprobante.subtotal > 0" class="border-t border-gray-200 pt-3 mt-1 col-span-2">
                    <div class="text-xs uppercase tracking-wider text-gray-500 mb-1">Desglose</div>
                    <div class="text-sm text-gray-900">Subtotal: {{ comprobante.moneda }} {{ comprobante.subtotal }}</div>
                    <div class="text-sm text-gray-900">IVA: {{ comprobante.moneda }} {{ comprobante.iva_total }}</div>
                    <div v-if="comprobante.tributos_total > 0" class="text-sm text-gray-900">Tributos: {{ comprobante.moneda }} {{ comprobante.tributos_total }}</div>
                    <div class="text-sm font-semibold text-gray-900">Total: {{ comprobante.moneda }} {{ comprobante.total }}</div>
                </div>
                <div v-if="comprobante.comprobante_origen">
                    <div class="text-xs uppercase tracking-wider text-gray-500">Comprobante origen</div>
                    <div class="mt-1 text-sm text-gray-900">
                        <Link :href="route('operacion.comprobantes.show', comprobante.comprobante_origen.id)" class="text-indigo-600 hover:text-indigo-800">
                            #{{ comprobante.comprobante_origen.id }}
                        </Link>
                    </div>
                </div>
                <div v-if="comprobante.motivo">
                    <div class="text-xs uppercase tracking-wider text-gray-500">Motivo</div>
                    <div class="mt-1 text-sm text-gray-900">{{ comprobante.motivo }}</div>
                </div>
            </div>

            <div v-if="comprobante.detalle_facturacion?.errores_recepcion?.length || comprobante.detalle_facturacion?.observacion_recepcion" class="bg-red-50 border border-red-200 rounded-lg p-4">
                <h3 class="text-sm font-semibold text-red-900">Errores de recepcion</h3>
                <p class="mt-1 text-sm text-red-800">{{ comprobante.detalle_facturacion.observacion_recepcion }}</p>
                <ul v-if="comprobante.detalle_facturacion?.errores_recepcion?.length" class="mt-2 space-y-1 text-xs text-red-800">
                    <li v-for="e in comprobante.detalle_facturacion.errores_recepcion" :key="e.pedido_id">
                        Pedido #{{ e.pedido_id }} (remito {{ e.remito_numero || '-' }}): {{ formatRecepcionErrores(e.errores) }}
                        <span v-if="e.observacion"> · {{ e.observacion }}</span>
                    </li>
                </ul>
            </div>

            <div v-if="comprobante.tipo === 'factura_interna' && comprobante.arca_cae" id="nota-credito" class="scroll-mt-24 bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-base font-semibold text-gray-900">Nota de credito</h3>
                <p class="mt-1 text-sm text-gray-600">Genera una nota de credito vinculada a esta factura fiscal. Queda auditada.</p>
                <div class="mt-3 grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
                    <div>
                        <div class="text-xs uppercase tracking-wider text-gray-500">Total factura</div>
                        <div class="mt-1 text-gray-900">{{ comprobante.moneda }} {{ creditSummary?.total_origen }}</div>
                    </div>
                    <div>
                        <div class="text-xs uppercase tracking-wider text-gray-500">NC emitidas</div>
                        <div class="mt-1 text-gray-900">{{ comprobante.moneda }} {{ creditSummary?.credito_emitido }}</div>
                    </div>
                    <div>
                        <div class="text-xs uppercase tracking-wider text-gray-500">Saldo acreditable</div>
                        <div class="mt-1 text-gray-900">{{ comprobante.moneda }} {{ creditSummary?.saldo_acreditable }}</div>
                    </div>
                </div>
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-5 gap-3">
                    <select v-model="notaCreditoForm.motivo_tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-sm">
                        <option v-for="o in motivoOptions || []" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                    <div>
                        <input
                            v-model="notaCreditoForm.fecha"
                            type="date"
                            :min="String(comprobante.fecha_emision || '').slice(0, 10)"
                            :max="fechaMaximaNotaCredito"
                            class="block w-full border-gray-300 rounded-md shadow-sm text-sm"
                            aria-label="Fecha de emisión de la nota de crédito"
                        />
                        <p class="mt-1 text-[10px] text-gray-500">Máxima: {{ formatFecha(fechaMaximaNotaCredito) }}</p>
                    </div>
                    <input v-model="notaCreditoForm.motivo_detalle" type="text" class="block w-full border-gray-300 rounded-md shadow-sm text-sm sm:col-span-2" placeholder="Detalle adicional (opcional)" />
                    <input v-model="notaCreditoForm.importe" type="number" min="0.01" step="0.01" class="block w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Importe" />
                </div>
                <div class="mt-4 flex flex-col sm:flex-row gap-3">
                    <PrimaryButton :disabled="notaCreditoForm.processing || !notaCreditoForm.motivo_tipo || !notaCreditoForm.importe || Number(creditSummary?.saldo_acreditable || 0) <= 0" @click="generarNotaCredito">Generar NC</PrimaryButton>
                </div>
                <div v-if="notaCreditoForm.errors.motivo_tipo" class="mt-2 text-sm text-red-600">{{ notaCreditoForm.errors.motivo_tipo }}</div>
                <div v-if="notaCreditoForm.errors.motivo_detalle" class="mt-2 text-sm text-red-600">{{ notaCreditoForm.errors.motivo_detalle }}</div>
                <div v-if="notaCreditoForm.errors.importe" class="mt-2 text-sm text-red-600">{{ notaCreditoForm.errors.importe }}</div>
                <div v-if="notaCreditoForm.errors.fecha" class="mt-2 text-sm text-red-600">{{ notaCreditoForm.errors.fecha }}</div>
            </div>

            <div v-if="comprobante.tipo === 'factura_interna' && comprobante.arca_cae" class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-base font-semibold text-gray-900">Nota de debito fiscal</h3>
                <p class="mt-1 text-sm text-gray-600">Genera una nota de debito fiscal vinculada a esta factura.</p>
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <input v-model="notaDebitoForm.motivo" type="text" class="block w-full border-gray-300 rounded-md shadow-sm text-sm sm:col-span-2" placeholder="Motivo" />
                    <div>
                        <label class="mb-1 block text-xs text-gray-600">Importe total (IVA incluido)</label>
                        <input v-model="notaDebitoForm.importe" type="number" min="0.01" step="0.01" class="block w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Importe total" />
                    </div>
                </div>
                <div class="mt-4 flex flex-col sm:flex-row gap-3">
                    <PrimaryButton :disabled="notaDebitoForm.processing || !notaDebitoForm.motivo || !notaDebitoForm.importe" @click="generarNotaDebito">Generar ND</PrimaryButton>
                </div>
                <div v-if="notaDebitoForm.errors.motivo" class="mt-2 text-sm text-red-600">{{ notaDebitoForm.errors.motivo }}</div>
                <div v-if="notaDebitoForm.errors.importe" class="mt-2 text-sm text-red-600">{{ notaDebitoForm.errors.importe }}</div>
            </div>

            <div v-if="(comprobante.notas_credito || []).length" class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-base font-semibold text-gray-900">Notas de credito relacionadas</h3>
                <div class="mt-4 space-y-2">
                    <div v-for="nc in comprobante.notas_credito" :key="nc.id" class="flex items-center justify-between rounded border border-gray-200 px-4 py-3">
                        <div class="text-sm text-gray-700">
                            <Link :href="route('operacion.comprobantes.show', nc.id)" class="text-indigo-600 hover:text-indigo-800">#{{ nc.id }}</Link>
                            · {{ tipoLabel(nc.tipo, nc) }} · {{ nc.estado }} · {{ nc.moneda }} {{ nc.total }}
                        </div>
                        <div class="text-xs text-gray-500 text-right">
                            <div>{{ nc.arca_cae ? 'CAE ' + nc.arca_cae : 'Pendiente ARCA' }}</div>
                            <div>{{ String(nc.created_at || '').replace('T', ' ').slice(0, 19) }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-base font-semibold text-gray-900">Detalle de pedidos</h3>
                <div class="mt-4 space-y-3 sm:hidden">
                    <div v-for="p in comprobante.pedidos || []" :key="p.id" class="rounded-lg border border-gray-200 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-semibold text-gray-900">Pedido #{{ p.id }}</div>
                                <div class="text-xs text-gray-500">Bultos {{ p.bultos }} · Palets {{ p.palets }}</div>
                            </div>
                            <div class="text-sm font-medium text-gray-900">{{ p.valor_declarado }}</div>
                        </div>
                        <div class="mt-3 grid grid-cols-1 gap-3 text-sm">
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Remitente</div>
                                <div class="font-medium text-gray-900">{{ p.remitente?.razon_social || '-' }}</div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Destinatario</div>
                                <div class="font-medium text-gray-900">{{ p.destinatario?.razon_social || '-' }}</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="mt-4 hidden sm:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Pedido</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Remitente</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Destinatario</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Bultos</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Palets</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Valor</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="p in comprobante.pedidos || []" :key="p.id">
                                <td class="px-4 py-2 text-sm text-gray-900">#{{ p.id }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ p.remitente?.razon_social || '-' }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ p.destinatario?.razon_social || '-' }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ p.bultos }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ p.palets }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ p.valor_declarado }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </AppLayout>
</template>
