<?php

namespace App\Services\Cobranzas;

use App\Models\CtaCteMovimiento;
use App\Models\TerceroCuenta;
use App\Models\User;
use Illuminate\Support\Collection;

class SaldoClienteGlobalService
{
    /** @return array<int, array{saldos_por_empresa:array,total_por_moneda:array}> */
    public function calcularParaCuentas(Collection $cuentasVisibles, User $user): array
    {
        $terceroIds = $cuentasVisibles->pluck('tercero_id')->filter()->unique()->values();
        if ($terceroIds->isEmpty()) {
            return [];
        }

        $query = TerceroCuenta::query()
            ->with('empresa:id,razon_social')
            ->whereIn('tercero_id', $terceroIds);

        if (! $user->hasRole('admin')) {
            $query->where(function ($scope) use ($user, $cuentasVisibles) {
                $scope->whereIn('id', $cuentasVisibles->pluck('id'));
                if ($user->hasRole('cobrador')) {
                    $scope->orWhere('cobrador_user_id', $user->id)
                        ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id));
                } else {
                    $scope->orWhere('empresa_id', (int) $user->current_empresa_id);
                }
            });
        }

        $cuentas = $query->get(['id', 'empresa_id', 'tercero_id']);
        $movimientos = CtaCteMovimiento::query()
            ->whereIn('tercero_cuenta_id', $cuentas->pluck('id'))
            ->get(['tercero_cuenta_id', 'moneda', 'importe_signed'])
            ->groupBy('tercero_cuenta_id');

        return $cuentas->groupBy('tercero_id')->map(function (Collection $cuentasTercero) use ($movimientos): array {
            $saldosPorEmpresa = $cuentasTercero->map(function (TerceroCuenta $cuenta) use ($movimientos): array {
                $movimientosCuenta = $movimientos->get($cuenta->id, collect());
                $saldos = $movimientosCuenta->groupBy(fn ($movimiento) => $movimiento->moneda ?: 'ARS')
                    ->map(fn (Collection $items, string $moneda) => [
                        'moneda' => $moneda,
                        'saldo' => round((float) $items->sum('importe_signed'), 2),
                    ])
                    ->sortBy('moneda')
                    ->values();

                return [
                    'empresa_id' => (int) $cuenta->empresa_id,
                    'empresa' => $cuenta->empresa?->razon_social ?? 'Empresa '.$cuenta->empresa_id,
                    'cuenta_id' => (int) $cuenta->id,
                    'saldos' => $saldos->all(),
                ];
            })->sortBy('empresa')->values();

            $totalPorMoneda = $saldosPorEmpresa
                ->flatMap(fn (array $empresa) => $empresa['saldos'])
                ->groupBy('moneda')
                ->map(fn (Collection $items, string $moneda) => [
                    'moneda' => $moneda,
                    'saldo' => round((float) $items->sum('saldo'), 2),
                ])
                ->sortBy('moneda')
                ->values();

            return [
                'saldos_por_empresa' => $saldosPorEmpresa->all(),
                'total_por_moneda' => $totalPorMoneda->all(),
            ];
        })->all();
    }
}
