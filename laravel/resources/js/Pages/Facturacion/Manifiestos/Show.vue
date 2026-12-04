<script setup>
import { computed, reactive, ref, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import DialogModal from '@/Components/DialogModal.vue';

const props = defineProps({
    manifiesto: Object,
    comprobantes: {
        type: Array,
        default: () => [],
    },
    tarifas: {
        type: Array,
        default: () => [],
    },
    cotizacionesReferencia: {
        type: Object,
        default: () => ({}),
    },
    empresas: {
        type: Array,
        default: () => [],
    },
    cuentas: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const roles = computed(() => page.props.tt?.roles || []);
const canFacturar = computed(() => roles.value.includes('admin') || roles.value.includes('facturacion'));
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);
const permiteGuiasNoFiscales = computed(() => !!props.manifiesto?.empresa?.permite_guias_no_fiscales);

const DEFAULT_TARIFA = {
    moneda: props.manifiesto?.empresa?.moneda_base || 'ARS',
    tarifa_bulto: 10000,
    tarifa_palet: 100000,
    tarifa_valor_declarado_pct: 0.03,
    flete_minimo: 20000,
    seguro_pct: 0.007,
    seguro_minimo: null,
    seguro_tope: null,
    cr_comision_pct: 0.025,
    cr_comision_minimo: null,
    cr_comision_tope: null,
    iva_pct: 0.21,
    usar_seguro: true,
};

const tarifaKey = (remId, destId) => `${remId || 0}-${destId || 0}`;

const tarifasMap = computed(() => {
    const m = new Map();
    for (const t of props.tarifas || []) {
        m.set(tarifaKey(t.remitente_tercero_id, t.destinatario_tercero_id), t);
    }
    return m;
});

const resolveTarifa = (remId, destId) => {
    const t = tarifasMap.value.get(tarifaKey(remId, destId));
    if (!t) return { ...DEFAULT_TARIFA };
    return {
        moneda: t.moneda || 'ARS',
        tarifa_bulto: Number(t.tarifa_bulto || 0),
        tarifa_palet: Number(t.tarifa_palet || 0),
        tarifa_valor_declarado_pct: Number(t.tarifa_valor_declarado_pct || 0),
        flete_minimo: Number(t.flete_minimo || 0),
        seguro_pct: Number(t.seguro_pct || 0),
        seguro_minimo: t.seguro_minimo === null ? null : Number(t.seguro_minimo || 0),
        seguro_tope: t.seguro_tope === null ? null : Number(t.seguro_tope || 0),
        usar_seguro: t.usar_seguro !== false,
        cr_comision_pct: Number(t.cr_comision_pct || 0),
        cr_comision_minimo: t.cr_comision_minimo === null ? null : Number(t.cr_comision_minimo || 0),
        cr_comision_tope: t.cr_comision_tope === null ? null : Number(t.cr_comision_tope || 0),
        iva_pct: Number(t.iva_pct || 0),
    };
};

const getTasa = (moneda) => {
    const m = String(moneda || 'ARS').toUpperCase();
    if (m === 'ARS') return 1;
    return Number(props.cotizacionesReferencia?.[m]?.tasa_ars || 0);
};

const convertAmount = (amount, from, to) => {
    const origen = String(from || 'ARS').toUpperCase();
    const destino = String(to || 'ARS').toUpperCase();
    const n = Number(amount || 0);
    if (origen === destino) return n;
    const tasaOrigen = getTasa(origen);
    const tasaDestino = getTasa(destino);
    if (!tasaOrigen || !tasaDestino) return n;
    const ars = origen === 'ARS' ? n : n * tasaOrigen;
    return destino === 'ARS' ? ars : ars / tasaDestino;
};

const applyOverride = (tarifa, override) => {
    const out = { ...tarifa };
    if (!override) return out;
    if (override.moneda) {
        const origen = out.moneda || 'ARS';
        const destino = override.moneda;
        out.tarifa_bulto = convertAmount(out.tarifa_bulto, origen, destino);
        out.tarifa_palet = convertAmount(out.tarifa_palet, origen, destino);
        out.flete_minimo = convertAmount(out.flete_minimo, origen, destino);
        out.seguro_minimo = out.seguro_minimo === null ? null : convertAmount(out.seguro_minimo, origen, destino);
        out.seguro_tope = out.seguro_tope === null ? null : convertAmount(out.seguro_tope, origen, destino);
        out.cr_comision_minimo = out.cr_comision_minimo === null ? null : convertAmount(out.cr_comision_minimo, origen, destino);
        out.cr_comision_tope = out.cr_comision_tope === null ? null : convertAmount(out.cr_comision_tope, origen, destino);
        out.moneda = override.moneda;
    }
    for (const k of [
        'tarifa_bulto',
        'tarifa_palet',
        'tarifa_valor_declarado_pct',
        'flete_minimo',
        'seguro_pct',
        'seguro_minimo',
        'seguro_tope',
        'cr_comision_pct',
        'cr_comision_minimo',
        'cr_comision_tope',
        'cr_importe_manual',
        'comision_cr_manual',
        'iva_pct',
    ]) {
        if (Object.prototype.hasOwnProperty.call(override, k) && override[k] !== null && override[k] !== '') {
            out[k] = Number(override[k]);
        }
    }
    return out;
};

const empresaSinIva = (empresaId) => {
    const id = String(empresaId || props.manifiesto?.empresa?.id || '');
    if (String(props.manifiesto?.empresa?.id || '') === id) return !!props.manifiesto?.empresa?.factura_sin_iva;
    const e = (props.empresas || []).find((x) => String(x.id) === id);
    return !!e?.factura_sin_iva;
};
const sinIvaEntrega = (entregaId) => empresaSinIva(facturarPorEntrega.empresa_por_entrega?.[entregaId]);

const calcFactura = (pedidos, tarifa, override, forzarSinIva = false) => {
    const t = applyOverride(tarifa, override);
    if (forzarSinIva) t.iva_pct = 0;
    const usarBulto = override?.usar_bulto !== false;
    const usarPalet = override?.usar_palet !== false;
    const usarValor = override?.usar_valor !== false;
    const usarSeguro = override?.usar_seguro !== false;
    const usarMinimo = override?.usar_servicio_minimo !== false;
    const bultos = pedidos.reduce((acc, p) => acc + Number(p.bultos || 0), 0);
    const palets = pedidos.reduce((acc, p) => acc + Number(p.palets || 0), 0);
    const valorDeclaradoOrigen = pedidos.reduce((acc, p) => acc + Number(p.valor_declarado || 0), 0);
    const crImporteOrigen = pedidos.reduce((acc, p) => acc + Number(p.cr_importe || 0), 0);
    const valorDeclarado = convertAmount(valorDeclaradoOrigen, 'ARS', t.moneda || 'ARS');
    const crImporteCalculado = convertAmount(crImporteOrigen, 'ARS', t.moneda || 'ARS');
    const crImporte = override?.cr_importe_manual !== null && override?.cr_importe_manual !== ''
        ? Number(override.cr_importe_manual)
        : crImporteCalculado;

    const tarifaBultoEff = usarBulto ? t.tarifa_bulto : 0;
    const tarifaPaletEff = usarPalet ? t.tarifa_palet : 0;
    const pctValorEff = usarValor ? t.tarifa_valor_declarado_pct : 0;
    const fleteMinEff = usarMinimo ? t.flete_minimo : 0;
    const fletePorUnidad = bultos * tarifaBultoEff + palets * tarifaPaletEff;
    const fletePorValor = valorDeclarado * pctValorEff;
    const valorNetoTotal = valorDeclarado * pctValorEff;
    const flete = Math.max(fleteMinEff, fletePorUnidad, fletePorValor);

    let seguro = usarSeguro ? valorDeclarado * t.seguro_pct : 0;
    if (usarSeguro && t.seguro_minimo !== null) seguro = Math.max(Number(t.seguro_minimo), seguro);
    if (usarSeguro && t.seguro_tope !== null) seguro = Math.min(Number(t.seguro_tope), seguro);

    let comisionCr = crImporte * t.cr_comision_pct;
    if (t.cr_comision_minimo !== null) comisionCr = Math.max(Number(t.cr_comision_minimo), comisionCr);
    if (t.cr_comision_tope !== null) comisionCr = Math.min(Number(t.cr_comision_tope), comisionCr);
    if (override?.comision_cr_manual !== null && override?.comision_cr_manual !== '') {
        comisionCr = Number(override.comision_cr_manual);
    }

    const subtotalGravado = flete + seguro + comisionCr;
    const iva = subtotalGravado * t.iva_pct;
    const total = subtotalGravado + iva;

    const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;
    return {
        moneda: t.moneda || 'ARS',
        bultos,
        palets,
        valorDeclarado: round2(valorDeclarado),
        crImporte: round2(crImporte),
        flete: round2(flete),
        seguro: round2(seguro),
        comisionCr: round2(comisionCr),
        subtotalGravado: round2(subtotalGravado),
        iva: round2(iva),
        total: round2(total),
        valorNetoTotal: round2(valorNetoTotal),
        parametros: t,
        seleccion: { usar_bulto: usarBulto, usar_palet: usarPalet, usar_valor: usarValor, usar_seguro: usarSeguro, usar_servicio_minimo: usarMinimo },
    };
};

const statsFacturacion = computed(() => {
    const pedidos = props.manifiesto.pedidos || [];
    const pendientes = pedidos.filter((p) => !(p.comprobantes && p.comprobantes.length));
    const listos = pendientes.filter((p) => p.recepcion_estado === 'correcto');
    const sinEntrega = pendientes.filter((p) => !p.destinatario_cuenta_id);
    return {
        total: pedidos.length,
        pendientes: pendientes.length,
        listos: listos.length,
        sinEntrega: sinEntrega.length,
        emitidos: (props.comprobantes || []).length,
    };
});

const pedidosPendientes = computed(() => {
    return (props.manifiesto.pedidos || []).filter((p) => !(p.comprobantes && p.comprobantes.length));
});

const facturarPorEntrega = useForm({ confirm: true, facturar_por_entrega: {}, detalles_por_entrega: {}, empresa_por_entrega: {}, reparto_forzado_por_entrega: {} });

const facturaEditorOpen = ref(false);
const facturaEditorGroupId = ref(null);
const facturaEditorRemitenteInput = ref(null);
const facturaEditorDestinatarioInput = ref(null);
const facturaEditorRemitenteSearch = ref('');
const facturaEditorDestinatarioSearch = ref('');
const facturaEditorRemitenteDropdown = ref(false);
const facturaEditorDestinatarioDropdown = ref(false);
const facturaEditorFacturarCuentaId = ref('');
const facturaEditorEmpresaId = ref('');
const facturaEditorNetoInput = ref(null);
const facturaEditorForm = useForm({
    remitente_cuenta_id: '',
    destinatario_cuenta_id: '',
    items: [],
});

const cuentaEditorLabel = (cuenta) => cuenta?.nombre_cuenta || cuenta?.tercero?.razon_social || '';
const filtrarCuentasEditor = (query) => {
    const q = String(query || '').trim().toLocaleLowerCase('es');
    if (!q) return [];
    return (props.cuentas || []).filter((cuenta) => {
        const nombre = cuentaEditorLabel(cuenta).toLocaleLowerCase('es');
        const cuit = String(cuenta.tercero?.cuit || '').toLocaleLowerCase('es');
        return nombre.includes(q) || cuit.includes(q);
    }).slice(0, 10);
};
const facturaEditorRemitentes = computed(() => filtrarCuentasEditor(facturaEditorRemitenteSearch.value));
const facturaEditorDestinatarios = computed(() => filtrarCuentasEditor(facturaEditorDestinatarioSearch.value));
const facturaEditorGroup = computed(() => gruposFacturacion.value.find((g) => String(g.entregaId) === String(facturaEditorGroupId.value)) || null);
const facturaEditorRemitente = computed(() => (props.cuentas || []).find((c) => String(c.id) === String(facturaEditorForm.remitente_cuenta_id)) || null);
const facturaEditorDestinatario = computed(() => (props.cuentas || []).find((c) => String(c.id) === String(facturaEditorForm.destinatario_cuenta_id)) || null);
const facturaEditorTarifaBase = computed(() => resolveTarifa(
    facturaEditorRemitente.value?.tercero_id,
    facturaEditorDestinatario.value?.tercero_id,
));
const facturaEditorDetalle = computed(() => {
    if (!facturaEditorGroup.value) return null;
    const detalle = facturarPorEntrega.detalles_por_entrega?.[facturaEditorGroup.value.entregaId] || null;
    const empresaId = facturaEditorEmpresaId.value || props.manifiesto?.empresa?.id;
    return calcFactura(facturaEditorForm.items || [], facturaEditorTarifaBase.value, detalle, empresaSinIva(empresaId));
});

const seleccionarCuentaEditor = (tipo, cuenta) => {
    if (tipo === 'remitente') {
        facturaEditorForm.remitente_cuenta_id = String(cuenta.id);
        facturaEditorRemitenteSearch.value = cuentaEditorLabel(cuenta);
        facturaEditorRemitenteDropdown.value = false;
    } else {
        facturaEditorForm.destinatario_cuenta_id = String(cuenta.id);
        facturaEditorDestinatarioSearch.value = cuentaEditorLabel(cuenta);
        facturaEditorDestinatarioDropdown.value = false;
    }
    facturaEditorNetoInput.value = null;
};

const cambiarBusquedaCuentaEditor = (tipo) => {
    if (tipo === 'remitente') {
        const seleccionado = (props.cuentas || []).find((cuenta) => String(cuenta.id) === String(facturaEditorForm.remitente_cuenta_id));
        if (cuentaEditorLabel(seleccionado) !== facturaEditorRemitenteSearch.value) facturaEditorForm.remitente_cuenta_id = '';
        facturaEditorRemitenteDropdown.value = true;
    } else {
        const seleccionado = (props.cuentas || []).find((cuenta) => String(cuenta.id) === String(facturaEditorForm.destinatario_cuenta_id));
        if (cuentaEditorLabel(seleccionado) !== facturaEditorDestinatarioSearch.value) facturaEditorForm.destinatario_cuenta_id = '';
        facturaEditorDestinatarioDropdown.value = true;
    }
};

const abrirEdicionFactura = (grupo) => {
    if (!grupo?.pedidos?.length || grupo.pedidos.some(pedidoFacturado)) return;

    const primero = grupo.pedidos[0];
    facturaEditorGroupId.value = grupo.entregaId;
    facturaEditorForm.clearErrors();
    facturaEditorForm.remitente_cuenta_id = String(primero.remitente_cuenta_id || '');
    facturaEditorForm.destinatario_cuenta_id = String(primero.destinatario_cuenta_id || '');
    facturaEditorForm.items = grupo.pedidos.map((pedido) => ({
        pedido_id: pedido.id,
        paga: pedido.paga || 'destino',
        remito_numero: pedido.remito_numero || '',
        bultos: Number(pedido.bultos || 0),
        palets: Number(pedido.palets || 0),
        valor_declarado: Number(pedido.valor_declarado || 0),
        cr_importe: Number(pedido.cr_importe || 0),
        es_devolucion: !!pedido.es_devolucion,
        observacion: pedido.observacion || '',
    }));

    const remitente = (props.cuentas || []).find((cuenta) => String(cuenta.id) === String(primero.remitente_cuenta_id));
    const destinatario = (props.cuentas || []).find((cuenta) => String(cuenta.id) === String(primero.destinatario_cuenta_id));
    facturaEditorRemitenteSearch.value = cuentaEditorLabel(remitente);
    facturaEditorDestinatarioSearch.value = cuentaEditorLabel(destinatario);
    facturaEditorRemitenteDropdown.value = false;
    facturaEditorDestinatarioDropdown.value = false;
    facturaEditorFacturarCuentaId.value = String(facturarPorEntrega.facturar_por_entrega[grupo.entregaId] || grupo.suggested || '');
    facturaEditorEmpresaId.value = String(facturarPorEntrega.empresa_por_entrega[grupo.entregaId] || props.manifiesto?.empresa?.id || '');
    facturaEditorNetoInput.value = null;
    facturaEditorOpen.value = true;
};

const actualizarTarifaDesdeValorNetoEditor = (value) => {
    facturaEditorNetoInput.value = value;
    if (value === '' || value === null || value === undefined || !facturaEditorGroup.value) return;

    const valorNeto = Number(value);
    const detalleFactura = facturaEditorDetalle.value;
    const detalleTarifa = facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.value.entregaId];
    if (!Number.isFinite(valorNeto) || valorNeto < 0 || !detalleFactura || !detalleTarifa) return;

    const fleteObjetivo = Math.max(0, valorNeto - detalleFactura.seguro - detalleFactura.comisionCr);
    const bultos = detalleFactura.bultos;
    const palets = detalleFactura.palets;
    const tarifaBulto = Number(detalleTarifa.tarifa_bulto ?? detalleFactura.parametros.tarifa_bulto ?? 0);
    const tarifaPalet = Number(detalleTarifa.tarifa_palet ?? detalleFactura.parametros.tarifa_palet ?? 0);
    const redondear = (importe) => Math.round((Number(importe) + Number.EPSILON) * 100) / 100;

    if (bultos > 0 && palets > 0) {
        const fleteBase = bultos * tarifaBulto + palets * tarifaPalet;
        if (fleteBase > 0) {
            const factor = fleteObjetivo / fleteBase;
            detalleTarifa.tarifa_bulto = redondear(tarifaBulto * factor);
            detalleTarifa.tarifa_palet = redondear(tarifaPalet * factor);
        } else {
            detalleTarifa.tarifa_bulto = redondear(fleteObjetivo / (bultos + palets));
            detalleTarifa.tarifa_palet = detalleTarifa.tarifa_bulto;
        }
    } else if (bultos > 0) {
        detalleTarifa.tarifa_bulto = redondear(fleteObjetivo / bultos);
    } else if (palets > 0) {
        detalleTarifa.tarifa_palet = redondear(fleteObjetivo / palets);
    } else {
        return;
    }

    detalleTarifa.usar_bulto = bultos > 0;
    detalleTarifa.usar_palet = palets > 0;
    detalleTarifa.usar_valor = false;
    detalleTarifa.usar_servicio_minimo = false;
};

const guardarEdicionFactura = () => {
    const grupo = facturaEditorGroup.value;
    if (!grupo || !facturaEditorForm.remitente_cuenta_id || !facturaEditorForm.destinatario_cuenta_id) return;

    const grupoAnteriorId = grupo.entregaId;
    const idsPedidos = facturaEditorForm.items.map((item) => Number(item.pedido_id));
    const detalleTarifaAnterior = { ...(facturarPorEntrega.detalles_por_entrega[grupoAnteriorId] || {}) };
    const configuracionAnterior = configuracionInicialPorEntrega[grupoAnteriorId];
    const empresaId = facturaEditorEmpresaId.value;
    const cuentaFacturarId = facturaEditorFacturarCuentaId.value;
    const destCuentaIdAnterior = destinatarioCuentaId(grupo);
    const repartoForzado = Boolean(facturarPorEntrega.reparto_forzado_por_entrega?.[destCuentaIdAnterior]);

    facturaEditorForm.put(route('facturacion.manifiestos.editar-factura', props.manifiesto.id), {
        preserveScroll: true,
        onSuccess: async () => {
            facturaEditorOpen.value = false;
            await nextTick();

            const grupoActualizado = gruposFacturacion.value.find((g) => g.pedidos.some((pedido) => idsPedidos.includes(Number(pedido.id))));
            if (!grupoActualizado) return;

            const nuevoDestCuentaId = destinatarioCuentaId(grupoActualizado);
            facturarPorEntrega.detalles_por_entrega[grupoActualizado.entregaId] = { ...detalleTarifaAnterior, editar: false };
            facturarPorEntrega.empresa_por_entrega[grupoActualizado.entregaId] = empresaId;
            facturarPorEntrega.facturar_por_entrega[grupoActualizado.entregaId] = grupoActualizado.cuentas.some((cuenta) => String(cuenta.id) === String(cuentaFacturarId))
                ? cuentaFacturarId
                : String(grupoActualizado.suggested || '');
            facturarPorEntrega.reparto_forzado_por_entrega[nuevoDestCuentaId] = repartoForzado;
            configuracionInicialPorEntrega[grupoActualizado.entregaId] = configuracionAnterior || {
                detalle: serializarDetalleModificable(detalleTarifaAnterior),
                cuenta: String(facturarPorEntrega.facturar_por_entrega[grupoActualizado.entregaId] || ''),
                empresa: String(empresaId || ''),
                repartoForzado,
            };

            if (grupoAnteriorId !== grupoActualizado.entregaId) {
                delete facturarPorEntrega.detalles_por_entrega[grupoAnteriorId];
                delete facturarPorEntrega.empresa_por_entrega[grupoAnteriorId];
                delete facturarPorEntrega.facturar_por_entrega[grupoAnteriorId];
                delete configuracionInicialPorEntrega[grupoAnteriorId];
            }
        },
    });
};

const moverFocoBusquedaFactura = (tipo) => {
    if (!facturaEditorOpen.value) return;
    if (tipo === 'remitente') {
        facturaEditorRemitenteDropdown.value = true;
        nextTick(() => {
            facturaEditorRemitenteInput.value?.focus();
            facturaEditorRemitenteInput.value?.select();
        });
    } else {
        facturaEditorDestinatarioDropdown.value = true;
        nextTick(() => {
            facturaEditorDestinatarioInput.value?.focus();
            facturaEditorDestinatarioInput.value?.select();
        });
    }
};

const manejarAtajosEdicionFactura = (event) => {
    if (!facturaEditorOpen.value || event.altKey || event.ctrlKey || event.metaKey) return;
    if (event.key === 'F3') {
        event.preventDefault();
        moverFocoBusquedaFactura('remitente');
    } else if (event.key === 'F4') {
        event.preventDefault();
        moverFocoBusquedaFactura('destinatario');
    }
};

onMounted(() => window.addEventListener('keydown', manejarAtajosEdicionFactura));
onBeforeUnmount(() => window.removeEventListener('keydown', manejarAtajosEdicionFactura));

const detalleOverridesSnapshot = computed(() => JSON.stringify(facturarPorEntrega.detalles_por_entrega || {}));
const busquedaDestinatario = ref('');

const destinatarioNombreGrupo = (grupo) => {
    const pedido = grupo?.pedidos?.[0];
    return pedido?.destinatario?.razon_social
        || pedido?.destinatario_cuenta?.tercero?.razon_social
        || 'Sin destinatario';
};

const destinatarioCuitGrupo = (grupo) => {
    const pedido = grupo?.pedidos?.[0];
    return pedido?.destinatario?.cuit || pedido?.destinatario_cuenta?.tercero?.cuit || '';
};

const splitRelaciones = reactive({});
const configuracionInicialPorEntrega = reactive({});

const serializarDetalleModificable = (detalle) => {
    const copia = { ...(detalle || {}) };
    delete copia.editar;
    return JSON.stringify(copia);
};

const gruposFacturacion = computed(() => {
    detalleOverridesSnapshot.value;

    const ensureDet = (entregaId, tarifaBase, pedidos) => {
        if (!facturarPorEntrega.facturar_por_entrega?.[entregaId]) {
            facturarPorEntrega.facturar_por_entrega[entregaId] = '';
        }
        if (!facturarPorEntrega.detalles_por_entrega?.[entregaId]) {
            facturarPorEntrega.detalles_por_entrega[entregaId] = {
                editar: false,
                persistir_tarifa: false,
                moneda: props.manifiesto?.empresa?.moneda_base || 'ARS',
                tarifa_bulto: null,
                tarifa_palet: null,
                tarifa_valor_declarado_pct: null,
                flete_minimo: null,
                seguro_pct: null,
                seguro_minimo: null,
                seguro_tope: null,
                cr_comision_pct: null,
                cr_comision_minimo: null,
                cr_comision_tope: null,
                cr_importe_manual: null,
                comision_cr_manual: null,
                iva_pct: null,
                usar_bulto: pedidos.some((pedido) => Number(pedido.bultos || 0) > 0) && Number(tarifaBase?.tarifa_bulto || 0) > 0,
                usar_palet: pedidos.some((pedido) => Number(pedido.palets || 0) > 0) && Number(tarifaBase?.tarifa_palet || 0) > 0,
                usar_valor: true,
                usar_seguro: tarifaBase?.usar_seguro !== false,
                usar_servicio_minimo: false,
            };
        }
        const d = facturarPorEntrega.detalles_por_entrega[entregaId];
        if (d.usar_bulto === undefined) d.usar_bulto = pedidos.some((pedido) => Number(pedido.bultos || 0) > 0) && Number(tarifaBase?.tarifa_bulto || 0) > 0;
        if (d.usar_palet === undefined) d.usar_palet = pedidos.some((pedido) => Number(pedido.palets || 0) > 0) && Number(tarifaBase?.tarifa_palet || 0) > 0;
        if (d.usar_valor === undefined) d.usar_valor = true;
        if (d.usar_seguro === undefined) d.usar_seguro = tarifaBase?.usar_seguro !== false;
        if (d.usar_servicio_minimo === undefined) d.usar_servicio_minimo = false;
    };

    const grouped = new Map();
    for (const p of pedidosPendientes.value) {
        const key = tarifaKey(p.remitente_tercero_id, p.destinatario_tercero_id);
        if (!grouped.has(key)) grouped.set(key, []);
        grouped.get(key).push(p);
    }

    const out = [];
    for (const [relKey, pedidos] of grouped.entries()) {
        const [remIdStr, destIdStr] = relKey.split('-');
        const remId = Number(remIdStr || 0);
        const destId = Number(destIdStr || 0);
        const tarifaBase = resolveTarifa(remId, destId);

        if (splitRelaciones[relKey]) {
            for (const p of pedidos) {
                const entregaId = relKey + '-p' + p.id;
                ensureDet(entregaId, tarifaBase, [p]);
                const override = facturarPorEntrega.detalles_por_entrega?.[entregaId] || null;
                const detalle = calcFactura([p], tarifaBase, override, sinIvaEntrega(entregaId));
                const cuentas = new Map();
                if (p.remitente_cuenta) cuentas.set(p.remitente_cuenta.id, { id: p.remitente_cuenta.id, label: `${p.remitente_cuenta.tercero?.razon_social || 'Remitente'} (Origen)`, cuit: p.remitente_cuenta.tercero?.cuit || '', empresa_facturadora_preferida_id: p.remitente_cuenta.tercero?.empresa_facturadora_preferida_id });
                if (p.destinatario_cuenta) cuentas.set(p.destinatario_cuenta.id, { id: p.destinatario_cuenta.id, label: `${p.destinatario_cuenta.tercero?.razon_social || 'Destinatario'} (Destino)`, cuit: p.destinatario_cuenta.tercero?.cuit || '', empresa_facturadora_preferida_id: p.destinatario_cuenta.tercero?.empresa_facturadora_preferida_id });
                let suggested = '';
                if (p.paga === 'origen' && p.remitente_cuenta) suggested = String(p.remitente_cuenta.id);
                if (p.paga === 'destino' && p.destinatario_cuenta) suggested = String(p.destinatario_cuenta.id);
                out.push({ entregaId, pedidos: [p], detalle, cuentas: Array.from(cuentas.values()), suggested, isSingleRelacion: true, remitenteId: remId || null, destinatarioId: destId || null, relKey });
            }
        } else {
            const entregaId = relKey;
            ensureDet(entregaId, tarifaBase, pedidos);
            const override = facturarPorEntrega.detalles_por_entrega?.[entregaId] || null;
            const detalle = calcFactura(pedidos, tarifaBase, override, sinIvaEntrega(entregaId));
            const cuentas = new Map();
            for (const p of pedidos) {
                if (p.remitente_cuenta) cuentas.set(p.remitente_cuenta.id, { id: p.remitente_cuenta.id, label: `${p.remitente_cuenta.tercero?.razon_social || 'Remitente'} (Origen)`, cuit: p.remitente_cuenta.tercero?.cuit || '', empresa_facturadora_preferida_id: p.remitente_cuenta.tercero?.empresa_facturadora_preferida_id });
                if (p.destinatario_cuenta) cuentas.set(p.destinatario_cuenta.id, { id: p.destinatario_cuenta.id, label: `${p.destinatario_cuenta.tercero?.razon_social || 'Destinatario'} (Destino)`, cuit: p.destinatario_cuenta.tercero?.cuit || '', empresa_facturadora_preferida_id: p.destinatario_cuenta.tercero?.empresa_facturadora_preferida_id });
            }
            const pagas = Array.from(new Set(pedidos.map((p) => p.paga)));
            let suggested = '';
            if (pagas.length === 1) {
                if (pagas[0] === 'origen' && pedidos[0].remitente_cuenta) suggested = String(pedidos[0].remitente_cuenta.id);
                if (pagas[0] === 'destino' && pedidos[0].destinatario_cuenta) suggested = String(pedidos[0].destinatario_cuenta.id);
            }
            out.push({ entregaId, pedidos, detalle, cuentas: Array.from(cuentas.values()), suggested, isSingleRelacion: true, remitenteId: remId || null, destinatarioId: destId || null, relKey });
        }
    }

    return out.sort((a, b) => {
        const porDestinatario = destinatarioNombreGrupo(a).localeCompare(destinatarioNombreGrupo(b), 'es', { sensitivity: 'base' });
        if (porDestinatario !== 0) return porDestinatario;

        return (a.pedidos[0]?.id || 0) - (b.pedidos[0]?.id || 0);
    });
});

const gruposFacturacionVisibles = computed(() => {
    const query = busquedaDestinatario.value.trim().toLocaleLowerCase('es');
    if (!query) return gruposFacturacion.value;

    return gruposFacturacion.value.filter((grupo) => {
        const datosDestinatario = grupo.pedidos.flatMap((pedido) => [
            pedido.destinatario?.razon_social,
            pedido.destinatario?.cuit,
            pedido.destinatario_cuenta?.tercero?.razon_social,
            pedido.destinatario_cuenta?.tercero?.cuit,
        ]).filter(Boolean).join(' ').toLocaleLowerCase('es');

        return datosDestinatario.includes(query);
    });
});

const detalleGrupo = (g) => {
    const pedidos = g?.pedidos || [];
    const override = facturarPorEntrega.detalles_por_entrega?.[g.entregaId] || null;
    const tarifaBase = resolveTarifa(g.remitenteId, g.destinatarioId);
    return calcFactura(pedidos, tarifaBase, override, sinIvaEntrega(g.entregaId));
};

const backfillForm = useForm({ confirm: true });
const completarCuentas = () => {
    backfillForm.post(route('operacion.manifiestos.backfill-cuentas', props.manifiesto.id), { preserveScroll: true });
};

const autorizarForm = useForm({ tipo: 'FC' });
const tipoArcaPorComprobante = reactive({});

for (const c of props.comprobantes || []) {
    if (c.tipo === 'factura_interna' && !c.arca_cae) {
        tipoArcaPorComprobante[c.id] = c.arca_tipo_opciones?.[0]?.code || 'FC';
    }
}

const autorizarArca = (comprobanteId, tipo) => {
    autorizarForm.tipo = tipo;
    autorizarForm.post(route('operacion.comprobantes.autorizar-arca', comprobanteId), { preserveScroll: true });
};

const initFacturarMap = () => {
    const map = {};
    const det = {};
    const emp = {};
    const reparto = {};
    const configuracionInicial = {};
    for (const g of gruposFacturacion.value) {
        const empresaId = props.manifiesto?.empresa?.id || '';
        map[g.entregaId] = g.suggested || '';
        const cuentaInicial = g.cuentas.find((cuenta) => String(cuenta.id) === String(map[g.entregaId]));
        const empresaPreferidaId = cuentaInicial?.empresa_facturadora_preferida_id;
        emp[g.entregaId] = String(
            (props.empresas || []).some((empresa) => String(empresa.id) === String(empresaPreferidaId))
                ? empresaPreferidaId
                : empresaId
        );

        const destCuentaId = g.pedidos[0]?.destinatario_cuenta_id;
        if (destCuentaId && reparto[destCuentaId] === undefined) {
            reparto[destCuentaId] = false;
        }
        det[g.entregaId] = {
            editar: false,
            persistir_tarifa: false,
            moneda: props.manifiesto?.empresa?.moneda_base || 'ARS',
            tarifa_bulto: null,
            tarifa_palet: null,
            tarifa_valor_declarado_pct: null,
            flete_minimo: null,
            seguro_pct: null,
            seguro_minimo: null,
            seguro_tope: null,
            cr_comision_pct: null,
            cr_comision_minimo: null,
            cr_comision_tope: null,
            cr_importe_manual: null,
            comision_cr_manual: null,
            iva_pct: null,
            usar_bulto: g.pedidos.some((pedido) => Number(pedido.bultos || 0) > 0) && Number(resolveTarifa(g.remitenteId, g.destinatarioId).tarifa_bulto || 0) > 0,
            usar_palet: g.pedidos.some((pedido) => Number(pedido.palets || 0) > 0) && Number(resolveTarifa(g.remitenteId, g.destinatarioId).tarifa_palet || 0) > 0,
            usar_valor: true,
            usar_seguro: resolveTarifa(g.remitenteId, g.destinatarioId).usar_seguro !== false,
            usar_servicio_minimo: false,
        };
        configuracionInicial[g.entregaId] = {
            detalle: serializarDetalleModificable(det[g.entregaId]),
            cuenta: String(map[g.entregaId] || ''),
            empresa: String(emp[g.entregaId] || ''),
            repartoForzado: Boolean(destCuentaId ? reparto[destCuentaId] : false),
        };
    }
    facturarPorEntrega.facturar_por_entrega = map;
    facturarPorEntrega.detalles_por_entrega = det;
    facturarPorEntrega.empresa_por_entrega = emp;
    facturarPorEntrega.reparto_forzado_por_entrega = reparto;

    for (const entregaId of Object.keys(configuracionInicialPorEntrega)) {
        delete configuracionInicialPorEntrega[entregaId];
    }
    Object.assign(configuracionInicialPorEntrega, configuracionInicial);
};

initFacturarMap();

const grupoModificado = (grupo) => {
    const inicial = configuracionInicialPorEntrega[grupo.entregaId];
    if (!inicial) return false;

    const destinatarioId = destinatarioCuentaId(grupo);
    return serializarDetalleModificable(facturarPorEntrega.detalles_por_entrega[grupo.entregaId]) !== inicial.detalle
        || String(facturarPorEntrega.facturar_por_entrega[grupo.entregaId] || '') !== inicial.cuenta
        || String(facturarPorEntrega.empresa_por_entrega[grupo.entregaId] || '') !== inicial.empresa
        || Boolean(facturarPorEntrega.reparto_forzado_por_entrega?.[destinatarioId]) !== inicial.repartoForzado;
};

const faltanSelecciones = computed(() => {
    for (const g of gruposFacturacion.value) {
        const selected = facturarPorEntrega.facturar_por_entrega?.[g.entregaId] || '';
        if (!selected) return true;
    }
    return false;
});

const facturarSolo = (entregaId) => {
    const g = gruposFacturacion.value.find(x => x.entregaId === entregaId);
    if (!g || !facturarPorEntrega.facturar_por_entrega?.[entregaId]) {
        alert('Seleccioná a quién facturar');
        return;
    }
    if (!confirm('¿Confirmar facturación de este grupo?')) return;
    const destId = destinatarioCuentaId(g);
    const singleData = {
        facturar_por_entrega: { [entregaId]: facturarPorEntrega.facturar_por_entrega[entregaId] },
        detalles_por_entrega: { [entregaId]: facturarPorEntrega.detalles_por_entrega[entregaId] },
        empresa_por_entrega: { [entregaId]: facturarPorEntrega.empresa_por_entrega[entregaId] },
        reparto_forzado_por_entrega: { [destId]: facturarPorEntrega.reparto_forzado_por_entrega?.[destId] ?? false },
    };
    const keysToNull = ['tarifa_bulto','tarifa_palet','tarifa_valor_declarado_pct','flete_minimo','seguro_pct','seguro_minimo','seguro_tope','cr_comision_pct','cr_comision_minimo','cr_comision_tope','cr_importe_manual','comision_cr_manual','iva_pct','usar_bulto','usar_palet','usar_valor','usar_servicio_minimo','servicio_retiro'];
    const det = {};
    for (const [eid, v] of Object.entries(singleData.detalles_por_entrega || {})) {
        const x = { ...(v || {}) };
        delete x.editar;
        for (const k of keysToNull) if (x[k] === '') x[k] = null;
        det[eid] = x;
    }
    singleData.detalles_por_entrega = det;
    const oldIds = (props.comprobantes || []).map(c => c.id);
    facturarPorEntrega.transform(() => singleData).post(route('operacion.manifiestos.facturar', props.manifiesto.id), {
        preserveScroll: true,
        onSuccess: (page) => {
            const creados = page.props.flash?.comprobantes_creados || page.props.tt?.flash?.comprobantes_creados || page.props.comprobantes_creados || [];
            let ids = Array.isArray(creados) ? creados : [];
            if (!ids.length) {
                const newComps = (page.props.comprobantes || props.comprobantes || []).filter(c => !oldIds.includes(c.id));
                ids = newComps.map(c => c.id);
            }
            ids.forEach(id => {
                window.open(route('operacion.comprobantes.print', id), '_blank');
            });
        },
    });
};

const facturarSeleccionado = () => {
    facturarPorEntrega
        .transform((data) => {
            const out = { ...data };
            const det = {};
            const keysToNull = [
                'tarifa_bulto',
                'tarifa_palet',
                'tarifa_valor_declarado_pct',
                'flete_minimo',
                'seguro_pct',
                'seguro_minimo',
                'seguro_tope',
                'cr_comision_pct',
                'cr_comision_minimo',
                'cr_comision_tope',
                'cr_importe_manual',
                'comision_cr_manual',
                'iva_pct',
            ];
            for (const [entregaId, v] of Object.entries(data.detalles_por_entrega || {})) {
                const x = { ...(v || {}) };
                delete x.editar;
                for (const k of keysToNull) {
                    if (x[k] === '') x[k] = null;
                }
                det[entregaId] = x;
            }
            out.detalles_por_entrega = det;
            return out;
        })
        .post(route('operacion.manifiestos.facturar', props.manifiesto.id), { preserveScroll: true });
};

const emitirGuias = () => {
    facturarPorEntrega
        .transform((data) => {
            const out = { ...data };
            const det = {};
            const keysToNull = [
                'tarifa_bulto',
                'tarifa_palet',
                'tarifa_valor_declarado_pct',
                'flete_minimo',
                'seguro_pct',
                'seguro_minimo',
                'seguro_tope',
                'cr_comision_pct',
                'cr_comision_minimo',
                'cr_comision_tope',
                'iva_pct',
            ];
            for (const [entregaId, v] of Object.entries(data.detalles_por_entrega || {})) {
                const x = { ...(v || {}) };
                delete x.editar;
                for (const k of keysToNull) {
                    if (x[k] === '') x[k] = null;
                }
                det[entregaId] = x;
            }
            out.detalles_por_entrega = det;
            return out;
        })
        .post(route('operacion.manifiestos.emitir-guias', props.manifiesto.id), { preserveScroll: true });
};

const formatFecha = (value) => {
    if (!value) return '-';
    const s = String(value).slice(0, 10);
    const [yyyy, mm, dd] = s.split('-');
    if (!yyyy || !mm || !dd) return s;
    return `${dd}-${mm}-${yyyy}`;
};

const formatMoney = (n) => {
    const x = Number(n || 0);
    return x.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};

const comprobanteTipoLabel = (tipo) => {
    if (tipo === 'guia_envio') return 'Guia no fiscal';
    if (tipo === 'factura_interna') return 'Factura';
    if (tipo === 'nota_credito_interna') return 'Nota de credito';
    return tipo || '-';
};

const errorLabels = {
    bultos: 'Bultos',
    palets: 'Palets',
    roturas: 'Roturas',
    bultos_abiertos: 'Bultos abiertos',
};
const formatRecepcionErrores = (errores) => (errores || []).map((e) => errorLabels[e] || e).join(', ');
const destinatarioCuentaId = (g) => g.pedidos[0]?.destinatario_cuenta_id || g.entregaId;

const pedidosSinControl = computed(() => (props.manifiesto.pedidos || []).filter((p) => !p.recepcion_estado));

const direccionCuenta = ref(null);
const direccionModalOpen = ref(false);
const direccionForm = useForm({
    direccion_fiscal: '',
    localidad_fiscal: '',
    provincia_fiscal: '',
    codigo_postal_fiscal: '',
    direccion_entrega: '',
});

const editarDirecciones = (cuenta) => {
    if (!cuenta?.id) return;
    direccionCuenta.value = cuenta;
    direccionForm.direccion_fiscal = cuenta.tercero?.domicilio_fiscal?.calle || cuenta.tercero?.domicilio_fiscal?.direccion || cuenta.direccion || '';
    direccionForm.localidad_fiscal = cuenta.tercero?.domicilio_fiscal?.ciudad || cuenta.localidad || '';
    direccionForm.provincia_fiscal = cuenta.tercero?.domicilio_fiscal?.provincia || cuenta.provincia?.nombre || '';
    direccionForm.codigo_postal_fiscal = cuenta.tercero?.domicilio_fiscal?.codigo_postal || cuenta.cp || '';
    direccionForm.direccion_entrega = cuenta.direccion_entrega || cuenta.direccion || '';
    direccionForm.clearErrors();
    direccionModalOpen.value = true;
};

const guardarDirecciones = () => {
    if (!direccionCuenta.value) return;
    direccionForm.put(route('facturacion.cuentas.direcciones.update', direccionCuenta.value.id), {
        preserveScroll: true,
        onSuccess: () => { direccionModalOpen.value = false; },
    });
};

const cuentaSeleccionadaLabel = (g) => {
    const selectedId = facturarPorEntrega.facturar_por_entrega[g.entregaId];
    return selectedId ? g.cuentas.find((cuenta) => String(cuenta.id) === String(selectedId)) || null : null;
};

const actualizarEmpresaPreferida = (g) => {
    const empresaPreferidaId = cuentaSeleccionadaLabel(g)?.empresa_facturadora_preferida_id;
    if ((props.empresas || []).some((empresa) => String(empresa.id) === String(empresaPreferidaId))) {
        facturarPorEntrega.empresa_por_entrega[g.entregaId] = String(empresaPreferidaId);
    }
};

const pedidosConErrorDeGrupo = (g) => (g?.pedidos || []).filter((p) => p.recepcion_estado === 'con_error');
const tieneErroresGrupo = (g) => pedidosConErrorDeGrupo(g).length > 0;

const pedidoFacturado = (pedido) => !!(pedido?.comprobantes && pedido.comprobantes.length);

const agregarModalOpen = ref(false);
const pedidoForm = useForm({
    remitente: { cuit: '', razon_social: '' },
    destinatario: { cuit: '', razon_social: '' },
    paga: 'destino',
    remito_numero: '',
    bultos: 0,
    palets: 0,
    valor_declarado: 0,
    es_devolucion: false,
    cr_importe: '',
});

const abrirAgregar = () => {
    pedidoForm.clearErrors();
    agregarModalOpen.value = true;
};

const cerrarAgregar = () => {
    agregarModalOpen.value = false;
};

const enviarPedido = () => {
    pedidoForm.post(route('operacion.manifiestos.pedidos.store', props.manifiesto.id), {
        preserveScroll: true,
        onSuccess: () => {
            cerrarAgregar();
            pedidoForm.reset();
            pedidoForm.paga = 'destino';
            pedidoForm.bultos = 0;
            pedidoForm.palets = 0;
            pedidoForm.valor_declarado = 0;
        },
    });
};
</script>

<template>
    <AppLayout :title="`Facturacion / Manifiesto #${manifiesto.id}`">
        <Head :title="`Facturacion / Manifiesto #${manifiesto.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Facturacion / Manifiesto #{{ manifiesto.id }}</h2>
                    <div class="mt-1 text-sm text-gray-600">
                        {{ formatFecha(manifiesto.fecha) }} · {{ manifiesto.empresa?.razon_social || '-' }} · {{ manifiesto.deposito?.nombre || '-' }}
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <BackLink>
                        <SecondaryButton>Volver</SecondaryButton>
                    </BackLink>
                    <Link :href="route('operacion.manifiestos.show', manifiesto.id)">
                        <SecondaryButton>Ver en Operacion</SecondaryButton>
                    </Link>
                </div>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div v-if="flashSuccess" class="bg-green-50 border border-green-200 text-green-900 px-4 py-3 rounded">
                {{ flashSuccess }}
            </div>

            <div v-if="flashError" class="bg-red-50 border border-red-200 text-red-900 px-4 py-3 rounded">
                {{ flashError }}
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <div class="text-xs uppercase tracking-wider text-gray-500">Transporte</div>
                        <div class="mt-1 text-sm text-gray-900">{{ manifiesto.transporte || '-' }}</div>
                    </div>
                    <div>
                        <div class="text-xs uppercase tracking-wider text-gray-500">Chofer</div>
                        <div class="mt-1 text-sm text-gray-900">{{ manifiesto.chofer || '-' }}</div>
                    </div>
                    <div>
                        <div class="text-xs uppercase tracking-wider text-gray-500">Patentes</div>
                        <div class="mt-1 text-sm text-gray-900">
                            {{ manifiesto.patente_camion || '-' }}<span v-if="manifiesto.patente_acoplado"> / {{ manifiesto.patente_acoplado }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <h3 class="text-base font-semibold text-gray-900">Pedidos</h3>
                        <p class="mt-1 text-sm text-gray-600">{{ statsFacturacion.total }} cargados · {{ statsFacturacion.pendientes }} pendientes · {{ statsFacturacion.emitidos }} comprobantes</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <SecondaryButton v-if="canFacturar" @click.prevent="abrirAgregar">Agregar item</SecondaryButton>
                        <SecondaryButton v-if="permiteGuiasNoFiscales" :disabled="facturarPorEntrega.processing || !gruposFacturacion.length || faltanSelecciones" @click.prevent="emitirGuias">Emitir guias</SecondaryButton>
                    </div>
                </div>

                <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50 p-4">
                    <div class="text-sm font-medium text-gray-900">Facturacion</div>
                    <p class="mt-1 text-xs text-gray-600">Se crea 1 comprobante por cuenta de entrega. Elegi la cuenta a facturar por cada grupo.</p>
                    <p v-if="!permiteGuiasNoFiscales" class="mt-1 text-xs text-gray-500">Esta empresa no tiene habilitada la emision de guias no fiscales.</p>

                    <div v-if="faltanSelecciones && gruposFacturacion.length" class="mt-3 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                        Falta seleccionar "Facturar a" en uno o mas grupos.
                    </div>
                    <div v-if="pedidosSinControl.length" class="mt-3 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                        Hay pedidos sin controlar. Se pueden facturar igual, pero no estaran disponibles para la hoja de ruta de reparto hasta que se controlen como correctos.
                    </div>

                    <div class="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                        <div class="rounded-md border border-gray-200 bg-white px-3 py-2">
                            <div class="text-xs text-gray-500">Pedidos</div>
                            <div class="font-medium text-gray-900">{{ statsFacturacion.total }}</div>
                        </div>
                        <div class="rounded-md border border-gray-200 bg-white px-3 py-2">
                            <div class="text-xs text-gray-500">Pendientes</div>
                            <div class="font-medium text-gray-900">{{ statsFacturacion.pendientes }}</div>
                        </div>
                        <div class="rounded-md border border-gray-200 bg-white px-3 py-2">
                            <div class="text-xs text-gray-500">Sin entrega</div>
                            <div class="font-medium text-gray-900">{{ statsFacturacion.sinEntrega }}</div>
                        </div>
                        <div class="rounded-md border border-gray-200 bg-white px-3 py-2">
                            <div class="text-xs text-gray-500">Comprobantes</div>
                            <div class="font-medium text-gray-900">{{ statsFacturacion.emitidos }}</div>
                        </div>
                    </div>

                    <div v-if="statsFacturacion.sinEntrega" class="mt-4 flex items-center justify-between gap-4 flex-wrap">
                        <div class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                            Hay pedidos pendientes sin cuenta de entrega. Primero completa cuentas para poder facturar.
                        </div>
                        <PrimaryButton :disabled="backfillForm.processing" @click.prevent="completarCuentas">Completar cuentas</PrimaryButton>
                    </div>

                    <div v-if="gruposFacturacion.length" class="mt-4 flex items-center gap-3">
                        <TextInput
                            v-model="busquedaDestinatario"
                            type="search"
                            class="block w-full max-w-md text-sm"
                            placeholder="Buscar destinatario por nombre o CUIT..."
                        />
                        <span class="shrink-0 text-xs text-gray-500">{{ gruposFacturacionVisibles.length }} de {{ gruposFacturacion.length }} grupos</span>
                    </div>

                    <div class="mt-3 space-y-3">
                        <div
                            v-for="g in gruposFacturacionVisibles"
                            :key="g.entregaId"
                            class="rounded-lg border-2 shadow-sm"
                            :class="grupoModificado(g) ? 'border-amber-400 bg-amber-50/40' : 'border-gray-300 bg-white'"
                        >
                            <div class="flex items-center justify-between gap-2 px-4 py-2 border-b-2" :class="grupoModificado(g) ? 'border-amber-300 bg-amber-100' : 'border-gray-300 bg-gray-100'">
                                <div class="text-xs font-medium text-gray-700 flex items-center gap-2">
                                    <span>{{ g.pedidos[0]?.remitente?.razon_social || '-' }} →</span>
                                    <span class="rounded border border-indigo-200 bg-indigo-50 px-2 py-0.5 font-semibold text-indigo-900">{{ destinatarioNombreGrupo(g) }}</span>
                                    <button v-if="g.pedidos[0]?.destinatario_cuenta" type="button" class="text-[10px] text-indigo-700 underline hover:text-indigo-900" @click="editarDirecciones(g.pedidos[0].destinatario_cuenta)">Dirección reparto</button>
                                    <span v-if="destinatarioCuitGrupo(g)" class="text-[10px] text-gray-500">CUIT {{ destinatarioCuitGrupo(g) }}</span>
                                    <span v-if="grupoModificado(g)" class="inline-flex items-center gap-1 rounded-full bg-amber-200 px-2 py-0.5 text-[10px] font-semibold text-amber-900"><span aria-hidden="true">✓</span> Modificada</span>
                                    <span class="text-gray-400">·</span>
                                    <span>{{ g.pedidos.length }} ped · {{ detalleGrupo(g).moneda }} {{ formatMoney(detalleGrupo(g).total) }}</span>
                                    <label v-if="g.relKey && (g.pedidos.length > 1 || splitRelaciones[g.relKey])" class="inline-flex items-center gap-1 text-[10px] text-gray-500 cursor-pointer select-none">
                                        <input type="checkbox" v-model="splitRelaciones[g.relKey]" class="rounded border-gray-300" />
                                        {{ splitRelaciones[g.relKey] ? 'Unificar' : 'Separar' }}
                                    </label>
                                </div>
                                <div class="flex flex-col gap-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="text-[10px] font-semibold text-indigo-700 uppercase tracking-wider">A quién facturar</div>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <select
                                            v-model="facturarPorEntrega.facturar_por_entrega[g.entregaId]"
                                            class="border-gray-300 rounded text-xs py-1 px-1 w-44 focus:border-indigo-500 focus:ring-indigo-500"
                                            @change="actualizarEmpresaPreferida(g)"
                                        >
                                            <option value="">(facturar a)</option>
                                            <option v-for="c in g.cuentas" :key="c.id" :value="String(c.id)">
                                                {{ c.label }}{{ c.cuit ? ' CUIT ' + c.cuit : '' }}
                                            </option>
                                        </select>
                                        <select
                                            v-model="facturarPorEntrega.empresa_por_entrega[g.entregaId]"
                                            class="border-gray-300 rounded text-xs py-1 px-1 w-36 focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option v-for="emp in empresas" :key="emp.id" :value="String(emp.id)">
                                                {{ emp.razon_social }}
                                            </option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div v-if="tieneErroresGrupo(g)" class="bg-red-50 border-y border-red-200 px-4 py-3">
                                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                                    <div class="text-sm text-red-900">
                                        <div class="font-semibold">Pedidos con errores de recepcion</div>
                                        <ul class="mt-1 space-y-1">
                                            <li v-for="p in pedidosConErrorDeGrupo(g)" :key="p.id">
                                                Pedido #{{ p.id }} (remito {{ p.remito_numero || '-' }}):
                                                <span class="font-medium">{{ formatRecepcionErrores(p.recepcion_errores) }}</span>
                                                <span v-if="p.recepcion_observacion"> · {{ p.recepcion_observacion }}</span>
                                            </li>
                                        </ul>
                                    </div>
                                    <label class="inline-flex items-center gap-2 text-xs text-red-900 whitespace-nowrap cursor-pointer select-none">
                                        <Checkbox v-model:checked="facturarPorEntrega.reparto_forzado_por_entrega[destinatarioCuentaId(g)]" />
                                        <span>Enviar a reparto igual</span>
                                    </label>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200 text-xs">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-3 py-1.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Remito</th>
                                            <th class="px-3 py-1.5 text-center text-xs font-medium text-gray-500 uppercase tracking-wider">Bultos</th>
                                            <th class="px-3 py-1.5 text-center text-xs font-medium text-gray-500 uppercase tracking-wider">Palets</th>
                                            <th class="px-3 py-1.5 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Valor decl.</th>
                                            <th class="px-3 py-1.5 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">CR</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        <tr v-for="p in g.pedidos" :key="p.id" class="hover:bg-gray-50">
                                            <td class="px-3 py-1.5 whitespace-nowrap font-mono text-gray-900">{{ p.remito_numero || '-' }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-center text-gray-700">{{ p.bultos }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-center text-gray-700">{{ p.palets }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-right font-mono text-gray-700">${{ formatMoney(p.valor_declarado) }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-right font-mono text-gray-700">{{ p.cr_importe ? '$' + formatMoney(p.cr_importe) : '-' }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div class="flex items-center justify-between gap-2 px-4 py-2 border-t border-gray-100">
                                <div class="text-xs text-gray-600">
                                    Bultos: {{ detalleGrupo(g).bultos }} · Palets: {{ detalleGrupo(g).palets }} · Valor: {{ detalleGrupo(g).moneda }} {{ formatMoney(detalleGrupo(g).valorDeclarado) }} · CR: {{ detalleGrupo(g).moneda }} {{ formatMoney(detalleGrupo(g).crImporte) }}
                                    · Flete: {{ detalleGrupo(g).moneda }} {{ formatMoney(detalleGrupo(g).flete) }} · IVA: {{ detalleGrupo(g).moneda }} {{ formatMoney(detalleGrupo(g).iva) }}
                                </div>
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        class="text-xs text-indigo-700 underline hover:text-indigo-900"
                                        @click.prevent="abrirEdicionFactura(g)"
                                    >Editar factura</button>
                                    <button
                                        type="button"
                                        class="text-xs bg-indigo-600 text-white px-2 py-1 rounded hover:bg-indigo-700"
                                        :disabled="!facturarPorEntrega.facturar_por_entrega[g.entregaId]"
                                        @click.prevent="facturarSolo(g.entregaId)"
                                    >
                                        Facturar
                                    </button>
                                    <div v-if="!g.isSingleRelacion" class="text-[10px] text-gray-500">(mezcla)</div>
                                </div>
                            </div>
                        </div>

                        <div v-if="!gruposFacturacion.length" class="text-sm text-gray-600">No hay pedidos pendientes de facturar.</div>
                        <div v-else-if="!gruposFacturacionVisibles.length" class="text-sm text-gray-600">No hay destinatarios que coincidan con la búsqueda.</div>
                    </div>
                </div>

                <div v-if="(comprobantes || []).length" class="mt-6 rounded-lg border border-gray-200 bg-white overflow-hidden">
                    <div class="px-6 py-4 border-b border-gray-200">
                        <div class="text-sm font-medium text-gray-900">Comprobantes emitidos</div>
                        <div class="mt-1 text-xs text-gray-600">Generados para este manifiesto.</div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Tipo</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Entrega</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Facturar</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Fecha</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th>
                                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">ARCA</th>
                            </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <tr v-for="c in comprobantes" :key="c.id">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-mono text-gray-900">
                                        <div class="flex items-center gap-2">
                                            <Link :href="route('operacion.comprobantes.show', c.id)" class="text-indigo-600 hover:text-indigo-800">#{{ c.id }}</Link>
                                            <span v-if="c.estado === 'emitida'" class="inline-flex items-center gap-1 rounded-full bg-green-100 px-2 py-0.5 font-sans text-[10px] font-semibold text-green-800"><span aria-hidden="true">✓</span> Emitida</span>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">
                                        {{ comprobanteTipoLabel(c.tipo) }}
                                        <span v-if="c.detalle_facturacion?.errores_recepcion?.length" class="ml-2 inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">
                                            Con errores
                                        </span>
                                        <span v-else-if="c.detalle_facturacion?.reparto_forzado" class="ml-2 inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                                            Reparto forzado
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-700">
                                        <div class="font-medium text-gray-900">{{ c.entrega_cuenta?.tercero?.razon_social || '-' }}</div>
                                        <div class="text-xs text-gray-500">CUIT {{ c.entrega_cuenta?.tercero?.cuit || '-' }} · Nro {{ c.entrega_cuenta?.numero_cliente || '-' }}</div>
                                        <button v-if="c.entrega_cuenta" type="button" class="mt-1 text-xs text-indigo-700 hover:text-indigo-900" @click="editarDirecciones(c.entrega_cuenta)">Editar direcciones</button>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-700">
                                        <div class="font-medium text-gray-900">{{ c.facturar_cuenta?.tercero?.razon_social || '-' }}</div>
                                        <div class="text-xs text-gray-500">CUIT {{ c.facturar_cuenta?.tercero?.cuit || '-' }} · Nro {{ c.facturar_cuenta?.numero_cliente || '-' }}</div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ String(c.fecha_emision || '').slice(0, 10) }}</td>
                                     <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">{{ c.moneda }} {{ c.total }}</td>
                                     <td class="px-6 py-4 whitespace-nowrap text-right text-sm">
                                         <div v-if="c.arca_cae" class="text-xs text-gray-700">
                                             <div>CAE {{ c.arca_cae }}</div>
                                             <div class="text-gray-500">Vto {{ String(c.arca_cae_vto || '').slice(0, 10) }}</div>
                                         </div>
                                         <div v-else-if="c.tipo === 'factura_interna'" class="flex justify-end gap-2 items-center">
                                             <select
                                                 v-model="tipoArcaPorComprobante[c.id]"
                                                 class="block border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-xs"
                                             >
                                                 <option v-for="op in c.arca_tipo_opciones || []" :key="op.code" :value="op.code">{{ op.label }}</option>
                                             </select>
                                             <button
                                                 type="button"
                                                 class="px-3 py-2 text-xs rounded border border-gray-200 bg-white hover:bg-gray-50"
                                                 :disabled="autorizarForm.processing || !(c.arca_tipo_opciones || []).length"
                                                 @click.prevent="autorizarArca(c.id, tipoArcaPorComprobante[c.id])"
                                             >
                                                 Autorizar ARCA
                                             </button>
                                         </div>
                                         <div v-else-if="c.tipo === 'nota_credito_interna' && c.comprobante_origen?.arca_tipo_cbte" class="flex justify-end gap-2">
                                             <button
                                                 type="button"
                                                 class="px-3 py-2 text-xs rounded border border-gray-200 bg-white hover:bg-gray-50"
                                                 :disabled="autorizarForm.processing"
                                                 @click.prevent="autorizarArca(c.id, c.comprobante_origen.arca_tipo_cbte)"
                                             >
                                                 Autorizar NC
                                             </button>
                                         </div>
                                         <div v-else class="text-xs text-gray-500">No fiscal</div>
                                      </td>
                                  </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <DialogModal :show="direccionModalOpen" @close="direccionModalOpen = false">
            <template #title>Direcciones del cliente</template>
            <template #content>
                <form class="space-y-3" @submit.prevent="guardarDirecciones">
                    <div>
                        <InputLabel value="Dirección fiscal" />
                        <TextInput v-model="direccionForm.direccion_fiscal" type="text" class="mt-1 block w-full" />
                        <InputError :message="direccionForm.errors.direccion_fiscal" />
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <InputLabel value="Localidad fiscal" />
                            <TextInput v-model="direccionForm.localidad_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError :message="direccionForm.errors.localidad_fiscal" />
                        </div>
                        <div>
                            <InputLabel value="Provincia fiscal" />
                            <TextInput v-model="direccionForm.provincia_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError :message="direccionForm.errors.provincia_fiscal" />
                        </div>
                        <div>
                            <InputLabel value="Código postal fiscal" />
                            <TextInput v-model="direccionForm.codigo_postal_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError :message="direccionForm.errors.codigo_postal_fiscal" />
                        </div>
                    </div>
                    <div>
                        <InputLabel value="Dirección de entrega para reparto" />
                        <TextInput v-model="direccionForm.direccion_entrega" type="text" class="mt-1 block w-full" placeholder="Dirección completa: calle, número, localidad y referencias" />
                        <InputError :message="direccionForm.errors.direccion_entrega" />
                    </div>
                </form>
            </template>
            <template #footer>
                <SecondaryButton @click="direccionModalOpen = false">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="direccionForm.processing" @click="guardarDirecciones">Guardar direcciones</PrimaryButton>
            </template>
        </DialogModal>

        <DialogModal :show="facturaEditorOpen" max-width="2xl" @close="facturaEditorOpen = false">
            <template #title>Editar factura del manifiesto</template>
            <template #content>
                <form v-if="facturaEditorGroup" class="max-h-[70vh] space-y-4 overflow-y-auto pr-1" @submit.prevent="guardarEdicionFactura">
                    <p class="text-xs text-gray-600">
                        {{ facturaEditorForm.items.length }} pedidos · {{ facturaEditorDetalle?.moneda }} {{ formatMoney(facturaEditorDetalle?.total) }}
                    </p>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="relative">
                            <div class="flex items-center justify-between gap-2">
                                <InputLabel value="Remitente" />
                                <span class="rounded border border-gray-300 bg-gray-50 px-1.5 py-0.5 text-[10px] text-gray-600">F3</span>
                            </div>
                            <input
                                ref="facturaEditorRemitenteInput"
                                v-model="facturaEditorRemitenteSearch"
                                type="search"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                placeholder="Buscar cliente por nombre o CUIT..."
                                @focus="facturaEditorRemitenteDropdown = true"
                                @input="cambiarBusquedaCuentaEditor('remitente')"
                            />
                            <div v-if="facturaEditorRemitenteDropdown && facturaEditorRemitentes.length" class="absolute z-20 mt-1 max-h-48 w-full overflow-auto rounded border border-gray-300 bg-white shadow-lg">
                                <button v-for="cuenta in facturaEditorRemitentes" :key="cuenta.id" type="button" class="block w-full border-b border-gray-100 px-3 py-2 text-left text-xs hover:bg-indigo-50" @mousedown.prevent="seleccionarCuentaEditor('remitente', cuenta)">
                                    <span class="font-medium text-gray-900">{{ cuentaEditorLabel(cuenta) }}</span>
                                    <span class="block text-gray-500">{{ cuenta.tercero?.cuit || 'Sin CUIT' }}</span>
                                </button>
                            </div>
                            <div v-else-if="facturaEditorRemitenteDropdown && facturaEditorRemitenteSearch" class="absolute z-20 mt-1 w-full rounded border border-gray-300 bg-white p-3 text-xs text-gray-500 shadow-lg">No se encontraron clientes.</div>
                            <InputError :message="facturaEditorForm.errors.remitente_cuenta_id" />
                        </div>
                        <div class="relative">
                            <div class="flex items-center justify-between gap-2">
                                <InputLabel value="Destinatario" />
                                <span class="rounded border border-gray-300 bg-gray-50 px-1.5 py-0.5 text-[10px] text-gray-600">F4</span>
                            </div>
                            <input
                                ref="facturaEditorDestinatarioInput"
                                v-model="facturaEditorDestinatarioSearch"
                                type="search"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                placeholder="Buscar cliente por nombre o CUIT..."
                                @focus="facturaEditorDestinatarioDropdown = true"
                                @input="cambiarBusquedaCuentaEditor('destinatario')"
                            />
                            <div v-if="facturaEditorDestinatarioDropdown && facturaEditorDestinatarios.length" class="absolute z-20 mt-1 max-h-48 w-full overflow-auto rounded border border-gray-300 bg-white shadow-lg">
                                <button v-for="cuenta in facturaEditorDestinatarios" :key="cuenta.id" type="button" class="block w-full border-b border-gray-100 px-3 py-2 text-left text-xs hover:bg-indigo-50" @mousedown.prevent="seleccionarCuentaEditor('destinatario', cuenta)">
                                    <span class="font-medium text-gray-900">{{ cuentaEditorLabel(cuenta) }}</span>
                                    <span class="block text-gray-500">{{ cuenta.tercero?.cuit || 'Sin CUIT' }}</span>
                                </button>
                            </div>
                            <div v-else-if="facturaEditorDestinatarioDropdown && facturaEditorDestinatarioSearch" class="absolute z-20 mt-1 w-full rounded border border-gray-300 bg-white p-3 text-xs text-gray-500 shadow-lg">No se encontraron clientes.</div>
                            <InputError :message="facturaEditorForm.errors.destinatario_cuenta_id" />
                        </div>
                    </div>
                    <p class="text-[10px] text-gray-500">F3 enfoca la búsqueda de remitente; F4 enfoca la búsqueda de destinatario.</p>

                    <div>
                        <InputLabel value="Facturar a" />
                        <select v-model="facturaEditorFacturarCuentaId" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                            <option value="">Seleccionar cliente a facturar...</option>
                            <option v-if="facturaEditorRemitente" :value="String(facturaEditorRemitente.id)">{{ cuentaEditorLabel(facturaEditorRemitente) }} (Remitente)</option>
                            <option v-if="facturaEditorDestinatario" :value="String(facturaEditorDestinatario.id)">{{ cuentaEditorLabel(facturaEditorDestinatario) }} (Destinatario)</option>
                        </select>
                    </div>

                    <div class="overflow-x-auto rounded border border-gray-200">
                        <table class="min-w-[760px] divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-2 py-2 text-left font-medium text-gray-500">Remito</th>
                                    <th class="px-2 py-2 text-right font-medium text-gray-500">Bultos</th>
                                    <th class="px-2 py-2 text-right font-medium text-gray-500">Palets</th>
                                    <th class="px-2 py-2 text-right font-medium text-gray-500">Valor declarado</th>
                                    <th class="px-2 py-2 text-right font-medium text-gray-500">CR</th>
                                    <th class="px-2 py-2 text-left font-medium text-gray-500">Paga</th>
                                    <th class="px-2 py-2 text-left font-medium text-gray-500">Observación</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                <tr v-for="item in facturaEditorForm.items" :key="item.pedido_id">
                                    <td class="px-2 py-1.5"><TextInput v-model="item.remito_numero" type="text" class="block w-28 text-xs" placeholder="Remito" /></td>
                                    <td class="px-2 py-1.5"><TextInput v-model="item.bultos" type="number" min="0" class="block w-16 text-right text-xs" @input="facturaEditorNetoInput = null" /></td>
                                    <td class="px-2 py-1.5"><TextInput v-model="item.palets" type="number" min="0" class="block w-16 text-right text-xs" @input="facturaEditorNetoInput = null" /></td>
                                    <td class="px-2 py-1.5"><TextInput v-model="item.valor_declarado" type="number" min="0" step="0.01" class="block w-28 text-right text-xs" @input="facturaEditorNetoInput = null" /></td>
                                    <td class="px-2 py-1.5"><TextInput v-model="item.cr_importe" type="number" min="0" step="0.01" class="block w-24 text-right text-xs" @input="facturaEditorNetoInput = null" /></td>
                                    <td class="px-2 py-1.5">
                                        <select v-model="item.paga" class="block w-24 rounded-md border-gray-300 text-xs shadow-sm">
                                            <option value="origen">Origen</option>
                                            <option value="destino">Destino</option>
                                        </select>
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <div class="flex items-center gap-1">
                                            <TextInput v-model="item.observacion" type="text" class="block w-32 text-xs" placeholder="Observación" />
                                            <Checkbox v-model:checked="item.es_devolucion" />
                                            <span class="whitespace-nowrap text-[10px] text-gray-500">Devolución</span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <InputError :message="facturaEditorForm.errors.items" />

                    <div v-if="facturaEditorDetalle" class="rounded border border-gray-200 bg-gray-50 p-3">
                        <div class="mb-2 text-xs font-semibold text-gray-800">Importe y tarifas · {{ facturaEditorDetalle.moneda }}</div>
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            <div>
                                <div class="flex items-center gap-1">
                                    <input type="checkbox" v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_bulto" class="rounded border-gray-300" @change="facturaEditorNetoInput = null" />
                                    <InputLabel value="Tarifa bulto" class="!mb-0" />
                                </div>
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].tarifa_bulto" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" placeholder="Usar tarifa" :disabled="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_bulto === false" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <div class="flex items-center gap-1">
                                    <input type="checkbox" v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_palet" class="rounded border-gray-300" @change="facturaEditorNetoInput = null" />
                                    <InputLabel value="Tarifa palet" class="!mb-0" />
                                </div>
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].tarifa_palet" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" placeholder="Usar tarifa" :disabled="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_palet === false" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <div class="flex items-center gap-1">
                                    <input type="checkbox" v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_valor" class="rounded border-gray-300" @change="facturaEditorNetoInput = null" />
                                    <InputLabel value="% valor declarado" class="!mb-0" />
                                </div>
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].tarifa_valor_declarado_pct" type="number" min="0" step="0.0001" class="mt-1 block w-full text-xs" :disabled="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_valor === false" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Valor neto total" />
                                <TextInput
                                    :model-value="facturaEditorNetoInput ?? Number(facturaEditorDetalle.subtotalGravado || 0).toFixed(2)"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    class="mt-1 block w-full text-xs"
                                    :disabled="!facturaEditorDetalle.bultos && !facturaEditorDetalle.palets"
                                    @update:model-value="actualizarTarifaDesdeValorNetoEditor"
                                />
                            </div>
                            <div>
                                <div class="flex items-center gap-1">
                                    <input type="checkbox" v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_servicio_minimo" class="rounded border-gray-300" @change="facturaEditorNetoInput = null" />
                                    <InputLabel value="Servicio mínimo" class="!mb-0" />
                                </div>
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].flete_minimo" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" placeholder="Usar tarifa" :disabled="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_servicio_minimo === false" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <div class="flex items-center gap-1">
                                    <input type="checkbox" v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_seguro" class="rounded border-gray-300" @change="facturaEditorNetoInput = null" />
                                    <InputLabel value="Aplicar seguro" class="!mb-0" />
                                </div>
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].seguro_pct" type="number" min="0" step="0.0001" class="mt-1 block w-full text-xs" :disabled="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].usar_seguro === false" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Seguro mínimo" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].seguro_minimo" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Seguro máximo" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].seguro_tope" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Comisión CR %" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].cr_comision_pct" type="number" min="0" step="0.0001" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Comisión CR mínima" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].cr_comision_minimo" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Comisión CR máxima" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].cr_comision_tope" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="CR total manual" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].cr_importe_manual" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Comisión CR manual" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].comision_cr_manual" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div>
                                <InputLabel value="Servicio de retiro" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].servicio_retiro" type="number" min="0" step="0.01" class="mt-1 block w-full text-xs" @input="facturaEditorNetoInput = null" />
                            </div>
                            <div v-if="!empresaSinIva(facturaEditorEmpresaId)">
                                <InputLabel value="IVA %" />
                                <TextInput v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].iva_pct" type="number" min="0" step="0.0001" class="mt-1 block w-full text-xs" />
                            </div>
                            <div>
                                <InputLabel value="Moneda" />
                                <select v-model="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].moneda" class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-sm">
                                    <option v-for="moneda in ['ARS', 'USD', 'EUR', 'BRL']" :key="moneda" :value="moneda">{{ moneda }}</option>
                                </select>
                            </div>
                            <label class="mt-5 flex items-center gap-2 text-xs text-gray-700">
                                <Checkbox v-model:checked="facturarPorEntrega.detalles_por_entrega[facturaEditorGroup.entregaId].persistir_tarifa" :disabled="!facturaEditorGroup.isSingleRelacion" />
                                Actualizar tarifa
                            </label>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600">
                            <span>Flete: {{ formatMoney(facturaEditorDetalle.flete) }}</span>
                            <span>Seguro: {{ formatMoney(facturaEditorDetalle.seguro) }}</span>
                            <span>Comisión CR: {{ formatMoney(facturaEditorDetalle.comisionCr) }}</span>
                            <span>IVA: {{ formatMoney(facturaEditorDetalle.iva) }}</span>
                            <strong class="text-gray-900">Total: {{ formatMoney(facturaEditorDetalle.total) }}</strong>
                        </div>
                    </div>
                    <p v-if="!facturaEditorGroup?.isSingleRelacion" class="text-[10px] text-gray-500">La tarifa no se puede persistir porque el grupo mezcla relaciones de remitente y destinatario.</p>
                </form>
            </template>
            <template #footer>
                <SecondaryButton type="button" @click="facturaEditorOpen = false">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="facturaEditorForm.processing" @click="guardarEdicionFactura">
                    {{ facturaEditorForm.processing ? 'Guardando...' : 'Guardar factura' }}
                </PrimaryButton>
            </template>
        </DialogModal>

        <DialogModal :show="agregarModalOpen" @close="cerrarAgregar">
            <template #title>
                Agregar item al manifiesto #{{ manifiesto.id }}
            </template>
            <template #content>
                <div class="space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <InputLabel value="Remitente CUIT" />
                            <TextInput v-model="pedidoForm.remitente.cuit" type="text" class="mt-1 block w-full text-sm" placeholder="20-XXXXXXXX-X" />
                            <InputError :message="pedidoForm.errors['remitente.cuit']" />
                        </div>
                        <div>
                            <InputLabel value="Remitente razón social" />
                            <TextInput v-model="pedidoForm.remitente.razon_social" type="text" class="mt-1 block w-full text-sm" />
                            <InputError :message="pedidoForm.errors['remitente.razon_social']" />
                        </div>
                        <div>
                            <InputLabel value="Destinatario CUIT" />
                            <TextInput v-model="pedidoForm.destinatario.cuit" type="text" class="mt-1 block w-full text-sm" placeholder="20-XXXXXXXX-X" />
                            <InputError :message="pedidoForm.errors['destinatario.cuit']" />
                        </div>
                        <div>
                            <InputLabel value="Destinatario razón social" />
                            <TextInput v-model="pedidoForm.destinatario.razon_social" type="text" class="mt-1 block w-full text-sm" />
                            <InputError :message="pedidoForm.errors['destinatario.razon_social']" />
                        </div>
                        <div>
                            <InputLabel value="Paga" />
                            <select v-model="pedidoForm.paga" class="mt-1 block w-full text-sm border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="origen">Origen</option>
                                <option value="destino">Destino</option>
                            </select>
                            <InputError :message="pedidoForm.errors.paga" />
                        </div>
                        <div>
                            <InputLabel value="Remito" />
                            <TextInput v-model="pedidoForm.remito_numero" type="text" class="mt-1 block w-full text-sm" placeholder="N° remito" />
                            <InputError :message="pedidoForm.errors.remito_numero" />
                        </div>
                        <div>
                            <InputLabel value="Bultos" />
                            <TextInput v-model="pedidoForm.bultos" type="number" min="0" step="1" class="mt-1 block w-full text-sm" />
                            <InputError :message="pedidoForm.errors.bultos" />
                        </div>
                        <div>
                            <InputLabel value="Palets" />
                            <TextInput v-model="pedidoForm.palets" type="number" min="0" step="1" class="mt-1 block w-full text-sm" />
                            <InputError :message="pedidoForm.errors.palets" />
                        </div>
                        <div>
                            <InputLabel value="Valor declarado" />
                            <TextInput v-model="pedidoForm.valor_declarado" type="number" min="0" step="0.01" class="mt-1 block w-full text-sm" />
                            <InputError :message="pedidoForm.errors.valor_declarado" />
                        </div>
                        <div>
                            <InputLabel value="CR (contra-reembolso)" />
                            <TextInput v-model="pedidoForm.cr_importe" type="number" min="0" step="0.01" class="mt-1 block w-full text-sm" placeholder="0.00" />
                            <InputError :message="pedidoForm.errors.cr_importe" />
                        </div>
                    </div>
                </div>
            </template>
            <template #footer>
                <SecondaryButton class="mr-2" @click="cerrarAgregar">Cancelar</SecondaryButton>
                <PrimaryButton :disabled="pedidoForm.processing" @click="enviarPedido">Agregar</PrimaryButton>
            </template>
        </DialogModal>
    </AppLayout>
</template>
