<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\Banco;
use App\Models\Empresa;
use App\Models\MovimientoBancario;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MovimientoBancarioReporteController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'banco_id' => ['nullable', 'integer', 'exists:bancos,id'],
            'tipo' => ['nullable', 'in:ingreso,egreso,gasto_bancario'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
        ]);
        if (! empty($data['desde']) && ! empty($data['hasta']) && $data['desde'] > $data['hasta']) {
            throw ValidationException::withMessages(['hasta' => 'La fecha hasta debe ser igual o posterior a desde.']);
        }

        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $empresa = Empresa::query()->findOrFail($empresaId);
        $query = MovimientoBancario::query()
            ->with('banco:id,nombre')
            ->where('empresa_id', $empresaId)
            ->whereHas('banco', fn ($banco) => $banco->where('es_propio', true))
            ->when(! empty($data['banco_id']), fn ($movimientos) => $movimientos->where('banco_id', $data['banco_id']))
            ->when(! empty($data['tipo']), fn ($movimientos) => $movimientos->where('tipo', $data['tipo']))
            ->when(! empty($data['desde']), fn ($movimientos) => $movimientos->whereDate('fecha', '>=', $data['desde']))
            ->when(! empty($data['hasta']), fn ($movimientos) => $movimientos->whereDate('fecha', '<=', $data['hasta']))
            ->orderBy('fecha')
            ->orderBy('id');

        $movimientos = $query->get();
        $bancoNombre = ! empty($data['banco_id']) ? Banco::query()->where('es_propio', true)->whereKey($data['banco_id'])->value('nombre') : null;
        $porMes = $movimientos->groupBy(fn (MovimientoBancario $movimiento) => $movimiento->fecha?->format('Y-m') ?? 'sin-fecha')
            ->map(function ($items, string $mes) {
                $porMoneda = $items->groupBy('moneda')->map(function ($monedaItems, string $moneda) {
                    $ingresos = round((float) $monedaItems->where('tipo', 'ingreso')->sum('importe'), 2);
                    $egresos = round((float) $monedaItems->reject(fn (MovimientoBancario $movimiento) => $movimiento->tipo === 'ingreso')->sum('importe'), 2);

                    return [
                        'moneda' => $moneda,
                        'ingresos' => $ingresos,
                        'egresos' => $egresos,
                        'neto' => round($ingresos - $egresos, 2),
                    ];
                })->values();

                return [
                    'mes' => $mes,
                    'items' => $items,
                    'totales' => $porMoneda,
                ];
            })->values();
        $totales = $movimientos->groupBy('moneda')->map(function ($items, string $moneda) {
            $ingresos = round((float) $items->where('tipo', 'ingreso')->sum('importe'), 2);
            $egresos = round((float) $items->reject(fn (MovimientoBancario $movimiento) => $movimiento->tipo === 'ingreso')->sum('importe'), 2);

            return [
                'moneda' => $moneda,
                'ingresos' => $ingresos,
                'egresos' => $egresos,
                'neto' => round($ingresos - $egresos, 2),
            ];
        })->values();

        return Pdf::loadView('finanzas.movimientos-bancarios.reporte', [
            'empresa' => $empresa,
            'porMes' => $porMes,
            'totales' => $totales,
            'filtros' => [
                'banco' => $bancoNombre,
                'tipo' => $data['tipo'] ?? null,
                'desde' => $data['desde'] ?? null,
                'hasta' => $data['hasta'] ?? null,
            ],
            'fechaGeneracion' => now(),
        ])->setPaper('a4', 'landscape')->stream('reporte-movimientos-bancarios.pdf');
    }
}
