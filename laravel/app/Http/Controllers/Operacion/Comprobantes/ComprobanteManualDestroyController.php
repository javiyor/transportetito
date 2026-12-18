<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\Contrarreembolso;
use App\Models\CtaCteMovimiento;
use App\Models\MovimientoBancario;
use App\Models\Pedido;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ComprobanteManualDestroyController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante): RedirectResponse
    {
        abort_unless((int) $comprobante->empresa_id === (int) ($request->user()->current_empresa_id ?: 0), 404);
        abort_unless($this->esEliminableSinAutorizacionArca($comprobante), 404);

        $resultado = DB::transaction(function () use ($request, $comprobante): ?string {
            $documento = Comprobante::query()->whereKey($comprobante->id)->lockForUpdate()->firstOrFail();

            if (! $this->esEliminableSinAutorizacionArca($documento)) {
                return 'El comprobante ya no está pendiente de autorización ARCA o no se puede eliminar.';
            }

            if (Comprobante::query()->where('comprobante_origen_id', $documento->id)->exists()) {
                return 'No se puede eliminar: hay otros comprobantes vinculados a este comprobante.';
            }

            $esCargaDirecta = (bool) data_get($documento->detalle_facturacion, 'carga_directa');
            $pedidoIds = $documento->pedidos()->pluck('pedidos.id');
            if ($esCargaDirecta && DB::table('comprobante_pedido')->whereIn('pedido_id', $pedidoIds)->where('comprobante_id', '!=', $documento->id)->exists()) {
                return 'No se puede eliminar: alguno de los pedidos de carga directa está vinculado a otro comprobante.';
            }
            $contrarreembolsos = $esCargaDirecta
                ? Contrarreembolso::query()->whereIn('pedido_id', $pedidoIds)->get()
                : collect();
            if ($contrarreembolsos->contains(fn (Contrarreembolso $contra) => $contra->cobros()->exists() || $contra->aplicaciones()->exists())) {
                return 'No se puede eliminar: algún pedido de carga directa ya tiene cobros o liquidaciones de contrarreembolso.';
            }

            $tieneAplicaciones = DB::table('recibo_aplicaciones')->where('comprobante_id', $documento->id)->exists()
                || DB::table('pre_recibo_aplicaciones')->where('comprobante_id', $documento->id)->exists()
                || DB::table('hoja_ruta_items')->where('comprobante_id', $documento->id)->exists()
                || DB::table('nota_credito_aplicaciones')->where('factura_id', $documento->id)->exists();
            if ($tieneAplicaciones) {
                return 'No se puede eliminar: el comprobante ya tiene pagos, aplicaciones o está incluido en una hoja de ruta.';
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => (bool) data_get($documento->detalle_facturacion, 'carga_directa')
                    ? 'comprobante.carga_directa_pendiente_arca_eliminada'
                    : 'comprobante.carga_manual_eliminada',
                'subject_type' => Comprobante::class,
                'subject_id' => $documento->id,
                'context' => [
                    'tipo' => $documento->tipo,
                    'empresa_id' => $documento->empresa_id,
                    'facturar_cuenta_id' => $documento->facturar_cuenta_id,
                    'total' => $documento->total,
                    'arca_cae' => $documento->arca_cae,
                    'carga_directa' => (bool) data_get($documento->detalle_facturacion, 'carga_directa'),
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
            if ($esCargaDirecta && $pedidoIds->isNotEmpty()) {
                Contrarreembolso::query()->whereIn('pedido_id', $pedidoIds)->delete();
                Pedido::query()->whereIn('id', $pedidoIds)->delete();
            }
            $documento->delete();

            return null;
        });

        if ($resultado !== null) {
            return back()->with('error', $resultado);
        }

        return back()->with('success', 'Comprobante sin autorización ARCA eliminado del sistema para que puedas generarlo nuevamente.');
    }

    private function esEliminableSinAutorizacionArca(Comprobante $comprobante): bool
    {
        $sinAutorizacion = ! $comprobante->arca_cae && strtoupper((string) $comprobante->arca_resultado) !== 'A';
        $esCargaManual = (bool) data_get($comprobante->detalle_facturacion, 'manual');
        $esCargaDirecta = (string) $comprobante->tipo === 'factura_interna'
            && $comprobante->estado === 'emitida'
            && (bool) data_get($comprobante->detalle_facturacion, 'carga_directa')
            && (bool) $comprobante->requiere_autorizacion_arca;

        return $sinAutorizacion
            && ($esCargaManual || $esCargaDirecta)
            && ! str_starts_with((string) $comprobante->tipo, 'nota_credito')
            && ! str_starts_with((string) $comprobante->tipo, 'nota_debito');
    }
}
