<?php

namespace App\Http\Controllers\Operacion\Repartos;

use App\Http\Controllers\Controller;
use App\Mail\EntregaNotificacionMail;
use App\Mail\HojaRutaCierreMail;
use App\Models\Empresa;
use App\Models\HojaRuta;
use App\Models\PreRecibo;
use App\Models\PreReciboAplicacion;
use App\Models\PreReciboItem;
use App\Services\Mail\CompanyEmailRecipients;
use App\Services\Mail\EmailAddressList;
use App\Services\Mail\MailDeliveryPreferences;
use App\Services\Moneda\TipoCambioResolver;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class HojaRutaCerrarController extends Controller
{
    public function __invoke(Request $request, HojaRuta $hoja, TipoCambioResolver $tipoCambioResolver, MailDeliveryPreferences $mailPreferences, CompanyEmailRecipients $emailRecipients): RedirectResponse
    {
        $request->validate([
            'confirm' => ['required', 'boolean'],
        ]);

        $yaCerrada = $hoja->estado === 'cerrada';
        $empresa = Empresa::query()->findOrFail($hoja->empresa_id);
        $preRecibosGenerados = 0;

        DB::transaction(function () use ($request, $hoja, $empresa, $tipoCambioResolver, $yaCerrada, &$preRecibosGenerados) {
            $items = $hoja->items()->with('comprobante')->get();

            $grouped = [];
            foreach ($items as $item) {
                // Compatibilidad con entregas guardadas antes de sincronizar los campos
                // que consume el generador de pre-recibos.
                if (($item->cobro_estado === 'no_cobrado' || ! $item->cobro_estado)
                    && (float) $item->importe_cobrado > 0) {
                    $medio = match ($item->forma_pago) {
                        'efectivo' => 'efectivo',
                        'transferencia' => 'transferencia',
                        'cheque' => 'cheque',
                        default => null,
                    };
                    if ($medio) {
                        $item->update([
                            'cobro_estado' => 'cobrado',
                            'cobro_medio' => $medio,
                            'cobro_importe' => round((float) $item->importe_cobrado, 2),
                            'cobro_moneda' => $item->comprobante?->moneda ?: 'ARS',
                            'cobro_destino' => 'a_factura',
                            'cobro_detalle' => ['forma_pago_repartidor' => $item->forma_pago],
                            'cobro_registrado_por_user_id' => $request->user()->id,
                            'cobro_registrado_at' => now(),
                        ]);
                    }
                }

                if (! in_array($item->estado_entrega, ['entregado', 'entregado_con_diferencia'], true)) {
                    continue;
                }
                if ($item->cobro_estado === 'no_cobrado' || ! $item->cobro_importe || ! $item->cobro_medio) {
                    continue;
                }

                $key = (string) $item->entrega_cuenta_id;
                $grouped[$key] ??= [];
                $grouped[$key][] = $item;
            }

            foreach ($grouped as $cuentaId => $cuentaItems) {
                $preReciboExistente = PreRecibo::query()
                    ->where('hoja_ruta_id', $hoja->id)
                    ->where('tercero_cuenta_id', (int) $cuentaId)
                    ->where('sentido', 'cobro')
                    ->first();
                if ($preReciboExistente) {
                    continue;
                }

                $moneda = (string) ($cuentaItems[0]->cobro_moneda ?: $cuentaItems[0]->comprobante->moneda);
                $cotizacion = $tipoCambioResolver->resolver($empresa, $moneda, $hoja->fecha->toDateString());

                $pre = PreRecibo::query()->create([
                    'empresa_id' => $hoja->empresa_id,
                    'deposito_id' => $hoja->deposito_id,
                    'hoja_ruta_id' => $hoja->id,
                    'tercero_cuenta_id' => (int) $cuentaId,
                    'sentido' => 'cobro',
                    'estado' => 'borrador',
                    'moneda' => $moneda,
                    'cotizacion_ars' => $cotizacion['tasa_ars'],
                    'total' => 0,
                    'fecha' => $hoja->fecha->toDateString(),
                    'creado_por_user_id' => $request->user()->id,
                ]);

                $total = 0;
                foreach ($cuentaItems as $item) {
                    $importe = (float) $item->cobro_importe;
                    $total += $importe;

                    PreReciboItem::query()->create([
                        'pre_recibo_id' => $pre->id,
                        'medio' => $item->cobro_medio,
                        'moneda' => (string) ($item->cobro_moneda ?: $moneda),
                        'cotizacion_ars' => $tipoCambioResolver->resolver($empresa, (string) ($item->cobro_moneda ?: $moneda), $hoja->fecha->toDateString())['tasa_ars'],
                        'importe' => $importe,
                        'detalle' => array_merge((array) ($item->cobro_detalle ?? []), array_filter([
                            'foto_remito_firmado' => $item->foto_remito_firmado,
                            'foto_comprobante_pago' => $item->foto_comprobante_pago,
                        ])),
                    ]);

                    if (($item->cobro_destino ?: 'a_factura') === 'a_cuenta') {
                        PreReciboAplicacion::query()->create([
                            'pre_recibo_id' => $pre->id,
                            'comprobante_id' => null,
                            'modo' => 'a_cuenta',
                            'moneda' => (string) ($item->cobro_moneda ?: $moneda),
                            'cotizacion_ars' => $tipoCambioResolver->resolver($empresa, (string) ($item->cobro_moneda ?: $moneda), $hoja->fecha->toDateString())['tasa_ars'],
                            'importe' => $importe,
                        ]);
                    } else {
                        PreReciboAplicacion::query()->create([
                            'pre_recibo_id' => $pre->id,
                            'comprobante_id' => $item->comprobante_id,
                            'modo' => 'a_factura',
                            'moneda' => (string) ($item->cobro_moneda ?: $moneda),
                            'cotizacion_ars' => $tipoCambioResolver->resolver($empresa, (string) ($item->cobro_moneda ?: $moneda), $hoja->fecha->toDateString())['tasa_ars'],
                            'importe' => $importe,
                        ]);
                    }
                }

                $pre->update(['total' => $total]);
                $preRecibosGenerados++;

            }

            if (! $yaCerrada) {
                $hoja->update(['estado' => 'cerrada']);
            }
        });

        // Send notifications after closing (best-effort, outside transaction)
        if (! $yaCerrada) {
            $this->enviarNotificaciones(
                $hoja,
                $mailPreferences->enabled('auto_send_delivery_sheets'),
                $emailRecipients->resolveForCompany($empresa, 'hojas_ruta', $empresa->email),
                $emailRecipients->configured($empresa, 'hojas_ruta'),
            );
        }

        return redirect()->route('operacion.repartos.hojas.show', $hoja)
            ->with('success', $yaCerrada
                ? ($preRecibosGenerados > 0 ? 'Se generaron los pre-recibos faltantes de la hoja.' : 'No hay pre-recibos pendientes de generar.')
                : 'Hoja de ruta cerrada.');
    }

    private function enviarNotificaciones(HojaRuta $hoja, bool $enviarEmail, array $emailsEmpresa, array $emailsHojaRuta): array
    {
        $emailCount = 0;
        $whatsappCount = 0;
        $resultados = [];
        $empresaEmailEnviado = false;

        if ($enviarEmail && $emailsEmpresa !== []) {
            try {
                Mail::to($emailsEmpresa)->send(new HojaRutaCierreMail($hoja));
                $emailCount++;
                $empresaEmailEnviado = true;
            } catch (\Throwable $e) {
                Log::error('Error enviando aviso de cierre de hoja de ruta', [
                    'hoja_ruta_id' => $hoja->id,
                    'to' => $emailsEmpresa,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $hoja->load(['items' => function ($q) {
            $q->with('entregaCuenta:id,email,emails_hojas_ruta,whatsapp_numero,tercero_id');
            $q->with('entregaCuenta.tercero:id,razon_social');
        }]);

        $whatsapp = app(WhatsAppClient::class);

        foreach ($hoja->items as $item) {
            if (! in_array($item->estado_entrega, ['entregado', 'entregado_con_diferencia'])) {
                continue;
            }

            $emailsCuenta = $item->email_contacto
                ? EmailAddressList::parse($item->email_contacto)
                : ($item->entregaCuenta?->emailAddressesFor('hojas_ruta') ?? []);
            $emailsEntrega = $emailsCuenta !== [] ? $emailsCuenta : $emailsHojaRuta;
            $toWhatsapp = $item->entregaCuenta?->whatsapp_numero;

            $itemResult = ['item_id' => $item->id, 'email' => false, 'whatsapp' => false];

            if ($enviarEmail && $emailsEntrega !== []) {
                try {
                    Mail::to($emailsEntrega)->send(new EntregaNotificacionMail($item, ''));
                    $itemResult['email'] = true;
                    $emailCount++;
                } catch (\Throwable $e) {
                    Log::error('Error enviando email de entrega', [
                        'item_id' => $item->id,
                        'to' => $emailsEntrega,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($toWhatsapp) {
                try {
                    $mensaje = "Transporte Tito - Tu envio fue entregado a {$item->recibe_nombre} el ".(optional($item->fecha_entrega)->format('d/m/Y H:i') ?? '-');
                    $ok = $whatsapp->sendText($toWhatsapp, $mensaje);
                    $itemResult['whatsapp'] = $ok;
                    if ($ok) {
                        $whatsappCount++;
                    }
                } catch (\Throwable $e) {
                    Log::error('Error enviando WhatsApp de entrega', [
                        'item_id' => $item->id,
                        'to' => $toWhatsapp,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $resultados[] = $itemResult;
        }

        $hoja->update(['notificaciones_enviadas' => $resultados]);

        return [
            'email_count' => $emailCount,
            'whatsapp_count' => $whatsappCount,
            'empresa_email_configurado' => $emailsEmpresa !== [],
            'empresa_email_enviado' => $empresaEmailEnviado,
        ];
    }
}
