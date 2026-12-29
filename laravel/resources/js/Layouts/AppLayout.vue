<script setup>
import { ref, onMounted, onUnmounted } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import ApplicationMark from '@/Components/ApplicationMark.vue';
import Banner from '@/Components/Banner.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';

defineProps({
    title: String,
});

const showingNavigationDropdown = ref(false);

const logout = () => {
    router.post(route('logout'));
};

const switchEmpresa = (empresaId) => {
    router.post(route('admin.current-empresa.update'), { empresa_id: empresaId }, { preserveScroll: true });
};

const showPwaUpdate = ref(false);
const onPwaUpdate = () => { showPwaUpdate.value = true; };
onMounted(() => window.addEventListener('pwa:update-available', onPwaUpdate));
onUnmounted(() => window.removeEventListener('pwa:update-available', onPwaUpdate));
const applyPwaUpdate = () => {
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.getRegistration().then((reg) => {
            if (reg?.waiting) reg.waiting.postMessage({ type: 'SKIP_WAITING' });
            else window.location.reload();
        });
    } else {
        window.location.reload();
    }
};
</script>

<template>
    <div>
        <Head :title="title" />

        <Banner />
        <div v-if="showPwaUpdate" class="fixed bottom-0 inset-x-0 z-50 flex items-center justify-between gap-4 bg-indigo-600 text-white px-4 py-3 shadow-lg">
            <span class="text-sm font-medium">Nueva versión disponible.</span>
            <button type="button" class="shrink-0 rounded-md bg-white text-indigo-700 px-3 py-1.5 text-sm font-semibold shadow hover:bg-indigo-50" @click="applyPwaUpdate">Actualizar ahora</button>
        </div>

        <div class="min-h-screen bg-gray-100">
            <nav class="bg-white border-b border-gray-100">
                <!-- Primary Navigation Menu -->
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="flex justify-between h-16">
                        <div class="flex">
                            <!-- Logo -->
                            <div class="shrink-0 flex items-center">
                                <Link :href="route('dashboard')">
                                    <ApplicationMark class="block h-9 w-auto" />
                                </Link>
                            </div>

                            <!-- Navigation Links -->
                            <div class="hidden space-x-8 sm:-my-px sm:ms-10 sm:flex">
                                <div v-if="($page.props.tt?.roles || []).includes('admin')" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="56">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('dashboard') || route().current('admin.terceros.*') || route().current('admin.depositos.*') || route().current('admin.vehiculos.*') || route().current('admin.tarifas.*') || route().current('admin.cotizaciones.*') || route().current('admin.choferes.*') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Inicio
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('dashboard')">Pagina Principal</DropdownLink>
                                            <DropdownLink :href="route('admin.terceros.index')">Clientes/Proveedores</DropdownLink>
                                            <DropdownLink :href="route('admin.empleados.index')">Empleados</DropdownLink>
                                            <DropdownLink :href="route('admin.depositos.index')">Depositos</DropdownLink>
                                            <DropdownLink :href="route('admin.vehiculos.index')">
                                                Vehiculos
                                                <span v-if="$page.props.tt?.alertasVehiculosCount > 0" class="ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs font-bold leading-none text-white bg-red-500 rounded-full">{{ $page.props.tt.alertasVehiculosCount }}</span>
                                            </DropdownLink>
                                            <DropdownLink :href="route('admin.tarifas.index')">Tarifas</DropdownLink>
                                            <DropdownLink :href="route('admin.cotizaciones.index')">Monedas</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <div v-if="($page.props.tt?.roles || []).some((r) => ['operaciones', 'admin', 'facturacion'].includes(r))" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="56">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('operacion.manifiestos.*') || route().current('admin.reportes.seguro') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Control pedidos
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('operacion.manifiestos.index')">Recepcion viajes</DropdownLink>
                                            <DropdownLink :href="route('admin.reportes.seguro')">Informe seguro</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <div v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="56">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('facturacion.*') || route().current('operacion.comprobantes.*') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Facturacion
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('facturacion.manifiestos.index')">Recepcion viajes</DropdownLink>
                                            <DropdownLink :href="route('facturacion.carga-directa.create')">Factura</DropdownLink>
                                            <DropdownLink :href="route('operacion.comprobantes.index')">Comprobantes</DropdownLink>
                                            <DropdownLink :href="route('facturacion.manual.create')">Cargas manuales</DropdownLink>
                                            <DropdownLink :href="route('facturacion.importar.index')">Importar facturas</DropdownLink>
                                            <hr class="my-1 border-gray-200" />
                                            <DropdownLink :href="route('facturacion.cotizaciones.pedido.create')">Cotizaciones - Pedido</DropdownLink>
                                            <DropdownLink :href="route('facturacion.cotizaciones.pendientes')">
                                                Cotizaciones - Cotizar
                                                <span v-if="$page.props.tt?.cotizacionesPendientesCount > 0" class="ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs font-bold leading-none text-white bg-red-500 rounded-full">{{ $page.props.tt.cotizacionesPendientesCount }}</span>
                                            </DropdownLink>
                                            <DropdownLink :href="route('facturacion.cotizaciones.consultas')">Cotizaciones - Consultas</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <div v-if="($page.props.tt?.roles || []).some((r) => ['operaciones', 'facturacion', 'admin'].includes(r))" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="40">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('operacion.repartos.*') || route().current('operacion.fletes.*') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Repartos
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('operacion.repartos.hojas.index')">Hojas de Ruta</DropdownLink>
                                            <DropdownLink :href="route('operacion.resumen-fletes')">Resumen fletes</DropdownLink>
                                            <DropdownLink :href="route('operacion.fletes.index')">Fletes</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <NavLink
                                    v-if="($page.props.tt?.roles || []).includes('chofer')"
                                    :href="route('repartidor.index')"
                                    :active="route().current('repartidor.*')"
                                >
                                    Repartidor
                                </NavLink>

                                <div v-if="($page.props.tt?.roles || []).some((r) => ['cobranzas', 'cobranzas_admin', 'cobrador', 'admin'].includes(r))" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="48">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('cobranzas.*') || route().current('compras.ingresos.*') || route().current('admin.cheques.*') || route().current('finanzas.libro-*') || route().current('finanzas.balance*') || route().current('finanzas.contrarreembolsos.*') || route().current('finanzas.facturacion-por-cliente.*') || route().current('finanzas.movimientos-bancarios.*') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Finanzas
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('cobranzas.pre-recibos.index')">Pre-recibos</DropdownLink>
                                            <DropdownLink :href="route('cobranzas.recibos.index')">Recibos</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.contrarreembolsos.index')">Contrarreembolsos</DropdownLink>
                                            <DropdownLink :href="route('cobranzas.cierre.index')">Cierre</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('cobranzas.resumen-arca')">Resumen ARCA</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('compras.ingresos.index')">Ingresos varios</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.egresos.index')">Egresos varios</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.pasivos.index')">Pasivos pendientes</DropdownLink>
                                             <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.movimientos-bancarios.index')">Movimientos bancarios</DropdownLink>
                                             <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.facturacion-por-cliente.index')">Facturación por cliente</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('admin.cheques.index')">Cheques</DropdownLink>
                                            <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('cobranzas.ctacte.index')">Cta. Cte. clientes</DropdownLink>
                                             <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('admin.reportes.estadisticas')">Estadisticas</DropdownLink>
                                             <hr class="my-1 border-gray-200" />
                                             <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.libro-diario')">Libro Diario</DropdownLink>
                                             <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.libro-mayor')">Libro Mayor</DropdownLink>
                                             <DropdownLink v-if="($page.props.tt?.roles || []).includes('admin')" :href="route('finanzas.balance')">Balance</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <div v-if="($page.props.tt?.roles || []).includes('admin')" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="56">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('compras.*') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Compras
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('compras.proveedores.comprobantes.index')">Comprobantes</DropdownLink>
                                            <DropdownLink :href="route('compras.proveedores.ctacte.index')">Cuenta Corriente</DropdownLink>
                                            <DropdownLink :href="route('compras.importar.index')">Importar</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>

                                <div v-if="($page.props.tt?.roles || []).includes('admin')" class="hidden sm:flex sm:items-center">
                                    <Dropdown align="left" width="40">
                                        <template #trigger>
                                            <button type="button" class="inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium leading-5 transition duration-150 ease-in-out" :class="route().current('admin.users.*') || route().current('admin.empresas.*') || route().current('admin.bancos.*') || route().current('admin.plan-cuentas.*') || route().current('admin.reparto.*') || route().current('admin.blanqueo.*') || route().current('admin.correo.*') ? 'border-indigo-400 text-gray-900 focus:outline-none focus:border-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 focus:outline-none focus:text-gray-700 focus:border-gray-300'">
                                                Configuracion
                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </template>

                                        <template #content>
                                            <DropdownLink :href="route('admin.reparto.mapa.index')">Mapa reparto</DropdownLink>
                                            <DropdownLink :href="route('admin.users.index')">Usuarios</DropdownLink>
                                            <DropdownLink :href="route('admin.empresas.index')">Empresas</DropdownLink>
                                            <DropdownLink :href="route('admin.bancos.index')">Bancos</DropdownLink>
                                            <DropdownLink :href="route('admin.plan-cuentas.index')">Plan de Cuentas</DropdownLink>
                                            <DropdownLink :href="route('admin.arca.index')">ARCA</DropdownLink>
                                            <DropdownLink :href="route('admin.correo.index')">Correo electrónico</DropdownLink>
                                            <hr class="my-1 border-gray-200" />
                                            <DropdownLink :href="route('admin.blanqueo.ventas')" class="!text-red-600">Blanqueo Ventas</DropdownLink>
                                            <DropdownLink :href="route('admin.blanqueo.compras')" class="!text-red-600">Blanqueo Compras</DropdownLink>
                                            <DropdownLink :href="route('admin.blanqueo.manifiestos')" class="!text-red-600">Blanqueo Manifiestos</DropdownLink>
                                        </template>
                                    </Dropdown>
                                </div>
                            </div>
                        </div>

                        <div class="hidden sm:flex sm:items-center sm:ms-6">
                            <!-- Settings Dropdown -->
                            <div class="ms-3 relative">
                                <Dropdown align="right" width="48">
                                    <template #trigger>
                                        <button v-if="$page.props.jetstream.managesProfilePhotos" class="flex text-sm border-2 border-transparent rounded-full focus:outline-none focus:border-gray-300 transition">
                                            <img class="size-8 rounded-full object-cover" :src="$page.props.auth.user.profile_photo_url" :alt="$page.props.auth.user.name">
                                        </button>

                                        <span v-else class="inline-flex rounded-md">
                                            <button type="button" class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none focus:bg-gray-50 active:bg-gray-50 transition ease-in-out duration-150">
                                                {{ $page.props.auth.user.name }}

                                                <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </span>
                                    </template>

                                    <template #content>
                                        <!-- Account Management -->
                                        <div class="block px-4 py-2 text-xs text-gray-400">
                                            Cuenta
                                        </div>

                                        <DropdownLink :href="route('profile.show')">
                                            Perfil
                                        </DropdownLink>

                                        <DropdownLink v-if="$page.props.jetstream.hasApiFeatures" :href="route('api-tokens.index')">
                                            API Tokens
                                        </DropdownLink>

                                        <div class="border-t border-gray-200" />

                                        <!-- Authentication -->
                                        <form @submit.prevent="logout">
                                            <DropdownLink as="button">
                                                Cerrar sesion
                                            </DropdownLink>
                                        </form>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Hamburger -->
                        <div class="-me-2 flex items-center sm:hidden">
                            <button class="inline-flex items-center justify-center p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-500 transition duration-150 ease-in-out" @click="showingNavigationDropdown = ! showingNavigationDropdown">
                                <svg
                                    class="size-6"
                                    stroke="currentColor"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        :class="{'hidden': showingNavigationDropdown, 'inline-flex': ! showingNavigationDropdown }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{'hidden': ! showingNavigationDropdown, 'inline-flex': showingNavigationDropdown }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Responsive Navigation Menu -->
                <div :class="{'block': showingNavigationDropdown, 'hidden': ! showingNavigationDropdown}" class="sm:hidden">
                    <div class="pt-2 pb-3 space-y-1">
                        <div v-if="($page.props.tt?.roles || []).includes('admin')" class="px-4 pt-3 text-xs uppercase tracking-wider text-gray-400">
                            Inicio
                        </div>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('dashboard')"
                            :active="route().current('dashboard')"
                        >
                            Pagina Principal
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.terceros.index')"
                            :active="route().current('admin.terceros.*')"
                        >
                            Clientes/Proveedores
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.empleados.index')"
                            :active="route().current('admin.empleados.*')"
                        >
                            Empleados
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.depositos.index')"
                            :active="route().current('admin.depositos.*')"
                        >
                            Depositos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.vehiculos.index')"
                            :active="route().current('admin.vehiculos.*')"
                        >
                            Vehiculos
                            <span v-if="$page.props.tt?.alertasVehiculosCount > 0" class="ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs font-bold leading-none text-white bg-red-500 rounded-full">{{ $page.props.tt.alertasVehiculosCount }}</span>
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.tarifas.index')"
                            :active="route().current('admin.tarifas.*')"
                        >
                            Tarifas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.cotizaciones.index')"
                            :active="route().current('admin.cotizaciones.*')"
                        >
                            Monedas
                        </ResponsiveNavLink>

                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['operaciones', 'admin', 'facturacion'].includes(r))"
                            :href="route('operacion.manifiestos.index')"
                            :active="route().current('operacion.manifiestos.*') || route().current('admin.reportes.seguro')"
                        >
                            Control pedidos
                        </ResponsiveNavLink>

                        <div v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))" class="px-4 pt-3 text-xs uppercase tracking-wider text-gray-400">
                            Facturacion
                        </div>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.manifiestos.index')"
                            :active="route().current('facturacion.manifiestos.*')"
                        >
                            Recepcion viajes
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.carga-directa.create')"
                            :active="route().current('facturacion.carga-directa.*')"
                        >
                            Factura
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('operacion.comprobantes.index')"
                            :active="route().current('operacion.comprobantes.*')"
                        >
                            Comprobantes
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.manual.create')"
                            :active="route().current('facturacion.manual.*')"
                        >
                            Cargas manuales
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.importar.index')"
                            :active="route().current('facturacion.importar.*')"
                        >
                            Importar facturas
                        </ResponsiveNavLink>
                        <div class="px-4 pt-2 text-xs text-gray-400 pl-8">
                            — Cotizaciones —
                        </div>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.cotizaciones.pedido.create')"
                            :active="route().current('facturacion.cotizaciones.pedido.*')"
                        >
                            Pedido
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.cotizaciones.pendientes')"
                            :active="route().current('facturacion.cotizaciones.pendientes')"
                        >
                            Cotizar
                            <span v-if="$page.props.tt?.cotizacionesPendientesCount > 0" class="ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs font-bold leading-none text-white bg-red-500 rounded-full">{{ $page.props.tt.cotizacionesPendientesCount }}</span>
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['facturacion', 'admin'].includes(r))"
                            :href="route('facturacion.cotizaciones.consultas')"
                            :active="route().current('facturacion.cotizaciones.consultas')"
                        >
                            Consultas
                        </ResponsiveNavLink>

                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('operaciones')"
                            :href="route('operacion.repartos.hojas.index')"
                            :active="route().current('operacion.repartos.*')"
                        >
                            Hojas de Ruta
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['operaciones', 'facturacion', 'admin'].includes(r))"
                            :href="route('operacion.resumen-fletes')"
                            :active="route().current('operacion.resumen-fletes')"
                        >
                            Resumen fletes
                        </ResponsiveNavLink>

                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['operaciones', 'facturacion', 'admin'].includes(r))"
                            :href="route('operacion.fletes.index')"
                            :active="route().current('operacion.fletes.*')"
                        >
                            Fletes
                        </ResponsiveNavLink>

                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('chofer')"
                            :href="route('repartidor.index')"
                            :active="route().current('repartidor.*')"
                        >
                            Repartidor
                        </ResponsiveNavLink>

                        <div v-if="($page.props.tt?.roles || []).some((r) => ['cobranzas', 'cobranzas_admin', 'cobrador', 'admin'].includes(r))" class="px-4 pt-3 text-xs uppercase tracking-wider text-gray-400">
                            Finanzas
                        </div>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['cobranzas', 'cobranzas_admin', 'cobrador'].includes(r))"
                            :href="route('cobranzas.pre-recibos.index')"
                            :active="route().current('cobranzas.*') && !route().current('cobranzas.recibos.*') && !route().current('cobranzas.cierre.*')"
                        >
                            Pre-recibos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['cobranzas', 'cobranzas_admin', 'cobrador'].includes(r))"
                            :href="route('cobranzas.recibos.index')"
                            :active="route().current('cobranzas.recibos.*')"
                        >
                            Recibos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.contrarreembolsos.index')"
                            :active="route().current('finanzas.contrarreembolsos.*')"
                        >
                            Contrarreembolsos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).some((r) => ['cobranzas', 'cobranzas_admin', 'cobrador'].includes(r))"
                            :href="route('cobranzas.cierre.index')"
                            :active="route().current('cobranzas.cierre.*')"
                        >
                            Cierre
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('cobranzas.resumen-arca')"
                            :active="route().current('cobranzas.resumen-arca')"
                        >
                            Resumen ARCA
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('compras.ingresos.index')"
                            :active="route().current('compras.ingresos.*')"
                        >
                            Ingresos varios
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.egresos.index')"
                            :active="route().current('finanzas.egresos.*')"
                        >
                            Egresos varios
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.pasivos.index')"
                            :active="route().current('finanzas.pasivos.*')"
                        >
                            Pasivos pendientes
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.movimientos-bancarios.index')"
                            :active="route().current('finanzas.movimientos-bancarios.*')"
                        >
                            Movimientos bancarios
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.facturacion-por-cliente.index')"
                            :active="route().current('finanzas.facturacion-por-cliente.*')"
                        >
                            Facturación por cliente
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.cheques.index')"
                            :active="route().current('admin.cheques.*')"
                        >
                            Cheques
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('cobranzas.ctacte.index')"
                            :active="route().current('cobranzas.ctacte.*')"
                        >
                            Cta. Cte. clientes
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.reportes.estadisticas')"
                            :active="route().current('admin.reportes.estadisticas')"
                        >
                            Estadisticas
                        </ResponsiveNavLink>
                        <div v-if="($page.props.tt?.roles || []).includes('admin')" class="px-4 pt-2 text-xs text-gray-400 pl-8">
                            — Contabilidad —
                        </div>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.libro-diario')"
                            :active="route().current('finanzas.libro-diario')"
                        >
                            Libro Diario
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.libro-mayor')"
                            :active="route().current('finanzas.libro-mayor')"
                        >
                            Libro Mayor
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('finanzas.balance')"
                            :active="route().current('finanzas.balance')"
                        >
                            Balance
                        </ResponsiveNavLink>

                        <div v-if="($page.props.tt?.roles || []).includes('admin')" class="px-4 pt-3 text-xs uppercase tracking-wider text-gray-400">
                            Compras
                        </div>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('compras.proveedores.comprobantes.index')"
                            :active="route().current('compras.proveedores.comprobantes.*')"
                        >
                            Comprobantes
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('compras.proveedores.ctacte.index')"
                            :active="route().current('compras.proveedores.ctacte.*')"
                        >
                            Cuenta Corriente
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('compras.importar.index')"
                            :active="route().current('compras.importar.*')"
                        >
                            Importar
                        </ResponsiveNavLink>

                        <div v-if="($page.props.tt?.roles || []).includes('admin')" class="px-4 pt-3 text-xs uppercase tracking-wider text-gray-400">
                            Configuracion
                        </div>
        <ResponsiveNavLink
            v-if="($page.props.tt?.roles || []).includes('admin')"
            :href="route('admin.reparto.mapa.index')"
            :active="route().current('admin.reparto.*')"
        >
            Mapa reparto
        </ResponsiveNavLink>
        <ResponsiveNavLink
            v-if="($page.props.tt?.roles || []).includes('admin')"
            :href="route('admin.users.index')"
            :active="route().current('admin.users.*')"
        >
            Usuarios
        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.empresas.index')"
                            :active="route().current('admin.empresas.*')"
                        >
                            Empresas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.bancos.index')"
                            :active="route().current('admin.bancos.*')"
                        >
                            Bancos
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.plan-cuentas.index')"
                            :active="route().current('admin.plan-cuentas.*')"
                        >
                            Plan de Cuentas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.arca.index')"
                            :active="route().current('admin.arca.*')"
                        >
                            ARCA
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.correo.index')"
                            :active="route().current('admin.correo.*')"
                        >
                            Correo electrónico
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.blanqueo.ventas')"
                            :active="route().current('admin.blanqueo.ventas')"
                            class="!text-red-600"
                        >
                            Blanqueo Ventas
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.blanqueo.compras')"
                            :active="route().current('admin.blanqueo.compras')"
                            class="!text-red-600"
                        >
                            Blanqueo Compras
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="($page.props.tt?.roles || []).includes('admin')"
                            :href="route('admin.blanqueo.manifiestos')"
                            :active="route().current('admin.blanqueo.manifiestos')"
                            class="!text-red-600"
                        >
                            Blanqueo Manifiestos
                        </ResponsiveNavLink>
                    </div>

                    <!-- Responsive Settings Options -->
                    <div class="pt-4 pb-1 border-t border-gray-200">
                        <div class="flex items-center px-4">
                            <div v-if="$page.props.jetstream.managesProfilePhotos" class="shrink-0 me-3">
                                <img class="size-10 rounded-full object-cover" :src="$page.props.auth.user.profile_photo_url" :alt="$page.props.auth.user.name">
                            </div>

                            <div>
                                <div class="font-medium text-base text-gray-800">
                                    {{ $page.props.auth.user.name }}
                                </div>
                                <div class="font-medium text-sm text-gray-500">
                                    {{ $page.props.auth.user.username ? '@' + $page.props.auth.user.username : ($page.props.auth.user.email || '') }}
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 space-y-1">
                            <div v-if="($page.props.tt?.roles || []).some((r) => ['finanzas','compras','facturacion','admin'].includes(r))" class="px-4 pb-2">
                                <div class="text-xs text-gray-400">Empresa activa</div>
                                <select
                                    class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm"
                                    :value="$page.props.tt?.currentEmpresa?.id || ''"
                                    @change="switchEmpresa(parseInt($event.target.value, 10))"
                                >
                                    <option v-for="e in ($page.props.tt?.empresasDisponibles || [])" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                                </select>
                            </div>

                            <ResponsiveNavLink :href="route('profile.show')" :active="route().current('profile.show')">
                                Perfil
                            </ResponsiveNavLink>

                            <ResponsiveNavLink v-if="$page.props.jetstream.hasApiFeatures" :href="route('api-tokens.index')" :active="route().current('api-tokens.index')">
                                API Tokens
                            </ResponsiveNavLink>

                            <!-- Authentication -->
                            <form method="POST" @submit.prevent="logout">
                                <ResponsiveNavLink as="button">
                                    Cerrar sesion
                                </ResponsiveNavLink>
                            </form>
                        </div>
                    </div>
                </div>
            </nav>

            <div v-if="($page.props.tt?.roles || []).some((r) => ['finanzas','compras','facturacion','admin'].includes(r)) && $page.props.tt?.empresasDisponibles?.length" class="hidden sm:block bg-white border-b border-gray-200">
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="flex items-center gap-3 h-10">
                        <span class="text-xs text-gray-500 shrink-0">Empresa:</span>
                        <select
                            class="block w-64 border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm"
                            :value="$page.props.tt?.currentEmpresa?.id || ''"
                            @change="switchEmpresa(parseInt($event.target.value, 10))"
                        >
                            <option v-for="e in ($page.props.tt?.empresasDisponibles || [])" :key="e.id" :value="e.id">{{ e.razon_social }}</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Page Heading -->
            <header v-if="$slots.header" class="bg-white shadow">
                <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page Content -->
            <main>
                <slot />
            </main>
        </div>
    </div>
</template>
