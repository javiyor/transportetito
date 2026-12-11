<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use RuntimeException;

class NotaFiscalImportes
{
    /** @return array{subtotal: float, iva: float, tributos: float, total: float, iva_pct: float} */
    public function desdeTotal(float $total, float $ivaPct): array
    {
        $total = round(abs($total), 2);
        $ivaPct = max(0, $ivaPct);
        $iva = $ivaPct > 0 ? round($total * $ivaPct / (100 + $ivaPct), 2) : 0.0;

        return [
            'subtotal' => round($total - $iva, 2),
            'iva' => $iva,
            'tributos' => 0.0,
            'total' => $total,
            'iva_pct' => $ivaPct,
        ];
    }

    /** @return array{subtotal: float, iva: float, tributos: float, total: float, iva_pct: float} */
    public function desdeComprobanteOrigen(Comprobante $origen, float $totalNota): array
    {
        $calculoOrigen = (array) data_get($origen->detalle_facturacion, 'calculo', []);
        $ivaOrigen = abs((float) ($calculoOrigen['iva'] ?? $origen->iva_total ?? 0));
        $tributosOrigen = abs((float) ($calculoOrigen['tributos_total'] ?? $origen->tributos_total ?? 0));
        $subtotalOrigen = abs((float) ($calculoOrigen['subtotal_gravado'] ?? $origen->subtotal ?? 0));
        $totalOrigen = abs((float) ($calculoOrigen['total'] ?? $origen->total ?? 0));

        if ($totalOrigen <= 0 || $totalNota <= 0) {
            throw new RuntimeException('No se puede calcular el desglose fiscal de la nota sin un total de origen válido.');
        }

        $factor = $totalNota / $totalOrigen;
        $iva = round($ivaOrigen * $factor, 2);
        $tributos = round($tributosOrigen * $factor, 2);
        $subtotal = round($totalNota - $iva - $tributos, 2);
        $ivaPct = (float) data_get($calculoOrigen, 'parametros.iva_pct', $calculoOrigen['iva_pct'] ?? 0);
        if ($ivaPct > 0 && $ivaPct <= 1) {
            $ivaPct *= 100;
        }
        if ($ivaPct <= 0 && $subtotalOrigen > 0) {
            $ivaPct = round(($ivaOrigen / $subtotalOrigen) * 100, 2);
        }

        return [
            'subtotal' => $subtotal,
            'iva' => $iva,
            'tributos' => $tributos,
            'total' => round($totalNota, 2),
            'iva_pct' => $ivaPct,
        ];
    }
}
