<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AsientoLinea;
use App\Models\AuditLog;
use App\Models\CtaCteMovimiento;
use App\Models\Recibo;
use App\Models\ReciboAplicacion;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Contabilidad\ContabilizadorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReciboRetencionesUpdateController extends Controller
{
    public function __invoke(Request $request, Recibo $recibo, ContabilizadorService $contabilizador, CuentaCorrienteAccess $access): RedirectResponse
    {
        $cuenta = $recibo->cuenta()->firstOrFail();
        abort_unless((int) $recibo->empresa_id === (int) $cuenta->empresa_id, 404);
        abort_unless($access->puedeAcceder($request->user(), $cuenta), 404);
        if ($recibo->estado === 'anulada') {
            return back()->with('flash.error', 'No se pueden editar retenciones de un recibo anulado.');
        }

        $data = $request->validate([
            'retenciones' => ['nullable', 'array'],
            'retenciones.iibb' => ['nullable', 'array'],
            'retenciones.iibb.descripcion' => ['nullable', 'string', 'max:255'],
            'retenciones.iibb.importe' => ['nullable', 'numeric', 'min:0'],
            'retenciones.iva' => ['nullable', 'array'],
            'retenciones.iva.descripcion' => ['nullable', 'string', 'max:255'],
            'retenciones.iva.importe' => ['nullable', 'numeric', 'min:0'],
            'retenciones.ganancias' => ['nullable', 'array'],
            'retenciones.ganancias.descripcion' => ['nullable', 'string', 'max:255'],
            'retenciones.ganancias.importe' => ['nullable', 'numeric', 'min:0'],
        ]);

        $retenciones = $data['retenciones'] ?? null;

        if ($retenciones) {
            $hasData = false;
            foreach (['iibb', 'iva', 'ganancias'] as $k) {
                // Normalizar importe vacío a 0 y limpiar
                if (isset($retenciones[$k]['importe']) && (string) $retenciones[$k]['importe'] === '') {
                    $retenciones[$k]['importe'] = null;
                }
                if (! empty($retenciones[$k]['importe']) && (float) $retenciones[$k]['importe'] > 0) {
                    $retenciones[$k]['importe'] = (float) $retenciones[$k]['importe'];
                    $hasData = true;
                } else {
                    unset($retenciones[$k]);
                }
            }
            if (! $hasData) {
                $retenciones = null;
            }
        }

        try {
            DB::transaction(function () use ($request, $recibo, $retenciones, $contabilizador) {
            $recibo = Recibo::query()->whereKey($recibo->id)->lockForUpdate()->firstOrFail();
            if ($recibo->estado === 'anulada') {
                throw ValidationException::withMessages(['retenciones' => 'No se pueden editar retenciones de un recibo anulado.']);
            }
            $oldRetenciones = $recibo->retenciones;
            $oldAplicaciones = $recibo->aplicaciones()->get(['id', 'comprobante_id', 'modo', 'importe'])->map(fn ($aplicacion) => [
                'id' => $aplicacion->id,
                'comprobante_id' => $aplicacion->comprobante_id,
                'modo' => $aplicacion->modo,
                'importe' => (float) $aplicacion->importe,
            ])->all();
            $oldSum = 0.0;
            if (is_array($oldRetenciones)) {
                foreach (['iibb', 'iva', 'ganancias'] as $k) {
                    $oldSum += (float) ($oldRetenciones[$k]['importe'] ?? 0);
                }
                if ($oldSum == 0) {
                    foreach ($oldRetenciones as $valor) {
                        if (is_array($valor) && isset($valor['importe'])) {
                            $oldSum += (float) $valor['importe'];
                        }
                    }
                }
            }
            $newSum = round((float) collect($retenciones ?? [])->sum(fn ($valor) => is_array($valor) ? ($valor['importe'] ?? 0) : 0), 2);
            $delta = round($newSum - $oldSum, 2);
            $recibo->update(['retenciones' => $retenciones]);

            // Actualizar CtaCte y Aplicaciones para que el comprobante quede saldado
            if (abs($delta) > 0.001) {
                $recibo->load(['aplicaciones.comprobante', 'items']);

                // 1) Actualizar la primera aplicación a factura para cubrir el delta (retenciones)
                $aplicacionFactura = $recibo->aplicaciones()->whereNotNull('comprobante_id')->where('modo', 'a_factura')->first();
                if ($aplicacionFactura && $aplicacionFactura->comprobante) {
                    $comprobanteTotal = (float) $aplicacionFactura->comprobante->total;
                    $nuevoImporteAplicacion = round(max(0, min($comprobanteTotal, (float) $aplicacionFactura->importe + $delta)), 2);
                    // No superar el total del comprobante
                    $aplicacionFactura->update(['importe' => $nuevoImporteAplicacion]);

                    // Actualizar el CtaCteMovimiento correspondiente a esa aplicación
                    // En flujo CuentaCorriente: hay un único movimiento con referencia_id = recibo.id
                    // En flujo PreRecibo: hay movimientos por cada aplicación
                    $movs = CtaCteMovimiento::query()
                        ->where('empresa_id', $recibo->empresa_id)
                        ->where('referencia_tipo', 'recibo')
                        ->where('referencia_id', $recibo->id)
                        ->where('tipo', '!=', 'anulacion_recibo')
                        ->get();
                    if ($movs->count() === 1) {
                        $mov = $movs->first();
                        $nuevoImporteMov = max(0, (float) abs($mov->importe_signed) + $delta);
                        // No superar comprobante total si era el único
                        $nuevoImporteMov = min($comprobanteTotal, $nuevoImporteMov);
                        $mov->update(['importe_signed' => $mov->importe_signed < 0 ? -$nuevoImporteMov : $nuevoImporteMov]);
                    } elseif ($movs->count() > 1) {
                        // PreRecibo: actualizar el movimiento de la misma comprobante
                        $movParaApp = $movs->firstWhere('importe_signed', $aplicacionFactura->getOriginal('importe') * ($aplicacionFactura->comprobante ? -1 : 1));
                        // Fallback: actualizar el primero
                        $targetMov = $movParaApp ?? $movs->first();
                        if ($targetMov) {
                            $nuevoImp = max(0, (float) abs($targetMov->importe_signed) + $delta);
                            $targetMov->update(['importe_signed' => $targetMov->importe_signed < 0 ? -$nuevoImp : $nuevoImp]);
                        }
                    } else {
                        // No hay movimiento previo, crear uno para retenciones
                        CtaCteMovimiento::create([
                            'empresa_id' => $recibo->empresa_id,
                            'tercero_cuenta_id' => $recibo->tercero_cuenta_id,
                            'fecha' => $recibo->fecha,
                            'tipo' => 'cobro',
                            'moneda' => $recibo->moneda,
                            'cotizacion_ars' => $recibo->cotizacion_ars,
                            'importe_signed' => -$delta,
                            'referencia_tipo' => 'recibo',
                            'referencia_id' => $recibo->id,
                            'observacion' => 'Retenciones recibo #'.$recibo->id,
                        ]);
                    }
                } else {
                    // Si no hay aplicación a factura, actualizar el movimiento único (a_cuenta)
                    $mov = CtaCteMovimiento::query()
                        ->where('empresa_id', $recibo->empresa_id)
                        ->where('referencia_tipo', 'recibo')
                        ->where('referencia_id', $recibo->id)
                        ->where('tipo', '!=', 'anulacion_recibo')
                        ->first();
                    if ($mov) {
                        $nuevoImp = max(0, (float) abs($mov->importe_signed) + $delta);
                        $mov->update(['importe_signed' => $mov->importe_signed < 0 ? -$nuevoImp : $nuevoImp]);
                    }
                }
            }

            // Revertir asientos vigentes sin borrar el historial y crear el asiento actualizado.
            $asientosOriginales = AsientoContable::query()
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->where('estado', 'confirmado')
                ->with('lineas')
                ->lockForUpdate()
                ->get();
            foreach ($asientosOriginales as $asientoOriginal) {
                $contraasiento = AsientoContable::query()->create([
                    'empresa_id' => $asientoOriginal->empresa_id,
                    'fecha' => now()->toDateString(),
                    'moneda' => $asientoOriginal->moneda,
                    'estado' => 'confirmado',
                    'referencia_tipo' => 'reversion_retenciones_recibo',
                    'referencia_id' => $asientoOriginal->id,
                    'descripcion' => 'Reversión por corrección de retenciones del recibo #'.$recibo->id,
                ]);
                foreach ($asientoOriginal->lineas as $linea) {
                    AsientoLinea::query()->create([
                        'asiento_id' => $contraasiento->id,
                        'cuenta_contable_id' => $linea->cuenta_contable_id,
                        'tercero_cuenta_id' => $linea->tercero_cuenta_id,
                        'banco_id' => $linea->banco_id,
                        'debe' => (float) $linea->haber,
                        'haber' => (float) $linea->debe,
                        'descripcion' => 'Reversión recibo #'.$recibo->id.' · '.$linea->descripcion,
                    ]);
                }
                $asientoOriginal->update(['estado' => 'revertido']);
            }

            $recibo->refresh()->load(['items', 'cuenta', 'empresa']);
            $contabilizador->contabilizarCobro($recibo);

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'recibo.retenciones_actualizadas',
                'subject_type' => Recibo::class,
                'subject_id' => $recibo->id,
                'context' => [
                    'retenciones_anteriores' => $oldRetenciones,
                    'retenciones_nuevas' => $retenciones,
                    'total_anterior' => round($oldSum, 2),
                    'total_nuevo' => $newSum,
                    'aplicaciones_anteriores' => $oldAplicaciones,
                    'aplicaciones_nuevas' => $recibo->fresh()->aplicaciones()->get(['id', 'comprobante_id', 'modo', 'importe'])->map(fn ($aplicacion) => [
                        'id' => $aplicacion->id,
                        'comprobante_id' => $aplicacion->comprobante_id,
                        'modo' => $aplicacion->modo,
                        'importe' => (float) $aplicacion->importe,
                    ])->all(),
                ],
            ]);
        });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('No se pudieron actualizar las retenciones ni su asiento contable', [
                'recibo_id' => $recibo->id,
                'empresa_id' => $recibo->empresa_id,
                'user_id' => $request->user()->id,
                'error' => $exception->getMessage(),
            ]);

            return back()->with('flash.error', 'No se pudieron actualizar las retenciones y el asiento contable. No se guardaron cambios; revisá la configuración contable.');
        }

        return back()->with('flash.success', 'Retenciones actualizadas y comprobante re-evaluado.');
    }
}
