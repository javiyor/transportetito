<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\TerceroCuenta;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ComprobanteShowController extends Controller
{
    public function __invoke(Request $request, Comprobante $comprobante, ArcaTipoComprobanteResolver $arcaTipos)
    {
        $currentEmpresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $allowedIds = [$currentEmpresaId];

        if ($currentEmpresaId > 0) {
            $shared = TerceroCuenta::whereIn('tercero_id', function ($q) use ($currentEmpresaId) {
                $q->select('tercero_id')
                    ->from('tercero_cuentas')
                    ->where('empresa_id', $currentEmpresaId);
            })
                ->where('empresa_id', '!=', $currentEmpresaId)
                ->distinct()
                ->pluck('empresa_id')
                ->toArray();

            $allowedIds = array_merge([$currentEmpresaId], $shared);
        }

        abort_unless(in_array((int) $comprobante->empresa_id, $allowedIds, true), 404);

        $comprobante->load([
            'empresa:id,razon_social,cuit,condicion_iva',
            'deposito:id,nombre',
            'entregaCuenta.tercero:id,cuit,razon_social,condicion_iva',
            'facturarCuenta.tercero:id,cuit,razon_social,condicion_iva',
            'pedidos.remitente:id,razon_social,cuit',
            'pedidos.destinatario:id,razon_social,cuit',
            'comprobanteOrigen:id,tipo,arca_tipo_cbte,arca_numero,arca_cae,total,moneda',
            'notasCredito:id,comprobante_origen_id,tipo,estado,moneda,total,arca_cae,arca_tipo_cbte,arca_numero,created_at',
        ]);

        $creditoEmitido = round((float) $comprobante->notasCredito
            ->filter(fn (Comprobante $nota) => str_starts_with((string) $nota->tipo, 'nota_credito'))
            ->where('estado', '!=', 'anulada')
            ->sum(fn (Comprobante $nota) => abs((float) $nota->total)), 2);
        $saldoAcreditable = round(max(0, abs((float) $comprobante->total) - $creditoEmitido), 2);
        $fechaMaximaNotaCredito = Comprobante::query()
            ->where('empresa_id', $comprobante->empresa_id)
            ->whereNotNull('arca_cae')
            ->where('arca_cae', '!=', '')
            ->max('fecha_emision');

        $arcaTipoOpciones = [];
        if ((string) $comprobante->tipo === 'factura_interna' && ! $comprobante->arca_cae && $comprobante->requiere_autorizacion_arca) {
            $arcaTipoOpciones = $arcaTipos->opcionesFactura(
                $comprobante->empresa?->condicion_iva,
                $comprobante->facturarCuenta?->tercero?->condicion_iva,
                (float) $comprobante->total,
                $comprobante->facturarCuenta?->tercero?->cuit,
            );
        }

        $arcaFallo = AuditLog::query()
            ->where('subject_type', Comprobante::class)
            ->where('subject_id', $comprobante->id)
            ->where('action', 'comprobante.arca_autorizacion_fallida')
            ->orderByDesc('id')
            ->first();
        $arcaResultado = strtoupper((string) $comprobante->arca_resultado);
        $arcaMotivo = $comprobante->arca_error
            ?: ($arcaFallo?->context['mensaje'] ?? null)
            ?: (in_array($arcaResultado, ['R', 'ERROR'], true) ? 'ARCA registró un rechazo sin devolver el detalle de la causa.' : null);

        $cuentas = TerceroCuenta::query()
            ->where('empresa_id', $currentEmpresaId)
            ->with('tercero:id,cuit,razon_social')
            ->orderBy(
                TerceroCuenta::query()
                    ->select('razon_social')
                    ->from('terceros')
                    ->whereColumn('terceros.id', 'tercero_cuentas.tercero_id')
            )
            ->get(['id', 'tercero_id']);

        $returnTo = $request->query('return_to');
        if (! is_string($returnTo)
            || ! str_starts_with($returnTo, '/')
            || str_starts_with($returnTo, '//')
            || parse_url($returnTo, PHP_URL_HOST)) {
            $returnTo = route('operacion.comprobantes.index');
        }

        return Inertia::render('Operacion/Comprobantes/Show', [
            'comprobante' => $comprobante,
            'returnTo' => $returnTo,
            'arcaMotivo' => $arcaMotivo,
            'arcaTipoOpciones' => $arcaTipoOpciones,
            'cuentas' => $cuentas,
            'creditSummary' => [
                'total_origen' => round(abs((float) $comprobante->total), 2),
                'credito_emitido' => $creditoEmitido,
                'saldo_acreditable' => $saldoAcreditable,
            ],
            'fechaMaximaNotaCredito' => $fechaMaximaNotaCredito,
            'motivoOptions' => [
                ['value' => 'devolucion_total', 'label' => 'Devolucion total'],
                ['value' => 'devolucion_parcial', 'label' => 'Devolucion parcial'],
                ['value' => 'error_facturacion', 'label' => 'Error de facturacion'],
                ['value' => 'bonificacion_comercial', 'label' => 'Bonificacion comercial'],
                ['value' => 'otros', 'label' => 'Otros'],
            ],
        ]);
    }
}
