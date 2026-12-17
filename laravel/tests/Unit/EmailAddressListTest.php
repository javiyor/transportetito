<?php

namespace Tests\Unit;

use App\Models\TerceroCuenta;
use App\Services\Mail\EmailAddressList;
use PHPUnit\Framework\TestCase;

class EmailAddressListTest extends TestCase
{
    public function test_it_parses_multiple_addresses_deduplicates_and_normalizes_them(): void
    {
        $value = "facturas@example.com; admin@example.com, FACTURAS@example.com\n";

        $this->assertSame(['facturas@example.com', 'admin@example.com'], EmailAddressList::parse($value));
        $this->assertSame('facturas@example.com, admin@example.com', EmailAddressList::normalize($value));
        $this->assertTrue(EmailAddressList::isValid($value));
    }

    public function test_it_rejects_invalid_entries_and_preserves_legacy_single_email(): void
    {
        $this->assertFalse(EmailAddressList::isValid('valid@example.com, not-an-email'));

        $cuenta = new TerceroCuenta(['email' => 'legacy@example.com']);
        $this->assertSame(['legacy@example.com'], $cuenta->emailAddressesFor('facturas'));
    }

    public function test_the_new_list_takes_precedence_over_the_legacy_primary_address(): void
    {
        $cuenta = new TerceroCuenta([
            'email' => 'main@example.com',
            'emails_facturas' => 'main@example.com, accounting@example.com',
        ]);

        $this->assertSame(['main@example.com', 'accounting@example.com'], $cuenta->emailAddressesFor('facturas'));
        $this->assertSame(['main@example.com'], $cuenta->emailAddressesFor('recibos'));
    }
}
