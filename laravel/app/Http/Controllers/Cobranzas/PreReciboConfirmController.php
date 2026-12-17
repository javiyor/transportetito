<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\PreRecibo;
use App\Services\Cobranzas\PreReciboConfirmer;
use App\Services\Navigation\SafeInternalReturnUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PreReciboConfirmController extends Controller
{
    public function __invoke(Request $request, PreRecibo $preRecibo, PreReciboConfirmer $confirmer, SafeInternalReturnUrl $returnUrl): RedirectResponse
    {
        $empresaId = (int) $request->user()->current_empresa_id;
        abort_unless((int) $preRecibo->empresa_id === $empresaId, 404);

        $data = $request->validate([
            'send_email' => ['nullable', 'boolean'],
            'items' => ['sometimes', 'array', 'min:1'],
        ]);

        if ($preRecibo->estado === 'confirmado') {
            return redirect()->to($returnUrl->resolve($request, route('cobranzas.pre-recibos.show', $preRecibo)));
        }

        if (isset($data['items'])) {
            $confirmer->actualizarMediosPago($preRecibo, $data['items']);
        }

        $erroresValidacion = $confirmer->erroresValidacion($preRecibo);
        if ($erroresValidacion !== []) {
            return back()->with('flash.error', implode(' ', $erroresValidacion));
        }

        $recibo = $confirmer->confirm($preRecibo, (int) $request->user()->id);

        $confirmer->sendEmailIfRequested($recibo, (bool) ($data['send_email'] ?? false));

        return redirect()
            ->to($returnUrl->resolve($request, route('cobranzas.pre-recibos.show', $preRecibo)))
            ->with('flash.success', 'Pre-recibo confirmado.');
    }
}
