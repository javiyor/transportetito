<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\MovimientoBancario;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ComprobanteManualDestroyController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante): RedirectResponse
    {
        abort_unless((int) $comprobante->empresa_id === (int) ($request->user()->current_empresa_id ?: 0), 404);
        abort_unless($this->esCargaManual($comprobante), 404);

        $resultado = DB::transaction(function () use ($request, $comprobante): ?string {
            $documento = Comprobante::query()->whereKey($comprobante->id)->lockForUpdate()->firstOrFail();

            if (! $this->esCargaManual($documento)) {
                return 'El comprobante ya no es una carga manual.';
            }

            if (Comprobante::query()->where('comprobante_origen_id', $documento->id)->exists()) {
                return 'No se puede eliminar: hay otros comprobantes vinculados a este comprobante.';
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.carga_manual_eliminada',
                'subject_type' => Comprobante::class,
                'subject_id' => $documento->id,
                'context' => [
                    'tipo' => $documento->tipo,
                    'empresa_id' => $documento->empresa_id,
                    'facturar_cuenta_id' => $documento->facturar_cuenta_id,
                    'total' => $documento->total,
                    'arca_cae' => $documento->arca_cae,
                ],
            ]);

            CtaCteMovimiento::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $documento->id)
                ->delete();

            DB::table('nota_credito_aplicaciones')
                ->where(fn ($query) => $query
                    ->where('factura_id', $documento->id)
                    ->orWhere('nota_credito_id', $documento->id))
                ->delete();
            DB::table('pre_recibo_aplicaciones')->where('comprobante_id', $documento->id)->delete();
            DB::table('recibo_aplicaciones')->where('comprobante_id', $documento->id)->delete();
            DB::table('hoja_ruta_items')->where('comprobante_id', $documento->id)->delete();

            MovimientoBancario::eliminarReferencia('comprobante', (int) $documento->id);

            $asientos = AsientoContable::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $documento->id)
                ->get();
            foreach ($asientos as $asiento) {
                $asiento->lineas()->delete();
                $asiento->delete();
            }

            $documento->pedidos()->detach();
            $documento->delete();

            return null;
        });

        if ($resultado !== null) {
            return back()->with('error', $resultado);
        }

        return back()->with('success', 'Comprobante manual eliminado del sistema y sus referencias eliminadas.');
    }

    private function esCargaManual(Comprobante $comprobante): bool
    {
        return (bool) data_get($comprobante->detalle_facturacion, 'manual')
            && ! $comprobante->arca_cae
            && ! in_array((string) $comprobante->tipo, ['nota_credito_interna', 'nota_debito_interna'], true);
    }
}
