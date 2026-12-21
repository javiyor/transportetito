<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\PreRecibo;
use App\Models\Recibo;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Cobranzas\PreReciboConfirmer;
use App\Services\Cobranzas\PreReciboDuplicateMatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PreReciboVincularReciboController extends Controller
{
    public function __invoke(
        Request $request,
        PreRecibo $preRecibo,
        CuentaCorrienteAccess $access,
        PreReciboConfirmer $confirmer,
        PreReciboDuplicateMatcher $matcher,
    ): RedirectResponse {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'recibo_id' => ['required', 'integer', 'exists:recibos,id'],
        ]);

        $sourceAccount = $preRecibo->cuenta()->firstOrFail();
        $targetAccount = TerceroCuenta::query()
            ->where('empresa_id', (int) $data['empresa_id'])
            ->where('tercero_id', $sourceAccount->tercero_id)
            ->where('activo', true)
            ->firstOrFail();
        abort_unless($request->user()->hasRole('admin') || $access->puedeAcceder($request->user(), $targetAccount), 404);

        $errores = $confirmer->erroresValidacion($preRecibo);
        if ($errores !== []) {
            return back()->with('flash.error', implode(' ', $errores));
        }

        $matcher->vincular(
            $preRecibo,
            Recibo::query()->findOrFail((int) $data['recibo_id']),
            $targetAccount,
        );

        return redirect()
            ->route('cobranzas.pre-recibos.show', ['preRecibo' => $preRecibo->id, 'empresa_id' => $targetAccount->empresa_id])
            ->with('flash.success', 'Pre-recibo vinculado al recibo existente; se conservaron sus aplicaciones.');
    }
}
