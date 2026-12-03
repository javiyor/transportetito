<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\Deposito;
use App\Models\Empresa;
use App\Models\Pedido;
use App\Models\TarifaRelacion;
use App\Models\Tercero;
use App\Models\TerceroCuenta;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use App\Services\Arca\WsfeClient;
use App\Services\Cobranzas\ContrarreembolsoService;
use App\Services\Contabilidad\ContabilizadorService;
use App\Services\Facturacion\ComprobanteMailer;
use App\Services\Facturacion\TarifaResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class CargaDirectaStoreController extends Controller
{
    public function __invoke(
        Request $request,
        ComprobanteMailer $mailer,
        ContabilizadorService $contabilizador,
        ContrarreembolsoService $contrarreembolso,
        WsfeClient $wsfe,
        ArcaTipoComprobanteResolver $arcaTipos,
    ): Response {
        $empresaCuentasId = (int) $request->user()->current_empresa_id;
        abort_unless($empresaCuentasId, 403);

        $data = $request->validate([
            'empresa_facturadora_id' => ['required', 'integer', 'exists:empresas,id'],
            'origen_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'destino_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'facturar_a_destino' => ['required', 'boolean'],
            'fecha_emision' => ['required', 'date'],
            'tipo_arca' => ['required', 'string', 'in:FA,FB,FC,FCA,FCB,FCC,NDA,NDB,NDC,NDFCA,NDFCB,NDFCC'],
            'comprobante_origen_id' => ['nullable', 'integer'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.descripcion' => ['nullable', 'string', 'max:500'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
            'items.*.tipo' => ['required', 'in:bultos,palets'],
            'items.*.valor_declarado' => ['required', 'numeric', 'min:0'],
            'items.*.importe' => ['required', 'numeric', 'min:0'],
            'items.*.cobrar_seguro' => ['sometimes', 'boolean'],
            'items.*.cobrar_cr' => ['sometimes', 'boolean'],
            'items.*.cr' => ['required', 'numeric', 'min:0'],
            'items.*.remito' => ['nullable', 'string', 'max:100'],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'servicio_minimo' => ['nullable', 'numeric', 'min:0'],
            'servicio_retiro' => ['nullable', 'numeric', 'min:0'],
        ]);

        $user = $request->user();
        $empresaId = (int) $data['empresa_facturadora_id'];
        if (! $user->hasRole('admin')) {
            $empresaPermitida = $empresaId === $empresaCuentasId
                || $user->empresas()->where('empresas.id', $empresaId)->exists();
            abort_unless($empresaPermitida, 403, 'No tienes acceso a la empresa facturadora seleccionada.');
        }

        $cuentaOrigen = TerceroCuenta::query()->findOrFail($data['origen_cuenta_id']);
        $cuentaDestino = TerceroCuenta::query()->findOrFail($data['destino_cuenta_id']);
        abort_unless((int) $cuentaOrigen->empresa_id === $empresaCuentasId, 404);
        abort_unless((int) $cuentaDestino->empresa_id === $empresaCuentasId, 404);

        $cuentaBaseFacturacion = $data['facturar_a_destino'] ? $cuentaDestino : $cuentaOrigen;
        $cuentaFacturacion = TerceroCuenta::query()
            ->where('empresa_id', $empresaId)
            ->where('tercero_id', $cuentaBaseFacturacion->tercero_id)
            ->first();

        if (! $cuentaFacturacion) {
            return back()->withErrors([
                'empresa_facturadora_id' => 'El cliente no tiene una cuenta en la empresa facturadora seleccionada.',
            ])->withInput();
        }

        $facturarCuentaId = (int) $cuentaFacturacion->id;
        $facturarTerceroId = (int) $cuentaFacturacion->tercero_id;

        $empresa = Empresa::query()->findOrFail($empresaId);
        $deposito = Deposito::query()
            ->where('empresa_id', $empresaId)
            ->orderBy('es_central', 'desc')
            ->firstOrFail();
        $fecha = $data['fecha_emision'];

        $tarifaResolver = new TarifaResolver;
        $tarifa = $tarifaResolver->resolve(
            $empresaId,
            (int) $cuentaOrigen->tercero_id,
            (int) $cuentaDestino->tercero_id,
        );
        $cuentaFacturacion->loadMissing('tercero');
        $esNotaDebito = str_starts_with((string) $data['tipo_arca'], 'ND');
        $origenArca = null;
        $tipoArcaFamiliaSeleccionado = match ($data['tipo_arca']) {
            'NDA' => 'FA',
            'NDB' => 'FB',
            'NDC' => 'FC',
            'NDFCA' => 'FCA',
            'NDFCB' => 'FCB',
            'NDFCC' => 'FCC',
            default => null,
        };

        if ($esNotaDebito) {
            if (empty($data['comprobante_origen_id'])) {
                return back()->withErrors([
                    'comprobante_origen_id' => 'Seleccioná el comprobante fiscal de origen para la nota de débito.',
                ])->withInput();
            }

            $origenArca = Comprobante::query()->find($data['comprobante_origen_id']);
            $origenTipo = (string) ($origenArca?->tipo ?? '');
            $origenEsFactura = in_array($origenTipo, [
                'factura_interna', 'factura_a', 'factura_b', 'factura_c',
                'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
            ], true);
            $origenEsNotaCredito = str_starts_with($origenTipo, 'nota_credito');
            $familiaOrigen = match ((string) ($origenArca?->arca_tipo_cbte ?? '')) {
                'FA', 'NCA' => 'FA',
                'FB', 'NCB' => 'FB',
                'FC', 'NCC' => 'FC',
                'FCA' => 'FCA',
                'FCB' => 'FCB',
                'FCC' => 'FCC',
                default => null,
            };

            if (! $origenArca
                || (int) $origenArca->empresa_id !== $empresaId
                || (int) $origenArca->facturar_cuenta_id !== $facturarCuentaId
                || (! $origenEsFactura && ! $origenEsNotaCredito)
                || $origenArca->estado === 'anulada'
                || ! $origenArca->arca_cae
                || ! $tipoArcaFamiliaSeleccionado
                || $familiaOrigen !== $tipoArcaFamiliaSeleccionado
                || (string) $origenArca->moneda !== 'ARS') {
                return back()->withErrors([
                    'comprobante_origen_id' => 'Elegí una factura o nota de crédito autorizada del cliente y tipo ARCA seleccionados.',
                ])->withInput();
            }
        }

        $opcionesArca = $arcaTipos->opcionesFactura(
            $empresa->condicion_iva,
            $cuentaFacturacion->tercero?->condicion_iva,
            (float) array_sum(array_map(fn ($item) => (float) ($item['importe'] ?? 0), $data['items'])),
            $cuentaFacturacion->tercero?->cuit,
        );
        $tiposArcaPermitidos = array_column($opcionesArca, 'code');
        $tipoFacturaParaValidar = match ($data['tipo_arca']) {
            'NDA' => 'FA',
            'NDB' => 'FB',
            'NDC' => 'FC',
            'NDFCA' => 'FCA',
            'NDFCB' => 'FCB',
            'NDFCC' => 'FCC',
            default => (string) $data['tipo_arca'],
        };
        if (! in_array($tipoFacturaParaValidar, $tiposArcaPermitidos, true)) {
            return back()->withErrors(['tipo_arca' => 'El comprobante seleccionado no está permitido para la condición IVA del cliente.'])->withInput();
        }
        $tipoArca = $esNotaDebito
            ? (string) $origenArca->arca_tipo_cbte
            : (string) $data['tipo_arca'];

        $pedidoRecords = [];
        $itemsData = [];
        $bultos = 0;
        $palets = 0;
        $totalImporte = 0.0;
        $totalSeguro = 0.0;
        $totalCr = 0.0;

        foreach ($data['items'] as $row) {
            $cantidad = (int) ($row['cantidad'] ?? 1);
            $tipo = $row['tipo'] ?? 'bultos';
            $vd = (float) ($row['valor_declarado'] ?? 0);
            $importe = (float) ($row['importe'] ?? 0);
            $cobrarSeguro = (bool) ($row['cobrar_seguro'] ?? true) && ($tarifa['usar_seguro'] ?? true);
            $seguro = $cobrarSeguro ? $vd * (float) ($tarifa['seguro_pct'] ?? 0) : 0.0;
            if ($cobrarSeguro && ($tarifa['seguro_minimo'] ?? null) !== null) {
                $seguro = max((float) $tarifa['seguro_minimo'], $seguro);
            }
            if ($cobrarSeguro && ($tarifa['seguro_tope'] ?? null) !== null) {
                $seguro = min((float) $tarifa['seguro_tope'], $seguro);
            }
            $seguro = round($seguro, 2);
            $cr = (bool) ($row['cobrar_cr'] ?? ((float) ($row['cr'] ?? 0) > 0))
                ? (float) ($row['cr'] ?? 0)
                : 0.0;

            if ($tipo === 'bultos') {
                $bultos += $cantidad;
            } else {
                $palets += $cantidad;
            }
            $totalImporte += $importe;
            $totalSeguro += $seguro;
            $totalCr += $cr;

            $descripcion = trim($row['descripcion'] ?? '');

            $itemsData[] = [
                'descripcion' => $descripcion,
                'cantidad' => $cantidad,
                'tipo' => $tipo,
                'valor_declarado' => $vd,
                'importe' => $importe,
                'cobrar_seguro' => $cobrarSeguro,
                'seguro' => $seguro,
                'cobrar_cr' => (bool) ($row['cobrar_cr'] ?? ($cr > 0)),
                'cr' => $cr,
                'remito' => $row['remito'] ?? '',
            ];

            $pedidoRecords[] = [
                'empresa_id' => $empresaId,
                'deposito_id' => $deposito->id,
                'manifiesto_ingreso_id' => null,
                'envio_consolidado_id' => null,
                'remitente_tercero_id' => $cuentaOrigen->tercero_id,
                'destinatario_tercero_id' => $cuentaDestino->tercero_id,
                'remitente_cuenta_id' => $cuentaOrigen->id,
                'destinatario_cuenta_id' => $cuentaDestino->id,
                'paga' => $data['facturar_a_destino'] ? 'destino' : 'origen',
                'remito_numero' => $row['remito'] ?? '',
                'bultos' => $tipo === 'bultos' ? $cantidad : 0,
                'palets' => $tipo === 'palets' ? $cantidad : 0,
                'valor_declarado' => $vd,
                'cr_importe' => $cr > 0 ? $cr : null,
                'es_devolucion' => false,
                'estado' => 'facturado',
                'observacion' => $descripcion ?: null,
                'recepcion_estado' => 'correcto',
            ];
        }

        $ivaPct = $empresa->factura_sin_iva ? 0.0 : (float) ($tarifa['iva_pct'] ?? 0.21);
        // El principal del contrarreembolso son fondos de terceros, no integra la base fiscal de la factura.
        $subtotalGravado = round($totalImporte + $totalSeguro, 2);
        $iva = round($subtotalGravado * $ivaPct, 2);
        $total = round($subtotalGravado + $iva, 2);

        $calc = [
            'moneda' => 'ARS',
            'iva_pct' => $ivaPct,
            'total_importe' => $totalImporte,
            'total_seguro' => $totalSeguro,
            'total_cr' => $totalCr,
            'subtotal_gravado' => $subtotalGravado,
            'iva' => $iva,
            'total' => $total,
            'cotizacion' => ['tasa_ars' => 1],
        ];

        // Propagar servicio minimo/retiro a tarifa si se especifica
        if (isset($data['servicio_minimo']) && $data['servicio_minimo'] !== '' && $data['servicio_minimo'] !== null) {
            $tarifa['servicio_minimo'] = (float) $data['servicio_minimo'];
            // Actualizar tarifa existente para esta relacion
            TarifaRelacion::where('empresa_id', $empresaId)
                ->where('remitente_tercero_id', $cuentaOrigen->tercero_id)
                ->where('destinatario_tercero_id', $cuentaDestino->tercero_id)
                ->update(['servicio_minimo' => (float) $data['servicio_minimo']]);
        }
        if (isset($data['servicio_retiro']) && $data['servicio_retiro'] !== '' && $data['servicio_retiro'] !== null) {
            $tarifa['servicio_retiro'] = (float) $data['servicio_retiro'];
            TarifaRelacion::where('empresa_id', $empresaId)
                ->where('remitente_tercero_id', $cuentaOrigen->tercero_id)
                ->where('destinatario_tercero_id', $cuentaDestino->tercero_id)
                ->update(['servicio_retiro' => (float) $data['servicio_retiro']]);
        }

        $detalleFacturacion = [
            'version' => 'v2',
            'carga_directa' => true,
            'facturar_a_destino' => (bool) $data['facturar_a_destino'],
            'origen_cuenta_id' => (int) $cuentaOrigen->id,
            'destino_cuenta_id' => (int) $cuentaDestino->id,
            'items' => $itemsData,
            'calculo' => $calc,
            'observacion' => $data['observacion'] ?? null,
            'servicio_minimo' => $data['servicio_minimo'] ?? null,
            'servicio_retiro' => $data['servicio_retiro'] ?? null,
        ];
        if ($esNotaDebito) {
            $detalleFacturacion['nota_debito_de'] = $origenArca->id;
            $detalleFacturacion['tipo_arca_solicitado'] = $tipoArcaSeleccionado;
        }

        $maxInterno = Comprobante::query()
            ->where('empresa_id', $empresaId)
            ->where('tipo', 'factura_interna')
            ->max('numero_interno');

        $comprobante = DB::transaction(function () use (
            $empresaId, $facturarCuentaId, $facturarTerceroId, $cuentaDestino, $fecha, $total, $subtotalGravado, $iva,
            $detalleFacturacion, $maxInterno, $pedidoRecords, $contrarreembolso, $esNotaDebito, $origenArca
        ) {
            $comprobante = Comprobante::query()->create([
                'empresa_id' => $empresaId,
                'deposito_id' => $esNotaDebito ? $origenArca->deposito_id : null,
                'facturar_cuenta_id' => $facturarCuentaId,
                'entrega_cuenta_id' => $cuentaDestino->id,
                'tipo' => $esNotaDebito ? 'nota_debito_interna' : 'factura_interna',
                'estado' => 'emitida',
                'moneda' => 'ARS',
                'total' => $total,
                'subtotal' => $subtotalGravado,
                'iva_total' => $iva,
                'numero_interno' => $esNotaDebito ? null : ($maxInterno ? $maxInterno + 1 : 1),
                'fecha_emision' => $fecha,
                'comprobante_origen_id' => $esNotaDebito ? $origenArca->id : null,
                'disponible_para_hoja_ruta' => ! $esNotaDebito,
                'requiere_autorizacion_arca' => true,
                'detalle_facturacion' => $detalleFacturacion,
            ]);

            if ($esNotaDebito) {
                $comprobante->pedidos()->sync($origenArca->pedidos()->pluck('pedidos.id')->all());
            } else {
                $createdPedidos = [];
                foreach ($pedidoRecords as $pr) {
                    $createdPedidos[] = Pedido::query()->create($pr);
                }

                $comprobante->pedidos()->sync(collect($createdPedidos)->pluck('id')->all());
                $contrarreembolso->sincronizarDesdeComprobante($comprobante);
            }

            Tercero::query()
                ->whereKey($facturarTerceroId)
                ->update(['empresa_facturadora_preferida_id' => $empresaId]);

            CtaCteMovimiento::query()->create([
                'empresa_id' => $empresaId,
                'tercero_cuenta_id' => $facturarCuentaId,
                'fecha' => $fecha,
                'tipo' => $esNotaDebito ? 'nota_debito' : 'factura',
                'moneda' => 'ARS',
                'cotizacion_ars' => 1,
                'importe_signed' => $total,
                'referencia_tipo' => 'comprobante',
                'referencia_id' => $comprobante->id,
                'observacion' => ($esNotaDebito ? 'Nota de débito de comprobante '.$origenArca->id : 'Carga directa').' #'.$comprobante->id,
            ]);

            AuditLog::query()->create([
                'user_id' => request()->user()?->id,
                'action' => $esNotaDebito ? 'comprobante.carga_directa_nota_debito' : 'comprobante.carga_directa',
                'subject_type' => Comprobante::class,
                'subject_id' => $comprobante->id,
                'context' => [
                    'total' => $total,
                    'moneda' => 'ARS',
                    'facturar_cuenta_id' => $facturarCuentaId,
                    'entrega_cuenta_id' => $cuentaDestino->id,
                    'items_count' => count($pedidoRecords),
                    'tipo_arca' => $esNotaDebito ? $detalleFacturacion['tipo_arca_solicitado'] : null,
                    'comprobante_origen_id' => $esNotaDebito ? $origenArca->id : null,
                ],
            ]);

            return $comprobante;
        });

        try {
            $contabilizador->contabilizarVenta($comprobante);
        } catch (\Throwable $e) {
            Log::warning('No se pudo contabilizar carga directa', [
                'comprobante_id' => $comprobante->id,
                'error' => $e->getMessage(),
            ]);
        }

        $autorizacionError = null;
        if ($comprobante->requiere_autorizacion_arca) {
            try {
                // Autorizar usando el mismo depósito/PV operativo seleccionado para esta carga.
                $wsfe->autorizarComprobante($comprobante, $deposito, $tipoArca);
                $comprobante->refresh();
            } catch (\Throwable $e) {
                $autorizacionError = $e->getMessage();
                $comprobante->forceFill([
                    'arca_resultado' => 'error',
                    'arca_error' => $autorizacionError,
                ])->save();
                Log::warning('No se pudo autorizar carga directa en ARCA', [
                    'comprobante_id' => $comprobante->id,
                    'empresa_id' => $empresaId,
                    'tipo_arca' => $tipoArca,
                    'error' => $autorizacionError,
                ]);
                AuditLog::query()->create([
                    'user_id' => $request->user()?->id,
                    'action' => 'comprobante.arca_autorizacion_fallida',
                    'subject_type' => Comprobante::class,
                    'subject_id' => $comprobante->id,
                    'context' => [
                        'origen' => 'carga_directa',
                        'tipo_solicitado' => $tipoArca,
                        'mensaje' => $autorizacionError,
                    ],
                ]);
            }
        }

        $comprobante->load('facturarCuenta');
        $emailDestino = trim((string) $comprobante->facturarCuenta?->email);
        $emailSolicitado = $emailDestino !== '';
        $emailResultado = null;
        $puedeEnviarEmail = $comprobante->estado === 'emitida'
            && (! $comprobante->requiere_autorizacion_arca || (bool) $comprobante->arca_cae);

        if ($emailSolicitado && $puedeEnviarEmail) {
            $emailResultado = $mailer->enviarA($comprobante, $emailDestino);
        } elseif ($emailSolicitado) {
            $emailResultado = false;
        }

        $nombreComprobante = $esNotaDebito ? 'Nota de débito' : 'Factura';
        $mensajeExito = "{$nombreComprobante} #{$comprobante->id} creada (total ARS ".number_format($total, 2, ',', '.').')'.($comprobante->arca_cae ? " y autorizada en ARCA (CAE {$comprobante->arca_cae}). " : '. ').($comprobante->facturarCuenta?->nombre_cuenta ? 'Facturada a '.$comprobante->facturarCuenta->nombre_cuenta.'.' : '');
        $mensajeError = $autorizacionError
            ? "{$nombreComprobante} #{$comprobante->id} creada pero no se pudo autorizar en ARCA: {$autorizacionError}. Podés reintentar desde Comprobantes."
            : null;

        if ($emailSolicitado) {
            if (! $emailResultado) {
                if (! $puedeEnviarEmail) {
                    $detalleCorreo = 'La factura se enviará cuando tenga autorización de ARCA.';
                } else {
                    $mailDriver = (string) config('mail.default');
                    $detalleCorreo = $mailDriver === 'log'
                        ? 'MAIL_MAILER está en "log" y no entrega mensajes; configurá SMTP en laravel/.env.'
                        : "No se pudo enviar a {$emailDestino}; revisá MAIL_HOST/MAIL_PORT/credenciales y los logs del contenedor app.";
                }
                $mensajeError = trim(($mensajeError ? $mensajeError.' ' : '').'No se envió la factura por email. '.$detalleCorreo);
            } else {
                $mensajeExito .= " El transporte de correo aceptó el mensaje para {$emailDestino}.";
            }
        }

        $redirect = redirect()
            ->route('facturacion.carga-directa.create')
            ->with('flash.success', $mensajeExito);

        if ($mensajeError) {
            $redirect->with('flash.error', $mensajeError);
        }

        if ($comprobante->arca_cae) {
            return Inertia::location(route('operacion.comprobantes.print', [
                'comprobante' => $comprobante->id,
                'autoprint' => 1,
            ]));
        }

        return $redirect;

    }
}
