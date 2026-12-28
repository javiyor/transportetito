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
import { computed, ref } from 'vue';

const page = usePage();
const flashSuccess = computed(() => page.props.tt?.flash?.success || page.props.flash?.success || null);
const flashError = computed(() => page.props.tt?.flash?.error || page.props.flash?.error || null);

const props = defineProps({
    empresas: Array,
    condicionesIva: Array,
});

const createForm = useForm({
    razon_social: '',
    direccion: '',
    cuit: '',
    cbu_fce: '',
    alias_bancario: '',
    condicion_iva_id: '',
    numero_inscripcion_ingresos_brutos: '',
    fecha_inicio_actividades: '',
    moneda_base: 'ARS',
    arca_pv_default: 2,
    arca_env: 'homologacion',
    permite_guias_no_fiscales: false,
    factura_sin_iva: false,

    telefono: '',
    email: '',
    emails_facturas: '',
    emails_recibos: '',
    emails_hojas_ruta: '',
    emails_pre_recibos: '',
    whatsapp: '',
    sitio_web: '',
    instagram_url: '',
    facebook_url: '',
    linkedin_url: '',

    logo: null,
});

const createLogoPreview = ref(null);

const onCreateLogoChange = (e) => {
    const file = e.target.files[0];
    if (!file) return;
    createForm.logo = file;
    const reader = new FileReader();
    reader.onload = (ev) => { createLogoPreview.value = ev.target.result; };
    reader.readAsDataURL(file);
};

const submitCreate = () => {
    createForm.post(route('admin.empresas.store'), {
        preserveScroll: true,
        onSuccess: () => {
            createForm.reset('razon_social', 'direccion', 'cuit', 'cbu_fce', 'alias_bancario', 'condicion_iva_id', 'numero_inscripcion_ingresos_brutos', 'fecha_inicio_actividades', 'emails_facturas', 'emails_recibos', 'emails_hojas_ruta', 'emails_pre_recibos', 'logo');
            createLogoPreview.value = null;
        },
    });
};

const editing = ref(false);
const editId = ref(null);
const editForm = useForm({
    razon_social: '',
    direccion: '',
    cuit: '',
    cbu_fce: '',
    alias_bancario: '',
    condicion_iva_id: '',
    numero_inscripcion_ingresos_brutos: '',
    fecha_inicio_actividades: '',
    moneda_base: 'ARS',
    arca_pv_default: 2,
    arca_env: 'homologacion',
    permite_guias_no_fiscales: false,
    factura_sin_iva: false,

    telefono: '',
    email: '',
    emails_facturas: '',
    emails_recibos: '',
    emails_hojas_ruta: '',
    emails_pre_recibos: '',
    whatsapp: '',
    sitio_web: '',
    instagram_url: '',
    facebook_url: '',
    linkedin_url: '',

    logo: null,
});

const editLogoPreview = ref(null);
const editLogoOriginal = ref(null);

const openEdit = (e) => {
    editId.value = e.id;
    editForm.razon_social = e.razon_social;
    editForm.direccion = e.direccion || '';
    editForm.cuit = e.cuit;
    editForm.cbu_fce = e.cbu_fce || '';
    editForm.alias_bancario = e.alias_bancario || '';
    editForm.condicion_iva_id = e.condicion_iva_id || '';
    editForm.numero_inscripcion_ingresos_brutos = e.numero_inscripcion_ingresos_brutos || '';
    editForm.fecha_inicio_actividades = e.fecha_inicio_actividades || '';
    editForm.moneda_base = e.moneda_base || 'ARS';
    editForm.arca_pv_default = e.arca_pv_default;
    editForm.arca_env = e.arca_env;
    editForm.permite_guias_no_fiscales = !!e.permite_guias_no_fiscales;
    editForm.factura_sin_iva = !!e.factura_sin_iva;

    editForm.telefono = e.telefono || '';
    editForm.email = e.email || '';
    editForm.emails_facturas = e.emails_facturas || '';
    editForm.emails_recibos = e.emails_recibos || '';
    editForm.emails_hojas_ruta = e.emails_hojas_ruta || '';
    editForm.emails_pre_recibos = e.emails_pre_recibos || '';
    editForm.whatsapp = e.whatsapp || '';
    editForm.sitio_web = e.sitio_web || '';
    editForm.instagram_url = e.instagram_url || '';
    editForm.facebook_url = e.facebook_url || '';
    editForm.linkedin_url = e.linkedin_url || '';

    editForm.logo = null;
    editLogoOriginal.value = e.logo_url || null;
    editLogoPreview.value = null;

    editForm.clearErrors();
    editing.value = true;
};

const onEditLogoChange = (e) => {
    const file = e.target.files[0];
    if (!file) return;
    editForm.logo = file;
    const reader = new FileReader();
    reader.onload = (ev) => { editLogoPreview.value = ev.target.result; };
    reader.readAsDataURL(file);
};

const submitEdit = () => {
    editForm.put(route('admin.empresas.update', editId.value), { preserveScroll: true, onSuccess: () => (editing.value = false) });
};

const confirmDelete = (e) => {
    if (confirm(`Eliminar empresa "${e.razon_social}"?`)) {
        router.delete(route('admin.empresas.destroy', e.id), {
            preserveScroll: true,
            onError: (errors) => {
                const msg = errors?.error || errors?.message || 'No se pudo eliminar la empresa.';
                alert(msg);
            },
        });
    }
};
</script>

<template>
    <AppLayout title="Admin / Empresas">
        <Head title="Admin / Empresas" />

        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Admin / Empresas</h2>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8 space-y-3">
            <div v-if="flashSuccess" class="rounded-md bg-green-50 border border-green-200 p-4 text-sm text-green-800">{{ flashSuccess }}</div>
            <div v-if="flashError" class="rounded-md bg-red-50 border border-red-200 p-4 text-sm text-red-800">{{ flashError }}</div>

            <div class="bg-white shadow sm:rounded-lg p-4">
                <h3 class="text-base font-semibold text-gray-900">Nueva empresa</h3>

                <form class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4" @submit.prevent="submitCreate">
                    <div class="sm:col-span-2">
                        <InputLabel value="Razon social" />
                        <TextInput v-model="createForm.razon_social" type="text" class="mt-1 block w-full" required />
                        <InputError class="mt-2" :message="createForm.errors.razon_social" />
                    </div>
                    <div>
                        <InputLabel value="CUIT" />
                        <TextInput v-model="createForm.cuit" type="text" class="mt-1 block w-full" required />
                        <InputError class="mt-2" :message="createForm.errors.cuit" />
                    </div>
                    <div class="sm:col-span-3">
                        <InputLabel value="Dirección" />
                        <TextInput v-model="createForm.direccion" type="text" maxlength="255" class="mt-1 block w-full" placeholder="Domicilio de la empresa" />
                        <InputError class="mt-2" :message="createForm.errors.direccion" />
                    </div>
                    <div>
                        <InputLabel value="CBU emisor FCE (22 dígitos)" />
                        <TextInput v-model="createForm.cbu_fce" type="text" inputmode="numeric" maxlength="22" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.cbu_fce" />
                    </div>
                    <div>
                        <InputLabel value="Alias bancario" />
                        <TextInput v-model="createForm.alias_bancario" type="text" maxlength="100" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.alias_bancario" />
                    </div>

                    <div>
                        <InputLabel value="Condicion IVA" />
                        <select v-model="createForm.condicion_iva_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Seleccionar...</option>
                            <option v-for="c in condicionesIva" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                        </select>
                        <InputError class="mt-2" :message="createForm.errors.condicion_iva_id" />
                    </div>
                    <div>
                        <InputLabel value="N.º de inscripción en Ingresos Brutos" />
                        <TextInput v-model="createForm.numero_inscripcion_ingresos_brutos" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.numero_inscripcion_ingresos_brutos" />
                    </div>
                    <div>
                        <InputLabel value="Fecha de inicio de actividades" />
                        <TextInput v-model="createForm.fecha_inicio_actividades" type="date" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.fecha_inicio_actividades" />
                    </div>
                    <div>
                        <InputLabel value="Moneda base" />
                        <select v-model="createForm.moneda_base" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="ARS">ARS</option>
                            <option value="USD">USD</option>
                            <option value="EUR">EUR</option>
                            <option value="BRL">BRL</option>
                        </select>
                        <InputError class="mt-2" :message="createForm.errors.moneda_base" />
                    </div>
                    <div>
                        <InputLabel value="PV default" />
                        <TextInput v-model="createForm.arca_pv_default" type="number" min="1" class="mt-1 block w-full" required />
                        <InputError class="mt-2" :message="createForm.errors.arca_pv_default" />
                    </div>
                    <div>
                        <InputLabel value="Entorno ARCA" />
                        <select v-model="createForm.arca_env" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="homologacion">Homologacion</option>
                            <option value="produccion">Produccion</option>
                        </select>
                        <InputError class="mt-2" :message="createForm.errors.arca_env" />
                    </div>
                    <div class="flex items-end">
                        <label class="flex items-center gap-2 text-sm text-gray-700">
                            <Checkbox v-model:checked="createForm.permite_guias_no_fiscales" />
                            Permite emitir guias no fiscales
                        </label>
                    </div>
                    <div class="flex items-end">
                        <label class="flex items-center gap-2 text-sm text-gray-700">
                            <Checkbox v-model:checked="createForm.factura_sin_iva" />
                            Factura sin IVA
                        </label>
                    </div>

                    <div>
                        <InputLabel value="Telefono" />
                        <TextInput v-model="createForm.telefono" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.telefono" />
                    </div>
                    <div>
                        <InputLabel value="Email" />
                        <TextInput v-model="createForm.email" type="email" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.email" />
                    </div>

                    <div class="sm:col-span-3 grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-md border border-gray-200 p-3">
                        <div class="sm:col-span-2 text-sm font-medium text-gray-800">Destinatarios por tipo de documento</div>
                        <div>
                            <InputLabel value="Facturas" />
                            <TextInput v-model="createForm.emails_facturas" type="text" class="mt-1 block w-full" placeholder="facturas@empresa.com, administracion@empresa.com" />
                            <InputError class="mt-2" :message="createForm.errors.emails_facturas" />
                        </div>
                        <div>
                            <InputLabel value="Recibos" />
                            <TextInput v-model="createForm.emails_recibos" type="text" class="mt-1 block w-full" placeholder="cobranzas@empresa.com" />
                            <InputError class="mt-2" :message="createForm.errors.emails_recibos" />
                        </div>
                        <div>
                            <InputLabel value="Hojas de ruta" />
                            <TextInput v-model="createForm.emails_hojas_ruta" type="text" class="mt-1 block w-full" placeholder="logistica@empresa.com" />
                            <InputError class="mt-2" :message="createForm.errors.emails_hojas_ruta" />
                        </div>
                        <div>
                            <InputLabel value="Pre-recibos" />
                            <TextInput v-model="createForm.emails_pre_recibos" type="text" class="mt-1 block w-full" placeholder="pre-recibos@empresa.com" />
                            <InputError class="mt-2" :message="createForm.errors.emails_pre_recibos" />
                        </div>
                        <p class="sm:col-span-2 text-xs text-gray-500">Admiten varios destinatarios separados por coma o punto y coma. Cuando se configura una dirección para un tipo, reemplaza al destinatario habitual; si queda vacío, se conserva el envío habitual.</p>
                    </div>
                    <div>
                        <InputLabel value="WhatsApp" />
                        <TextInput v-model="createForm.whatsapp" type="text" class="mt-1 block w-full" />
                        <InputError class="mt-2" :message="createForm.errors.whatsapp" />
                    </div>

                    <div class="sm:col-span-3">
                        <InputLabel value="Sitio web" />
                        <TextInput v-model="createForm.sitio_web" type="url" class="mt-1 block w-full" placeholder="https://..." />
                        <InputError class="mt-2" :message="createForm.errors.sitio_web" />
                    </div>

                    <div class="sm:col-span-3 grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <InputLabel value="Instagram" />
                            <TextInput v-model="createForm.instagram_url" type="url" class="mt-1 block w-full" placeholder="https://..." />
                            <InputError class="mt-2" :message="createForm.errors.instagram_url" />
                        </div>
                        <div>
                            <InputLabel value="Facebook" />
                            <TextInput v-model="createForm.facebook_url" type="url" class="mt-1 block w-full" placeholder="https://..." />
                            <InputError class="mt-2" :message="createForm.errors.facebook_url" />
                        </div>
                        <div>
                            <InputLabel value="LinkedIn" />
                            <TextInput v-model="createForm.linkedin_url" type="url" class="mt-1 block w-full" placeholder="https://..." />
                            <InputError class="mt-2" :message="createForm.errors.linkedin_url" />
                        </div>
                    </div>

                    <div class="sm:col-span-3">
                        <InputLabel value="Logo" />
                        <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="onCreateLogoChange" />
                        <img v-if="createLogoPreview" :src="createLogoPreview" class="mt-2 h-16 w-auto object-contain border rounded" />
                        <InputError class="mt-2" :message="createForm.errors.logo" />
                    </div>

                    <div class="sm:col-span-3 flex justify-end">
                        <PrimaryButton :disabled="createForm.processing">Crear</PrimaryButton>
                    </div>
                </form>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="p-6 border-b border-gray-200">
                    <h3 class="text-base font-semibold text-gray-900">Empresas</h3>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Razon social</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">CUIT</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Moneda</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">PV</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ARCA</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Guias</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Logo</th>
                                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="e in empresas" :key="e.id">
                                <td class="px-6 py-4 text-sm text-gray-900">{{ e.razon_social }}</td>
                                <td class="px-6 py-4 text-sm text-gray-700">{{ e.cuit }}</td>
                                <td class="px-6 py-4 text-sm text-gray-700">{{ e.moneda_base || 'ARS' }}</td>
                                <td class="px-6 py-4 text-sm text-gray-700">{{ e.arca_pv_default }}</td>
                                <td class="px-6 py-4 text-sm text-gray-700">{{ e.arca_env }}</td>
                                <td class="px-6 py-4 text-sm text-gray-700">{{ e.permite_guias_no_fiscales ? 'Si' : 'No' }}</td>
                                <td class="px-6 py-4">
                                    <img v-if="e.logo_url" :src="e.logo_url" class="h-10 w-auto object-contain border rounded" />
                                    <span v-else class="text-xs text-gray-400">—</span>
                                </td>
                                <td class="px-6 py-4 text-right text-sm">
                                    <SecondaryButton class="text-xs" @click.prevent="openEdit(e)">Editar</SecondaryButton>
                                    <button type="button" class="ml-2 text-xs text-red-600 hover:text-red-800" @click.prevent="confirmDelete(e)">Eliminar</button>
                                </td>
                            </tr>
                            <tr v-if="!empresas.length">
                                <td colspan="8" class="px-6 py-4 text-center text-sm text-gray-500">Sin empresas.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <DialogModal :show="editing" max-width="4xl" @close="editing = false">
            <template #title>Editar empresa</template>
            <template #content>
                <form class="grid grid-cols-1 sm:grid-cols-3 gap-2 text-sm" @submit.prevent="submitEdit">
                    <div class="sm:col-span-2">
                        <InputLabel value="Razon social" class="!text-xs" />
                        <TextInput v-model="editForm.razon_social" type="text" class="mt-0.5 block w-full text-sm py-1" required />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.razon_social" />
                    </div>
                    <div>
                        <InputLabel value="CUIT" class="!text-xs" />
                        <TextInput v-model="editForm.cuit" type="text" class="mt-0.5 block w-full text-sm py-1" required />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.cuit" />
                    </div>
                    <div class="sm:col-span-3">
                        <InputLabel value="Dirección" class="!text-xs" />
                        <TextInput v-model="editForm.direccion" type="text" maxlength="255" class="mt-0.5 block w-full text-sm py-1" placeholder="Domicilio de la empresa" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.direccion" />
                    </div>
                    <div>
                        <InputLabel value="CBU emisor FCE (22 dígitos)" class="!text-xs" />
                        <TextInput v-model="editForm.cbu_fce" type="text" inputmode="numeric" maxlength="22" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.cbu_fce" />
                    </div>
                    <div>
                        <InputLabel value="Alias bancario" class="!text-xs" />
                        <TextInput v-model="editForm.alias_bancario" type="text" maxlength="100" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.alias_bancario" />
                    </div>
                    <div>
                        <InputLabel value="Condicion IVA" class="!text-xs" />
                        <select v-model="editForm.condicion_iva_id" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm py-1">
                            <option value="">Seleccionar...</option>
                            <option v-for="c in condicionesIva" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                        </select>
                        <InputError class="mt-1 text-xs" :message="editForm.errors.condicion_iva_id" />
                    </div>
                    <div>
                        <InputLabel value="N.º de inscripción en Ingresos Brutos" class="!text-xs" />
                        <TextInput v-model="editForm.numero_inscripcion_ingresos_brutos" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.numero_inscripcion_ingresos_brutos" />
                    </div>
                    <div>
                        <InputLabel value="Fecha de inicio de actividades" class="!text-xs" />
                        <TextInput v-model="editForm.fecha_inicio_actividades" type="date" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.fecha_inicio_actividades" />
                    </div>
                    <div>
                        <InputLabel value="Moneda base" class="!text-xs" />
                        <select v-model="editForm.moneda_base" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm py-1">
                            <option value="ARS">ARS</option>
                            <option value="USD">USD</option>
                            <option value="EUR">EUR</option>
                            <option value="BRL">BRL</option>
                        </select>
                        <InputError class="mt-1 text-xs" :message="editForm.errors.moneda_base" />
                    </div>
                    <div>
                        <InputLabel value="PV default" class="!text-xs" />
                        <TextInput v-model="editForm.arca_pv_default" type="number" min="1" class="mt-0.5 block w-full text-sm py-1" required />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.arca_pv_default" />
                    </div>
                    <div>
                        <InputLabel value="Entorno ARCA" class="!text-xs" />
                        <select v-model="editForm.arca_env" class="mt-0.5 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm py-1">
                            <option value="homologacion">Homologacion</option>
                            <option value="produccion">Produccion</option>
                        </select>
                        <InputError class="mt-1 text-xs" :message="editForm.errors.arca_env" />
                    </div>
                    <div class="flex items-end pb-1">
                        <label class="flex items-center gap-2 text-xs text-gray-700">
                            <Checkbox v-model:checked="editForm.permite_guias_no_fiscales" />
                            Permite guias no fiscales
                        </label>
                    </div>
                    <div class="flex items-end pb-1">
                        <label class="flex items-center gap-2 text-xs text-gray-700">
                            <Checkbox v-model:checked="editForm.factura_sin_iva" />
                            Factura sin IVA
                        </label>
                    </div>

                    <div>
                        <InputLabel value="Telefono" class="!text-xs" />
                        <TextInput v-model="editForm.telefono" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.telefono" />
                    </div>
                    <div>
                        <InputLabel value="Email" class="!text-xs" />
                        <TextInput v-model="editForm.email" type="email" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.email" />
                    </div>

                    <div class="sm:col-span-3 grid grid-cols-1 sm:grid-cols-2 gap-2 rounded-md border border-gray-200 p-2">
                        <div class="sm:col-span-2 text-xs font-semibold text-gray-800">Destinatarios por tipo de documento</div>
                        <div>
                            <InputLabel value="Facturas" class="!text-xs" />
                            <TextInput v-model="editForm.emails_facturas" type="text" class="mt-0.5 block w-full text-sm py-1" placeholder="facturas@empresa.com; administracion@empresa.com" />
                            <InputError class="mt-1 text-xs" :message="editForm.errors.emails_facturas" />
                        </div>
                        <div>
                            <InputLabel value="Recibos" class="!text-xs" />
                            <TextInput v-model="editForm.emails_recibos" type="text" class="mt-0.5 block w-full text-sm py-1" />
                            <InputError class="mt-1 text-xs" :message="editForm.errors.emails_recibos" />
                        </div>
                        <div>
                            <InputLabel value="Hojas de ruta" class="!text-xs" />
                            <TextInput v-model="editForm.emails_hojas_ruta" type="text" class="mt-0.5 block w-full text-sm py-1" />
                            <InputError class="mt-1 text-xs" :message="editForm.errors.emails_hojas_ruta" />
                        </div>
                        <div>
                            <InputLabel value="Pre-recibos" class="!text-xs" />
                            <TextInput v-model="editForm.emails_pre_recibos" type="text" class="mt-0.5 block w-full text-sm py-1" />
                            <InputError class="mt-1 text-xs" :message="editForm.errors.emails_pre_recibos" />
                        </div>
                        <p class="sm:col-span-2 text-[11px] text-gray-500">Varios destinatarios separados por coma o punto y coma. Si se configura este campo, reemplaza al destinatario habitual de ese documento.</p>
                    </div>
                    <div>
                        <InputLabel value="WhatsApp" class="!text-xs" />
                        <TextInput v-model="editForm.whatsapp" type="text" class="mt-0.5 block w-full text-sm py-1" />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.whatsapp" />
                    </div>

                    <div class="sm:col-span-3">
                        <InputLabel value="Sitio web" class="!text-xs" />
                        <TextInput v-model="editForm.sitio_web" type="url" class="mt-0.5 block w-full text-sm py-1" placeholder="https://..." />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.sitio_web" />
                    </div>

                    <div>
                        <InputLabel value="Instagram" class="!text-xs" />
                        <TextInput v-model="editForm.instagram_url" type="url" class="mt-0.5 block w-full text-sm py-1" placeholder="https://..." />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.instagram_url" />
                    </div>
                    <div>
                        <InputLabel value="Facebook" class="!text-xs" />
                        <TextInput v-model="editForm.facebook_url" type="url" class="mt-0.5 block w-full text-sm py-1" placeholder="https://..." />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.facebook_url" />
                    </div>
                    <div>
                        <InputLabel value="LinkedIn" class="!text-xs" />
                        <TextInput v-model="editForm.linkedin_url" type="url" class="mt-0.5 block w-full text-sm py-1" placeholder="https://..." />
                        <InputError class="mt-1 text-xs" :message="editForm.errors.linkedin_url" />
                    </div>

                    <div class="sm:col-span-3 flex items-center gap-3">
                        <div class="flex-1">
                            <InputLabel value="Logo" class="!text-xs" />
                            <input type="file" accept="image/*" class="mt-0.5 block w-full text-xs text-gray-500 file:mr-3 file:py-1 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @change="onEditLogoChange" />
                            <InputError class="mt-1 text-xs" :message="editForm.errors.logo" />
                        </div>
                        <img v-if="editLogoPreview" :src="editLogoPreview" class="h-12 w-auto object-contain border rounded" />
                        <img v-else-if="editLogoOriginal" :src="editLogoOriginal" class="h-12 w-auto object-contain border rounded" />
                    </div>
                </form>
            </template>
            <template #footer>
                <SecondaryButton @click="editing = false">Cancelar</SecondaryButton>
                <PrimaryButton class="ms-3" :disabled="editForm.processing" @click="submitEdit">Guardar</PrimaryButton>
            </template>
        </DialogModal>
    </AppLayout>
</template>
