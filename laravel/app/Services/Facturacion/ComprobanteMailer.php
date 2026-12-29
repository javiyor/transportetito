<?php

namespace App\Services\Facturacion;

use App\Mail\ComprobanteEmitidoMail;
use App\Models\Comprobante;
use App\Services\Arca\ArcaQrService;
use App\Services\Mail\CompanyEmailRecipients;
use App\Services\Mail\EmailAddressList;
use App\Services\Mail\MailConfigurationService;
use App\Services\Mail\MailDeliveryPreferences;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

class ComprobanteMailer
{
    public function __construct(
        private MailConfigurationService $mailConfiguration,
        private CompanyEmailRecipients $emailRecipients,
        private MailDeliveryPreferences $mailPreferences,
        private ArcaQrService $qrService,
    ) {}

    public function enviarSiCorresponde(Comprobante $comprobante): void
    {
        if (! $this->automaticSendEnabled()) {
            return;
        }

        $comprobante->loadMissing(['facturarCuenta', 'empresa']);
        $cuenta = $comprobante->facturarCuenta;
        $esNotaCreditoDebito = str_starts_with((string) $comprobante->tipo, 'nota_credito')
            || str_starts_with((string) $comprobante->tipo, 'nota_debito');
        $emailCuenta = $cuenta?->emailAddressesFor('facturas') ?? [];
        $configuredRecipients = $comprobante->empresa
            ? $this->emailRecipients->configured($comprobante->empresa, 'facturas')
            : [];
        if ($configuredRecipients === [] && ($emailCuenta === [] || (! $esNotaCreditoDebito && ! $cuenta?->enviar_comprobantes_por_email))) {
            return;
        }

        $this->enviarAutomaticamenteA(
            $comprobante,
            $this->recipientsFor($comprobante, 'facturas', $emailCuenta),
        );
    }

    public function programarEnvioPendienteCae(Comprobante $comprobante): bool
    {
        if (! $this->automaticSendEnabled()) {
            return false;
        }

        $comprobante->loadMissing('facturarCuenta');
        $emails = $this->recipientsFor(
            $comprobante,
            'facturas',
            $comprobante->facturarCuenta?->emailAddressesFor('facturas') ?? [],
        );
        if ($emails === []) {
            return false;
        }

        $detalle = (array) ($comprobante->detalle_facturacion ?? []);
        $detalle['envio_email_pendiente_cae'] = true;
        $comprobante->forceFill(['detalle_facturacion' => $detalle])->save();

        return true;
    }

    public function automaticSendEnabled(): bool
    {
        return $this->mailPreferences->enabled('auto_send_invoices');
    }

    public function enviarAutomaticamenteA(Comprobante $comprobante, string|array $email): bool
    {
        if (! $this->automaticSendEnabled()) {
            return false;
        }

        return $this->enviarA($comprobante, $email);
    }

    public function recipientsFor(Comprobante $comprobante, string $documentType, string|array|null $fallback = null): array
    {
        $comprobante->loadMissing('empresa');

        return $comprobante->empresa
            ? $this->emailRecipients->resolve($comprobante->empresa, $documentType, $fallback)
            : EmailAddressList::parse(is_array($fallback) ? implode(',', $fallback) : $fallback);
    }

    public function enviarA(Comprobante $comprobante, string|array $email): bool
    {
        $this->mailConfiguration->loadAndApply();
        $mailer = (string) config('mail.default');
        if ($mailer === 'log') {
            Log::warning('No se entregó el comprobante: el mailer activo solo registra mensajes en logs', [
                'comprobante_id' => $comprobante->id,
                'empresa_id' => $comprobante->empresa_id,
                'facturar_cuenta_id' => $comprobante->facturar_cuenta_id,
                'mailer' => $mailer,
            ]);

            return false;
        }

        try {
            $url = URL::temporarySignedRoute('comprobantes.publico', now()->addDays(30), [
                'comprobante' => $comprobante->id,
            ]);

            $qrDataUri = null;
            try {
                $qrDataUri = $this->qrService->generar($comprobante);
            } catch (Throwable $exception) {
                Log::warning('No se pudo generar el QR de la factura para el email', [
                    'comprobante_id' => $comprobante->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            Mail::to($email)->send(new ComprobanteEmitidoMail($comprobante, $url, $qrDataUri));
            Log::info('Comprobante aceptado por el transporte de correo', [
                'comprobante_id' => $comprobante->id,
                'empresa_id' => $comprobante->empresa_id,
                'facturar_cuenta_id' => $comprobante->facturar_cuenta_id,
                'mailer' => $mailer,
            ]);

            return true;
        } catch (Throwable $exception) {
            Log::error('Falló el envío del comprobante por correo', [
                'comprobante_id' => $comprobante->id,
                'empresa_id' => $comprobante->empresa_id,
                'facturar_cuenta_id' => $comprobante->facturar_cuenta_id,
                'mailer' => $mailer,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
