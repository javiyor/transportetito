<?php

namespace App\Services\Mail;

use App\Models\Empresa;

class CompanyEmailRecipients
{
    public function configured(Empresa $empresa, string $documentType): array
    {
        $field = match ($documentType) {
            'facturas' => 'emails_facturas',
            'recibos' => 'emails_recibos',
            'hojas_ruta' => 'emails_hojas_ruta',
            'pre_recibos' => 'emails_pre_recibos',
            default => null,
        };

        if ($field === null) {
            return [];
        }

        return EmailAddressList::parse((string) $empresa->{$field});
    }

    public function resolve(Empresa $empresa, string $documentType, string|array|null $fallback = null): array
    {
        $fallbackEmails = EmailAddressList::parse(is_array($fallback) ? implode(',', $fallback) : $fallback);
        if ($fallbackEmails !== []) {
            return $fallbackEmails;
        }

        return $this->configured($empresa, $documentType);
    }

    public function resolveForCompany(Empresa $empresa, string $documentType, ?string $fallback = null): array
    {
        $configured = $this->configured($empresa, $documentType);
        if ($configured !== []) {
            return $configured;
        }

        return EmailAddressList::parse($fallback);
    }
}
