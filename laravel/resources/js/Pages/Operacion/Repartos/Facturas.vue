<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Checkbox from '@/Components/Checkbox.vue';
import DialogModal from '@/Components/DialogModal.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';

const props = defineProps({
    zonas: Array,
    localidades: Array,
    empresas: Array,
    filters: Object,
    facturas: Array,
    zonasHoja: Array,
    vehiculos: Array,
    choferes: Array,
});

const filterForm = useForm({
    zona: props.filters?.zona || '',
    localidad: props.filters?.localidad || '',
    fecha: props.filters?.fecha || '',
    tipo: props.filters?.tipo || 'todos',
    empresa_id: props.filters?.empresa_id || '',
    comprobante_ids: [],
});

const entregaSearch = ref('');
const entregaSearchInput = ref(null);
const listaFacturasRef = ref(null);

const filteredFacturas = computed(() => {
    const q = entregaSearch.value.trim().toLocaleLowerCase();
    if (q.length < 3) return props.facturas;
    return props.facturas.filter(f => {
        const rs = (f.entrega_cuenta?.tercero?.razon_social || '').toLowerCase();
        const cuit = (f.entrega_cuenta?.tercero?.cuit || '').toLowerCase();
        const id = String(f.id);
        return rs.includes(q) || cuit.includes(q) || id.includes(q);
    });
});
const todasVisiblesSeleccionadas = computed(() => filteredFacturas.value.length > 0
    && filteredFacturas.value.every((factura) => filterForm.comprobante_ids.some((id) => String(id) === String(factura.id))));

const enfocarBuscadorDestinatario = () => {
    if (showCreateModal.value) return;
    entregaSearchInput.value?.focus();
    entregaSearchInput.value?.select();
};

const volverAlListado = () => {
    entregaSearchInput.value?.blur();
    const checkbox = [...(listaFacturasRef.value?.querySelectorAll('input[type="checkbox"]') || [])]
        .find((element) => element.getClientRects().length > 0);
    if (checkbox) {
        checkbox.focus();
        checkbox.scrollIntoView({ block: 'nearest' });
    } else {
        listaFacturasRef.value?.focus();
    }
};

const manejarAtajosFacturas = (event) => {
    if (event.key === 'F4' && !event.altKey && !event.ctrlKey && !event.metaKey) {
        event.preventDefault();
        enfocarBuscadorDestinatario();
    }
};

onMounted(() => window.addEventListener('keydown', manejarAtajosFacturas));
onBeforeUnmount(() => window.removeEventListener('keydown', manejarAtajosFacturas));

const createForm = useForm({
    vehiculo_id: '',
    zona_nombre: '',
    chofer_user_id: '',
    comprobante_ids: [],
});

const showCreateModal = ref(false);

const openCreateModal = () => {
    createForm.vehiculo_id = '';
    createForm.zona_nombre = '';
    createForm.chofer_user_id = '';
    createForm.comprobante_ids = [...filterForm.comprobante_ids];
    createForm.clearErrors();
    showCreateModal.value = true;
};

const submitCreate = () => {
    createForm.post(route('operacion.repartos.hojas.store'), {
        preserveScroll: true,
        onSuccess: () => {
            showCreateModal.value = false;
        },
    });
};

const applyFilters = () => {
    router.get(
        route('operacion.repartos.facturas'),
        { zona: filterForm.zona.trim() || null, localidad: filterForm.localidad || null, fecha: filterForm.fecha || null, tipo: filterForm.tipo || 'todos', empresa_id: filterForm.empresa_id || null },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const tipoLabel = (tipo) => {
    if (tipo === 'guia_envio') return 'Guia';
    if (tipo === 'factura_interna') return 'Factura';
    return tipo || '-';
};

const numeroArca = (factura) => factura.arca_punto_venta && factura.arca_numero
    ? `${Number(factura.arca_punto_venta)}-${String(factura.arca_numero).padStart(7, '0')}`
    : (factura.numero_interno ? `#${factura.numero_interno}` : '-');

const remitentesDe = (factura) => {
    const remitentes = [...new Set((factura.pedidos || [])
        .map((pedido) => pedido.remitente?.razon_social)
        .filter(Boolean))];

    return remitentes.join(', ') || '-';
};

const toggleAll = (checked) => {
    const visibles = new Set(filteredFacturas.value.map((factura) => String(factura.id)));
    const seleccionados = filterForm.comprobante_ids.filter((id) => !visibles.has(String(id)));
    if (checked) {
        seleccionados.push(...filteredFacturas.value.map((factura) => factura.id));
    }
    filterForm.comprobante_ids = [...new Map(seleccionados.map((id) => [String(id), id])).values()];
};

const toggleFactura = (factura) => {
    const index = filterForm.comprobante_ids.findIndex((id) => String(id) === String(factura.id));
    if (index >= 0) {
        filterForm.comprobante_ids.splice(index, 1);
    } else {
        filterForm.comprobante_ids.push(factura.id);
    }
};

const moverFila = (event, direccion) => {
    const filas = [...(listaFacturasRef.value?.querySelectorAll('[data-factura-row]') || [])]
        .filter((fila) => fila.getClientRects().length > 0);
    const filaActual = event.currentTarget.closest('[data-factura-row]');
    const indiceActual = filas.indexOf(filaActual);
    const filaDestino = filas[indiceActual + direccion];

    if (filaDestino) {
        filaDestino.focus();
        filaDestino.scrollIntoView({ block: 'nearest' });
    }
};

const ordenDe = (id) => {
    const idx = filterForm.comprobante_ids.indexOf(id);
    return idx >= 0 ? idx + 1 : null;
};
</script>

<template>
    <AppLayout title="Operacion / Hojas de ruta">
        <Head title="Operacion / Hojas de ruta" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Operacion / Hojas de ruta</h2>
                <BackLink>
                    <SecondaryButton>Volver</SecondaryButton>
                </BackLink>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8 space-y-2">
            <div class="bg-white shadow sm:rounded-lg p-2">
                <div class="grid grid-cols-2 sm:grid-cols-7 gap-2">
                    <div>
                        <div class="text-[11px] font-medium text-gray-700 mb-0.5">Empresa</div>
                        <select v-model="filterForm.empresa_id" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1" @change="filterForm.zona = ''; filterForm.localidad = ''">
                            <option value="">Todas las empresas</option>
                            <option v-for="empresa in empresas" :key="empresa.id" :value="empresa.id">{{ empresa.razon_social }}</option>
                        </select>
                    </div>
                    <div>
                        <div class="text-[11px] font-medium text-gray-700 mb-0.5">Zona</div>
                        <TextInput v-model="filterForm.zona" type="text" class="block w-full text-xs py-1" placeholder="Escribir zona" />
                        <div v-if="zonas?.length" class="mt-1 flex flex-wrap gap-1">
                            <button v-for="z in zonas" :key="z.id" type="button" class="rounded-full border border-gray-200 px-2 py-0.5 text-[10px] text-gray-600 hover:border-indigo-300 hover:text-indigo-700" @click="filterForm.zona = z.nombre">{{ z.nombre }}</button>
                        </div>
                    </div>
                    <div>
                        <div class="text-[11px] font-medium text-gray-700 mb-0.5">Ciudad</div>
                        <select v-model="filterForm.localidad" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1">
                            <option value="">Todas</option>
                            <option v-for="loc in localidades" :key="loc" :value="loc">{{ loc }}</option>
                        </select>
                    </div>
                    <div>
                        <div class="text-[11px] font-medium text-gray-700 mb-0.5">Fecha</div>
                        <input v-model="filterForm.fecha" type="date" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1" />
                    </div>
                    <div>
                        <div class="text-[11px] font-medium text-gray-700 mb-0.5">Tipo</div>
                        <select v-model="filterForm.tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1">
                            <option value="todos">Todos</option>
                            <option value="factura_interna">Facturas</option>
                            <option value="guia_envio">Guias</option>
                        </select>
                    </div>
                    <div>
                        <div class="text-[11px] font-medium text-gray-700 mb-0.5">Destinatario <kbd class="ml-1 rounded border border-gray-300 px-1 text-[9px]">F4</kbd></div>
                        <input ref="entregaSearchInput" v-model="entregaSearch" @keydown.tab.prevent="volverAlListado" type="text" placeholder="Buscar desde 3 caracteres (CUIT/nombre/ID)" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1" />
                    </div>
                    <div class="flex items-end justify-end">
                        <SecondaryButton type="button" class="!text-xs !py-1" @click="applyFilters">Aplicar</SecondaryButton>
                    </div>
                </div>
            </div>

            <div ref="listaFacturasRef" tabindex="-1" class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-2 border-b border-gray-200 flex items-center justify-between gap-4">
                    <div>
                        <h3 class="text-xs font-semibold text-gray-900 uppercase tracking-wider">Comprobantes emitidos (listas) — {{ filteredFacturas.length }} de {{ facturas.length }}</h3>
                        <p class="text-[11px] text-gray-500">Selecciona para armar hoja de ruta.</p>
                    </div>
                    <PrimaryButton class="!text-xs !py-1" :disabled="filterForm.processing || !filterForm.comprobante_ids.length" @click.prevent="openCreateModal">
                        Crear hoja
                    </PrimaryButton>
                </div>

                <div class="space-y-1 p-1 sm:hidden">
                    <div v-for="f in filteredFacturas" :key="f.id" data-factura-row tabindex="0" @keydown.up.prevent="moverFila($event, -1)" @keydown.down.prevent="moverFila($event, 1)" @keydown.space.self.prevent="toggleFactura(f)" class="rounded-lg border border-gray-200 bg-white p-1.5 relative focus:outline-none focus:ring-2 focus:ring-inset focus:ring-indigo-500">
                        <div v-if="ordenDe(f.id)" class="absolute -top-1 -left-1 bg-indigo-600 text-white text-[10px] font-bold rounded-full w-5 h-5 flex items-center justify-center">{{ ordenDe(f.id) }}</div>
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-semibold font-mono text-gray-900">{{ numeroArca(f) }}</div>
                                <div class="text-xs text-gray-500">{{ tipoLabel(f.tipo) }}</div>
                                <div v-if="f.empresa" class="text-xs text-gray-400">{{ f.empresa.razon_social }}</div>
                            </div>
                            <Checkbox v-model:checked="filterForm.comprobante_ids" :value="f.id" />
                        </div>
                        <div class="mt-3 grid grid-cols-1 gap-3 text-sm">
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Remitente</div>
                                <div class="font-medium text-gray-900">{{ remitentesDe(f) }}</div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Entrega</div>
                                <div class="font-medium text-gray-900">{{ f.entrega_cuenta?.tercero?.razon_social || '-' }}</div>
                            </div>
                            <div>
                                <div class="text-xs uppercase tracking-wider text-gray-500">Localidad destinatario</div>
                                <div class="text-xs text-gray-500">{{ f.localidad_destinatario || '-' }}</div>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <div class="text-xs uppercase tracking-wider text-gray-500">Total</div>
                                    <div class="font-medium text-gray-900">{{ f.moneda }} {{ f.total }}</div>
                                </div>
                                <div>
                                    <div class="text-xs uppercase tracking-wider text-gray-500">Cotizacion</div>
                                    <div class="font-medium text-gray-900">{{ f.moneda === 'ARS' ? '-' : (f.detalle_facturacion?.calculo?.cotizacion?.tasa_ars || f.detalle_facturacion?.cotizacion?.tasa_ars || '-') }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div v-if="!facturas.length" class="rounded-lg border border-gray-200 bg-white px-6 py-4 text-center text-sm text-gray-500">No hay comprobantes para los filtros seleccionados.</div>
                </div>

                <div class="hidden sm:block overflow-x-auto">
                    <table class="min-w-[900px] w-full divide-y divide-gray-200 text-[10px] leading-none">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">
                                    <input type="checkbox" :checked="todasVisiblesSeleccionadas" @change="toggleAll($event.target.checked)" />
                                </th>
                                <th class="px-1 py-1 text-center text-[10px] font-medium text-gray-500 uppercase tracking-wider">#</th>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">Nro. ARCA</th>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">Tipo</th>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">Remitente</th>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">Entrega</th>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">Localidad destinatario</th>
                                <th class="px-1 py-1 text-left text-[10px] font-medium text-gray-500 uppercase tracking-wider">Total</th>
                                <th class="sticky right-0 bg-gray-50 px-1 py-1 text-right text-[10px] font-medium text-gray-500 uppercase tracking-wider">Accion</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="f in filteredFacturas" :key="f.id" data-factura-row tabindex="0" @keydown.up.prevent="moverFila($event, -1)" @keydown.down.prevent="moverFila($event, 1)" @keydown.space.self.prevent="toggleFactura(f)" class="hover:bg-gray-50 leading-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-indigo-500">
                                <td class="px-1 py-0.5 whitespace-nowrap">
                                    <Checkbox v-model:checked="filterForm.comprobante_ids" :value="f.id" />
                                </td>
                                <td class="px-1 py-0.5 whitespace-nowrap text-[10px] font-bold text-center" :class="ordenDe(f.id) ? 'text-indigo-700' : 'text-gray-300'">{{ ordenDe(f.id) || '-' }}</td>
                                <td class="px-1 py-0.5 whitespace-nowrap text-[10px] font-mono text-gray-900">{{ numeroArca(f) }}</td>
                                <td class="px-1 py-0.5 whitespace-nowrap text-[10px] text-gray-700">{{ tipoLabel(f.tipo) }}</td>
                                <td class="max-w-[180px] truncate px-1 py-0.5 text-[10px] text-gray-700" :title="remitentesDe(f)">{{ remitentesDe(f) }}</td>
                                <td class="px-1 py-0.5 text-[10px] text-gray-700">
                                    <div class="font-medium text-gray-900 truncate max-w-[200px] leading-none">{{ f.entrega_cuenta?.tercero?.razon_social || '-' }}</div>
                                    <div class="text-[9px] text-gray-500 leading-none">CUIT {{ f.entrega_cuenta?.tercero?.cuit || '-' }}</div>
                                </td>
                                <td class="px-1 py-0.5 whitespace-nowrap text-[10px] text-gray-700">{{ f.localidad_destinatario || '-' }}</td>
                                <td class="px-1 py-0.5 whitespace-nowrap text-[10px] text-gray-700 font-mono">{{ f.moneda }} {{ f.total }}</td>
                                <td class="sticky right-0 bg-white px-1 py-0.5 whitespace-nowrap text-right text-[10px] text-gray-500">{{ ordenDe(f.id) ? '#' + ordenDe(f.id) : 'Seleccionar' }}</td>
                            </tr>
                            <tr v-if="!filteredFacturas.length">
                                <td colspan="9" class="px-2 py-4 text-center text-xs text-gray-500">No hay comprobantes para los filtros seleccionados.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <DialogModal :show="showCreateModal" @close="showCreateModal = false">
            <template #title>Crear hoja de ruta</template>
            <template #content>
                <div class="space-y-4">
                    <div class="rounded-md border border-blue-200 bg-blue-50 px-3 py-2 text-xs text-blue-800">
                        El depósito receptor se asignará automáticamente. La fecha y hora se registrarán al crear la hoja y no se pueden modificar.
                    </div>
                    <div>
                        <InputLabel value="Vehiculo (opcional)" />
                        <select v-model="createForm.vehiculo_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Seleccionar...</option>
                            <option v-for="v in vehiculos" :key="v.id" :value="v.id">{{ v.patente }} {{ v.marca ? '- ' + v.marca : '' }} {{ v.modelo ? v.modelo : '' }}</option>
                        </select>
                        <InputError class="mt-2" :message="createForm.errors.vehiculo_id" />
                    </div>
                    <div>
                        <InputLabel value="Zona" />
                        <TextInput v-model="createForm.zona_nombre" type="text" maxlength="255" class="mt-1 block w-full" placeholder="Escribir o seleccionar del historial" required />
                        <InputError class="mt-2" :message="createForm.errors.zona_nombre" />
                        <p class="mt-1 text-[11px] text-gray-500">Una zona nueva se guarda en el historial. Se asigna como predeterminada a clientes sin zona; las existentes se conservan.</p>
                        <div v-if="zonasHoja?.length" class="mt-2 flex flex-wrap gap-1">
                            <button v-for="z in zonasHoja" :key="z.id" type="button" class="rounded-full border border-gray-200 px-2 py-0.5 text-[10px] text-gray-600 hover:border-indigo-300 hover:text-indigo-700" @click="createForm.zona_nombre = z.nombre">{{ z.nombre }}</button>
                        </div>
                    </div>
                    <div>
                        <InputLabel value="Chofer (opcional)" />
                        <select v-model="createForm.chofer_user_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Seleccionar...</option>
                            <option v-for="c in choferes" :key="c.id" :value="c.id">{{ c.name }} ({{ c.email }})</option>
                        </select>
                        <InputError class="mt-2" :message="createForm.errors.chofer_user_id" />
                    </div>
                    <div class="text-sm text-gray-600">
                        Comprobantes seleccionados: {{ createForm.comprobante_ids.length }}
                        <InputError class="mt-1" :message="createForm.errors.comprobante_ids" />
                    </div>
                </div>
            </template>
            <template #footer>
                <SecondaryButton @click="showCreateModal = false">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="createForm.processing" @click="submitCreate">Crear hoja</PrimaryButton>
            </template>
        </DialogModal>
    </AppLayout>
</template>
