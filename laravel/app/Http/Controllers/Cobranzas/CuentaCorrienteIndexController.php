<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\PreRecibo;
use App\Models\ReciboAplicacion;
use App\Models\TerceroCuenta;
use App\Models\User;
use App\Models\Zona;
use App\Services\Cobranzas\SaldoNotasCreditoService;
use App\Services\Cobranzas\SaldoClienteGlobalService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CuentaCorrienteIndexController extends Controller
{
    public function __invoke(Request $request, SaldoNotasCreditoService $saldoNotasCredito, SaldoClienteGlobalService $saldoClienteGlobal): Response
    {
        $empresaId = (int) $request->user()->current_empresa_id;
        $user = $request->user();
        $puedeVerTodasEmpresas = $user->hasRole('cobrador') && ! $user->hasRole('admin');
        $verTodasEmpresas = $puedeVerTodasEmpresas && $request->boolean('ver_todas_empresas');
        $empresaIds = $verTodasEmpresas
            ? TerceroCuenta::query()
                ->where(fn ($query) => $query->where('cobrador_user_id', $user->id)->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id)))
                ->distinct()
                ->pluck('empresa_id')
            : collect([$empresaId]);
        $cutoff = now()->subDays(30)->toDateString();
        $filtro = (string) ($request->query('filtro') ?: 'con_saldo');
        $desde = (string) ($request->query('desde') ?: '');
        $hasta = (string) ($request->query('hasta') ?: '');
        $zonaId = (int) ($request->query('zona_id') ?: 0);
        $localidad = (string) ($request->query('localidad') ?: '');
        $barrio = (string) ($request->query('barrio') ?: '');
        $cobradorUserId = (int) ($request->query('cobrador_user_id') ?: 0);
        $search = trim((string) ($request->query('search') ?: ''));

        $cuentas = TerceroCuenta::query()
            ->with(['empresa:id,razon_social', 'tercero:id,cuit,razon_social,numero_cliente_global', 'zona:id,nombre', 'cobradorUser:id,name', 'cobradores:id,name'])
            ->when($verTodasEmpresas, fn ($q) => $q->whereIn('empresa_id', $empresaIds), fn ($q) => $q->where('empresa_id', $empresaId))
            ->whereHas('movimientosCtaCte')
            ->whereExists(function ($q) {
                $q->selectRaw('1')
                    ->from('tercero_empresa as te')
                    ->whereColumn('te.tercero_cuenta_id', 'tercero_cuentas.id')
                    ->whereColumn('te.empresa_id', 'tercero_cuentas.empresa_id')
                    ->where('te.es_cliente', true);
            });

        if ($search !== '') {
            $soloDocumento = preg_match('/^[0-9.()\s-]+$/', $search) === 1;
            $documento = preg_replace('/\D+/', '', $search) ?? '';
            $cuentas->where(function ($q) use ($search, $soloDocumento, $documento) {
                $q->where('nombre_cuenta', 'ilike', '%'.$search.'%')
                    ->orWhereHas('tercero', fn ($tercero) => $tercero->where('razon_social', 'ilike', '%'.$search.'%'));

                if ($soloDocumento && $documento !== '') {
                    $q->orWhereHas('tercero', fn ($tercero) => $tercero->where('cuit', 'like', '%'.$documento.'%'));
                }
            });
        }

        if ($zonaId > 0) {
            $cuentas->where('zona_id', $zonaId);
        }

        if ($localidad !== '') {
            $cuentas->where('localidad', 'like', "%{$localidad}%");
        }

        if ($barrio !== '') {
            $cuentas->where('barrio', 'like', "%{$barrio}%");
        }

        if ($cobradorUserId > 0) {
            $cuentas->where(fn ($query) => $query
                ->where('cobrador_user_id', $cobradorUserId)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($cobradorUserId)));
        }

        if ($user->hasRole('cobrador') && ! $user->hasRole('admin')) {
            $cuentas->where(fn ($query) => $query
                ->where('cobrador_user_id', $user->id)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id)));
        }

        $cuentas = $cuentas
            ->orderByNombreCliente()
            ->orderBy('tercero_cuentas.numero_cliente')
            ->get();

        $saldosGlobales = $saldoClienteGlobal->calcularParaCuentas($cuentas, $user);
        $cuentaIds = $cuentas->pluck('id');
        $cuentasPorTercero = TerceroCuenta::query()
            ->whereIn('tercero_id', $cuentas->pluck('tercero_id')->filter()->unique())
            ->pluck('tercero_id', 'id');
        $preRecibosPorCuenta = PreRecibo::query()
            ->whereIn('tercero_cuenta_id', $cuentasPorTercero->keys())
            ->where('estado', 'borrador')
            ->with('empresa:id,razon_social')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get(['id', 'empresa_id', 'tercero_cuenta_id', 'estado', 'moneda', 'total', 'fecha'])
            ->groupBy(fn (PreRecibo $preRecibo) => $cuentasPorTercero->get($preRecibo->tercero_cuenta_id));

        $movimientosQuery = CtaCteMovimiento::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereIn('tercero_cuenta_id', $cuentaIds)
            ->orderBy('fecha');

        if ($desde !== '') {
            $movimientosQuery->whereDate('fecha', '>=', $desde);
        }
        if ($hasta !== '') {
            $movimientosQuery->whereDate('fecha', '<=', $hasta);
        }

        $movimientos = $movimientosQuery->get()
            ->groupBy('tercero_cuenta_id');

        $comprobantes = Comprobante::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereIn('facturar_cuenta_id', $cuentaIds)
            ->where('estado', 'emitida')
            ->orderBy('fecha_emision')
            ->get(['id', 'facturar_cuenta_id', 'tipo', 'estado', 'moneda', 'total', 'fecha_emision', 'arca_cae', 'comprobante_origen_id']);

        // Calcular saldo por comprobante, separando créditos disponibles de notas.
        $aplicacionesSum = ReciboAplicacion::query()
            ->join('recibos', 'recibos.id', '=', 'recibo_aplicaciones.recibo_id')
            ->where('recibos.estado', '!=', 'anulada')
            ->whereIn('recibo_aplicaciones.comprobante_id', $comprobantes->pluck('id'))
            ->selectRaw('comprobante_id, SUM(recibo_aplicaciones.importe) as sum_importe')
            ->groupBy('comprobante_id')
            ->pluck('sum_importe', 'comprobante_id');

        $saldosComprobantes = $saldoNotasCredito->calcular($comprobantes, $aplicacionesSum->all());

        $comprobantesPendientes = $comprobantes->filter(fn (Comprobante $comprobante) => ! ($saldosComprobantes[$comprobante->id]['is_credit'] ?? false)
            && (float) ($saldosComprobantes[$comprobante->id]['pendiente'] ?? 0) > 0.01
        );

        $comprobantesPorCuenta = $comprobantesPendientes->groupBy('facturar_cuenta_id');
        $notasCreditoPorCuenta = $comprobantes
            ->filter(fn (Comprobante $comprobante) => str_starts_with((string) $comprobante->tipo, 'nota_credito')
                && $comprobante->estado !== 'anulada'
            )
            ->groupBy('facturar_cuenta_id');

        $zonas = Zona::query()->whereIn('empresa_id', $empresaIds)->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']);

        $localidades = TerceroCuenta::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereNotNull('localidad')
            ->where('localidad', '!=', '')
            ->distinct()
            ->orderBy('localidad')
            ->pluck('localidad');

        $barrios = TerceroCuenta::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereNotNull('barrio')
            ->where('barrio', '!=', '')
            ->distinct()
            ->orderBy('barrio')
            ->pluck('barrio');

        $cobradores = User::query()->role('cobrador')->orderBy('name')->get(['id', 'name']);

        // Para vencido incluir pagos a cuenta / NC como descuento
        $reciboAcuentaPorCuenta = ReciboAplicacion::query()
            ->where('modo', 'a_cuenta')
            ->whereHas('recibo', fn ($q) => $q->whereIn('empresa_id', $empresaIds)->where('estado', '!=', 'anulada'))
            ->with('recibo:id,tercero_cuenta_id,fecha')
            ->get()
            ->groupBy(fn ($a) => $a->recibo->tercero_cuenta_id);

        $rows = $cuentas->map(function (TerceroCuenta $cuenta) use ($movimientos, $cutoff, $comprobantesPorCuenta, $notasCreditoPorCuenta, $saldosComprobantes, $reciboAcuentaPorCuenta, $preRecibosPorCuenta, $saldosGlobales) {
            $items = $movimientos->get($cuenta->id, collect());
            $saldo = round((float) $items->sum('importe_signed'), 2);
            // vencido = suma de pendientes vencidos (factura/ND positivo, NC/pago_a_cuenta negativo)
            $pendientesVencidos = collect($comprobantesPorCuenta->get($cuenta->id, collect()))
                ->filter(fn ($c) => ($c->fecha_emision?->format('Y-m-d') ?? '') <= $cutoff)
                ->sum(fn ($c) => max(0, (float) ($saldosComprobantes[$c->id]['pendiente'] ?? 0)));
            $creditosVencidos = $reciboAcuentaPorCuenta->get($cuenta->id, collect())
                ->filter(fn ($a) => $a->recibo->fecha <= $cutoff)
                ->sum('importe');
            $vencido30 = round(max(0, $pendientesVencidos - $creditosVencidos), 2);

            $docsPendientes = collect($comprobantesPorCuenta->get($cuenta->id, collect()))
                ->map(function (Comprobante $c) use ($saldosComprobantes) {
                    $pendiente = (float) ($saldosComprobantes[$c->id]['pendiente'] ?? 0);

                    return [
                        'id' => $c->id,
                        'tipo' => $c->tipo,
                        'total' => $pendiente,
                        'moneda' => $c->moneda,
                        'fecha_emision' => $c->fecha_emision?->format('Y-m-d'),
                        'arca_cae' => $c->arca_cae,
                        'is_credit' => false,
                    ];
                })
                ->values();
            $notasCredito = collect($notasCreditoPorCuenta->get($cuenta->id, collect()))
                ->map(fn (Comprobante $nota) => [
                    'id' => $nota->id,
                    'tipo' => $nota->tipo,
                    'total' => (float) $nota->total,
                    'pendiente' => (float) ($saldosComprobantes[$nota->id]['pendiente'] ?? 0),
                    'moneda' => $nota->moneda,
                    'fecha_emision' => $nota->fecha_emision?->format('Y-m-d'),
                    'arca_cae' => $nota->arca_cae,
                ])
                ->values();
            $preRecibos = collect($preRecibosPorCuenta->get($cuenta->tercero_id, collect()))
                ->map(fn (PreRecibo $preRecibo) => [
                    'id' => $preRecibo->id,
                    'empresa_id' => $preRecibo->empresa_id,
                    'empresa' => $preRecibo->empresa?->razon_social,
                    'estado' => $preRecibo->estado,
                    'moneda' => $preRecibo->moneda,
                    'total' => (float) $preRecibo->total,
                    'fecha' => $preRecibo->fecha?->format('Y-m-d'),
                ])
                ->values();
            $saldoGlobal = $saldosGlobales[$cuenta->tercero_id] ?? ['total_por_moneda' => [], 'saldos_por_empresa' => []];

            return [
                'id' => $cuenta->id,
                'empresa_id' => $cuenta->empresa_id,
                'empresa' => $cuenta->empresa?->razon_social,
                'numero_cliente' => $cuenta->numero_cliente,
                'razon_social' => $cuenta->tercero?->razon_social,
                'cuit' => $cuenta->tercero?->cuit,
                'zona' => $cuenta->zona?->nombre,
                'localidad' => $cuenta->localidad,
                'barrio' => $cuenta->barrio,
                'cobrador' => $cuenta->cobradores->pluck('name')->implode(', ') ?: ($cuenta->cobradorUser?->name ?? ''),
                'saldo' => $saldo,
                'saldo_total_global' => $saldoGlobal['total_por_moneda'],
                'saldos_por_empresa' => $saldoGlobal['saldos_por_empresa'],
                'vencido_30' => $vencido30,
                'resaltar' => $vencido30 > 0,
                'docs_pendientes' => $docsPendientes,
                'notas_credito' => $notasCredito,
                'docs_count' => $docsPendientes->count() + $notasCredito->count(),
                'docs_total' => round($docsPendientes->sum('total'), 2),
                'pre_recibos' => $preRecibos->all(),
                'pre_recibos_count' => $preRecibos->count(),
            ];
        })->filter(function (array $row) use ($filtro) {
            return match ($filtro) {
                'vencido' => $row['vencido_30'] > 0,
                'con_saldo' => abs($row['saldo']) > 0.01,
                'sin_saldo' => abs($row['saldo']) <= 0.01,
                'con_pre_recibos' => $row['pre_recibos_count'] > 0,
                default => true,
            };
        })->values();

        $totalGeneral = round($rows->sum('saldo'), 2);
        $totalVencido = round($rows->sum('vencido_30'), 2);
        $totalDocs = round($rows->sum('docs_total'), 2);

        return Inertia::render('Cobranzas/CuentaCorriente/Index', [
            'cuentas' => $rows,
            'totales' => [
                'general' => $totalGeneral,
                'vencido' => $totalVencido,
                'docs' => $totalDocs,
            ],
            'cutoff' => $cutoff,
            'zonas' => $zonas,
            'localidades' => $localidades,
            'barrios' => $barrios,
            'cobradores' => $cobradores,
            'puede_ver_todas_empresas' => $puedeVerTodasEmpresas,
            'filters' => [
                'filtro' => $filtro,
                'desde' => $desde !== '' ? $desde : null,
                'hasta' => $hasta !== '' ? $hasta : null,
                'zona_id' => $zonaId ?: null,
                'localidad' => $localidad ?: null,
                'barrio' => $barrio ?: null,
                'cobrador_user_id' => $cobradorUserId ?: null,
                'search' => $search,
                'ver_todas_empresas' => $verTodasEmpresas,
            ],
            'reportMeta' => [
                'vendedor_disponible' => false,
            ],
        ]);
    }
}
