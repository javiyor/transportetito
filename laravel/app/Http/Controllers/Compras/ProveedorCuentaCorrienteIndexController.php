<?php

namespace App\Http\Controllers\Compras;

use App\Http\Controllers\Controller;
use App\Models\CtaCteMovimiento;
use App\Models\TerceroCuenta;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProveedorCuentaCorrienteIndexController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $filtro = (string) ($request->query('filtro') ?: 'con_saldo');
        $buscar = trim((string) ($request->query('buscar') ?: ''));

        $cuentas = TerceroCuenta::query()
            ->with(['tercero:id,cuit,razon_social,numero_cliente_global'])
            ->where('empresa_id', $empresaId)
            ->whereHas('movimientosCtaCte', fn ($q) => $q->whereIn('tipo', ['factura_proveedor', 'pago_proveedor']))
            ->whereExists(function ($q) use ($empresaId) {
                $q->selectRaw('1')
                    ->from('tercero_empresa as te')
                    ->whereColumn('te.tercero_cuenta_id', 'tercero_cuentas.id')
                    ->where('te.empresa_id', $empresaId)
                    ->where('te.es_proveedor', true);
            });

        if ($buscar !== '') {
            $cuentas->whereHas('tercero', function ($q) use ($buscar) {
                $q->where('razon_social', 'ilike', '%'.$buscar.'%')
                    ->orWhere('cuit', 'ilike', '%'.$buscar.'%');
            });
        }

        $cuentas = $cuentas
            ->get()
            ->sortBy(fn ($c) => $c->tercero?->razon_social ?? '');

        $movs = CtaCteMovimiento::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('tercero_cuenta_id', $cuentas->pluck('id'))
            ->whereIn('tipo', ['factura_proveedor', 'pago_proveedor', 'anulacion_op'])
            ->get()
            ->groupBy('tercero_cuenta_id');

        $rows = $cuentas->map(function (TerceroCuenta $cuenta) use ($movs) {
            $items = $movs->get($cuenta->id, collect());
            return [
                'id' => $cuenta->id,
                'numero_cliente' => $cuenta->numero_cliente,
                'razon_social' => $cuenta->tercero?->razon_social,
                'cuit' => $cuenta->tercero?->cuit,
                'saldo' => round((float) $items->sum('importe_signed'), 2),
            ];
        })->filter(function (array $row) use ($filtro) {
            return match ($filtro) {
                'con_saldo' => $row['saldo'] != 0,
                'sin_saldo' => $row['saldo'] == 0,
                default => true,
            };
        })->values();

        $totalAdeudado = round((float) $rows->sum('saldo'), 2);

        return Inertia::render('Compras/Proveedores/CuentaCorriente/Index', [
            'cuentas' => $rows,
            'totalAdeudado' => $totalAdeudado,
            'filters' => [
                'filtro' => $filtro,
                'buscar' => $buscar !== '' ? $buscar : null,
            ],
        ]);
    }
}
