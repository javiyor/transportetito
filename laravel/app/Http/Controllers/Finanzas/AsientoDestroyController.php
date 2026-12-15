<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AsientoLinea;
use App\Models\AuditLog;
use App\Models\MovimientoBancario;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AsientoDestroyController extends Controller
{
    public function __invoke(Request $request, AsientoContable $asiento): RedirectResponse
    {
        abort_unless($asiento->referencia_tipo === 'manual', 403);

        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        abort_unless((int) $asiento->empresa_id === $empresaId, 403);

        if ($asiento->estado === 'revertido') {
            return back()->with('flash.error', "El asiento #{$asiento->id} ya fue revertido.");
        }

        DB::transaction(function () use ($request, $asiento) {
            $asiento = AsientoContable::query()->whereKey($asiento->id)->lockForUpdate()->with('lineas')->firstOrFail();
            if ($asiento->estado === 'revertido') {
                return;
            }

            $contraasiento = AsientoContable::query()->create([
                'empresa_id' => $asiento->empresa_id,
                'fecha' => now()->toDateString(),
                'moneda' => $asiento->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'anulacion_asiento_manual',
                'referencia_id' => $asiento->id,
                'descripcion' => 'Reversión de asiento manual #'.$asiento->id,
            ]);

            foreach ($asiento->lineas as $linea) {
                AsientoLinea::query()->create([
                    'asiento_id' => $contraasiento->id,
                    'cuenta_contable_id' => $linea->cuenta_contable_id,
                    'tercero_cuenta_id' => $linea->tercero_cuenta_id,
                    'banco_id' => $linea->banco_id,
                    'debe' => (float) $linea->haber,
                    'haber' => (float) $linea->debe,
                    'descripcion' => 'Reversión asiento manual #'.$asiento->id.' · '.$linea->descripcion,
                ]);
            }

            $asiento->update(['estado' => 'revertido']);

            $movimientosBancarios = MovimientoBancario::query()
                ->where('empresa_id', $asiento->empresa_id)
                ->where('referencia_tipo', 'asiento_manual')
                ->where('referencia_id', $asiento->id)
                ->get();
            foreach ($movimientosBancarios as $movimiento) {
                MovimientoBancario::query()->firstOrCreate(
                    [
                        'referencia_tipo' => 'reversion_asiento_manual',
                        'referencia_id' => $asiento->id,
                        'referencia_item_id' => $movimiento->id,
                    ],
                    [
                        'empresa_id' => $movimiento->empresa_id,
                        'banco_id' => $movimiento->banco_id,
                        'fecha' => now()->toDateString(),
                        'tipo' => $movimiento->tipo === 'ingreso' ? 'egreso' : 'ingreso',
                        'concepto' => 'Reversión de asiento manual #'.$asiento->id,
                        'importe' => $movimiento->importe,
                        'moneda' => $movimiento->moneda,
                        'contabilizado' => true,
                        'creado_por_user_id' => $request->user()->id,
                    ],
                );
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'asiento.manual_revertido',
                'subject_type' => AsientoContable::class,
                'subject_id' => $asiento->id,
                'context' => ['contraasiento_id' => $contraasiento->id],
            ]);
        });

        return back()->with('flash.success', "Se registró la reversión del asiento #{$asiento->id}; el original se conserva en el historial.");
    }
}
