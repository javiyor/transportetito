<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\PreRecibo;
use App\Models\TerceroCuenta;
use App\Models\User;
use App\Models\Zona;
use App\Services\Cobranzas\PreReciboConfirmer;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PreReciboIndexController extends Controller
{
    public function __invoke(Request $request, PreReciboConfirmer $confirmer): Response
    {
        $empresaId = (int) $request->user()->current_empresa_id;

        $estado = (string) ($request->get('estado') ?: 'borrador');
        $zonaId = (int) ($request->get('zona_id') ?: 0);
        $localidad = trim((string) ($request->get('localidad') ?: ''));
        $barrio = trim((string) ($request->get('barrio') ?: ''));
        $cobradorUserId = (int) ($request->get('cobrador_user_id') ?: 0);
        abort_unless(in_array($estado, ['borrador', 'confirmado'], true), 400);

        $query = PreRecibo::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', $estado)
            ->with([
                'cuenta.tercero:id,razon_social,cuit,numero_cliente_global',
                'cuenta.zona:id,nombre',
                'hojaRuta.deposito:id,nombre',
            ])
            ->orderByDesc('fecha')
            ->orderByDesc('id');

        if ($zonaId > 0) {
            $query->whereHas('cuenta', fn ($q) => $q->where('zona_id', $zonaId));
        }

        if ($localidad !== '') {
            $query->whereHas('cuenta', fn ($q) => $q->where('localidad', $localidad));
        }

        if ($barrio !== '') {
            $query->whereHas('cuenta', function ($q) use ($barrio) {
                $q->where('barrio', 'ilike', '%'.$barrio.'%')
                    ->orWhere('direccion', 'ilike', '%'.$barrio.'%');
            });
        }

        if ($cobradorUserId > 0) {
            $query->whereHas('cuenta', fn ($q) => $q->where(fn ($cuenta) => $cuenta
                ->where('cobrador_user_id', $cobradorUserId)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($cobradorUserId))));
        }

        if ($request->user()->hasRole('cobrador') && ! $request->user()->hasRole('admin')) {
            $userId = (int) $request->user()->id;
            $query->whereHas('cuenta', fn ($q) => $q->where(fn ($cuenta) => $cuenta
                ->where('cobrador_user_id', $userId)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($userId))));
        }

        $summaryQuery = clone $query;
        $preRecibos = (clone $query)
            ->with(['items', 'aplicaciones'])
            ->paginate(30)
            ->withQueryString()
            ->through(function (PreRecibo $preRecibo) use ($confirmer) {
                $errores = $confirmer->erroresValidacion($preRecibo);
                $datos = $preRecibo->toArray();
                unset($datos['items'], $datos['aplicaciones']);
                $datos['confirmable'] = $errores === [];
                $datos['errores_confirmacion'] = $errores;

                return $datos;
            });

        $summaryItems = $summaryQuery->with('items')->get();
        $summaryByZona = $summaryItems
            ->groupBy(fn ($p) => $p->cuenta?->zona?->nombre ?: 'Sin zona')
            ->map(fn ($items, $label) => [
                'label' => $label,
                'cantidad' => $items->count(),
                'total' => round((float) $items->sum('total'), 2),
            ])
            ->values();
        $summaryByLocalidad = $summaryItems
            ->groupBy(fn ($p) => $p->cuenta?->localidad ?: 'Sin ciudad')
            ->map(fn ($items, $label) => [
                'label' => $label,
                'cantidad' => $items->count(),
                'total' => round((float) $items->sum('total'), 2),
            ])
            ->values();
        $summaryByMedio = $summaryItems
            ->flatMap(fn (PreRecibo $preRecibo) => $preRecibo->items)
            ->groupBy(fn ($item) => ($item->medio ?: 'sin especificar').'|'.($item->moneda ?: 'ARS'))
            ->map(function ($items) {
                $item = $items->first();

                return [
                    'medio' => $item->medio ?: 'sin especificar',
                    'moneda' => $item->moneda ?: 'ARS',
                    'cantidad' => $items->count(),
                    'total' => round((float) $items->sum('importe'), 2),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $cobradores = User::query()->role('cobrador')->orderBy('name')->get(['id', 'name']);

        $zonas = Zona::query()
            ->where('empresa_id', $empresaId)
            ->where('activo', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        $localidades = TerceroCuenta::query()
            ->where('empresa_id', $empresaId)
            ->whereNotNull('localidad')
            ->where('localidad', '!=', '')
            ->distinct()
            ->orderBy('localidad')
            ->pluck('localidad');

        return Inertia::render('Cobranzas/PreRecibos/Index', [
            'preRecibos' => $preRecibos,
            'zonas' => $zonas,
            'localidades' => $localidades,
            'summaryByZona' => $summaryByZona,
            'summaryByLocalidad' => $summaryByLocalidad,
            'summaryByMedio' => $summaryByMedio,
            'cobradores' => $cobradores,
            'filters' => [
                'estado' => $estado,
                'zona_id' => $zonaId ?: null,
                'localidad' => $localidad !== '' ? $localidad : null,
                'barrio' => $barrio !== '' ? $barrio : null,
                'cobrador_user_id' => $cobradorUserId ?: null,
            ],
        ]);
    }
}
