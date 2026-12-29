<?php

namespace App\Services\Cobranzas;

use App\Models\ContrarreembolsoCobro;
use App\Models\ReciboItem;
use Illuminate\Support\Collection;

class CobranzasDiariasService
{
    /** @return array{diarias:array,totalesMedios:array} */
    public function resumen(int $empresaId, string $desde, string $hasta): array
    {
        $itemsRecibo = ReciboItem::query()
            ->whereHas('recibo', fn ($query) => $query
                ->where('empresa_id', $empresaId)
                ->where('estado', 'confirmado')
                ->whereBetween('fecha', [$desde, $hasta]))
            ->with('recibo:id,fecha')
            ->get(['id', 'recibo_id', 'medio', 'moneda', 'importe'])
            ->map(fn (ReciboItem $item) => [
                'fecha' => $item->recibo?->fecha?->format('Y-m-d') ?? '',
                'medio' => (string) $item->medio,
                'moneda' => (string) ($item->moneda ?: 'ARS'),
                'importe' => round((float) $item->importe, 2),
            ]);

        $itemsContrarreembolso = ContrarreembolsoCobro::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', 'confirmado')
            ->whereBetween('fecha', [$desde, $hasta])
            ->get(['fecha', 'medio', 'moneda', 'importe'])
            ->map(fn (ContrarreembolsoCobro $cobro) => [
                'fecha' => $cobro->fecha?->format('Y-m-d') ?? '',
                'medio' => (string) $cobro->medio,
                'moneda' => (string) ($cobro->moneda ?: 'ARS'),
                'importe' => round((float) $cobro->importe, 2),
            ]);

        $items = $itemsRecibo->concat($itemsContrarreembolso)->filter(fn (array $item) => $item['fecha'] !== '');
        $diarias = $items->groupBy(fn (array $item) => $item['fecha'].'|'.$item['moneda'])
            ->map(function (Collection $dia) {
                $total = round((float) $dia->sum('importe'), 2);
                $moneda = (string) $dia->first()['moneda'];
                $medios = $dia->groupBy('medio')->map(fn (Collection $medioItems, string $medio) => [
                    'medio' => $medio,
                    'importe' => round((float) $medioItems->sum('importe'), 2),
                    'porcentaje' => $total > 0 ? round((float) $medioItems->sum('importe') * 100 / $total, 2) : 0,
                ])->sortBy('medio')->values()->all();

                return [
                    'fecha' => (string) $dia->first()['fecha'],
                    'moneda' => $moneda,
                    'total' => $total,
                    'medios' => $medios,
                ];
            })->sortBy(fn (array $row) => $row['fecha'].'|'.$row['moneda'])->values()->all();

        $totalesMedios = $items->groupBy('moneda')->map(function (Collection $monedaItems, string $moneda) {
            $total = round((float) $monedaItems->sum('importe'), 2);
            $medios = $monedaItems->groupBy('medio')->map(fn (Collection $medioItems, string $medio) => [
                'medio' => $medio,
                'importe' => round((float) $medioItems->sum('importe'), 2),
                'porcentaje' => $total > 0 ? round((float) $medioItems->sum('importe') * 100 / $total, 2) : 0,
            ])->sortBy('medio')->values()->all();

            return ['moneda' => $moneda, 'total' => $total, 'medios' => $medios];
        })->sortBy('moneda')->values()->all();

        return ['diarias' => $diarias, 'totalesMedios' => $totalesMedios];
    }
}
