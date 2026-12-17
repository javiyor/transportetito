<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Services\Mail\CompanyEmailRecipients;
use PHPUnit\Framework\TestCase;

class CompanyEmailRecipientsTest extends TestCase
{
    public function test_company_document_mailbox_is_used_when_account_has_no_email(): void
    {
        $empresa = new Empresa([
            'emails_facturas' => "facturas@example.com; admin@example.com, FACTURAS@example.com\n",
        ]);

        $recipients = (new CompanyEmailRecipients)->resolve($empresa, 'facturas');

        $this->assertSame(['facturas@example.com', 'admin@example.com'], $recipients);
    }

    public function test_empty_document_mailbox_preserves_the_existing_recipient(): void
    {
        $empresa = new Empresa(['emails_recibos' => '']);

        $recipients = (new CompanyEmailRecipients)->resolve($empresa, 'recibos', 'cliente@example.com');

        $this->assertSame(['cliente@example.com'], $recipients);
    }

    public function test_empty_document_mailbox_preserves_all_account_recipients(): void
    {
        $empresa = new Empresa(['emails_recibos' => null]);

        $recipients = (new CompanyEmailRecipients)->resolve($empresa, 'recibos', [
            'cliente@example.com',
            'cobranzas@example.com',
        ]);

        $this->assertSame(['cliente@example.com', 'cobranzas@example.com'], $recipients);
    }

    public function test_account_recipients_take_precedence_over_company_document_mailbox(): void
    {
        $empresa = new Empresa(['emails_facturas' => 'facturas@empresa.com']);

        $recipients = (new CompanyEmailRecipients)->resolve($empresa, 'facturas', [
            'contacto@cliente.com',
            'administracion@cliente.com',
        ]);

        $this->assertSame(['contacto@cliente.com', 'administracion@cliente.com'], $recipients);
    }
}
