<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\TerceroCuenta;
use App\Services\Facturacion\NotaFiscalImportes;
use App\Services\Moneda\TipoCambioResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CuentaCorrienteNotaStoreController extends Controller
{
    public function __invoke(
        Request $request,
        TerceroCuenta $cuenta,
        TipoCambioResolver $tipoCambioResolver,
        NotaFiscalImportes $notaFiscalImportes,
    ): RedirectResponse
    {
        abort_unless((int) $cuenta->empresa_id === (int) ($request->user()->current_empresa_id ?: 0), 404);

        $data = $request->validate([
            'tipo' => ['required', 'in:nota_debito_manual,nota_credito_manual'],
            'fecha' => ['required', 'date'],
            'moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'importe' => ['required', 'numeric', 'gt:0'],
            'iva_pct' => ['nullable', 'numeric', 'in:0,2.5,5,10.5,21,27'],
            'motivo' => ['required', 'string', 'max:255'],
            'comprobante_origen_id' => ['nullable', 'integer'],
        ]);

        $empresa = $cuenta->empresa()->firstOrFail();
        $cotizacion = $tipoCambioResolver->resolver($empresa, $data['moneda'], $data['fecha']);
        $signed = $data['tipo'] === 'nota_debito_manual' ? $data['importe'] : (-1 * $data['importe']);

        $comprobante = DB::transaction(function () use ($data, $cuenta, $cotizacion, $signed, $notaFiscalImportes) {
            $origen = null;
            if (! empty($data['comprobante_origen_id'])) {
                $origen = Comprobante::query()
                    ->whereKey($data['comprobante_origen_id'])
                    ->lockForUpdate()
                    ->first();

                $origenTipo = (string) ($origen?->tipo ?? '');
                $esFacturaOrigen = in_array($origenTipo, [
                    'factura_interna', 'factura_a', 'factura_b', 'factura_c',
                    'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
                ], true);
                $esNotaCreditoOrigen = $data['tipo'] === 'nota_debito_manual'
                    && str_starts_with($origenTipo, 'nota_credito');
                $esNotaDebitoOrigen = $data['tipo'] === 'nota_debito_manual'
                    && str_starts_with($origenTipo, 'nota_debito');
                $esNotaDebitoParaCreditoOrigen = $data['tipo'] === 'nota_credito_manual'
                    && str_starts_with($origenTipo, 'nota_debito');
                $esNotaDebitoManualInterna = $data['tipo'] === 'nota_credito_manual'
                    && $origenTipo === 'nota_debito_manual'
                    && empty($origen?->arca_cae)
                    && ! $origen?->requiere_autorizacion_arca;
                $familiaOrigen = match ((string) ($origen?->arca_tipo_cbte ?? '')) {
                    'FA', 'FCA', 'NCA', 'NDA' => 'a',
                    'FB', 'FCB', 'NCB', 'NDB' => 'b',
                    'FC', 'FCC', 'NCC', 'NDC' => 'c',
                    '1', '01', '2', '02', '3', '03', '201', '202', '203' => 'a',
                    '6', '06', '7', '07', '8', '08', '206', '207', '208' => 'b',
                    '11', '12', '13', '211', '212', '213' => 'c',
                    default => null,
                };

                if (! $origen
                    || (int) $origen->empresa_id !== (int) $cuenta->empresa_id
                    || (int) $origen->facturar_cuenta_id !== (int) $cuenta->id
                    || (! $esFacturaOrigen && ! $esNotaCreditoOrigen && ! $esNotaDebitoOrigen && ! $esNotaDebitoParaCreditoOrigen)
                    || $origen->estado === 'anulada'
                    || (! $origen->arca_cae && ! $esNotaDebitoManualInterna)
                    || ($origen->arca_cae && ! $familiaOrigen)) {
                    throw ValidationException::withMessages([
                        'comprobante_origen_id' => 'Elegí una factura o nota de débito interna de esta cuenta, o un comprobante fiscal autorizado compatible.',
                    ]);
                }

                if ((string) $origen->moneda !== (string) $data['moneda']) {
                    throw ValidationException::withMessages([
                        'comprobante_origen_id' => 'La moneda debe coincidir con la factura de origen.',
                    ]);
                }

                if ($data['tipo'] === 'nota_credito_manual') {
                    $creditosEmitidos = (float) $origen->notasCredito()
                        ->where('tipo', 'like', 'nota_credito%')
                        ->where('estado', '!=', 'anulada')
                        ->sum(DB::raw('ABS(total)'));
                    $saldoAcreditable = round(abs((float) $origen->total) - $creditosEmitidos, 2);
                    if ((float) $data['importe'] > $saldoAcreditable + 0.001) {
                        throw ValidationException::withMessages([
                            'importe' => 'El importe supera el saldo disponible de la factura de origen.',
                        ]);
                    }
                }
            }

            $detalle = $origen ? (array) ($origen->detalle_facturacion ?? []) : [];
            if ($origen && empty($detalle['calculo'])) {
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
            $detalle['cotizacion'] = $cotizacion;
            $detalle['manual'] = true;
            if (! $origen && in_array($data['tipo'], ['nota_debito_manual', 'nota_credito_manual'], true)) {
                $ivaPct = (float) ($data['iva_pct'] ?? 21);
                $importesNota = $notaFiscalImportes->desdeTotal((float) $data['importe'], $ivaPct);
                $detalle['calculo'] = array_merge($importesNota, [
                    'subtotal_gravado' => $importesNota['subtotal'],
                    'tributos_total' => $importesNota['tributos'],
                    'moneda' => $data['moneda'],
                    'cotizacion' => $cotizacion,
                ]);
            }
            if ($origen) {
                if ($data['tipo'] === 'nota_credito_manual') {
                    $detalle['nota_credito_de'] = $origen->id;
                    $detalle['importe_nota_credito'] = (float) $data['importe'];
                } else {
                    $detalle['nota_debito_de'] = $origen->id;
                    $detalle['motivo_nota_debito'] = $data['motivo'];
                    $calculoOrigen = (array) ($detalle['calculo'] ?? []);
                    if (str_starts_with((string) $origen->tipo, 'nota_credito')) {
                        $totalCalculoOrigen = abs((float) ($calculoOrigen['total'] ?? $origen->total));
                        $proporcionCredito = $totalCalculoOrigen > 0 ? abs((float) $origen->total) / $totalCalculoOrigen : 0;
                        $calculoOrigen['subtotal_gravado'] = abs((float) ($origen->subtotal ?: ($calculoOrigen['subtotal_gravado'] ?? 0) * $proporcionCredito));
                        $calculoOrigen['iva'] = abs((float) ($origen->iva_total ?: ($calculoOrigen['iva'] ?? 0) * $proporcionCredito));
                        $calculoOrigen['tributos_total'] = abs((float) ($origen->tributos_total ?: ($calculoOrigen['tributos_total'] ?? 0) * $proporcionCredito));
                        $calculoOrigen['total'] = abs((float) $origen->total);
                        $calculoOrigen['iva_pct'] = (float) ($calculoOrigen['subtotal_gravado'] ?? 0) > 0
                            ? round(((float) ($calculoOrigen['iva'] ?? 0) / (float) $calculoOrigen['subtotal_gravado']) * 100, 2)
                            : 0;
                    }
                    $totalOrigen = abs((float) ($calculoOrigen['total'] ?? $origen->total));
                    $proporcion = $totalOrigen > 0 ? (float) $data['importe'] / $totalOrigen : 1;
                    $calculoOrigen['total'] = (float) $data['importe'];
                    $calculoOrigen['subtotal_gravado'] = round(abs((float) ($calculoOrigen['subtotal_gravado'] ?? $origen->subtotal ?? 0)) * $proporcion, 2);
                    $calculoOrigen['iva'] = round(abs((float) ($calculoOrigen['iva'] ?? $origen->iva_total ?? 0)) * $proporcion, 2);
                    $calculoOrigen['tributos_total'] = round(abs((float) ($calculoOrigen['tributos_total'] ?? $origen->tributos_total ?? 0)) * $proporcion, 2);
                    $detalle['calculo'] = $calculoOrigen;
                }
            }

            $notaDebitoManualInterna = $origen
                && $data['tipo'] === 'nota_credito_manual'
                && (string) $origen->tipo === 'nota_debito_manual'
                && empty($origen->arca_cae)
                && ! $origen->requiere_autorizacion_arca;
            $tipo = $origen
                ? ($notaDebitoManualInterna
                    ? 'nota_credito_manual'
                    : ($data['tipo'] === 'nota_credito_manual' ? 'nota_credito_interna' : 'nota_debito_interna'))
                : $data['tipo'];
            $tipoMovimiento = $origen
                ? ($data['tipo'] === 'nota_credito_manual' ? 'nota_credito' : 'nota_debito')
                : $data['tipo'];
            $calculoNota = (array) data_get($detalle, 'calculo', []);
            // Persist a non-null subtotal for standalone manual notes.
            $subtotalNota = round(abs((float) $data['importe']), 2);
            $ivaNota = 0.0;
            $tributosNota = 0.0;
            if (! $origen && in_array($data['tipo'], ['nota_debito_manual', 'nota_credito_manual'], true)) {
                $subtotalNota = (float) $calculoNota['subtotal_gravado'];
                $ivaNota = (float) $calculoNota['iva'];
            } elseif ($origen) {
                $totalOrigen = abs((float) ($calculoNota['total'] ?? $origen->total));
                $proporcion = $totalOrigen > 0 ? abs((float) $data['importe']) / $totalOrigen : 0;
                $subtotalNota = round(abs((float) ($calculoNota['subtotal_gravado'] ?? $origen->subtotal ?? 0)) * $proporcion, 2);
                $ivaNota = round(abs((float) ($calculoNota['iva'] ?? $origen->iva_total ?? 0)) * $proporcion, 2);
                $tributosNota = round(abs((float) ($calculoNota['tributos_total'] ?? $origen->tributos_total ?? 0)) * $proporcion, 2);
                $calculoNota['subtotal_gravado'] = $subtotalNota;
                $calculoNota['iva'] = $ivaNota;
                $calculoNota['tributos_total'] = $tributosNota;
                $calculoNota['total'] = abs((float) $data['importe']);
                $calculoNota['iva_pct'] = $subtotalNota > 0
                    ? round(($ivaNota / $subtotalNota) * 100, 2)
                    : 0;
                $detalle['calculo'] = $calculoNota;
            }
            $comprobante = Comprobante::query()->create([
                'empresa_id' => $cuenta->empresa_id,
                'deposito_id' => $origen?->deposito_id,
                'facturar_cuenta_id' => $cuenta->id,
                'entrega_cuenta_id' => $cuenta->id,
                'tipo' => $tipo,
                'estado' => 'emitida',
                'moneda' => $data['moneda'],
                'total' => $signed,
                'subtotal' => $subtotalNota,
                'iva_total' => $ivaNota,
                'tributos_total' => $tributosNota,
                'fecha_emision' => $data['fecha'],
                'comprobante_origen_id' => $origen?->id,
                'motivo' => $data['motivo'],
                'requiere_autorizacion_arca' => $origen !== null && ! $notaDebitoManualInterna,
                'detalle_facturacion' => $detalle,
            ]);

            CtaCteMovimiento::query()->create([
                'empresa_id' => $cuenta->empresa_id,
                'tercero_cuenta_id' => $cuenta->id,
                'fecha' => $data['fecha'],
                'tipo' => $tipoMovimiento,
                'moneda' => $data['moneda'],
                'cotizacion_ars' => $cotizacion['tasa_ars'],
                'importe_signed' => $signed,
                'referencia_tipo' => 'comprobante',
                'referencia_id' => $comprobante->id,
                'observacion' => $data['motivo'],
            ]);

            return $comprobante;
        });

        return back()->with('success', $comprobante->requiere_autorizacion_arca
            ? 'Nota de crédito generada; queda pendiente de autorización en ARCA.'
            : 'Nota generada.');
    }
}
