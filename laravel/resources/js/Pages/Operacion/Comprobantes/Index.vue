<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import DialogModal from '@/Components/DialogModal.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { formatNum } from '@/Utils/format.js';
import { computed, ref } from 'vue';

const props = defineProps({
    filters: Object,
    empresas: Array,
    cuentas: Array,
    arcaTiposFacturaManual: Array,
    comprobantes: Object,
});
const page = usePage();
const emailEnviandoId = ref(null);
const eliminandoPendienteFacturaId = ref(null);
const editandoManual = ref(false);
const esCargaDirectaEditando = ref(false);
const facturaSinIvaEditando = ref(false);
const facturaManualForm = useForm({
    facturar_cuenta_id: '',
    entrega_cuenta_id: '',
    origen_cuenta_id: '',
    destino_cuenta_id: '',
    facturar_a_destino: false,
    fecha_emision: '',
    moneda: 'ARS',
    tipo_arca: '',
    iva_porcentaje: 21,
    total: '',
    subtotal: '',
    iva_total: '',
    tributos_total: '',
    discrimina: false,
    disponible_para_hoja_ruta: false,
    arca_punto_venta: '',
    arca_numero: '',
    arca_cae: '',
    arca_cae_vto: '',
    observacion: '',
    items: [],
});

const totalesCargaDirecta = computed(() => {
    const subtotal = (facturaManualForm.items || []).reduce((total, item) => total
        + (Number(item.importe) || 0)
        + (item.cobrar_seguro ? (Number(item.seguro) || 0) : 0), 0);
    const iva = subtotal * (facturaSinIvaEditando.value ? 0 : (Number(facturaManualForm.iva_porcentaje) || 0) / 100);
    const tributos = Number(facturaManualForm.tributos_total) || 0;

    return {
        subtotal: Math.round(subtotal * 100) / 100,
        iva: Math.round(iva * 100) / 100,
        total: Math.round((subtotal + iva + tributos) * 100) / 100,
    };
});

const tipoArcaGuardado = (comprobante) => {
    if (comprobante.tipo === 'nota_credito_manual') return 'nota_credito_manual';
    if (comprobante.tipo === 'nota_debito_manual') return 'nota_debito_manual';

    const codigo = String(comprobante.detalle_facturacion?.arca_tipo_solicitado || comprobante.arca_tipo_cbte || '');
    const mapa = {
        FA: '1', FB: '6', FC: '11', FE: '19', FM: '51', FCA: '201', FCB: '206', FCC: '211',
        NDA: '2', NDB: '7', NDC: '12', NDE: '20', NDM: '52',
        NCA: '3', NCB: '8', NCC: '13', NCE: '21', NCM: '53',
    };
    if (mapa[codigo]) return mapa[codigo];

    const codigoNormalizado = /^\d+$/.test(codigo) ? String(Number(codigo)) : codigo;
    return (props.arcaTiposFacturaManual || []).some((tipo) => tipo.codigo === codigoNormalizado)
        ? codigoNormalizado
        : codigo;
};

const abrirEdicionManual = (comprobante) => {
    if (!comprobante.manual_editable) return;

    facturaManualForm.clearErrors();
    esCargaDirectaEditando.value = !!comprobante.carga_directa_pendiente_arca;
    facturaSinIvaEditando.value = !!comprobante.empresa?.factura_sin_iva;
    facturaManualForm.facturar_cuenta_id = comprobante.facturar_cuenta_id || '';
    facturaManualForm.entrega_cuenta_id = comprobante.entrega_cuenta_id || comprobante.facturar_cuenta_id || '';
    facturaManualForm.origen_cuenta_id = comprobante.detalle_facturacion?.origen_cuenta_id || '';
    facturaManualForm.destino_cuenta_id = comprobante.detalle_facturacion?.destino_cuenta_id || comprobante.entrega_cuenta_id || '';
    facturaManualForm.facturar_a_destino = !!comprobante.detalle_facturacion?.facturar_a_destino;
    facturaManualForm.fecha_emision = String(comprobante.fecha_emision || '').slice(0, 10);
    facturaManualForm.moneda = comprobante.moneda || 'ARS';
    facturaManualForm.tipo_arca = tipoArcaGuardado(comprobante);
    const ivaPct = Number(comprobante.detalle_facturacion?.calculo?.iva_pct ?? 0.21);
    facturaManualForm.iva_porcentaje = ivaPct > 1 ? ivaPct : ivaPct * 100;
    facturaManualForm.total = Math.abs(Number(comprobante.total ?? 0)) || '';
    facturaManualForm.subtotal = comprobante.subtotal ?? '';
    facturaManualForm.iva_total = comprobante.iva_total ?? '';
    facturaManualForm.tributos_total = comprobante.tributos_total ?? 0;
    facturaManualForm.discrimina = !!comprobante.detalle_facturacion?.discrimina;
    facturaManualForm.disponible_para_hoja_ruta = !!comprobante.disponible_para_hoja_ruta;
    facturaManualForm.arca_punto_venta = comprobante.arca_punto_venta ?? '';
    facturaManualForm.arca_numero = comprobante.arca_numero ?? '';
    facturaManualForm.arca_cae = comprobante.arca_cae || '';
    facturaManualForm.arca_cae_vto = String(comprobante.arca_cae_vto || '').slice(0, 10);
    facturaManualForm.observacion = comprobante.detalle_facturacion?.observacion || '';
    facturaManualForm.items = (comprobante.detalle_facturacion?.items || []).map((item, index) => ({
        pedido_id: comprobante.carga_directa_pedido_ids?.[index] || '',
        descripcion: item.descripcion || '',
        cantidad: Number(item.cantidad) || 1,
        tipo: item.tipo || 'bultos',
        valor_declarado: Number(item.valor_declarado) || 0,
        importe: Number(item.importe) || 0,
        cobrar_seguro: !!item.cobrar_seguro,
        seguro: Number(item.seguro) || 0,
        cobrar_cr: !!item.cobrar_cr,
        cr: Number(item.cr) || 0,
        remito: item.remito || '',
    }));
    editandoManual.value = comprobante.id;
};

const guardarEdicionManual = () => {
    if (!editandoManual.value) return;

    if (esCargaDirectaEditando.value) {
        facturaManualForm.total = totalesCargaDirecta.value.total;
        facturaManualForm.subtotal = totalesCargaDirecta.value.subtotal;
        facturaManualForm.iva_total = totalesCargaDirecta.value.iva;
    }

    facturaManualForm.put(route('operacion.comprobantes.update', editandoManual.value), {
        preserveScroll: true,
        onSuccess: () => { editandoManual.value = false; esCargaDirectaEditando.value = false; facturaSinIvaEditando.value = false; },
    });
};

const form = useForm({
    tipo: props.filters?.tipo || 'todos',
    estado: props.filters?.estado || 'todos',
    compartidos: props.filters?.compartidos || '1',
    empresa_id: props.filters?.empresa_id || '',
    cliente: props.filters?.cliente || '',
});

const applyFilters = () => {
    router.get(route('operacion.comprobantes.index'), {
        tipo: form.tipo || 'todos',
        estado: form.estado || 'todos',
        compartidos: form.compartidos || '1',
        empresa_id: form.empresa_id || null,
        cliente: form.cliente?.trim() || null,
    }, { preserveState: true, preserveScroll: true, replace: true });
};

const reintentandoId = ref(null);
const eliminandoPendienteId = ref(null);
const copiadoArcaId = ref(null);
const errorReintentoArca = ref('');
const tipoArcaParaReintento = (comprobante) => comprobante.arca_tipo_opciones?.[0]?.code || comprobante.arca_tipo_reintento || null;
const esFacturaManualPendienteArca = (comprobante) => comprobante.tipo === 'factura_manual'
    && !!comprobante.detalle_facturacion?.manual
    && !comprobante.arca_cae;
const enviarEmail = (comprobante) => {
    if (!comprobante.email_facturacion || !comprobante.puede_enviar_email) return;

    emailEnviandoId.value = comprobante.id;
    router.post(route('operacion.comprobantes.enviar-email', comprobante.id), {}, {
        preserveScroll: true,
        onFinish: () => { emailEnviandoId.value = null; },
    });
};

const reintentarArca = (comprobante) => {
    const tipo = tipoArcaParaReintento(comprobante);
    if (!tipo) return;
    errorReintentoArca.value = '';
    reintentandoId.value = comprobante.id;
    router.post(route('operacion.comprobantes.autorizar-arca', comprobante.id), { tipo }, {
        preserveScroll: true,
        onError: (errors) => { errorReintentoArca.value = errors.tipo || 'No se pudo iniciar el reintento de autorización ARCA.'; },
        onFinish: () => { reintentandoId.value = null; },
    });
};

const tieneRechazoArca = (comprobante) => {
    const resultado = String(comprobante.arca_resultado || '').toUpperCase();

    return !comprobante.arca_cae
        && (!!comprobante.arca_motivo || resultado === 'R' || resultado === 'ERROR');
};

const textoRechazoArca = (comprobante) => comprobante.arca_motivo
    || `ARCA respondió con resultado ${comprobante.arca_resultado}, sin detallar la causa.`;

const esNotaPendienteArca = (comprobante) => (String(comprobante.tipo || '').startsWith('nota_credito')
    || String(comprobante.tipo || '').startsWith('nota_debito'))
    && comprobante.estado !== 'anulada'
    && !comprobante.arca_cae;
const mensajeNotaPendienteArca = (comprobante) => `${String(comprobante.tipo).startsWith('nota_debito') ? 'Nota de débito' : 'Nota de crédito'} pendiente de ARCA; todavía no hay una respuesta de rechazo registrada.`;
const eliminarNotaPendienteArca = (comprobante) => {
    if (!esNotaPendienteArca(comprobante) || !comprobante.arca_reintento_permitido || eliminandoPendienteId.value) return;
    if (!window.confirm(`¿Eliminar la ${tipoLabel(comprobante)} ${comprobante.arca_numero ? `${comprobante.arca_punto_venta}-${String(comprobante.arca_numero).padStart(8, '0')}` : `#${comprobante.numero_interno || comprobante.id}`} que todavía no fue autorizada por ARCA?`)) return;

    eliminandoPendienteId.value = comprobante.id;
    router.delete(route('operacion.comprobantes.nota-pendiente.destroy', comprobante.id), {
        preserveScroll: true,
        onFinish: () => { eliminandoPendienteId.value = null; },
    });
};
const eliminarComprobantePendiente = (comprobante) => {
    if (!comprobante.puede_eliminar_sin_cae || !comprobante.arca_reintento_permitido || eliminandoPendienteFacturaId.value) return;
    const numero = comprobante.arca_punto_venta && comprobante.arca_numero
        ? `${comprobante.arca_punto_venta}-${String(comprobante.arca_numero).padStart(8, '0')}`
        : `#${comprobante.numero_interno || comprobante.id}`;
    if (!window.confirm(`¿Eliminar el comprobante ${numero}, que todavía no tiene autorización de ARCA, para poder generarlo nuevamente?`)) return;

    eliminandoPendienteFacturaId.value = comprobante.id;
    router.delete(route('operacion.comprobantes.manual.destroy', comprobante.id), {
        preserveScroll: true,
        onFinish: () => { eliminandoPendienteFacturaId.value = null; },
    });
};

const copiarErrorArca = async (comprobante) => {
    const texto = String(comprobante.arca_motivo || '');
    if (!texto) return;

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(texto);
        } else {
            const textarea = document.createElement('textarea');
            textarea.value = texto;
            textarea.setAttribute('readonly', '');
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();
            const copiado = document.execCommand('copy');
            textarea.remove();
            if (!copiado) throw new Error('No se pudo copiar el error ARCA.');
        }

        copiadoArcaId.value = comprobante.id;
        window.setTimeout(() => {
            if (copiadoArcaId.value === comprobante.id) copiadoArcaId.value = null;
        }, 2000);
    } catch {
        copiadoArcaId.value = null;
    }
};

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
const tipoLabel = (c) => {
    if (c.arca_tipo_cbte) {
        const arc = arcaTipoLabel(c.arca_tipo_cbte);
        if (arc) return arc;
    }
    const map = {
        guia_envio: 'Guía no fiscal',
        factura_interna: 'Factura',
        factura_manual: 'Factura manual',
        nota_credito_interna: 'Nota de crédito',
        nota_debito_interna: 'Nota de débito',
        nota_debito_manual: 'Nota de débito manual',
        nota_credito_manual: 'Nota de crédito manual',
        factura_a: 'Factura A',
        factura_b: 'Factura B',
        factura_c: 'Factura C',
        factura_e: 'Factura E',
        factura_m: 'Factura M',
        factura_credito_a: 'Factura de crédito A',
        factura_credito_b: 'Factura de crédito B',
        factura_credito_c: 'Factura de crédito C',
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
    return map[c.tipo] || c.tipo || '-';
};

const formatFecha = (v) => {
    if (!v) return '-';
    const s = String(v).slice(0, 10);
    const d = new Date(s + 'T12:00:00');
    if (isNaN(d.getTime())) return s.split('-').reverse().join('-');
    const dd = String(d.getDate()).padStart(2, '0'); const mm = String(d.getMonth() + 1).padStart(2, '0'); const yyyy = d.getFullYear(); return `${dd}-${mm}-${yyyy}`;
};

const goToPage = (url) => {
    if (!url) return;
    try {
        const u = new URL(url, window.location.origin);
        const page = u.searchParams.get('page');
        router.get(route('operacion.comprobantes.index'), {
            page: page || 1,
            tipo: form.tipo || 'todos',
            estado: form.estado || 'todos',
            compartidos: form.compartidos || '1',
            empresa_id: form.empresa_id || null,
            cliente: form.cliente?.trim() || null,
        }, { preserveState: true, preserveScroll: true });
    } catch {
        router.get(url, {}, { preserveState: true, preserveScroll: true });
    }
};

const goToPageNum = (page) => {
    router.get(route('operacion.comprobantes.index'), {
        page,
        tipo: form.tipo || 'todos',
        estado: form.estado || 'todos',
        compartidos: form.compartidos || '1',
        empresa_id: form.empresa_id || null,
        cliente: form.cliente?.trim() || null,
    }, { preserveState: true, preserveScroll: true });
};

const translateLabel = (label) => {
    if (!label) return '';
    return label.replace(/&laquo;\s*Previous/g, '« Anterior').replace(/Next\s*&raquo;/g, 'Siguiente »').replace(/Previous/g, 'Anterior').replace(/Next/g, 'Siguiente').replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
};
</script>

<template>
    <AppLayout title="Operacion / Comprobantes">
        <Head title="Operacion / Comprobantes" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Operacion / Comprobantes</h2>
                <div class="flex items-center gap-2">
                    <Link :href="route('admin.terceros.index', { tipo: 'cliente' })"><SecondaryButton>Nuevo cliente</SecondaryButton></Link>
                    <BackLink><SecondaryButton>Volver</SecondaryButton></BackLink>
                </div>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div v-if="page.props.tt?.flash?.success" class="rounded-md bg-green-50 p-3 text-sm text-green-800">
                {{ page.props.tt.flash.success }}
            </div>
            <div v-if="page.props.tt?.flash?.error" class="rounded-md bg-red-50 p-3 text-sm text-red-800">
                {{ page.props.tt.flash.error }}
            </div>
            <div v-if="errorReintentoArca" class="rounded-md bg-red-50 p-3 text-sm text-red-800">
                {{ errorReintentoArca }}
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <div class="grid grid-cols-1 sm:grid-cols-5 gap-4">
                    <div>
                        <div class="text-sm font-medium text-gray-900">Tipo</div>
                        <select v-model="form.tipo" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" @change="applyFilters">
                            <option value="todos">Todos</option>
                            <optgroup label="Facturas">
                                <option value="factura_interna">Todas las facturas</option>
                                <option value="factura_manual">Factura manual</option>
                                <option value="factura_a">Factura A</option>
                                <option value="factura_b">Factura B</option>
                                <option value="factura_c">Factura C</option>
                                <option value="factura_e">Factura E</option>
                                <option value="factura_m">Factura M</option>
                            </optgroup>
                            <optgroup label="Facturas de crédito">
                                <option value="factura_credito">Todas las facturas de crédito</option>
                                <option value="factura_credito_a">Factura de crédito A</option>
                                <option value="factura_credito_b">Factura de crédito B</option>
                                <option value="factura_credito_c">Factura de crédito C</option>
                            </optgroup>
                            <optgroup label="Notas de crédito">
                                <option value="nota_credito_interna">Todas las notas de crédito</option>
                                <option value="nota_credito_manual">Nota de crédito manual</option>
                                <option value="nota_credito_a">Nota de crédito A</option>
                                <option value="nota_credito_b">Nota de crédito B</option>
                                <option value="nota_credito_c">Nota de crédito C</option>
                                <option value="nota_credito_e">Nota de crédito E</option>
                                <option value="nota_credito_m">Nota de crédito M</option>
                            </optgroup>
                            <optgroup label="Notas de débito">
                                <option value="nota_debito_interna">Todas las notas de débito</option>
                                <option value="nota_debito_manual">Nota de débito manual</option>
                                <option value="nota_debito_a">Nota de débito A</option>
                                <option value="nota_debito_b">Nota de débito B</option>
                                <option value="nota_debito_c">Nota de débito C</option>
                                <option value="nota_debito_e">Nota de débito E</option>
                                <option value="nota_debito_m">Nota de débito M</option>
                            </optgroup>
                            <option value="guia_envio">Guías</option>
                        </select>
                    </div>
                    <div>
                        <div class="text-sm font-medium text-gray-900">Estado</div>
                        <select v-model="form.estado" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" @change="applyFilters">
                            <option value="todos">Todos</option>
                            <option value="emitida">Emitidas</option>
                            <option value="anulada">Anuladas</option>
                        </select>
                    </div>
                    <div>
                        <div class="text-sm font-medium text-gray-900">Empresa</div>
                        <select v-model="form.empresa_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" @change="applyFilters">
                            <option value="">Todas</option>
                            <option v-for="e in empresas" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                        </select>
                    </div>
                    <div>
                        <div class="text-sm font-medium text-gray-900">Cliente</div>
                        <input v-model="form.cliente" type="text" placeholder="Razón social o CUIT..." class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" @keyup.enter="applyFilters" />
                    </div>
                    <div class="flex items-end gap-2">
                        <button @click="applyFilters()" class="text-xs px-3 py-2 rounded border font-medium transition-colors bg-white text-gray-600 border-gray-300 hover:bg-gray-50">Filtrar</button>
                        <button @click="form.compartidos = form.compartidos === '1' ? '0' : '1'; applyFilters()"
                            class="text-xs px-3 py-2 rounded border font-medium transition-colors"
                            :class="form.compartidos === '1' ? 'bg-indigo-100 text-indigo-700 border-indigo-300' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50'">
                            {{ form.compartidos === '1' ? 'Compartidos' : 'Solo esta empresa' }}
                        </button>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-6 border-b border-gray-200">
                    <h3 class="text-base font-semibold text-gray-900">Emitidos</h3>
                </div>
                <div class="space-y-4 p-4 sm:hidden">
                    <div v-for="c in comprobantes.data" :key="c.id" class="rounded-lg border border-gray-200 bg-white p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-semibold text-gray-900">{{ formatFecha(c.fecha_emision) }}<span v-if="c.fecha_entrega" class="text-xs font-normal text-gray-500"> · Entrega: {{ formatFecha(c.fecha_entrega) }}</span></div>
                                <div class="text-xs text-gray-500">{{ tipoLabel(c) }} · {{ c.arca_punto_venta ? String(parseInt(c.arca_punto_venta)) + '-' + String(c.arca_numero).padStart(8,'0') : (c.numero_interno ? '#' + c.numero_interno : '') }}</div>
                                <Link v-if="c.tipo === 'nota_credito_interna' && c.comprobante_origen_id" :href="route('operacion.comprobantes.show', c.comprobante_origen_id)" class="text-xs text-indigo-600 hover:text-indigo-800">De factura {{ c.comprobante_origen_numero || 'sin número ARCA' }}</Link>
                                <div v-if="esNotaPendienteArca(c)" class="mt-1 max-w-sm break-words text-xs text-amber-800">{{ mensajeNotaPendienteArca(c) }}</div>
                                <div class="mt-0.5"><span class="inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">{{ c.empresa?.razon_social || '-' }}</span></div>
                            </div>
                            <div class="flex flex-col items-end gap-1">
                                <a :href="route('operacion.comprobantes.print', c.id)" target="_blank" class="text-sm text-indigo-600 hover:text-indigo-800">Ver</a>
                                <button v-if="c.manual_editable" type="button" class="text-xs text-indigo-700 hover:text-indigo-900" @click="abrirEdicionManual(c)">{{ c.carga_directa_pendiente_arca ? 'Editar factura y envíos' : 'Editar comprobante' }}</button>
                                <Link v-if="page.props.tt?.roles?.includes('admin') && c.asiento_contable_id && String(c.empresa_id) === String(page.props.tt?.currentEmpresa?.id)" :href="route('finanzas.libro-diario', { asiento_id: c.asiento_contable_id })" class="text-xs text-emerald-700 hover:text-emerald-900">Modificar asiento</Link>
                                <button
                                    v-if="c.email_facturacion && c.puede_enviar_email"
                                    type="button"
                                    class="text-xs text-indigo-700 hover:text-indigo-900 disabled:opacity-50"
                                    :disabled="emailEnviandoId === c.id"
                                    @click="enviarEmail(c)"
                                >{{ emailEnviandoId === c.id ? 'Enviando...' : 'Enviar email' }}</button>
                                <button
                                    v-if="esNotaPendienteArca(c) && c.arca_reintento_permitido"
                                    type="button"
                                    class="text-xs text-red-700 hover:text-red-900 disabled:opacity-50"
                                    :disabled="eliminandoPendienteId === c.id"
                                    @click="eliminarNotaPendienteArca(c)"
                                >{{ eliminandoPendienteId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                                <button
                                    v-if="c.puede_eliminar_sin_cae && c.arca_reintento_permitido"
                                    type="button"
                                    class="text-xs text-red-700 hover:text-red-900 disabled:opacity-50"
                                    :disabled="eliminandoPendienteFacturaId === c.id"
                                    @click="eliminarComprobantePendiente(c)"
                                >{{ eliminandoPendienteFacturaId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                                <Link
                                    v-if="c.tipo === 'factura_interna' && c.arca_cae && c.arca_reintento_permitido"
                                    :href="route('operacion.comprobantes.show', c.id) + '#nota-credito'"
                                    class="text-xs text-emerald-700 hover:text-emerald-900"
                                >N.C.</Link>
                                <button v-if="((c.requiere_autorizacion_arca && !c.arca_cae) || esFacturaManualPendienteArca(c)) && tipoArcaParaReintento(c) && c.arca_reintento_permitido" type="button" class="text-xs text-amber-700 hover:text-amber-900" :disabled="reintentandoId === c.id" @click="reintentarArca(c)">{{ reintentandoId === c.id ? 'Enviando...' : (esFacturaManualPendienteArca(c) ? 'Solicitar ARCA' : 'Reintentar ARCA') }}</button>
                                    <div v-else-if="((c.requiere_autorizacion_arca && !c.arca_cae) || esFacturaManualPendienteArca(c)) && tipoArcaParaReintento(c) && !c.arca_reintento_permitido" class="text-xs text-gray-500">Cambie a la empresa emisora para autorizar en ARCA.</div>
                            </div>
                        </div>
                        <div class="mt-3 grid grid-cols-1 gap-3 text-sm">
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Remitente</div>
                                <div v-for="parte in c.remitentes" :key="parte.key" class="flex items-center gap-1 font-medium text-gray-900">
                                    <span>{{ parte.razon_social }}</span>
                                    <span v-if="parte.facturado" class="text-xs font-semibold text-emerald-700" title="La factura se emitió a este cliente">✓ Facturado</span>
                                </div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Destinatario / entrega</div>
                                <div v-for="parte in c.destinatarios" :key="parte.key" class="flex items-center gap-1 font-medium text-gray-900">
                                    <span>{{ parte.razon_social }}</span>
                                    <span v-if="parte.facturado" class="text-xs font-semibold text-emerald-700" title="La factura se emitió a este cliente">✓ Facturado</span>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <div class="text-xs uppercase tracking-wider text-gray-500">Neto gravado</div>
                                    <div class="font-medium text-gray-900">{{ formatNum(c.subtotal) }}</div>
                                </div>
                                <div>
                                    <div class="text-xs uppercase tracking-wider text-gray-500">IVA</div>
                                    <div class="font-medium text-blue-700">{{ formatNum(c.iva_total) }}</div>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <div class="text-xs uppercase tracking-wider text-gray-500">Total</div>
                                    <div class="font-medium text-gray-900">{{ c.moneda }} {{ formatNum(c.total) }}</div>
                                </div>
                                <div>
                                    <div class="text-xs uppercase tracking-wider text-gray-500">Cotizacion</div>
                                    <div class="font-medium text-gray-900">{{ c.moneda === 'ARS' ? '-' : (c.detalle_facturacion?.calculo?.cotizacion?.tasa_ars || c.detalle_facturacion?.cotizacion?.tasa_ars || '-') }}</div>
                                </div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Saldo acreditable</div>
                                <div class="font-medium text-gray-900">
                                    <span v-if="c.credit_summary?.saldo_acreditable !== null">{{ c.moneda }} {{ formatNum(c.credit_summary?.saldo_acreditable) }}</span>
                                    <span v-else>-</span>
                                </div>
                            </div>
                            <div v-if="tieneRechazoArca(c)" class="text-xs text-red-700">
                                <div class="break-words whitespace-pre-wrap">{{ c.tipo === 'nota_credito_interna' ? 'ARCA rechazó la nota de crédito:' : 'Motivo de rechazo ARCA:' }} {{ textoRechazoArca(c) }}</div>
                                <Link v-if="c.tipo === 'nota_credito_interna'" :href="route('operacion.comprobantes.show', c.id)" class="mt-1 inline-block text-xs font-medium text-indigo-700 hover:text-indigo-900">Ver detalle del rechazo</Link>
                                <button v-if="c.arca_motivo" type="button" class="mt-1 text-xs font-medium text-indigo-700 hover:text-indigo-900" @click="copiarErrorArca(c)">{{ copiadoArcaId === c.id ? 'Copiado' : 'Copiar error completo' }}</button>
                            </div>
                        </div>
                    </div>
                    <div v-if="!comprobantes.data.length" class="rounded-lg border border-gray-200 bg-white px-6 py-4 text-center text-sm text-gray-500">Sin comprobantes.</div>
                </div>
                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-[11px]">
                        <thead class="bg-gray-50">
                            <tr class="text-[11px]">
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Tipo</th>
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Nro</th>
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Fecha</th>
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Fecha entrega</th>
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Empresa</th>
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Remitente</th>
                                <th class="px-2 py-1.5 text-left font-medium text-gray-500 uppercase tracking-wider">Destinatario</th>
                                <th class="px-2 py-1.5 text-right font-medium text-gray-500 uppercase tracking-wider">Neto gravado</th>
                                <th class="px-2 py-1.5 text-right font-medium text-gray-500 uppercase tracking-wider">IVA</th>
                                <th class="px-2 py-1.5 text-right font-medium text-gray-500 uppercase tracking-wider">Total</th>
                                <th class="px-2 pr-0 py-1.5 text-right font-medium text-gray-500 uppercase tracking-wider">Saldo acred.</th>
                                <th class="px-1 py-1.5 text-right font-medium text-gray-500 uppercase tracking-wider">Ver</th>
                                <th class="px-1 py-1.5 text-right font-medium text-gray-500 uppercase tracking-wider">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="c in comprobantes.data" :key="c.id" class="text-[11px]">
                                <td class="px-2 py-1 align-top text-gray-700">
                                    <div>{{ tipoLabel(c) }}</div>
                                    <Link v-if="c.tipo === 'nota_credito_interna' && c.comprobante_origen_id" :href="route('operacion.comprobantes.show', c.comprobante_origen_id)" class="text-[10px] text-indigo-600 hover:text-indigo-800">Factura {{ c.comprobante_origen_numero || 'sin número ARCA' }}</Link>
                                    <div v-if="esNotaPendienteArca(c)" class="mt-1 max-w-[190px] whitespace-normal break-words text-[10px] leading-tight text-amber-800">{{ mensajeNotaPendienteArca(c) }}</div>
                                </td>
                                <td class="px-2 py-1 whitespace-nowrap text-gray-700 font-mono">{{ c.arca_punto_venta ? String(parseInt(c.arca_punto_venta)) + '-' + String(c.arca_numero).padStart(8,'0') : (c.numero_interno ? '#' + c.numero_interno : '-') }}</td>
                                <td class="px-2 py-1 whitespace-nowrap text-gray-700">{{ formatFecha(c.fecha_emision) }}</td>
                                <td class="px-2 py-1 whitespace-nowrap text-gray-700">{{ c.fecha_entrega ? formatFecha(c.fecha_entrega) : '' }}</td>
                                <td class="px-2 py-1 whitespace-nowrap text-indigo-700 truncate max-w-[120px]">{{ c.empresa?.razon_social || '-' }}</td>
                                <td class="px-2 py-1 text-gray-700 max-w-[180px]">
                                    <div v-for="parte in c.remitentes" :key="parte.key" class="flex items-center gap-1 whitespace-nowrap">
                                        <span class="truncate">{{ parte.razon_social }}</span>
                                        <span v-if="parte.facturado" class="shrink-0 font-semibold text-emerald-700" title="La factura se emitió a este cliente">✓</span>
                                    </div>
                                </td>
                                <td class="px-2 py-1 text-gray-700 max-w-[180px]">
                                    <div v-for="parte in c.destinatarios" :key="parte.key" class="flex items-center gap-1 whitespace-nowrap">
                                        <span class="truncate">{{ parte.razon_social }}</span>
                                        <span v-if="parte.facturado" class="shrink-0 font-semibold text-emerald-700" title="La factura se emitió a este cliente">✓</span>
                                    </div>
                                </td>
                                <td class="px-2 py-1 whitespace-nowrap text-gray-700 text-right">{{ formatNum(c.subtotal) }}</td>
                                <td class="px-2 py-1 whitespace-nowrap text-blue-700 text-right">{{ formatNum(c.iva_total) }}</td>
                                <td class="px-2 py-1 whitespace-nowrap text-gray-900 font-semibold text-right">{{ c.moneda }} {{ formatNum(c.total) }}</td>
                                <td class="px-2 pr-0 py-1 whitespace-nowrap text-gray-700 text-right">
                                    <span v-if="c.credit_summary?.saldo_acreditable !== null">{{ c.moneda }} {{ formatNum(c.credit_summary?.saldo_acreditable) }}</span>
                                    <span v-else>-</span>
                                </td>
                                <td class="px-1 py-1 text-right whitespace-nowrap">
                                    <a :href="route('operacion.comprobantes.print', c.id)" target="_blank" class="text-indigo-600 hover:text-indigo-800">Ver</a>
                                </td>
                                <td class="px-1 py-1 text-right whitespace-nowrap">
                                    <div class="flex justify-end gap-1">
                                        <button v-if="c.manual_editable" type="button" class="text-indigo-700 hover:text-indigo-900" @click.stop="abrirEdicionManual(c)">{{ c.carga_directa_pendiente_arca ? 'Editar factura' : 'Editar' }}</button>
                                        <Link v-if="page.props.tt?.roles?.includes('admin') && c.asiento_contable_id && String(c.empresa_id) === String(page.props.tt?.currentEmpresa?.id)" :href="route('finanzas.libro-diario', { asiento_id: c.asiento_contable_id })" class="text-emerald-700 hover:text-emerald-900" @click.stop>Asiento</Link>
                                        <button
                                            v-if="c.email_facturacion && c.puede_enviar_email"
                                            type="button"
                                            class="text-indigo-700 hover:text-indigo-900 disabled:opacity-50"
                                            :disabled="emailEnviandoId === c.id"
                                            :title="'Enviar a ' + c.email_facturacion"
                                            @click.stop="enviarEmail(c)"
                                        >{{ emailEnviandoId === c.id ? 'Enviando...' : 'Email' }}</button>
                                        <button v-if="esNotaPendienteArca(c) && c.arca_reintento_permitido" type="button" class="text-red-700 hover:text-red-900 disabled:opacity-50" :disabled="eliminandoPendienteId === c.id" @click.stop="eliminarNotaPendienteArca(c)">{{ eliminandoPendienteId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                                        <button v-if="c.puede_eliminar_sin_cae && c.arca_reintento_permitido" type="button" class="text-red-700 hover:text-red-900 disabled:opacity-50" :disabled="eliminandoPendienteFacturaId === c.id" @click.stop="eliminarComprobantePendiente(c)">{{ eliminandoPendienteFacturaId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                                        <Link
                                            v-if="c.tipo === 'factura_interna' && c.arca_cae && c.arca_reintento_permitido"
                                            :href="route('operacion.comprobantes.show', c.id) + '#nota-credito'"
                                            class="text-emerald-700 hover:text-emerald-900"
                                        >N.C.</Link>
                                        <button v-if="((c.requiere_autorizacion_arca && !c.arca_cae) || esFacturaManualPendienteArca(c)) && tipoArcaParaReintento(c) && c.arca_reintento_permitido" type="button" class="text-amber-700 hover:text-amber-900" :disabled="reintentandoId === c.id" @click.stop="reintentarArca(c)">{{ reintentandoId === c.id ? 'Enviando...' : (esFacturaManualPendienteArca(c) ? 'Solicitar ARCA' : 'Reintentar ARCA') }}</button>
                                    </div>
                                    <div v-if="((c.requiere_autorizacion_arca && !c.arca_cae) || esFacturaManualPendienteArca(c)) && tipoArcaParaReintento(c) && !c.arca_reintento_permitido" class="mt-0.5 text-[10px] text-gray-500">Cambie a la empresa emisora para autorizar en ARCA.</div>
                                    <div v-if="tieneRechazoArca(c)" class="mt-1 max-w-[320px] text-[10px] text-red-700">
                                        <div class="break-words whitespace-pre-wrap">{{ c.tipo === 'nota_credito_interna' ? 'ARCA rechazó la nota de crédito: ' : 'Motivo de rechazo ARCA: ' }}{{ textoRechazoArca(c) }}</div>
                                        <Link v-if="c.tipo === 'nota_credito_interna'" :href="route('operacion.comprobantes.show', c.id)" class="mt-0.5 inline-block font-medium text-indigo-700 hover:text-indigo-900">Ver detalle del rechazo</Link>
                                        <button v-if="c.arca_motivo" type="button" class="mt-0.5 font-medium text-indigo-700 hover:text-indigo-900" @click.stop="copiarErrorArca(c)">{{ copiadoArcaId === c.id ? 'Copiado' : 'Copiar error completo' }}</button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!comprobantes.data.length">
                                <td colspan="13" class="px-6 py-4 text-center text-sm text-gray-500">Sin comprobantes.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-4 py-3 border-t border-gray-200 flex flex-col sm:flex-row items-center justify-between gap-3">
                    <div class="text-xs text-gray-500">Mostrando {{ comprobantes.from ?? comprobantes.data.length }}-{{ comprobantes.to ?? comprobantes.data.length }} de {{ comprobantes.total ?? comprobantes.data.length }} (pág. {{ comprobantes.current_page ?? 1 }} de {{ comprobantes.last_page ?? 1 }})</div>
                    <div class="flex flex-wrap gap-1">
                        <template v-if="comprobantes.links?.length">
                            <button v-for="link in comprobantes.links" :key="link.label" :disabled="!link.url" @click="goToPage(link.url)" v-html="translateLabel(link.label)" :class="['px-3 py-1 text-xs rounded border', link.active ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-700 hover:bg-gray-50', !link.url ? 'opacity-50 cursor-not-allowed' : '']" />
                        </template>
                        <template v-else>
                            <button :disabled="!(comprobantes.current_page > 1)" @click="goToPageNum(comprobantes.current_page - 1)" class="px-3 py-1 text-xs rounded border bg-white hover:bg-gray-50 disabled:opacity-50">Anterior</button>
                            <button :disabled="!(comprobantes.current_page < comprobantes.last_page)" @click="goToPageNum(comprobantes.current_page + 1)" class="px-3 py-1 text-xs rounded border bg-white hover:bg-gray-50 disabled:opacity-50">Siguiente</button>
                        </template>
                    </div>
                </div>
            </div>

            <DialogModal :show="!!editandoManual" :max-width="esCargaDirectaEditando ? '6xl' : '2xl'" @close="editandoManual = false">
                <template #title>{{ esCargaDirectaEditando ? 'Editar factura pendiente de ARCA' : 'Editar comprobante manual' }}</template>
                <template #content>
                    <form class="space-y-4" @submit.prevent="guardarEdicionManual">
                        <InputError v-if="esCargaDirectaEditando" :message="facturaManualForm.errors.comprobante" />
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Cliente facturado" />
                                <select v-model="facturaManualForm.facturar_cuenta_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                    <option value="">Seleccionar cliente...</option>
                                    <option v-for="cuenta in cuentas" :key="cuenta.id" :value="cuenta.id">{{ cuenta.nombre_cuenta || cuenta.tercero?.razon_social }} · {{ cuenta.tercero?.cuit || 'Sin CUIT' }}</option>
                                </select>
                                <InputError :message="facturaManualForm.errors.facturar_cuenta_id" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Destinatario / entrega" />
                                <select v-model="facturaManualForm.entrega_cuenta_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                    <option value="">Seleccionar destinatario...</option>
                                    <option v-for="cuenta in cuentas" :key="cuenta.id" :value="cuenta.id">{{ cuenta.nombre_cuenta || cuenta.tercero?.razon_social }} · {{ cuenta.tercero?.cuit || 'Sin CUIT' }}</option>
                                </select>
                                <InputError :message="facturaManualForm.errors.entrega_cuenta_id" />
                            </div>
                            <div v-if="esCargaDirectaEditando" class="sm:col-span-2 lg:col-span-3 grid grid-cols-1 gap-3 rounded-md border border-gray-200 p-3 sm:grid-cols-3">
                                <div>
                                    <InputLabel value="Origen / remitente" />
                                    <select v-model="facturaManualForm.origen_cuenta_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                        <option value="">Seleccionar origen...</option>
                                        <option v-for="cuenta in cuentas" :key="cuenta.id" :value="cuenta.id">{{ cuenta.nombre_cuenta || cuenta.tercero?.razon_social }}</option>
                                    </select>
                                    <InputError :message="facturaManualForm.errors.origen_cuenta_id" />
                                </div>
                                <div>
                                    <InputLabel value="Destino / entrega" />
                                    <select v-model="facturaManualForm.destino_cuenta_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                        <option value="">Seleccionar destino...</option>
                                        <option v-for="cuenta in cuentas" :key="cuenta.id" :value="cuenta.id">{{ cuenta.nombre_cuenta || cuenta.tercero?.razon_social }}</option>
                                    </select>
                                    <InputError :message="facturaManualForm.errors.destino_cuenta_id" />
                                </div>
                                <label class="flex items-center gap-2 self-end pb-2 text-sm text-gray-700">
                                    <input v-model="facturaManualForm.facturar_a_destino" type="checkbox" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                                    Facturar al destino
                                </label>
                                <InputError class="sm:col-span-3" :message="facturaManualForm.errors.facturar_a_destino" />
                            </div>
                            <div>
                                <InputLabel value="Fecha de emisión" />
                                <TextInput v-model="facturaManualForm.fecha_emision" type="date" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.fecha_emision" />
                            </div>
                            <div>
                                <InputLabel value="Moneda" />
                                <select v-model="facturaManualForm.moneda" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                    <option v-for="moneda in ['ARS', 'USD', 'EUR', 'BRL']" :key="moneda" :value="moneda">{{ moneda }}</option>
                                </select>
                                <InputError :message="facturaManualForm.errors.moneda" />
                            </div>
                            <div>
                                <InputLabel value="Tipo de comprobante" />
                                <select v-model="facturaManualForm.tipo_arca" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                    <option v-if="!esCargaDirectaEditando" value="">Comprobante manual sin tipo ARCA</option>
                                    <option v-if="!esCargaDirectaEditando" value="nota_credito_manual">Nota de crédito manual</option>
                                    <option v-if="!esCargaDirectaEditando" value="nota_debito_manual">Nota de débito manual</option>
                                    <optgroup label="Facturas ARCA">
                                        <option v-for="tipo in arcaTiposFacturaManual.filter((tipo) => ['1', '6', '11', '201', '206', '211', '19', '34', '51'].includes(tipo.codigo) && (!esCargaDirectaEditando || ['1', '6', '11', '201', '206', '211'].includes(tipo.codigo)))" :key="tipo.codigo" :value="tipo.codigo">{{ tipo.descripcion }}</option>
                                    </optgroup>
                                    <optgroup v-if="!esCargaDirectaEditando" label="Notas de débito ARCA">
                                        <option v-for="tipo in arcaTiposFacturaManual.filter((tipo) => ['2', '7', '12', '20', '35', '52', '202', '207', '212'].includes(tipo.codigo))" :key="tipo.codigo" :value="tipo.codigo">{{ tipo.descripcion }}</option>
                                    </optgroup>
                                    <optgroup v-if="!esCargaDirectaEditando" label="Notas de crédito ARCA">
                                        <option v-for="tipo in arcaTiposFacturaManual.filter((tipo) => ['3', '8', '13', '21', '36', '53', '203', '208', '213'].includes(tipo.codigo))" :key="tipo.codigo" :value="tipo.codigo">{{ tipo.descripcion }}</option>
                                    </optgroup>
                                </select>
                                <InputError :message="facturaManualForm.errors.tipo_arca" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Total" />
                                <TextInput v-model="facturaManualForm.total" type="number" min="0.01" step="0.01" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.total" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Subtotal neto" />
                                <TextInput v-model="facturaManualForm.subtotal" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.subtotal" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="IVA" />
                                <TextInput v-model="facturaManualForm.iva_total" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.iva_total" />
                            </div>
                            <div>
                                <InputLabel value="Otros tributos" />
                                <TextInput v-model="facturaManualForm.tributos_total" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.tributos_total" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Punto de venta" />
                                <TextInput v-model="facturaManualForm.arca_punto_venta" type="number" min="1" max="9999" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.arca_punto_venta" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Número" />
                                <TextInput v-model="facturaManualForm.arca_numero" type="number" min="1" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.arca_numero" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="CAE" />
                                <TextInput v-model="facturaManualForm.arca_cae" type="text" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.arca_cae" />
                            </div>
                            <div v-if="!esCargaDirectaEditando">
                                <InputLabel value="Vencimiento CAE" />
                                <TextInput v-model="facturaManualForm.arca_cae_vto" type="date" class="mt-1 block w-full" />
                                <InputError :message="facturaManualForm.errors.arca_cae_vto" />
                            </div>
                        </div>
                        <section v-if="esCargaDirectaEditando" class="space-y-3 rounded-md border border-gray-200 p-3">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <h4 class="text-sm font-semibold text-gray-800">Detalle de los envíos</h4>
                                <div class="w-32">
                                    <InputLabel value="IVA (%)" />
                                    <TextInput v-model.number="facturaManualForm.iva_porcentaje" type="number" min="0" max="100" step="0.1" class="mt-1 block w-full" :disabled="facturaSinIvaEditando" />
                                    <span v-if="facturaSinIvaEditando" class="text-[10px] text-gray-500">Empresa factura sin IVA</span>
                                </div>
                            </div>
                            <InputError :message="facturaManualForm.errors.items" />
                            <div class="space-y-2">
                                <article v-for="(item, index) in facturaManualForm.items" :key="item.pedido_id" class="grid grid-cols-1 gap-2 rounded border border-gray-100 bg-gray-50 p-2 sm:grid-cols-4 lg:grid-cols-8">
                                    <div class="sm:col-span-2 lg:col-span-3">
                                        <InputLabel :value="`Envío ${index + 1} · Descripción`" />
                                        <TextInput v-model="item.descripcion" type="text" class="mt-1 block w-full" />
                                    </div>
                                    <div>
                                        <InputLabel value="Cantidad" />
                                        <TextInput v-model.number="item.cantidad" type="number" min="1" step="1" class="mt-1 block w-full" />
                                    </div>
                                    <div>
                                        <InputLabel value="Unidad" />
                                        <select v-model="item.tipo" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                            <option value="bultos">Bultos</option>
                                            <option value="palets">Palets</option>
                                        </select>
                                    </div>
                                    <div>
                                        <InputLabel value="Valor declarado" />
                                        <TextInput v-model.number="item.valor_declarado" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                                    </div>
                                    <div>
                                        <InputLabel value="Flete" />
                                        <TextInput v-model.number="item.importe" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                                    </div>
                                    <div>
                                        <InputLabel value="Seguro" />
                                        <TextInput v-model.number="item.seguro" type="number" min="0" step="0.01" class="mt-1 block w-full" :disabled="!item.cobrar_seguro" />
                                        <label class="mt-1 flex items-center gap-1 text-[10px] text-gray-600"><input v-model="item.cobrar_seguro" type="checkbox" class="rounded border-gray-300" /> Incluir</label>
                                    </div>
                                    <div>
                                        <InputLabel value="Contrarreembolso" />
                                        <TextInput v-model.number="item.cr" type="number" min="0" step="0.01" class="mt-1 block w-full" :disabled="!item.cobrar_cr" />
                                        <label class="mt-1 flex items-center gap-1 text-[10px] text-gray-600"><input v-model="item.cobrar_cr" type="checkbox" class="rounded border-gray-300" /> Incluir</label>
                                    </div>
                                    <div class="sm:col-span-2 lg:col-span-2">
                                        <InputLabel value="Remito" />
                                        <TextInput v-model="item.remito" type="text" class="mt-1 block w-full" />
                                    </div>
                                    <InputError class="sm:col-span-4 lg:col-span-8" :message="facturaManualForm.errors[`items.${index}.importe`] || facturaManualForm.errors[`items.${index}.pedido_id`]" />
                                </article>
                                <div v-if="!facturaManualForm.items.length" class="text-sm text-amber-700">La factura no tiene envíos editables asociados.</div>
                            </div>
                            <div class="flex flex-wrap justify-end gap-x-6 gap-y-1 border-t pt-2 text-right text-xs">
                                <span>Subtotal: {{ formatNum(totalesCargaDirecta.subtotal) }}</span>
                                <span>IVA: {{ formatNum(totalesCargaDirecta.iva) }}</span>
                                <strong>Total: {{ facturaManualForm.moneda }} {{ formatNum(totalesCargaDirecta.total) }}</strong>
                            </div>
                        </section>
                        <label v-if="!esCargaDirectaEditando" class="flex items-center gap-2 text-sm text-gray-700">
                            <input v-model="facturaManualForm.discrimina" type="checkbox" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                            La factura discrimina subtotal e IVA
                        </label>
                        <label v-if="!esCargaDirectaEditando" class="flex items-center gap-2 text-sm text-gray-700">
                            <input v-model="facturaManualForm.disponible_para_hoja_ruta" type="checkbox" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                            Disponible para hoja de ruta
                        </label>
                        <div>
                            <InputLabel value="Observación" />
                            <textarea v-model="facturaManualForm.observacion" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"></textarea>
                            <InputError :message="facturaManualForm.errors.observacion" />
                        </div>
                    </form>
                </template>
                <template #footer>
                    <SecondaryButton type="button" @click="editandoManual = false">Cancelar</SecondaryButton>
                    <PrimaryButton class="ms-3" :disabled="facturaManualForm.processing" @click="guardarEdicionManual">
                        {{ facturaManualForm.processing ? 'Guardando...' : 'Guardar cambios' }}
                    </PrimaryButton>
                </template>
            </DialogModal>
        </div>
    </AppLayout>
</template>


