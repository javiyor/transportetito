<?php

namespace App\Services\Cobranzas;

use App\Mail\ReciboConfirmadoMail;
use App\Models\AsientoContable;
use App\Models\AsientoLinea;
use App\Models\Cheque;
use App\Models\CtaCteMovimiento;
use App\Models\CuentaContable;
use App\Models\Empresa;
use App\Models\PreRecibo;
use App\Models\Recibo;
use App\Models\ReciboAplicacion;
use App\Models\ReciboItem;
use App\Services\Mail\CompanyEmailRecipients;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PreReciboConfirmer
{
    public function __construct(private CompanyEmailRecipients $emailRecipients) {}

    public function actualizarMediosPago(PreRecibo $preRecibo, array $items): void
    {
        $data = Validator::make(['items' => $items], [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.medio' => ['required', 'in:efectivo,transferencia,cheque_tercero,cheque_propio'],
            'items.*.cheque_tipo' => ['nullable', 'in:fisico,echeq'],
            'items.*.cheque_numero' => ['nullable', 'string', 'max:64'],
            'items.*.cheque_banco' => ['nullable', 'string', 'max:255'],
            'items.*.cheque_titular' => ['nullable', 'string', 'max:255'],
            'items.*.cheque_fecha_vencimiento' => ['nullable', 'date'],
            'items.*.referencia' => ['nullable', 'string', 'max:255'],
        ])->validate();

        foreach ($data['items'] as $index => $item) {
            if (! in_array($item['medio'], ['cheque_tercero', 'cheque_propio'], true)) {
                continue;
            }

            foreach (['cheque_tipo', 'cheque_numero', 'cheque_banco', 'cheque_fecha_vencimiento'] as $field) {
                if (trim((string) ($item[$field] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        "items.{$index}.{$field}" => 'Completá tipo, número, banco y vencimiento del cheque.',
                    ]);
                }
            }
        }

        DB::transaction(function () use ($preRecibo, $data): void {
            $lockedPreRecibo = PreRecibo::query()->whereKey($preRecibo->id)->lockForUpdate()->firstOrFail();
            if ($lockedPreRecibo->estado !== 'borrador') {
                throw ValidationException::withMessages([
                    'pre_recibo' => 'Solo se pueden modificar los medios de pago de un pre-recibo pendiente.',
                ]);
            }

            $itemsExistentes = $lockedPreRecibo->items()->lockForUpdate()->get()->keyBy('id');
            $idsEnviados = collect($data['items'])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            if ($idsEnviados->all() !== $itemsExistentes->keys()->map(fn ($id) => (int) $id)->sort()->values()->all()) {
                throw ValidationException::withMessages([
                    'items' => 'La lista de valores del pre-recibo cambió. Recargá la página e intentá nuevamente.',
                ]);
            }

            foreach ($data['items'] as $itemData) {
                $item = $itemsExistentes->get((int) $itemData['id']);
                $detalle = (array) ($item->detalle ?? []);
                foreach (['tipo', 'numero', 'banco', 'titular', 'fecha_vencimiento', 'referencia'] as $key) {
                    unset($detalle[$key]);
                }

                if (in_array($itemData['medio'], ['cheque_tercero', 'cheque_propio'], true)) {
                    $detalle['tipo'] = $itemData['cheque_tipo'];
                    $detalle['numero'] = trim($itemData['cheque_numero']);
                    $detalle['banco'] = trim($itemData['cheque_banco']);
                    $detalle['titular'] = trim((string) ($itemData['cheque_titular'] ?? '')) ?: null;
                    $detalle['fecha_vencimiento'] = $itemData['cheque_fecha_vencimiento'];
                } elseif (trim((string) ($itemData['referencia'] ?? '')) !== '') {
                    $detalle['referencia'] = trim($itemData['referencia']);
                }

                $item->update([
                    'medio' => $itemData['medio'],
                    'detalle' => $detalle,
                ]);
            }
        });
    }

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
                $reciboItem = ReciboItem::query()->create([
                    'recibo_id' => $recibo->id,
                    'medio' => $item->medio,
                    'moneda' => $item->moneda,
                    'cotizacion_ars' => $item->cotizacion_ars,
                    'importe' => $item->importe,
                    'detalle' => $item->detalle,
                ]);

                if (in_array($item->medio, ['cheque', 'cheque_propio', 'cheque_tercero'], true)) {
                    $detalle = $item->detalle ?? [];
                    Cheque::query()->create([
                        'empresa_id' => $preRecibo->empresa_id,
                        'tipo' => ($detalle['tipo'] ?? null) === 'echeq'
                            || (! empty($detalle['numero']) && str_starts_with($detalle['numero'], 'E'))
                            ? 'echeq'
                            : 'fisico',
                        'origen' => $item->medio === 'cheque_propio' ? 'propio' : 'tercero',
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

            $this->createAsiento($preRecibo, $recibo);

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
            $recibo->loadMissing(['cuenta.tercero:id,razon_social,cuit', 'empresa']);
            $emails = $recibo->empresa
                ? $this->emailRecipients->resolve($recibo->empresa, 'pre_recibos', $recibo->cuenta?->emailAddressesFor('pre_recibos') ?? [])
                : [];
            if ($emails !== []) {
                Mail::to($emails)->send(new ReciboConfirmadoMail($recibo));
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

    private function createAsiento(PreRecibo $preRecibo, Recibo $recibo): void
    {
        $asiento = AsientoContable::query()->create([
            'empresa_id' => $preRecibo->empresa_id,
            'fecha' => $preRecibo->fecha,
            'moneda' => $preRecibo->moneda,
            'estado' => 'confirmado',
            'referencia_tipo' => 'recibo',
            'referencia_id' => $recibo->id,
            'descripcion' => 'Recibo '.$recibo->id,
        ]);

        // Seleccion simple de cuentas contables minimas por medio
        $cuentaClientes = $this->getOrCreateCuenta($preRecibo->empresa_id, '1101', 'Clientes', 'activo');
        $cuentaCaja = $this->getOrCreateCuenta($preRecibo->empresa_id, '1001', 'Caja', 'activo');
        $cuentaBanco = $this->getOrCreateCuenta($preRecibo->empresa_id, '1002', 'Banco', 'activo');
        $cuentaValores = $this->getOrCreateCuenta($preRecibo->empresa_id, '1003', 'Valores a depositar', 'activo');

        $total = (float) $preRecibo->total;
        $retenciones = $preRecibo->retenciones ?: [];
        $retencionesSum = 0;
        $retencionesNorm = [];
        if (isset($retenciones['iibb']) || isset($retenciones['iva']) || isset($retenciones['ganancias'])) {
            foreach (['iibb', 'iva', 'ganancias'] as $k) {
                if (!empty($retenciones[$k]['importe']) && (float) $retenciones[$k]['importe'] > 0) {
                    $retencionesNorm[] = ['tipo' => $k, 'importe' => (float) $retenciones[$k]['importe']];
                }
            }
        } else {
            foreach ($retenciones as $ret) {
                if (is_array($ret) && isset($ret['importe'])) $retencionesNorm[] = $ret;
            }
        }
        foreach ($retencionesNorm as $ret) {
            $tipo = $ret['tipo'] ?? '';
            $importeRet = (float) ($ret['importe'] ?? 0);
            if ($importeRet <= 0) continue;
            $claveRet = match ($tipo) {
                'ganancias' => 'retenciones_ganancias',
                'iibb' => 'retenciones_iibb',
                'iva' => 'retenciones_iva',
                default => null,
            };
            $cuentaRet = null;
            if ($claveRet === 'retenciones_iva') {
                $cuentaRet = Empresa::query()->find($preRecibo->empresa_id)?->getCuentaContable('retenciones_iva');
            } elseif ($claveRet === 'retenciones_ganancias') {
                $cuentaRet = Empresa::query()->find($preRecibo->empresa_id)?->getCuentaContable('retenciones_ganancias')
                    ?? $this->getOrCreateCuenta($preRecibo->empresa_id, '2303', $tipo, 'activo');
            } elseif ($claveRet === 'retenciones_iibb') {
                $cuentaRet = Empresa::query()->find($preRecibo->empresa_id)?->getCuentaContable('retenciones_iibb')
                    ?? $this->getOrCreateCuenta($preRecibo->empresa_id, '1.03.003.004.100', 'Ret. ISIB Santa Fe', 'activo');
            }
            if ($claveRet === 'retenciones_iva' && ! $cuentaRet) {
                throw new \RuntimeException("Cuenta contable no configurada para retención IVA (empresa {$preRecibo->empresa_id}).");
            }
            // Fallback: usar cuenta genérica si no hay mapeo
            if (!$cuentaRet) {
                $cuentaRet = $this->getOrCreateCuenta($preRecibo->empresa_id, '2303', 'Retenciones', 'activo');
            }
            AsientoLinea::query()->create([
                'asiento_id' => $asiento->id,
                'cuenta_contable_id' => $cuentaRet->id,
                'tercero_cuenta_id' => null,
                'debe' => $importeRet,
                'haber' => 0,
                'descripcion' => 'Ret '.($tipo ?: 'retencion'),
            ]);
            $retencionesSum += $importeRet;
        }
        $totalGross = $total + $retencionesSum;

        // Debe: medios de cobro (agrupado por tipo)
        $sumaEfectivo = (float) $preRecibo->items->whereIn('medio', ['ef', 'efectivo'])->sum('importe');
        $sumaTransfer = (float) $preRecibo->items->whereIn('medio', ['transf', 'transferencia'])->sum('importe');
        $sumaCheques = (float) $preRecibo->items->whereIn('medio', ['cheque', 'cheque_propio', 'cheque_tercero'])->sum('importe');

        if ($sumaEfectivo > 0) {
            AsientoLinea::query()->create([
                'asiento_id' => $asiento->id,
                'cuenta_contable_id' => $cuentaCaja->id,
                'tercero_cuenta_id' => null,
                'debe' => $sumaEfectivo,
                'haber' => 0,
                'descripcion' => 'Cobro efectivo',
            ]);
        }

        if ($sumaTransfer > 0) {
            AsientoLinea::query()->create([
                'asiento_id' => $asiento->id,
                'cuenta_contable_id' => $cuentaBanco->id,
                'tercero_cuenta_id' => null,
                'debe' => $sumaTransfer,
                'haber' => 0,
                'descripcion' => 'Cobro transferencia',
            ]);
        }

        if ($sumaCheques > 0) {
            AsientoLinea::query()->create([
                'asiento_id' => $asiento->id,
                'cuenta_contable_id' => $cuentaValores->id,
                'tercero_cuenta_id' => null,
                'debe' => $sumaCheques,
                'haber' => 0,
                'descripcion' => 'Cobro cheques',
            ]);
        }

        // Haber: clientes (total + retenciones para que quede saldado)
        AsientoLinea::query()->create([
            'asiento_id' => $asiento->id,
            'cuenta_contable_id' => $cuentaClientes->id,
            'tercero_cuenta_id' => $preRecibo->tercero_cuenta_id,
            'debe' => 0,
            'haber' => $totalGross,
            'descripcion' => 'Aplicacion a clientes',
        ]);
    }

    private function getOrCreateCuenta(int $empresaId, string $codigo, string $nombre, string $tipo): CuentaContable
    {
        return CuentaContable::query()->firstOrCreate(
            ['empresa_id' => $empresaId, 'codigo' => $codigo],
            ['nombre' => $nombre, 'tipo' => $tipo, 'activo' => true]
        );
    }
}
