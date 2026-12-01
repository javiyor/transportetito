<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CuentaCorrienteNotaVincularArcaController extends Controller
{
    public function __invoke(Request $request, TerceroCuenta $cuenta, Comprobante $comprobante, CuentaCorrienteAccess $access): RedirectResponse
    {
        abort_unless($access->puedeAcceder($request->user(), $cuenta), 404);

        $data = $request->validate([
            'comprobante_origen_id' => ['required', 'integer'],
        ]);

        DB::transaction(function () use ($request, $cuenta, $comprobante, $data) {
            $nota = Comprobante::query()->whereKey($comprobante->id)->lockForUpdate()->firstOrFail();

            if ((int) $nota->empresa_id !== (int) $cuenta->empresa_id
                || (int) $nota->facturar_cuenta_id !== (int) $cuenta->id
                || (string) $nota->tipo !== 'nota_credito_manual'
                || $nota->estado === 'anulada'
                || $nota->arca_cae
                || $nota->comprobante_origen_id) {
                throw ValidationException::withMessages([
                    'comprobante_origen_id' => 'Esta nota ya no se puede vincular con una factura fiscal.',
                ]);
            }

            $origen = Comprobante::query()
                ->whereKey($data['comprobante_origen_id'])
                ->lockForUpdate()
                ->first();

            if (! $origen
                || (int) $origen->empresa_id !== (int) $cuenta->empresa_id
                || (int) $origen->facturar_cuenta_id !== (int) $cuenta->id
                || ! in_array((string) $origen->tipo, ['factura_interna', 'factura_a', 'factura_b', 'factura_c', 'factura_credito_a', 'factura_credito_b', 'factura_credito_c'], true)
                || $origen->estado === 'anulada'
                || ! $origen->arca_cae
                || ! in_array((string) $origen->arca_tipo_cbte, ['FA', 'FB', 'FC', 'FCA', 'FCB', 'FCC'], true)) {
                throw ValidationException::withMessages([
                    'comprobante_origen_id' => 'Elegí una factura fiscal autorizada de esta cuenta corriente.',
                ]);
            }

            if ((string) $origen->moneda !== (string) $nota->moneda) {
                throw ValidationException::withMessages([
                    'comprobante_origen_id' => 'La moneda debe coincidir con la factura de origen.',
                ]);
            }

            $creditosEmitidos = (float) $origen->notasCredito()
                ->where('tipo', 'like', 'nota_credito%')
                ->where('estado', '!=', 'anulada')
                ->sum(DB::raw('ABS(total)'));
            $saldoAcreditable = round(abs((float) $origen->total) - $creditosEmitidos, 2);
            if (abs((float) $nota->total) > $saldoAcreditable + 0.001) {
                throw ValidationException::withMessages([
                    'comprobante_origen_id' => 'El importe de la nota supera el saldo disponible de la factura de origen.',
                ]);
            }

            $detalle = (array) ($origen->detalle_facturacion ?? []);
            if (empty($detalle['calculo'])) {
                $subtotal = (float) ($origen->subtotal ?? 0);
                $iva = (float) ($origen->iva_total ?? 0);
                $detalle['calculo'] = [
                    'subtotal_gravado' => $subtotal,
                    'iva' => $iva,
                    'tributos_total' => (float) ($origen->tributos_total ?? 0),
                    'total' => abs((float) $origen->total),
                    'iva_pct' => $subtotal > 0 ? round(($iva / $subtotal) * 100, 2) : 0,
                ];
            }
            $detalle['nota_credito_de'] = $origen->id;
            $detalle['importe_nota_credito'] = abs((float) $nota->total);
            $detalle['manual'] = true;

            $nota->forceFill([
                'tipo' => 'nota_credito_interna',
                'comprobante_origen_id' => $origen->id,
                'deposito_id' => $origen->deposito_id,
                'requiere_autorizacion_arca' => true,
                'detalle_facturacion' => $detalle,
            ])->save();

            DB::table('cta_cte_movimientos')
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $nota->id)
                ->update(['tipo' => 'nota_credito']);

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'cobranzas.nota_credito_manual_vinculada_arca',
                'subject_type' => Comprobante::class,
                'subject_id' => $nota->id,
                'context' => [
                    'comprobante_origen_id' => $origen->id,
                    'importe' => abs((float) $nota->total),
                ],
            ]);
        });

        return back()->with('success', 'Nota vinculada a la factura fiscal. Ya podés autorizarla en ARCA.');
    }
}
