<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\TerceroCuenta;
use App\Services\Contabilidad\ContabilizadorService;
use App\Services\Moneda\TipoCambioResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ComprobanteUpdateController extends Controller
{
    private const TIPOS_FACTURA_MANUAL = [
        '1' => ['tipo' => 'factura_a', 'arca' => 'FA', 'puede_pendiente' => true],
        '6' => ['tipo' => 'factura_b', 'arca' => 'FB', 'puede_pendiente' => true],
        '11' => ['tipo' => 'factura_c', 'arca' => 'FC', 'puede_pendiente' => true],
        '19' => ['tipo' => 'factura_e', 'arca' => 'FE', 'puede_pendiente' => false],
        '34' => ['tipo' => 'factura_m', 'arca' => 'FM', 'puede_pendiente' => false],
        '51' => ['tipo' => 'factura_m', 'arca' => 'FM', 'puede_pendiente' => false],
        '201' => ['tipo' => 'factura_credito_a', 'arca' => 'FCA', 'puede_pendiente' => true],
    ];

    public function __invoke(
        Request $request,
        Comprobante $comprobante,
        TipoCambioResolver $tipoCambioResolver,
        ContabilizadorService $contabilizador
    ): RedirectResponse {
        abort_unless((int) $comprobante->empresa_id === (int) ($request->user()->current_empresa_id ?: 0), 404);

        if ($this->esFacturaManual($comprobante)) {
            return $this->actualizarFacturaManual($request, $comprobante, $tipoCambioResolver, $contabilizador);
        }

        if ($comprobante->arca_resultado !== 'importado') {
            return back()->with('error', 'Solo se puede editar el cliente de comprobantes importados, no los emitidos por el sistema.');
        }

        $data = $request->validate([
            'facturar_cuenta_id' => ['nullable', 'integer', 'exists:tercero_cuentas,id'],
        ]);

        $nuevaCuenta = $data['facturar_cuenta_id']
            ? TerceroCuenta::query()->findOrFail((int) $data['facturar_cuenta_id'])
            : null;

        if ($nuevaCuenta && (int) $nuevaCuenta->empresa_id !== (int) $comprobante->empresa_id) {
            return back()->with('error', 'La cuenta seleccionada no pertenece a esta empresa.');
        }

        $viejaCuentaId = $comprobante->facturar_cuenta_id;

        DB::transaction(function () use ($request, $comprobante, $nuevaCuenta, $viejaCuentaId) {
            $comprobante->update([
                'facturar_cuenta_id' => $nuevaCuenta?->id,
                'entrega_cuenta_id' => $nuevaCuenta?->id,
            ]);

            CtaCteMovimiento::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $comprobante->id)
                ->where('tercero_cuenta_id', $viejaCuentaId)
                ->update(['tercero_cuenta_id' => $nuevaCuenta?->id]);

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.cuenta_actualizada',
                'subject_type' => Comprobante::class,
                'subject_id' => $comprobante->id,
                'context' => [
                    'vieja_cuenta_id' => $viejaCuentaId,
                    'nueva_cuenta_id' => $nuevaCuenta?->id,
                    'motivo' => $request->input('motivo', ''),
                ],
            ]);
        });

        $nombre = $nuevaCuenta?->tercero?->razon_social ?? 'Sin cliente';

        return back()->with('success', "Comprobante actualizado: cliente asignado a {$nombre}.");
    }

    private function actualizarFacturaManual(
        Request $request,
        Comprobante $comprobante,
        TipoCambioResolver $tipoCambioResolver,
        ContabilizadorService $contabilizador
    ): RedirectResponse {
        $data = $request->validate([
            'facturar_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'entrega_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'fecha_emision' => ['required', 'date'],
            'moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'tipo_arca' => ['nullable', 'string', 'in:nota_credito_manual,1,6,11,19,34,51,201'],
            'total' => ['required', 'numeric', 'gt:0'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'iva_total' => ['nullable', 'numeric', 'min:0'],
            'tributos_total' => ['nullable', 'numeric', 'min:0'],
            'discrimina' => ['nullable', 'boolean'],
            'disponible_para_hoja_ruta' => ['nullable', 'boolean'],
            'arca_punto_venta' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'arca_numero' => ['nullable', 'integer', 'min:1'],
            'arca_cae' => ['nullable', 'string', 'max:20'],
            'arca_cae_vto' => ['nullable', 'date'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $cuenta = TerceroCuenta::query()->where('empresa_id', $comprobante->empresa_id)->findOrFail($data['facturar_cuenta_id']);
        $cuentaEntrega = TerceroCuenta::query()->where('empresa_id', $comprobante->empresa_id)->findOrFail($data['entrega_cuenta_id']);
        $tipoArcaSeleccionado = (string) ($data['tipo_arca'] ?? '');
        $tipoArca = self::TIPOS_FACTURA_MANUAL[$tipoArcaSeleccionado] ?? null;
        $esNotaCreditoManual = $tipoArcaSeleccionado === 'nota_credito_manual';
        $tieneCae = trim((string) ($data['arca_cae'] ?? '')) !== '';

        if ($esNotaCreditoManual && $tieneCae) {
            return back()->withErrors(['arca_cae' => 'Para cargar un CAE de nota de crédito, seleccioná el tipo ARCA correspondiente.'])->withInput();
        }
        if ($tieneCae && ! $tipoArca) {
            return back()->withErrors(['tipo_arca' => 'Seleccioná el tipo ARCA para una factura con CAE.'])->withInput();
        }
        if (! $tieneCae && $tipoArca && ! $tipoArca['puede_pendiente']) {
            return back()->withErrors(['arca_cae' => 'Este tipo de factura requiere que cargues el CAE.'])->withInput();
        }

        $requiereAutorizacionArca = ! $esNotaCreditoManual && ! $tieneCae && (bool) ($tipoArca['puede_pendiente'] ?? false);
        $tipo = $esNotaCreditoManual
            ? 'nota_credito_manual'
            : ($requiereAutorizacionArca ? 'factura_interna' : ($tipoArca['tipo'] ?? 'factura_manual'));
        $esNotaCredito = $esNotaCreditoManual;
        $arcaTipoCbte = $tieneCae ? $tipoArca['arca'] : null;
        $discrimina = (bool) ($data['discrimina'] ?? false);
        $disponibleHojaRuta = ! $esNotaCredito && (bool) ($data['disponible_para_hoja_ruta'] ?? false);
        $cotizacion = ['tasa_ars' => 1];
        if ($requiereAutorizacionArca && $data['moneda'] !== 'ARS') {
            $cotizacion = $tipoCambioResolver->resolver($comprobante->empresa, $data['moneda'], $data['fecha_emision']);
        }

        $detalle = $comprobante->detalle_facturacion ?? [];
        $detalle['manual'] = true;
        $detalle['observacion'] = $data['observacion'] ?? null;
        $detalle['discrimina'] = $discrimina;
        $detalle['nota_credito_manual'] = $esNotaCreditoManual;
        $detalle['motivo_nota_credito'] = $esNotaCreditoManual
            ? ($data['observacion'] ?: 'Nota de crédito manual')
            : null;
        $detalle['arca_tipo_solicitado'] = $tipoArcaSeleccionado ?: null;
        $detalle['disponible_para_hoja_ruta_solicitada'] = $disponibleHojaRuta;
        $detalle['calculo'] = array_merge((array) ($detalle['calculo'] ?? []), [
            'total' => (float) $data['total'],
            'moneda' => $data['moneda'],
            'subtotal_gravado' => $discrimina ? (float) ($data['subtotal'] ?? $data['total']) : null,
            'iva' => $discrimina ? (float) ($data['iva_total'] ?? 0) : null,
            'tributos_total' => (float) ($data['tributos_total'] ?? 0),
        ]);
        if ($requiereAutorizacionArca) {
            $detalle['calculo']['cotizacion'] = $cotizacion;
        }

        $valoresAnteriores = [
            'facturar_cuenta_id' => $comprobante->facturar_cuenta_id,
            'entrega_cuenta_id' => $comprobante->entrega_cuenta_id,
            'tipo' => $comprobante->tipo,
            'moneda' => $comprobante->moneda,
            'total' => $comprobante->total,
            'subtotal' => $comprobante->subtotal,
            'iva_total' => $comprobante->iva_total,
            'tributos_total' => $comprobante->tributos_total,
            'fecha_emision' => $comprobante->fecha_emision?->toDateString(),
        ];

        DB::transaction(function () use (
            $request,
            $comprobante,
            $cuenta,
            $cuentaEntrega,
            $data,
            $tipo,
            $tipoArcaSeleccionado,
            $esNotaCredito,
            $esNotaCreditoManual,
            $arcaTipoCbte,
            $requiereAutorizacionArca,
            $discrimina,
            $disponibleHojaRuta,
            $cotizacion,
            $detalle,
            $valoresAnteriores,
            $contabilizador
        ) {
            $comprobante->update([
                'facturar_cuenta_id' => $cuenta->id,
                'entrega_cuenta_id' => $cuentaEntrega->id,
                'tipo' => $tipo,
                'moneda' => $data['moneda'],
                'total' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
                'subtotal' => $discrimina ? (float) ($data['subtotal'] ?? $data['total']) : null,
                'iva_total' => $discrimina ? (float) ($data['iva_total'] ?? 0) : null,
                'tributos_total' => (float) ($data['tributos_total'] ?? 0),
                'fecha_emision' => $data['fecha_emision'],
                'disponible_para_hoja_ruta' => $disponibleHojaRuta,
                'requiere_autorizacion_arca' => $requiereAutorizacionArca,
                'arca_punto_venta' => $data['arca_punto_venta'] ?? null,
                'arca_tipo_cbte' => $arcaTipoCbte,
                'arca_numero' => $data['arca_numero'] ?? null,
                'arca_cae' => $data['arca_cae'] ?? null,
                'arca_cae_vto' => $data['arca_cae_vto'] ?? null,
                'arca_resultado' => null,
                'arca_error' => null,
                'arca_request_id' => null,
                'detalle_facturacion' => $detalle,
                'motivo' => $esNotaCreditoManual
                    ? ($data['observacion'] ?: 'Nota de crédito manual')
                    : $comprobante->motivo,
            ]);

            $movimiento = CtaCteMovimiento::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $comprobante->id);
            $valoresMovimiento = [
                'empresa_id' => $comprobante->empresa_id,
                'tercero_cuenta_id' => $cuenta->id,
                'fecha' => $data['fecha_emision'],
                'tipo' => $esNotaCredito ? 'nota_credito' : 'factura',
                'moneda' => $data['moneda'],
                'cotizacion_ars' => $cotizacion['tasa_ars'] ?? 1,
                'importe_signed' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
                'observacion' => $esNotaCreditoManual
                    ? ($data['observacion'] ?: 'Nota de crédito manual')
                    : 'Carga manual #'.$comprobante->id,
            ];
            if ($movimiento->exists()) {
                $movimiento->update($valoresMovimiento);
            } else {
                CtaCteMovimiento::query()->create($valoresMovimiento + [
                    'referencia_tipo' => 'comprobante',
                    'referencia_id' => $comprobante->id,
                ]);
            }

            $asientos = AsientoContable::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $comprobante->id)
                ->get();
            foreach ($asientos as $asiento) {
                $asiento->lineas()->delete();
                $asiento->delete();
            }
            $comprobanteActualizado = $comprobante->fresh(['empresa', 'facturarCuenta']);
            if ($esNotaCredito) {
                $contabilizador->contabilizarNotaCredito($comprobanteActualizado);
            } else {
                $contabilizador->contabilizarVenta($comprobanteActualizado);
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.factura_manual_actualizada',
                'subject_type' => Comprobante::class,
                'subject_id' => $comprobante->id,
                'context' => [
                    'anterior' => $valoresAnteriores,
                    'nuevo' => [
                        'facturar_cuenta_id' => $cuenta->id,
                        'entrega_cuenta_id' => $cuentaEntrega->id,
                        'tipo' => $tipo,
                        'tipo_arca' => $tipoArcaSeleccionado,
                        'moneda' => $data['moneda'],
                        'total' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
                        'subtotal' => $data['subtotal'] ?? null,
                        'iva_total' => $data['iva_total'] ?? null,
                        'tributos_total' => $data['tributos_total'] ?? 0,
                        'fecha_emision' => $data['fecha_emision'],
                    ],
                ],
            ]);
        });

        return back()->with('success', 'Factura manual actualizada.');
    }

    private function esFacturaManual(Comprobante $comprobante): bool
    {
        return (bool) data_get($comprobante->detalle_facturacion, 'manual')
            && (str_starts_with((string) $comprobante->tipo, 'factura')
                || (string) $comprobante->tipo === 'nota_credito_manual');
    }
}
