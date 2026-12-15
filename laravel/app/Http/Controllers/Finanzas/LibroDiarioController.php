<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AsientoLinea;
use App\Models\Banco;
use App\Models\CuentaContable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LibroDiarioController extends Controller
{
    public function index(Request $request): Response
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);

        $query = AsientoContable::query()
            ->with(['lineas.cuentaContable', 'lineas.terceroCuenta.tercero', 'lineas.banco:id,nombre'])
            ->where('empresa_id', $empresaId);

        $asientoId = (int) $request->query('asiento_id', 0);
        $fechaDesde = $asientoId > 0
            ? null
            : (string) $request->query('fecha_desde', now()->startOfMonth()->toDateString());
        $fechaHasta = $asientoId > 0
            ? null
            : (string) $request->query('fecha_hasta', now()->toDateString());
        $cuentaId = $asientoId > 0 ? null : $request->query('cuenta_contable_id');
        if ($asientoId > 0) {
            $query->whereKey($asientoId);
        } else {
            $query->whereDate('fecha', '>=', $fechaDesde)
                ->whereDate('fecha', '<=', $fechaHasta);
            if ($cuentaId) {
                $query->whereHas('lineas', fn ($q) => $q->where('cuenta_contable_id', $cuentaId));
            }
            if ($request->boolean('sin_balancear')) {
                $query->whereIn('asientos_contables.id', function ($q) {
                    $q->from('asiento_lineas')
                        ->select('asiento_id')
                        ->groupBy('asiento_id')
                        ->havingRaw('SUM(debe) != SUM(haber)');
                });
            }
        }

        $asientos = $query->orderByDesc('fecha')->orderByDesc('id')->paginate(20)->withQueryString();

        $lineasTotales = AsientoLinea::query()
            ->join('asientos_contables', 'asientos_contables.id', '=', 'asiento_lineas.asiento_id')
            ->where('asientos_contables.empresa_id', $empresaId)
            ->when($asientoId > 0, fn ($q) => $q->where('asientos_contables.id', $asientoId))
            ->when($asientoId <= 0, fn ($q) => $q
                ->whereDate('asientos_contables.fecha', '>=', $fechaDesde)
                ->whereDate('asientos_contables.fecha', '<=', $fechaHasta)
                ->when($cuentaId, fn ($qq) => $qq->where('asiento_lineas.cuenta_contable_id', $cuentaId))
                ->when($request->boolean('sin_balancear'), fn ($qq) => $qq->whereIn('asiento_lineas.asiento_id', function ($subquery) use ($empresaId) {
                    $subquery->from('asiento_lineas as lineas_balanceo')
                        ->join('asientos_contables as asientos_balanceo', 'asientos_balanceo.id', '=', 'lineas_balanceo.asiento_id')
                        ->where('asientos_balanceo.empresa_id', $empresaId)
                        ->select('lineas_balanceo.asiento_id')
                        ->groupBy('lineas_balanceo.asiento_id')
                        ->havingRaw('ROUND(SUM(lineas_balanceo.debe - lineas_balanceo.haber), 2) <> 0');
                })));
        $totales = [
            'debe' => round((float) $lineasTotales->sum('asiento_lineas.debe'), 2),
            'haber' => round((float) $lineasTotales->sum('asiento_lineas.haber'), 2),
        ];

        return Inertia::render('Finanzas/LibroDiario/Index', [
            'asientos' => $asientos,
            'editAsientoId' => $asientoId ?: null,
            'cuentasContables' => CuentaContable::query()
                ->where('empresa_id', $empresaId)
                ->where('activo', true)
                ->whereNotIn('nivel', ['capitulo', 'rubro'])
                ->orderBy('codigo')
                ->get(['id', 'codigo', 'codigo_completo', 'nombre', 'nivel']),
            'filtros' => [
                'fecha_desde' => $fechaDesde ?? '',
                'fecha_hasta' => $fechaHasta ?? '',
                'cuenta_contable_id' => $cuentaId ?? '',
            ],
            'totales' => $totales,
            'bancos' => Banco::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'es_propio']),
        ]);
    }
}
