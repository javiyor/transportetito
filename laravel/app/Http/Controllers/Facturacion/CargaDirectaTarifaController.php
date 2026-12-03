<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\TerceroCuenta;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use App\Services\Facturacion\TarifaResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CargaDirectaTarifaController extends Controller
{
    public function __invoke(
        Request $request,
        TarifaResolver $tarifaResolver,
        ArcaTipoComprobanteResolver $arcaTipos,
    ): JsonResponse {
        $empresaCuentasId = (int) ($request->user()->current_empresa_id ?: 0);
        abort_unless($empresaCuentasId > 0, 403);

        $data = $request->validate([
            'origen_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'destino_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'empresa_facturadora_id' => ['nullable', 'integer', 'exists:empresas,id'],
        ]);

        $empresaId = (int) ($data['empresa_facturadora_id'] ?? $empresaCuentasId);
        if (! $request->user()->hasRole('admin')) {
            $empresaPermitida = $empresaId === $empresaCuentasId
                || $request->user()->empresas()->where('empresas.id', $empresaId)->exists();
            abort_unless($empresaPermitida, 403);
        }

        $cuentaOrigen = TerceroCuenta::query()
            ->where('empresa_id', $empresaCuentasId)
            ->findOrFail($data['origen_cuenta_id']);
        $cuentaDestino = TerceroCuenta::query()
            ->where('empresa_id', $empresaCuentasId)
            ->with('tercero:id,cuit,condicion_iva')
            ->findOrFail($data['destino_cuenta_id']);
        $cuentaOrigen->loadMissing('tercero:id,cuit,condicion_iva');

        $facturarADestino = $request->boolean('facturar_a_destino', true);
        $cuentaFacturacion = $facturarADestino ? $cuentaDestino : $cuentaOrigen;
        $empresa = Empresa::query()->findOrFail($empresaId);
        $opcionesArca = $arcaTipos->opcionesFacturaYNotaDebito(
            $empresa->condicion_iva,
            $cuentaFacturacion->tercero?->condicion_iva,
            (float) $request->query('total', 0),
            $cuentaFacturacion->tercero?->cuit,
        );
        $comprobantesOrigenArca = Comprobante::query()
            ->where('empresa_id', $empresaId)
            ->where('facturar_cuenta_id', $cuentaFacturacion->id)
            ->where('estado', 'emitida')
            ->whereNotNull('arca_cae')
            ->where('arca_cae', '!=', '')
            ->where('moneda', 'ARS')
            ->whereIn('tipo', [
                'factura_interna', 'factura_a', 'factura_b', 'factura_c',
                'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
                'nota_credito_interna', 'nota_credito_a', 'nota_credito_b', 'nota_credito_c',
            ])
            ->whereIn('arca_tipo_cbte', ['FA', 'FB', 'FC', 'FCA', 'FCB', 'FCC', 'NCA', 'NCB', 'NCC'])
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'tipo', 'total', 'moneda', 'fecha_emision', 'arca_tipo_cbte', 'arca_punto_venta', 'arca_numero']);

        $tarifa = $tarifaResolver->resolve(
            $empresaId,
            (int) $cuentaOrigen->tercero_id,
            (int) $cuentaDestino->tercero_id,
        );

        return response()->json([
            'usar_seguro' => (bool) ($tarifa['usar_seguro'] ?? true),
            'seguro_pct' => (float) ($tarifa['seguro_pct'] ?? 0),
            'seguro_minimo' => $tarifa['seguro_minimo'] ?? null,
            'seguro_tope' => $tarifa['seguro_tope'] ?? null,
            'arca_tipo_opciones' => $opcionesArca,
            'comprobantes_origen_arca' => $comprobantesOrigenArca,
        ]);
    }
}
