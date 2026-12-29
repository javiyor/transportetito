<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import DialogModal from '@/Components/DialogModal.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    empresas: Array,
    empresaId: [Number, null],
    empresaActualId: [Number, null],
    proximosNumerosPorEmpresa: Object,
    zonas: Array,
    cuentas: Array,
    cuitInicial: String,
    provincias: Array,
    tipoInicial: String,
    proximoNumeroCliente: Number,
    cobradores: Array,
    condicionesIva: Array,
    cuentasContables: Array,
    compartidos: Boolean,
    search: String,
});
const page = usePage();
const flashSuccess = computed(() => page.props.tt?.flash?.success || page.props.flash?.success || null);
const flashError = computed(() => page.props.tt?.flash?.error || page.props.flash?.error || null);
const eliminandoId = ref(null);

const cuentasDeEmpresa = (empresaId) => (props.cuentasContables || []).filter((c) => String(c.empresa_id) === String(empresaId || ''));
const zonasDeEmpresa = (empresaId) => (props.zonas || []).filter((zona) => String(zona.empresa_id) === String(empresaId || ''));
const cuentaLabel = (c) => (c ? `${c.codigo} - ${c.nombre}` : '-');
const cobradoresLabel = (cuenta) => (cuenta.cobradores?.length
    ? cuenta.cobradores.map((cobrador) => cobrador.name).join(', ')
    : cuenta.cobrador_user?.name || '-');

const localidades = ref([]);
const editLocalidades = ref([]);

const cargarLocalidades = async (provinciaId, target) => {
    if (!provinciaId) { target.value = []; return; }
    const url = route('admin.terceros.localidades-por-provincia', { provincia: provinciaId });
    const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    target.value = await res.json();
};

const buscarTercero = async (cuit, formObj) => {
    if (!cuit) return;
    const url = route('admin.terceros.lookup-cuit', { cuit });
    const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const data = await res.json();
    if (data.found) {
        formObj.razon_social = data.tercero.razon_social || '';
        formObj.condicion_iva = data.tercero.condicion_iva || '';
        formObj.condicion_iva_id = data.tercero.condicion_iva_id || '';
    }
};

const buscandoArca = ref(false);
const buscarEnArca = async (cuit, formObj) => {
    if (!cuit) return;
    buscandoArca.value = true;
    try {
        const url = route('admin.terceros.lookup-arca-cuit', { cuit });
        const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await res.json();
        if (data.found) {
            formObj.razon_social = data.razon_social || '';
            const match = (props.condicionesIva || []).find((c) => c.nombre === data.condicion_iva);
            formObj.condicion_iva = data.condicion_iva || '';
            formObj.condicion_iva_id = match?.id || '';
        } else {
            alert(data.error || 'No encontrado en ARCA.');
        }
    } catch (e) {
        alert('Error al buscar en ARCA.');
    } finally {
        buscandoArca.value = false;
    }
};

const mostrarCompartidos = ref(props.compartidos);
const empresaFiltroId = ref(props.empresaId || '');
const searchQuery = ref(props.search || '');
const cuentasSeleccionadas = ref([]);
const asignacionMasivaForm = useForm({ cobrador_user_ids: [], cuenta_ids: [] });
let searchTimeout = null;

const filtrar = () => {
    cuentasSeleccionadas.value = [];
    router.get(route('admin.terceros.index'), { empresa_id: empresaFiltroId.value || null, search: searchQuery.value || null, compartidos: mostrarCompartidos.value ? '1' : null }, { preserveState: true, preserveScroll: true, replace: true });
};

const clientesVisiblesIds = computed(() => (props.cuentas || []).filter((cuenta) => cuenta.es_cliente).map((cuenta) => Number(cuenta.id)));
const todasCuentasSeleccionadas = computed(() => clientesVisiblesIds.value.length > 0 && clientesVisiblesIds.value.every((id) => cuentasSeleccionadas.value.includes(id)));

const toggleCuentaSeleccionada = (id) => {
    const cuentaId = Number(id);
    cuentasSeleccionadas.value = cuentasSeleccionadas.value.includes(cuentaId)
        ? cuentasSeleccionadas.value.filter((seleccionado) => seleccionado !== cuentaId)
        : [...cuentasSeleccionadas.value, cuentaId];
};

const toggleTodasCuentas = () => {
    cuentasSeleccionadas.value = todasCuentasSeleccionadas.value ? [] : [...clientesVisiblesIds.value];
};

const asignarCobradorMasivo = () => {
    if (!cuentasSeleccionadas.value.length || asignacionMasivaForm.processing) return;
    asignacionMasivaForm.cuenta_ids = [...cuentasSeleccionadas.value];
    asignacionMasivaForm.post(route('admin.terceros.asignar-cobrador'), {
        preserveScroll: true,
        onSuccess: () => {
            cuentasSeleccionadas.value = [];
            asignacionMasivaForm.cuenta_ids = [];
        },
    });
};

const onSearchInput = () => {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(filtrar, 300);
};

const toggleCompartidos = () => {
    mostrarCompartidos.value = !mostrarCompartidos.value;
    filtrar();
};

const empresaInicialId = props.empresaActualId || props.empresas?.[0]?.id || null;
const form = useForm({
    empresa_id: empresaInicialId,
    zona_id: '',
    numero_cliente: Number(props.proximosNumerosPorEmpresa?.[empresaInicialId] ?? props.proximoNumeroCliente ?? 1),
    cuit: props.cuitInicial || '',
    razon_social: '',
    condicion_iva: '',
    condicion_iva_id: '',
    nombre_cuenta: '',
    direccion_fiscal: '',
    localidad_fiscal: '',
    provincia_fiscal: '',
    codigo_postal_fiscal: '',
    direccion_entrega: '',
    localidad: '',
    barrio: '',
    provincia_id: '',
    localidad_id: '',
    telefono: '',
    email: '',
    emails_facturas: '',
    emails_recibos: '',
    emails_hojas_ruta: '',
    emails_pre_recibos: '',
    enviar_comprobantes_por_email: false,
    cobrador_user_id: '',
    cobrador_user_ids: [],
    es_cliente: props.tipoInicial === 'cliente' || !props.tipoInicial,
    es_proveedor: props.tipoInicial === 'proveedor',
    cuenta_contable_proveedor_id: '',
});

watch(() => form.provincia_id, (val) => {
    form.localidad_id = '';
    cargarLocalidades(val, localidades);
});

watch(() => form.razon_social, (razonSocial, anterior) => {
    if (razonSocial && (!form.nombre_cuenta || form.nombre_cuenta === anterior)) {
        form.nombre_cuenta = razonSocial;
    }
});

watch(() => form.empresa_id, (empresaId) => {
    if (empresaId) {
        form.numero_cliente = Number(props.proximosNumerosPorEmpresa?.[empresaId] ?? 1);
    }
});

watch(() => form.es_proveedor, (val) => {
    if (!val) form.cuenta_contable_proveedor_id = '';
});

watch(() => editForm.es_proveedor, (val) => {
    if (!val) editForm.cuenta_contable_proveedor_id = '';
});

const submit = () => {
    form.post(route('admin.terceros.store'), {
        preserveScroll: true,
        onSuccess: (responsePage) => {
            form.reset('numero_cliente', 'cuit', 'razon_social', 'condicion_iva', 'condicion_iva_id', 'nombre_cuenta', 'direccion_fiscal', 'localidad_fiscal', 'provincia_fiscal', 'codigo_postal_fiscal', 'direccion_entrega', 'zona_id', 'localidad', 'barrio', 'telefono', 'email', 'emails_facturas', 'emails_recibos', 'emails_hojas_ruta', 'emails_pre_recibos', 'provincia_id', 'localidad_id', 'cobrador_user_id', 'cobrador_user_ids', 'cuenta_contable_proveedor_id');
            form.numero_cliente = Number(responsePage.props.proximosNumerosPorEmpresa?.[form.empresa_id]
                ?? responsePage.props.proximoNumeroCliente
                ?? props.proximoNumeroCliente
                ?? 1);
        },
    });
};

const editing = ref(false);
const editId = ref(null);
const editForm = useForm({
    empresa_id: '',
    zona_id: '',
    cuit: '',
    razon_social: '',
    condicion_iva: '',
    condicion_iva_id: '',
    nombre_cuenta: '',
    direccion_fiscal: '',
    localidad_fiscal: '',
    provincia_fiscal: '',
    codigo_postal_fiscal: '',
    direccion_entrega: '',
    localidad: '',
    barrio: '',
    provincia_id: '',
    localidad_id: '',
    telefono: '',
    email: '',
    emails_facturas: '',
    emails_recibos: '',
    emails_hojas_ruta: '',
    emails_pre_recibos: '',
    enviar_comprobantes_por_email: false,
    cobrador_user_id: '',
    cobrador_user_ids: [],
    es_cliente: false,
    es_proveedor: false,
    cuenta_contable_proveedor_id: '',
});

watch(() => editForm.cobrador_user_ids, (cobradorIds) => {
    editForm.cobrador_user_id = cobradorIds?.[0] || '';
}, { deep: true });

const openEdit = (c) => {
    editId.value = c.id;
    editForm.empresa_id = c.empresa_id || '';
    editForm.zona_id = c.zona_id || '';
    editForm.cuit = c.tercero?.cuit || '';
    editForm.razon_social = c.tercero?.razon_social || '';
    editForm.condicion_iva = c.tercero?.condicion_iva || '';
    editForm.condicion_iva_id = c.tercero?.condicion_iva_id || '';
    editForm.nombre_cuenta = c.nombre_cuenta || c.tercero?.razon_social || '';
    editForm.direccion_fiscal = c.tercero?.domicilio_fiscal?.calle || c.tercero?.domicilio_fiscal?.direccion || c.direccion || '';
    editForm.localidad_fiscal = c.tercero?.domicilio_fiscal?.ciudad || c.localidadRel?.nombre || c.localidad || '';
    editForm.provincia_fiscal = c.tercero?.domicilio_fiscal?.provincia || provinciaNombre(c.provincia_id) || '';
    editForm.codigo_postal_fiscal = c.tercero?.domicilio_fiscal?.codigo_postal || c.cp || '';
    editForm.direccion_entrega = c.direccion_entrega || c.direccion || '';
    editForm.localidad = c.localidad || '';
    editForm.barrio = c.barrio || '';
    editForm.provincia_id = c.provincia_id || '';
    editForm.localidad_id = c.localidad_id || '';
    editForm.telefono = c.telefono || '';
    editForm.email = c.email || '';
    editForm.emails_facturas = c.emails_facturas || '';
    editForm.emails_recibos = c.emails_recibos || '';
    editForm.emails_hojas_ruta = c.emails_hojas_ruta || '';
    editForm.emails_pre_recibos = c.emails_pre_recibos || '';
    editForm.enviar_comprobantes_por_email = !!c.enviar_comprobantes_por_email;
    editForm.cobrador_user_ids = (c.cobradores || []).map((cobrador) => Number(cobrador.id));
    if (!editForm.cobrador_user_ids.length && c.cobrador_user_id) {
        editForm.cobrador_user_ids = [Number(c.cobrador_user_id)];
    }
    editForm.cobrador_user_id = editForm.cobrador_user_ids[0] || '';
    editForm.es_cliente = !!c.es_cliente;
    editForm.es_proveedor = !!c.es_proveedor;
    editForm.cuenta_contable_proveedor_id = c.cuenta_contable_proveedor_id || '';
    editForm.clearErrors();
    editing.value = true;
    if (c.provincia_id) {
        cargarLocalidades(c.provincia_id, editLocalidades);
    }
};

watch(() => editForm.provincia_id, (val) => {
    editForm.localidad_id = '';
    cargarLocalidades(val, editLocalidades);
});

watch(() => editForm.razon_social, (razonSocial, anterior) => {
    if (razonSocial && (!editForm.nombre_cuenta || editForm.nombre_cuenta === anterior)) {
        editForm.nombre_cuenta = razonSocial;
    }
});

watch(() => editForm.empresa_id, (val) => {
    if (editForm.zona_id && !zonasDeEmpresa(val).some((zona) => String(zona.id) === String(editForm.zona_id))) {
        editForm.zona_id = '';
    }
});

const submitEdit = () => {
    editForm.put(route('admin.terceros.update', editId.value), { preserveScroll: true, onSuccess: () => (editing.value = false) });
};

const eliminarCuenta = (cuenta) => {
    if (eliminandoId.value) return;
    if (!window.confirm(`¿Eliminar la cuenta de "${cuenta.tercero?.razon_social || cuenta.nombre_cuenta || ''}"? Solo se eliminará si no tiene movimientos ni registros asociados.`)) return;

    eliminandoId.value = cuenta.id;
    router.delete(route('admin.terceros.destroy', cuenta.id), {
        preserveScroll: true,
        onFinish: () => { eliminandoId.value = null; },
    });
};

const provinciaNombre = (id) => {
    const p = props.provincias.find((x) => x.id === id);
    return p ? p.nombre : '';
};

const localidadNombre = (c) => {
    if (c.localidadRel) return c.localidadRel.nombre;
    if (c.localidad) return c.localidad;
    return '-';
};
</script>

<template>
    <AppLayout title="Admin / Terceros">
        <Head title="Admin / Terceros" />

        <template #header>
            <h2 class="font-semibold text-lg text-gray-800 leading-tight">Admin / Terceros</h2>
        </template>

        <div class="max-w-7xl mx-auto py-3 sm:px-4 lg:px-6 space-y-4">
            <div v-if="flashSuccess" class="rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ flashSuccess }}</div>
            <div v-if="flashError" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ flashError }}</div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-sm font-semibold text-gray-900">Nueva cuenta</h3>

                <form class="mt-3 grid grid-cols-1 sm:grid-cols-6 gap-3" @submit.prevent="submit">
                    <div>
                        <InputLabel value="Numero de cliente" />
                        <TextInput :value="form.numero_cliente" type="number" class="mt-1 block w-full bg-gray-100" readonly />
                        <InputError class="mt-1" :message="form.errors.numero_cliente" />
                    </div>

                    <div class="sm:col-span-2">
                        <InputLabel value="CUIT" />
                        <div class="flex gap-1">
                            <TextInput v-model="form.cuit" type="text" class="mt-1 block w-full" @blur="buscarTercero(form.cuit, form)" />
                            <SecondaryButton type="button" class="mt-1 shrink-0 text-xs" @click="buscarTercero(form.cuit, form)">Buscar</SecondaryButton>
                            <SecondaryButton type="button" class="mt-1 shrink-0 text-xs" :disabled="buscandoArca" @click="buscarEnArca(form.cuit, form)">{{ buscandoArca ? '...' : 'ARCA' }}</SecondaryButton>
                        </div>
                        <InputError class="mt-1" :message="form.errors.cuit" />
                    </div>

                    <div class="sm:col-span-2">
                        <InputLabel value="Razon social" />
                        <TextInput v-model="form.razon_social" type="text" class="mt-1 block w-full" required />
                        <InputError class="mt-1" :message="form.errors.razon_social" />
                    </div>

                    <div>
                        <InputLabel value="Condicion IVA" />
                        <select v-model="form.condicion_iva_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">(seleccionar)</option>
                            <option v-for="c in condicionesIva" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.condicion_iva_id" />
                    </div>

                    <div class="sm:col-span-3">
                        <InputLabel value="Nombre cuenta" />
                        <TextInput v-model="form.nombre_cuenta" type="text" class="mt-1 block w-full" required />
                        <InputError class="mt-1" :message="form.errors.nombre_cuenta" />
                    </div>

                    <div class="sm:col-span-3">
                        <InputLabel value="Dirección fiscal" />
                        <TextInput v-model="form.direccion_fiscal" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.direccion_fiscal" />
                    </div>
                    <div class="sm:col-span-2">
                        <InputLabel value="Localidad fiscal" />
                        <TextInput v-model="form.localidad_fiscal" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.localidad_fiscal" />
                    </div>
                    <div class="sm:col-span-2">
                        <InputLabel value="Provincia fiscal" />
                        <TextInput v-model="form.provincia_fiscal" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.provincia_fiscal" />
                    </div>
                    <div>
                        <InputLabel value="CP fiscal" />
                        <TextInput v-model="form.codigo_postal_fiscal" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.codigo_postal_fiscal" />
                    </div>
                    <div class="sm:col-span-6">
                        <InputLabel value="Dirección de entrega para reparto" />
                        <TextInput v-model="form.direccion_entrega" type="text" class="mt-1 block w-full" placeholder="Dirección completa: calle, número, localidad y referencias" />
                        <InputError class="mt-1" :message="form.errors.direccion_entrega" />
                    </div>

                    <div>
                        <InputLabel value="Provincia entrega" />
                        <select v-model="form.provincia_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">(seleccionar)</option>
                            <option v-for="p in provincias" :key="p.id" :value="p.id">{{ p.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.provincia_id" />
                    </div>

                    <div>
                        <InputLabel value="Ciudad entrega" />
                        <select v-model="form.localidad_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">(seleccionar)</option>
                            <option v-for="l in localidades" :key="l.id" :value="l.id">{{ l.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.localidad_id" />
                    </div>

                    <div>
                        <InputLabel value="Zona predeterminada" />
                        <select v-model="form.zona_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">(sin asignar)</option>
                            <option v-for="z in zonasDeEmpresa(form.empresa_id)" :key="z.id" :value="z.id">{{ z.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.zona_id" />
                    </div>

                    <div>
                        <InputLabel value="Teléfono" />
                        <TextInput v-model="form.telefono" type="tel" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.telefono" />
                    </div>

                    <div>
                        <InputLabel value="Email general (opcional)" />
                        <TextInput v-model="form.email" type="email" class="mt-1 block w-full" />
                        <InputError class="mt-1" :message="form.errors.email" />
                    </div>

                    <div class="sm:col-span-6 grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-md border border-gray-200 p-3">
                        <div class="sm:col-span-2 text-sm font-medium text-gray-800">Emails por tipo de comprobante</div>
                        <div>
                            <InputLabel value="Facturas" />
                            <TextInput v-model="form.emails_facturas" type="text" class="mt-1 block w-full" placeholder="factura@cliente.com" />
                            <InputError class="mt-1" :message="form.errors.emails_facturas" />
                        </div>
                        <div>
                            <InputLabel value="Recibos / estado de cuenta" />
                            <TextInput v-model="form.emails_recibos" type="text" class="mt-1 block w-full" placeholder="finanzas@cliente.com" />
                            <InputError class="mt-1" :message="form.errors.emails_recibos" />
                        </div>
                        <div>
                            <InputLabel value="Aviso de envío" />
                            <TextInput v-model="form.emails_hojas_ruta" type="text" class="mt-1 block w-full" placeholder="envios@cliente.com" />
                            <InputError class="mt-1" :message="form.errors.emails_hojas_ruta" />
                        </div>
                        <div>
                            <InputLabel value="Pre-recibos" />
                            <TextInput v-model="form.emails_pre_recibos" type="text" class="mt-1 block w-full" placeholder="pre-recibos@cliente.com" />
                            <InputError class="mt-1" :message="form.errors.emails_pre_recibos" />
                        </div>
                        <p class="sm:col-span-2 text-xs text-gray-500">Cada dirección se usa solo para su tipo de envío. Podés indicar varios emails por tipo, separados por coma o punto y coma. Si un campo queda vacío, se usa el email general.</p>
                    </div>

                    <div v-if="cobradores?.length" class="sm:col-span-2">
                        <InputLabel value="Cobradores asignados (podés elegir varios)" />
                        <select v-model="form.cobrador_user_ids" multiple size="3" class="mt-1 block w-full rounded-md border-gray-300 text-sm" aria-label="Seleccionar uno o más cobradores">
                            <option v-for="c in cobradores" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                        <p class="mt-0.5 text-[10px] text-gray-500">Ctrl (Windows) o ⌘ (Mac) + clic para elegir varios.</p>
                        <InputError class="mt-1" :message="form.errors.cobrador_user_ids" />
                    </div>

                    <div v-if="form.es_proveedor" class="sm:col-span-3">
                        <InputLabel value="Cuenta contable por defecto (compras)" />
                        <select v-model="form.cuenta_contable_proveedor_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">(predeterminada de la empresa)</option>
                            <option v-for="c in cuentasDeEmpresa(form.empresa_id)" :key="c.id" :value="c.id">{{ c.codigo }} - {{ c.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.cuenta_contable_proveedor_id" />
                    </div>

                    <div class="sm:col-span-6 flex items-center gap-4 pt-2">
                        <label class="flex items-center gap-1 text-xs text-gray-700">
                            <Checkbox v-model:checked="form.es_cliente" />
                            Cliente
                        </label>
                        <label class="flex items-center gap-1 text-xs text-gray-700">
                            <Checkbox v-model:checked="form.es_proveedor" />
                            Proveedor
                        </label>
                        <label class="flex items-center gap-1 text-xs text-gray-700">
                            <Checkbox v-model:checked="form.enviar_comprobantes_por_email" />
                            Enviar email
                        </label>
                        <PrimaryButton class="ms-auto" :disabled="form.processing">Crear</PrimaryButton>
                    </div>
                </form>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-4 border-b border-gray-200">
                    <div class="flex items-center justify-between gap-4">
                        <div class="flex items-center gap-2">
                            <h3 class="text-sm font-semibold text-gray-900 shrink-0">Cuentas <span v-if="searchQuery" class="font-normal text-gray-500">(búsqueda en todas las empresas)</span></h3>
                            <select v-model="empresaFiltroId" class="border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-xs py-1" @change="filtrar">
                                <option value="">Todas</option>
                                <option v-for="e in empresas" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                            </select>
                            <input v-model="searchQuery" type="text" class="block w-48 border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-xs py-1" placeholder="Buscar por nombre..." @input="onSearchInput" />
                        </div>
                        <label class="flex items-center gap-2 text-xs text-gray-700 shrink-0">
                            <Checkbox :checked="mostrarCompartidos" @click="toggleCompartidos" />
                            Comparten clientes
                        </label>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3 border-b border-gray-200 bg-indigo-50 px-3 py-2">
                    <label class="inline-flex items-center gap-2 text-xs font-medium text-gray-700">
                        <Checkbox :checked="todasCuentasSeleccionadas" @click="toggleTodasCuentas" />
                        Seleccionar clientes visibles
                    </label>
                    <span class="text-xs text-gray-600">{{ cuentasSeleccionadas.length }} seleccionado(s)</span>
                    <span class="text-[10px] text-gray-600">Asignar a uno o más cobradores:</span>
                    <select v-model="asignacionMasivaForm.cobrador_user_ids" multiple size="3" class="min-w-44 rounded-md border-gray-300 py-1 text-xs" aria-label="Seleccionar uno o más cobradores" title="Ctrl o ⌘ + clic para elegir varios">
                        <option v-for="cobrador in cobradores || []" :key="cobrador.id" :value="cobrador.id">{{ cobrador.name }}</option>
                    </select>
                    <PrimaryButton class="!px-3 !py-1.5 !text-xs" :disabled="!cuentasSeleccionadas.length || !asignacionMasivaForm.cobrador_user_ids.length || asignacionMasivaForm.processing" @click="asignarCobradorMasivo">
                        {{ asignacionMasivaForm.processing ? 'Asignando...' : 'Asignar seleccionados' }}
                    </PrimaryButton>
                    <InputError :message="asignacionMasivaForm.errors.cuenta_ids || asignacionMasivaForm.errors.cobrador_user_ids" />
                </div>

                <div class="space-y-2 p-3 sm:hidden">
                    <div v-for="c in cuentas" :key="c.id" class="rounded-lg border border-gray-200 bg-white p-3">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex min-w-0 items-start gap-2">
                                <input v-if="c.es_cliente" type="checkbox" :checked="cuentasSeleccionadas.includes(Number(c.id))" class="mt-0.5 rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" @change="toggleCuentaSeleccionada(c.id)" />
                                <div>
                                <div class="text-xs font-semibold text-gray-900">{{ c.tercero?.razon_social || '-' }}</div>
                                <div class="text-xs text-gray-500">{{ c.empresa?.razon_social || '-' }} · Nro {{ c.numero_cliente }}</div>
                                <div v-if="mostrarCompartidos && c.shared_empresas?.length" class="mt-1 flex flex-wrap gap-1">
                                    <span v-for="(name, i) in c.shared_empresas" :key="i" class="inline-flex items-center rounded-full bg-purple-100 px-1.5 py-0.5 text-xs font-medium text-purple-800">{{ name }}</span>
                                </div>
                                </div>
                            </div>
                            <div class="flex shrink-0 gap-1">
                                <SecondaryButton class="text-xs" @click.prevent="openEdit(c)">Editar</SecondaryButton>
                                <button type="button" class="rounded border border-red-200 px-2 py-1 text-xs text-red-700 hover:bg-red-50 disabled:opacity-50" :disabled="eliminandoId === c.id" @click="eliminarCuenta(c)">{{ eliminandoId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                            </div>
                        </div>
                        <div class="mt-2 grid grid-cols-1 gap-2 text-xs">
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">CUIT / IVA: </span>
                                <span class="font-medium text-gray-900">{{ c.tercero?.cuit || '-' }} · {{ c.tercero?.condicion_iva || '-' }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Cuenta: </span>
                                <span class="font-medium text-gray-900">{{ c.nombre_cuenta || '-' }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Dirección fiscal: </span>
                                <span class="font-medium text-gray-900">{{ c.tercero?.domicilio_fiscal?.calle || c.direccion || '-' }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Entrega reparto: </span>
                                <span class="font-medium text-gray-900">{{ c.direccion_entrega || c.direccion || '-' }}</span>
                            </div>
                            <div v-if="c.es_proveedor">
                                <span class="text-xs uppercase tracking-wider text-gray-500">Cta contable: </span>
                                <span class="font-medium text-gray-900">{{ cuentaLabel(c.cuenta_contable_proveedor) }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Prov/Ciudad: </span>
                                <span class="font-medium text-gray-900">{{ provinciaNombre(c.provincia_id) || '-' }} / {{ localidadNombre(c) }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Barrio: </span>
                                <span class="font-medium text-gray-900">{{ c.barrio || '-' }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Email: </span>
                                <span class="font-medium text-gray-900">{{ c.email || '-' }}</span>
                            </div>
                            <div>
                                <span class="text-xs uppercase tracking-wider text-gray-500">Teléfono: </span>
                                <span class="font-medium text-gray-900">{{ c.telefono || '-' }}</span>
                            </div>
                            <div v-if="c.cobradores?.length || c.cobrador_user">
                                <span class="text-xs uppercase tracking-wider text-gray-500">Cobrador: </span>
                                <span class="font-medium text-gray-900">{{ cobradoresLabel(c) }}</span>
                            </div>
                            <div class="flex flex-wrap gap-1 text-xs">
                                <span v-if="c.es_cliente" class="inline-flex items-center rounded-full bg-green-100 px-1.5 py-0.5 font-medium text-green-800">Cliente</span>
                                <span v-if="c.es_proveedor" class="inline-flex items-center rounded-full bg-blue-100 px-1.5 py-0.5 font-medium text-blue-800">Prov</span>
                                <span v-if="c.enviar_comprobantes_por_email" class="inline-flex items-center rounded-full bg-amber-100 px-1.5 py-0.5 font-medium text-amber-800">Mail</span>
                                <span v-if="!c.es_cliente && !c.es_proveedor && !c.enviar_comprobantes_por_email" class="inline-flex items-center rounded-full bg-gray-100 px-1.5 py-0.5 font-medium text-gray-800">-</span>
                            </div>
                        </div>
                    </div>
                    <div v-if="!cuentas.length" class="rounded-lg border border-gray-200 bg-white px-4 py-8 text-center text-xs text-gray-500">Sin cuentas.</div>
                </div>

                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-[1400px] w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="w-8 px-2 py-2 text-center text-xs font-medium text-gray-500 uppercase tracking-wider">
                                    <input type="checkbox" :checked="todasCuentasSeleccionadas" @change="toggleTodasCuentas" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" aria-label="Seleccionar todos los clientes visibles" />
                                </th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Empresa</th>
                                <th v-if="mostrarCompartidos" class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Compartida con</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Nro</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">CUIT</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Razon social</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">IVA</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Cuenta</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Dirección fiscal</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Entrega reparto</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Cta contable</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Prov</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ciudad</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Barrio</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Emails</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Teléfono</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Cobrador</th>
                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Flags</th>
                                <th class="sticky right-0 bg-gray-50 px-3 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Accion</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="c in cuentas" :key="c.id">
                                <td class="px-2 py-2 text-center">
                                    <input v-if="c.es_cliente" type="checkbox" :checked="cuentasSeleccionadas.includes(Number(c.id))" @change="toggleCuentaSeleccionada(c.id)" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" :aria-label="`Seleccionar ${c.tercero?.razon_social || 'cliente'}`" />
                                </td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.empresa?.razon_social || '-' }}</td>
                                <td v-if="mostrarCompartidos" class="px-3 py-2 text-xs text-gray-700">
                                    <template v-if="c.shared_empresas?.length">
                                        <span v-for="(name, i) in c.shared_empresas" :key="i" class="inline-flex items-center rounded-full bg-purple-100 px-1.5 py-0.5 text-xs font-medium text-purple-800 me-1">{{ name }}</span>
                                    </template>
                                    <span v-else class="text-gray-400">-</span>
                                </td>
                                <td class="px-3 py-2 text-xs text-gray-900 font-mono">{{ c.numero_cliente }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700 font-mono">{{ c.tercero?.cuit || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-900">{{ c.tercero?.razon_social || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.tercero?.condicion_iva || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.nombre_cuenta || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.tercero?.domicilio_fiscal?.calle || c.direccion || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.direccion_entrega || c.direccion || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.es_proveedor ? cuentaLabel(c.cuenta_contable_proveedor) : '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ provinciaNombre(c.provincia_id) || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ localidadNombre(c) }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.barrio || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">
                                    <div v-if="c.emails_facturas"><strong>Facturas:</strong> {{ c.emails_facturas }}</div>
                                    <div v-if="c.emails_recibos"><strong>Recibos:</strong> {{ c.emails_recibos }}</div>
                                    <div v-if="c.emails_hojas_ruta"><strong>Aviso de envío:</strong> {{ c.emails_hojas_ruta }}</div>
                                    <div v-if="c.emails_pre_recibos"><strong>Pre-recibos:</strong> {{ c.emails_pre_recibos }}</div>
                                    <span v-if="!c.emails_facturas && !c.emails_recibos && !c.emails_hojas_ruta && !c.emails_pre_recibos">{{ c.email || '-' }}</span>
                                </td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ c.telefono || '-' }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">{{ cobradoresLabel(c) }}</td>
                                <td class="px-3 py-2 text-xs text-gray-700">
                                    <span v-if="c.es_cliente" class="inline-flex items-center rounded-full bg-green-100 px-1.5 py-0.5 text-xs font-medium text-green-800">Cliente</span>
                                    <span v-if="c.es_proveedor" class="ms-1 inline-flex items-center rounded-full bg-blue-100 px-1.5 py-0.5 text-xs font-medium text-blue-800">Prov</span>
                                    <span v-if="c.enviar_comprobantes_por_email" class="ms-1 inline-flex items-center rounded-full bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">Mail</span>
                                    <span v-if="!c.es_cliente && !c.es_proveedor && !c.enviar_comprobantes_por_email" class="inline-flex items-center rounded-full bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-800">-</span>
                                </td>
                                <td class="sticky right-0 bg-white px-3 py-2 text-right text-xs">
                                    <div class="flex justify-end gap-1">
                                        <SecondaryButton class="text-xs" @click.prevent="openEdit(c)">Editar</SecondaryButton>
                                        <button type="button" class="rounded border border-red-200 px-2 py-1 text-xs text-red-700 hover:bg-red-50 disabled:opacity-50" :disabled="eliminandoId === c.id" @click="eliminarCuenta(c)">{{ eliminandoId === c.id ? 'Eliminando...' : 'Eliminar' }}</button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!cuentas.length">
                                <td :colspan="mostrarCompartidos ? 19 : 18" class="px-3 py-3 text-center text-xs text-gray-500">Sin cuentas.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <DialogModal :show="editing" @close="editing = false">
                <template #title>Editar cuenta</template>
                <template #content>
                    <form class="grid grid-cols-1 sm:grid-cols-2 gap-3" @submit.prevent="submitEdit">
                        <div class="sm:col-span-2">
                            <InputLabel value="CUIT" />
                            <div class="flex gap-1">
                                <TextInput v-model="editForm.cuit" type="text" class="mt-1 block w-full" @blur="buscarTercero(editForm.cuit, editForm)" />
                                <SecondaryButton type="button" class="mt-1 shrink-0 text-xs" @click="buscarTercero(editForm.cuit, editForm)">Buscar</SecondaryButton>
                                <SecondaryButton type="button" class="mt-1 shrink-0 text-xs" :disabled="buscandoArca" @click="buscarEnArca(editForm.cuit, editForm)">{{ buscandoArca ? '...' : 'ARCA' }}</SecondaryButton>
                            </div>
                            <InputError class="mt-1" :message="editForm.errors.cuit" />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Empresa" />
                            <select v-model="editForm.empresa_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm" required>
                                <option v-for="e in empresas" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                            </select>
                            <InputError class="mt-1" :message="editForm.errors.empresa_id" />
                        </div>
                        <div>
                            <InputLabel value="Razon social" />
                            <TextInput v-model="editForm.razon_social" type="text" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="editForm.errors.razon_social" />
                        </div>
                        <div>
                            <InputLabel value="Condicion IVA" />
                            <select v-model="editForm.condicion_iva_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">(seleccionar)</option>
                                <option v-for="c in condicionesIva" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                            </select>
                            <InputError class="mt-1" :message="editForm.errors.condicion_iva_id" />
                        </div>
                        <div>
                            <InputLabel value="Nombre cuenta" />
                            <TextInput v-model="editForm.nombre_cuenta" type="text" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="editForm.errors.nombre_cuenta" />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Dirección fiscal" />
                            <TextInput v-model="editForm.direccion_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.direccion_fiscal" />
                        </div>
                        <div>
                            <InputLabel value="Localidad fiscal" />
                            <TextInput v-model="editForm.localidad_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.localidad_fiscal" />
                        </div>
                        <div>
                            <InputLabel value="Provincia fiscal" />
                            <TextInput v-model="editForm.provincia_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.provincia_fiscal" />
                        </div>
                        <div>
                            <InputLabel value="CP fiscal" />
                            <TextInput v-model="editForm.codigo_postal_fiscal" type="text" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.codigo_postal_fiscal" />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Dirección de entrega para reparto" />
                            <TextInput v-model="editForm.direccion_entrega" type="text" class="mt-1 block w-full" placeholder="Dirección completa: calle, número, localidad y referencias" />
                            <InputError class="mt-1" :message="editForm.errors.direccion_entrega" />
                        </div>
                        <div>
                            <InputLabel value="Provincia entrega" />
                            <select v-model="editForm.provincia_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">(seleccionar)</option>
                                <option v-for="p in provincias" :key="p.id" :value="p.id">{{ p.nombre }}</option>
                            </select>
                            <InputError class="mt-1" :message="editForm.errors.provincia_id" />
                        </div>
                        <div>
                            <InputLabel value="Ciudad entrega" />
                            <select v-model="editForm.localidad_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">(seleccionar)</option>
                                <option v-for="l in editLocalidades" :key="l.id" :value="l.id">{{ l.nombre }}</option>
                            </select>
                            <InputError class="mt-1" :message="editForm.errors.localidad_id" />
                        </div>
                        <div>
                            <InputLabel value="Zona predeterminada" />
                            <select v-model="editForm.zona_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">(sin asignar)</option>
                                <option v-for="z in zonasDeEmpresa(editForm.empresa_id)" :key="z.id" :value="z.id">{{ z.nombre }}</option>
                            </select>
                            <InputError class="mt-1" :message="editForm.errors.zona_id" />
                        </div>
                        <div>
                            <InputLabel value="Teléfono" />
                            <TextInput v-model="editForm.telefono" type="tel" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.telefono" />
                        </div>
                        <div>
                            <InputLabel value="Barrio" />
                            <TextInput v-model="editForm.barrio" type="text" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.barrio" />
                        </div>
                        <div>
                            <InputLabel value="Email general (opcional)" />
                            <TextInput v-model="editForm.email" type="email" class="mt-1 block w-full" />
                            <InputError class="mt-1" :message="editForm.errors.email" />
                        </div>
                        <div class="sm:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-md border border-gray-200 p-3">
                            <div class="sm:col-span-2 text-sm font-medium text-gray-800">Emails por tipo de comprobante</div>
                            <div>
                                <InputLabel value="Facturas" />
                                <TextInput v-model="editForm.emails_facturas" type="text" class="mt-1 block w-full" placeholder="factura@cliente.com" />
                                <InputError class="mt-1" :message="editForm.errors.emails_facturas" />
                            </div>
                            <div>
                                <InputLabel value="Recibos / estado de cuenta" />
                                <TextInput v-model="editForm.emails_recibos" type="text" class="mt-1 block w-full" placeholder="finanzas@cliente.com" />
                                <InputError class="mt-1" :message="editForm.errors.emails_recibos" />
                            </div>
                            <div>
                                <InputLabel value="Aviso de envío" />
                                <TextInput v-model="editForm.emails_hojas_ruta" type="text" class="mt-1 block w-full" placeholder="envios@cliente.com" />
                                <InputError class="mt-1" :message="editForm.errors.emails_hojas_ruta" />
                            </div>
                            <div>
                                <InputLabel value="Pre-recibos" />
                                <TextInput v-model="editForm.emails_pre_recibos" type="text" class="mt-1 block w-full" placeholder="pre-recibos@cliente.com" />
                                <InputError class="mt-1" :message="editForm.errors.emails_pre_recibos" />
                            </div>
                            <p class="sm:col-span-2 text-xs text-gray-500">Cada dirección se usa solo para su tipo de envío. Podés indicar varios emails por tipo, separados por coma o punto y coma. Si un campo queda vacío, se usa el email general.</p>
                        </div>
                        <div v-if="cobradores?.length" class="sm:col-span-2">
                            <InputLabel value="Cobradores asignados (podés elegir varios)" />
                            <select v-model="editForm.cobrador_user_ids" multiple size="3" class="mt-1 block w-full rounded-md border-gray-300 text-sm" aria-label="Seleccionar uno o más cobradores">
                                <option v-for="c in cobradores" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                            <p class="mt-0.5 text-[10px] text-gray-500">Ctrl (Windows) o ⌘ (Mac) + clic para elegir varios.</p>
                            <InputError class="mt-1" :message="editForm.errors.cobrador_user_ids" />
                        </div>
                        <div v-if="editForm.es_proveedor" class="sm:col-span-2">
                            <InputLabel value="Cuenta contable por defecto (compras)" />
                            <select v-model="editForm.cuenta_contable_proveedor_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                <option value="">(predeterminada de la empresa)</option>
                                <option v-for="c in cuentasDeEmpresa(editForm.empresa_id)" :key="c.id" :value="c.id">{{ c.codigo }} - {{ c.nombre }}</option>
                            </select>
                            <InputError class="mt-1" :message="editForm.errors.cuenta_contable_proveedor_id" />
                        </div>
                        <div class="sm:col-span-2 flex flex-wrap items-center gap-4 pt-2">
                            <label class="flex items-center gap-1 text-xs text-gray-700">
                                <Checkbox v-model:checked="editForm.es_cliente" />
                                Cliente
                            </label>
                            <label class="flex items-center gap-1 text-xs text-gray-700">
                                <Checkbox v-model:checked="editForm.es_proveedor" />
                                Proveedor
                            </label>
                            <label class="flex items-center gap-1 text-xs text-gray-700">
                                <Checkbox v-model:checked="editForm.enviar_comprobantes_por_email" />
                                Enviar email
                            </label>
                        </div>
                    </form>
                </template>
                <template #footer>
                    <SecondaryButton @click="editing = false">Cancelar</SecondaryButton>
                    <PrimaryButton class="ms-3" :disabled="editForm.processing" @click="submitEdit">Guardar</PrimaryButton>
                </template>
            </DialogModal>
        </div>
    </AppLayout>
</template>
