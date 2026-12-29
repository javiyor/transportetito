<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import DialogModal from '@/Components/DialogModal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { formatNum } from '@/Utils/format.js';

const props = defineProps({
    cuenta: Object,
    movimientos: Array,
    comprobantes: Array,
    ordenesPago: Array,
    chequesDisponibles: Array,
    saldoTotal: Number,
    bancos: Array,
});

const mostrarOrdenesPago = ref(false);
const mostrarMovimientos = ref(false);

// Cheque propio debe quedar ligado a un banco/cuenta propia real.
const bancosChequePropio = computed(() => (props.bancos || []).filter((b) => !!b.es_propio));

const form = useForm({
    fecha: new Date().toISOString().slice(0, 10),
    moneda: 'ARS',
    comprobante_ids: [],
    retenciones: [],
    items: [
        { medio: 'efectivo', importe: '', moneda: 'ARS', banco_id: '', cheque_numero: '', cheque_banco_id: '', cheque_tipo: 'fisico', cheque_vencimiento: '', cheque_id: '' },
    ],
    observacion: '',
});

const totalPago = computed(() => {
    return form.items.reduce((sum, item) => sum + (parseFloat(item.importe) || 0), 0);
});
const totalRetenciones = computed(() => form.retenciones.reduce((sum, item) => sum + (parseFloat(item.importe) || 0), 0));
const totalAplicado = computed(() => totalPago.value + totalRetenciones.value);

const comprobantesPorId = computed(() => {
    const map = {};
    (props.comprobantes || []).forEach(c => { map[c.id] = c; });
    return map;
});

const comprobantesPendientes = computed(() => {
    return (props.comprobantes || []).filter(c => Math.abs(parseFloat(c.saldo_pendiente) || 0) > 0.005);
});

const selectedComprobantesTotal = computed(() => {
    return (form.comprobante_ids || []).reduce((sum, id) => {
        const c = comprobantesPorId.value[id];
        return sum + (c ? parseFloat(c.saldo_pendiente) : 0);
    }, 0);
});

const agregarItem = () => {
    form.items.push({ medio: 'efectivo', importe: '', moneda: form.moneda, banco_id: '', cheque_numero: '', cheque_banco_id: '', cheque_tipo: 'fisico', cheque_vencimiento: '', cheque_id: '' });
};

const quitarItem = (idx) => {
    if (form.items.length > 1) form.items.splice(idx, 1);
};

const agregarRetencion = () => form.retenciones.push({ concepto: 'iva', importe: '' });
const quitarRetencion = (idx) => form.retenciones.splice(idx, 1);

const esChequeTercero = (medio) => medio === 'cheque_tercero';
const esChequePropio = (medio) => medio === 'cheque_propio';

const comprobanteIdsErrors = computed(() => {
    return Object.entries(form.errors || {})
        .filter(([key]) => key.startsWith('comprobante_ids'))
        .map(([, msg]) => msg);
});

const submit = () => {
    if (totalRetenciones.value > 0 && !form.comprobante_ids?.length) {
        alert('Seleccioná al menos una factura pendiente para aplicar las retenciones.');
        return;
    }

    if (!form.comprobante_ids?.length) {
        if (!confirm('No seleccionaste comprobantes a pagar. ¿Emitir orden de pago igual?')) return;
    } else if (selectedComprobantesTotal.value === 0 && totalRetenciones.value === 0) {
        if (!confirm('Los comprobantes seleccionados se cancelan entre si (total=0). ¿Confirmar compensación?')) return;
    } else if (selectedComprobantesTotal.value < 0) {
        if (!confirm('El total seleccionado es negativo (créditos mayores a facturas). Se aplicarán parcialmente los créditos. ¿Confirmar?')) return;
    }

    // Normalizar IDs a string y descartar ítems de pago vacíos
    form.transform((data) => ({
        ...data,
        comprobante_ids: (data.comprobante_ids || []).map(id => String(id)),
        items: (data.items || []).filter(i => i.importe !== '' && i.importe !== null && parseFloat(i.importe) > 0),
        retenciones: (data.retenciones || []).filter(i => i.importe !== '' && i.importe !== null && parseFloat(i.importe) > 0),
    }));

    console.log('Enviando OP', form.data());
    form.post(route('compras.proveedores.ctacte.ordenes-pago.store', props.cuenta.id), {
        preserveScroll: true,
        onError: (errors) => {
            console.error('OP store error', errors);
        },
        onFinish: () => {
            console.log('OP store finish', form.errors);
        },
    });
};

const eliminarOrdenPago = (o) => {
    if (!confirm(`¿Eliminar orden de pago #${o.id}? Esta acción no se puede deshacer.`)) return;
    router.delete(route('compras.proveedores.ordenes-pago.destroy', o.id), { preserveScroll: true });
};

const anularOPForm = useForm({ motivo: '' });
const anularOPId = ref(null);

const abrirAnularOP = (o) => {
    anularOPId.value = o.id;
    anularOPForm.motivo = '';
    anularOPForm.clearErrors();
};

const confirmarAnularOP = () => {
    anularOPForm.post(route('compras.proveedores.ordenes-pago.anular', anularOPId.value), {
        preserveScroll: true,
        onSuccess: () => { anularOPId.value = null; },
    });
};

const ajusteForm = useForm({ tipo: 'ajuste_debito', fecha: new Date().toISOString().slice(0, 10), moneda: 'ARS', importe: '', observacion: '' });
const notaForm = useForm({ tipo: 'nota_debito_manual', fecha: new Date().toISOString().slice(0, 10), moneda: 'ARS', importe: '', motivo: '' });

const submitAjuste = () => ajusteForm.post(route('compras.proveedores.ctacte.ajustes.store', props.cuenta.id), { preserveScroll: true });
const submitNota = () => notaForm.post(route('compras.proveedores.ctacte.notas.store', props.cuenta.id), { preserveScroll: true });

const formatFecha = (value) => {
    if (!value) return '-';
    const d = new Date(String(value).slice(0, 10));
    const dd = String(d.getDate()).padStart(2, '0'); const mm = String(d.getMonth() + 1).padStart(2, '0'); const yyyy = d.getFullYear(); return `${dd}-${mm}-${yyyy}`;
};

const chequesFiltrados = (itemActual) => {
    const usadoIds = form.items
        .filter(i => i !== itemActual && i.medio === 'cheque_tercero' && i.cheque_id)
        .map(i => Number(i.cheque_id));
    const chequeActualId = Number(itemActual.cheque_id || 0);
    return (props.chequesDisponibles || [])
        .filter((cheque) => cheque.moneda === form.moneda)
        .filter(ch => !usadoIds.includes(Number(ch.id)) || Number(ch.id) === chequeActualId);
};

const cambiarMedio = (item, medio) => {
    item.medio = medio;
    if (medio !== 'cheque_tercero') {
        item.cheque_id = '';
    }
};

watch(() => form.moneda, (moneda) => {
    form.items.forEach((item) => {
        const chequeSeleccionado = (props.chequesDisponibles || []).find((cheque) => Number(cheque.id) === Number(item.cheque_id));
        if (item.medio === 'cheque_tercero' && chequeSeleccionado && chequeSeleccionado.moneda !== moneda) {
            item.cheque_id = '';
            item.importe = '';
        }
        item.moneda = moneda;
    });
});

const seleccionarChequeTercero = (item, chequeId) => {
    item.cheque_id = chequeId ? Number(chequeId) : '';
    const cheque = (props.chequesDisponibles || []).find((disponible) => Number(disponible.id) === Number(chequeId));
    if (cheque) {
        item.importe = Number(cheque.importe);
        item.moneda = cheque.moneda || form.moneda;
    }
};

const esNotaCredito = (c) => {
    const t = String(c.tipo || '').toLowerCase();
    return t.startsWith('nc') || t.startsWith('nota_credito') || t.startsWith('ajuste_credito');
};

const claseMonto = (c, base = 'text-gray-900') => {
    if (c.is_credit) return 'text-green-600';
    if (esNotaCredito(c)) return 'text-red-600';
    return base;
};

const totalConSigno = (c) => {
    const t = parseFloat(c.total) || 0;
    return esNotaCredito(c) ? -Math.abs(t) : t;
};

const tipoLabel = (c) => {
    if (c.is_credit) return 'Pago a cuenta';
    const t = String(c.tipo || '').toLowerCase().trim();
    const map = {
        'factura_a': 'Factura A',
        'fa': 'Factura A',
        'factura_b': 'Factura B',
        'fb': 'Factura B',
        'factura_c': 'Factura C',
        'fc': 'Factura C',
        'factura_m': 'Factura M',
        'fm': 'Factura M',
        'factura_e': 'Factura E',
        'fe': 'Factura E',
        'nota_debito': 'Nota de débito',
        'nd': 'Nota de débito',
        'nota_credito': 'Nota de crédito',
        'nc': 'Nota de crédito',
        'ajuste_debito': 'Ajuste débito',
        'ajuste_credito': 'Ajuste crédito',
        'recibo': 'Recibo',
    };
    return map[t] || (c.tipo || '-');
};

const saldoPendienteTotal = computed(() => {
    return (props.comprobantes || []).reduce((sum, c) => sum + (parseFloat(c.saldo_pendiente) || 0), 0);
});
</script>

<template>
    <AppLayout :title="`Compras / Proveedor #${cuenta.id}`">
        <Head :title="`Compras / Proveedor #${cuenta.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Cuenta corriente proveedor</h2>
                    <div class="mt-1 text-sm text-gray-600">{{ cuenta.tercero?.razon_social || '-' }} · CUIT {{ cuenta.tercero?.cuit || '-' }}</div>
                </div>
                <div class="flex items-center gap-2">
                    <BackLink><SecondaryButton>Volver</SecondaryButton></BackLink>
                </div>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-3 sm:px-6 lg:px-8 space-y-4">
            <div class="bg-white shadow sm:rounded-lg p-3 grid grid-cols-1 sm:grid-cols-3 gap-2 text-sm">
                <div><div class="text-xs text-gray-500">Proveedor</div><div class="font-medium text-gray-900">{{ cuenta.tercero?.razon_social || '-' }}</div></div>
                <div><div class="text-xs text-gray-500">Saldo total</div><div class="font-medium text-gray-900">{{ formatNum(saldoTotal) }}</div></div>
                <div><div class="text-xs text-gray-500">CUIT</div><div class="font-medium text-gray-900">{{ cuenta.tercero?.cuit || '-' }}</div></div>
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-sm font-semibold text-gray-900 mb-3">Registrar orden de pago</h3>
                <div class="space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div><label class="block text-xs text-gray-500 mb-1">Fecha</label><TextInput v-model="form.fecha" type="date" class="block w-full text-sm" /></div>
                        <div><label class="block text-xs text-gray-500 mb-1">Moneda</label><select v-model="form.moneda" class="block w-full border-gray-300 rounded-md shadow-sm text-sm"><option>ARS</option><option>USD</option><option>EUR</option><option>BRL</option></select></div>
                        <div><label class="block text-xs text-gray-500 mb-1">Observacion</label><TextInput v-model="form.observacion" type="text" class="block w-full text-sm" placeholder="Observacion" /></div>
                    </div>

                        <fieldset class="border border-gray-200 rounded-md p-1 max-h-40 overflow-y-auto">
                            <legend class="text-xs text-gray-500 px-1">Comprobantes a pagar / creditos (opcional)</legend>
                            <table v-if="comprobantesPendientes.length" class="w-full text-xs">
                                <thead><tr class="text-gray-500"><th class="text-left pr-2 py-0.5">Fecha</th><th class="text-left pr-2 py-0.5">Tipo</th><th class="text-left pr-2 py-0.5">Numero</th><th class="text-right pr-2 py-0.5">Total</th><th class="text-right py-0.5">Saldo</th><th class="w-4 py-0.5"></th></tr></thead>
                                <tbody>
                                    <tr v-for="c in comprobantesPendientes" :key="c.id" class="hover:bg-gray-50">
                                        <td class="pr-2 py-0.5 text-gray-500">{{ formatFecha(c.fecha_emision) }}</td>
                                        <td class="pr-2 py-0.5" :class="claseMonto(c, 'text-gray-700') + ' font-medium'">{{ tipoLabel(c) }}</td>
                                        <td class="pr-2 py-0.5 font-mono" :class="claseMonto(c, 'text-gray-700')">{{ c.numero || '-' }}</td>
                                        <td class="pr-2 py-0.5 text-right" :class="claseMonto(c, 'text-gray-700')">{{ c.moneda }} {{ formatNum(totalConSigno(c)) }}</td>
                                        <td class="pr-2 py-0.5 text-right font-semibold" :class="claseMonto(c, 'text-gray-900')">{{ c.moneda }} {{ formatNum(c.saldo_pendiente) }}</td>
                                        <td class="py-0.5"><input type="checkbox" :value="String(c.id)" v-model="form.comprobante_ids" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500 size-3.5" /></td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t border-gray-200">
                                    <tr>
                                        <td colspan="4" class="pr-2 py-0.5 text-right text-xs font-semibold text-gray-700">Saldo pendiente total</td>
                                        <td class="pr-2 py-0.5 text-right text-xs font-semibold" :class="saldoPendienteTotal >= 0 ? 'text-gray-900' : 'text-green-600'">{{ (props.comprobantes?.[0]?.moneda || 'ARS') }} {{ formatNum(saldoPendienteTotal) }}</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                            <div v-if="!comprobantesPendientes.length" class="text-xs text-gray-400 py-1">Sin comprobantes ni creditos disponibles</div>
                        <div v-if="form.comprobante_ids.length" class="mt-1 text-xs font-semibold text-gray-700 border-t border-gray-100 pt-1">
                            Total seleccionado: {{ formatNum(selectedComprobantesTotal) }}
                            <span v-if="selectedComprobantesTotal === 0" class="text-amber-600">(compensación)</span>
                        </div>
                    </fieldset>

                    <div class="border border-gray-200 rounded-md p-3 space-y-2">
                        <div class="text-sm font-medium text-gray-700">Medios de pago</div>
                        <div v-for="(item, idx) in form.items" :key="idx" class="border border-gray-100 rounded p-2 space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <select :value="item.medio" class="block w-full border-gray-300 rounded-md shadow-sm text-sm" @change="cambiarMedio(item, $event.target.value)">
                                    <option value="transferencia">Transferencia</option>
                                    <option value="efectivo">Efectivo</option>
                                    <option value="cheque_tercero">Cheque de tercero</option>
                                    <option value="cheque_propio">Cheque propio</option>
                                </select>
                                <TextInput v-model="item.importe" type="number" min="0.01" step="0.01" class="block w-28 text-sm" :readonly="esChequeTercero(item.medio)" :title="esChequeTercero(item.medio) ? 'El importe se toma del cheque seleccionado' : 'Importe'" placeholder="Importe" />
                                <button type="button" class="text-red-500 text-lg leading-none font-bold" @click="quitarItem(idx)" :disabled="form.items.length <= 1">&times;</button>
                            </div>
                            <div v-if="item.medio === 'transferencia'">
                                <label class="block text-xs text-gray-500">Cuenta bancaria de salida</label>
                                <select v-model="item.banco_id" class="block w-full border-gray-300 rounded-md shadow-sm text-sm">
                                    <option value="">Seleccionar cuenta propia</option>
                                    <option v-for="b in bancosChequePropio" :key="b.id" :value="b.id">{{ b.nombre }}</option>
                                </select>
                                <InputError :message="form.errors[`items.${idx}.banco_id`]"></InputError>
                            </div>
                            <div v-if="esChequeTercero(item.medio)" class="grid grid-cols-1 gap-2">
                                <select :value="item.cheque_id" class="block w-full border-gray-300 rounded-md shadow-sm text-sm" @change="seleccionarChequeTercero(item, $event.target.value)">
                                    <option value="">Seleccionar cheque en cartera...</option>
                                    <option v-for="ch in chequesFiltrados(item)" :key="ch.id" :value="ch.id">
                                        #{{ ch.id }} · {{ ch.banco || 'S/B' }} · {{ ch.numero || 'S/N' }} · {{ ch.moneda }} {{ formatNum(ch.importe) }} · Vto {{ formatFecha(ch.fecha_vencimiento) }}
                                    </option>
                                </select>
                                <p v-if="!chequesFiltrados(item).length" class="text-xs text-amber-600">No hay cheques de terceros disponibles en cartera.</p>
                                <p v-if="item.cheque_id" class="text-xs text-gray-600">El importe y la moneda se toman del cheque seleccionado y se suman con los otros medios.</p>
                            </div>
                            <div v-if="esChequePropio(item.medio)" class="grid grid-cols-1 sm:grid-cols-4 gap-2">
                                <div><label class="block text-xs text-gray-500">Tipo</label><select v-model="item.cheque_tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-sm"><option value="fisico">Físico</option><option value="echeq">E-Cheq</option></select></div>
                                <div><label class="block text-xs text-gray-500">Nro. cheque</label><TextInput v-model="item.cheque_numero" type="text" class="block w-full text-sm" placeholder="Nro cheque" /></div>
                                <div><label class="block text-xs text-gray-500">Banco (cuenta propia)</label><select v-model="item.cheque_banco_id" class="block w-full border-gray-300 rounded-md shadow-sm text-sm"><option value="">Seleccionar banco</option><option v-for="b in bancosChequePropio" :key="b.id" :value="b.id">{{ b.nombre }}</option></select></div>
                                <div><label class="block text-xs text-gray-500">Vencimiento</label><TextInput v-model="item.cheque_vencimiento" type="date" class="block w-full text-sm" /></div>
                            </div>
                        </div>
                        <SecondaryButton type="button" class="!text-xs !px-3 !py-1.5" @click="agregarItem">+ Agregar medio</SecondaryButton>
                    </div>

                    <div class="border border-amber-200 rounded-md p-3 space-y-2 bg-amber-50/50">
                        <div class="flex items-center justify-between gap-2">
                            <div>
                                <div class="text-sm font-medium text-gray-700">Retenciones aplicadas</div>
                                <p class="text-xs text-gray-500">Reducen el saldo del proveedor y se acreditan a la cuenta fiscal correspondiente.</p>
                            </div>
                            <SecondaryButton type="button" class="!text-xs !px-3 !py-1.5" @click="agregarRetencion">+ Agregar retención</SecondaryButton>
                        </div>
                        <div v-for="(retencion, idx) in form.retenciones" :key="idx" class="grid grid-cols-1 sm:grid-cols-[1fr_10rem_auto] gap-2 items-center">
                            <select v-model="retencion.concepto" class="block w-full border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="iva">Retención de IVA</option>
                                <option value="ganancias">Retención de Ganancias</option>
                                <option value="iibb">Retención de Ingresos Brutos</option>
                                <option value="suss">Retención de SUSS</option>
                                <option value="municipal">Retención municipal</option>
                            </select>
                            <TextInput v-model="retencion.importe" type="number" min="0.01" step="0.01" class="block w-full text-sm" placeholder="Importe" />
                            <button type="button" class="text-red-500 text-lg leading-none font-bold" @click="quitarRetencion(idx)">&times;</button>
                            <InputError :message="form.errors[`retenciones.${idx}.importe`]" />
                        </div>
                    </div>

                    <div class="space-y-2">
                        <div v-if="form.errors.comprobante_ids" class="text-xs text-red-600 bg-red-50 border border-red-200 rounded p-2">{{ form.errors.comprobante_ids }}</div>
                        <div v-if="form.errors.retenciones" class="text-xs text-red-600 bg-red-50 border border-red-200 rounded p-2">{{ form.errors.retenciones }}</div>
                        <div v-for="(err, idx) in comprobanteIdsErrors" :key="idx" class="text-xs text-red-600 bg-red-50 border border-red-200 rounded p-2">{{ err }}</div>
                        <div v-if="form.errors.items" class="text-xs text-red-600 bg-red-50 border border-red-200 rounded p-2">{{ form.errors.items }}</div>
                        <div v-if="form.errors['items.0.importe']" class="text-xs text-red-600 bg-red-50 border border-red-200 rounded p-2">{{ form.errors['items.0.importe'] }}</div>
                        <div class="flex items-center justify-between">
                            <div class="text-sm font-semibold text-gray-900">Efectivo/medios: {{ formatNum(totalPago) }} · Retenciones: {{ formatNum(totalRetenciones) }} · Aplicado: {{ formatNum(totalAplicado) }}</div>
                            <PrimaryButton :disabled="form.processing" @click="submit">Guardar orden de pago</PrimaryButton>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div class="bg-white shadow sm:rounded-lg p-3">
                    <h3 class="text-xs font-semibold text-gray-900 uppercase tracking-wider">Ajuste</h3>
                    <div class="mt-2 space-y-2">
                        <select v-model="ajusteForm.tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option value="ajuste_debito">Ajuste debito</option><option value="ajuste_credito">Ajuste credito</option></select>
                        <div class="grid grid-cols-3 gap-2">
                            <TextInput v-model="ajusteForm.fecha" type="date" class="block w-full text-xs" />
                            <select v-model="ajusteForm.moneda" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option>ARS</option><option>USD</option><option>EUR</option><option>BRL</option></select>
                            <TextInput v-model="ajusteForm.importe" type="number" min="0.01" step="0.01" class="block w-full text-xs" placeholder="Importe" />
                        </div>
                        <InputError :message="ajusteForm.errors.fecha" />
                        <InputError :message="ajusteForm.errors.moneda" />
                        <InputError :message="ajusteForm.errors.importe" />
                        <TextInput v-model="ajusteForm.observacion" type="text" class="block w-full text-xs" placeholder="Observacion" />
                        <InputError :message="ajusteForm.errors.observacion" />
                        <PrimaryButton class="!text-xs !px-3 !py-1.5" :disabled="ajusteForm.processing" @click="submitAjuste">Guardar</PrimaryButton>
                    </div>
                </div>

                <div class="bg-white shadow sm:rounded-lg p-3">
                    <h3 class="text-xs font-semibold text-gray-900 uppercase tracking-wider">Nota debito / credito</h3>
                    <div class="mt-2 space-y-2">
                        <select v-model="notaForm.tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option value="nota_debito_manual">Nota debito</option><option value="nota_credito_manual">Nota credito</option></select>
                        <div class="grid grid-cols-3 gap-2">
                            <TextInput v-model="notaForm.fecha" type="date" class="block w-full text-xs" />
                            <select v-model="notaForm.moneda" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option>ARS</option><option>USD</option><option>EUR</option><option>BRL</option></select>
                            <TextInput v-model="notaForm.importe" type="number" min="0.01" step="0.01" class="block w-full text-xs" placeholder="Importe" />
                        </div>
                        <InputError :message="notaForm.errors.fecha" />
                        <InputError :message="notaForm.errors.moneda" />
                        <InputError :message="notaForm.errors.importe" />
                        <TextInput v-model="notaForm.motivo" type="text" class="block w-full text-xs" placeholder="Motivo" />
                        <InputError :message="notaForm.errors.motivo" />
                        <PrimaryButton class="!text-xs !px-3 !py-1.5" :disabled="notaForm.processing" @click="submitNota">Generar</PrimaryButton>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-3 border-b border-gray-200"><h3 class="text-sm font-semibold text-gray-900">Comprobantes proveedor</h3></div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Tipo</th>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Numero</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Pagado</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Saldo</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="c in comprobantes" :key="c.id" :class="{'bg-green-50': c.is_credit}">
                                <td class="px-4 py-2 text-sm text-gray-700">{{ formatFecha(c.fecha_emision) }}</td>
                                <td class="px-4 py-2 text-sm" :class="claseMonto(c, 'text-gray-700') + ' font-medium'">{{ tipoLabel(c) }}</td>
                                <td class="px-4 py-2 text-sm font-mono" :class="claseMonto(c, 'text-gray-700')">{{ c.numero || '-' }}</td>
                                <td class="px-4 py-2 text-sm text-right font-semibold" :class="claseMonto(c, 'text-gray-900')">{{ c.moneda }} {{ formatNum(totalConSigno(c)) }}</td>
                                <td class="px-4 py-2 text-sm text-right text-gray-700">{{ c.moneda }} {{ formatNum(c.pagado_total) }}</td>
                                <td class="px-4 py-2 text-sm text-right font-semibold" :class="claseMonto(c, 'text-gray-700')">{{ c.moneda }} {{ formatNum(c.saldo_pendiente) }}</td>
                                <td class="px-4 py-2 text-right text-sm">
                                    <Link v-if="!c.is_credit" class="text-indigo-600 hover:text-indigo-800" :href="route('compras.proveedores.comprobantes.show', c.id)">Ver</Link>
                                    <span v-else class="text-xs text-gray-400 italic">Pago a cuenta</span>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="bg-gray-100">
                            <tr>
                                <td colspan="5" class="px-4 py-2 text-right text-xs font-semibold text-gray-700 uppercase">Saldo pendiente total</td>
                                <td class="px-4 py-2 text-right text-xs font-semibold" :class="saldoPendienteTotal >= 0 ? 'text-gray-900' : 'text-green-600'">{{ (props.comprobantes?.[0]?.moneda || 'ARS') }} {{ formatNum(saldoPendienteTotal) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <button type="button" class="flex w-full items-center justify-between p-3 text-left" :aria-expanded="mostrarOrdenesPago" @click="mostrarOrdenesPago = !mostrarOrdenesPago">
                    <span class="text-sm font-semibold text-gray-900">Ordenes de pago</span>
                    <span class="text-xs text-gray-500">{{ mostrarOrdenesPago ? 'Ocultar' : 'Mostrar' }} ({{ ordenesPago.length }})</span>
                </button>
                <div v-if="mostrarOrdenesPago" class="overflow-x-auto border-t border-gray-200"><table class="min-w-full divide-y divide-gray-200"><thead class="bg-gray-50"><tr><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Medio</th><th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Cheque</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Obs.</th><th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Acciones</th></tr></thead><tbody class="bg-white divide-y divide-gray-200"><tr v-for="o in ordenesPago" :key="o.id"><td class="px-4 py-2 text-sm text-gray-700">{{ formatFecha(o.fecha) }}</td><td class="px-4 py-2 text-sm text-gray-700">{{ o.medio || '-' }}</td><td class="px-4 py-2 text-sm text-right text-gray-900 font-semibold">{{ o.moneda }} {{ formatNum(o.total) }}</td><td class="px-4 py-2 text-sm text-gray-600"><template v-if="o.cheque"><span class="text-xs">{{ o.cheque.banco || '' }} {{ o.cheque.numero || '' }}</span></template><span v-else class="text-gray-400">—</span></td><td class="px-4 py-2 text-sm text-gray-700">{{ o.observacion || '-' }}</td><td class="px-4 py-2 text-right text-sm whitespace-nowrap"><a class="text-indigo-600 hover:text-indigo-800" :href="route('compras.proveedores.ordenes-pago.print', o.id)" target="_blank">Imprimir</a>                        <button v-if="o.estado !== 'anulada'" class="ml-2 text-red-500 hover:text-red-700 text-xs" @click="abrirAnularOP(o)">Anular</button>
                            <button v-if="o.estado === 'anulada'" class="ml-2 text-red-600 hover:text-red-800 text-xs" @click="eliminarOrdenPago(o)">Eliminar</button></td></tr></tbody></table></div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <button type="button" class="flex w-full items-center justify-between p-3 text-left" :aria-expanded="mostrarMovimientos" @click="mostrarMovimientos = !mostrarMovimientos">
                    <span class="text-sm font-semibold text-gray-900">Movimientos</span>
                    <span class="text-xs text-gray-500">{{ mostrarMovimientos ? 'Ocultar' : 'Mostrar' }} ({{ movimientos.length }})</span>
                </button>
                <div v-if="mostrarMovimientos" class="overflow-x-auto border-t border-gray-200"><table class="min-w-full divide-y divide-gray-200"><thead class="bg-gray-50"><tr><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Tipo</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Comprobante</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Moneda</th><th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Importe</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Obs.</th></tr></thead><tbody class="bg-white divide-y divide-gray-200"><tr v-for="m in movimientos" :key="m.id"><td class="px-4 py-2 text-sm text-gray-700">{{ formatFecha(m.fecha) }}</td><td class="px-4 py-2 text-sm text-gray-700">{{ m.tipo }}</td><td class="px-4 py-2 text-sm text-gray-700"><template v-if="m.comprobante_numero && m.comprobante_tipo">{{ m.comprobante_tipo }} {{ m.comprobante_numero }}</template><span v-else class="text-gray-400">-</span></td><td class="px-4 py-2 text-sm text-gray-700">{{ m.moneda }} <span v-if="m.moneda !== 'ARS'" class="text-xs text-gray-500">({{ m.cotizacion_ars }})</span></td><td class="px-4 py-2 text-sm text-right text-gray-900 font-semibold">{{ formatNum(m.importe_signed) }}</td><td class="px-4 py-2 text-sm text-gray-700">{{ m.observacion || '-' }}</td></tr></tbody></table></div>
            </div>
        </div>

        <DialogModal :show="!!anularOPId" @close="anularOPId = null">
            <template #title>Anular orden de pago</template>
            <template #content>
                <InputLabel value="Motivo de anulacion" />
                <TextInput v-model="anularOPForm.motivo" type="text" class="mt-1 block w-full" placeholder="Describa el motivo" />
                <InputError class="mt-2" :message="anularOPForm.errors.motivo" />
            </template>
            <template #footer>
                <SecondaryButton @click="anularOPId = null">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="anularOPForm.processing" @click="confirmarAnularOP">Anular</PrimaryButton>
            </template>
        </DialogModal>
    </AppLayout>
</template>
