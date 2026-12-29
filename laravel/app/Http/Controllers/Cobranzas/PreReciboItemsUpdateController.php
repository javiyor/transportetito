<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\PreRecibo;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Cobranzas\PreReciboConfirmer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PreReciboItemsUpdateController extends Controller
{
    public function __invoke(
        Request $request,
        PreRecibo $preRecibo,
        CuentaCorrienteAccess $access,
        PreReciboConfirmer $confirmer,
    ): RedirectResponse {
        $cuenta = $preRecibo->cuenta()->firstOrFail();
        $user = $request->user();
        $relatedAccountIsAccessible = TerceroCuenta::query()
            ->where('tercero_id', $cuenta->tercero_id)
            ->where(function ($query) use ($user) {
                $query->where('empresa_id', (int) $user->current_empresa_id);
                if ($user->hasRole('cobrador')) {
                    $query->orWhere('cobrador_user_id', $user->id)
                        ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id));
                }
            })
            ->exists();
        abort_unless($user->hasRole('admin') || $access->puedeAcceder($user, $cuenta) || $relatedAccountIsAccessible, 404);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.medio' => ['required', 'in:efectivo,transferencia,cheque_tercero,cheque_propio'],
            'items.*.cheque_tipo' => ['nullable', 'in:fisico,echeq'],
            'items.*.cheque_numero' => ['nullable', 'string', 'max:64'],
            'items.*.cheque_banco' => ['nullable', 'string', 'max:255'],
            'items.*.cheque_titular' => ['nullable', 'string', 'max:255'],
            'items.*.cheque_fecha_vencimiento' => ['nullable', 'date'],
            'items.*.referencia' => ['nullable', 'string', 'max:255'],
        ]);

        $confirmer->actualizarMediosPago($preRecibo, $data['items']);

        return back()->with('flash.success', 'Medios de pago del pre-recibo actualizados.');
    }
}
