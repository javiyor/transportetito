<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\Empresa;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FacturacionPorClienteController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Finanzas/FacturacionPorCliente/Index', $this->buildData($request));
    }

    public function print(Request $request)
    {
        return Pdf::loadView('finanzas.facturacion-por-cliente.reporte', $this->buildData($request))
            ->setPaper('a4', 'landscape')
            ->stream('reporte-facturacion-por-cliente.pdf');
    }

    private function buildData(Request $request): array
    {
        $filtros = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
        ]);
        if (! empty($filtros['desde']) && ! empty($filtros['hasta']) && $filtros['desde'] > $filtros['hasta']) {
            throw ValidationException::withMessages(['hasta' => 'La fecha hasta debe ser igual o posterior a desde.']);
        }

        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $empresa = Empresa::query()->findOrFail($empresaId);
        $comprobantes = Comprobante::query()
            ->with([
                'facturarCuenta:id,tercero_id,nombre_cuenta',
                'facturarCuenta.tercero:id,razon_social,cuit',
                'entregaCuenta:id,tercero_id,nombre_cuenta',
                'entregaCuenta.tercero:id,razon_social,cuit',
            ])
            ->where('empresa_id', $empresaId)
            ->where('estado', 'emitida')
            ->where(function ($query) {
                $query->where('tipo', 'like', 'factura%')->orWhere('tipo', 'guia_envio');
            })
            ->when(! empty($filtros['desde']), fn ($query) => $query->whereDate('fecha_emision', '>=', $filtros['desde']))
            ->when(! empty($filtros['hasta']), fn ($query) => $query->whereDate('fecha_emision', '<=', $filtros['hasta']))
            ->orderBy('fecha_emision')
            ->orderBy('id')
            ->get();

        $resumen = [];
        $documentos = [];
        foreach ($comprobantes as $comprobante) {
            $esGuia = $comprobante->tipo === 'guia_envio';
            $cuenta = $comprobante->facturarCuenta ?? $comprobante->entregaCuenta;
            $tercero = $cuenta?->tercero;
            $razonSocial = trim((string) ($tercero?->razon_social ?: $cuenta?->nombre_cuenta ?: 'Sin razón social'));
            $cuit = (string) ($tercero?->cuit ?? '');
            $moneda = (string) ($comprobante->moneda ?: 'ARS');
            $key = mb_strtolower($razonSocial).'|'.$cuit.'|'.$moneda;

            $resumen[$key] ??= [
                'razon_social' => $razonSocial,
                'cuit' => $cuit,
                'moneda' => $moneda,
                'facturas_cantidad' => 0,
                'facturas_total' => 0.0,
                'guias_cantidad' => 0,
                'guias_total' => 0.0,
            ];
            if ($esGuia) {
                $resumen[$key]['guias_cantidad']++;
                $resumen[$key]['guias_total'] += (float) $comprobante->total;
            } else {
                $resumen[$key]['facturas_cantidad']++;
                $resumen[$key]['facturas_total'] += (float) $comprobante->total;
            }

            $documentos[] = [
                'fecha' => $comprobante->fecha_emision?->format('Y-m-d'),
                'razon_social' => $razonSocial,
                'cuit' => $cuit,
                'tipo' => $esGuia ? 'Guía' : 'Factura',
                'numero' => $comprobante->arca_punto_venta && $comprobante->arca_numero
                    ? str_pad((string) $comprobante->arca_punto_venta, 4, '0', STR_PAD_LEFT).'-'.str_pad((string) $comprobante->arca_numero, 8, '0', STR_PAD_LEFT)
                    : ($comprobante->numero_interno ? '#'.$comprobante->numero_interno : '#'.$comprobante->id),
                'moneda' => $moneda,
                'total' => (float) $comprobante->total,
            ];
        }

        $resumen = collect($resumen)->map(function (array $row) {
            $row['facturas_total'] = round($row['facturas_total'], 2);
            $row['guias_total'] = round($row['guias_total'], 2);
            $row['total'] = round($row['facturas_total'] + $row['guias_total'], 2);

            return $row;
        })->sortBy(fn (array $row) => mb_strtolower($row['razon_social']).'|'.$row['moneda'])->values();
        $totalesPorMoneda = $resumen->groupBy('moneda')->map(fn ($items, string $moneda) => [
            'moneda' => $moneda,
            'facturas_cantidad' => (int) $items->sum('facturas_cantidad'),
            'facturas_total' => round((float) $items->sum('facturas_total'), 2),
            'guias_cantidad' => (int) $items->sum('guias_cantidad'),
            'guias_total' => round((float) $items->sum('guias_total'), 2),
            'total' => round((float) $items->sum('total'), 2),
        ])->values();

        return [
            'empresa' => $empresa,
            'filtros' => [
                'desde' => $filtros['desde'] ?? '',
                'hasta' => $filtros['hasta'] ?? '',
            ],
            'resumenPorRazonSocial' => $resumen,
            'totalesPorMoneda' => $totalesPorMoneda,
            'documentos' => $documentos,
        ];
    }
}
