<script setup>
import { Head, useForm, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { computed, watch } from 'vue';

const props = defineProps({
    preRecibo: Object,
    mailPreferences: Object,
    receiptEmailAvailable: Boolean,
    empresasDestino: Array,
    empresaDestinoId: Number,
    comprobantesPendientes: Array,
    aplicacionesIniciales: Array,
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
const totalImputado = computed(() => (confirmForm.aplicaciones || []).reduce((total, aplicacion) => total + Number(aplicacion.importe || 0), 0));
const saldoACuenta = computed(() => Math.max(0, Number(props.preRecibo.total || 0) - totalImputado.value));
const formError = computed(() => Object.values(confirmForm.errors).find(Boolean) || null);

watch(() => props.empresaDestinoId, (empresaId) => {
    confirmForm.empresa_id = empresaId;
    confirmForm.aplicaciones = makeAplicaciones();
});

const cambiarEmpresa = (empresaId) => {
    router.get(route('cobranzas.pre-recibos.show', props.preRecibo.id), { empresa_id: empresaId }, { preserveScroll: true, preserveState: true });
};

const confirmar = () => {
    confirmForm.transform((data) => ({
        ...data,
        aplicaciones: data.aplicaciones.filter((aplicacion) => Number(aplicacion.importe) > 0),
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
                        <div class="text-xs text-gray-500">Cuenta</div>
                        <div class="text-sm font-medium text-gray-900">{{ preRecibo.cuenta?.tercero?.razon_social || '-' }}</div>
                        <div class="text-xs text-gray-500">CUIT {{ preRecibo.cuenta?.tercero?.cuit || '-' }} · Nro {{ preRecibo.cuenta?.numero_cliente || '-' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500">Total</div>
                        <div class="text-sm font-medium text-gray-900">{{ preRecibo.moneda }} {{ preRecibo.total }}</div>
                        <div v-if="preRecibo.moneda !== 'ARS'" class="text-xs text-gray-500">Cotizacion {{ preRecibo.cotizacion_ars }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500">Hoja</div>
                        <div class="text-sm font-medium text-gray-900">
                            <Link class="text-indigo-600 hover:text-indigo-800" :href="route('operacion.repartos.hojas.show', preRecibo.hoja_ruta_id)">Hoja #{{ preRecibo.hoja_ruta_id }}</Link>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-6 border-b border-gray-200">
                    <h3 class="text-base font-semibold text-gray-900">Items de cobro</h3>
                </div>

                <div class="space-y-3 p-4 sm:hidden">
                    <div v-for="it in (preRecibo.items || [])" :key="it.id" class="rounded-lg border border-gray-200 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-semibold text-gray-900">{{ it.medio }}</div>
                                <div class="text-xs text-gray-500">{{ it.moneda }} {{ it.importe }}</div>
                            </div>
                            <div class="text-xs text-gray-500">{{ it.moneda === 'ARS' ? '-' : it.cotizacion_ars }}</div>
                        </div>
                        <template v-if="it.detalle?.foto_remito_firmado">
                            <a :href="'/storage/' + it.detalle.foto_remito_firmado" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-800 underline block mt-2">Ver remito firmado</a>
                        </template>
                        <template v-if="it.detalle?.foto_comprobante_pago">
                            <a :href="'/storage/' + it.detalle.foto_comprobante_pago" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-800 underline block">Ver comprobante pago</a>
                        </template>
                        <pre class="mt-3 text-xs bg-gray-50 border border-gray-200 rounded p-2 overflow-auto whitespace-pre-wrap">{{ it.detalle ? JSON.stringify(it.detalle, null, 2) : '' }}</pre>
                    </div>
                </div>

                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Medio</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Importe</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Cotizacion</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Detalle</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="it in (preRecibo.items || [])" :key="it.id">
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ it.medio }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ it.moneda }} {{ it.importe }}</td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ it.moneda === 'ARS' ? '-' : it.cotizacion_ars }}</td>
                                <td class="px-6 py-4 text-sm text-gray-700">
                                    <template v-if="it.detalle?.foto_remito_firmado">
                                        <a :href="'/storage/' + it.detalle.foto_remito_firmado" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-800 underline block">Ver remito firmado</a>
                                    </template>
                                    <template v-if="it.detalle?.foto_comprobante_pago">
                                        <a :href="'/storage/' + it.detalle.foto_comprobante_pago" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-800 underline block">Ver comprobante pago</a>
                                    </template>
                                    <pre v-if="it.detalle" class="text-xs bg-gray-50 border border-gray-200 rounded p-2 overflow-auto mt-1">{{ JSON.stringify(it.detalle, null, 2) }}</pre>
                                </td>
                            </tr>

                            <tr v-if="!(preRecibo.items || []).length">
                                <td colspan="4" class="px-6 py-4 text-center text-sm text-gray-500">Sin items.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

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
