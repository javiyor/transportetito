<?php

namespace Tests\Unit;

use App\Models\Tercero;
use PHPUnit\Framework\TestCase;

class TerceroCuitTest extends TestCase
{
    public function test_accepts_valid_formatted_and_unformatted_cuits(): void
    {
        $this->assertTrue(Tercero::cuitValido('30-50191240-5'));
        $this->assertTrue(Tercero::cuitValido('30709596914'));
    }

    public function test_rejects_invalid_checksum_and_length(): void
    {
        $this->assertFalse(Tercero::cuitValido('30-50191240-6'));
        $this->assertFalse(Tercero::cuitValido('1234567890'));
    }
}
