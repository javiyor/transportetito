<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Services\Mail\CompanyEmailRecipients;
use PHPUnit\Framework\TestCase;

class CompanyEmailRecipientsTest extends TestCase
{
    public function test_document_mailboxes_replace_the_fallback_and_accept_multiple_addresses(): void
    {
        $empresa = new Empresa([
            'emails_facturas' => "facturas@example.com; admin@example.com, FACTURAS@example.com\n",
        ]);

        $recipients = (new CompanyEmailRecipients)->resolve($empresa, 'facturas', 'cliente@example.com');

        $this->assertSame(['facturas@example.com', 'admin@example.com'], $recipients);
    }

    public function test_empty_document_mailbox_preserves_the_existing_recipient(): void
    {
        $empresa = new Empresa(['emails_recibos' => '']);

        $recipients = (new CompanyEmailRecipients)->resolve($empresa, 'recibos', 'cliente@example.com');

        $this->assertSame(['cliente@example.com'], $recipients);
    }
}
