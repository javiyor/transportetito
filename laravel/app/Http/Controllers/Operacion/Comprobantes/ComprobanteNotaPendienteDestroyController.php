<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\MovimientoBancario;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ComprobanteNotaPendienteDestroyController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, CuentaCorrienteAccess $access): RedirectResponse
    {
        abort_unless($this->esNotaPendienteArca($comprobante), 404);

        $usuario = $request->user();
        if ($usuario->hasAnyRole(['admin', 'facturacion'])) {
            abort_unless((int) $comprobante->empresa_id === (int) ($usuario->current_empresa_id ?: 0), 404);
        } else {
            $cuenta = TerceroCuenta::query()->find($comprobante->facturar_cuenta_id);
            abort_unless($cuenta && $access->puedeAcceder($usuario, $cuenta), 404);
        }

        $resultado = DB::transaction(function () use ($request, $comprobante): ?string {
            $documento = Comprobante::query()->whereKey($comprobante->id)->lockForUpdate()->firstOrFail();
            if (! $this->esNotaPendienteArca($documento)) {
                return 'La nota ya no se puede eliminar desde esta opción.';
            }

            if (Comprobante::query()->where('comprobante_origen_id', $documento->id)->exists()) {
                return 'No se puede eliminar: hay otros comprobantes vinculados a esta nota.';
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => $documento->tipo === 'nota_credito_manual'
                    ? 'cobranzas.nota_credito_manual_eliminada'
                    : 'comprobante.nota_pendiente_arca_eliminada',
                'subject_type' => Comprobante::class,
                'subject_id' => $documento->id,
                'context' => [
                    'tipo' => $documento->tipo,
                    'empresa_id' => $documento->empresa_id,
                    'facturar_cuenta_id' => $documento->facturar_cuenta_id,
                    'total' => $documento->total,
                    'comprobante_origen_id' => $documento->comprobante_origen_id,
                    'arca_resultado' => $documento->arca_resultado,
                    'arca_error' => $documento->arca_error,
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

        $mensaje = $comprobante->tipo === 'nota_credito_manual'
            ? 'Nota de crédito manual y sus referencias eliminadas.'
            : 'Nota no autorizada por ARCA y sus referencias eliminadas.';

        return back()->with('success', $mensaje);
    }

    private function esNotaPendienteArca(Comprobante $comprobante): bool
    {
        $tipo = (string) $comprobante->tipo;
        $esNotaCreditoManual = $tipo === 'nota_credito_manual';

        return (str_starts_with($tipo, 'nota_credito') || str_starts_with($tipo, 'nota_debito'))
            && ($esNotaCreditoManual || (bool) $comprobante->requiere_autorizacion_arca)
            && ! $comprobante->arca_cae
            && $comprobante->estado !== 'anulada';
    }
}
