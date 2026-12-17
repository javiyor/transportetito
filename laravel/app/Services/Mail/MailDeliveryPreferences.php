<?php

namespace App\Services\Mail;

use App\Models\ConfiguracionCorreo;

class MailDeliveryPreferences
{
    public function defaults(): array
    {
        $settings = ConfiguracionCorreo::query()->find(1);

        return [
            'auto_send_invoices' => (bool) ($settings?->auto_send_invoices ?? true),
            'auto_send_receipts_default' => (bool) ($settings?->auto_send_receipts_default ?? true),
            'auto_send_delivery_sheets' => (bool) ($settings?->auto_send_delivery_sheets ?? true),
            'auto_send_pre_receipts_default' => (bool) ($settings?->auto_send_pre_receipts_default ?? true),
        ];
    }

    public function enabled(string $preference): bool
    {
        return (bool) ($this->defaults()[$preference] ?? false);
    }
}
