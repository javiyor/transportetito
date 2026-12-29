<?php

namespace App\Http\Controllers\Operacion\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\Deposito;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use App\Services\Arca\WsfeClient;
use App\Services\Facturacion\ComprobanteMailer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ComprobanteAutorizarArcaController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, WsfeClient $wsfe, ArcaTipoComprobanteResolver $arcaTipos, ComprobanteMailer $mailer): RedirectResponse
    {
        $empresaId = (int) $request->user()->current_empresa_id;
        abort_unless((int) $comprobante->empresa_id === $empresaId, 404);

        $tipoArcaManual = (string) ($comprobante->arca_tipo_cbte ?: data_get($comprobante->detalle_facturacion, 'arca_tipo_solicitado', ''));
        $esCargaManualPendiente = (string) $comprobante->tipo === 'factura_manual'
            && (bool) data_get($comprobante->detalle_facturacion, 'manual')
            && ! $comprobante->arca_cae
            && in_array($tipoArcaManual, ['1', '6', '11', '201', '206', '211', 'FA', 'FB', 'FC', 'FCA', 'FCB', 'FCC'], true);
        if ($esCargaManualPendiente) {
            abort_unless($request->user()->hasAnyRole(['facturacion', 'admin']), 403);

            $detalle = (array) ($comprobante->detalle_facturacion ?? []);
            $detalle['disponible_para_hoja_ruta_solicitada'] = (bool) ($comprobante->disponible_para_hoja_ruta ?? true);
            $comprobante->forceFill([
                'tipo' => 'factura_interna',
                'requiere_autorizacion_arca' => true,
                'disponible_para_hoja_ruta' => false,
                'detalle_facturacion' => $detalle,
            ])->save();
        }

        if (! in_array((string) $comprobante->tipo, ['factura_interna', 'nota_credito_interna', 'nota_debito_interna'], true)) {
            return back()->with('flash.error', 'Este comprobante no es fiscal para autorizar en ARCA.');
        }

        if (! $request->user()->hasAnyRole(['facturacion', 'admin'])
            && ! in_array((string) $comprobante->tipo, ['nota_credito_interna', 'nota_debito_interna'], true)) {
            abort(403);
        }

        if ((bool) $comprobante->requiere_autorizacion_arca !== true) {
            return back()->with('flash.error', 'Este comprobante no requiere autorizacion ARCA.');
        }

        if (! empty($comprobante->arca_cae)) {
            return back()->with('flash.error', 'El comprobante ya tiene CAE y no se puede volver a autorizar.');
        }

        $data = $request->validate([
            'tipo' => ['required', 'in:FA,FB,FC,FCA,FCB,FCC,NCA,NCB,NCC'],
        ]);

        if ((string) $comprobante->tipo === 'factura_interna') {
            $comprobante->loadMissing(['empresa:id,condicion_iva', 'facturarCuenta.tercero:id,condicion_iva,cuit']);
            $permitidos = collect($arcaTipos->opcionesFactura(
                $comprobante->empresa?->condicion_iva,
                $comprobante->facturarCuenta?->tercero?->condicion_iva,
                (float) $comprobante->total,
                $comprobante->facturarCuenta?->tercero?->cuit,
            ))->pluck('code')->all();

            if (! in_array((string) $data['tipo'], $permitidos, true)) {
                return back()->with('flash.error', 'El tipo ARCA seleccionado no corresponde a la condicion IVA del cliente.');
            }
        }

        $depositoCentral = Deposito::query()
            ->where('empresa_id', $empresaId)
            ->where('es_central', true)
            ->orderBy('id')
            ->first();

        if (! $depositoCentral) {
            return back()->with('flash.error', 'No hay depósito central configurado para esta empresa; no se envió la solicitud a ARCA.');
        }

        try {
            $wsfe->autorizarComprobante($comprobante, $depositoCentral, (string) $data['tipo']);
        } catch (\Throwable $e) {
            $comprobante->forceFill([
                'arca_error' => $comprobante->arca_error ?: $e->getMessage(),
                'arca_resultado' => $comprobante->arca_resultado ?: 'error',
            ])->save();

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.arca_autorizacion_fallida',
                'subject_type' => Comprobante::class,
                'subject_id' => $comprobante->id,
                'context' => [
                    'tipo_solicitado' => $data['tipo'],
                    'mensaje' => $e->getMessage(),
                ],
            ]);

            return back()->with('flash.error', $e->getMessage());
        }

        $comprobante->refresh();

        if ((string) $comprobante->tipo === 'factura_interna'
            && (bool) data_get($comprobante->detalle_facturacion, 'manual')
            && $comprobante->arca_cae) {
            $detalleFacturacion = $comprobante->detalle_facturacion ?? [];
            $disponibleSolicitado = (bool) ($detalleFacturacion['disponible_para_hoja_ruta_solicitada'] ?? false);
            $comprobante->forceFill(['disponible_para_hoja_ruta' => $disponibleSolicitado])->save();
            $comprobante->refresh();
        }

        $emailEnviado = false;
        $emailError = null;
        $detalleFacturacion = $comprobante->detalle_facturacion ?? [];
        $esNotaCreditoDebito = str_starts_with((string) $comprobante->tipo, 'nota_credito')
            || str_starts_with((string) $comprobante->tipo, 'nota_debito');
        if ((! empty($detalleFacturacion['envio_email_pendiente_cae']) || $esNotaCreditoDebito) && $comprobante->arca_cae) {
            $comprobante->load('facturarCuenta');
            $emails = $mailer->recipientsFor($comprobante, 'facturas', $comprobante->facturarCuenta?->emailAddressesFor('facturas') ?? []);

            if ($emails === []) {
                if (! empty($detalleFacturacion['envio_email_pendiente_cae'])) {
                    $emailError = 'Comprobante autorizado, pero no hay destinatarios de email configurados.';
                }
            } elseif (! $mailer->automaticSendEnabled()) {
                unset($detalleFacturacion['envio_email_pendiente_cae']);
                $comprobante->forceFill(['detalle_facturacion' => $detalleFacturacion])->save();
            } elseif ($mailer->enviarAutomaticamenteA($comprobante, $emails)) {
                unset($detalleFacturacion['envio_email_pendiente_cae']);
                $comprobante->forceFill(['detalle_facturacion' => $detalleFacturacion])->save();
                $emailEnviado = true;
            } else {
                $emailError = 'Comprobante autorizado, pero no se pudo enviar el email. Revisá la configuración de correo.';
            }
        }

        AuditLog::query()->create([
            'user_id' => $request->user()->id,
            'action' => 'comprobante.arca_autorizado',
            'subject_type' => Comprobante::class,
            'subject_id' => $comprobante->id,
            'context' => [
                'tipo_solicitado' => $data['tipo'],
                'arca_cae' => $comprobante->arca_cae,
                'arca_numero' => $comprobante->arca_numero,
                'arca_punto_venta' => $comprobante->arca_punto_venta,
            ],
        ]);

        $mensaje = 'Comprobante autorizado en ARCA (CAE generado).';
        if ($emailEnviado) {
            $mensaje .= ' Se envió al email del cliente.';
        }
        $redirect = back()->with('flash.success', $mensaje);
        if ($emailError) {
            $redirect->with('flash.error', $emailError);
        }

        return $redirect;
    }
}
