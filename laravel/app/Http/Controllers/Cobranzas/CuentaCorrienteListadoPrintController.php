<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\TerceroCuenta;
use Illuminate\Http\Request;

class CuentaCorrienteListadoPrintController extends Controller
{
    public function __invoke(Request $request)
    {
        $empresaId = (int) $request->user()->current_empresa_id;
        $user = $request->user();
        $verTodasEmpresas = $user->hasRole('cobrador') && ! $user->hasRole('admin') && $request->boolean('ver_todas_empresas');
        $empresaIds = $verTodasEmpresas
            ? TerceroCuenta::query()->where(fn ($query) => $query
                ->where('cobrador_user_id', $user->id)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id)))
                ->distinct()->pluck('empresa_id')
            : collect([$empresaId]);
        $cutoff = now()->subDays(30)->toDateString();
        $zonaId = (int) ($request->query('zona_id') ?: 0);
        $localidad = (string) ($request->query('localidad') ?: '');
        $barrio = (string) ($request->query('barrio') ?: '');
        $cobradorUserId = (int) ($request->query('cobrador_user_id') ?: 0);
        $search = trim((string) ($request->query('search') ?: ''));

        $cuentas = TerceroCuenta::query()
            ->with(['empresa:id,razon_social', 'tercero:id,cuit,razon_social,numero_cliente_global', 'zona:id,nombre', 'cobradorUser:id,name', 'cobradores:id,name'])
            ->when($verTodasEmpresas, fn ($q) => $q->whereIn('empresa_id', $empresaIds), fn ($q) => $q->where('empresa_id', $empresaId))
            ->whereHas('movimientosCtaCte')
            ->whereExists(function ($q) {
                $q->selectRaw('1')
                    ->from('tercero_empresa as te')
                    ->whereColumn('te.tercero_cuenta_id', 'tercero_cuentas.id')
                    ->whereColumn('te.empresa_id', 'tercero_cuentas.empresa_id')
                    ->where('te.es_cliente', true);
            });

        if ($search !== '') {
            $soloDocumento = preg_match('/^[0-9.()\s-]+$/', $search) === 1;
            $documento = preg_replace('/\D+/', '', $search) ?? '';
            $cuentas->where(function ($q) use ($search, $soloDocumento, $documento) {
                $q->where('nombre_cuenta', 'ilike', '%'.$search.'%')
                    ->orWhereHas('tercero', fn ($tercero) => $tercero->where('razon_social', 'ilike', '%'.$search.'%'));
                if ($soloDocumento && $documento !== '') {
                    $q->orWhereHas('tercero', fn ($tercero) => $tercero->where('cuit', 'like', '%'.$documento.'%'));
                }
            });
        }

        if ($zonaId > 0) {
            $cuentas->where('zona_id', $zonaId);
        }

        if ($localidad !== '') {
            $cuentas->where('localidad', 'like', "%{$localidad}%");
        }

        if ($barrio !== '') {
            $cuentas->where('barrio', 'like', "%{$barrio}%");
        }

        if ($cobradorUserId > 0) {
            $cuentas->where(fn ($query) => $query
                ->where('cobrador_user_id', $cobradorUserId)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($cobradorUserId)));
        }

        if ($user->hasRole('cobrador') && !$user->hasRole('admin')) {
            $cuentas->where(fn ($query) => $query
                ->where('cobrador_user_id', $user->id)
                ->orWhereHas('cobradores', fn ($cobradores) => $cobradores->whereKey($user->id)));
        }

        $cuentas = $cuentas->orderByNombreCliente()->orderBy('tercero_cuentas.numero_cliente')->get();

        $cuentaIds = $cuentas->pluck('id');

        $movimientos = CtaCteMovimiento::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereIn('tercero_cuenta_id', $cuentaIds)
            ->orderBy('fecha')
            ->get()
            ->groupBy('tercero_cuenta_id');

        $comprobantes = Comprobante::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereIn('facturar_cuenta_id', $cuentaIds)
            ->where('estado', 'emitido')
            ->orderBy('fecha_emision')
            ->get(['id', 'facturar_cuenta_id', 'tipo', 'moneda', 'total', 'fecha_emision', 'arca_cae'])
            ->groupBy('facturar_cuenta_id');

        $empresa = $verTodasEmpresas ? null : $user->currentEmpresa;

        $rows = $cuentas->map(function (TerceroCuenta $cuenta) use ($movimientos, $cutoff, $comprobantes, $verTodasEmpresas) {
            $items = $movimientos->get($cuenta->id, collect());
            $saldo = round((float) $items->sum('importe_signed'), 2);
            $vencido30 = round(max(0, (float) $items->where('fecha', '<=', $cutoff)->sum('importe_signed')), 2);

            $docsPendientes = collect($comprobantes->get($cuenta->id, collect()))->map(fn (Comprobante $c) => [
                'tipo' => $c->tipo,
                'total' => (float) $c->total,
                'moneda' => $c->moneda,
                'fecha' => $c->fecha_emision?->format('Y-m-d'),
            ]);

            return (object) [
                'empresa' => $verTodasEmpresas ? $cuenta->empresa?->razon_social : null,
                'numero_cliente' => $cuenta->numero_cliente,
                'razon_social' => $cuenta->tercero?->razon_social,
                'cuit' => $cuenta->tercero?->cuit,
                'zona' => $cuenta->zona?->nombre,
                'localidad' => $cuenta->localidad,
                'barrio' => $cuenta->barrio,
                'cobrador' => $cuenta->cobradores->pluck('name')->implode(', ') ?: ($cuenta->cobradorUser?->name ?? ''),
                'saldo' => $saldo,
                'vencido_30' => $vencido30,
                'docs_pendientes' => $docsPendientes,
                'docs_total' => round($docsPendientes->sum('total'), 2),
            ];
        })->filter(fn ($row) => $row->saldo > 0)->values();

        return response()->view('cobranzas.ctacte.listado_print', [
            'rows' => $rows,
            'empresa' => $empresa,
            'cutoff' => $cutoff,
            'fecha_generacion' => now()->format('d/m/Y H:i'),
            'verTodasEmpresas' => $verTodasEmpresas,
        ]);
    }
}
