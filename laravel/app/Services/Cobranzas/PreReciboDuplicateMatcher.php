<?php

namespace App\Services\Cobranzas;

use App\Models\PreRecibo;
use App\Models\Recibo;
use App\Models\TerceroCuenta;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PreReciboDuplicateMatcher
{
    /** @return Collection<int, Recibo> */
    public function coincidentes(PreRecibo $preRecibo, TerceroCuenta $cuentaDestino): Collection
    {
        $preRecibo->loadMissing('items');
        if ($preRecibo->items->isEmpty()) {
            return new Collection;
        }

        $firmaPreRecibo = $this->firmaPagos($preRecibo->items);

        return Recibo::query()
            ->where('empresa_id', $cuentaDestino->empresa_id)
            ->where('tercero_cuenta_id', $cuentaDestino->id)
            ->where('sentido', $preRecibo->sentido)
            ->where('estado', '!=', 'anulada')
            ->whereNull('pre_recibo_id')
            ->whereDate('fecha', $preRecibo->fecha->toDateString())
            ->where('moneda', $preRecibo->moneda)
            ->where('total', $preRecibo->total)
            ->with('items')
            ->orderBy('numero_interno')
            ->get()
            ->filter(fn (Recibo $recibo) => $this->firmaPagos($recibo->items) === $firmaPreRecibo)
            ->values();
    }

    public function vincular(PreRecibo $preRecibo, Recibo $recibo, TerceroCuenta $cuentaDestino): Recibo
    {
        return DB::transaction(function () use ($preRecibo, $recibo, $cuentaDestino) {
            $preRecibo = PreRecibo::query()->whereKey($preRecibo->id)->lockForUpdate()->firstOrFail();
            $preRecibo->load('items');
            $recibo = Recibo::query()->whereKey($recibo->id)->lockForUpdate()->with('items')->firstOrFail();

            if ($preRecibo->estado !== 'borrador') {
                throw ValidationException::withMessages([
                    'pre_recibo' => 'Este pre-recibo ya fue procesado.',
                ]);
            }

            if ((int) $recibo->empresa_id !== (int) $cuentaDestino->empresa_id
                || (int) $recibo->tercero_cuenta_id !== (int) $cuentaDestino->id
                || $recibo->estado === 'anulada'
                || $recibo->pre_recibo_id !== null
                || ! $this->coincideEnDatos($preRecibo, $recibo)) {
                throw ValidationException::withMessages([
                    'recibo_id' => 'El recibo ya no coincide con este pre-recibo o ya fue vinculado.',
                ]);
            }

            $recibo->update(['pre_recibo_id' => $preRecibo->id]);
            $preRecibo->update(['estado' => 'confirmado']);

            return $recibo;
        });
    }

    private function coincideEnDatos(PreRecibo $preRecibo, Recibo $recibo): bool
    {
        return $recibo->sentido === $preRecibo->sentido
            && $recibo->fecha?->toDateString() === $preRecibo->fecha?->toDateString()
            && $recibo->moneda === $preRecibo->moneda
            && round((float) $recibo->total, 2) === round((float) $preRecibo->total, 2)
            && $this->firmaPagos($recibo->items) === $this->firmaPagos($preRecibo->items);
    }

    /** @param iterable<object> $items
     *  @return array<int, array<int, string>>
     */
    private function firmaPagos(iterable $items): array
    {
        $firma = collect($items)->map(function ($item): array {
            $medio = match (strtolower((string) $item->medio)) {
                'ef', 'efectivo' => 'efectivo',
                'transf', 'transferencia' => 'transferencia',
                'cheque', 'cheque_tercero' => 'cheque_tercero',
                default => strtolower((string) $item->medio),
            };
            $detalle = (array) ($item->detalle ?? []);
            $row = [$medio, number_format((float) $item->importe, 2, '.', '')];

            if (in_array($medio, ['cheque_tercero', 'cheque_propio'], true)) {
                $row[] = strtolower((string) ($detalle['tipo'] ?? 'fisico'));
                $row[] = mb_strtolower(trim((string) ($detalle['numero'] ?? '')));
                $row[] = mb_strtolower(trim((string) ($detalle['banco'] ?? '')));
            }

            return $row;
        })->all();

        usort($firma, fn (array $a, array $b) => $a <=> $b);

        return $firma;
    }
}
