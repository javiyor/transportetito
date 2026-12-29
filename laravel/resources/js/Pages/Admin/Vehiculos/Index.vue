<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import DialogModal from '@/Components/DialogModal.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import TextInput from '@/Components/TextInput.vue';
import Checkbox from '@/Components/Checkbox.vue';
import { computed, ref } from 'vue';

const page = usePage();
const flashSuccess = computed(() => page.props.tt?.flash?.success || page.props.flash?.success || null);
const flashError = computed(() => page.props.tt?.flash?.error || page.props.flash?.error || null);

const props = defineProps({
    empresas: Array,
    empresaId: [Number, null],
    patente: String,
    vehiculos: Array,
    tiposUnidad: Array,
    alertasCount: Number,
});

const createForm = useForm({
    empresa_id: props.empresaId || props.empresas?.[0]?.id || null,
    tipo_unidad_id: '',
    patente: '',
    marca: '',
    modelo: '',
    activo: true,
    titulo_archivo: null,
    rto_archivo: null,
    seguro_archivo: null,
    observaciones: '',
    controles: [],
});

const submitCreate = () => {
    createForm.post(route('admin.vehiculos.store'), {
        preserveScroll: true,
        onSuccess: () => createForm.reset('patente', 'marca', 'modelo', 'titulo_archivo', 'rto_archivo', 'seguro_archivo', 'observaciones', 'controles'),
    });
};

const filtroForm = useForm({
    empresa_id: props.empresaId || '',
    patente: props.patente || '',
});

const applyFilters = () => {
    router.get(route('admin.vehiculos.index'), {
        empresa_id: filtroForm.empresa_id || null,
        patente: filtroForm.patente.trim() || null,
    }, { preserveState: true, preserveScroll: true, replace: true });
};

const clearFilters = () => {
    filtroForm.empresa_id = '';
    filtroForm.patente = '';
    applyFilters();
};

const editing = ref(false);
const editId = ref(null);
const editMovimientosCount = ref(0);
const editForm = useForm({
    empresa_id: null,
    tipo_unidad_id: '',
    patente: '',
    marca: '',
    modelo: '',
    activo: true,
    titulo_archivo: null,
    rto_archivo: null,
    seguro_archivo: null,
    observaciones: '',
    controles: [],
});
const editExistingFiles = ref({});

const openEdit = (v) => {
    editId.value = v.id;
    editMovimientosCount.value = Number(v.hojas_ruta_count || 0);
    editForm.empresa_id = v.empresa_id;
    editForm.tipo_unidad_id = v.tipo_unidad_id || '';
    editForm.patente = v.patente;
    editForm.marca = v.marca || '';
    editForm.modelo = v.modelo || '';
    editForm.activo = !!v.activo;
    editForm.observaciones = v.observaciones || '';
    editForm.titulo_archivo = null;
    editForm.rto_archivo = null;
    editForm.seguro_archivo = null;
    editForm.controles = (v.controles || []).map(c => ({
        tipo: c.tipo || '',
        fecha_vencimiento: c.fecha_vencimiento ? String(c.fecha_vencimiento).slice(0, 10) : '',
        observacion: c.observacion || '',
    }));
    editForm.clearErrors();
    editExistingFiles.value = {
        titulo: v.titulo_archivo || null,
        rto: v.rto_archivo || null,
        seguro: v.seguro_archivo || null,
    };
    editing.value = true;
};

const submitEdit = () => {
    editForm.transform((data) => ({ ...data, _method: 'put' })).post(route('admin.vehiculos.update', editId.value), {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
};

const inactivarVehiculo = () => {
    if (!editId.value || !window.confirm('¿Inactivar este vehículo? Dejará de aparecer en las selecciones operativas.')) return;
    router.patch(route('admin.vehiculos.inactivar', editId.value), {}, {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
};

const eliminarVehiculo = () => {
    if (!confirm('¿Eliminar este camión? Esta acción no se puede deshacer.')) return;
    router.delete(route('admin.vehiculos.destroy', editId.value), {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
};

const agregarControl = (form) => {
    form.controles.push({ tipo: '', fecha_vencimiento: '', observacion: '' });
};

const quitarControl = (form, idx) => {
    form.controles.splice(idx, 1);
};

const formatFileSize = (bytes) => {
    if (!bytes) return '';
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / 1048576).toFixed(1) + ' MB';
};

const docUrl = (filename) => {
    if (!filename) return null;
    const path = String(filename).replace(/^\/+/, '');
    return '/storage/' + (path.startsWith('vehiculos/') ? path : 'vehiculos/' + path);
};

const formatFecha = (v) => v ? String(v).slice(0, 10) : '-';

const alertaProxima = (controles) => {
    const hoy = new Date();
    const limite = new Date();
    limite.setDate(limite.getDate() + 10);
    return (controles || []).some(c => {
        if (!c.fecha_vencimiento) return false;
        const f = new Date(String(c.fecha_vencimiento).slice(0, 10));
        return f >= hoy && f <= limite;
    });
};

const alertaVencida = (controles) => {
    const hoy = new Date();
    return (controles || []).some(c => {
        if (!c.fecha_vencimiento) return false;
        const f = new Date(String(c.fecha_vencimiento).slice(0, 10));
        return f < hoy;
    });
};

const tiposControl = ['RTO', 'VTV', 'Matafuegos', 'Seguro', 'Carga térmica', 'Lubricentro', 'Otro'];
</script>

<template>
    <AppLayout title="Admin / Vehiculos">
        <Head title="Admin / Vehiculos" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Vehiculos</h2>
                <div class="flex items-center gap-3">
                    <span v-if="alertasCount > 0" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-bold text-white bg-red-500 rounded-full">
                        {{ alertasCount }} alerta{{ alertasCount > 1 ? 's' : '' }}
                    </span>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-full px-2 py-2 sm:px-3 lg:px-4 space-y-2">
            <div v-if="flashSuccess" class="rounded-md border border-green-200 bg-green-50 p-2 text-xs text-green-800">{{ flashSuccess }}</div>
            <div v-if="flashError" class="rounded-md border border-red-200 bg-red-50 p-2 text-xs text-red-800">{{ flashError }}</div>
            <div class="rounded-lg bg-white p-3 shadow sm:rounded-lg">
                <h3 class="text-sm font-semibold text-gray-900">Nuevo vehículo</h3>

                <form class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3 xl:grid-cols-6" @submit.prevent="submitCreate">
                    <div class="xl:col-span-2">
                        <InputLabel value="Empresa" class="!text-xs" />
                        <select v-model="createForm.empresa_id" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1" required>
                            <option v-for="e in empresas" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                        </select>
                        <InputError class="mt-2" :message="createForm.errors.empresa_id" />
                    </div>
                    <div>
                        <InputLabel value="Patente" class="!text-xs" />
                        <TextInput v-model="createForm.patente" type="text" class="mt-0.5 block w-full text-sm py-1" required />
                        <InputError class="mt-1" :message="createForm.errors.patente" />
                    </div>
                    <div>
                        <InputLabel value="Marca" class="!text-xs" />
                        <TextInput v-model="createForm.marca" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1" :message="createForm.errors.marca" />
                    </div>
                    <div>
                        <InputLabel value="Modelo" class="!text-xs" />
                        <TextInput v-model="createForm.modelo" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1" :message="createForm.errors.modelo" />
                    </div>
                    <div>
                        <InputLabel value="Tipo de unidad" class="!text-xs" />
                        <select v-model="createForm.tipo_unidad_id" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1">
                            <option value="">Seleccionar...</option>
                            <option v-for="t in tiposUnidad" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="createForm.errors.tipo_unidad_id" />
                    </div>

                    <div>
                        <InputLabel value="Título (PDF)" class="!text-xs" />
                        <input type="file" accept=".pdf" class="mt-0.5 block w-full text-[11px] text-gray-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="createForm.titulo_archivo = $event.target.files[0] || null" />
                        <InputError class="mt-1" :message="createForm.errors.titulo_archivo" />
                    </div>
                    <div>
                        <InputLabel value="RTO / VTV (PDF)" class="!text-xs" />
                        <input type="file" accept=".pdf" class="mt-0.5 block w-full text-[11px] text-gray-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="createForm.rto_archivo = $event.target.files[0] || null" />
                        <InputError class="mt-1" :message="createForm.errors.rto_archivo" />
                    </div>
                    <div>
                        <InputLabel value="Seguro (PDF)" class="!text-xs" />
                        <input type="file" accept=".pdf" class="mt-0.5 block w-full text-[11px] text-gray-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="createForm.seguro_archivo = $event.target.files[0] || null" />
                        <InputError class="mt-1" :message="createForm.errors.seguro_archivo" />
                    </div>
                    <div class="xl:col-span-3">
                        <InputLabel value="Observaciones" class="!text-xs" />
                        <textarea v-model="createForm.observaciones" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm text-xs py-1" rows="1"></textarea>
                        <InputError class="mt-1" :message="createForm.errors.observaciones" />
                    </div>

                    <div class="flex items-center gap-2">
                        <Checkbox v-model:checked="createForm.activo" />
                        <span class="text-xs text-gray-700">Activo</span>
                    </div>
                    <div class="flex items-center justify-end">
                        <PrimaryButton class="!px-3 !py-1.5 !text-xs" :disabled="createForm.processing">Crear vehículo</PrimaryButton>
                    </div>
                </form>
            </div>

            <div class="overflow-hidden rounded-lg bg-white shadow sm:rounded-lg">
                <div class="flex flex-wrap items-end justify-between gap-2 border-b border-gray-200 p-2">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Vehículos</h3>
                        <span v-if="alertasCount > 0" class="text-[10px] font-medium text-red-600">{{ alertasCount }} alerta{{ alertasCount > 1 ? 's' : '' }} de vencimiento próximo</span>
                    </div>
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="applyFilters">
                        <label class="block text-[10px] font-medium text-gray-600">Empresa
                            <select v-model="filtroForm.empresa_id" class="mt-0.5 block min-w-40 rounded-md border-gray-300 py-1 text-xs">
                                <option value="">Todas</option>
                                <option v-for="e in empresas" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                            </select>
                        </label>
                        <label class="block text-[10px] font-medium text-gray-600">Patente
                            <input v-model="filtroForm.patente" type="search" class="mt-0.5 block w-32 rounded-md border-gray-300 py-1 text-xs" placeholder="Buscar patente" />
                        </label>
                        <PrimaryButton class="!px-3 !py-1.5 !text-xs">Filtrar</PrimaryButton>
                        <SecondaryButton type="button" class="!px-2 !py-1.5 !text-xs" @click="clearFilters">Limpiar</SecondaryButton>
                    </form>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-[900px] w-full divide-y divide-gray-200 text-xs leading-tight">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="w-8 px-2 py-1 text-left font-medium uppercase text-gray-500">!</th>
                                <th class="w-36 px-2 py-1 text-left font-medium uppercase text-gray-500">Empresa</th>
                                <th class="w-44 px-2 py-1 text-left font-medium uppercase text-gray-500">Vehículo</th>
                                <th class="w-28 px-2 py-1 text-left font-medium uppercase text-gray-500">Tipo unidad</th>
                                <th class="w-32 px-2 py-1 text-left font-medium uppercase text-gray-500">Documentos</th>
                                <th class="w-40 px-2 py-1 text-left font-medium uppercase text-gray-500">Controles</th>
                                <th class="px-2 py-1 text-left font-medium uppercase text-gray-500">Observaciones</th>
                                <th class="w-12 px-2 py-1 text-center font-medium uppercase text-gray-500">Activo</th>
                                <th class="sticky right-0 z-10 w-20 bg-gray-50 px-2 py-1 text-right font-medium uppercase text-gray-500">Editar</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="v in vehiculos" :key="v.id" :class="alertaVencida(v.controles) ? 'bg-red-50' : alertaProxima(v.controles) ? 'bg-yellow-50' : ''">
                                <td class="px-2 py-1">
                                    <span v-if="alertaVencida(v.controles)" class="inline-block size-2 rounded-full bg-red-500" title="Vencido"></span>
                                    <span v-else-if="alertaProxima(v.controles)" class="inline-block size-2 rounded-full bg-yellow-500" title="Próximo a vencer"></span>
                                    <span v-else class="inline-block size-2 rounded-full bg-green-400" title="Al día"></span>
                                </td>
                                <td class="px-2 py-1 text-gray-700">{{ v.empresa?.razon_social || '-' }}</td>
                                <td class="px-2 py-1">
                                    <div class="font-mono font-semibold text-gray-900">{{ v.patente }}</div>
                                    <div class="truncate text-[10px] text-gray-500">{{ [v.marca, v.modelo].filter(Boolean).join(' · ') || 'Sin marca/modelo' }}</div>
                                </td>
                                <td class="px-2 py-1 text-gray-700">{{ v.tipo_unidad?.nombre || '-' }}</td>
                                <td class="px-2 py-1">
                                    <div class="flex flex-wrap gap-x-2 gap-y-1">
                                        <a v-if="v.titulo_archivo" :href="docUrl(v.titulo_archivo)" target="_blank" class="text-indigo-600 hover:text-indigo-800">Título</a>
                                        <a v-if="v.rto_archivo" :href="docUrl(v.rto_archivo)" target="_blank" class="text-indigo-600 hover:text-indigo-800">RTO/VTV</a>
                                        <a v-if="v.seguro_archivo" :href="docUrl(v.seguro_archivo)" target="_blank" class="text-indigo-600 hover:text-indigo-800">Seguro</a>
                                        <span v-if="!v.titulo_archivo && !v.rto_archivo && !v.seguro_archivo" class="text-gray-400">-</span>
                                    </div>
                                </td>
                                <td class="px-2 py-1 text-gray-700">
                                    <div v-if="v.controles?.length">
                                        <div v-for="c in v.controles" :key="c.id" :class="c.fecha_vencimiento && new Date(c.fecha_vencimiento) < new Date() ? 'text-red-600 font-medium' : c.fecha_vencimiento && new Date(c.fecha_vencimiento) <= new Date(Date.now() + 10*86400000) ? 'text-yellow-600' : 'text-gray-600'">
                                            {{ c.tipo }}: {{ formatFecha(c.fecha_vencimiento) }}
                                        </div>
                                    </div>
                                    <span v-else class="text-gray-400">-</span>
                                </td>
                                <td class="max-w-48 truncate px-2 py-1 text-gray-700" :title="v.observaciones || ''">{{ v.observaciones || '-' }}</td>
                                <td class="px-2 py-1 text-center text-gray-700">{{ v.activo ? 'Sí' : 'No' }}</td>
                                <td class="sticky right-0 z-10 bg-white px-2 py-1 text-right">
                                    <SecondaryButton class="!px-2 !py-1 !text-[10px]" @click.prevent="openEdit(v)">Editar</SecondaryButton>
                                </td>
                            </tr>
                            <tr v-if="!vehiculos.length">
                                <td colspan="9" class="px-3 py-3 text-center text-xs text-gray-500">No se encontraron vehículos con esos filtros.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <DialogModal :show="editing" max-width="4xl" @close="editing = false">
            <template #title>Editar vehiculo</template>
            <template #content>
                <form class="grid grid-cols-1 gap-2 sm:grid-cols-3" @submit.prevent="submitEdit">
                    <div class="sm:col-span-3">
                        <InputLabel value="Empresa" class="!text-xs" />
                        <select v-model="editForm.empresa_id" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1" required>
                            <option v-for="e in empresas" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                        </select>
                        <InputError class="mt-1" :message="editForm.errors.empresa_id" />
                    </div>
                    <div>
                        <InputLabel value="Patente" class="!text-xs" />
                        <TextInput v-model="editForm.patente" type="text" class="mt-0.5 block w-full text-sm py-1" required />
                        <InputError class="mt-1" :message="editForm.errors.patente" />
                    </div>
                    <div>
                        <InputLabel value="Marca" class="!text-xs" />
                        <TextInput v-model="editForm.marca" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1" :message="editForm.errors.marca" />
                    </div>
                    <div>
                        <InputLabel value="Modelo" class="!text-xs" />
                        <TextInput v-model="editForm.modelo" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1" :message="editForm.errors.modelo" />
                    </div>
                    <div>
                        <InputLabel value="Tipo de unidad" class="!text-xs" />
                        <select v-model="editForm.tipo_unidad_id" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm text-sm py-1">
                            <option value="">Seleccionar...</option>
                            <option v-for="t in tiposUnidad" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                        </select>
                        <InputError class="mt-1" :message="editForm.errors.tipo_unidad_id" />
                    </div>

                    <div>
                        <InputLabel value="Título (PDF)" class="!text-xs" />
                        <div v-if="editExistingFiles.titulo" class="mb-1"><a :href="docUrl(editExistingFiles.titulo)" target="_blank" class="text-indigo-600 hover:text-indigo-800 text-[10px]">Ver actual</a></div>
                        <input type="file" accept=".pdf" class="mt-0.5 block w-full text-[10px] text-gray-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="editForm.titulo_archivo = $event.target.files[0] || null" />
                        <InputError class="mt-1" :message="editForm.errors.titulo_archivo" />
                    </div>
                    <div>
                        <InputLabel value="RTO / VTV (PDF)" class="!text-xs" />
                        <div v-if="editExistingFiles.rto" class="mb-1"><a :href="docUrl(editExistingFiles.rto)" target="_blank" class="text-indigo-600 hover:text-indigo-800 text-[10px]">Ver actual</a></div>
                        <input type="file" accept=".pdf" class="mt-0.5 block w-full text-[10px] text-gray-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="editForm.rto_archivo = $event.target.files[0] || null" />
                        <InputError class="mt-1" :message="editForm.errors.rto_archivo" />
                    </div>
                    <div>
                        <InputLabel value="Seguro (PDF)" class="!text-xs" />
                        <div v-if="editExistingFiles.seguro" class="mb-1"><a :href="docUrl(editExistingFiles.seguro)" target="_blank" class="text-indigo-600 hover:text-indigo-800 text-[10px]">Ver actual</a></div>
                        <input type="file" accept=".pdf" class="mt-0.5 block w-full text-[10px] text-gray-500 file:mr-2 file:py-1 file:px-2 file:rounded file:border-0 file:text-[10px] file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="editForm.seguro_archivo = $event.target.files[0] || null" />
                        <InputError class="mt-1" :message="editForm.errors.seguro_archivo" />
                    </div>

                    <div class="sm:col-span-3">
                        <InputLabel value="Observaciones" class="!text-xs" />
                        <textarea v-model="editForm.observaciones" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm text-xs py-1" rows="1"></textarea>
                        <InputError class="mt-1" :message="editForm.errors.observaciones" />
                    </div>

                    <div class="sm:col-span-3 flex items-center gap-2">
                        <Checkbox v-model:checked="editForm.activo" />
                        <span class="text-sm text-gray-700">Activo</span>
                    </div>

                    <div class="sm:col-span-3 border-t border-gray-200 pt-2 mt-1">
                        <div class="flex items-center justify-between mb-1">
                            <h4 class="text-xs font-semibold text-gray-900">Controles / Verificaciones técnicas</h4>
                            <button type="button" class="text-xs text-indigo-600 hover:text-indigo-800 font-medium" @click="agregarControl(editForm)">+ Agregar control</button>
                        </div>
                        <div v-if="!editForm.controles.length" class="py-1 text-[10px] text-gray-400">Sin controles cargados.</div>
                        <div v-for="(c, idx) in editForm.controles" :key="idx" class="mb-1 grid grid-cols-1 gap-1 border-b border-gray-100 pb-1 last:border-b-0 sm:grid-cols-4">
                            <div>
                                <select v-model="c.tipo" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1">
                                    <option value="">Seleccionar...</option>
                                    <option v-for="t in tiposControl" :key="t" :value="t">{{ t }}</option>
                                </select>
                                <InputError class="mt-1" :message="editForm.errors['controles.' + idx + '.tipo']" />
                            </div>
                            <div>
                                <TextInput v-model="c.fecha_vencimiento" type="date" class="block w-full text-xs py-1" />
                                <InputError class="mt-1" :message="editForm.errors['controles.' + idx + '.fecha_vencimiento']" />
                            </div>
                            <div>
                                <input v-model="c.observacion" type="text" class="block w-full border-gray-300 rounded-md shadow-sm text-xs py-1 px-2" placeholder="Observacion" />
                            </div>
                            <div class="flex items-end pb-1">
                                <button type="button" class="text-xs text-red-600 hover:text-red-800" @click="quitarControl(editForm, idx)">Quitar</button>
                            </div>
                        </div>
                    </div>
                </form>
            </template>
            <template #footer>
                <div class="flex items-center justify-between w-full">
                    <div>
                        <div v-if="editMovimientosCount > 0" class="mb-1 max-w-md text-left text-[10px] text-amber-800">
                            Tiene {{ editMovimientosCount }} movimiento{{ editMovimientosCount === 1 ? '' : 's' }} en hojas de ruta. No se puede eliminar; podés inactivarlo.
                        </div>
                        <SecondaryButton v-if="editMovimientosCount > 0 && editForm.activo" class="!px-2 !py-1 !text-xs" @click="inactivarVehiculo">Inactivar vehículo</SecondaryButton>
                        <DangerButton v-else-if="editMovimientosCount === 0" class="!px-2 !py-1 !text-xs" @click="eliminarVehiculo">Eliminar vehículo</DangerButton>
                        <span v-else class="text-[10px] text-gray-500">Vehículo inactivo</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <SecondaryButton class="!px-2 !py-1 !text-xs" @click="editing = false">Cancelar</SecondaryButton>
                        <PrimaryButton class="!px-3 !py-1 !text-xs" :disabled="editForm.processing" @click="submitEdit">Guardar cambios</PrimaryButton>
                    </div>
                </div>
            </template>
        </DialogModal>
    </AppLayout>
</template>
