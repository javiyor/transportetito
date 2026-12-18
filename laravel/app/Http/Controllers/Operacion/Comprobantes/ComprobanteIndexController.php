<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\HojaRutaItem;
use App\Models\Pedido;
use App\Models\TerceroCuenta;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ComprobanteIndexController extends Controller
{
    private const TIPOS_POR_FILTRO = [
        'factura_interna' => [
            'factura_interna', 'factura_manual', 'factura_a', 'factura_b', 'factura_c', 'factura_e', 'factura_m',
            'factura_credito_a', 'factura_credito_b', 'factura_credito_c',
        ],
        'factura_manual' => ['factura_manual'],
        'factura_a' => ['factura_a'],
        'factura_b' => ['factura_b'],
        'factura_c' => ['factura_c'],
        'factura_e' => ['factura_e'],
        'factura_m' => ['factura_m'],
        'factura_credito' => ['factura_credito_a', 'factura_credito_b', 'factura_credito_c'],
        'factura_credito_a' => ['factura_credito_a'],
        'factura_credito_b' => ['factura_credito_b'],
        'factura_credito_c' => ['factura_credito_c'],
        'nota_credito_interna' => [
            'nota_credito_interna', 'nota_credito_manual', 'nota_credito_a', 'nota_credito_b', 'nota_credito_c',
            'nota_credito_e', 'nota_credito_m',
        ],
        'nota_credito_manual' => ['nota_credito_manual'],
        'nota_credito_a' => ['nota_credito_a'],
        'nota_credito_b' => ['nota_credito_b'],
        'nota_credito_c' => ['nota_credito_c'],
        'nota_credito_e' => ['nota_credito_e'],
        'nota_credito_m' => ['nota_credito_m'],
        'nota_debito_interna' => [
            'nota_debito_interna', 'nota_debito_manual', 'nota_debito_a', 'nota_debito_b', 'nota_debito_c',
            'nota_debito_e', 'nota_debito_m',
        ],
        'nota_debito_manual' => ['nota_debito_manual'],
        'nota_debito_a' => ['nota_debito_a'],
        'nota_debito_b' => ['nota_debito_b'],
        'nota_debito_c' => ['nota_debito_c'],
        'nota_debito_e' => ['nota_debito_e'],
        'nota_debito_m' => ['nota_debito_m'],
        'guia_envio' => ['guia_envio'],
    ];

    public function __invoke(Request $request, ArcaTipoComprobanteResolver $arcaTipos)
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $tipo = (string) ($request->query('tipo') ?: 'todos');
        $estado = (string) ($request->query('estado') ?: 'todos');
        $compartidos = $request->query('compartidos', '1');

        $empresaIds = [$empresaId];

        if ($empresaId > 0 && $compartidos !== '0') {
            $shared = TerceroCuenta::whereIn('tercero_id', function ($q) use ($empresaId) {
                $q->select('tercero_id')
                    ->from('tercero_cuentas')
                    ->where('empresa_id', $empresaId);
            })
                ->where('empresa_id', '!=', $empresaId)
                ->distinct()
                ->pluck('empresa_id')
                ->toArray();

            $empresaIds = array_merge([$empresaId], $shared);
        }

        $fEmpresaId = (int) ($request->query('empresa_id') ?: 0);
        if ($fEmpresaId > 0 && ! in_array($fEmpresaId, $empresaIds, true)) {
            $fEmpresaId = 0;
        }
        $fCliente = trim((string) ($request->query('cliente') ?: ''));

        $query = Comprobante::query()
            ->with([
                'empresa:id,razon_social,condicion_iva,factura_sin_iva',
                'entregaCuenta.tercero:id,cuit,razon_social,condicion_iva',
                'facturarCuenta.tercero:id,cuit,razon_social,condicion_iva',
                'pedidos' => fn ($query) => $query
                    ->select('pedidos.id', 'remitente_tercero_id', 'destinatario_tercero_id', 'remitente_cuenta_id', 'destinatario_cuenta_id')
                    ->orderBy('pedidos.id'),
                'pedidos.remitente:id,razon_social,cuit',
                'pedidos.destinatario:id,razon_social,cuit',
                'pedidos.remitenteCuenta:id,tercero_id',
                'pedidos.destinatarioCuenta:id,tercero_id',
                'notasCredito:id,comprobante_origen_id,tipo,estado,total',
                'comprobanteOrigen:id,arca_punto_venta,arca_numero,numero_interno,arca_tipo_cbte,total,subtotal,iva_total,tributos_total',
            ])
            ->whereIn('empresa_id', $fEmpresaId > 0 ? [$fEmpresaId] : $empresaIds)
            ->where(function ($query) {
                $query->where('estado', '!=', 'anulada')
                    ->orWhere(function ($query) {
                        $query->whereNotNull('arca_cae')
                            ->where('arca_cae', '!=', '');
                    });
            })
            ->orderByDesc('fecha_emision')
            ->orderBy('empresa_id')
            ->orderByDesc('arca_numero')
            ->orderByDesc('id');

        if (isset(self::TIPOS_POR_FILTRO[$tipo])) {
            $query->whereIn('tipo', self::TIPOS_POR_FILTRO[$tipo]);
        }

        if (in_array($estado, ['emitida', 'anulada'], true)) {
            $query->where('estado', $estado);
        }

        if ($fCliente !== '') {
            $query->where(function ($q) use ($fCliente) {
                $q->whereHas('facturarCuenta.tercero', fn ($t) => $t
                    ->where('razon_social', 'ilike', "%{$fCliente}%")
                    ->orWhere('cuit', 'like', "%{$fCliente}%"))
                    ->orWhereHas('entregaCuenta.tercero', fn ($t) => $t
                        ->where('razon_social', 'ilike', "%{$fCliente}%")
                        ->orWhere('cuit', 'like', "%{$fCliente}%"));
            });
        }

        $comprobantes = $query->paginate(30)->withQueryString();
        $asientosPorComprobante = AsientoContable::query()
            ->whereIn('empresa_id', $comprobantes->getCollection()->pluck('empresa_id')->unique())
            ->where('referencia_tipo', 'comprobante')
            ->whereIn('referencia_id', $comprobantes->getCollection()->pluck('id'))
            ->pluck('id', 'referencia_id');

        $fechasEntrega = HojaRutaItem::query()
            ->whereIn('comprobante_id', $comprobantes->getCollection()->pluck('id'))
            ->whereIn('estado_entrega', ['entregado', 'entregado_con_diferencia'])
            ->whereNotNull('fecha_entrega')
            ->selectRaw('comprobante_id, MAX(fecha_entrega) as fecha_entrega')
            ->groupBy('comprobante_id')
            ->pluck('fecha_entrega', 'comprobante_id');

        $motivosAutorizacion = AuditLog::query()
            ->where('subject_type', Comprobante::class)
            ->whereIn('subject_id', $comprobantes->getCollection()->pluck('id'))
            ->where('action', 'comprobante.arca_autorizacion_fallida')
            ->orderByDesc('id')
            ->get(['subject_id', 'context'])
            ->unique('subject_id')
            ->mapWithKeys(fn (AuditLog $log) => [$log->subject_id => $log->context['mensaje'] ?? null]);

        $comprobantes->through(function (Comprobante $comprobante) use ($arcaTipos, $motivosAutorizacion, $empresaId, $fechasEntrega, $asientosPorComprobante) {
            $creditoEmitido = round((float) $comprobante->notasCredito
                ->filter(fn (Comprobante $nota) => str_starts_with((string) $nota->tipo, 'nota_credito'))
                ->where('estado', '!=', 'anulada')
                ->sum(fn (Comprobante $nota) => abs((float) $nota->total)), 2);
            $cuentaFacturadaId = (int) ($comprobante->facturar_cuenta_id ?? 0);
            $terceroFacturadoId = (int) ($comprobante->facturarCuenta?->tercero_id ?? 0);
            $mapearParte = function (?Pedido $pedido, string $tipo) use ($cuentaFacturadaId, $terceroFacturadoId) {
                $cuenta = $tipo === 'remitente' ? $pedido?->remitenteCuenta : $pedido?->destinatarioCuenta;
                $tercero = $tipo === 'remitente' ? $pedido?->remitente : $pedido?->destinatario;
                if (! $tercero && ! $cuenta?->tercero_id) {
                    return null;
                }

                $terceroId = (int) ($tercero?->id ?? $cuenta?->tercero_id ?? 0);

                return [
                    'key' => 'tercero-'.$terceroId,
                    'razon_social' => $tercero?->razon_social ?: '-',
                    'cuit' => $tercero?->cuit ?: '-',
                    'facturado' => ($cuenta && (int) $cuenta->id === $cuentaFacturadaId)
                        || ($terceroId > 0 && $terceroId === $terceroFacturadoId),
                ];
            };
            $agruparPartes = fn ($partes) => $partes
                ->filter()
                ->groupBy('key')
                ->map(function ($grupo) {
                    $parte = $grupo->first();
                    $parte['facturado'] = $grupo->contains(fn ($item) => (bool) $item['facturado']);

                    return $parte;
                })
                ->values();
            $remitentes = $agruparPartes($comprobante->pedidos->map(fn (Pedido $pedido) => $mapearParte($pedido, 'remitente')));
            $destinatarios = $agruparPartes($comprobante->pedidos->map(fn (Pedido $pedido) => $mapearParte($pedido, 'destinatario')));

            if ($comprobante->pedidos->isEmpty()) {
                $terceroFacturado = $comprobante->facturarCuenta?->tercero;
                $terceroEntrega = $comprobante->entregaCuenta?->tercero;
                $remitentes = collect($terceroFacturado ? [[
                    'key' => 'tercero-'.$terceroFacturado->id,
                    'razon_social' => $terceroFacturado->razon_social ?: '-',
                    'cuit' => $terceroFacturado->cuit ?: '-',
                    'facturado' => true,
                ]] : []);
                $destinatarios = collect($terceroEntrega ? [[
                    'key' => 'tercero-'.$terceroEntrega->id,
                    'razon_social' => $terceroEntrega->razon_social ?: '-',
                    'cuit' => $terceroEntrega->cuit ?: '-',
                    'facturado' => (int) $comprobante->entrega_cuenta_id === $cuentaFacturadaId
                        || (int) ($terceroEntrega->id ?? 0) === $terceroFacturadoId,
                ]] : []);
            }

            $subtotalMostrar = (float) ($comprobante->subtotal ?? 0);
            $ivaMostrar = (float) ($comprobante->iva_total ?? 0);
            if (str_starts_with((string) $comprobante->tipo, 'nota_credito')
                && abs($subtotalMostrar) < 0.005
                && abs($ivaMostrar) < 0.005) {
                $calculoOrigen = (array) data_get($comprobante->detalle_facturacion, 'calculo', []);
                $totalOrigen = abs((float) ($calculoOrigen['total'] ?? $comprobante->comprobanteOrigen?->total ?? 0));
                if ($totalOrigen > 0) {
                    $proporcion = min(1, abs((float) $comprobante->total) / $totalOrigen);
                    $subtotalMostrar = round(abs((float) ($calculoOrigen['subtotal_gravado'] ?? $comprobante->comprobanteOrigen?->subtotal ?? 0)) * $proporcion, 2);
                    $ivaMostrar = round(abs((float) ($calculoOrigen['iva'] ?? $comprobante->comprobanteOrigen?->iva_total ?? 0)) * $proporcion, 2);
                }
            }

            $comprobanteData = $comprobante->toArray();
            unset($comprobanteData['pedidos']);
            $tipoArcaManual = (string) ($comprobante->arca_tipo_cbte ?: data_get($comprobante->detalle_facturacion, 'arca_tipo_solicitado', ''));
            $esFacturaManualPendienteArca = (string) $comprobante->tipo === 'factura_manual'
                && (bool) data_get($comprobante->detalle_facturacion, 'manual')
                && ! $comprobante->arca_cae
                && in_array($tipoArcaManual, ['1', '6', '11', '201', '206', '211', 'FA', 'FB', 'FC', 'FCA', 'FCB', 'FCC'], true);
            $sinAutorizacionArca = ! $comprobante->arca_cae && strtoupper((string) $comprobante->arca_resultado) !== 'A';
            $cargaDirectaPendienteArca = (string) $comprobante->tipo === 'factura_interna'
                && $comprobante->estado === 'emitida'
                && (bool) data_get($comprobante->detalle_facturacion, 'carga_directa')
                && (bool) $comprobante->requiere_autorizacion_arca
                && $sinAutorizacionArca;
            $arcaTipoOpciones = in_array((string) $comprobante->tipo, ['factura_interna', 'factura_manual'], true)
                && ! $comprobante->arca_cae
                && ($comprobante->requiere_autorizacion_arca || $esFacturaManualPendienteArca)
                ? $arcaTipos->opcionesFactura(
                    $comprobante->empresa?->condicion_iva,
                    $comprobante->facturarCuenta?->tercero?->condicion_iva,
                    (float) $comprobante->total,
                    $comprobante->facturarCuenta?->tercero?->cuit,
                )
                : [];

            return array_merge($comprobanteData, [
                'fecha_entrega' => $fechasEntrega[$comprobante->id] ?? null,
                'comprobante_origen_numero' => $comprobante->comprobanteOrigen?->arca_punto_venta && $comprobante->comprobanteOrigen?->arca_numero
                    ? ((int) $comprobante->comprobanteOrigen->arca_punto_venta).'-'.str_pad((string) $comprobante->comprobanteOrigen->arca_numero, 8, '0', STR_PAD_LEFT)
                    : ($comprobante->comprobanteOrigen?->numero_interno ? '#'.$comprobante->comprobanteOrigen->numero_interno : null),
                'email_facturacion' => $comprobante->facturarCuenta?->emails_facturas ?: $comprobante->facturarCuenta?->email,
                'puede_enviar_email' => (int) $comprobante->empresa_id === $empresaId
                    && $comprobante->estado === 'emitida'
                    && (! $comprobante->requiere_autorizacion_arca || (bool) $comprobante->arca_cae),
                'subtotal' => $subtotalMostrar,
                'iva_total' => $ivaMostrar,
                'remitentes' => $remitentes,
                'destinatarios' => $destinatarios,
                'arca_tipo_opciones' => $arcaTipoOpciones,
                'arca_tipo_reintento' => in_array((string) $comprobante->tipo, ['nota_credito_interna', 'nota_debito_interna'], true)
                    && ! $comprobante->arca_cae
                    && $comprobante->requiere_autorizacion_arca
                    ? $comprobante->comprobanteOrigen?->arca_tipo_cbte
                    : null,
                'arca_motivo' => $comprobante->arca_error ?: ($motivosAutorizacion[$comprobante->id] ?? null),
                'arca_reintento_permitido' => (int) $comprobante->empresa_id === $empresaId,
                'manual_editable' => (int) $comprobante->empresa_id === $empresaId
                    && $sinAutorizacionArca
                    && ($cargaDirectaPendienteArca
                        || ((bool) data_get($comprobante->detalle_facturacion, 'manual')
                            && (str_starts_with((string) $comprobante->tipo, 'factura')
                                || in_array((string) $comprobante->tipo, [
                                    'nota_credito_manual', 'nota_credito_a', 'nota_credito_b', 'nota_credito_c', 'nota_credito_e', 'nota_credito_m',
                                    'nota_debito_manual', 'nota_debito_a', 'nota_debito_b', 'nota_debito_c', 'nota_debito_e', 'nota_debito_m',
                                ], true)))),
                'carga_directa_pendiente_arca' => $cargaDirectaPendienteArca,
                'carga_directa_pedido_ids' => $cargaDirectaPendienteArca
                    ? $comprobante->pedidos->pluck('id')->values()
                    : [],
                'puede_eliminar_sin_cae' => (int) $comprobante->empresa_id === $empresaId
                    && $sinAutorizacionArca
                    && ! str_starts_with((string) $comprobante->tipo, 'nota_credito')
                    && ! str_starts_with((string) $comprobante->tipo, 'nota_debito')
                    && ((bool) data_get($comprobante->detalle_facturacion, 'manual') || $cargaDirectaPendienteArca),
                'asiento_contable_id' => $asientosPorComprobante[$comprobante->id] ?? null,
                'credit_summary' => [
                    'credito_emitido' => $creditoEmitido,
                    'saldo_acreditable' => (string) $comprobante->tipo === 'factura_interna'
                        ? round(max(0, abs((float) $comprobante->total) - $creditoEmitido), 2)
                        : null,
                ],
            ]);
        });

        return Inertia::render('Operacion/Comprobantes/Index', [
            'filters' => [
                'tipo' => $tipo,
                'estado' => $estado,
                'compartidos' => $compartidos,
                'empresa_id' => $fEmpresaId > 0 ? $fEmpresaId : null,
                'cliente' => $fCliente !== '' ? $fCliente : null,
            ],
            'empresas' => Empresa::query()->whereIn('id', $empresaIds)->orderBy('razon_social')->get(['id', 'razon_social']),
            'cuentas' => TerceroCuenta::query()
                ->where('empresa_id', $empresaId)
                ->with('tercero:id,razon_social,cuit')
                ->orderBy('nombre_cuenta')
                ->get(['id', 'tercero_id', 'nombre_cuenta']),
            'arcaTiposFacturaManual' => [
                ['codigo' => '1', 'descripcion' => 'Factura A'],
                ['codigo' => '6', 'descripcion' => 'Factura B'],
                ['codigo' => '11', 'descripcion' => 'Factura C'],
                ['codigo' => '19', 'descripcion' => 'Factura E'],
                ['codigo' => '34', 'descripcion' => 'Factura M'],
                ['codigo' => '51', 'descripcion' => 'Factura M'],
                ['codigo' => '201', 'descripcion' => 'Factura de crédito A'],
                ['codigo' => '206', 'descripcion' => 'Factura de crédito B'],
                ['codigo' => '211', 'descripcion' => 'Factura de crédito C'],
                ['codigo' => '2', 'descripcion' => 'Nota de débito A'],
                ['codigo' => '7', 'descripcion' => 'Nota de débito B'],
                ['codigo' => '12', 'descripcion' => 'Nota de débito C'],
                ['codigo' => '20', 'descripcion' => 'Nota de débito E'],
                ['codigo' => '35', 'descripcion' => 'Nota de débito M'],
                ['codigo' => '52', 'descripcion' => 'Nota de débito M'],
                ['codigo' => '202', 'descripcion' => 'Nota de débito FCE A'],
                ['codigo' => '207', 'descripcion' => 'Nota de débito FCE B'],
                ['codigo' => '212', 'descripcion' => 'Nota de débito FCE C'],
                ['codigo' => '3', 'descripcion' => 'Nota de crédito A'],
                ['codigo' => '8', 'descripcion' => 'Nota de crédito B'],
                ['codigo' => '13', 'descripcion' => 'Nota de crédito C'],
                ['codigo' => '21', 'descripcion' => 'Nota de crédito E'],
                ['codigo' => '36', 'descripcion' => 'Nota de crédito M'],
                ['codigo' => '53', 'descripcion' => 'Nota de crédito M'],
                ['codigo' => '203', 'descripcion' => 'Nota de crédito FCE A'],
                ['codigo' => '208', 'descripcion' => 'Nota de crédito FCE B'],
                ['codigo' => '213', 'descripcion' => 'Nota de crédito FCE C'],
            ],
            'comprobantes' => $comprobantes,
        ]);
    }
}
