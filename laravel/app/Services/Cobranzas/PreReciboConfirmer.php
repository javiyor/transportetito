<?php

namespace App\Services\Cobranzas;

use App\Models\Cheque;
use App\Models\CtaCteMovimiento;
use App\Models\PreRecibo;
use App\Models\Recibo;
use App\Services\Contabilidad\ContabilizadorService;
use App\Models\ReciboAplicacion;
use App\Models\ReciboItem;
use App\Mail\ReciboConfirmadoMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class PreReciboConfirmer
{
    public function __construct(private ContabilizadorService $contabilizador) {}

    public function confirm(PreRecibo $preRecibo, int $userId): Recibo
    {
        return DB::transaction(function () use ($preRecibo, $userId) {
            $preRecibo = PreRecibo::query()->whereKey($preRecibo->id)->lockForUpdate()->firstOrFail();
            $preRecibo->load(['items', 'aplicaciones']);

            $erroresValidacion = $this->erroresValidacion($preRecibo);
            if ($erroresValidacion !== []) {
                throw ValidationException::withMessages([
                    'pre_recibo' => implode(' ', $erroresValidacion),
                ]);
            }

            DB::table('empresas')->where('id', $preRecibo->empresa_id)->lockForUpdate()->first();
            $maxInterno = Recibo::query()->where('empresa_id', $preRecibo->empresa_id)->max('numero_interno') ?? 0;

            $recibo = Recibo::query()->create([
                'empresa_id' => $preRecibo->empresa_id,
                'deposito_id' => $preRecibo->deposito_id,
                'tercero_cuenta_id' => $preRecibo->tercero_cuenta_id,
                'pre_recibo_id' => $preRecibo->id,
                'sentido' => $preRecibo->sentido,
                'numero_interno' => $maxInterno + 1,
                'estado' => 'confirmado',
                'moneda' => $preRecibo->moneda,
                'cotizacion_ars' => $preRecibo->cotizacion_ars,
                'total' => $preRecibo->total,
                'fecha' => $preRecibo->fecha,
                'confirmado_por_user_id' => $userId,
                'retenciones' => $preRecibo->retenciones,
            ]);

            foreach ($preRecibo->items as $item) {
                $medio = match ($item->medio) {
                    'ef' => 'efectivo',
                    'transf' => 'transferencia',
                    default => $item->medio,
                };
                $reciboItem = ReciboItem::query()->create([
                    'recibo_id' => $recibo->id,
                    'medio' => $medio,
                    'moneda' => $item->moneda,
                    'cotizacion_ars' => $item->cotizacion_ars,
                    'importe' => $item->importe,
                    'detalle' => $item->detalle,
                ]);

                if (in_array($medio, ['cheque', 'cheque_propio', 'cheque_tercero'], true)) {
                    $detalle = $item->detalle ?? [];
                    Cheque::query()->create([
                        'empresa_id' => $preRecibo->empresa_id,
                        'tipo' => ! empty($detalle['numero']) && str_starts_with($detalle['numero'], 'E') ? 'echeq' : 'fisico',
                        'origen' => $medio === 'cheque_propio' ? 'propio' : 'tercero',
                        'numero' => $detalle['numero'] ?? null,
                        'banco' => $detalle['banco'] ?? null,
                        'importe' => $item->importe,
                        'moneda' => $item->moneda,
                        'titular' => $detalle['titular'] ?? null,
                        'fecha_emision' => $preRecibo->fecha,
                        'fecha_vencimiento' => $detalle['fecha_vencimiento'] ?? null,
                        'estado' => 'en_cartera',
                        'recibo_id' => $recibo->id,
                        'recibo_item_id' => $reciboItem->id,
                    ]);
                }
            }

            foreach ($preRecibo->aplicaciones as $ap) {
                ReciboAplicacion::query()->create([
                    'recibo_id' => $recibo->id,
                    'comprobante_id' => $ap->comprobante_id,
                    'modo' => $ap->modo,
                    'moneda' => $ap->moneda,
                    'cotizacion_ars' => $ap->cotizacion_ars,
                    'importe' => $ap->importe,
                ]);

                // Movimiento de cuenta corriente: cobro/pago reduce deuda (signed negativo en cobro)
                CtaCteMovimiento::query()->create([
                    'empresa_id' => $preRecibo->empresa_id,
                    'tercero_cuenta_id' => $preRecibo->tercero_cuenta_id,
                    'fecha' => $preRecibo->fecha,
                    'tipo' => $preRecibo->sentido === 'pago' ? 'pago' : 'cobro',
                    'moneda' => $ap->moneda,
                    'cotizacion_ars' => $ap->cotizacion_ars,
                    'importe_signed' => $preRecibo->sentido === 'pago' ? (float) $ap->importe : (float) (-1 * $ap->importe),
                    'referencia_tipo' => 'recibo',
                    'referencia_id' => $recibo->id,
                    'observacion' => $ap->modo === 'a_cuenta' ? 'A cuenta' : 'Aplicado a comprobante',
                ]);
            }

            $recibo->load(['items', 'cuenta', 'empresa']);
            $this->contabilizador->contabilizarCobro($recibo);

            $preRecibo->update(['estado' => 'confirmado']);

            return $recibo;
        });
    }

    /** @return array<int, string> */
    public function erroresValidacion(PreRecibo $preRecibo): array
    {
        $preRecibo->loadMissing(['items', 'aplicaciones']);
        $errores = [];

        if ($preRecibo->estado !== 'borrador') {
            $errores[] = 'El pre-recibo ya está confirmado.';
        }
        if ($preRecibo->items->isEmpty()) {
            $errores[] = 'No tiene valores recibidos.';
        }
        if ($preRecibo->aplicaciones->isEmpty()) {
            $errores[] = 'No tiene aplicaciones del cobro.';
        }

        $totalItems = round((float) $preRecibo->items->sum('importe'), 2);
        $totalAplicaciones = round((float) $preRecibo->aplicaciones->sum('importe'), 2);
        $totalEsperado = round((float) $preRecibo->total, 2);

        if (abs($totalItems - $totalEsperado) > 0.01) {
            $errores[] = 'La suma de los valores recibidos no coincide con el total.';
        }
        if (abs($totalAplicaciones - $totalEsperado) > 0.01) {
            $errores[] = 'La suma de las imputaciones no coincide con el total recibido.';
        }

        $monedasItems = $preRecibo->items->pluck('moneda')->filter()->unique();
        $monedasAplicaciones = $preRecibo->aplicaciones->pluck('moneda')->filter()->unique();
        if ($monedasItems->count() > 1 || ($monedasItems->isNotEmpty() && $monedasItems->first() !== $preRecibo->moneda)) {
            $errores[] = 'Los valores recibidos tienen monedas distintas a la moneda del pre-recibo.';
        }
        if ($monedasAplicaciones->count() > 1 || ($monedasAplicaciones->isNotEmpty() && $monedasAplicaciones->first() !== $preRecibo->moneda)) {
            $errores[] = 'Las imputaciones tienen monedas distintas a la moneda del pre-recibo.';
        }

        $mediosPermitidos = ['ef', 'efectivo', 'transf', 'transferencia', 'cheque', 'cheque_propio', 'cheque_tercero'];
        $mediosInvalidos = $preRecibo->items->pluck('medio')->reject(fn ($medio) => in_array($medio, $mediosPermitidos, true));
        if ($mediosInvalidos->isNotEmpty()) {
            $errores[] = 'Hay medios de cobro no reconocidos: '.$mediosInvalidos->unique()->implode(', ').'.';
        }

        return $errores;
    }

    public function sendEmail(Recibo $recibo): void
    {
        try {
            $cuenta = $recibo->cuenta()->with('tercero:id,razon_social,cuit')->first();
            $email = $cuenta?->email;
            if ($email) {
                Mail::to($email)->send(new ReciboConfirmadoMail($recibo));
            }
        } catch (\Throwable $e) {
            Log::error('Error enviando email de recibo', [
                'recibo_id' => $recibo->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function sendEmailIfRequested(Recibo $recibo, bool $sendEmail): void
    {
        if ($sendEmail) {
            $this->sendEmail($recibo);
        }
    }

}
