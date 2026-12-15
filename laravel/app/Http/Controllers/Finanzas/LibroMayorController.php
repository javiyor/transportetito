<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoLinea;
use App\Models\CuentaContable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LibroMayorController extends Controller
{
    public function index(Request $request): Response
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);

        $cuentas = CuentaContable::query()
            ->where('empresa_id', $empresaId)
            ->where('activo', true)
            ->where('contabilizable', true)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'codigo_completo', 'nombre', 'naturaleza']);

        $cuentaId = $request->query('cuenta_contable_id');
        $cuentaSeleccionada = null;
        $movimientos = null;
        $saldo = null;

        if ($cuentaId) {
            $cuentaSeleccionada = CuentaContable::query()
                ->where('empresa_id', $empresaId)
                ->findOrFail($cuentaId);

            $base = fn () => AsientoLinea::query()
                ->where('cuenta_contable_id', $cuentaSeleccionada->id)
                ->whereHas('asiento', fn ($q) => $q->where('empresa_id', $empresaId));
            $fechaDesde = $request->query('fecha_desde');
            $fechaHasta = $request->query('fecha_hasta');
            $query = $base()->with(['asiento', 'terceroCuenta.tercero']);

            if ($fechaDesde) {
                $query->whereHas('asiento', fn ($q) => $q->where('empresa_id', $empresaId)->whereDate('fecha', '>=', $fechaDesde));
            }
            if ($fechaHasta) {
                $query->whereHas('asiento', fn ($q) => $q->where('empresa_id', $empresaId)->whereDate('fecha', '<=', $fechaHasta));
            }

            $totalesQuery = $base()
                ->when($fechaDesde, fn ($q) => $q->whereHas('asiento', fn ($qq) => $qq->where('empresa_id', $empresaId)->whereDate('fecha', '>=', $fechaDesde)))
                ->when($fechaHasta, fn ($q) => $q->whereHas('asiento', fn ($qq) => $qq->where('empresa_id', $empresaId)->whereDate('fecha', '<=', $fechaHasta)));
            $totalDebe = round((float) (clone $totalesQuery)->sum('debe'), 2);
            $totalHaber = round((float) (clone $totalesQuery)->sum('haber'), 2);

            $movimientos = $query->orderBy('id')->paginate(30)->withQueryString();

            $esDeudora = $cuentaSeleccionada->naturaleza === 'deudor';
            $saldoNeto = $esDeudora
                ? round($totalDebe - $totalHaber, 2)
                : round($totalHaber - $totalDebe, 2);

            $saldo = [
                'debe' => $totalDebe,
                'haber' => $totalHaber,
                'saldo' => $saldoNeto,
                'naturaleza' => $esDeudora ? 'Deudor' : 'Acreedor',
            ];
        }

        return Inertia::render('Finanzas/LibroMayor/Index', [
            'cuentas' => $cuentas,
            'cuentaSeleccionada' => $cuentaSeleccionada,
            'movimientos' => $movimientos,
            'saldo' => $saldo,
            'filtros' => [
                'cuenta_contable_id' => $request->query('cuenta_contable_id', ''),
                'fecha_desde' => $request->query('fecha_desde', ''),
                'fecha_hasta' => $request->query('fecha_hasta', ''),
            ],
        ]);
    }
}
