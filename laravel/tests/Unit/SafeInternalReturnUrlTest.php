<?php

namespace Tests\Unit;

use App\Services\Navigation\SafeInternalReturnUrl;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class SafeInternalReturnUrlTest extends TestCase
{
    public function test_internal_return_url_is_preserved(): void
    {
        $request = Request::create('/cobranzas/cuentas-corrientes/368', 'GET', [
            'return_to' => '/cobranzas/cuentas-corrientes?filtro=todos',
        ]);

        $this->assertSame(
            '/cobranzas/cuentas-corrientes?filtro=todos',
            (new SafeInternalReturnUrl)->resolve($request, '/fallback'),
        );
    }

    public function test_external_return_url_uses_fallback(): void
    {
        $request = Request::create('/cobranzas/cuentas-corrientes/368', 'GET', [
            'return_to' => 'https://example.com/',
        ]);

        $this->assertSame('/fallback', (new SafeInternalReturnUrl)->resolve($request, '/fallback'));
    }
}
