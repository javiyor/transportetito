<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\PreRecibo;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Cobranzas\PreReciboConfirmer;
use App\Services\Navigation\SafeInternalReturnUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PreReciboConfirmController extends Controller
{
    public function __invoke(Request $request, PreRecibo $preRecibo, PreReciboConfirmer $confirmer, SafeInternalReturnUrl $returnUrl, CuentaCorrienteAccess $access): RedirectResponse
    {
        $sourceAccount = $preRecibo->cuenta()->firstOrFail();

        $data = $request->validate([
            'send_email' => ['nullable', 'boolean'],
            'items' => ['sometimes', 'array', 'min:1'],
            'empresa_id' => ['sometimes', 'integer', 'exists:empresas,id'],
            'aplicaciones' => ['sometimes', 'array'],
            'aplicaciones.*.comprobante_id' => ['required', 'integer', 'distinct', 'exists:comprobantes,id'],
            'aplicaciones.*.importe' => ['required', 'numeric', 'gt:0'],
        ]);

        if ($preRecibo->estado === 'confirmado') {
            return redirect()->to($returnUrl->resolve($request, route('cobranzas.pre-recibos.show', $preRecibo)));
        }

        if (isset($data['items'])) {
            $confirmer->actualizarMediosPago($preRecibo, $data['items']);
        }

        $empresaDestinoId = (int) ($data['empresa_id'] ?? $preRecibo->empresa_id);
        $cuentaDestino = TerceroCuenta::query()
            ->where('empresa_id', $empresaDestinoId)
            ->where('tercero_id', $sourceAccount->tercero_id)
            ->where('activo', true)
            ->first();
        abort_unless($cuentaDestino, 404);
        abort_unless($request->user()->hasRole('admin') || $access->puedeAcceder($request->user(), $cuentaDestino), 404);

        $erroresValidacion = $confirmer->erroresValidacion($preRecibo);
        if ($erroresValidacion !== []) {
            return back()->with('flash.error', implode(' ', $erroresValidacion));
        }

        $recibo = $confirmer->confirm(
            $preRecibo,
            (int) $request->user()->id,
            $empresaDestinoId,
            $data['aplicaciones'] ?? null,
        );

        $confirmer->sendEmailIfRequested($recibo, (bool) ($data['send_email'] ?? false));

        return redirect()
            ->to($returnUrl->resolve($request, route('cobranzas.pre-recibos.show', $preRecibo)))
            ->with('flash.success', 'Pre-recibo confirmado.');
    }
}
