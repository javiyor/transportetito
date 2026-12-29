<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\PreRecibo;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use Illuminate\Http\Request;

class PreReciboPrintController extends Controller
{
    public function __invoke(Request $request, PreRecibo $preRecibo, CuentaCorrienteAccess $access)
    {
        $empresaId = (int) $request->user()->current_empresa_id;
        $sourceAccount = $preRecibo->cuenta()->firstOrFail();
        $targetAccountQuery = TerceroCuenta::query()
            ->where('tercero_id', $sourceAccount->tercero_id)
            ->where('empresa_id', $empresaId)
            ->where('activo', true);
        if ($request->user()->hasRole('cobrador')) {
            $targetAccountQuery->where(fn ($query) => $query
                ->where('cobrador_user_id', $request->user()->id)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($request->user()->id)));
        }
        $targetAccountExists = $targetAccountQuery->exists();
        abort_unless($request->user()->hasRole('admin') || $access->puedeAcceder($request->user(), $sourceAccount) || $targetAccountExists, 404);

        $preRecibo->load([
            'cuenta.tercero:id,razon_social,cuit,numero_cliente_global',
            'cuenta.zona:id,nombre',
            'hojaRuta.deposito:id,nombre',
            'items',
            'aplicaciones.comprobante:id,moneda,total',
        ]);

        return response()->view('cobranzas.pre_recibos.print', [
            'preRecibo' => $preRecibo,
            'empresa' => Empresa::query()->find($preRecibo->empresa_id),
        ]);
    }
}
