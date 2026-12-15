<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\Recibo;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CuentaCorrienteReciboDestroyController extends Controller
{
    public function __invoke(Request $request, Recibo $recibo, CuentaCorrienteAccess $access): RedirectResponse
    {
        $cuenta = $recibo->cuenta()->firstOrFail();
        abort_unless((int) $recibo->empresa_id === (int) $cuenta->empresa_id, 404);
        abort_unless($access->puedeAcceder($request->user(), $cuenta), 404);

        return back()->with('flash.error', 'Los recibos se conservan en el historial. Usá “Anular” para revertir la cuenta corriente y registrar su contraasiento.');
    }
}
