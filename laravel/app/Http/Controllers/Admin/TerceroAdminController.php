<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CondicionIva;
use App\Models\Empresa;
use App\Models\Localidad;
use App\Models\Provincia;
use App\Models\Tercero;
use App\Models\TerceroCuenta;
use App\Models\TerceroEmpresa;
use App\Models\User;
use App\Models\Zona;
use App\Services\Arca\ArcaPersonaService;
use App\Services\Mail\EmailAddressList;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TerceroAdminController extends Controller
{
    private const EMAIL_FIELDS = ['emails_facturas', 'emails_recibos', 'emails_hojas_ruta', 'emails_pre_recibos'];

    public function index(Request $request)
    {
        $empresaActualId = (int) ($request->user()->current_empresa_id ?: 0);
        $empresaFiltroId = (int) ($request->query('empresa_id') ?: 0);

        $query = TerceroCuenta::query()
            ->with(['tercero:id,cuit,numero_cliente_global,razon_social,condicion_iva,domicilio_fiscal', 'empresa:id,razon_social', 'provincia:id,nombre', 'localidadRel:id,nombre,provincia_id', 'cobradorUser:id,name', 'cobradores:id,name', 'cuentaContableProveedor:id,codigo,nombre'])
            ->leftJoin('tercero_empresa as te', function ($join) {
                $join->on('te.tercero_cuenta_id', '=', 'tercero_cuentas.id')
                    ->on('te.empresa_id', '=', 'tercero_cuentas.empresa_id');
            })
            ->orderBy('tercero_cuentas.numero_cliente');

        $search = trim((string) ($request->query('search') ?: ''));

        if ($empresaFiltroId > 0) {
            $query->where('tercero_cuentas.empresa_id', $empresaFiltroId);
        }

        $compartidos = $request->query('compartidos') === '1';

        if ($compartidos) {
            $query->whereIn('tercero_cuentas.tercero_id', function ($q) {
                $q->select('tercero_id')
                    ->from('tercero_cuentas')
                    ->groupBy('tercero_id')
                    ->havingRaw('COUNT(DISTINCT empresa_id) > 1');
            });
        }

        if ($search !== '') {
            $query->where(function ($w) use ($search) {
                $w->whereHas('tercero', fn ($q) => $q->where('razon_social', 'ilike', "%{$search}%"))
                    ->orWhereHas('tercero', fn ($q) => $q->where('cuit', 'like', "%{$search}%"))
                    ->orWhere('tercero_cuentas.nombre_cuenta', 'ilike', "%{$search}%");
            });
        }

        $cuentas = $query->get([
            'tercero_cuentas.id',
            'tercero_cuentas.empresa_id',
            'tercero_cuentas.tercero_id',
            'tercero_cuentas.numero_cliente',
            'tercero_cuentas.nombre_cuenta',
            'tercero_cuentas.direccion',
            'tercero_cuentas.direccion_entrega',
            'tercero_cuentas.cp',
            'tercero_cuentas.localidad',
            'tercero_cuentas.barrio',
            'tercero_cuentas.provincia_id',
            'tercero_cuentas.localidad_id',
            'tercero_cuentas.zona_id',
            'tercero_cuentas.email',
            'tercero_cuentas.emails_facturas',
            'tercero_cuentas.emails_recibos',
            'tercero_cuentas.emails_hojas_ruta',
            'tercero_cuentas.emails_pre_recibos',
            'tercero_cuentas.enviar_comprobantes_por_email',
            'tercero_cuentas.cobrador_user_id',
            'tercero_cuentas.cuenta_contable_proveedor_id',
            'tercero_cuentas.activo',
            'te.es_cliente',
            'te.es_proveedor',
        ]);

        if ($compartidos) {
            $sharedEmpresas = TerceroCuenta::query()
                ->whereIn('tercero_id', $cuentas->pluck('tercero_id')->unique())
                ->with('empresa:id,razon_social')
                ->get()
                ->groupBy('tercero_id');

            $cuentas = $cuentas->map(function ($cuenta) use ($sharedEmpresas) {
                $otras = $sharedEmpresas->get($cuenta->tercero_id, collect())
                    ->where('empresa_id', '!=', $cuenta->empresa_id)
                    ->pluck('empresa.razon_social')
                    ->values()
                    ->toArray();
                $cuenta->shared_empresas = $otras;

                return $cuenta;
            });
        }

        $proximosNumerosPorEmpresa = TerceroCuenta::query()
            ->selectRaw('empresa_id, COALESCE(MAX(numero_cliente), 0) + 1 as proximo_numero')
            ->groupBy('empresa_id')
            ->pluck('proximo_numero', 'empresa_id');
        $proximoNumero = $proximosNumerosPorEmpresa->get($empresaActualId, 1);
        $proximoNumeroClienteGlobal = ((int) Tercero::query()->max('numero_cliente_global')) + 1;

        return Inertia::render('Admin/Terceros/Index', [
            'empresas' => Empresa::query()->orderBy('razon_social')->get(['id', 'razon_social']),
            'zonas' => Zona::query()->where('activo', true)->orderBy('empresa_id')->orderBy('nombre')->get(['id', 'empresa_id', 'nombre']),
            'empresaId' => $empresaFiltroId > 0 ? $empresaFiltroId : null,
            'empresaActualId' => $empresaActualId ?: null,
            'proximosNumerosPorEmpresa' => $proximosNumerosPorEmpresa,
            'cuentas' => $cuentas,
            'cuitInicial' => $request->query('cuit') ?: null,
            'provincias' => Provincia::query()->orderBy('nombre')->get(['id', 'nombre']),
            'tipoInicial' => $request->query('tipo') ?: null,
            'proximoNumeroCliente' => $proximoNumero,
            'proximoNumeroClienteGlobal' => $proximoNumeroClienteGlobal,
            'cobradores' => User::query()->role('cobrador')->orderBy('name')->get(['id', 'name']),
            'cuentasContables' => \App\Models\CuentaContable::query()
                ->where('activo', true)
                ->where('contabilizable', true)
                ->orderBy('empresa_id')
                ->orderBy('codigo')
                ->get(['id', 'empresa_id', 'codigo', 'nombre']),
            'condicionesIva' => CondicionIva::query()->orderBy('codigo_afip')->get(['id', 'codigo_afip', 'nombre']),
            'compartidos' => $compartidos,
            'search' => $request->query('search') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'zona_id' => ['nullable', 'integer', Rule::exists('zonas', 'id')->where('empresa_id', (int) $request->input('empresa_id'))],
            'numero_cliente' => ['required', 'integer', 'min:1'],
            'cuit' => ['required', 'string', 'max:32'],
            'razon_social' => ['required', 'string', 'max:255'],
            'condicion_iva' => ['nullable', 'string', 'max:64'],
            'condicion_iva_id' => ['nullable', 'integer', 'exists:condiciones_iva,id'],
            'nombre_cuenta' => ['required', 'string', 'max:255'],
            'direccion_fiscal' => ['nullable', 'string', 'max:255'],
            'localidad_fiscal' => ['nullable', 'string', 'max:255'],
            'provincia_fiscal' => ['nullable', 'string', 'max:255'],
            'codigo_postal_fiscal' => ['nullable', 'string', 'max:32'],
            'direccion_entrega' => ['nullable', 'string', 'max:255'],
            'localidad' => ['nullable', 'string', 'max:255'],
            'barrio' => ['nullable', 'string', 'max:255'],
            'provincia_id' => ['nullable', 'integer', 'exists:provincias,id'],
            'localidad_id' => ['nullable', 'integer', 'exists:localidades,id'],
            'telefono' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'emails_facturas' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'emails_recibos' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'emails_hojas_ruta' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'emails_pre_recibos' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'enviar_comprobantes_por_email' => ['sometimes', 'boolean'],
            'compartir_datos' => ['sometimes', 'boolean'],
            'cobrador_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'cobrador_user_ids' => ['sometimes', 'array'],
            'cobrador_user_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'es_cliente' => ['required', 'boolean'],
            'es_proveedor' => ['required', 'boolean'],
            'cuenta_contable_proveedor_id' => ['nullable', 'integer', 'exists:cuentas_contables,id'],
        ]);

        $cobradorAsignacionesEnviadas = array_key_exists('cobrador_user_ids', $data) || array_key_exists('cobrador_user_id', $data);
        $cobradorIds = $this->normalizarCobradorIds($data);

        $cleanCuit = preg_replace('/\D+/', '', $data['cuit']) ?? '';
        $emailLists = $this->normalizarEmailsDocumento($data);
        $terceroExistente = Tercero::buscarPorCuit($cleanCuit);
        if ($terceroExistente) {
            $yaTieneCuentaEnEmpresa = TerceroCuenta::query()
                ->where('tercero_id', $terceroExistente->id)
                ->where('empresa_id', (int) $data['empresa_id'])
                ->exists();
            $tieneCuentaEnOtraEmpresa = TerceroCuenta::query()
                ->where('tercero_id', $terceroExistente->id)
                ->where('empresa_id', '!=', (int) $data['empresa_id'])
                ->exists();

            if ($tieneCuentaEnOtraEmpresa && ! $yaTieneCuentaEnEmpresa && ! ($data['compartir_datos'] ?? false)) {
                return back()->withErrors([
                    'cuit' => 'Este CUIT ya está cargado en otra empresa. Confirmá si querés compartir sus datos entre empresas.',
                ])->withInput();
            }
        }

        $condicionIvaNombre = $data['condicion_iva'];
        if ($data['condicion_iva_id'] ?? null) {
            $condicionIva = CondicionIva::find($data['condicion_iva_id']);
            $condicionIvaNombre = $condicionIva?->nombre;
        }

        // La cuenta contable por defecto solo aplica si es proveedor
        $cuentaContableProveedorId = ((bool) $data['es_proveedor'] && ! empty($data['cuenta_contable_proveedor_id']))
            ? (int) $data['cuenta_contable_proveedor_id']
            : null;

        $tercero = $terceroExistente ?? Tercero::query()->firstOrCreate(
            ['cuit' => $cleanCuit],
            [
                'razon_social' => $data['razon_social'],
                'condicion_iva' => $condicionIvaNombre,
                'condicion_iva_id' => $data['condicion_iva_id'] ?: null,
            ]
        );
        $tercero->asegurarNumeroClienteGlobal();

        $razonSocialAnterior = $tercero->razon_social;
        $tercero->update([
            'razon_social' => $data['razon_social'],
            'condicion_iva' => $condicionIvaNombre,
            'condicion_iva_id' => $data['condicion_iva_id'] ?: null,
        ]);
        $this->syncDomicilioFiscal($tercero, $data, preserveEmpty: true);
        $tercero->syncAccountNamesWithLegalName($razonSocialAnterior);

        $cuenta = DB::transaction(function () use ($data, $tercero, $cuentaContableProveedorId, $emailLists, $cobradorIds) {
            // Serialize additions for this CUIT so parallel requests reuse one account per company.
            Tercero::query()->whereKey($tercero->id)->lockForUpdate()->firstOrFail();

            $existente = TerceroCuenta::query()
                ->where('empresa_id', (int) $data['empresa_id'])
                ->where('tercero_id', $tercero->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($existente) {
                return $existente;
            }

            Empresa::query()->whereKey((int) $data['empresa_id'])->lockForUpdate()->firstOrFail();
            $numeroLocal = ((int) TerceroCuenta::query()
                ->where('empresa_id', (int) $data['empresa_id'])
                ->max('numero_cliente')) + 1;

            return TerceroCuenta::query()->create([
                'empresa_id' => (int) $data['empresa_id'],
                'tercero_id' => $tercero->id,
                'numero_cliente' => $numeroLocal,
                'nombre_cuenta' => $data['nombre_cuenta'],
                'direccion' => $data['direccion_entrega'] ?? null,
                'direccion_entrega' => $data['direccion_entrega'] ?? null,
                'zona_id' => $data['zona_id'] ?? null,
                'localidad' => $data['localidad'] ?: null,
                'barrio' => $data['barrio'] ?: null,
                'provincia_id' => $data['provincia_id'] ?: null,
                'localidad_id' => $data['localidad_id'] ?: null,
                'telefono' => $data['telefono'] ?: null,
                'email' => $data['email'] ?: null,
                ...$emailLists,
                'enviar_comprobantes_por_email' => (bool) ($data['enviar_comprobantes_por_email'] ?? false),
                'cobrador_user_id' => $cobradorIds[0] ?? null,
                'cuenta_contable_proveedor_id' => $cuentaContableProveedorId,
                'activo' => true,
            ]);
        });

        if (! $cobradorAsignacionesEnviadas) {
            $cobradorIds = $this->cobradorIdsDeCuenta($cuenta);
        }

        $cuenta->update([
            'tercero_id' => $tercero->id,
            'nombre_cuenta' => $data['nombre_cuenta'],
            'direccion' => ! empty($data['direccion_entrega']) ? $data['direccion_entrega'] : $cuenta->direccion,
            'direccion_entrega' => ! empty($data['direccion_entrega']) ? $data['direccion_entrega'] : $cuenta->direccion_entrega,
            'zona_id' => $data['zona_id'] ?? $cuenta->zona_id,
            'localidad' => $data['localidad'] ?: $cuenta->localidad,
            'barrio' => $data['barrio'] ?: $cuenta->barrio,
            'provincia_id' => $data['provincia_id'] ?: $cuenta->provincia_id,
            'localidad_id' => $data['localidad_id'] ?: $cuenta->localidad_id,
            'telefono' => $data['telefono'] ?: $cuenta->telefono,
            'email' => $data['email'] ?: $cuenta->email,
            ...array_filter($emailLists, fn ($emails) => $emails !== null),
            'enviar_comprobantes_por_email' => (bool) ($data['enviar_comprobantes_por_email'] ?? $cuenta->enviar_comprobantes_por_email),
            'cobrador_user_id' => $cobradorIds[0] ?? null,
            'cuenta_contable_proveedor_id' => $cuentaContableProveedorId ?? $cuenta->cuenta_contable_proveedor_id,
        ]);
        $this->sincronizarCobradores($cuenta, $cobradorIds);

        $relacionEmpresa = TerceroEmpresa::query()->firstOrNew([
            'empresa_id' => $data['empresa_id'],
            'tercero_cuenta_id' => $cuenta->id,
        ]);
        $relacionEmpresa->es_cliente = (bool) $relacionEmpresa->es_cliente || (bool) $data['es_cliente'];
        $relacionEmpresa->es_proveedor = (bool) $relacionEmpresa->es_proveedor || (bool) $data['es_proveedor'];
        $relacionEmpresa->save();

        return back();
    }

    public function asignarCobradorMasivo(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'cobrador_user_ids' => ['required', 'array', 'min:1'],
            'cobrador_user_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'cuenta_ids' => ['required', 'array', 'min:1'],
            'cuenta_ids.*' => ['required', 'integer', 'distinct', 'exists:tercero_cuentas,id'],
        ]);

        $cobradorIds = $this->normalizarCobradorIds($data);

        $cuentaIds = array_map('intval', $data['cuenta_ids']);
        $clientesEncontrados = DB::table('tercero_cuentas as tc')
            ->join('tercero_empresa as te', 'te.tercero_cuenta_id', '=', 'tc.id')
            ->whereIn('tc.id', $cuentaIds)
            ->where('te.es_cliente', true)
            ->distinct()
            ->pluck('tc.id')
            ->map(fn ($id) => (int) $id);

        if ($clientesEncontrados->count() !== count($cuentaIds)) {
            throw ValidationException::withMessages([
                'cuenta_ids' => 'La selección contiene cuentas que no son clientes. Actualizá la lista e intentá nuevamente.',
            ]);
        }

        $cuentas = TerceroCuenta::query()->whereIn('id', $cuentaIds)->get();
        DB::transaction(function () use ($cuentas, $cobradorIds): void {
            foreach ($cuentas as $cuenta) {
                $this->sincronizarCobradores($cuenta, $cobradorIds);
            }
        });

        $mensaje = count($cuentaIds).' cliente(s) asignado(s) a '.count($cobradorIds).' cobrador(es).';

        return back()->with('flash.success', $mensaje);
    }

    public function update(Request $request, TerceroCuenta $cuenta): RedirectResponse
    {
        $data = $request->validate([
            'cuit' => ['required', 'string', 'max:32'],
            'razon_social' => ['required', 'string', 'max:255'],
            'condicion_iva' => ['nullable', 'string', 'max:64'],
            'condicion_iva_id' => ['nullable', 'integer', 'exists:condiciones_iva,id'],
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'zona_id' => ['nullable', 'integer', Rule::exists('zonas', 'id')->where('empresa_id', (int) $request->input('empresa_id'))],
            'nombre_cuenta' => ['required', 'string', 'max:255'],
            'direccion_fiscal' => ['nullable', 'string', 'max:255'],
            'localidad_fiscal' => ['nullable', 'string', 'max:255'],
            'provincia_fiscal' => ['nullable', 'string', 'max:255'],
            'codigo_postal_fiscal' => ['nullable', 'string', 'max:32'],
            'direccion_entrega' => ['nullable', 'string', 'max:255'],
            'localidad' => ['nullable', 'string', 'max:255'],
            'barrio' => ['nullable', 'string', 'max:255'],
            'provincia_id' => ['nullable', 'integer', 'exists:provincias,id'],
            'localidad_id' => ['nullable', 'integer', 'exists:localidades,id'],
            'telefono' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'emails_facturas' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'emails_recibos' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'emails_hojas_ruta' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'emails_pre_recibos' => ['nullable', 'string', 'max:2000', $this->emailListRule()],
            'enviar_comprobantes_por_email' => ['sometimes', 'boolean'],
            'cobrador_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'cobrador_user_ids' => ['sometimes', 'array'],
            'cobrador_user_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'es_cliente' => ['required', 'boolean'],
            'es_proveedor' => ['required', 'boolean'],
            'cuenta_contable_proveedor_id' => ['nullable', 'integer', 'exists:cuentas_contables,id'],
        ]);

        $cobradorIds = array_key_exists('cobrador_user_ids', $data) || array_key_exists('cobrador_user_id', $data)
            ? $this->normalizarCobradorIds($data)
            : $this->cobradorIdsDeCuenta($cuenta);

        $cleanCuit = preg_replace('/\D+/', '', $data['cuit']) ?? '';
        $emailLists = $this->normalizarEmailsDocumento($data);

        $condicionIvaNombre = $data['condicion_iva'];
        if ($data['condicion_iva_id'] ?? null) {
            $condicionIva = CondicionIva::find($data['condicion_iva_id']);
            $condicionIvaNombre = $condicionIva?->nombre;
        }

        // La cuenta contable por defecto solo aplica si es proveedor
        $cuentaContableProveedorId = ((bool) $data['es_proveedor'] && ! empty($data['cuenta_contable_proveedor_id']))
            ? (int) $data['cuenta_contable_proveedor_id']
            : null;

        $tercero = Tercero::buscarPorCuit($cleanCuit) ?? Tercero::query()->firstOrCreate(
            ['cuit' => $cleanCuit],
            [
                'razon_social' => $data['razon_social'],
                'condicion_iva' => $condicionIvaNombre,
                'condicion_iva_id' => $data['condicion_iva_id'] ?: null,
            ]
        );

        $cuentaExistente = TerceroCuenta::query()
            ->where('empresa_id', (int) $data['empresa_id'])
            ->where('tercero_id', $tercero->id)
            ->where('id', '!=', $cuenta->id)
            ->orderBy('id')
            ->first();

        if ($cuentaExistente) {
            return back()->withErrors([
                'cuit' => 'Ya existe otro cliente con este CUIT en la empresa (cuenta #'.$cuentaExistente->numero_cliente.'). Consolidá los duplicados antes de reasignar esta cuenta.',
            ])->withInput();
        }

        $razonSocialAnterior = $tercero->razon_social;
        $tercero->update([
            'razon_social' => $data['razon_social'],
            'condicion_iva' => $condicionIvaNombre,
            'condicion_iva_id' => $data['condicion_iva_id'] ?: null,
        ]);
        $this->syncDomicilioFiscal($tercero, $data);
        $tercero->syncAccountNamesWithLegalName($razonSocialAnterior);

        $cuenta->update([
            'tercero_id' => $tercero->id,
            'empresa_id' => $data['empresa_id'],
            'nombre_cuenta' => $data['nombre_cuenta'],
            'direccion' => array_key_exists('direccion_entrega', $data) ? ($data['direccion_entrega'] ?: null) : $cuenta->direccion,
            'direccion_entrega' => array_key_exists('direccion_entrega', $data) ? ($data['direccion_entrega'] ?: null) : $cuenta->direccion_entrega,
            'zona_id' => $data['zona_id'] ?? null,
            'localidad' => $data['localidad'] ?: null,
            'barrio' => $data['barrio'] ?: null,
            'provincia_id' => $data['provincia_id'] ?: null,
            'localidad_id' => $data['localidad_id'] ?: null,
            'telefono' => $data['telefono'] ?: null,
            'email' => $data['email'] ?: null,
            ...$emailLists,
            'enviar_comprobantes_por_email' => (bool) ($data['enviar_comprobantes_por_email'] ?? false),
            'cobrador_user_id' => $cobradorIds[0] ?? null,
            'cuenta_contable_proveedor_id' => $cuentaContableProveedorId,
        ]);
        $this->sincronizarCobradores($cuenta, $cobradorIds);

        TerceroEmpresa::query()->updateOrCreate(
            ['empresa_id' => $data['empresa_id'], 'tercero_cuenta_id' => $cuenta->id],
            ['es_cliente' => (bool) $data['es_cliente'], 'es_proveedor' => (bool) $data['es_proveedor']]
        );

        return back();
    }

    public function destroy(TerceroCuenta $cuenta): RedirectResponse
    {
        try {
            $motivo = DB::transaction(function () use ($cuenta): ?string {
                $cuenta = TerceroCuenta::query()->whereKey($cuenta->id)->lockForUpdate()->firstOrFail();

                $usos = [];
                $referencias = [
                    'movimientos de cuenta corriente' => fn () => DB::table('cta_cte_movimientos')->where('tercero_cuenta_id', $cuenta->id)->exists(),
                    'comprobantes' => fn () => DB::table('comprobantes')->where(fn ($q) => $q->where('facturar_cuenta_id', $cuenta->id)->orWhere('entrega_cuenta_id', $cuenta->id))->exists(),
                    'recibos' => fn () => DB::table('recibos')->where('tercero_cuenta_id', $cuenta->id)->exists(),
                    'pre-recibos' => fn () => DB::table('pre_recibos')->where('tercero_cuenta_id', $cuenta->id)->exists(),
                    'pedidos' => fn () => DB::table('pedidos')->where(fn ($q) => $q->where('remitente_cuenta_id', $cuenta->id)->orWhere('destinatario_cuenta_id', $cuenta->id))->exists(),
                    'hojas de ruta' => fn () => DB::table('hoja_ruta_items')->where('entrega_cuenta_id', $cuenta->id)->exists(),
                    'comprobantes de proveedor' => fn () => DB::table('proveedor_comprobantes')->where('tercero_cuenta_id', $cuenta->id)->exists(),
                    'órdenes de pago' => fn () => DB::table('ordenes_pago')->where('tercero_cuenta_id', $cuenta->id)->exists(),
                    'cotizaciones' => fn () => DB::table('cotizaciones')->where(fn ($q) => $q->where('tercero_cuenta_id', $cuenta->id)->orWhere('tercero_destino_id', $cuenta->id))->exists(),
                    'asientos contables' => fn () => DB::table('asiento_lineas')->where('tercero_cuenta_id', $cuenta->id)->exists(),
                ];

                foreach ($referencias as $descripcion => $existe) {
                    if ($existe()) {
                        $usos[] = $descripcion;
                    }
                }

                if ($usos !== []) {
                    return 'No se puede eliminar: la cuenta tiene movimientos o registros asociados ('.implode(', ', $usos).'). Se conservó sin cambios.';
                }

                $tercero = $cuenta->tercero;
                TerceroEmpresa::query()
                    ->where('empresa_id', $cuenta->empresa_id)
                    ->where('tercero_cuenta_id', $cuenta->id)
                    ->delete();
                $cuenta->delete();

                if ($tercero
                    && ! $tercero->cuentas()->exists()
                    && ! DB::table('pedidos')->where(fn ($q) => $q->where('remitente_tercero_id', $tercero->id)->orWhere('destinatario_tercero_id', $tercero->id))->exists()
                    && ! DB::table('tarifas_relaciones')->where(fn ($q) => $q->where('remitente_tercero_id', $tercero->id)->orWhere('destinatario_tercero_id', $tercero->id))->exists()) {
                    $tercero->delete();
                }

                return null;
            });
        } catch (QueryException $exception) {
            Log::warning('No se pudo eliminar una cuenta de tercero', [
                'cuenta_id' => $cuenta->id,
                'error' => $exception->getMessage(),
            ]);

            return back()->with('flash.error', 'No se pudo eliminar la cuenta porque tiene registros asociados.');
        }

        if ($motivo !== null) {
            return back()->with('flash.error', $motivo);
        }

        return back()->with('flash.success', 'Cuenta de tercero eliminada.');
    }

    public function lookupArcaCuit(Request $request, ArcaPersonaService $arca): JsonResponse
    {
        $data = $request->validate([
            'cuit' => ['required', 'string', 'max:32'],
        ]);

        $cleanCuit = preg_replace('/\D+/', '', $data['cuit']) ?? '';

        if (! in_array(strlen($cleanCuit), [11], true)) {
            return response()->json(['found' => false, 'error' => 'CUIT debe tener 11 dígitos.']);
        }

        $user = $request->user();
        $empresa = Empresa::query()->find($user->current_empresa_id);

        if (! $empresa) {
            return response()->json(['found' => false, 'error' => 'No hay empresa activa.']);
        }

        try {
            $result = $arca->getPersona($empresa, $cleanCuit);
        } catch (\Throwable $e) {
            return response()->json(['found' => false, 'error' => 'Error ARCA: '.$e->getMessage()]);
        }

        return response()->json($result);
    }

    public function localidadesPorProvincia(Request $request, Provincia $provincia): JsonResponse
    {
        $localidades = Localidad::query()
            ->where('provincia_id', $provincia->id)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        return response()->json($localidades);
    }

    public function lookupByCuit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuit' => ['required', 'string', 'max:32'],
            'empresa_id' => ['nullable', 'integer', 'exists:empresas,id'],
        ]);

        $cleanCuit = preg_replace('/\D+/', '', $data['cuit']) ?? '';
        $tercero = Tercero::buscarPorCuit($cleanCuit);

        if (! $tercero) {
            return response()->json(['found' => false]);
        }

        $cuentas = TerceroCuenta::query()
            ->with('empresa:id,razon_social')
            ->where('tercero_id', $tercero->id)
            ->orderBy('empresa_id')
            ->get(['id', 'empresa_id', 'numero_cliente']);
        $empresaActualId = (int) ($data['empresa_id'] ?? 0);
        $yaTieneCuentaEnEmpresa = $empresaActualId > 0 && $cuentas->contains(fn (TerceroCuenta $cuenta) => (int) $cuenta->empresa_id === $empresaActualId);
        $empresasOtras = $cuentas
            ->where('empresa_id', '!=', $empresaActualId)
            ->pluck('empresa.razon_social')
            ->filter()
            ->unique()
            ->values();

        return response()->json([
            'found' => true,
            'tercero' => $tercero->only(['id', 'cuit', 'numero_cliente_global', 'razon_social', 'condicion_iva', 'condicion_iva_id']),
            'cuentas' => $cuentas->map(fn (TerceroCuenta $cuenta) => [
                'empresa_id' => (int) $cuenta->empresa_id,
                'empresa' => $cuenta->empresa?->razon_social,
                'numero_cliente' => $cuenta->numero_cliente,
            ])->values(),
            'puede_compartir_con_empresa_actual' => ! $yaTieneCuentaEnEmpresa && $empresasOtras->isNotEmpty(),
            'empresas_anteriores' => $empresasOtras,
        ]);
    }

    public function lookupCuentas(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:255'],
        ]);

        $q = trim($data['q']);
        $cleanCuit = preg_replace('/\D+/', '', $q) ?? '';

        $query = TerceroCuenta::query()
            ->with('tercero:id,cuit,razon_social,empresa_facturadora_preferida_id')
            ->whereExists(function ($builder) {
                $builder->selectRaw(1)
                    ->from('tercero_empresa')
                    ->whereColumn('tercero_empresa.tercero_cuenta_id', 'tercero_cuentas.id')
                    ->where('tercero_empresa.es_cliente', true);
            })
            ->where(function ($builder) use ($q, $cleanCuit) {
                if (strlen($cleanCuit) >= 3) {
                    $builder->orWhereHas('tercero', fn ($t) => $t->where('cuit', 'like', "%{$cleanCuit}%"));
                }
                $builder->orWhereHas('tercero', fn ($t) => $t->where('razon_social', 'ilike', "%{$q}%"));
                $builder->orWhere('tercero_cuentas.nombre_cuenta', 'ilike', "%{$q}%");
            })
            ->limit(20)
            ->get(['tercero_cuentas.id', 'tercero_cuentas.tercero_id', 'tercero_cuentas.empresa_id', 'tercero_cuentas.numero_cliente', 'tercero_cuentas.nombre_cuenta']);

        $results = $query->map(fn ($c) => [
            'id' => $c->id,
            'tercero_id' => $c->tercero_id,
            'razon_social' => $c->tercero?->razon_social ?? '',
            'nombre_cuenta' => $c->nombre_cuenta,
            'cuit' => $c->tercero?->cuit ?? '',
            'empresa_facturadora_preferida_id' => $c->tercero?->empresa_facturadora_preferida_id,
            'numero_cliente' => $c->numero_cliente,
            'label' => trim(($c->tercero?->razon_social ?? '') . ($c->nombre_cuenta ? ' / ' . $c->nombre_cuenta : '')),
        ]);

        return response()->json(['results' => $results]);
    }

    /** @return array<int, int> */
    private function cobradorIdsDeCuenta(TerceroCuenta $cuenta): array
    {
        $ids = $cuenta->cobradores()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        if ($ids !== []) {
            return $ids;
        }

        return $cuenta->cobrador_user_id ? [(int) $cuenta->cobrador_user_id] : [];
    }

    /** @return array<int, int> */
    private function normalizarCobradorIds(array $data): array
    {
        if (array_key_exists('cobrador_user_ids', $data)) {
            $ids = (array) ($data['cobrador_user_ids'] ?? []);
        } elseif (! empty($data['cobrador_user_id'])) {
            $ids = [(int) $data['cobrador_user_id']];
        } else {
            $ids = [];
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $idsValidos = User::query()->role('cobrador')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (count($idsValidos) !== count($ids)) {
            throw ValidationException::withMessages([
                'cobrador_user_ids' => 'Seleccioná únicamente usuarios con rol de cobrador.',
            ]);
        }

        return $idsValidos;
    }

    /** @param array<int, int> $cobradorIds */
    private function sincronizarCobradores(TerceroCuenta $cuenta, array $cobradorIds): void
    {
        $cuenta->cobradores()->sync($cobradorIds);
        $cuenta->forceFill(['cobrador_user_id' => $cobradorIds[0] ?? null])->save();
    }

    private function syncDomicilioFiscal(Tercero $tercero, array $data, bool $preserveEmpty = false): void
    {
        $domicilio = (array) ($tercero->domicilio_fiscal ?? []);
        foreach ([
            'calle' => 'direccion_fiscal',
            'ciudad' => 'localidad_fiscal',
            'provincia' => 'provincia_fiscal',
            'codigo_postal' => 'codigo_postal_fiscal',
        ] as $campo => $input) {
            if (array_key_exists($input, $data)) {
                if ($preserveEmpty && ! $data[$input]) {
                    continue;
                }
                $domicilio[$campo] = $data[$input] ?: null;
            }
        }

        if ($domicilio !== (array) ($tercero->domicilio_fiscal ?? [])) {
            $tercero->domicilio_fiscal = $domicilio ?: null;
            $tercero->save();
        }
    }

    private function emailListRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (! EmailAddressList::isValid((string) $value)) {
                $fail('Ingresá direcciones de email válidas separadas por coma o punto y coma.');
            }
        };
    }

    private function normalizarEmailsDocumento(array $data): array
    {
        $emails = [];
        foreach (self::EMAIL_FIELDS as $field) {
            $emails[$field] = EmailAddressList::normalize($data[$field] ?? null);
        }

        return $emails;
    }
}
