<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DialogModal from '@/Components/DialogModal.vue';
import TextInput from '@/Components/TextInput.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const page = usePage();
let recargandoBancos = false;
let ultimaRecargaBancos = 0;

const recargarBancosAlVolver = () => {
    if (document.visibilityState !== 'visible' || recargandoBancos || Date.now() - ultimaRecargaBancos < 1500) return;

    ultimaRecargaBancos = Date.now();
    recargandoBancos = true;
    router.reload({
        only: ['bancos'],
        preserveState: true,
        preserveScroll: true,
        onFinish: () => { recargandoBancos = false; },
    });
};

onMounted(() => {
    document.addEventListener('visibilitychange', recargarBancosAlVolver);
    window.addEventListener('focus', recargarBancosAlVolver);
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', recargarBancosAlVolver);
    window.removeEventListener('focus', recargarBancosAlVolver);
});

const props = defineProps({
    cuenta: Object,
    movimientos: Array,
    comprobantes: Array,
    saldoTotalGlobal: Array,
    saldosPorEmpresa: Array,
    saldos: Object,
    bancos: Array,
    preRecibos: Array,
    mailPreferences: Object,
    receiptEmailAvailable: Boolean,
    preReceiptEmailAvailable: Boolean,
    returnTo: String,
});

const roles = computed(() => page.props.tt?.roles || []);
const puedeAutorizarNotasArca = computed(() => roles.value.some((role) => ['admin', 'facturacion', 'cobranzas', 'cobranzas_admin'].includes(role)));
const esSoloCobrador = computed(() => roles.value.includes('cobrador') && !roles.value.includes('cobranzas_admin') && !roles.value.includes('admin'));
const comprobantesOpen = ref(false);
const movimientosOpen = ref(false);
const eliminandoNotaPendienteId = ref(null);

const ajusteForm = useForm({ tipo: 'ajuste_debito', fecha: new Date().toISOString().slice(0, 10), moneda: 'ARS', importe: '', observacion: '' });
const notaForm = useForm({ tipo: 'nota_debito_manual', fecha: new Date().toISOString().slice(0, 10), moneda: 'ARS', importe: '', iva_pct: '21', motivo: '', comprobante_origen_id: '' });
const vincularNotaForm = useForm({ comprobante_origen_id: '' });
const emailPendientesForm = useForm({});
const confirmingPreReciboId = ref(null);
const savingPreReciboId = ref(null);
const preReciboPaymentErrors = ref({});

const preReciboEmailDefault = () => !!props.preReceiptEmailAvailable && props.mailPreferences?.auto_send_pre_receipts_default !== false;
const preReciboEmailChecks = ref(Object.fromEntries((props.preRecibos || []).map((preRecibo) => [preRecibo.id, preReciboEmailDefault()])));
const enviarPreReciboEmail = (preReciboId) => preReciboEmailChecks.value[preReciboId] ?? preReciboEmailDefault();
const normalizarMedioPreRecibo = (medio) => ({
    ef: 'efectivo',
    efectivo: 'efectivo',
    transf: 'transferencia',
    transferencia: 'transferencia',
    cheque: 'cheque_tercero',
    cheque_tercero: 'cheque_tercero',
    cheque_propio: 'cheque_propio',
})[String(medio || '').toLowerCase()] || 'efectivo';
const preReciboPaymentForms = ref(Object.fromEntries((props.preRecibos || []).map((preRecibo) => [preRecibo.id, {
    items: (preRecibo.items || []).map((item) => {
        const detalle = item.detalle || {};
        const tipoCheque = detalle.tipo || (String(detalle.numero || '').startsWith('E') ? 'echeq' : 'fisico');

        return {
            id: item.id,
            importe: item.importe,
            moneda: item.moneda,
            medio: normalizarMedioPreRecibo(item.medio),
            cheque_tipo: tipoCheque,
            cheque_numero: detalle.numero || '',
            cheque_banco: detalle.banco || '',
            cheque_titular: detalle.titular || '',
            cheque_fecha_vencimiento: detalle.fecha_vencimiento || '',
            referencia: detalle.referencia || '',
        };
    }),
}])));
const itemsFormaPago = (preReciboId) => preReciboPaymentForms.value[preReciboId]?.items || [];
const payloadFormaPago = (preReciboId) => ({
    items: itemsFormaPago(preReciboId).map((item) => ({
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
const guardarMediosPagoPreRecibo = (preRecibo) => {
    if (savingPreReciboId.value || confirmingPreReciboId.value) return;
    savingPreReciboId.value = preRecibo.id;
    preReciboPaymentErrors.value[preRecibo.id] = '';
    router.put(route('cobranzas.pre-recibos.items.update', preRecibo.id), payloadFormaPago(preRecibo.id), {
        preserveScroll: true,
        onError: (errors) => { preReciboPaymentErrors.value[preRecibo.id] = Object.values(errors).flat().join(' '); },
        onFinish: () => { savingPreReciboId.value = null; },
    });
};
const confirmarPreReciboDesdeCuenta = (preRecibo) => {
    if (confirmingPreReciboId.value || savingPreReciboId.value) return;
    if (!window.confirm(`¿Confirmar el pre-recibo #${preRecibo.id} y generar su recibo definitivo?`)) return;

    confirmingPreReciboId.value = preRecibo.id;
    preReciboPaymentErrors.value[preRecibo.id] = '';
    router.post(route('cobranzas.pre-recibos.confirm', {
        preRecibo: preRecibo.id,
        return_to: route('cobranzas.ctacte.show', { cuenta: props.cuenta.id, return_to: props.returnTo }),
    }), {
        send_email: enviarPreReciboEmail(preRecibo.id),
        ...payloadFormaPago(preRecibo.id),
    }, {
        preserveScroll: true,
        onError: (errors) => { preReciboPaymentErrors.value[preRecibo.id] = Object.values(errors).flat().join(' '); },
        onFinish: () => { confirmingPreReciboId.value = null; },
    });
};

const reciboForm = useForm({
    fecha: new Date().toISOString().slice(0, 10),
    moneda: 'ARS',
    comprobante_ids: [],
    send_email: !!props.receiptEmailAvailable && props.mailPreferences?.auto_send_receipts_default !== false,
    retenciones: {
        iibb: { descripcion: '', importe: '' },
        iva: { descripcion: '', importe: '' },
        ganancias: { descripcion: '', importe: '' },
    },
    items: [
        { medio: 'efectivo', importe: '', detalle: '', moneda: 'ARS', banco_id: '', cheque_tipo: '', cheque_numero: '', cheque_banco: '', cheque_fecha_vencimiento: '', cheque_titular: '' },
    ],
});

const retencionesTotal = computed(() => Object.values(reciboForm.retenciones || {})
    .reduce((sum, retencion) => sum + (parseFloat(retencion?.importe) || 0), 0));

const reciboTotal = computed(() => reciboForm.items
    .reduce((sum, item) => sum + (parseFloat(item.importe) || 0), 0) + retencionesTotal.value);
const ultimoCheque = computed(() => [...reciboForm.items].reverse().find((item) => item.medio === 'cheque_tercero') || null);
const chequesDuplicados = computed(() => {
    const vistos = new Map();
    const duplicados = [];

    reciboForm.items.forEach((item, index) => {
        if (item.medio !== 'cheque_tercero') return;

        const numero = String(item.cheque_numero || '').trim().replace(/\s+/g, '').toLowerCase();
        if (!numero) return;

        const clave = [
            String(item.cheque_tipo || '').trim().toLowerCase(),
            numero,
            String(item.cheque_banco || '').trim().toLowerCase(),
        ].join('|');

        if (vistos.has(clave)) {
            duplicados.push({ primero: vistos.get(clave) + 1, repetido: index + 1 });
        } else {
            vistos.set(clave, index);
        }
    });

    return duplicados;
});

const esCredito = (tipo) => {
    const t = String(tipo || '');
    return t.startsWith('nota_credito') || t.startsWith('ajuste_credito') || t === 'pago_a_cuenta';
};
const esNotaPendienteArca = (comprobante) => {
    const tipo = String(comprobante?.tipo || '');
    return (tipo.startsWith('nota_credito') || tipo.startsWith('nota_debito'))
        && comprobante.estado !== 'anulada'
        && (!!comprobante.requiere_autorizacion_arca || ['nota_credito_manual', 'nota_debito_manual'].includes(tipo))
        && !comprobante.arca_cae;
};
const comprobanteConMotivoArca = ref(null);
const motivoArcaOpen = ref(false);
const tieneMotivoArca = (comprobante) => {
    const resultado = String(comprobante?.arca_resultado || '').toUpperCase();

    return !comprobante?.arca_cae
        && (!!comprobante?.arca_error || resultado === 'R' || resultado === 'ERROR');
};
const abrirMotivoArca = (comprobante) => {
    comprobanteConMotivoArca.value = comprobante;
    motivoArcaOpen.value = true;
};
const motivoArcaTexto = (comprobante) => comprobante?.arca_error
    || `ARCA respondió con resultado ${comprobante?.arca_resultado || 'R'}, sin detallar la causa.`;
const esNotaManualSinArca = (comprobante) => comprobante?.tipo === 'nota_credito_manual'
    && comprobante.estado !== 'anulada'
    && !comprobante.arca_cae
    && !comprobante.comprobante_origen_id;
const notaManualParaVincular = ref(null);
const vincularNotaArcaOpen = ref(false);
const abrirVincularNotaArca = (comprobante) => {
    notaManualParaVincular.value = comprobante;
    vincularNotaForm.reset();
    vincularNotaForm.clearErrors();
    vincularNotaArcaOpen.value = true;
};
const vincularNotaArca = () => {
    if (!notaManualParaVincular.value || !vincularNotaForm.comprobante_origen_id || vincularNotaForm.processing) return;

    vincularNotaForm.post(route('cobranzas.ctacte.notas.vincular-arca', {
        cuenta: props.cuenta.id,
        comprobante: notaManualParaVincular.value.id,
    }), {
        preserveScroll: true,
        onSuccess: () => {
            vincularNotaArcaOpen.value = false;
            notaManualParaVincular.value = null;
            comprobantesOpen.value = true;
        },
    });
};
const eliminarNotaPendienteArca = (comprobante) => {
    if (!esNotaPendienteArca(comprobante) || eliminandoNotaPendienteId.value) return;
    const mensaje = ['nota_credito_manual', 'nota_debito_manual'].includes(comprobante.tipo)
        ? `¿Eliminar la ${tipoLabel(comprobante.tipo)} ${comprobanteNumero(comprobante)}? Se quitará también de la cuenta corriente.`
        : `¿Eliminar la ${tipoLabel(comprobante.tipo)} ${comprobanteNumero(comprobante)} pendiente de autorización ARCA?`;
    if (!window.confirm(mensaje)) return;

    eliminandoNotaPendienteId.value = comprobante.id;
    router.delete(route('operacion.comprobantes.nota-pendiente.destroy', comprobante.id), {
        preserveScroll: true,
        onSuccess: () => {
            reciboForm.comprobante_ids = reciboForm.comprobante_ids.filter((id) => String(id) !== String(comprobante.id));
        },
        onFinish: () => { eliminandoNotaPendienteId.value = null; },
    });
};

const comprobantesPendientes = computed(() => {
    return (props.comprobantes || []).filter(c => {
        if (c.is_pagada) return false;
        const pend = parseFloat(c.pendiente ?? c.total);
        return Math.abs(pend) > 0.01;
    });
});
const facturasOrigenArca = computed(() => (props.comprobantes || [])
    .filter((comprobante) => {
        const esNotaDebitoInterna = comprobante.tipo === 'nota_debito_manual'
            && !comprobante.arca_cae
            && !comprobante.requiere_autorizacion_arca;
        const tipoPermitido = [
        'factura_interna', 'factura_a', 'factura_b', 'factura_c', 'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
        'nota_credito_interna', 'nota_credito_a', 'nota_credito_b', 'nota_credito_c',
        'nota_debito_interna', 'nota_debito_a', 'nota_debito_b', 'nota_debito_c', 'nota_debito_manual',
        ].includes(comprobante.tipo);
        const tipoArcaPermitido = ['FA', 'FB', 'FC', 'FCA', 'FCB', 'FCC', 'NCA', 'NCB', 'NCC', 'NDA', 'NDB', 'NDC', '1', '01', '2', '02', '3', '03', '6', '06', '7', '07', '8', '08', '11', '12', '13', '201', '202', '203', '206', '207', '208', '211', '212', '213']
            .includes(String(comprobante.arca_tipo_cbte || '').trim().toUpperCase());

        return tipoPermitido
            && comprobante.estado !== 'anulada'
            && (esNotaDebitoInterna || (!!comprobante.arca_cae && tipoArcaPermitido));
    })
    .sort((a, b) => Number(b.id) - Number(a.id)));
const facturasOrigenArcaPara = (nota) => facturasOrigenArca.value.filter((origen) => {
    const esNotaDebitoInterna = origen.tipo === 'nota_debito_manual' && !origen.arca_cae;
    if (esNotaDebitoInterna) return nota?.tipo === 'nota_credito_manual';

    const esFactura = ['factura_interna', 'factura_a', 'factura_b', 'factura_c', 'factura_credito_a', 'factura_credito_b', 'factura_credito_c'].includes(origen.tipo);
    const esNotaCredito = String(origen.tipo || '').startsWith('nota_credito');
    const esNotaDebito = String(origen.tipo || '').startsWith('nota_debito');

    return nota?.tipo === 'nota_debito_manual'
        ? esFactura || esNotaCredito || esNotaDebito
        : esFactura || esNotaDebito;
});
const seleccionarOrigenNota = (nota) => {
    const origen = facturasOrigenArca.value.find((comprobante) => String(comprobante.id) === String(nota.comprobante_origen_id));
    if (origen) nota.moneda = origen.moneda;
};
const emailPreviewOpen = ref(false);
const emailPreviewTotals = computed(() => {
    const totals = new Map();

    comprobantesPendientes.value.forEach((documento) => {
        const moneda = documento.moneda || 'ARS';
        const resumen = totals.get(moneda) || { moneda, a_pagar: 0, creditos: 0, saldo_neto: 0 };
        const pendiente = Number(documento.pendiente ?? documento.total ?? 0);

        if (documento.is_credit || pendiente < 0) {
            resumen.creditos += Math.abs(pendiente);
        } else {
            resumen.a_pagar += pendiente;
        }
        resumen.saldo_neto = resumen.a_pagar - resumen.creditos;
        totals.set(moneda, resumen);
    });

    return [...totals.values()].sort((a, b) => a.moneda.localeCompare(b.moneda));
});
const comprobantesSeleccionados = computed(() => (reciboForm.comprobante_ids || [])
    .map((id) => props.comprobantes.find((comprobante) => String(comprobante.id) === String(id)))
    .filter(Boolean));
const notasCreditoSeleccionadas = computed(() => comprobantesSeleccionados.value.filter((comprobante) => esCredito(comprobante.tipo) && String(comprobante.tipo).startsWith('nota_credito')));
const facturasSeleccionadas = computed(() => comprobantesSeleccionados.value.filter((comprobante) => !esCredito(comprobante.tipo) && parseFloat(comprobante.pendiente ?? comprobante.total) > 0.01));
const creditosSeleccionadosTotal = computed(() => comprobantesSeleccionados.value
    .filter((comprobante) => comprobante.is_credit || esCredito(comprobante.tipo) || parseFloat(comprobante.pendiente ?? comprobante.total) < 0)
    .reduce((sum, comprobante) => sum + Math.abs(parseFloat(comprobante.pendiente ?? comprobante.total) || 0), 0));
const imputandoCredito = ref(false);
const errorImputacionCredito = ref('');
const flashSuccess = computed(() => page.props.tt?.flash?.success || page.props.flash?.success || null);
const flashError = computed(() => page.props.tt?.flash?.error || page.props.flash?.error || null);

const selectedComprobantesTotal = computed(() => {
    return (reciboForm.comprobante_ids || []).reduce((sum, id) => {
        const c = props.comprobantes.find(c => String(c.id) === String(id));
        if (!c) return sum;
        const pendiente = parseFloat(c.pendiente ?? c.total);
        // Para pago_a_cuenta y notas, usar pendiente directo (ya con signo)
        if (c.is_credit || c.tipo === 'pago_a_cuenta') return sum + pendiente;
        return sum + pendiente;
    }, 0);
});

const submitRecibo = () => {
    if (chequesDuplicados.value.length) return;
    if (notasCreditoSeleccionadas.value.length) {
        errorImputacionCredito.value = 'Primero imputá las notas de crédito seleccionadas a las facturas.';
        return;
    }
    const realIds = reciboForm.comprobante_ids.filter(id => Number.isInteger(Number(id)));
    reciboForm.comprobante_ids = realIds;
    reciboForm.post(route('cobranzas.ctacte.recibos.store', { cuenta: props.cuenta.id, return_to: props.returnTo }), { preserveScroll: true });
};

const imputarNotasCredito = () => {
    if (!notasCreditoSeleccionadas.value.length || !facturasSeleccionadas.value.length || imputandoCredito.value) return;

    imputandoCredito.value = true;
    errorImputacionCredito.value = '';
    router.post(route('cobranzas.ctacte.notas-credito.imputar', props.cuenta.id), {
        comprobante_ids: comprobantesSeleccionados.value.map((comprobante) => comprobante.id),
    }, {
        preserveScroll: true,
        onSuccess: () => {
            reciboForm.comprobante_ids = [];
            errorImputacionCredito.value = '';
        },
        onError: (errors) => {
            errorImputacionCredito.value = errors.comprobante_ids || 'No se pudieron imputar las notas de crédito seleccionadas.';
        },
        onFinish: () => { imputandoCredito.value = false; },
    });
};

const agregarItem = () => {
    reciboForm.items.push({ medio: 'efectivo', importe: '', detalle: '', moneda: reciboForm.moneda, banco_id: '', cheque_tipo: '', cheque_numero: '', cheque_banco: '', cheque_fecha_vencimiento: '', cheque_titular: '' });
};

const agregarSimilar = () => {
    if (ultimoCheque.value) reciboForm.items.push({ ...ultimoCheque.value });
};

const quitarItem = (idx) => {
    if (reciboForm.items.length > 1) {
        reciboForm.items.splice(idx, 1);
    }
};

const esCheque = (medio) => medio === 'cheque_tercero';

const submitAjuste = () => ajusteForm.post(route('cobranzas.ctacte.ajustes.store', props.cuenta.id), { preserveScroll: true });
const submitNota = () => notaForm.post(route('cobranzas.ctacte.notas.store', props.cuenta.id), {
    preserveScroll: true,
    onSuccess: () => { comprobantesOpen.value = true; },
});
const notaIva = computed(() => {
    if (!['nota_debito_manual', 'nota_credito_manual'].includes(notaForm.tipo) || notaForm.comprobante_origen_id) return 0;
    const total = Number(notaForm.importe || 0);
    const alicuota = Number(notaForm.iva_pct || 0);
    return total > 0 ? Math.round((total * alicuota / (100 + alicuota) + Number.EPSILON) * 100) / 100 : 0;
});
const notaNeto = computed(() => Math.round(((Number(notaForm.importe || 0) - notaIva.value) + Number.EPSILON) * 100) / 100);
const cambiarTipoNota = () => {
    if (!['nota_credito_manual', 'nota_debito_manual'].includes(notaForm.tipo)) notaForm.comprobante_origen_id = '';
};
const autorizandoNotaArcaId = ref(null);
const autorizarNotaArca = (comprobante) => {
    const tipo = comprobante.comprobante_origen?.arca_tipo_cbte;
    if (!puedeAutorizarNotasArca.value || !tipo || autorizandoNotaArcaId.value) return;

    autorizandoNotaArcaId.value = comprobante.id;
    router.post(route('operacion.comprobantes.autorizar-arca', comprobante.id), { tipo }, {
        preserveScroll: true,
        onFinish: () => { autorizandoNotaArcaId.value = null; },
    });
};
const puedeAutorizarNotaArca = (comprobante) => puedeAutorizarNotasArca.value
    && ['nota_credito_interna', 'nota_debito_interna'].includes(comprobante.tipo)
    && esNotaPendienteArca(comprobante)
    && !!comprobante.comprobante_origen?.arca_tipo_cbte;
const enviarPendientesPorEmail = () => {
    emailPendientesForm.clearErrors();
    emailPreviewOpen.value = true;
};
const confirmarEnvioPendientes = () => emailPendientesForm.post(route('cobranzas.ctacte.email-pendientes', props.cuenta.id), {
    preserveScroll: true,
    onSuccess: () => { emailPreviewOpen.value = false; },
});
const numeroPendiente = (documento) => typeof documento.id === 'string'
    ? (documento.numero_interno || documento.numero || documento.id)
    : comprobanteNumero(documento);

const eliminarRecibo = (reciboId) => {
    if (!confirm('¿Eliminar recibo? Esta accion no se puede deshacer.')) return;
    router.delete(route('cobranzas.recibos.destroy', reciboId), { preserveScroll: true });
};

const tipoLabel = (tipo) => {
    const map = {
        factura_interna: 'Factura',
        factura_manual: 'Factura',
        factura_a: 'Factura A',
        factura_b: 'Factura B',
        factura_c: 'Factura C',
        factura_e: 'Factura E',
        factura_m: 'Factura M',
        factura_credito_a: 'Factura de crédito A',
        factura_credito_b: 'Factura de crédito B',
        factura_credito_c: 'Factura de crédito C',
        nota_debito_manual: 'Nota debito',
        nota_credito_manual: 'Nota credito',
        nota_debito_interna: 'Nota debito',
        nota_credito_interna: 'Nota credito',
        nota_debito_a: 'Nota de débito A',
        nota_debito_b: 'Nota de débito B',
        nota_debito_c: 'Nota de débito C',
        nota_debito_e: 'Nota de débito E',
        nota_debito_m: 'Nota de débito M',
        nota_credito_a: 'Nota de crédito A',
        nota_credito_b: 'Nota de crédito B',
        nota_credito_c: 'Nota de crédito C',
        nota_credito_e: 'Nota de crédito E',
        nota_credito_m: 'Nota de crédito M',
        ajuste_debito: 'Ajuste debito',
        ajuste_credito: 'Ajuste credito',
        pago_a_cuenta: 'Pago a cuenta',
    };
    return map[tipo] || tipo;
};
const formatFecha = (value) => {
    if (!value) return '-';
    const s = String(value).slice(0, 10);
    const d = new Date(s + 'T12:00:00');
    if (isNaN(d.getTime())) return s.split('-').reverse().join('-');
    const dd = String(d.getDate()).padStart(2, '0');
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const yyyy = d.getFullYear();
    return `${dd}-${mm}-${yyyy}`;
};
const comprobanteNumero = (c) => {
    if (c.arca_punto_venta && c.arca_numero) {
        return String(parseInt(c.arca_punto_venta)) + '-' + String(c.arca_numero).padStart(8, '0');
    }
    if (c.numero_interno) return '#' + c.numero_interno;
    return c.id ? `#${c.id}` : '-';
};
const formatNum = (n) => {
    const val = Number(n || 0);
    return val.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};
</script>

<template>
    <AppLayout :title="`Cuenta corriente #${cuenta.id}`">
        <Head :title="`Cuenta corriente #${cuenta.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Cuenta corriente</h2>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <span class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-base font-semibold text-indigo-900">{{ cuenta.tercero?.razon_social || '-' }}</span>
                        <span class="text-xs text-gray-500">CUIT {{ cuenta.tercero?.cuit || '-' }}</span>
                    </div>
                    <div v-if="cuenta.empresa?.razon_social" class="mt-1 text-xs text-gray-500">Empresa: {{ cuenta.empresa.razon_social }}</div>
                </div>
                <div class="flex flex-wrap items-center gap-2 justify-end">
                    <a v-if="roles.includes('admin')" :href="route('admin.bancos.index')" target="_blank" rel="noopener"><SecondaryButton>Bancos</SecondaryButton></a>
                    <a :href="route('cobranzas.ctacte.print', { cuenta: cuenta.id, tipo: 'pendientes' })" target="_blank" rel="noopener"><SecondaryButton>Imprimir pendientes</SecondaryButton></a>
                    <a :href="route('cobranzas.ctacte.print', { cuenta: cuenta.id, tipo: 'movimientos' })" target="_blank" rel="noopener"><SecondaryButton>Imprimir movimientos</SecondaryButton></a>
                    <PrimaryButton :disabled="!cuenta.email && !cuenta.emails_recibos || emailPendientesForm.processing" :title="cuenta.emails_recibos || cuenta.email ? `Enviar a ${cuenta.emails_recibos || cuenta.email}` : 'La cuenta no tiene email cargado'" @click="enviarPendientesPorEmail">
                        {{ emailPendientesForm.processing ? 'Enviando...' : 'Enviar pendientes por email' }}
                    </PrimaryButton>
                    <Link :href="returnTo"><SecondaryButton>Volver</SecondaryButton></Link>
                </div>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div v-if="flashSuccess" class="rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ flashSuccess }}</div>
            <div v-if="flashError" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ flashError }}</div>
            <div v-if="errorImputacionCredito" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ errorImputacionCredito }}</div>
            <div class="bg-white shadow sm:rounded-lg p-4 grid grid-cols-1 sm:grid-cols-4 gap-4">
                <div><div class="text-xs text-gray-500">Zona</div><div class="text-sm font-medium text-gray-900">{{ cuenta.zona?.nombre || 'Sin zona' }}</div></div>
                <div><div class="text-xs text-gray-500">Ciudad</div><div class="text-sm font-medium text-gray-900">{{ cuenta.localidad || 'Sin ciudad' }}</div></div>
                <div class="rounded-md border border-indigo-200 bg-indigo-50 px-3 py-2">
                    <div class="text-xs font-medium text-indigo-700">Saldo total</div>
                    <div class="text-lg font-semibold leading-6 text-indigo-900">{{ formatNum(saldos.saldo_total) }}</div>
                </div>
                <div><div class="text-xs text-gray-500">Vencido +30</div><div class="text-sm font-medium" :class="saldos.vencido_30 > 0 ? 'text-red-700' : 'text-gray-900'">{{ formatNum(saldos.vencido_30) }}</div></div>
                <div><div class="text-xs text-gray-500">Retenciones</div><div class="text-sm font-medium text-blue-700">{{ formatNum(saldos.retenciones) }}</div></div>
                <div><div class="text-xs text-gray-500">Saldo a cancelar</div><div class="text-sm font-medium" :class="saldos.saldo_a_cancelar > 0 ? 'text-green-700' : 'text-gray-900'">{{ formatNum(saldos.saldo_a_cancelar) }}</div></div>
            </div>

            <section v-if="saldosPorEmpresa?.length" class="rounded-lg border border-indigo-100 bg-white p-3 shadow-sm">
                <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-indigo-100 pb-2">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Saldo del cliente en todas las empresas</h3>
                        <p class="text-[11px] text-gray-500">N.º de cliente global {{ cuenta.numero_cliente || '-' }} · importes separados por moneda</p>
                    </div>
                    <div class="flex flex-wrap gap-3 text-xs font-semibold text-indigo-800">
                        <span v-for="total in saldoTotalGlobal || []" :key="total.moneda">Global {{ total.moneda }} {{ formatNum(total.saldo) }}</span>
                    </div>
                </div>
                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
                    <div v-for="empresaSaldo in saldosPorEmpresa" :key="empresaSaldo.empresa_id" class="rounded-md border border-gray-200 bg-gray-50 p-2">
                        <div class="text-xs font-semibold text-gray-800">{{ empresaSaldo.empresa }}</div>
                        <div v-if="empresaSaldo.saldos?.length" class="mt-1 flex flex-wrap gap-x-3 gap-y-1">
                            <span v-for="saldo in empresaSaldo.saldos" :key="saldo.moneda" class="text-xs font-mono text-gray-700">{{ saldo.moneda }} {{ formatNum(saldo.saldo) }}</span>
                        </div>
                        <div v-else class="mt-1 text-[10px] text-gray-400">Sin movimientos en cuenta corriente</div>
                    </div>
                </div>
            </section>

            <section v-if="preRecibos?.length" class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-4 py-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Pre-recibos pendientes de este cliente</h3>
                        <p class="mt-0.5 text-xs text-gray-500">Confirmalos desde acá para generar los recibos definitivos.</p>
                    </div>
                    <Link class="text-xs text-indigo-600 hover:text-indigo-800" :href="route('cobranzas.pre-recibos.index', { estado: 'borrador' })">Ver todos</Link>
                </div>
                <div class="divide-y divide-gray-100">
                    <article v-for="preRecibo in preRecibos" :key="preRecibo.id" class="flex flex-col gap-3 px-4 py-3">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                            <Link class="font-semibold text-indigo-700 hover:text-indigo-900" :href="route('cobranzas.pre-recibos.show', preRecibo.id)">Pre-recibo #{{ preRecibo.id }}</Link>
                            <span class="text-gray-500">{{ formatFecha(preRecibo.fecha) }}</span>
                            <span v-if="preRecibo.hoja_ruta_id" class="text-gray-500">Hoja #{{ preRecibo.hoja_ruta_id }}</span>
                            <span v-if="preRecibo.deposito" class="text-gray-500">{{ preRecibo.deposito }}</span>
                            <strong class="text-gray-800">{{ preRecibo.moneda }} {{ formatNum(preRecibo.total) }}</strong>
                        </div>
                        <div class="space-y-2 rounded-md border border-gray-200 bg-gray-50 p-2">
                            <div v-for="pago in itemsFormaPago(preRecibo.id)" :key="pago.id" class="rounded border border-gray-200 bg-white p-2">
                                <div class="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(12rem,1fr),auto] sm:items-center">
                                    <select v-model="pago.medio" :disabled="preRecibo.estado === 'confirmado'" class="block w-full rounded-md border-gray-300 text-xs">
                                        <option value="efectivo">Efectivo</option>
                                        <option value="transferencia">Transferencia</option>
                                        <option value="cheque_tercero">Cheque recibido</option>
                                        <option value="cheque_propio">Cheque propio</option>
                                    </select>
                                    <strong class="whitespace-nowrap text-right text-xs text-gray-700">{{ pago.moneda }} {{ formatNum(pago.importe) }}</strong>
                                </div>
                                <div v-if="['cheque_tercero', 'cheque_propio'].includes(pago.medio)" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-5">
                                    <select v-model="pago.cheque_tipo" :disabled="preRecibo.estado === 'confirmado'" class="rounded-md border-gray-300 text-xs">
                                        <option value="fisico">Cheque físico</option>
                                        <option value="echeq">E-cheq</option>
                                    </select>
                                    <input v-model="pago.cheque_numero" :disabled="preRecibo.estado === 'confirmado'" type="text" class="rounded-md border-gray-300 text-xs" placeholder="Número" />
                                    <input v-model="pago.cheque_banco" :disabled="preRecibo.estado === 'confirmado'" type="text" class="rounded-md border-gray-300 text-xs" placeholder="Banco" />
                                    <input v-model="pago.cheque_titular" :disabled="preRecibo.estado === 'confirmado'" type="text" class="rounded-md border-gray-300 text-xs" placeholder="Titular (opcional)" />
                                    <input v-model="pago.cheque_fecha_vencimiento" :disabled="preRecibo.estado === 'confirmado'" type="date" class="rounded-md border-gray-300 text-xs" aria-label="Vencimiento del cheque" />
                                </div>
                                <input v-else-if="pago.medio === 'transferencia'" v-model="pago.referencia" :disabled="preRecibo.estado === 'confirmado'" type="text" class="mt-2 block w-full rounded-md border-gray-300 text-xs" placeholder="Referencia de transferencia (opcional)" />
                            </div>
                            <div v-if="preReciboPaymentErrors[preRecibo.id]" class="text-xs text-red-700">{{ preReciboPaymentErrors[preRecibo.id] }}</div>
                            <div class="flex justify-end">
                                <SecondaryButton v-if="preRecibo.estado !== 'confirmado'" class="!px-2.5 !py-1 !text-xs" :disabled="savingPreReciboId === preRecibo.id || confirmingPreReciboId === preRecibo.id" @click="guardarMediosPagoPreRecibo(preRecibo)">
                                    {{ savingPreReciboId === preRecibo.id ? 'Guardando...' : 'Guardar forma de pago' }}
                                </SecondaryButton>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <ul v-if="!preRecibo.confirmable" class="list-inside list-disc text-[11px] text-amber-700">
                                <li v-for="error in preRecibo.errores_confirmacion" :key="error">{{ error }}</li>
                            </ul>
                            <label v-if="preReceiptEmailAvailable" class="flex items-center gap-1.5 text-xs text-gray-600">
                                <input v-model="preReciboEmailChecks[preRecibo.id]" type="checkbox" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                                Enviar recibo por email
                            </label>
                            <PrimaryButton class="!px-2.5 !py-1.5 !text-xs" :disabled="confirmingPreReciboId === preRecibo.id || savingPreReciboId === preRecibo.id" @click="confirmarPreReciboDesdeCuenta(preRecibo)">
                                {{ confirmingPreReciboId === preRecibo.id ? 'Confirmando...' : 'Confirmar' }}
                            </PrimaryButton>
                        </div>
                    </article>
                </div>
            </section>

            <div class="space-y-3">
                <div class="bg-white shadow sm:rounded-lg p-4">
                    <h3 class="text-sm font-semibold text-gray-900">Emitir recibo</h3>
                    <div class="mt-2 space-y-2">
                        <div class="grid grid-cols-2 gap-2">
                            <TextInput v-model="reciboForm.fecha" type="date" class="block w-full text-xs" />
                            <select v-model="reciboForm.moneda" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option>ARS</option><option>USD</option><option>EUR</option><option>BRL</option></select>
                        </div>
                        <InputError :message="reciboForm.errors.fecha" />
                        <InputError :message="reciboForm.errors.moneda" />
                        <fieldset class="border border-gray-200 rounded p-1 max-h-40 overflow-auto">
                            <legend class="text-xs text-gray-500 px-1">Comprobantes a cancelar (opcional)</legend>
                            <div class="min-w-[36rem]">
                                <div class="grid grid-cols-[auto,minmax(12rem,1fr),minmax(9rem,1fr),7rem,auto] items-center gap-1.5 border-b border-gray-200 py-1 text-[9px] font-medium uppercase tracking-wide text-gray-500">
                                    <span></span><span>Documento</span><span>Remitente</span><span class="text-right">Pendiente</span><span></span>
                                </div>
                                <div v-for="c in comprobantesPendientes" :key="c.id" class="grid grid-cols-[auto,minmax(12rem,1fr),minmax(9rem,1fr),7rem,auto] items-center gap-1.5 border-b border-gray-100 py-1">
                                    <input type="checkbox" :value="c.id" v-model="reciboForm.comprobante_ids" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500 size-3.5" />
                                    <span class="min-w-0 truncate text-xs" :class="c.is_credit ? 'text-green-600' : 'text-gray-700'">{{ tipoLabel(c.tipo) }} {{ comprobanteNumero(c) }} <span class="text-[10px] text-gray-400">{{ formatFecha(c.fecha_emision) }}</span></span>
                                    <span class="min-w-0 truncate text-xs text-gray-600" :title="c.remitente || ''">{{ c.remitente || '—' }}</span>
                                    <span class="whitespace-nowrap text-right font-mono text-xs tabular-nums" :class="c.is_credit ? 'font-medium text-green-600' : 'text-gray-700'">{{ c.moneda }} {{ formatNum(c.pendiente ?? c.total) }}</span>
                                    <div class="flex items-center justify-end gap-2">
                                        <button v-if="tieneMotivoArca(c)" type="button" class="text-[10px] text-amber-700 hover:text-amber-900 underline" @click="abrirMotivoArca(c)">Motivo ARCA</button>
                                        <button v-if="esNotaPendienteArca(c)" type="button" class="text-[10px] text-red-600 hover:text-red-800 disabled:opacity-50" :disabled="eliminandoNotaPendienteId === c.id" @click="eliminarNotaPendienteArca(c)">{{ eliminandoNotaPendienteId === c.id ? '...' : 'Eliminar' }}</button>
                                    </div>
                                </div>
                            </div>
                            <div v-if="!comprobantesPendientes.length" class="text-xs text-gray-400 py-0.5">Sin comprobantes pendientes</div>
                        </fieldset>
                        <div v-if="reciboForm.comprobante_ids.length" class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 pt-2 text-xs font-semibold">
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                                <span class="text-gray-800">Acumulado neto seleccionado: {{ formatNum(selectedComprobantesTotal) }}</span>
                                <span class="text-green-700">Crédito NC / recibos: −{{ formatNum(creditosSeleccionadosTotal) }}</span>
                            </div>
                            <button v-if="!notasCreditoSeleccionadas.length" type="button" class="text-indigo-600 hover:text-indigo-800 underline" @click="reciboForm.items[0].importe = selectedComprobantesTotal">Completar</button>
                        </div>
                        <div v-if="notasCreditoSeleccionadas.length" class="rounded border border-blue-200 bg-blue-50 p-2 text-xs text-blue-900">
                            Seleccioná las facturas destino y aplicá el crédito. Después, si queda saldo en efectivo o cheque, emití el recibo.
                            <PrimaryButton class="mt-2 !px-2 !py-1 !text-xs" :disabled="imputandoCredito || !facturasSeleccionadas.length" @click="imputarNotasCredito">
                                {{ imputandoCredito ? 'Imputando...' : 'Imputar créditos a facturas' }}
                            </PrimaryButton>
                        </div>
                        <InputError :message="reciboForm.errors.comprobante_ids" />

                        <div class="border border-gray-200 rounded p-2 space-y-2">
                            <div class="text-xs font-semibold text-gray-700 uppercase tracking-wider">Medios de pago</div>
                            <div v-for="(item, idx) in reciboForm.items" :key="idx" class="border border-gray-100 rounded p-1.5 space-y-1.5">
                                <div class="flex items-center gap-1.5">
                                    <select v-model="item.medio" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                                        <option value="efectivo">Efectivo</option>
                                        <option value="transferencia">Transferencia</option>
                                        <option value="cheque_tercero">Cheque tercero</option>
                                    </select>
                                    <TextInput v-model="item.importe" type="number" min="0.01" step="0.01" class="block w-28 text-xs" placeholder="Importe" />
                                    <button type="button" class="text-red-500 text-base leading-none font-bold" @click="quitarItem(idx)" :disabled="reciboForm.items.length <= 1">&times;</button>
                                </div>
                                <div v-if="item.medio === 'transferencia'">
                                    <select v-model="item.banco_id" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                                        <option value="">Cuenta bancaria receptora...</option>
                                        <option v-for="banco in bancos.filter((b) => b.es_propio)" :key="banco.id" :value="banco.id">{{ banco.nombre }}</option>
                                    </select>
                                    <InputError :message="reciboForm.errors[`items.${idx}.banco_id`]"></InputError>
                                </div>
                                <div v-if="esCheque(item.medio)" class="grid grid-cols-2 gap-1.5">
                                    <select v-model="item.cheque_tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                                        <option value="" disabled>Tipo de cheque...</option>
                                        <option value="fisico">Cheque físico</option>
                                        <option value="echeq">E-Cheq</option>
                                    </select>
                                    <TextInput v-model="item.cheque_numero" type="text" class="block w-full text-xs" placeholder="Nro cheque" />
                                    <select v-model="item.cheque_banco" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                                        <option value="">Banco</option>
                                        <option v-for="b in bancos" :key="b.id" :value="b.nombre">{{ b.nombre }}</option>
                                    </select>
                                    <TextInput v-model="item.cheque_fecha_vencimiento" type="date" class="block w-full text-xs" />
                                    <TextInput v-model="item.cheque_titular" type="text" class="block w-full text-xs" placeholder="Titular" />
                                </div>
                                <InputError :message="reciboForm.errors[`items.${idx}.cheque_tipo`]" />
                                <InputError :message="reciboForm.errors[`items.${idx}.cheque_numero`]" />
                                <TextInput v-model="item.detalle" type="text" class="block w-full text-xs" placeholder="Detalle (opcional)" />
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <SecondaryButton type="button" class="!text-xs !px-2 !py-1" @click="agregarItem">+ Agregar medio</SecondaryButton>
                                <SecondaryButton type="button" class="!text-xs !px-2 !py-1" :disabled="!ultimoCheque" @click="agregarSimilar">+ Agregar similar</SecondaryButton>
                            </div>
                            <div v-if="chequesDuplicados.length" class="rounded border border-red-200 bg-red-50 p-2 text-xs text-red-800">
                                No se puede emitir el recibo: hay cheques duplicados en los medios {{ chequesDuplicados.map((duplicado) => `#${duplicado.primero} y #${duplicado.repetido}`).join(', ') }}. Revisá sus datos antes de continuar.
                            </div>
                        </div>

                        <div class="border border-gray-200 rounded p-2 space-y-1">
                            <div class="text-xs font-semibold text-gray-700 uppercase tracking-wider">Retenciones (opcional)</div>
                            <div v-for="(label, key) in { iibb: 'IIBB', iva: 'IVA', ganancias: 'Ganancias' }" :key="key" class="grid grid-cols-3 gap-1 items-end">
                                <div><label class="text-xs text-gray-500">{{ label }}</label></div>
                                <div><input v-model="reciboForm.retenciones[key].descripcion" type="text" class="block w-full border-gray-300 rounded shadow-sm text-xs" placeholder="Descripcion" /></div>
                                <div><input v-model="reciboForm.retenciones[key].importe" type="number" min="0" step="0.01" class="block w-full border-gray-300 rounded shadow-sm text-xs" placeholder="Importe" /></div>
                            </div>
                        </div>

                        <div class="flex items-center justify-between">
                            <label v-if="receiptEmailAvailable" class="flex items-center gap-1.5 text-xs text-gray-700">
                                <input type="checkbox" v-model="reciboForm.send_email" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500 size-3.5" />
                                Enviar email
                            </label>
                            <div class="flex items-center gap-2">
                                <div class="text-xs font-semibold text-gray-900">Total: {{ formatNum(reciboTotal) }}</div>
                                <PrimaryButton class="!text-xs !px-3 !py-1.5" :disabled="reciboForm.processing || notasCreditoSeleccionadas.length > 0 || chequesDuplicados.length > 0" @click="submitRecibo">Emitir recibo</PrimaryButton>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-if="!esSoloCobrador" class="grid grid-cols-1 lg:grid-cols-2 gap-4">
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
                            <select v-model="notaForm.tipo" @change="cambiarTipoNota" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option value="nota_debito_manual">Nota debito</option><option value="nota_credito_manual">Nota credito</option></select>
                            <div class="grid grid-cols-3 gap-2">
                                <TextInput v-model="notaForm.fecha" type="date" class="block w-full text-xs" />
                                <select v-model="notaForm.moneda" @change="notaForm.comprobante_origen_id = ''" class="block w-full border-gray-300 rounded-md shadow-sm text-xs"><option>ARS</option><option>USD</option><option>EUR</option><option>BRL</option></select>
                                <TextInput v-model="notaForm.importe" type="number" min="0.01" step="0.01" class="block w-full text-xs" placeholder="Total con IVA" />
                            </div>
                            <div v-if="['nota_debito_manual', 'nota_credito_manual'].includes(notaForm.tipo) && !notaForm.comprobante_origen_id" class="space-y-1 rounded border border-indigo-100 bg-indigo-50/60 p-2">
                                <label class="block text-xs font-medium text-gray-700">Alícuota de IVA</label>
                                <select v-model="notaForm.iva_pct" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                                    <option value="0">Sin IVA</option>
                                    <option value="2.5">2,5%</option>
                                    <option value="5">5%</option>
                                    <option value="10.5">10,5%</option>
                                    <option value="21">21%</option>
                                    <option value="27">27%</option>
                                </select>
                                <div class="flex justify-between text-[10px] text-gray-600">
                                    <span>Neto: {{ formatNum(notaNeto) }}</span>
                                    <span>IVA: {{ formatNum(notaIva) }}</span>
                                </div>
                            </div>
                            <InputError :message="notaForm.errors.fecha" />
                            <InputError :message="notaForm.errors.moneda" />
                            <InputError :message="notaForm.errors.importe" />
                            <TextInput v-model="notaForm.motivo" type="text" class="block w-full text-xs" placeholder="Motivo" />
                            <InputError :message="notaForm.errors.motivo" />
                            <div v-if="['nota_credito_manual', 'nota_debito_manual'].includes(notaForm.tipo)" class="space-y-1">
                                <label class="block text-xs font-medium text-gray-700">Comprobante de origen (opcional para autorizar en ARCA)</label>
                                <select v-model="notaForm.comprobante_origen_id" @change="seleccionarOrigenNota(notaForm)" class="block w-full border-gray-300 rounded-md shadow-sm text-xs">
                                    <option value="">Sin factura origen (nota interna)</option>
                                    <option v-for="factura in facturasOrigenArcaPara(notaForm)" :key="factura.id" :value="factura.id">
                                        {{ tipoLabel(factura.tipo) }} {{ comprobanteNumero(factura) }} · {{ formatFecha(factura.fecha_emision) }} · {{ factura.moneda }} {{ formatNum(factura.total) }}
                                    </option>
                                </select>
                                <InputError :message="notaForm.errors.comprobante_origen_id" />
                                <p class="text-[10px] text-gray-500">Al elegir un comprobante fiscal con CAE, la nota quedará pendiente para autorizar en ARCA. También podés aplicar una nota de débito interna al generar una nota de crédito manual.</p>
                                <p v-if="!facturasOrigenArcaPara(notaForm).length" class="text-[10px] text-amber-700">No hay facturas autorizadas en {{ notaForm.moneda }} disponibles para vincular.</p>
                            </div>
                            <PrimaryButton class="!text-xs !px-3 !py-1.5" :disabled="notaForm.processing" @click="submitNota">Generar</PrimaryButton>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <button
                    type="button"
                    class="flex w-full items-center justify-between p-4 text-left hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-indigo-500"
                    :aria-expanded="comprobantesOpen"
                    aria-controls="cuenta-comprobantes"
                    @click="comprobantesOpen = !comprobantesOpen"
                >
                    <span class="text-sm font-semibold text-gray-900">Comprobantes</span>
                    <svg class="h-4 w-4 text-gray-500 transition-transform" :class="comprobantesOpen ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M5.22 7.47a.75.75 0 0 1 1.06 0L10 11.19l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 8.53a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                    </svg>
                </button>
                <div v-if="comprobantesOpen" id="cuenta-comprobantes" class="border-t border-gray-200">
                <div class="space-y-3 p-4 sm:hidden">
                        <div v-for="c in comprobantes" :key="c.id" class="rounded-lg border p-2" :class="c.is_pagada ? 'border-green-200 bg-green-50/40' : 'border-gray-200 bg-white'">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="text-xs font-semibold text-gray-900">{{ tipoLabel(c.tipo) }} {{ comprobanteNumero(c) }} <span v-if="c.is_pagada" class="ml-1 inline-flex items-center rounded-full bg-green-100 px-1.5 py-0.5 text-[10px] font-medium text-green-800">Pagada</span><span v-else-if="!c.is_credit" class="ml-1 inline-flex items-center rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-800">Pendiente</span></div>
                                <div class="flex items-center justify-between gap-3 text-xs text-gray-500">
                                    <span>{{ formatFecha(c.fecha_emision) }}</span>
                                    <span class="whitespace-nowrap text-right tabular-nums" :class="c.is_credit ? 'font-medium text-green-700' : 'text-gray-700'">Pend: {{ c.moneda }} {{ formatNum(c.pendiente ?? c.total) }}</span>
                                </div>
                            </div>
                            <span v-if="c.entregado" class="inline-flex shrink-0 items-center gap-1 rounded-full bg-green-100 px-2 py-1 text-[10px] font-medium text-green-800">
                                <span aria-hidden="true">✓</span> {{ formatFecha(c.fecha_entrega) }}
                            </span>
                            <div class="flex flex-col items-end gap-1">
                                <template v-if="typeof c.id === 'number'">
                                    <Link class="text-xs text-indigo-600 hover:text-indigo-800" :href="route('operacion.comprobantes.show', { comprobante: c.id, return_to: route('cobranzas.ctacte.show', cuenta.id) })">Ver</Link>
                                    <Link v-if="roles.includes('admin') && c.asiento_contable_id && String(c.empresa_id) === String(page.props.tt?.currentEmpresa?.id)" class="text-xs text-emerald-700 hover:text-emerald-900" :href="route('finanzas.libro-diario', { asiento_id: c.asiento_contable_id })">Modificar asiento</Link>
                                </template>
                                <span v-else class="text-xs text-gray-400 italic">Pago a cuenta</span>
                                <button v-if="tieneMotivoArca(c)" type="button" class="text-[10px] text-amber-700 hover:text-amber-900 underline" @click="abrirMotivoArca(c)">Ver motivo ARCA</button>
                                <button v-if="esNotaManualSinArca(c)" type="button" class="text-[10px] text-indigo-600 hover:text-indigo-800" @click="abrirVincularNotaArca(c)">Vincular factura para ARCA</button>
                                <button v-if="puedeAutorizarNotaArca(c)" type="button" class="text-[10px] text-amber-700 hover:text-amber-900 disabled:opacity-50" :disabled="autorizandoNotaArcaId === c.id" @click="autorizarNotaArca(c)">{{ autorizandoNotaArcaId === c.id ? 'Enviando...' : 'Autorizar ARCA' }}</button>
                                <button v-if="esNotaPendienteArca(c)" type="button" class="text-[10px] text-red-600 hover:text-red-800 disabled:opacity-50" :disabled="eliminandoNotaPendienteId === c.id" @click="eliminarNotaPendienteArca(c)">{{ eliminandoNotaPendienteId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                            </div>
                        </div>
                        <div class="mt-2 flex items-center justify-between gap-3 text-xs font-medium text-gray-900"><span>Total</span><span class="whitespace-nowrap text-right tabular-nums">{{ c.moneda }} {{ formatNum(c.total) }}</span></div>
                    </div>
                </div>
                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50"><tr><th class="px-2 py-1 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Comprobante</th><th class="px-2 py-1 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th><th class="px-2 py-1 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th><th class="px-2 py-1 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Pendiente</th><th class="px-2 py-1 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Estado</th><th class="px-2 py-1 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Entrega</th><th class="px-2 py-1 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Acciones</th></tr></thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <tr v-for="c in comprobantes" :key="c.id" :class="c.is_pagada ? 'bg-green-50/40' : ''">
                                    <td class="px-2 py-1 text-xs text-gray-900">{{ tipoLabel(c.tipo) }} {{ comprobanteNumero(c) }}</td>
                                    <td class="px-2 py-1 text-xs text-gray-700">{{ formatFecha(c.fecha_emision) }}</td>
                                    <td class="px-2 py-1 text-right text-xs text-gray-700 tabular-nums">{{ c.moneda }} {{ formatNum(c.total) }}</td>
                                    <td class="px-2 py-1 text-right text-xs tabular-nums" :class="c.is_pagada ? 'text-green-700 font-medium' : (c.is_credit ? 'text-green-700 font-medium' : 'text-amber-700')">{{ c.moneda }} {{ formatNum(c.pendiente ?? c.total) }}</td>
                                    <td class="px-2 py-1 text-xs"><span v-if="c.is_pagada" class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-[10px] font-medium text-green-800">Pagada</span><span v-else-if="c.is_credit" class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-[10px] font-medium text-blue-800">Crédito</span><span v-else class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-medium text-amber-800">Pendiente</span></td>
                                    <td class="px-2 py-1 text-xs text-green-700"><span v-if="c.entregado" class="font-medium">✓ {{ formatFecha(c.fecha_entrega) }}</span><span v-else class="text-gray-400">-</span></td>
                                    <td class="px-2 py-1 text-right text-xs">
                                        <div class="flex justify-end gap-2">
                                            <template v-if="typeof c.id === 'number'">
                                                <Link class="text-indigo-600 hover:text-indigo-800" :href="route('operacion.comprobantes.show', { comprobante: c.id, return_to: route('cobranzas.ctacte.show', cuenta.id) })">Ver</Link>
                                                <Link v-if="roles.includes('admin') && c.asiento_contable_id && String(c.empresa_id) === String(page.props.tt?.currentEmpresa?.id)" class="text-emerald-700 hover:text-emerald-900" :href="route('finanzas.libro-diario', { asiento_id: c.asiento_contable_id })">Modificar asiento</Link>
                                            </template>
                                            <span v-else class="text-xs text-gray-400 italic">Pago a cuenta</span>
                                            <button v-if="tieneMotivoArca(c)" type="button" class="text-amber-700 hover:text-amber-900 underline" @click="abrirMotivoArca(c)">Ver motivo ARCA</button>
                                            <button v-if="esNotaManualSinArca(c)" type="button" class="text-indigo-600 hover:text-indigo-800" @click="abrirVincularNotaArca(c)">Vincular factura para ARCA</button>
                                            <button v-if="puedeAutorizarNotaArca(c)" type="button" class="text-amber-700 hover:text-amber-900 disabled:opacity-50" :disabled="autorizandoNotaArcaId === c.id" @click="autorizarNotaArca(c)">{{ autorizandoNotaArcaId === c.id ? 'Enviando...' : 'Autorizar ARCA' }}</button>
                                            <button v-if="esNotaPendienteArca(c)" type="button" class="text-red-600 hover:text-red-800 disabled:opacity-50" :disabled="eliminandoNotaPendienteId === c.id" @click="eliminarNotaPendienteArca(c)">{{ eliminandoNotaPendienteId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <button
                    type="button"
                    class="flex w-full items-center justify-between p-4 text-left hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-indigo-500"
                    :aria-expanded="movimientosOpen"
                    aria-controls="cuenta-movimientos"
                    @click="movimientosOpen = !movimientosOpen"
                >
                    <span class="text-sm font-semibold text-gray-900">Movimientos</span>
                    <svg class="h-4 w-4 text-gray-500 transition-transform" :class="movimientosOpen ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M5.22 7.47a.75.75 0 0 1 1.06 0L10 11.19l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 8.53a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                    </svg>
                </button>
                <div v-if="movimientosOpen" id="cuenta-movimientos" class="border-t border-gray-200">
                <div class="space-y-3 p-4 sm:hidden">
                    <div v-for="m in movimientos" :key="m.id" class="rounded-lg border border-gray-200 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-semibold" :class="m.tipo === 'anulacion_recibo' ? 'text-red-700' : 'text-gray-900'">{{ tipoLabel(m.tipo) }}</div>
                                <div class="text-xs text-gray-500">{{ formatFecha(m.fecha) }}</div>
                            </div>
                            <div class="text-sm font-medium" :class="m.tipo === 'anulacion_recibo' ? 'text-red-700' : 'text-gray-900'">{{ formatNum(m.importe_signed) }}</div>
                        </div>
                        <div class="mt-2 flex items-center justify-between border-t border-gray-100 pt-2 text-xs">
                            <span class="text-gray-500">Saldo parcial</span>
                            <strong class="tabular-nums text-gray-900">{{ formatNum(m.saldo_parcial) }}</strong>
                        </div>
                        <div class="mt-2 grid grid-cols-1 gap-2 text-sm">
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Moneda</div>
                                <div class="font-medium text-gray-900">{{ m.moneda }} <span v-if="m.moneda !== 'ARS'" class="text-xs text-gray-500">({{ formatNum(m.cotizacion_ars) }})</span></div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Comprobante</div>
                                <div class="font-medium text-gray-900"><template v-if="m.comprobante_tipo && m.comprobante_numero">{{ tipoLabel(m.comprobante_tipo) }} {{ m.comprobante_numero }}</template><span v-else class="text-gray-400">-</span></div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Observacion</div>
                                <div class="font-medium text-gray-900">{{ m.observacion || '-' }}</div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Referencia</div>
                                <div class="font-medium text-gray-900">
                                        <Link v-if="m.referencia_tipo === 'comprobante' && m.referencia_id" class="text-indigo-600 hover:text-indigo-800" :href="route('operacion.comprobantes.show', { comprobante: m.referencia_id, return_to: route('cobranzas.ctacte.show', cuenta.id) })">Comprobante</Link>
                                    <Link v-else-if="m.referencia_tipo === 'recibo' && m.referencia_id" class="text-indigo-600 hover:text-indigo-800" :href="route('cobranzas.recibos.show', m.referencia_id)">Recibo {{ m.recibo_numero || '' }}</Link>
                                    <span v-else>-</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50"><tr><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Tipo</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Comprobante</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Moneda</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Importe</th><th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Saldo parcial</th><th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Obs.</th><th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Ref.</th></tr></thead>
                        <tbody class="bg-white divide-y divide-gray-200"><tr v-for="m in movimientos" :key="m.id"><td class="px-4 py-2 text-sm text-gray-700">{{ formatFecha(m.fecha) }}</td><td class="px-4 py-2 text-sm" :class="m.tipo === 'anulacion_recibo' ? 'text-red-700 font-medium' : 'text-gray-700'">{{ tipoLabel(m.tipo) }}</td><td class="px-4 py-2 text-sm text-gray-700"><template v-if="m.comprobante_tipo && m.comprobante_numero">{{ tipoLabel(m.comprobante_tipo) }} {{ m.comprobante_numero }}</template><span v-else class="text-gray-400">-</span></td><td class="px-4 py-2 text-sm text-gray-700">{{ m.moneda }} <span v-if="m.moneda !== 'ARS'" class="text-xs text-gray-500">({{ formatNum(m.cotizacion_ars) }})</span></td><td class="px-4 py-2 text-sm" :class="m.tipo === 'anulacion_recibo' ? 'text-red-700 font-medium' : 'text-gray-700'">{{ formatNum(m.importe_signed) }}</td><td class="px-4 py-2 text-right text-sm font-medium tabular-nums text-gray-900">{{ formatNum(m.saldo_parcial) }}</td><td class="px-4 py-2 text-sm text-gray-700">{{ m.observacion || '-' }}</td><td class="px-4 py-2 text-right text-sm"><Link v-if="m.referencia_tipo === 'comprobante' && m.referencia_id" class="text-indigo-600 hover:text-indigo-800" :href="route('operacion.comprobantes.show', { comprobante: m.referencia_id, return_to: route('cobranzas.ctacte.show', cuenta.id) })">Comprobante</Link><span v-else-if="m.referencia_tipo === 'recibo' && m.referencia_id"><Link class="text-indigo-600 hover:text-indigo-800" :href="route('cobranzas.recibos.show', m.referencia_id)">Recibo {{ m.recibo_numero || '' }}</Link><button class="ml-1 text-red-500 hover:text-red-700" @click="eliminarRecibo(m.referencia_id)" title="Eliminar recibo">&times;</button></span><span v-else>-</span></td></tr></tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>

        <DialogModal :show="motivoArcaOpen" @close="motivoArcaOpen = false">
            <template #title>Respuesta de ARCA</template>
            <template #content>
                <div v-if="comprobanteConMotivoArca" class="space-y-3 text-sm">
                    <p class="text-gray-700">
                        {{ tipoLabel(comprobanteConMotivoArca.tipo) }} {{ comprobanteNumero(comprobanteConMotivoArca) }}
                        · {{ formatFecha(comprobanteConMotivoArca.fecha_emision) }}
                    </p>
                    <div class="rounded-md border border-red-200 bg-red-50 p-3 text-red-800 whitespace-pre-wrap break-words">{{ motivoArcaTexto(comprobanteConMotivoArca) }}</div>
                    <p v-if="comprobanteConMotivoArca.arca_resultado" class="text-xs text-gray-500">Resultado: {{ comprobanteConMotivoArca.arca_resultado }}</p>
                </div>
            </template>
            <template #footer>
                <PrimaryButton @click="motivoArcaOpen = false">Cerrar</PrimaryButton>
            </template>
        </DialogModal>

        <DialogModal :show="vincularNotaArcaOpen" @close="vincularNotaArcaOpen = false">
            <template #title>Vincular nota de crédito con ARCA</template>
            <template #content>
                <div class="space-y-3">
                    <p class="text-sm text-gray-700">
                        Seleccioná la factura fiscal de origen para la nota {{ comprobanteNumero(notaManualParaVincular || {}) }}.
                        Importe: {{ notaManualParaVincular?.moneda }} {{ formatNum(Math.abs(Number(notaManualParaVincular?.total || 0))) }}.
                    </p>
                    <select v-model="vincularNotaForm.comprobante_origen_id" class="block w-full border-gray-300 rounded-md shadow-sm text-sm">
                        <option value="">Seleccionar factura autorizada...</option>
                        <option v-for="factura in facturasOrigenArcaPara(notaManualParaVincular)" :key="factura.id" :value="factura.id">
                            {{ tipoLabel(factura.tipo) }} {{ comprobanteNumero(factura) }} · {{ formatFecha(factura.fecha_emision) }} · {{ factura.moneda }} {{ formatNum(factura.total) }}
                        </option>
                    </select>
                    <InputError :message="vincularNotaForm.errors.comprobante_origen_id" />
                    <p v-if="notaManualParaVincular && !facturasOrigenArcaPara(notaManualParaVincular).length" class="text-xs text-amber-700">
                        No hay facturas autorizadas en {{ notaManualParaVincular.moneda }} disponibles para vincular.
                    </p>
                    <p class="text-xs text-gray-500">La nota conserva su fecha e importe. Al vincularla, quedará habilitada para autorizar en ARCA.</p>
                </div>
            </template>
            <template #footer>
                <SecondaryButton :disabled="vincularNotaForm.processing" @click="vincularNotaArcaOpen = false">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="vincularNotaForm.processing || !vincularNotaForm.comprobante_origen_id" @click="vincularNotaArca">
                    {{ vincularNotaForm.processing ? 'Vinculando...' : 'Vincular factura' }}
                </PrimaryButton>
            </template>
        </DialogModal>

        <DialogModal :show="emailPreviewOpen" @close="emailPreviewOpen = false">
            <template #title>Vista previa del email</template>
            <template #content>
                <div class="space-y-3">
                    <p class="text-sm text-gray-700">Se enviará a <strong>{{ cuenta.emails_recibos || cuenta.email }}</strong> el listado de documentos pendientes y créditos disponibles.</p>
                    <div v-if="comprobantesPendientes.length" class="max-h-72 overflow-auto rounded border border-gray-200">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="sticky top-0 bg-gray-50">
                                <tr>
                                    <th class="px-2 py-1.5 text-left font-medium text-gray-600">Documento</th>
                                    <th class="px-2 py-1.5 text-left font-medium text-gray-600">Remitente</th>
                                    <th class="px-2 py-1.5 text-left font-medium text-gray-600">Fecha</th>
                                    <th class="px-2 py-1.5 text-right font-medium text-gray-600">Total</th>
                                    <th class="px-2 py-1.5 text-right font-medium text-gray-600">Pendiente / crédito</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr v-for="documento in comprobantesPendientes" :key="documento.id">
                                    <td class="px-2 py-1.5 text-gray-800">{{ tipoLabel(documento.tipo) }} {{ numeroPendiente(documento) }}</td>
                                    <td class="px-2 py-1.5 text-gray-600">{{ documento.remitente || '—' }}</td>
                                    <td class="px-2 py-1.5 text-gray-600">{{ formatFecha(documento.fecha_emision) }}</td>
                                    <td class="px-2 py-1.5 text-right text-gray-700">{{ documento.moneda }} {{ formatNum(documento.total) }}</td>
                                    <td class="px-2 py-1.5 text-right" :class="documento.is_credit ? 'font-medium text-green-700' : 'text-gray-800'">{{ documento.moneda }} {{ formatNum(documento.pendiente ?? documento.total) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-else class="rounded border border-gray-200 bg-gray-50 p-3 text-sm text-gray-600">No hay documentos pendientes; se enviará el aviso igualmente.</div>

                    <div v-if="emailPreviewTotals.length" class="space-y-2">
                        <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-600">Totales por moneda</h4>
                        <div v-for="total in emailPreviewTotals" :key="total.moneda" class="grid grid-cols-2 gap-x-3 gap-y-1 rounded bg-gray-50 p-2 text-xs sm:grid-cols-4">
                            <strong class="text-gray-800">{{ total.moneda }}</strong>
                            <span class="text-right text-gray-700">Facturas + ND: {{ formatNum(total.a_pagar) }}</span>
                            <span class="text-right text-green-700">NC + recibos: −{{ formatNum(total.creditos) }}</span>
                            <strong class="text-right text-gray-900">Neto: {{ formatNum(total.saldo_neto) }}</strong>
                        </div>
                    </div>
                    <InputError :message="emailPendientesForm.errors.email" />
                    <InputError :message="emailPendientesForm.errors.documentos" />
                </div>
            </template>
            <template #footer>
                <SecondaryButton :disabled="emailPendientesForm.processing" @click="emailPreviewOpen = false">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="emailPendientesForm.processing || (!cuenta.email && !cuenta.emails_recibos)" @click="confirmarEnvioPendientes">
                    {{ emailPendientesForm.processing ? 'Enviando...' : 'Confirmar y enviar' }}
                </PrimaryButton>
            </template>
        </DialogModal>
    </AppLayout>
</template>
