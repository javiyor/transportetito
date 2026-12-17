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

        return collect(preg_split('/[,;\r\n]+/', (string) $empresa->{$field}) ?: [])
            ->map(fn (string $email) => trim($email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique(fn (string $email) => mb_strtolower($email))
            ->values()
            ->all();
    }

    public function resolve(Empresa $empresa, string $documentType, ?string $fallback = null): array
    {
        $configured = $this->configured($empresa, $documentType);
        if ($configured !== []) {
            return $configured;
        }

        $fallback = trim((string) $fallback);

        return filter_var($fallback, FILTER_VALIDATE_EMAIL) !== false ? [$fallback] : [];
    }
}
