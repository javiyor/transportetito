<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\Banco;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\HojaRutaItem;
use App\Models\PreRecibo;
use App\Models\Recibo;
use App\Models\ReciboAplicacion;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Cobranzas\PreReciboConfirmer;
use App\Services\Cobranzas\SaldoClienteGlobalService;
use App\Services\Cobranzas\SaldoNotasCreditoService;
use App\Services\Mail\CompanyEmailRecipients;
use App\Services\Mail\MailDeliveryPreferences;
use App\Services\Navigation\SafeInternalReturnUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CuentaCorrienteShowController extends Controller
{
    public function __invoke(Request $request, TerceroCuenta $cuenta, CuentaCorrienteAccess $access, SaldoNotasCreditoService $saldoNotasCredito, SaldoClienteGlobalService $saldoClienteGlobal, MailDeliveryPreferences $mailPreferences, CompanyEmailRecipients $emailRecipients, SafeInternalReturnUrl $returnUrl, PreReciboConfirmer $preReciboConfirmer): Response
    {
        abort_unless($access->puedeAcceder($request->user(), $cuenta), 404);
        $empresaId = (int) $cuenta->empresa_id;
        $saldosGlobales = $saldoClienteGlobal->calcularParaCuentas(collect([$cuenta]), $request->user())[$cuenta->tercero_id]
            ?? ['total_por_moneda' => [], 'saldos_por_empresa' => []];

        $cuenta->load(['empresa:id,razon_social,email,emails_recibos', 'tercero:id,cuit,razon_social,numero_cliente_global', 'zona:id,nombre']);

        $preRecibos = PreRecibo::query()
            ->where('empresa_id', $empresaId)
            ->where('tercero_cuenta_id', $cuenta->id)
            ->where('estado', 'borrador')
            ->with(['hojaRuta:id,fecha,deposito_id', 'hojaRuta.deposito:id,nombre', 'items', 'aplicaciones'])
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get()
            ->map(function (PreRecibo $preRecibo) use ($preReciboConfirmer) {
                $errores = $preReciboConfirmer->erroresValidacion($preRecibo);

                return [
                    'id' => $preRecibo->id,
                    'fecha' => $preRecibo->fecha,
                    'moneda' => $preRecibo->moneda,
                    'total' => $preRecibo->total,
                    'hoja_ruta_id' => $preRecibo->hoja_ruta_id,
                    'hoja_ruta_fecha' => $preRecibo->hojaRuta?->fecha,
                    'deposito' => $preRecibo->hojaRuta?->deposito?->nombre,
                    'items' => $preRecibo->items->map(fn ($item) => [
                        'id' => $item->id,
                        'medio' => $item->medio,
                        'moneda' => $item->moneda,
                        'importe' => $item->importe,
                        'detalle' => $item->detalle ?? [],
                    ])->values(),
                    'confirmable' => $errores === [],
                    'errores_confirmacion' => $errores,
                ];
            })
            ->values();

        $movimientosRaw = CtaCteMovimiento::query()
            ->where('empresa_id', $empresaId)
            ->where('tercero_cuenta_id', $cuenta->id)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get();

        $saldoTotal = round((float) $movimientosRaw->sum('importe_signed'), 2);
        $saldoParcial = $saldoTotal;
        $movimientos = $movimientosRaw->map(function (CtaCteMovimiento $m) use (&$saldoParcial) {
            $m->setAttribute('saldo_parcial', round($saldoParcial, 2));
            $saldoParcial = round($saldoParcial - (float) $m->importe_signed, 2);

            if ($m->referencia_tipo === 'comprobante' && $m->referencia_id) {
                $comp = Comprobante::query()->find($m->referencia_id, ['id', 'tipo', 'arca_punto_venta', 'arca_numero', 'numero_interno']);
                if ($comp) {
                    $numero = $comp->arca_punto_venta && $comp->arca_numero
                        ? ((int) $comp->arca_punto_venta).'-'.str_pad((string) $comp->arca_numero, 8, '0', STR_PAD_LEFT)
                        : ($comp->numero_interno ? '#'.$comp->numero_interno : '-');
                    $m->setAttribute('comprobante_numero', $numero);
                    $m->setAttribute('comprobante_tipo', $comp->tipo);
                } else {
                    $m->setAttribute('comprobante_numero', null);
                    $m->setAttribute('comprobante_tipo', null);
                }
            } else {
                $m->setAttribute('comprobante_numero', null);
                $m->setAttribute('comprobante_tipo', null);
            }
            if ($m->referencia_tipo === 'recibo' && $m->referencia_id) {
                $rec = Recibo::query()->find($m->referencia_id, ['id', 'numero_interno']);
                $m->setAttribute('recibo_numero', $rec?->numero_interno ? '#'.$rec->numero_interno : null);
            } else {
                $m->setAttribute('recibo_numero', null);
            }

            return $m;
        });

        $retencionesSum = round((float) Recibo::query()
            ->where('empresa_id', $empresaId)
            ->where('tercero_cuenta_id', $cuenta->id)
            ->where('estado', 'activo')
            ->get()
            ->sum(function (Recibo $r) {
                $ret = $r->retenciones;
                $sum = 0;
                foreach (['iibb', 'iva', 'ganancias'] as $k) {
                    $sum += (float) (($ret[$k] ?? [])['importe'] ?? 0);
                }

                return $sum;
            }), 2);

        $comprobantesRawDesc = Comprobante::query()
            ->where('empresa_id', $empresaId)
            ->where('facturar_cuenta_id', $cuenta->id)
            ->where('estado', '!=', 'anulada')
            ->with(['pedidos:id,remitente_tercero_id', 'pedidos.remitente:id,razon_social', 'comprobanteOrigen:id,arca_tipo_cbte'])
            ->orderByDesc('fecha_emision')
            ->orderByDesc('numero_interno')
            ->orderByDesc('id')
            ->get(['id', 'empresa_id', 'tipo', 'estado', 'moneda', 'total', 'subtotal', 'iva_total', 'tributos_total', 'fecha_emision', 'arca_cae', 'arca_tipo_cbte', 'arca_error', 'arca_resultado', 'requiere_autorizacion_arca', 'arca_punto_venta', 'arca_numero', 'numero_interno', 'comprobante_origen_id']);
        $asientosPorComprobante = AsientoContable::query()
            ->where('empresa_id', $empresaId)
            ->where('referencia_tipo', 'comprobante')
            ->whereIn('referencia_id', $comprobantesRawDesc->pluck('id'))
            ->pluck('id', 'referencia_id');

        $entregas = HojaRutaItem::query()
            ->whereIn('comprobante_id', $comprobantesRawDesc->pluck('id'))
            ->whereIn('estado_entrega', ['entregado', 'entregado_con_diferencia'])
            ->selectRaw('comprobante_id, MAX(fecha_entrega) as fecha_entrega')
            ->groupBy('comprobante_id')
            ->get()
            ->keyBy('comprobante_id');

        // Para documentos a cancelar (pendientes) ordenar por tipo + numero, con notas arriba
        $comprobantesRaw = $comprobantesRawDesc->sortBy(function ($c) {
            $p = (str_contains($c->tipo ?? '', 'nota_credito') || str_contains($c->tipo ?? '', 'nota_debito')) ? 0 : 1;

            return sprintf('%d-%s-%08d-%08d', $p, $c->tipo ?? '', (int) ($c->arca_numero ?? 0), (int) ($c->numero_interno ?? 0));
        })->values();

        // Calcular pendiente real por comprobante para marcar pagadas
        $aplicacionesSum = ReciboAplicacion::query()
            ->join('recibos', 'recibos.id', '=', 'recibo_aplicaciones.recibo_id')
            ->where('recibos.empresa_id', $empresaId)
            ->where('recibos.tercero_cuenta_id', $cuenta->id)
            ->where('recibos.estado', '!=', 'anulada')
            ->whereIn('recibo_aplicaciones.comprobante_id', $comprobantesRaw->pluck('id'))
            ->selectRaw('comprobante_id, SUM(recibo_aplicaciones.importe) as sum_importe')
            ->groupBy('comprobante_id')
            ->pluck('sum_importe', 'comprobante_id');

        $saldosComprobantes = $saldoNotasCredito->calcular($comprobantesRaw, $aplicacionesSum->all());

        $comprobantes = $comprobantesRaw->map(function ($c) use ($aplicacionesSum, $saldosComprobantes, $entregas, $asientosPorComprobante) {
            $aplicado = (float) ($aplicacionesSum[$c->id] ?? 0);
            $saldo = $saldosComprobantes[$c->id] ?? ['pendiente' => 0, 'is_credit' => (float) $c->total < 0];
            $pendiente = (float) $saldo['pendiente'];
            $isCredito = (bool) $saldo['is_credit'];
            $entrega = $entregas->get($c->id);
            $c->setAttribute('pendiente', $pendiente);
            $c->setAttribute('is_credit', $isCredito);
            $c->setAttribute('is_pagada', ! $isCredito && $pendiente <= 0.01);
            $c->setAttribute('aplicado', $aplicado);
            $c->setAttribute('remitente', $c->pedidos
                ->map(fn ($pedido) => $pedido->remitente?->razon_social)
                ->filter()
                ->unique()
                ->implode(', '));
            $c->setAttribute('notas_aplicadas', $isCredito ? max(0, abs((float) $c->total) - abs($pendiente)) : 0);
            $c->setAttribute('entregado', $entrega !== null);
            $c->setAttribute('fecha_entrega', $entrega?->fecha_entrega);
            $c->setAttribute('asiento_contable_id', $asientosPorComprobante[$c->id] ?? null);

            return $c;
        });

        // Créditos a cuenta: recibos con sobrante (modo a_cuenta) + recibos sin aplicar (legado)
        $acuentaAplicaciones = ReciboAplicacion::query()
            ->where('modo', 'a_cuenta')
            ->whereHas('recibo', fn ($q) => $q->where('empresa_id', $empresaId)->where('tercero_cuenta_id', $cuenta->id)->where('estado', '!=', 'anulada'))
            ->with('recibo:id,moneda,fecha,numero_interno')
            ->get()
            ->groupBy('recibo_id');

        $reciboCreditsAcuenta = $acuentaAplicaciones->map(function ($group) {
            $rec = $group->first()->recibo;
            $totalAcuenta = round((float) $group->sum('importe'), 2);

            return (object) [
                'id' => 'rec_credit_'.$rec->id,
                'tipo' => 'pago_a_cuenta',
                'estado' => 'emitido',
                'moneda' => $rec->moneda,
                'total' => round(-1 * $totalAcuenta, 2),
                'fecha_emision' => $rec->fecha,
                'arca_cae' => null,
                'arca_punto_venta' => null,
                'arca_numero' => null,
                'numero_interno' => $rec->numero_interno ? '#'.$rec->numero_interno : '#R-'.$rec->id,
                'is_credit' => true,
                'pendiente' => round(-1 * $totalAcuenta, 2),
                'is_pagada' => false,
            ];
        })->values();

        $reciboCreditsLegacy = Recibo::query()
            ->where('empresa_id', $empresaId)
            ->where('tercero_cuenta_id', $cuenta->id)
            ->where('estado', '!=', 'anulada')
            ->doesntHave('aplicaciones')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get(['id', 'moneda', 'total', 'fecha', 'numero_interno'])
            ->map(function (Recibo $rec) {
                return (object) [
                    'id' => 'rec_credit_'.$rec->id,
                    'tipo' => 'pago_a_cuenta',
                    'estado' => 'emitido',
                    'moneda' => $rec->moneda,
                    'total' => round(-1 * (float) $rec->total, 2),
                    'fecha_emision' => $rec->fecha,
                    'arca_cae' => null,
                    'arca_punto_venta' => null,
                    'arca_numero' => null,
                    'numero_interno' => $rec->numero_interno ? '#'.$rec->numero_interno : '#R-'.$rec->id,
                    'is_credit' => true,
                    'pendiente' => round(-1 * (float) $rec->total, 2),
                    'is_pagada' => false,
                ];
            });

        $reciboCredits = $reciboCreditsAcuenta->concat($reciboCreditsLegacy);

        $comprobantes = $comprobantes->concat($reciboCredits)->sortBy(function ($c) {
            $t = is_array($c) ? ($c['tipo'] ?? '') : ($c->tipo ?? '');
            $num = is_array($c) ? ($c['arca_numero'] ?? $c['numero_interno'] ?? 0) : ($c->arca_numero ?? $c->numero_interno ?? 0);
            if (is_string($num)) {
                $num = (int) filter_var($num, FILTER_SANITIZE_NUMBER_INT);
            }
            if ($t === 'pago_a_cuenta') {
                $p = 0;
            } elseif (str_contains($t, 'nota_credito') || str_contains($t, 'nota_debito')) {
                $p = 1;
            } else {
                $p = 2;
            }

            return sprintf('%d-%s-%08d', $p, $t, (int) $num);
        })->values();

        $cutoff30 = now()->subDays(30)->toDateString();
        $vencido30 = round($comprobantes->filter(fn ($c) => ($c->fecha_emision ? $c->fecha_emision->format('Y-m-d') : '') <= $cutoff30 && ! $c->is_pagada)->sum(function ($c) {
            $pend = (float) ($c->pendiente ?? $c->total);

            // pendiente ya tiene signo (negativo para NC/pago_a_cuenta), sumar directo descuenta créditos y suma débitos
            return $pend;
        }), 2);
        // Incluir también créditos a cuenta / NC vencidos como descuento
        $vencido30 = round(max(0, $vencido30), 2);

        return Inertia::render('Cobranzas/CuentaCorriente/Show', [
            'cuenta' => $cuenta,
            'movimientos' => $movimientos,
            'comprobantes' => $comprobantes,
            'saldos' => [
                'saldo_total' => $saldoTotal,
                'vencido_30' => $vencido30,
                'retenciones' => $retencionesSum,
                'saldo_a_cancelar' => round($saldoTotal - $retencionesSum, 2),
            ],
            'saldoTotalGlobal' => $saldosGlobales['total_por_moneda'],
            'saldosPorEmpresa' => $saldosGlobales['saldos_por_empresa'],
            'bancos' => Banco::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'es_propio']),
            'mailPreferences' => $mailPreferences->defaults(),
            'preRecibos' => $preRecibos,
            'receiptEmailAvailable' => $cuenta->empresa
                ? $emailRecipients->resolve($cuenta->empresa, 'recibos', $cuenta->emailAddressesFor('recibos')) !== []
                : $cuenta->emailAddressesFor('recibos') !== [],
            'preReceiptEmailAvailable' => $cuenta->empresa
                ? $emailRecipients->resolve($cuenta->empresa, 'pre_recibos', $cuenta->emailAddressesFor('pre_recibos')) !== []
                : $cuenta->emailAddressesFor('pre_recibos') !== [],
            'returnTo' => $returnUrl->resolve($request, route('cobranzas.ctacte.index')),
        ]);
    }
}
