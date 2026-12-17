<?php

namespace App\Services\Mail;

class EmailAddressList
{
    public static function parse(?string $value): array
    {
        return collect(preg_split('/[,;\r\n]+/', (string) $value) ?: [])
            ->map(fn (string $email) => trim($email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique(fn (string $email) => mb_strtolower($email))
            ->values()
            ->all();
    }

    public static function isValid(?string $value): bool
    {
        foreach (preg_split('/[,;\r\n]+/', (string) $value) ?: [] as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
        }

        return true;
    }

    public static function normalize(?string $value): ?string
    {
        $emails = self::parse($value);

        return $emails === [] ? null : implode(', ', $emails);
    }
}
