<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackLink from '@/Components/BackLink.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import DialogModal from '@/Components/DialogModal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    hoja: Object,
    vehiculos: Array,
    zonas: Array,
    choferes: Array,
});

const page = usePage();
const flashSuccessValue = computed(() => page.props.tt?.flash?.success || page.props.flash?.success || null);
const flashSuccess = ref(null);
let flashSuccessTimer = null;
watch(flashSuccessValue, (message) => {
    flashSuccess.value = message;
    if (flashSuccessTimer) clearTimeout(flashSuccessTimer);
    if (message) flashSuccessTimer = setTimeout(() => { flashSuccess.value = null; }, 4000);
}, { immediate: true });
onBeforeUnmount(() => {
    if (flashSuccessTimer) clearTimeout(flashSuccessTimer);
});
const hojaResumen = computed(() => page.props.tt?.flash?.hoja_resumen || page.props.flash?.hoja_resumen || page.props.tt?.hojaResumen || null);

const closeForm = useForm({ confirm: true });

const cerrar = () => {
    const mensaje = props.hoja.estado === 'cerrada'
        ? 'Se buscarán cobranzas de esta hoja que todavía no tengan pre-recibo. Los pre-recibos existentes no se duplicarán. ¿Continuar?'
        : '¿Cerrar la hoja de ruta y generar los pre-recibos de las cobranzas?';
    if (!confirm(mensaje)) return;
    closeForm.post(route('operacion.repartos.hojas.cerrar', props.hoja.id));
};

const setEntrega = (itemId, estado) => {
    useForm({ estado_entrega: estado }).put(route('operacion.repartos.hojas.items.update', [props.hoja.id, itemId]), { preserveScroll: true });
};

const setOrden = (itemId, orden) => {
    useForm({ orden }).put(route('operacion.repartos.hojas.items.update', [props.hoja.id, itemId]), { preserveScroll: true });
};

const setObs = (itemId, observacion_operador) => {
    useForm({ observacion_operador }).put(route('operacion.repartos.hojas.items.update', [props.hoja.id, itemId]), { preserveScroll: true });
};

const deliveryForm = useForm({
    estado_entrega: 'entregado',
    recibe_nombre: '',
    recibe_dni: '',
    email_contacto: '',
    observacion_operador: '',
    firma_recibo: '',
    forma_pago: 'cuenta_corriente',
    importe_cobrado: '',
    foto_comprobante_pago: null,
    foto_remito_firmado: null,
});
const deliveryItem = ref(null);
const showDelivery = ref(false);

const openDelivery = (item) => {
    deliveryItem.value = item;
    deliveryForm.estado_entrega = item.estado_entrega || 'entregado';
    deliveryForm.recibe_nombre = item.recibe_nombre || '';
    deliveryForm.recibe_dni = item.recibe_dni || '';
    deliveryForm.email_contacto = item.entrega_cuenta?.email || '';
    deliveryForm.observacion_operador = item.observacion_operador || '';
    deliveryForm.firma_recibo = '';
    deliveryForm.forma_pago = item.forma_pago || 'cuenta_corriente';
    deliveryForm.importe_cobrado = item.importe_cobrado || '';
    deliveryForm.foto_comprobante_pago = null;
    deliveryForm.foto_remito_firmado = null;
    deliveryForm.clearErrors();
    showDelivery.value = true;
};

const canvasRef = ref(null);
const isDrawing = ref(false);

const startDrawing = (e) => {
    const canvas = canvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    const rect = canvas.getBoundingClientRect();
    const x = (e.clientX || e.touches?.[0]?.clientX || 0) - rect.left;
    const y = (e.clientY || e.touches?.[0]?.clientY || 0) - rect.top;
    ctx.beginPath();
    ctx.moveTo(x, y);
    isDrawing.value = true;
};

const draw = (e) => {
    if (!isDrawing.value) return;
    const canvas = canvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    const rect = canvas.getBoundingClientRect();
    const x = (e.clientX || e.touches?.[0]?.clientX || 0) - rect.left;
    const y = (e.clientY || e.touches?.[0]?.clientY || 0) - rect.top;
    ctx.lineWidth = 2;
    ctx.lineCap = 'round';
    ctx.strokeStyle = '#000';
    ctx.lineTo(x, y);
    ctx.stroke();
};

const stopDrawing = () => {
    isDrawing.value = false;
};

const clearCanvas = () => {
    const canvas = canvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    deliveryForm.firma_recibo = '';
};

const saveSignature = () => {
    const canvas = canvasRef.value;
    if (!canvas) return;
    deliveryForm.firma_recibo = canvas.toDataURL('image/png');
};

const submitDelivery = () => {
    saveSignature();
    deliveryForm.put(route('operacion.repartos.hojas.items.update', [props.hoja.id, deliveryItem.value.id]), {
        preserveScroll: true,
        onSuccess: () => {
            showDelivery.value = false;
        },
    });
};

const stats = computed(() => {
    const items = props.hoja.items || [];
    const total = items.reduce((acc, it) => acc + Number(it.comprobante?.total || 0), 0);
    const entregados = items.filter((it) => it.estado_entrega === 'entregado' || it.estado_entrega === 'entregado_con_diferencia').length;
    const noEntregados = items.filter((it) => it.estado_entrega === 'no_entregado').length;
    const pendientes = items.filter((it) => it.estado_entrega === 'pendiente').length;
    return { total: total.toFixed(2), entregados, noEntregados, pendientes, count: items.length };
});

const estadoEntregaLabel = (estado) => ({
    pendiente: 'En reparto',
    entregado: 'Entregado',
    entregado_con_diferencia: 'Entregado con diferencia',
    no_entregado: 'No entregado',
}[estado] || estado || '-');

const vehiculoLabel = computed(() => {
    if (!props.hoja.vehiculo) return null;
    const v = props.hoja.vehiculo;
    return `${v.patente}${v.marca ? ' - ' + v.marca : ''}${v.modelo ? ' ' + v.modelo : ''}`;
});

const formatFechaHora = (value) => {
    if (!value) return '-';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return String(value).replace('T', ' ').slice(0, 16);
    return `${date.toLocaleDateString('es-AR')} ${date.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' })}`;
};

const numeroComprobante = (comprobante) => {
    if (!comprobante) return '-';
    if (comprobante.arca_punto_venta && comprobante.arca_numero) {
        return `${String(parseInt(comprobante.arca_punto_venta, 10)).padStart(4, '0')}-${String(comprobante.arca_numero).padStart(8, '0')}`;
    }
    const numero = comprobante.numero_interno || comprobante.id;
    return comprobante.tipo === 'guia_envio' ? `Guía #${numero}` : `#${numero}`;
};

const remitos = (item) => (item.comprobante?.pedidos || [])
    .map((pedido) => String(pedido.remito_numero || '').trim())
    .filter(Boolean)
    .join(', ') || '-';

const formaPagoLabel = (item) => ({
    cuenta_corriente: 'Cta. cte.',
    efectivo: 'Efectivo',
    cheque: 'Cheque',
    cheque_propio: 'Cheque',
    cheque_tercero: 'Cheque',
    transferencia: 'Transferencia',
    varias: 'Varias',
}[item.forma_pago || item.cobro_medio] || item.forma_pago || item.cobro_medio || '-');
</script>

<template>
    <AppLayout :title="`Operacion / Hoja #${hoja.id}`">
        <Head :title="`Operacion / Hoja #${hoja.id}`" />

        <template #header>
            <div class="flex items-center justify-between gap-4">
                <div>
                    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Operacion / Hoja #{{ hoja.id }}</h2>
                    <div class="mt-1 text-sm text-gray-600">
                        Creada: {{ formatFechaHora(hoja.created_at) }}
                        · {{ hoja.deposito?.nombre || '-' }}
                        · Estado: {{ hoja.estado }}
                        <template v-if="hoja.chofer"> · Chofer: {{ hoja.chofer.name }}</template>
                        <template v-if="vehiculoLabel"> · Vehiculo: {{ vehiculoLabel }}</template>
                        <template v-if="hoja.zona"> · Zona: {{ hoja.zona.nombre }}</template>
                        <div v-if="hoja.observacion_reparto" class="mt-2 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                            Obs. reparto: {{ hoja.observacion_reparto }}
                        </div>
                    </div>
                </div>
                <div class="flex shrink-0 items-center gap-1 whitespace-nowrap">
                    <BackLink class="inline-flex">
                        <SecondaryButton class="!px-2 !py-1 !text-xs">Volver</SecondaryButton>
                    </BackLink>
                    <a :href="route('operacion.repartos.hojas.print', hoja.id)" target="_blank" rel="noopener" class="inline-flex">
                        <SecondaryButton class="!px-2 !py-1 !text-xs">Imprimir</SecondaryButton>
                    </a>
                    <PrimaryButton class="!px-2 !py-1 !text-xs" :disabled="closeForm.processing" @click.prevent="cerrar">
                        {{ closeForm.processing ? 'Procesando...' : (hoja.estado !== 'cerrada' ? 'Cerrar hoja' : 'Generar pre-recibos faltantes') }}
                    </PrimaryButton>
                </div>
            </div>
        </template>

        <div class="max-w-7xl mx-auto py-4 sm:px-6 lg:px-8">
            <div v-if="flashSuccess" class="bg-green-50 border border-green-200 text-green-900 px-4 py-3 rounded mb-3">
                {{ flashSuccess }}
            </div>
            <div v-if="hojaResumen" class="bg-indigo-50 border border-indigo-200 rounded-lg p-4 mb-3">
                <h4 class="text-sm font-semibold text-indigo-900">Resumen — Hoja #{{ hojaResumen.hoja_id }} creada</h4>
                <div class="mt-2 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                    <div><div class="text-xs text-gray-500">Comprobantes</div><div class="font-medium text-gray-900">{{ hojaResumen.cantidad }}</div></div>
                    <div><div class="text-xs text-gray-500">Total</div><div class="font-medium text-gray-900">ARS {{ Number(hojaResumen.total || 0).toLocaleString('es-AR', {minimumFractionDigits:2, maximumFractionDigits:2}) }}</div></div>
                    <div><div class="text-xs text-gray-500">Fecha y hora</div><div class="font-medium text-gray-900">{{ hojaResumen.fecha }}</div></div>
                    <div><div class="text-xs text-gray-500">IDs</div><div class="font-mono text-xs text-gray-700">{{ (hojaResumen.ids || []).join(', ') }}</div></div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg p-2 mb-3">
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                    <div class="bg-gray-50 rounded p-1.5">
                        <div class="text-[10px] text-gray-500">Items</div>
                        <div class="text-xs font-medium text-gray-900">{{ stats.count }}</div>
                    </div>
                    <div class="bg-gray-50 rounded p-1.5">
                        <div class="text-[10px] text-gray-500">En reparto</div>
                        <div class="text-xs font-medium text-gray-900">{{ stats.pendientes }}</div>
                    </div>
                    <div class="bg-gray-50 rounded p-1.5">
                        <div class="text-[10px] text-gray-500">Entregados</div>
                        <div class="text-xs font-medium text-gray-900">{{ stats.entregados }}</div>
                    </div>
                    <div class="bg-gray-50 rounded p-1.5">
                        <div class="text-[10px] text-gray-500">Total</div>
                        <div class="text-xs font-medium text-gray-900">{{ hoja.items?.[0]?.comprobante?.moneda || 'ARS' }} {{ stats.total }}</div>
                    </div>
                </div>
            </div>

            <div class="bg-white shadow sm:rounded-lg overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-[11px]">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Orden</th>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Entrega</th>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Factura / guía</th>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Remitos</th>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Forma de pago</th>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Estado</th>
                                <th class="px-2 py-1.5 text-left text-[11px] font-medium text-gray-500 uppercase tracking-wider">Obs</th>
                                <th class="px-2 py-1.5 text-right text-[11px] font-medium text-gray-500 uppercase tracking-wider">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <tr v-for="it in hoja.items" :key="it.id" class="hover:bg-gray-50">
                                <td class="px-2 py-1 whitespace-nowrap text-[11px] font-mono text-gray-900">{{ it.orden }}</td>
                                <td class="px-2 py-1 text-xs text-gray-700">
                                    <div class="font-medium text-gray-900">{{ it.entrega_cuenta?.tercero?.razon_social || '-' }}</div>
                                    <div class="text-xs text-gray-500">{{ it.entrega_cuenta?.direccion_entrega || it.direccion || it.entrega_cuenta?.direccion || '' }}<template v-if="!it.entrega_cuenta?.direccion_entrega && (it.localidad || it.entrega_cuenta?.localidad)"> · {{ it.localidad || it.entrega_cuenta?.localidad }}</template></div>
                                    <div v-if="it.telefono || it.entrega_cuenta?.telefono" class="text-xs text-gray-500">Tel. {{ it.telefono || it.entrega_cuenta?.telefono }}</div>
                                </td>
                                <td class="px-2 py-1 whitespace-nowrap text-xs font-mono text-gray-700">{{ numeroComprobante(it.comprobante) }}</td>
                                <td class="px-2 py-1 text-xs text-gray-700">{{ remitos(it) }}</td>
                                <td class="px-2 py-1 whitespace-nowrap text-xs text-gray-700">{{ formaPagoLabel(it) }}</td>
                                <td class="px-2 py-1 text-xs text-gray-700">
                                    <span class="inline-block rounded-full px-2 py-0.5 text-xs font-medium"
                                        :class="{
                                            'bg-yellow-100 text-yellow-800': it.estado_entrega === 'pendiente',
                                            'bg-green-100 text-green-800': it.estado_entrega === 'entregado',
                                            'bg-blue-100 text-blue-800': it.estado_entrega === 'entregado_con_diferencia',
                                            'bg-red-100 text-red-800': it.estado_entrega === 'no_entregado',
                                        }"
                                    >{{ estadoEntregaLabel(it.estado_entrega) }}</span>
                                    <div v-if="it.estado_entrega === 'entregado' || it.estado_entrega === 'entregado_con_diferencia'" class="mt-2 space-y-1">
                                        <div v-if="it.recibe_nombre" class="text-xs text-gray-600">Recibe: {{ it.recibe_nombre }} (DNI: {{ it.recibe_dni || '-' }})</div>
                                        <div v-if="it.fecha_entrega" class="text-xs text-gray-400">Entrega: {{ it.fecha_entrega }}</div>
                                        <div v-if="it.forma_pago" class="text-xs text-gray-600">Pago: {{ it.forma_pago }} <template v-if="it.importe_cobrado">- ${{ it.importe_cobrado }}</template></div>
                                        <div v-if="it.foto_comprobante_pago" class="mt-1">
                                            <a :href="'/storage/' + it.foto_comprobante_pago" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-800 underline">Ver comprobante de pago</a>
                                        </div>
                                        <div v-if="it.foto_remito_firmado" class="mt-1">
                                            <a :href="'/storage/' + it.foto_remito_firmado" target="_blank" class="text-xs text-indigo-600 hover:text-indigo-800 underline">Ver remito firmado</a>
                                        </div>
                                        <div v-if="it.firma_recibo" class="mt-1">
                                            <img :src="it.firma_recibo" alt="Firma" class="h-12 border border-gray-200 rounded" />
                                        </div>
                                    </div>
                                </td>
                                <td class="px-2 py-1 text-xs text-gray-700">
                                    <TextInput
                                        :disabled="hoja.estado === 'cerrada'"
                                        :model-value="it.observacion_operador || ''"
                                        type="text"
                                        class="block w-full !py-1 text-xs"
                                        placeholder="(opcional)"
                                        @change="setObs(it.id, $event.target.value)"
                                    />
                                </td>
                                <td class="px-2 py-1 whitespace-nowrap text-right text-xs">
                                    <div class="flex justify-end gap-1 flex-nowrap">
                                        <TextInput
                                            v-if="hoja.estado !== 'cerrada'"
                                            :model-value="it.orden"
                                            type="number"
                                            min="1"
                                            class="w-14 !px-1 !py-1 text-[10px]"
                                            @change="setOrden(it.id, parseInt($event.target.value, 10))"
                                        />
                                        <SecondaryButton class="!px-1.5 !py-1 !text-[10px]" v-if="hoja.estado !== 'cerrada'" @click.prevent="openDelivery(it)">
                                            {{ it.estado_entrega === 'entregado' || it.estado_entrega === 'entregado_con_diferencia' ? 'Editar' : 'Entregar' }}
                                        </SecondaryButton>
                                        <SecondaryButton class="!px-1.5 !py-1 !text-[10px]" v-if="hoja.estado !== 'cerrada'" @click.prevent="setEntrega(it.id, 'no_entregado')">No entregado</SecondaryButton>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!hoja.items?.length">
                                <td colspan="8" class="px-6 py-4 text-center text-sm text-gray-500">Sin items.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <DialogModal :show="showDelivery" @close="showDelivery = false">
            <template #title>Registrar entrega</template>
            <template #content>
                <div class="space-y-4">
                    <div>
                        <InputLabel value="Estado" />
                        <select v-model="deliveryForm.estado_entrega" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="entregado">Entregado</option>
                            <option value="entregado_con_diferencia">Entregado con diferencia</option>
                            <option value="no_entregado">No entregado</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Email del destinatario" />
                        <div v-if="deliveryItem?.entrega_cuenta?.email" class="flex items-center gap-2 text-sm">
                            <span class="text-gray-900">{{ deliveryItem.entrega_cuenta.email }}</span>
                            <span class="inline-flex items-center rounded-full bg-yellow-100 px-2 py-0.5 text-xs font-medium text-yellow-800">Verificar</span>
                        </div>
                        <div v-else class="rounded-lg bg-blue-50 border border-blue-200 p-3 text-sm text-blue-800">
                            Solicitar email al cliente
                        </div>
                        <TextInput v-model="deliveryForm.email_contacto" type="email" class="mt-2 block w-full" placeholder="Email de contacto (opcional)" />
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Recibe nombre" />
                        <TextInput v-model="deliveryForm.recibe_nombre" type="text" class="mt-1 block w-full" />
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Recibe DNI" />
                        <TextInput v-model="deliveryForm.recibe_dni" type="text" class="mt-1 block w-full" />
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Forma de pago" />
                        <select v-model="deliveryForm.forma_pago" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">Seleccionar...</option>
                            <option value="efectivo">Efectivo</option>
                            <option value="transferencia">Transferencia</option>
                            <option value="cheque">Cheque</option>
                            <option value="cuenta_corriente">Cuenta corriente</option>
                        </select>
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Importe cobrado" />
                        <TextInput v-model="deliveryForm.importe_cobrado" type="number" step="0.01" min="0" class="mt-1 block w-full" placeholder="0.00" />
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Foto comprobante de pago" />
                        <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @input="deliveryForm.foto_comprobante_pago = $event.target.files[0]" />
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Foto remito firmado" />
                        <input type="file" accept="image/*" class="mt-1 block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" @input="deliveryForm.foto_remito_firmado = $event.target.files[0]" />
                    </div>
                    <div>
                        <InputLabel value="Observacion" />
                        <textarea v-model="deliveryForm.observacion_operador" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" rows="2"></textarea>
                    </div>
                    <div v-if="deliveryForm.estado_entrega === 'entregado' || deliveryForm.estado_entrega === 'entregado_con_diferencia'">
                        <InputLabel value="Firma digital" />
                        <div class="mt-1 border border-gray-300 rounded-md overflow-hidden">
                            <canvas
                                ref="canvasRef"
                                width="400"
                                height="150"
                                class="w-full touch-none"
                                style="height: 150px;"
                                @mousedown="startDrawing"
                                @mousemove="draw"
                                @mouseup="stopDrawing"
                                @mouseleave="stopDrawing"
                                @touchstart.prevent="startDrawing"
                                @touchmove.prevent="draw"
                                @touchend="stopDrawing"
                            />
                        </div>
                        <SecondaryButton class="mt-2 text-xs" @click="clearCanvas">Limpiar</SecondaryButton>
                    </div>
                </div>
            </template>
            <template #footer>
                <SecondaryButton @click="showDelivery = false">Cancelar</SecondaryButton>
                <PrimaryButton :disabled="deliveryForm.processing" @click="submitDelivery">Guardar</PrimaryButton>
            </template>
        </DialogModal>
    </AppLayout>
</template>
