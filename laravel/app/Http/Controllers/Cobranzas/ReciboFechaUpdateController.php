<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Recibo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReciboFechaUpdateController extends Controller
{
    public function __invoke(Request $request, Recibo $recibo): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        abort_unless((int) $recibo->empresa_id === (int) ($request->user()->current_empresa_id ?: 0), 404);
        abort_unless($recibo->estado !== 'anulada', 409, 'No se puede cambiar la fecha de un recibo anulado.');

        $data = $request->validate([
            'fecha' => ['required', 'date'],
        ]);

        DB::transaction(function () use ($request, $recibo, $data) {
            $recibo = Recibo::query()->whereKey($recibo->id)->lockForUpdate()->firstOrFail();
            abort_unless($recibo->estado !== 'anulada', 409, 'No se puede cambiar la fecha de un recibo anulado.');
            $fechaAnterior = $recibo->fecha?->toDateString();
            $recibo->update(['fecha' => $data['fecha']]);

            DB::table('cta_cte_movimientos')
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->where('tipo', '!=', 'anulacion_recibo')
                ->update(['fecha' => $data['fecha']]);

            $asientoIds = DB::table('asientos_contables')
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->pluck('id');
            if ($asientoIds->isNotEmpty()) {
                DB::table('asientos_contables')->whereIn('id', $asientoIds)->update(['fecha' => $data['fecha']]);
            }

            DB::table('movimientos_bancarios')
                ->where('empresa_id', $recibo->empresa_id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $recibo->id)
                ->update(['fecha' => $data['fecha']]);

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'recibo.fecha_actualizada',
                'subject_type' => Recibo::class,
                'subject_id' => $recibo->id,
                'context' => [
                    'fecha_anterior' => $fechaAnterior,
                    'fecha_nueva' => $data['fecha'],
                    'empresa_id' => $recibo->empresa_id,
                ],
            ]);
        });

        return back()->with('flash.success', 'Fecha actualizada.');
    }
}
