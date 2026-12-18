<?php

namespace App\Services\Contabilidad;

use App\Models\AsientoContable;
use App\Models\AsientoLinea;
use App\Models\Banco;
use App\Models\Cheque;
use App\Models\Comprobante;
use App\Models\ContrarreembolsoCobro;
use App\Models\ContrarreembolsoComprobante;
use App\Models\CuentaContable;
use App\Models\Empresa;
use App\Models\GastoOperativo;
use App\Models\IngresoOperativo;
use App\Models\MovimientoBancario;
use App\Models\OrdenPago;
use App\Models\ProveedorComprobante;
use App\Services\Contabilidad\ProveedorImpuestoCuentaResolver;
use App\Models\Recibo;
use Illuminate\Support\Facades\DB;

class ContabilizadorService
{
    public function contabilizarVenta(Comprobante $comprobante): AsientoContable
    {
        $empresa = $comprobante->empresa;

        $cuentaDeudores = $empresa->getCuentaContable('deudores_ventas');
        $cuentaVentas = $empresa->getCuentaContable('ventas_default');
        $cuentaIvaDebito = $empresa->getCuentaContable('iva_debito');
        $cuentaTributos = $empresa->getCuentaContable('tributos_ventas');

        return DB::transaction(function () use ($comprobante, $empresa, $cuentaDeudores, $cuentaVentas, $cuentaIvaDebito, $cuentaTributos) {
            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $comprobante->fecha_emision,
                'moneda' => $comprobante->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'comprobante',
                'referencia_id' => $comprobante->id,
                'descripcion' => 'Venta: '.$comprobante->tipo.' #'.$comprobante->numero_interno,
            ]);

            $total = (float) $comprobante->total;
            $subtotal = (float) ($comprobante->subtotal ?: 0);
            $ivaTotal = (float) ($comprobante->iva_total ?: 0);
            $tributosTotal = (float) ($comprobante->tributos_total ?: 0);

            $this->addLinea($asiento, $cuentaDeudores, $comprobante->facturarCuenta, $total, 0, 'A credito facturado');

            $ventasImporte = $subtotal > 0 ? $subtotal : max($total - $ivaTotal - $tributosTotal, 0);
            if ($ventasImporte > 0) {
                $this->addLinea($asiento, $cuentaVentas, null, 0, $ventasImporte, 'Subtotal venta');
            }

            if ($ivaTotal > 0) {
                $this->addLinea($asiento, $cuentaIvaDebito, null, 0, $ivaTotal, 'IVA Debito Fiscal');
            }

            if ($tributosTotal > 0) {
                $this->addLinea($asiento, $cuentaTributos, null, 0, $tributosTotal, 'Tributos');
            }

            return $asiento;
        });
    }

    public function contabilizarNotaCredito(Comprobante $notaCredito): AsientoContable
    {
        $empresa = $notaCredito->empresa;

        $cuentaDeudores = $empresa->getCuentaContable('deudores_ventas');
        $cuentaVentas = $empresa->getCuentaContable('ventas_default');
        $cuentaIvaDebito = $empresa->getCuentaContable('iva_debito');
        $cuentaTributos = $empresa->getCuentaContable('tributos_ventas');

        return DB::transaction(function () use ($notaCredito, $empresa, $cuentaDeudores, $cuentaVentas, $cuentaIvaDebito, $cuentaTributos) {
            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $notaCredito->fecha_emision,
                'moneda' => $notaCredito->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'comprobante',
                'referencia_id' => $notaCredito->id,
                'descripcion' => 'NC: '.$notaCredito->tipo.' #'.$notaCredito->numero_interno,
            ]);

            $total = abs((float) $notaCredito->total);
            $subtotal = abs((float) ($notaCredito->subtotal ?: 0));
            $ivaTotal = abs((float) ($notaCredito->iva_total ?: 0));
            $tributosTotal = abs((float) ($notaCredito->tributos_total ?: 0));

            $ventasImporte = $subtotal > 0 ? $subtotal : max($total - $ivaTotal - $tributosTotal, 0);
            if ($ventasImporte > 0) {
                $this->addLinea($asiento, $cuentaVentas, null, $ventasImporte, 0, 'Reversion subtotal NC');
            }
            if ($ivaTotal > 0) {
                $this->addLinea($asiento, $cuentaIvaDebito, null, $ivaTotal, 0, 'Reversion IVA NC');
            }
            if ($tributosTotal > 0) {
                $this->addLinea($asiento, $cuentaTributos, null, $tributosTotal, 0, 'Reversion tributos NC');
            }
            $this->addLinea($asiento, $cuentaDeudores, $notaCredito->facturarCuenta, 0, $total, 'Cancelacion de credito NC');

            return $asiento;
        });
    }

    public function contabilizarCompra(ProveedorComprobante $comprobante): AsientoContable
    {
        $empresa = $comprobante->empresa;
        $impuestosResolver = app(ProveedorImpuestoCuentaResolver::class);

        // Preferir la cuenta específica del comprobante (por defecto del proveedor), con fallback a compras_default
        $cuentaCompras = $comprobante->cuentaContable ?: $empresa->getCuentaContable('compras_default');
        $cuentaIvaCredito = $empresa->getCuentaContable('iva_credito');
        $cuentaProveedores = $empresa->getCuentaContable('proveedores_default');
        $detalle = $comprobante->detalle ?? [];
        $combustible = $detalle['combustible'] ?? [];
        $pagoCuentaCombustible = round((float) ($combustible['pago_cuenta_combustible'] ?? 0), 2);
        $cuentaCreditoCombustible = null;
        if ($pagoCuentaCombustible > 0) {
            $cuentaCreditoCombustible = $empresa->getCuentaContable('credito_combustible');
            if (! $cuentaCreditoCombustible) {
                throw new \RuntimeException("No está configurada la cuenta para Crédito por Impuesto a los Combustibles Líquidos (empresa {$empresa->id}).");
            }
        }

        foreach (['compras_default' => $cuentaCompras, 'iva_credito' => $cuentaIvaCredito, 'proveedores_default' => $cuentaProveedores] as $clave => $cuenta) {
            if (! $cuenta) {
                throw new \RuntimeException("Cuenta contable no configurada para contabilizar: {$clave} (empresa {$empresa->id})");
            }
        }

        return DB::transaction(function () use ($comprobante, $empresa, $cuentaCompras, $cuentaIvaCredito, $cuentaProveedores, $cuentaCreditoCombustible, $pagoCuentaCombustible, $impuestosResolver, $detalle) {
            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $comprobante->fecha_emision,
                'moneda' => $comprobante->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'proveedor_comprobante',
                'referencia_id' => $comprobante->id,
                'descripcion' => 'Compra: '.$comprobante->tipo.' #'.$comprobante->numero,
            ]);

            $total = (float) $comprobante->total;
            $subtotal = (float) ($comprobante->subtotal ?: 0);
            $ivaTotal = (float) ($comprobante->iva_total ?: 0);
            $tributosTotal = (float) ($comprobante->tributos_total ?: 0);
            $percepciones = array_values(array_filter(
                $detalle['percepciones'] ?? [],
                fn ($percepcion) => is_array($percepcion) && (float) ($percepcion['importe'] ?? 0) > 0,
            ));
            $percepcionesTotal = round(array_sum(array_map(fn ($percepcion) => (float) $percepcion['importe'], $percepciones)), 2);
            $importeCompras = $subtotal > 0
                ? round($subtotal, 2)
                : round(max($total - $ivaTotal - $tributosTotal, 0), 2);
            if (round($percepcionesTotal + $pagoCuentaCombustible, 2) > $tributosTotal + 0.01) {
                throw new \RuntimeException("Los importes fiscales del comprobante de proveedor #{$comprobante->id} no son consistentes con su detalle.");
            }
            $otrosTributos = round($tributosTotal - $percepcionesTotal - $pagoCuentaCombustible, 2);
            if (abs($otrosTributos) > 0.01) {
                throw new \RuntimeException("El comprobante de proveedor #{$comprobante->id} contiene tributos sin concepto contable detallado.");
            }

            $this->addLinea($asiento, $cuentaCompras, null, $importeCompras, 0, 'Costo de compra');
            if ($ivaTotal > 0) {
                $this->addLinea($asiento, $cuentaIvaCredito, null, $ivaTotal, 0, 'IVA Credito Fiscal');
            }
            foreach ($percepciones as $percepcion) {
                $cuentaPercepcion = $impuestosResolver->resolverPercepcion($empresa, (string) ($percepcion['concepto'] ?? ''));
                $this->addLinea($asiento, $cuentaPercepcion, null, (float) $percepcion['importe'], 0, 'Percepción '.($percepcion['concepto'] ?? ''));
            }
            if ($pagoCuentaCombustible > 0) {
                $this->addLinea(
                    $asiento,
                    $cuentaCreditoCombustible,
                    null,
                    $pagoCuentaCombustible,
                    0,
                    'Crédito por Impuesto a los Combustibles Líquidos (45%)'
                );
            }
            $this->addLinea($asiento, $cuentaProveedores, $comprobante->cuenta, 0, $total, 'Proveedor');

            $debe = (float) AsientoLinea::query()->where('asiento_id', $asiento->id)->sum('debe');
            $haber = (float) AsientoLinea::query()->where('asiento_id', $asiento->id)->sum('haber');
            if (round($debe - $haber, 2) !== 0.0) {
                throw new \RuntimeException("El asiento de compra #{$comprobante->id} queda desbalanceado: debe {$debe}, haber {$haber}.");
            }

            return $asiento;
        });
    }

    public function contabilizarCobro(Recibo $recibo): AsientoContable
    {
        // Fallback a la empresa de la cuenta para recibos viejos sin empresa_id
        $empresa = $recibo->empresa ?? $recibo->cuenta?->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Recibo #{$recibo->id} sin empresa (ni cuenta) para contabilizar.");
        }
        $cuentaDeudores = $empresa->getCuentaContable('deudores_ventas');

        return DB::transaction(function () use ($recibo, $empresa, $cuentaDeudores) {
            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $recibo->fecha,
                'moneda' => $recibo->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'recibo',
                'referencia_id' => $recibo->id,
                'descripcion' => 'Cobro: Recibo #'.$recibo->numero_interno,
            ]);

            $totalCobrado = 0;

            foreach ($recibo->items as $item) {
                $medio = (string) ($item->medio ?? '');
                $claveMedio = 'medio_pago.'.$medio;
                $cuentaMedio = null;
                if ($medio === 'transferencia' && ! empty($item->detalle['banco_id'])) {
                    $banco = Banco::query()
                        ->where('activo', true)
                        ->where('es_propio', true)
                        ->find($item->detalle['banco_id']);
                    if (! $banco) {
                        throw new \RuntimeException("Recibo #{$recibo->id}: la cuenta bancaria receptora no es una cuenta propia activa.");
                    }
                    $cuentaMedio = $this->cuentaBancoPorNombre($empresa, $banco->nombre);
                } else {
                    $cuentaMedio = $empresa->getCuentaContable($claveMedio);
                }

                // Solo efectivo puede caer en caja_default; cheques/transferencias deben tener su cuenta configurada
                if (! $cuentaMedio && $medio === 'efectivo') {
                    $cuentaMedio = $empresa->getCuentaContable('caja_default');
                }

                if (! $cuentaMedio) {
                    throw new \RuntimeException("Cuenta contable no configurada para medio de cobro '{$medio}' (clave {$claveMedio}, empresa {$empresa->id}).");
                }

                $importe = (float) $item->importe;
                $this->addLinea($asiento, $cuentaMedio, null, $importe, 0, 'Cobro via '.$item->medio);
                $totalCobrado += $importe;
            }

            $retenciones = $recibo->retenciones ?: [];
            // Retenciones pueden venir como ['iibb'=>['importe'=>..], 'iva'=>..., 'ganancias'=>...] o como lista con 'tipo'
            $retencionesSum = 0;
            $retencionesNorm = [];
            if (isset($retenciones['iibb']) || isset($retenciones['iva']) || isset($retenciones['ganancias'])) {
                foreach (['iibb', 'iva', 'ganancias'] as $k) {
                    if (! empty($retenciones[$k]['importe']) && (float) $retenciones[$k]['importe'] > 0) {
                        $retencionesNorm[] = ['tipo' => $k, 'importe' => (float) $retenciones[$k]['importe'], 'descripcion' => $retenciones[$k]['descripcion'] ?? ''];
                    }
                }
            } else {
                foreach ($retenciones as $ret) {
                    if (is_array($ret) && isset($ret['importe'])) {
                        $retencionesNorm[] = $ret;
                    }
                }
            }
            foreach ($retencionesNorm as $ret) {
                $importeRet = (float) ($ret['importe'] ?? 0);
                if ($importeRet <= 0) {
                    continue;
                }
                $tipo = $ret['tipo'] ?? '';
                // Si tipo viene como key (iibb) o como valor dentro, normalizar
                if (! $tipo && isset($ret['descripcion'])) {
                    // intentar inferir tipo por descripcion
                    $tipo = '';
                }
                $claveRet = match ($tipo) {
                    'ganancias' => 'retenciones_ganancias',
                    'iibb' => 'retenciones_iibb',
                    'iva' => 'retenciones_iva',
                    default => null,
                };
                // Fallback: si no hay tipo, usar ganancias por defecto para compatibilidad
                if (! $claveRet && $tipo === '') {
                    // intentar mapear por descripcion si contiene palabras clave
                    $desc = strtolower($ret['descripcion'] ?? '');
                    if (str_contains($desc, 'ganancias')) {
                        $claveRet = 'retenciones_ganancias';
                    } elseif (str_contains($desc, 'iibb') || str_contains($desc, 'ingresos brutos')) {
                        $claveRet = 'retenciones_iibb';
                    }
                }
                if ($claveRet) {
                    $cuentaRet = $empresa->getCuentaContable($claveRet);
                    if (! $cuentaRet) {
                        throw new \RuntimeException("Cuenta contable no configurada para retención '{$tipo}' (clave {$claveRet}, empresa {$empresa->id}).");
                    }
                    $this->addLinea($asiento, $cuentaRet, null, $importeRet, 0, 'Ret '.($tipo ?: $ret['descripcion'] ?? ''));
                    $retencionesSum += $importeRet;
                } else {
                    // Si no hay cuenta configurada, igual sumar para que el asiento cuadre (usar una genérica si existe)
                    $cuentaRetGen = $empresa->getCuentaContable('retenciones_ganancias') ?? $empresa->getCuentaContable('retenciones_iibb');
                    if ($cuentaRetGen) {
                        $this->addLinea($asiento, $cuentaRetGen, null, $importeRet, 0, 'Ret '.($tipo ?: ''));
                        $retencionesSum += $importeRet;
                    }
                }
            }

            $totalCobrado = $totalCobrado + $retencionesSum;

            $this->addLinea($asiento, $cuentaDeudores, $recibo->cuenta, 0, $totalCobrado, 'Cancelacion de deuda');

            return $asiento;
        });
    }

    private function contabilizarCobroContrarreembolsoDuplicadoUno(ContrarreembolsoCobro $cobro): AsientoContable
    {
        $empresa = $cobro->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Cobro de contrarreembolso #{$cobro->id} sin empresa.");
        }

        $cuentaContrarreembolso = $empresa->getCuentaContable('contrarreembolso_default');
        if (! $cuentaContrarreembolso) {
            throw new \RuntimeException("No está configurada la cuenta Contrarreembolso a Pagar para la empresa {$empresa->id}.");
        }

        $medio = (string) $cobro->medio;
        $cuentaActivo = match ($medio) {
            'efectivo' => $empresa->getCuentaContable('medio_pago.efectivo') ?? $empresa->getCuentaContable('caja_default'),
            'cheque_tercero' => $empresa->getCuentaContable('medio_pago.cheque_tercero'),
            'transferencia' => $cobro->banco
                ? $this->cuentaBancoPorNombre($empresa, $cobro->banco->nombre)
                : $empresa->getCuentaContable('medio_pago.transferencia'),
            default => null,
        };
        if (! $cuentaActivo) {
            throw new \RuntimeException("No hay cuenta contable configurada para el medio de cobro '{$medio}'.");
        }

        return DB::transaction(function () use ($cobro, $empresa, $cuentaContrarreembolso, $cuentaActivo, $medio) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'contrarreembolso_cobro')
                ->where('referencia_id', $cobro->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $cobro->fecha,
                'moneda' => $cobro->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'contrarreembolso_cobro',
                'referencia_id' => $cobro->id,
                'descripcion' => 'Cobro contrarreembolso pedido #'.$cobro->contrarreembolso?->pedido_id,
            ]);

            $importe = (float) $cobro->importe;
            $this->addLinea($asiento, $cuentaActivo, null, $importe, 0, 'Ingreso contrarreembolso via '.$medio);
            $this->addLinea($asiento, $cuentaContrarreembolso, $cobro->contrarreembolso?->remitenteCuenta, 0, $importe, 'Obligación por contrarreembolso cobrado');

            return $asiento;
        });
    }

    private function contabilizarLiquidacionContrarreembolsoDuplicadoUno(ContrarreembolsoComprobante $comprobante): AsientoContable
    {
        $empresa = $comprobante->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Comprobante de contrarreembolso #{$comprobante->id} sin empresa.");
        }

        $cuentaContrarreembolso = $empresa->getCuentaContable('contrarreembolso_default');
        if (! $cuentaContrarreembolso) {
            throw new \RuntimeException("No está configurada la cuenta Contrarreembolso a Pagar para la empresa {$empresa->id}.");
        }

        $comprobante->loadMissing(['items.cheque', 'beneficiarioCuenta']);

        return DB::transaction(function () use ($comprobante, $empresa, $cuentaContrarreembolso) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'contrarreembolso_comprobante')
                ->where('referencia_id', $comprobante->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $comprobante->fecha,
                'moneda' => $comprobante->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'contrarreembolso_comprobante',
                'referencia_id' => $comprobante->id,
                'descripcion' => 'Comprobante de contrarreembolso N.º '.$comprobante->numero_interno,
            ]);

            $importeAplicado = round((float) $comprobante->aplicaciones->sum('importe'), 2);
            $this->addLinea(
                $asiento,
                $cuentaContrarreembolso,
                $comprobante->beneficiarioCuenta,
                $importeAplicado,
                0,
                'Liquidación de contrarreembolso'
            );

            foreach ($comprobante->items as $item) {
                $cuentaActivo = $item->medio === 'efectivo'
                    ? ($empresa->getCuentaContable('medio_pago.efectivo') ?? $empresa->getCuentaContable('caja_default'))
                    : $empresa->getCuentaContable('medio_pago.cheque_tercero');
                if (! $cuentaActivo) {
                    throw new \RuntimeException("No hay cuenta contable configurada para el medio de pago '{$item->medio}'.");
                }
                $this->addLinea($asiento, $cuentaActivo, null, 0, (float) $item->importe, 'Entrega por contrarreembolso: '.$item->medio);
            }

            return $asiento;
        });
    }

    private function contabilizarCobroContrarreembolsoDuplicadoDos(ContrarreembolsoCobro $cobro): AsientoContable
    {
        $empresa = $cobro->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Cobro de contrarreembolso #{$cobro->id} sin empresa.");
        }

        $cuentaContrarreembolso = $empresa->getCuentaContable('contrarreembolso_default');
        if (! $cuentaContrarreembolso) {
            throw new \RuntimeException("No está configurada la cuenta Contrarreembolso a Pagar para la empresa {$empresa->id}.");
        }

        $medio = (string) $cobro->medio;
        $cuentaActivo = match ($medio) {
            'efectivo' => $empresa->getCuentaContable('medio_pago.efectivo') ?? $empresa->getCuentaContable('caja_default'),
            'cheque_tercero' => $empresa->getCuentaContable('medio_pago.cheque_tercero'),
            'transferencia' => $cobro->banco
                ? $this->cuentaBancoPorNombre($empresa, $cobro->banco->nombre)
                : $empresa->getCuentaContable('medio_pago.transferencia'),
            default => null,
        };
        if (! $cuentaActivo) {
            throw new \RuntimeException("No hay cuenta contable configurada para el medio de cobro '{$medio}'.");
        }

        return DB::transaction(function () use ($cobro, $empresa, $cuentaContrarreembolso, $cuentaActivo, $medio) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'contrarreembolso_cobro')
                ->where('referencia_id', $cobro->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $cobro->fecha,
                'moneda' => $cobro->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'contrarreembolso_cobro',
                'referencia_id' => $cobro->id,
                'descripcion' => 'Cobro contrarreembolso pedido #'.$cobro->contrarreembolso?->pedido_id,
            ]);

            $importe = (float) $cobro->importe;
            $this->addLinea($asiento, $cuentaActivo, null, $importe, 0, 'Ingreso contrarreembolso via '.$medio);
            $this->addLinea($asiento, $cuentaContrarreembolso, $cobro->contrarreembolso?->remitenteCuenta, 0, $importe, 'Obligación por contrarreembolso cobrado');

            return $asiento;
        });
    }

    private function contabilizarLiquidacionContrarreembolsoDuplicadoDos(ContrarreembolsoComprobante $comprobante): AsientoContable
    {
        $empresa = $comprobante->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Comprobante de contrarreembolso #{$comprobante->id} sin empresa.");
        }

        $cuentaContrarreembolso = $empresa->getCuentaContable('contrarreembolso_default');
        if (! $cuentaContrarreembolso) {
            throw new \RuntimeException("No está configurada la cuenta Contrarreembolso a Pagar para la empresa {$empresa->id}.");
        }

        $comprobante->loadMissing(['items.cheque', 'beneficiarioCuenta']);

        return DB::transaction(function () use ($comprobante, $empresa, $cuentaContrarreembolso) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'contrarreembolso_comprobante')
                ->where('referencia_id', $comprobante->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $comprobante->fecha,
                'moneda' => 'ARS',
                'estado' => 'confirmado',
                'referencia_tipo' => 'contrarreembolso_comprobante',
                'referencia_id' => $comprobante->id,
                'descripcion' => 'Comprobante de contrarreembolso N.º '.$comprobante->numero_interno,
            ]);

            $importeAplicado = round((float) $comprobante->aplicaciones->sum('importe'), 2);
            $this->addLinea(
                $asiento,
                $cuentaContrarreembolso,
                $comprobante->beneficiarioCuenta,
                $importeAplicado,
                0,
                'Liquidación de contrarreembolso'
            );

            foreach ($comprobante->items as $item) {
                $cuentaActivo = $item->medio === 'efectivo'
                    ? ($empresa->getCuentaContable('medio_pago.efectivo') ?? $empresa->getCuentaContable('caja_default'))
                    : $empresa->getCuentaContable('medio_pago.cheque_tercero');
                if (! $cuentaActivo) {
                    throw new \RuntimeException("No hay cuenta contable configurada para el medio de pago '{$item->medio}'.");
                }
                $this->addLinea($asiento, $cuentaActivo, null, 0, (float) $item->importe, 'Entrega por contrarreembolso: '.$item->medio);
            }

            return $asiento;
        });
    }

    public function contabilizarCobroContrarreembolso(ContrarreembolsoCobro $cobro): AsientoContable
    {
        $empresa = $cobro->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Cobro de contrarreembolso #{$cobro->id} sin empresa.");
        }

        $cuentaContrarreembolso = $empresa->getCuentaContable('contrarreembolso_default');
        if (! $cuentaContrarreembolso) {
            throw new \RuntimeException("No está configurada la cuenta Contrarreembolso a Pagar para la empresa {$empresa->id}.");
        }

        $medio = (string) $cobro->medio;
        $cuentaActivo = match ($medio) {
            'efectivo' => $empresa->getCuentaContable('medio_pago.efectivo') ?? $empresa->getCuentaContable('caja_default'),
            'cheque_tercero' => $empresa->getCuentaContable('medio_pago.cheque_tercero'),
            'transferencia' => $cobro->banco
                ? $this->cuentaBancoPorNombre($empresa, $cobro->banco->nombre)
                : $empresa->getCuentaContable('medio_pago.transferencia'),
            default => null,
        };
        if (! $cuentaActivo) {
            throw new \RuntimeException("No hay cuenta contable configurada para el medio de cobro '{$medio}'.");
        }

        return DB::transaction(function () use ($cobro, $empresa, $cuentaContrarreembolso, $cuentaActivo, $medio) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'contrarreembolso_cobro')
                ->where('referencia_id', $cobro->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $cobro->fecha,
                'moneda' => $cobro->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'contrarreembolso_cobro',
                'referencia_id' => $cobro->id,
                'descripcion' => 'Cobro contrarreembolso pedido #'.$cobro->contrarreembolso?->pedido_id,
            ]);

            $importe = (float) $cobro->importe;
            $this->addLinea($asiento, $cuentaActivo, null, $importe, 0, 'Ingreso contrarreembolso via '.$medio);
            $this->addLinea($asiento, $cuentaContrarreembolso, $cobro->contrarreembolso?->remitenteCuenta, 0, $importe, 'Obligación por contrarreembolso cobrado');

            return $asiento;
        });
    }

    public function contabilizarLiquidacionContrarreembolso(ContrarreembolsoComprobante $comprobante): AsientoContable
    {
        $empresa = $comprobante->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Comprobante de contrarreembolso #{$comprobante->id} sin empresa.");
        }

        $cuentaContrarreembolso = $empresa->getCuentaContable('contrarreembolso_default');
        if (! $cuentaContrarreembolso) {
            throw new \RuntimeException("No está configurada la cuenta Contrarreembolso a Pagar para la empresa {$empresa->id}.");
        }

        $comprobante->loadMissing(['items.cheque', 'beneficiarioCuenta']);

        return DB::transaction(function () use ($comprobante, $empresa, $cuentaContrarreembolso) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'contrarreembolso_comprobante')
                ->where('referencia_id', $comprobante->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $comprobante->fecha,
                'moneda' => $comprobante->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'contrarreembolso_comprobante',
                'referencia_id' => $comprobante->id,
                'descripcion' => 'Comprobante de contrarreembolso N.º '.$comprobante->numero_interno,
            ]);

            $importeAplicado = round((float) $comprobante->aplicaciones->sum('importe'), 2);
            $this->addLinea(
                $asiento,
                $cuentaContrarreembolso,
                $comprobante->beneficiarioCuenta,
                $importeAplicado,
                0,
                'Liquidación de contrarreembolso'
            );

            foreach ($comprobante->items as $item) {
                $cuentaActivo = $item->medio === 'efectivo'
                    ? ($empresa->getCuentaContable('medio_pago.efectivo') ?? $empresa->getCuentaContable('caja_default'))
                    : $empresa->getCuentaContable('medio_pago.cheque_tercero');
                if (! $cuentaActivo) {
                    throw new \RuntimeException("No hay cuenta contable configurada para el medio de pago '{$item->medio}'.");
                }
                $this->addLinea($asiento, $cuentaActivo, null, 0, (float) $item->importe, 'Entrega por contrarreembolso: '.$item->medio);
            }

            return $asiento;
        });
    }

    public function contabilizarPagoProveedor(OrdenPago $ordenPago): ?AsientoContable
    {
        $empresa = $ordenPago->empresa;
        $cuentaProveedores = $empresa->getCuentaContable('proveedores_default');

        $itemsEfectivos = collect($ordenPago->detalle['items'] ?? [])
            ->where('medio', '!=', 'pago_a_cuenta');
        $retenciones = collect($ordenPago->detalle['retenciones'] ?? [])
            ->filter(fn ($retencion) => is_array($retencion) && (float) ($retencion['importe'] ?? 0) > 0)
            ->values();

        // Si la OP solo consume créditos anteriores, no hay movimiento contable nuevo.
        if ($itemsEfectivos->isEmpty() && $retenciones->isEmpty()) {
            return null;
        }

        if (! $cuentaProveedores) {
            throw new \RuntimeException("Cuenta contable no configurada para proveedores_default (empresa {$empresa->id}).");
        }

        return DB::transaction(function () use ($ordenPago, $empresa, $cuentaProveedores, $itemsEfectivos, $retenciones) {
            $existente = AsientoContable::query()
                ->where('empresa_id', $empresa->id)
                ->where('referencia_tipo', 'orden_pago')
                ->where('referencia_id', $ordenPago->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $ordenPago->fecha,
                'moneda' => $ordenPago->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'orden_pago',
                'referencia_id' => $ordenPago->id,
                'descripcion' => 'Pago a proveedor: OP #'.$ordenPago->numero_interno,
            ]);

            $mapaClaveMedio = [
                'efectivo' => 'medio_pago.efectivo',
                'cheque' => 'medio_pago.cheque',
                'cheque_propio' => 'medio_pago.cheque_propio',
                'cheque_tercero' => 'medio_pago.cheque_tercero',
                'cheque_diferido' => 'medio_pago.cheque_diferido',
                'transferencia' => 'medio_pago.transferencia',
                'echeq' => 'medio_pago.echeq',
                'tarjeta' => 'medio_pago.tarjeta',
            ];

            foreach ($itemsEfectivos as $item) {
                $medio = $item['medio'] ?? '';
                $claveMedio = $mapaClaveMedio[$medio] ?? null;

                if (! $claveMedio) {
                    throw new \RuntimeException("OP #{$ordenPago->id}: medio de pago '{$medio}' sin mapeo contable.");
                }

                $cheque = null;
                if ($medio === 'cheque_propio' || $medio === 'echeq') {
                    $chequeId = (int) ($item['cheque_id'] ?? 0);
                    $cheque = $chequeId ? Cheque::query()->find($chequeId) : null;
                    if (! $cheque || $cheque->origen !== 'propio') {
                        throw new \RuntimeException("OP #{$ordenPago->id}: no se encontró el cheque propio asociado al medio '{$medio}'.");
                    }
                    $cuentaMedio = $this->cuentaChequeDiferido($empresa, $cheque);
                } elseif ($medio === 'transferencia' && ! empty($item['banco_id'])) {
                    $banco = Banco::query()
                        ->where('activo', true)
                        ->where('es_propio', true)
                        ->find($item['banco_id']);
                    if (! $banco) {
                        throw new \RuntimeException("OP #{$ordenPago->id}: la cuenta bancaria de la transferencia no es una cuenta propia activa.");
                    }
                    $cuentaMedio = $this->cuentaBancoPorNombre($empresa, $banco->nombre);
                } else {
                    $cuentaMedio = $empresa->getCuentaContable($claveMedio);
                }

                // Solo efectivo puede caer en caja_default como fallback; cheques/transferencias deben tener su cuenta configurada.
                if (! $cuentaMedio && $medio === 'efectivo') {
                    $cuentaMedio = $empresa->getCuentaContable('caja_default');
                }

                if (! $cuentaMedio) {
                    throw new \RuntimeException("OP #{$ordenPago->id}: no se encontró cuenta contable para medio '{$medio}' (clave {$claveMedio}).");
                }

                $importe = (float) $item['importe'];

                $this->addLinea($asiento, $cuentaProveedores, $ordenPago->cuenta, $importe, 0, 'Cancelacion deuda proveedor');
                $this->addLinea($asiento, $cuentaMedio, null, 0, $importe, in_array($medio, ['cheque_propio', 'echeq'], true) ? 'Cheque propio emitido (pendiente de débito bancario)' : 'Pago via '.$medio);
            }

            $totalRetenciones = 0.0;
            $impuestosResolver = app(ProveedorImpuestoCuentaResolver::class);
            foreach ($retenciones as $retencion) {
                $importe = round((float) $retencion['importe'], 2);
                $cuentaRetencion = $impuestosResolver->resolverRetencionProveedor($empresa, (string) ($retencion['concepto'] ?? ''));
                $this->addLinea($asiento, $cuentaProveedores, $ordenPago->cuenta, $importe, 0, 'Cancelación de deuda por retención');
                $this->addLinea($asiento, $cuentaRetencion, null, 0, $importe, 'Retención '.($retencion['concepto'] ?? ''));
                $totalRetenciones += $importe;
            }

            $debe = (float) AsientoLinea::query()->where('asiento_id', $asiento->id)->sum('debe');
            $haber = (float) AsientoLinea::query()->where('asiento_id', $asiento->id)->sum('haber');
            if (round($debe - $haber, 2) !== 0.0) {
                throw new \RuntimeException("El asiento de orden de pago #{$ordenPago->id} queda desbalanceado: debe {$debe}, haber {$haber} (retenciones {$totalRetenciones}).");
            }

            return $asiento;
        });
    }

    /** Registra el cobro bancario de un cheque de terceros depositado. */
    public function contabilizarAcreditacionChequeTercero(Cheque $cheque): AsientoContable
    {
        if ($cheque->origen !== 'tercero' || $cheque->estado !== 'cobrado') {
            throw new \RuntimeException("Cheque #{$cheque->id}: solo se puede contabilizar la acreditación de un cheque de tercero cobrado.");
        }

        $empresa = $cheque->empresa;
        if (! $empresa) {
            throw new \RuntimeException("Cheque #{$cheque->id}: no tiene empresa para contabilizar la acreditación.");
        }

        $banco = $cheque->banco_deposito_id
            ? Banco::query()
                ->where('empresa_id', $empresa->id)
                ->where('activo', true)
                ->where('es_propio', true)
                ->find($cheque->banco_deposito_id)
            : null;
        if (! $banco) {
            throw new \RuntimeException("Cheque #{$cheque->id}: falta una cuenta bancaria propia activa para registrar la acreditación.");
        }

        $cuentaBanco = $this->cuentaBancoPorNombre($empresa, $banco->nombre);
        $cuentaValores = $this->cuentaValoresCheque($cheque, $empresa);
        if (! $cuentaValores) {
            throw new \RuntimeException("No está configurada la cuenta de valores a depositar para la empresa {$empresa->id}.");
        }

        return DB::transaction(function () use ($cheque, $empresa, $banco, $cuentaBanco, $cuentaValores): AsientoContable {
            $asientoExistente = AsientoContable::query()
                ->where('empresa_id', $empresa->id)
                ->where('referencia_tipo', 'cheque_acreditacion')
                ->where('referencia_id', $cheque->id)
                ->first();
            if ($asientoExistente) {
                return $asientoExistente;
            }

            $importe = round((float) $cheque->importe, 2);
            if ($importe <= 0) {
                throw new \RuntimeException("Cheque #{$cheque->id}: el importe debe ser mayor que cero para contabilizar la acreditación.");
            }

            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $cheque->fecha_cobro ?: now()->toDateString(),
                'moneda' => $cheque->moneda ?: 'ARS',
                'estado' => 'confirmado',
                'referencia_tipo' => 'cheque_acreditacion',
                'referencia_id' => $cheque->id,
                'descripcion' => 'Acreditación cheque '.($cheque->tipo === 'echeq' ? 'e-cheq ' : '').'#'.($cheque->numero ?: $cheque->id),
            ]);

            $this->addLinea($asiento, $cuentaBanco, null, $importe, 0, 'Acreditación de cheque en '.$banco->nombre, $banco->id);
            $this->addLinea($asiento, $cuentaValores, null, 0, $importe, 'Baja de valores a depositar por cheque acreditado');

            $debe = (float) AsientoLinea::query()->where('asiento_id', $asiento->id)->sum('debe');
            $haber = (float) AsientoLinea::query()->where('asiento_id', $asiento->id)->sum('haber');
            if (round($debe - $haber, 2) !== 0.0) {
                throw new \RuntimeException("El asiento de acreditación del cheque #{$cheque->id} queda desbalanceado: debe {$debe}, haber {$haber}.");
            }

            return $asiento;
        });
    }

    private function cuentaValoresCheque(Cheque $cheque, Empresa $empresa): ?CuentaContable
    {
        if ($cheque->recibo_id) {
            $asientoRecibo = AsientoContable::query()
                ->where('empresa_id', $empresa->id)
                ->where('referencia_tipo', 'recibo')
                ->where('referencia_id', $cheque->recibo_id)
                ->orderByDesc('id')
                ->first();

            if ($asientoRecibo) {
                $lineaValores = AsientoLinea::query()
                    ->where('asiento_id', $asientoRecibo->id)
                    ->where('debe', '>', 0)
                    ->where(function ($query) {
                        $query->where('descripcion', 'Cobro cheques')
                            ->orWhere('descripcion', 'ilike', 'Cobro via cheque%');
                    })
                    ->orderBy('id')
                    ->first();

                if ($lineaValores) {
                    return CuentaContable::query()->find($lineaValores->cuenta_contable_id);
                }
            }
        }

        return $empresa->getCuentaContable('medio_pago.cheque_tercero');
    }

    /** Registra el débito efectivo del banco cuando un cheque propio se liquida. */
    public function contabilizarLiquidacionChequePropio(Cheque $cheque, ?int $userId = null): AsientoContable
    {
        $empresa = $cheque->empresa;
        if (! $empresa || $cheque->origen !== 'propio') {
            throw new \RuntimeException("Cheque #{$cheque->id}: no es un cheque propio válido para liquidar.");
        }
        $ordenesConCheque = OrdenPago::query()
            ->where('empresa_id', $cheque->empresa_id)
            ->where('estado', '!=', 'anulada')
            ->get(['cheque_id', 'detalle']);
        $tieneOrdenPago = $ordenesConCheque->contains(function (OrdenPago $orden) use ($cheque) {
            return (int) $orden->cheque_id === (int) $cheque->id
                || collect($orden->detalle['items'] ?? [])->contains(fn ($item) => (int) ($item['cheque_id'] ?? 0) === (int) $cheque->id);
        });
        if (! $tieneOrdenPago) {
            throw new \RuntimeException("Cheque #{$cheque->id}: no está asociado a una orden de pago contabilizada como cheque diferido.");
        }
        $banco = $cheque->banco_id ? Banco::query()->where('activo', true)->where('es_propio', true)->find($cheque->banco_id) : null;
        if (! $banco) {
            throw new \RuntimeException("Cheque #{$cheque->id}: debe tener asociado un banco propio antes de marcarlo pagado.");
        }

        $cuentaBanco = $this->cuentaBancoPorNombre($empresa, $banco->nombre);
        $cuentaDiferidos = $this->cuentaChequeDiferido($empresa, $cheque);

        return DB::transaction(function () use ($cheque, $empresa, $banco, $cuentaBanco, $cuentaDiferidos, $userId) {
            $existente = AsientoContable::query()
                ->where('referencia_tipo', 'cheque_liquidacion')
                ->where('referencia_id', $cheque->id)
                ->first();
            if ($existente) {
                return $existente;
            }

            $importe = round((float) $cheque->importe, 2);
            $fecha = $cheque->fecha_cobro?->toDateString() ?? now()->toDateString();
            $asiento = AsientoContable::query()->create([
                'empresa_id' => $empresa->id,
                'fecha' => $fecha,
                'moneda' => $cheque->moneda ?: 'ARS',
                'estado' => 'confirmado',
                'referencia_tipo' => 'cheque_liquidacion',
                'referencia_id' => $cheque->id,
                'descripcion' => 'Liquidación cheque propio '.($cheque->tipo === 'echeq' ? 'e-cheq ' : '').'#'.($cheque->numero ?: $cheque->id),
            ]);

            $this->addLinea($asiento, $cuentaDiferidos, null, $importe, 0, 'Cancelación de cheque diferido');
            $this->addLinea($asiento, $cuentaBanco, null, 0, $importe, 'Débito bancario cheque propio');

            MovimientoBancario::query()->firstOrCreate(
                ['referencia_tipo' => 'cheque_liquidacion', 'referencia_id' => $cheque->id],
                [
                    'empresa_id' => $empresa->id,
                    'banco_id' => $banco->id,
                    'fecha' => $fecha,
                    'tipo' => 'egreso',
                    'concepto' => 'Liquidación cheque propio #'.($cheque->numero ?: $cheque->id),
                    'importe' => $importe,
                    'moneda' => $cheque->moneda ?: 'ARS',
                    'contabilizado' => true,
                    'creado_por_user_id' => $userId,
                ]
            );

            return $asiento;
        });
    }

    private function cuentaChequeDiferido(Empresa $empresa, Cheque $cheque): CuentaContable
    {
        $banco = $cheque->banco_id ? Banco::query()->find($cheque->banco_id) : null;
        $nombreBanco = $banco?->nombre ?: (string) $cheque->banco;
        $tokensBanco = $this->tokensBanco($nombreBanco);

        $candidatas = CuentaContable::query()
            ->where('empresa_id', $empresa->id)
            ->where('tipo', 'pasivo')
            ->where('activo', true)
            ->where('contabilizable', true)
            ->where(function ($q) {
                $q->where('nombre', 'ilike', '%cheques diferidos%')
                    ->orWhere('nombre', 'ilike', '%cheque diferido%');
            })
            ->get(['id', 'codigo', 'codigo_completo', 'nombre']);

        $elegida = $candidatas->map(function (CuentaContable $cuenta) use ($tokensBanco) {
            $tokensCuenta = $this->tokensBanco($cuenta->nombre);

            return ['cuenta' => $cuenta, 'score' => count(array_intersect($tokensBanco, $tokensCuenta))];
        })->sortByDesc('score')->first();

        if (! $elegida || $elegida['score'] === 0) {
            throw new \RuntimeException("No se encontró cuenta de cheques diferidos para el banco '{$nombreBanco}' (empresa {$empresa->id}).");
        }

        return $elegida['cuenta'];
    }

    private function cuentaBancoPorNombre(Empresa $empresa, string $nombreBanco): CuentaContable
    {
        $tokensBanco = $this->tokensBanco($nombreBanco);
        $candidatas = CuentaContable::query()
            ->where('empresa_id', $empresa->id)
            ->where('tipo', 'activo')
            ->where('activo', true)
            ->where('contabilizable', true)
            ->where(function ($q) {
                $q->where('codigo_completo', 'like', '1.01.002%')
                    ->orWhere('codigo', 'like', '1.01.002%');
            })
            ->get(['id', 'codigo', 'codigo_completo', 'nombre']);

        $elegida = $candidatas->map(function (CuentaContable $cuenta) use ($tokensBanco) {
            $tokensCuenta = $this->tokensBanco($cuenta->nombre);

            return ['cuenta' => $cuenta, 'score' => count(array_intersect($tokensBanco, $tokensCuenta))];
        })->sortByDesc('score')->first();

        if (! $elegida || $elegida['score'] === 0) {
            throw new \RuntimeException("No se encontró cuenta contable bancaria para '{$nombreBanco}' (empresa {$empresa->id}).");
        }

        return $elegida['cuenta'];
    }

    private function tokensBanco(string $nombre): array
    {
        $normalizado = mb_strtolower(trim($nombre));
        $normalizado = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $normalizado) ?: $normalizado;
        $normalizado = preg_replace('/[^a-z0-9]+/', ' ', $normalizado) ?? '';
        $ignorar = ['banco', 'bancos', 'nuevo', 'nvo', 'cta', 'cte', 'cuenta', 'corriente', 'cheques', 'cheque', 'diferidos', 'diferido', 'no', 'corrientes', 'de', 'en', 'usd', 'dolares', 'especial'];

        return array_values(array_filter(explode(' ', trim($normalizado)), fn ($token) => $token !== '' && ! in_array($token, $ignorar, true)));
    }

    /**
     * Resuelve la cuenta contable del medio de pago de un egreso/ingreso.
     * Solo efectivo puede caer en caja_default; cheques/transferencias/tarjeta
     * deben tener su cuenta configurada (banco, echeq, cartera) o se lanza excepción.
     */
    private function cuentaMedioEgreso(Empresa $empresa, string $formaPago, ?Cheque $cheque = null)
    {
        $claveMedio = 'medio_pago.'.$formaPago;

        if ($formaPago === 'cheque') {
            if (($cheque?->tipo ?? null) === 'echeq') {
                $claveMedio = 'medio_pago.echeq';
            } elseif (($cheque?->origen ?? null) === 'tercero') {
                $claveMedio = 'medio_pago.cheque_tercero';
            } elseif (($cheque?->origen ?? null) === 'propio') {
                $claveMedio = 'medio_pago.cheque_propio';
            }
        }

        $cuentaMedio = $empresa->getCuentaContable($claveMedio);

        // Compat: si se resolvió un subtipo de cheque sin config, probar la clave genérica
        if (! $cuentaMedio && $claveMedio !== 'medio_pago.cheque' && str_starts_with($claveMedio, 'medio_pago.cheque')) {
            $cuentaMedio = $empresa->getCuentaContable('medio_pago.cheque');
        }

        if (! $cuentaMedio && $formaPago === 'efectivo') {
            $cuentaMedio = $empresa->getCuentaContable('caja_default');
        }

        if (! $cuentaMedio) {
            throw new \RuntimeException("Cuenta contable no configurada para medio de pago '{$formaPago}' (clave {$claveMedio}, empresa {$empresa->id}).");
        }

        return $cuentaMedio;
    }

    public function contabilizarGastoOperativo(GastoOperativo $gasto): AsientoContable
    {
        $empresa = $gasto->empresa;
        if ($gasto->forma_pago === 'cuenta_corriente' && $gasto->cuenta_pasivo_id) {
            $cuentaMedio = $gasto->cuentaPasivo ?? CuentaContable::find($gasto->cuenta_pasivo_id);
            if (! $cuentaMedio) {
                $cuentaMedio = $empresa->getCuentaContable('proveedores_default') ?? $empresa->getCuentaContable('caja_default');
            }
        } else {
            $cuentaMedio = $this->cuentaMedioEgreso($empresa, (string) $gasto->forma_pago, $gasto->cheque);
        }
        $categorias = $gasto->categorias;

        return DB::transaction(function () use ($gasto, $empresa, $cuentaMedio, $categorias) {
            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $gasto->fecha_pago ?: $gasto->fecha,
                'moneda' => $gasto->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'gasto_operativo',
                'referencia_id' => $gasto->id,
                'descripcion' => 'Gasto: '.($gasto->referencia ?: 'Egreso #'.$gasto->id),
            ]);

            $total = 0;
            foreach ($categorias as $cat) {
                $importe = (float) $cat->importe;
                $this->addLinea($asiento, $cat->cuentaContable, null, $importe, 0, 'Gasto: '.($cat->cuentaContable?->nombre ?? ''));
                $total += $importe;
            }

            $this->addLinea($asiento, $cuentaMedio, null, 0, $total, 'Pago via '.$gasto->forma_pago);

            return $asiento;
        });
    }

    public function contabilizarIngresoOperativo(IngresoOperativo $ingreso): AsientoContable
    {
        $empresa = $ingreso->empresa;
        $cuentaMedio = $this->cuentaMedioEgreso($empresa, (string) $ingreso->forma_pago);
        $categorias = $ingreso->categorias;

        return DB::transaction(function () use ($ingreso, $empresa, $cuentaMedio, $categorias) {
            $asiento = AsientoContable::create([
                'empresa_id' => $empresa->id,
                'fecha' => $ingreso->fecha_cobro ?: $ingreso->fecha,
                'moneda' => $ingreso->moneda,
                'estado' => 'confirmado',
                'referencia_tipo' => 'ingreso_operativo',
                'referencia_id' => $ingreso->id,
                'descripcion' => 'Ingreso: '.($ingreso->referencia ?: 'Ingreso #'.$ingreso->id),
            ]);

            $this->addLinea($asiento, $cuentaMedio, null, (float) $ingreso->importe, 0, 'Cobro via '.$ingreso->forma_pago);

            $total = 0;
            foreach ($categorias as $cat) {
                $importe = (float) $cat->importe;
                $this->addLinea($asiento, $cat->cuentaContable, null, 0, $importe, 'Ingreso: '.($cat->cuentaContable?->nombre ?? ''));
                $total += $importe;
            }

            return $asiento;
        });
    }

    private function addLinea(AsientoContable $asiento, $cuentaContable, $terceroCuenta = null, float $debe = 0, float $haber = 0, string $descripcion = '', ?int $bancoId = null): void
    {
        if (! $cuentaContable) {
            throw new \RuntimeException('Cuenta contable no configurada para contabilizar (asiento #'.$asiento->id.')');
        }

        AsientoLinea::create([
            'asiento_id' => $asiento->id,
            'cuenta_contable_id' => $cuentaContable->id,
            'tercero_cuenta_id' => $terceroCuenta?->id,
            'banco_id' => $bancoId,
            'debe' => $debe,
            'haber' => $haber,
            'descripcion' => $descripcion,
        ]);
    }
}
