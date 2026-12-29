<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\Empresa;
use App\Models\TerceroCuenta;
use App\Services\Contabilidad\ContabilizadorService;
use App\Services\Facturacion\ComprobanteMailer;
use App\Services\Facturacion\NotaFiscalImportes;
use App\Services\Moneda\TipoCambioResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ManualInvoiceStoreController extends Controller
{
    private const TIPOS_ARCA = [
        '1' => ['tipo' => 'factura_a', 'arca_tipo_cbte' => 'FA'],
        '2' => ['tipo' => 'nota_debito_a', 'arca_tipo_cbte' => 'NDA'],
        '3' => ['tipo' => 'nota_credito_a', 'arca_tipo_cbte' => 'NCA'],
        '6' => ['tipo' => 'factura_b', 'arca_tipo_cbte' => 'FB'],
        '7' => ['tipo' => 'nota_debito_b', 'arca_tipo_cbte' => 'NDB'],
        '8' => ['tipo' => 'nota_credito_b', 'arca_tipo_cbte' => 'NCB'],
        '11' => ['tipo' => 'factura_c', 'arca_tipo_cbte' => 'FC'],
        '12' => ['tipo' => 'nota_debito_c', 'arca_tipo_cbte' => 'NDC'],
        '13' => ['tipo' => 'nota_credito_c', 'arca_tipo_cbte' => 'NCC'],
        '19' => ['tipo' => 'factura_e', 'arca_tipo_cbte' => 'FE'],
        '20' => ['tipo' => 'nota_debito_e', 'arca_tipo_cbte' => 'NDE'],
        '21' => ['tipo' => 'nota_credito_e', 'arca_tipo_cbte' => 'NCE'],
        '34' => ['tipo' => 'factura_m', 'arca_tipo_cbte' => 'FM'],
        '35' => ['tipo' => 'nota_debito_m', 'arca_tipo_cbte' => 'NDM'],
        '36' => ['tipo' => 'nota_credito_m', 'arca_tipo_cbte' => 'NCM'],
        '51' => ['tipo' => 'factura_m', 'arca_tipo_cbte' => 'FM'],
        '52' => ['tipo' => 'nota_debito_m', 'arca_tipo_cbte' => 'NDM'],
        '53' => ['tipo' => 'nota_credito_m', 'arca_tipo_cbte' => 'NCM'],
        '201' => ['tipo' => 'factura_credito_a', 'arca_tipo_cbte' => 'FCA'],
        '202' => ['tipo' => 'nota_debito_a', 'arca_tipo_cbte' => 'NDA'],
        '203' => ['tipo' => 'nota_credito_a', 'arca_tipo_cbte' => 'NCA'],
    ];

    public function __construct(
        private ContabilizadorService $contabilizador
    ) {}

    public function __invoke(Request $request, TipoCambioResolver $tipoCambioResolver, ComprobanteMailer $mailer): RedirectResponse
    {
        $empresaId = (int) $request->user()->current_empresa_id;
        abort_unless($empresaId, 403);

        $data = $request->validate([
            'facturar_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'fecha_emision' => ['required', 'date'],
            'moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'total' => ['required', 'numeric', 'gt:0'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'iva' => ['nullable', 'numeric', 'min:0'],
            'discrimina' => ['nullable', 'boolean'],
            'disponible_para_hoja_ruta' => ['nullable', 'boolean'],
            'arca_punto_venta' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'arca_tipo_cbte' => ['nullable', 'string', 'max:8'],
            'arca_numero' => ['nullable', 'integer', 'min:1'],
            'arca_cae' => ['nullable', 'string', 'max:20'],
            'arca_cae_vto' => ['nullable', 'date'],
            'comprobante_origen_id' => ['nullable', 'integer'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $cuenta = TerceroCuenta::query()->findOrFail($data['facturar_cuenta_id']);
        abort_unless((int) $cuenta->empresa_id === $empresaId, 404);

        $tipoArcaSeleccionado = (string) ($data['arca_tipo_cbte'] ?? '');
        $tipoArca = self::TIPOS_ARCA[$tipoArcaSeleccionado] ?? null;
        $tipo = $tipoArca['tipo'] ?? 'factura_manual';
        $tieneCae = trim((string) ($data['arca_cae'] ?? '')) !== '';
        $arcaTipoCbte = $tipoArca['arca_tipo_cbte'] ?? ($data['arca_tipo_cbte'] ?? null);
        $esNotaCredito = str_starts_with($tipo, 'nota_credito');
        $esNotaDebito = str_starts_with($tipo, 'nota_debito');
        $tipoFacturaAutorizable = in_array($tipo, [
            'factura_a', 'factura_b', 'factura_c',
            'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
        ], true);
        $tipoNotaAutorizable = ($esNotaCredito || $esNotaDebito)
            && preg_match('/_(a|b|c)$/', $tipo) === 1;
        $requiereAutorizacionArca = false;
        $origen = null;

        if (! $tieneCae && $tipoArca) {
            if ($tipoFacturaAutorizable) {
                $tipo = 'factura_interna';
                $requiereAutorizacionArca = true;
                $arcaTipoCbte = null;
            } elseif ($esNotaCredito || $esNotaDebito) {
                if (! $tipoNotaAutorizable) {
                    throw ValidationException::withMessages([
                        'arca_tipo_cbte' => 'Para autorizar este tipo de nota, cargá primero el CAE o usá un tipo A, B o C compatible.',
                    ]);
                }

                if (empty($data['comprobante_origen_id'])) {
                    throw ValidationException::withMessages([
                        'comprobante_origen_id' => 'Seleccioná la factura fiscal de origen para autorizar la nota en ARCA.',
                    ]);
                }

                $origen = Comprobante::query()->find($data['comprobante_origen_id']);
                $familiaNota = substr($tipo, -1);
                $familiaOrigen = match ((string) $origen?->arca_tipo_cbte) {
                    'FA', 'FCA' => 'a',
                    'FB', 'FCB' => 'b',
                    'FC', 'FCC' => 'c',
                    default => null,
                };

                if (! $origen
                    || (int) $origen->empresa_id !== $empresaId
                    || (int) $origen->facturar_cuenta_id !== (int) $cuenta->id
                    || ! in_array((string) $origen->tipo, [
                        'factura_interna', 'factura_a', 'factura_b', 'factura_c',
                        'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
                    ], true)
                    || $origen->estado === 'anulada'
                    || ! $origen->arca_cae
                    || ! $familiaOrigen
                    || $familiaOrigen !== $familiaNota
                    || (string) $origen->moneda !== (string) $data['moneda']) {
                    throw ValidationException::withMessages([
                        'comprobante_origen_id' => 'Elegí una factura autorizada de este cliente, de la misma moneda y letra.',
                    ]);
                }

                if ($esNotaCredito) {
                    $creditosEmitidos = (float) $origen->notasCredito()
                        ->where('tipo', 'like', 'nota_credito%')
                        ->where('estado', '!=', 'anulada')
                        ->sum(DB::raw('ABS(total)'));
                    if ((float) $data['total'] > abs((float) $origen->total) - $creditosEmitidos + 0.001) {
                        throw ValidationException::withMessages([
                            'total' => 'El importe supera el saldo disponible de la factura de origen.',
                        ]);
                    }
                }

                $tipo = $esNotaCredito ? 'nota_credito_interna' : 'nota_debito_interna';
                $requiereAutorizacionArca = true;
                $arcaTipoCbte = null;
            } else {
                throw ValidationException::withMessages([
                    'arca_tipo_cbte' => 'El tipo seleccionado requiere un CAE o no es compatible con autorización automática en ARCA.',
                ]);
            }
        }

        if (($tipoArca['tipo'] ?? null) === 'nota_debito_a') {
            $totalNota = round((float) $data['total'], 2);
            $subtotalNota = isset($data['subtotal']) ? round((float) $data['subtotal'], 2) : null;
            $ivaNota = isset($data['iva']) ? round((float) $data['iva'], 2) : null;

            if (($subtotalNota === null || $ivaNota === null) && $origen) {
                $importesNota = app(NotaFiscalImportes::class)->desdeComprobanteOrigen($origen, $totalNota);
                $subtotalNota = $importesNota['subtotal'];
                $ivaNota = $importesNota['iva'];
            }

            if ($subtotalNota === null || $ivaNota === null || abs(round($subtotalNota + $ivaNota - $totalNota, 2)) > 0.01) {
                throw ValidationException::withMessages([
                    'iva' => 'La Nota de Débito A requiere subtotal e IVA discriminados, y ambos deben sumar el total del comprobante.',
                ]);
            }
            $data['subtotal'] = $subtotalNota;
            $data['iva'] = $ivaNota;
            $data['discrimina'] = true;
        }

        $esNotaCredito = str_starts_with($tipo, 'nota_credito');
        $esNotaDebito = str_starts_with($tipo, 'nota_debito');
        $tipoMovimiento = $esNotaCredito ? 'nota_credito' : ($esNotaDebito ? 'nota_debito' : 'factura');
        $totalComprobante = $requiereAutorizacionArca && $esNotaCredito
            ? -abs((float) $data['total'])
            : abs((float) $data['total']);
        $disponibleHojaRuta = ! $requiereAutorizacionArca
            && (bool) ($data['disponible_para_hoja_ruta'] ?? true);
        $cotizacion = ['tasa_ars' => 1];
        if ($requiereAutorizacionArca && $data['moneda'] !== 'ARS') {
            $empresa = Empresa::query()->findOrFail($empresaId);
            $cotizacion = $tipoCambioResolver->resolver($empresa, $data['moneda'], $data['fecha_emision']);
        }

        $detalleCalulo = [
            'total' => (float) $data['total'],
            'moneda' => $data['moneda'],
        ];

        $discrimina = (bool) ($data['discrimina'] ?? false);
        $subtotalComprobante = $discrimina
            ? (float) ($data['subtotal'] ?? $data['total'])
            : abs((float) $data['total']);
        $ivaComprobante = $discrimina ? (float) ($data['iva'] ?? 0) : 0.0;
        if ($discrimina) {
            $detalleCalulo['subtotal_gravado'] = $subtotalComprobante;
            $detalleCalulo['iva'] = $ivaComprobante;
        } else {
            $detalleCalulo['subtotal_gravado'] = $subtotalComprobante;
            $detalleCalulo['iva'] = 0.0;
        }
        if ($requiereAutorizacionArca) {
            $detalleCalulo['cotizacion'] = $cotizacion;
        }

        $detalleFacturacion = [
            'version' => 'v1',
            'manual' => true,
            'observacion' => $data['observacion'] ?? null,
            'discrimina' => $discrimina,
            'calculo' => $detalleCalulo,
            'arca_tipo_solicitado' => $tipoArcaSeleccionado ?: null,
            'disponible_para_hoja_ruta_solicitada' => (bool) ($data['disponible_para_hoja_ruta'] ?? true),
        ];
        if ($origen) {
            $detalleFacturacion[$esNotaCredito ? 'nota_credito_de' : 'nota_debito_de'] = $origen->id;
        }

        $comprobante = Comprobante::query()->create([
            'empresa_id' => $empresaId,
            'deposito_id' => $origen?->deposito_id,
            'facturar_cuenta_id' => $cuenta->id,
            'entrega_cuenta_id' => $cuenta->id,
            'tipo' => $tipo,
            'estado' => 'emitida',
            'moneda' => $data['moneda'],
            'total' => $totalComprobante,
            'subtotal' => $subtotalComprobante,
            'iva_total' => $ivaComprobante,
            'tributos_total' => 0,
            'fecha_emision' => $data['fecha_emision'],
            'comprobante_origen_id' => $origen?->id,
            'disponible_para_hoja_ruta' => $disponibleHojaRuta,
            'requiere_autorizacion_arca' => $requiereAutorizacionArca,
            'arca_punto_venta' => $tieneCae ? ($data['arca_punto_venta'] ?? null) : null,
            'arca_tipo_cbte' => $tieneCae ? $arcaTipoCbte : null,
            'arca_numero' => $tieneCae ? ($data['arca_numero'] ?? null) : null,
            'arca_cae' => $tieneCae ? ($data['arca_cae'] ?? null) : null,
            'arca_cae_vto' => $tieneCae ? ($data['arca_cae_vto'] ?? null) : null,
            'detalle_facturacion' => $detalleFacturacion,
        ]);

        CtaCteMovimiento::query()->create([
            'empresa_id' => $empresaId,
            'tercero_cuenta_id' => $cuenta->id,
            'fecha' => $data['fecha_emision'],
            'tipo' => $tipoMovimiento,
            'moneda' => $data['moneda'],
            'cotizacion_ars' => $cotizacion['tasa_ars'] ?? 1,
            'importe_signed' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
            'referencia_tipo' => 'comprobante',
            'referencia_id' => $comprobante->id,
            'observacion' => 'Carga manual #'.$comprobante->id,
        ]);

        AuditLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => 'comprobante.carga_manual',
            'subject_type' => Comprobante::class,
            'subject_id' => $comprobante->id,
            'context' => [
                'total' => $data['total'],
                'moneda' => $data['moneda'],
                'cuenta_id' => $cuenta->id,
                'arca_tipo_cbte' => $arcaTipoCbte,
                'tipo' => $tipo,
                'disponible_hoja_ruta' => $disponibleHojaRuta,
                'requiere_autorizacion_arca' => $requiereAutorizacionArca,
                'comprobante_origen_id' => $origen?->id,
            ],
        ]);

        try {
            if (! ($requiereAutorizacionArca && $esNotaCredito)) {
                if ($esNotaCredito) {
                    $this->contabilizador->contabilizarNotaCredito($comprobante);
                } else {
                    $this->contabilizador->contabilizarVenta($comprobante);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo contabilizar factura manual', [
                'comprobante_id' => $comprobante->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($esNotaCredito || $esNotaDebito) {
            if ($comprobante->arca_cae) {
                $mailer->enviarSiCorresponde($comprobante);
            } elseif ($requiereAutorizacionArca) {
                $mailer->programarEnvioPendienteCae($comprobante);
            }
        }

        $mensaje = $requiereAutorizacionArca
            ? "Comprobante manual #{$comprobante->id} creado y pendiente de autorización en ARCA."
            : "Comprobante manual #{$comprobante->id} creado como {$comprobante->tipo}.";

        return redirect()
            ->route($requiereAutorizacionArca ? 'operacion.comprobantes.index' : 'facturacion.manifiestos.index')
            ->with('success', $mensaje);
    }
}
