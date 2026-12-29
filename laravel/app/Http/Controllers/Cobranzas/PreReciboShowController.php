<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\PreRecibo;
use App\Models\ReciboAplicacion;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Cobranzas\PreReciboDuplicateMatcher;
use App\Services\Cobranzas\SaldoNotasCreditoService;
use App\Services\Mail\CompanyEmailRecipients;
use App\Services\Mail\MailDeliveryPreferences;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PreReciboShowController extends Controller
{
    public function __invoke(
        Request $request,
        PreRecibo $preRecibo,
        MailDeliveryPreferences $mailPreferences,
        CompanyEmailRecipients $emailRecipients,
        CuentaCorrienteAccess $access,
        SaldoNotasCreditoService $saldoNotasCredito,
        PreReciboDuplicateMatcher $duplicateMatcher,
    ): Response {
        $user = $request->user();
        $sourceAccount = $preRecibo->cuenta()->firstOrFail();

        $targetAccountsQuery = TerceroCuenta::query()
            ->with('empresa:id,razon_social')
            ->where('tercero_id', $sourceAccount->tercero_id)
            ->where('activo', true);

        if (! $user->hasRole('admin')) {
            $targetAccountsQuery->where(function ($query) use ($user) {
                $query->where('empresa_id', (int) $user->current_empresa_id);
                if ($user->hasRole('cobrador')) {
                    $query->orWhere('cobrador_user_id', $user->id)
                        ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id));
                }
            });
        }

        $targetAccounts = $targetAccountsQuery->get();
        abort_unless($user->hasRole('admin') || $access->puedeAcceder($user, $sourceAccount) || $targetAccounts->isNotEmpty(), 404);
        $targetAccount = $targetAccounts->firstWhere('empresa_id', (int) $request->query('empresa_id'))
            ?? $targetAccounts->firstWhere('empresa_id', (int) $user->current_empresa_id)
            ?? $targetAccounts->firstWhere('empresa_id', (int) $preRecibo->empresa_id);
        abort_unless($targetAccount, 404);

        $comprobantes = Comprobante::query()
            ->where('empresa_id', $targetAccount->empresa_id)
            ->where('facturar_cuenta_id', $targetAccount->id)
            ->where('estado', 'emitida')
            ->where('moneda', $preRecibo->moneda)
            ->orderBy('fecha_emision')
            ->orderBy('numero_interno')
            ->get(['id', 'tipo', 'moneda', 'total', 'fecha_emision', 'comprobante_origen_id']);

        $recibosAplicados = ReciboAplicacion::query()
            ->join('recibos', 'recibos.id', '=', 'recibo_aplicaciones.recibo_id')
            ->where('recibos.empresa_id', $targetAccount->empresa_id)
            ->where('recibos.tercero_cuenta_id', $targetAccount->id)
            ->where('recibos.estado', '!=', 'anulada')
            ->whereIn('recibo_aplicaciones.comprobante_id', $comprobantes->pluck('id'))
            ->selectRaw('recibo_aplicaciones.comprobante_id, SUM(recibo_aplicaciones.importe) as total_aplicado')
            ->groupBy('recibo_aplicaciones.comprobante_id')
            ->pluck('total_aplicado', 'comprobante_id');

        $saldos = $saldoNotasCredito->calcular($comprobantes, $recibosAplicados->all());
        $pendientes = $comprobantes
            ->filter(fn (Comprobante $comprobante) => ! ($saldos[$comprobante->id]['is_credit'] ?? false)
                && (float) ($saldos[$comprobante->id]['pendiente'] ?? 0) > 0.01)
            ->map(fn (Comprobante $comprobante) => [
                'id' => $comprobante->id,
                'tipo' => $comprobante->tipo,
                'moneda' => $comprobante->moneda,
                'fecha' => $comprobante->fecha_emision?->format('Y-m-d'),
                'pendiente' => (float) $saldos[$comprobante->id]['pendiente'],
            ])
            ->values();

        $preRecibo->load([
            'cuenta.tercero:id,razon_social,cuit,numero_cliente_global',
            'empresa:id,razon_social',
            'recibo:id,pre_recibo_id,empresa_id,numero_interno,fecha,total,moneda',
            'hojaRuta.deposito:id,nombre',
            'items',
            'aplicaciones.comprobante:id,moneda,total',
        ]);

        $pendientesPorId = $pendientes->keyBy('id');
        $aplicacionesIniciales = (int) $targetAccount->id === (int) $sourceAccount->id
            ? $preRecibo->aplicaciones
                ->whereNotNull('comprobante_id')
                ->map(function ($aplicacion) use ($pendientesPorId) {
                    $comprobantePendiente = $pendientesPorId->get((int) $aplicacion->comprobante_id);
                    if (! $comprobantePendiente) {
                        return null;
                    }

                    return [
                        'comprobante_id' => (int) $aplicacion->comprobante_id,
                        'importe' => min((float) $aplicacion->importe, (float) $comprobantePendiente['pendiente']),
                    ];
                })
                ->filter()
                ->values()
            : collect();

        $empresa = Empresa::query()->findOrFail($targetAccount->empresa_id);
        $recibosCoincidentes = $preRecibo->estado === 'borrador'
            ? $duplicateMatcher->coincidentes($preRecibo, $targetAccount)
                ->map(fn ($recibo) => [
                    'id' => $recibo->id,
                    'numero_interno' => $recibo->numero_interno,
                    'fecha' => $recibo->fecha?->format('Y-m-d'),
                    'total' => (float) $recibo->total,
                    'moneda' => $recibo->moneda,
                ])
                ->values()
            : collect();

        return Inertia::render('Cobranzas/PreRecibos/Show', [
            'preRecibo' => $preRecibo,
            'empresasDestino' => $targetAccounts->map(fn (TerceroCuenta $cuenta) => [
                'id' => $cuenta->empresa_id,
                'nombre' => $cuenta->empresa?->razon_social,
                'cuenta_id' => $cuenta->id,
            ])->values(),
            'empresaDestinoId' => (int) $targetAccount->empresa_id,
            'comprobantesPendientes' => $pendientes,
            'aplicacionesIniciales' => $aplicacionesIniciales,
            'recibosCoincidentes' => $recibosCoincidentes,
            'mailPreferences' => $mailPreferences->defaults(),
            'receiptEmailAvailable' => $emailRecipients->resolve(
                $empresa,
                'pre_recibos',
                $targetAccount->emailAddressesFor('pre_recibos'),
            ) !== [],
        ]);
    }
}
