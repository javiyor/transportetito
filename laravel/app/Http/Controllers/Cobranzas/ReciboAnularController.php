<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Cheque;
use App\Models\CtaCteMovimiento;
use App\Models\AsientoLinea;
use App\Models\GastoOperativo;
use App\Models\MovimientoBancario;
use App\Models\OrdenPago;
use App\Models\Recibo;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReciboAnularController extends Controller
{
    public function __invoke(Request $request, Recibo $recibo, CuentaCorrienteAccess $access): RedirectResponse
    {
        $cuenta = $recibo->cuenta()->firstOrFail();
        abort_unless((int) $recibo->empresa_id === (int) $cuenta->empresa_id, 404);
        abort_unless($access->puedeAcceder($request->user(), $cuenta), 404);
        $empresaId = (int) $recibo->empresa_id;

        if ($recibo->estado === 'anulada') {
            return back()->with('error', 'El recibo ya esta anulado.');
        }

        $request->validate([
            'motivo' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $recibo) {
            $recibo = Recibo::query()->whereKey($recibo->id)->lockForUpdate()->firstOrFail();
            if ($recibo->estado === 'anulada') {
                return;
            }
            $recibo->update(['estado' => 'anulada']);

            // Eliminar cheques cargados con el recibo que sigan en cartera y sin uso posterior
            $cheques = Cheque::query()->where('recibo_id', $recibo->id)->get();
            foreach ($cheques as $ch) {
                $enUso = GastoOperativo::query()->where('cheque_id', $ch->id)->exists()
                    || OrdenPago::query()->where('cheque_id', $ch->id)->exists()
                    || ($ch->movimiento_bancario_id && (bool) MovimientoBancario::query()->where('id', $ch->movimiento_bancario_id)->where('contabilizado', true)->exists());
                if ($ch->estado === 'en_cartera' && ! $enUso) {
                    if ($ch->movimiento_bancario_id) {
                        MovimientoBancario::query()->where('id', $ch->movimiento_bancario_id)->where('contabilizado', false)->delete();
                    }
                    $ch->delete();
                }
            }

            // Conservar los asientos originales y registrar contraasientos para trazabilidad.
            $asientosOriginales = AsientoContable::query()
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->where('estado', 'confirmado')
                ->with('lineas')
                ->get();
            foreach ($asientosOriginales as $asientoOriginal) {
                $contraasiento = AsientoContable::query()->create([
                    'empresa_id' => $asientoOriginal->empresa_id,
                    'fecha' => now()->toDateString(),
                    'moneda' => $asientoOriginal->moneda,
                    'estado' => 'confirmado',
                    'referencia_tipo' => 'anulacion_recibo',
                    'referencia_id' => $recibo->id,
                    'descripcion' => 'Reversión de asiento '.$asientoOriginal->id.' por anulación del recibo #'.$recibo->id,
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

            $movimientosBancarios = MovimientoBancario::query()
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->get();
            foreach ($movimientosBancarios as $movimiento) {
                MovimientoBancario::query()->firstOrCreate(
                    [
                        'referencia_tipo' => 'anulacion_recibo',
                        'referencia_id' => $recibo->id,
                        'referencia_item_id' => $movimiento->id,
                    ],
                    [
                        'empresa_id' => $movimiento->empresa_id,
                        'banco_id' => $movimiento->banco_id,
                        'fecha' => now()->toDateString(),
                        'tipo' => $movimiento->tipo === 'ingreso' ? 'egreso' : 'ingreso',
                        'concepto' => 'Reversión por anulación del recibo #'.$recibo->id,
                        'importe' => $movimiento->importe,
                        'moneda' => $movimiento->moneda,
                        'contabilizado' => true,
                        'creado_por_user_id' => $request->user()->id,
                    ],
                );
            }

            $movimientos = CtaCteMovimiento::query()
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->get();

            foreach ($movimientos as $m) {
                CtaCteMovimiento::query()->create([
                    'empresa_id' => $recibo->empresa_id,
                    'tercero_cuenta_id' => $m->tercero_cuenta_id,
                    'fecha' => now()->toDateString(),
                    'tipo' => 'anulacion_recibo',
                    'moneda' => $m->moneda,
                    'cotizacion_ars' => $m->cotizacion_ars,
                    'importe_signed' => (-1 * (float) $m->importe_signed),
                    'referencia_tipo' => 'recibo',
                    'referencia_id' => $recibo->id,
                    'observacion' => 'Anulacion recibo #'.$recibo->id.': '.$request->motivo,
                ]);
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'recibo.anulado',
                'subject_type' => Recibo::class,
                'subject_id' => $recibo->id,
                'context' => [
                    'total' => (float) $recibo->total,
                    'moneda' => $recibo->moneda,
                    'motivo' => $request->motivo,
                    'asientos_revertidos' => $asientosOriginales->pluck('id')->all(),
                    'movimientos_bancarios_revertidos' => $movimientosBancarios->pluck('id')->all(),
                ],
            ]);
        });

        return back()->with('success', 'Recibo anulado. Se registraron los contraasientos y las reversiones de cuenta corriente y bancos.');
    }
}
