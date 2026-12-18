<?php

namespace App\Http\Controllers\Operacion\Comprobantes;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Comprobante;
use App\Models\Contrarreembolso;
use App\Models\CtaCteMovimiento;
use App\Models\TerceroCuenta;
use App\Services\Arca\ArcaReceptorDocumentResolver;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use App\Services\Cobranzas\ContrarreembolsoService;
use App\Services\Contabilidad\ContabilizadorService;
use App\Services\Moneda\TipoCambioResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ComprobanteUpdateController extends Controller
{
    private const TIPOS_FACTURA_MANUAL = [
        '1' => ['tipo' => 'factura_a', 'arca' => 'FA', 'puede_pendiente' => true],
        '2' => ['tipo' => 'nota_debito_a', 'arca' => 'NDA', 'puede_pendiente' => false],
        '3' => ['tipo' => 'nota_credito_a', 'arca' => 'NCA', 'puede_pendiente' => false],
        '6' => ['tipo' => 'factura_b', 'arca' => 'FB', 'puede_pendiente' => true],
        '7' => ['tipo' => 'nota_debito_b', 'arca' => 'NDB', 'puede_pendiente' => false],
        '8' => ['tipo' => 'nota_credito_b', 'arca' => 'NCB', 'puede_pendiente' => false],
        '11' => ['tipo' => 'factura_c', 'arca' => 'FC', 'puede_pendiente' => true],
        '12' => ['tipo' => 'nota_debito_c', 'arca' => 'NDC', 'puede_pendiente' => false],
        '13' => ['tipo' => 'nota_credito_c', 'arca' => 'NCC', 'puede_pendiente' => false],
        '19' => ['tipo' => 'factura_e', 'arca' => 'FE', 'puede_pendiente' => false],
        '20' => ['tipo' => 'nota_debito_e', 'arca' => 'NDE', 'puede_pendiente' => false],
        '21' => ['tipo' => 'nota_credito_e', 'arca' => 'NCE', 'puede_pendiente' => false],
        '34' => ['tipo' => 'factura_m', 'arca' => 'FM', 'puede_pendiente' => false],
        '35' => ['tipo' => 'nota_debito_m', 'arca' => 'NDM', 'puede_pendiente' => false],
        '36' => ['tipo' => 'nota_credito_m', 'arca' => 'NCM', 'puede_pendiente' => false],
        '51' => ['tipo' => 'factura_m', 'arca' => 'FM', 'puede_pendiente' => false],
        '52' => ['tipo' => 'nota_debito_m', 'arca' => 'NDM', 'puede_pendiente' => false],
        '53' => ['tipo' => 'nota_credito_m', 'arca' => 'NCM', 'puede_pendiente' => false],
        '201' => ['tipo' => 'factura_credito_a', 'arca' => 'FCA', 'puede_pendiente' => true],
        '202' => ['tipo' => 'nota_debito_a', 'arca' => 'NDA', 'puede_pendiente' => false],
        '203' => ['tipo' => 'nota_credito_a', 'arca' => 'NCA', 'puede_pendiente' => false],
        '206' => ['tipo' => 'factura_credito_b', 'arca' => 'FCB', 'puede_pendiente' => true],
        '207' => ['tipo' => 'nota_debito_b', 'arca' => 'NDB', 'puede_pendiente' => false],
        '208' => ['tipo' => 'nota_credito_b', 'arca' => 'NCB', 'puede_pendiente' => false],
        '211' => ['tipo' => 'factura_credito_c', 'arca' => 'FCC', 'puede_pendiente' => true],
        '212' => ['tipo' => 'nota_debito_c', 'arca' => 'NDC', 'puede_pendiente' => false],
        '213' => ['tipo' => 'nota_credito_c', 'arca' => 'NCC', 'puede_pendiente' => false],
    ];

    public function __invoke(
        Request $request,
        Comprobante $comprobante,
        TipoCambioResolver $tipoCambioResolver,
        ContabilizadorService $contabilizador,
        ArcaTipoComprobanteResolver $arcaTipos,
        ArcaReceptorDocumentResolver $receptorDocumentResolver,
        ContrarreembolsoService $contrarreembolso
    ): RedirectResponse {
        abort_unless((int) $comprobante->empresa_id === (int) ($request->user()->current_empresa_id ?: 0), 404);

        if ($this->esCargaDirectaPendiente($comprobante)) {
            return $this->actualizarCargaDirectaPendiente(
                $request,
                $comprobante,
                $tipoCambioResolver,
                $contabilizador,
                $arcaTipos,
                $receptorDocumentResolver,
                $contrarreembolso,
            );
        }

        if ($this->esFacturaManual($comprobante)) {
            return $this->actualizarFacturaManual($request, $comprobante, $tipoCambioResolver, $contabilizador);
        }

        if ($comprobante->arca_resultado !== 'importado') {
            return back()->with('error', 'Solo se puede editar el cliente de comprobantes importados, no los emitidos por el sistema.');
        }

        $data = $request->validate([
            'facturar_cuenta_id' => ['nullable', 'integer', 'exists:tercero_cuentas,id'],
        ]);

        $nuevaCuenta = $data['facturar_cuenta_id']
            ? TerceroCuenta::query()->findOrFail((int) $data['facturar_cuenta_id'])
            : null;

        if ($nuevaCuenta && (int) $nuevaCuenta->empresa_id !== (int) $comprobante->empresa_id) {
            return back()->with('error', 'La cuenta seleccionada no pertenece a esta empresa.');
        }

        $viejaCuentaId = $comprobante->facturar_cuenta_id;

        DB::transaction(function () use ($request, $comprobante, $nuevaCuenta, $viejaCuentaId) {
            $comprobante->update([
                'facturar_cuenta_id' => $nuevaCuenta?->id,
                'entrega_cuenta_id' => $nuevaCuenta?->id,
            ]);

            CtaCteMovimiento::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $comprobante->id)
                ->where('tercero_cuenta_id', $viejaCuentaId)
                ->update(['tercero_cuenta_id' => $nuevaCuenta?->id]);

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.cuenta_actualizada',
                'subject_type' => Comprobante::class,
                'subject_id' => $comprobante->id,
                'context' => [
                    'vieja_cuenta_id' => $viejaCuentaId,
                    'nueva_cuenta_id' => $nuevaCuenta?->id,
                    'motivo' => $request->input('motivo', ''),
                ],
            ]);
        });

        $nombre = $nuevaCuenta?->tercero?->razon_social ?? 'Sin cliente';

        return back()->with('success', "Comprobante actualizado: cliente asignado a {$nombre}.");
    }

    private function actualizarCargaDirectaPendiente(
        Request $request,
        Comprobante $comprobante,
        TipoCambioResolver $tipoCambioResolver,
        ContabilizadorService $contabilizador,
        ArcaTipoComprobanteResolver $arcaTipos,
        ArcaReceptorDocumentResolver $receptorDocumentResolver,
        ContrarreembolsoService $contrarreembolso,
    ): RedirectResponse {
        $data = $request->validate([
            'origen_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'destino_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'facturar_a_destino' => ['required', 'boolean'],
            'fecha_emision' => ['required', 'date'],
            'moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'tipo_arca' => ['required', 'string', 'in:1,6,11,201,206,211'],
            'iva_porcentaje' => ['required', 'numeric', 'min:0', 'max:100'],
            'tributos_total' => ['nullable', 'numeric', 'min:0'],
            'disponible_para_hoja_ruta' => ['nullable', 'boolean'],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.pedido_id' => ['required', 'integer', 'distinct'],
            'items.*.descripcion' => ['nullable', 'string', 'max:500'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
            'items.*.tipo' => ['required', 'in:bultos,palets'],
            'items.*.valor_declarado' => ['required', 'numeric', 'min:0'],
            'items.*.importe' => ['required', 'numeric', 'min:0'],
            'items.*.cobrar_seguro' => ['required', 'boolean'],
            'items.*.seguro' => ['nullable', 'numeric', 'min:0'],
            'items.*.cobrar_cr' => ['required', 'boolean'],
            'items.*.cr' => ['nullable', 'numeric', 'min:0'],
            'items.*.remito' => ['nullable', 'string', 'max:100'],
        ]);

        $pedidos = $comprobante->pedidos()->orderBy('pedidos.id')->get();
        $pedidoIds = $pedidos->pluck('id')->map(fn ($id) => (int) $id)->values();
        $pedidoIdsEnviados = collect($data['items'])->pluck('pedido_id')->map(fn ($id) => (int) $id)->values();
        if ($pedidoIds->count() !== $pedidoIdsEnviados->count() || $pedidoIds->sort()->values()->all() !== $pedidoIdsEnviados->sort()->values()->all()) {
            return back()->withErrors(['items' => 'La lista de envíos de esta factura cambió. Recargá la página antes de editarla.'])->withInput();
        }

        $cuentaOrigen = TerceroCuenta::query()->where('empresa_id', $comprobante->empresa_id)->with('tercero')->findOrFail($data['origen_cuenta_id']);
        $cuentaDestino = TerceroCuenta::query()->where('empresa_id', $comprobante->empresa_id)->with('tercero')->findOrFail($data['destino_cuenta_id']);
        $cuentaBaseFacturacion = $data['facturar_a_destino'] ? $cuentaDestino : $cuentaOrigen;
        $cuentaFacturacion = TerceroCuenta::query()
            ->where('empresa_id', $comprobante->empresa_id)
            ->where('tercero_id', $cuentaBaseFacturacion->tercero_id)
            ->with('tercero')
            ->first();
        if (! $cuentaFacturacion) {
            return back()->withErrors(['facturar_a_destino' => 'El cliente seleccionado no tiene cuenta en la empresa facturadora.'])->withInput();
        }

        $tipoArca = self::TIPOS_FACTURA_MANUAL[$data['tipo_arca']] ?? null;
        if (! $tipoArca || ! $tipoArca['puede_pendiente'] || ! str_starts_with($tipoArca['tipo'], 'factura')) {
            return back()->withErrors(['tipo_arca' => 'Seleccioná un tipo de factura que pueda autorizarse con ARCA.'])->withInput();
        }

        $items = collect($data['items'])->map(function (array $item): array {
            $cobrarSeguro = (bool) $item['cobrar_seguro'];
            $cobrarCr = (bool) $item['cobrar_cr'];

            return [
                'pedido_id' => (int) $item['pedido_id'],
                'descripcion' => trim((string) ($item['descripcion'] ?? '')),
                'cantidad' => (int) $item['cantidad'],
                'tipo' => $item['tipo'],
                'valor_declarado' => round((float) $item['valor_declarado'], 2),
                'importe' => round((float) $item['importe'], 2),
                'cobrar_seguro' => $cobrarSeguro,
                'seguro' => $cobrarSeguro ? round((float) ($item['seguro'] ?? 0), 2) : 0.0,
                'cobrar_cr' => $cobrarCr,
                'cr' => $cobrarCr ? round((float) ($item['cr'] ?? 0), 2) : 0.0,
                'remito' => trim((string) ($item['remito'] ?? '')),
            ];
        })->values();

        $empresa = $comprobante->empresa;
        $ivaPorcentaje = $empresa?->factura_sin_iva ? 0.0 : ((float) $data['iva_porcentaje'] / 100);
        $totalImporte = round((float) $items->sum('importe'), 2);
        $totalSeguro = round((float) $items->sum('seguro'), 2);
        $totalCr = round((float) $items->sum('cr'), 2);
        $subtotal = round($totalImporte + $totalSeguro, 2);
        $iva = round($subtotal * $ivaPorcentaje, 2);
        $tributos = round((float) ($data['tributos_total'] ?? 0), 2);
        $total = round($subtotal + $iva + $tributos, 2);
        if ($total <= 0) {
            return back()->withErrors(['items' => 'El total de la factura debe ser mayor que cero.'])->withInput();
        }

        $opcionesArca = collect($arcaTipos->opcionesFactura(
            $empresa?->condicion_iva,
            $cuentaFacturacion->tercero?->condicion_iva,
            $total,
            $cuentaFacturacion->tercero?->cuit,
        ))->pluck('code')->all();
        if (! in_array($tipoArca['arca'], $opcionesArca, true)) {
            return back()->withErrors(['tipo_arca' => 'El tipo ARCA seleccionado no está permitido para la condición IVA del cliente.'])->withInput();
        }

        try {
            $receptorDocumentResolver->resolve($cuentaFacturacion->tercero?->condicion_iva, $cuentaFacturacion->tercero?->cuit);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['facturar_a_destino' => $exception->getMessage()])->withInput();
        }

        $cotizacion = $data['moneda'] === 'ARS'
            ? ['tasa_ars' => 1]
            : $tipoCambioResolver->resolver($empresa, $data['moneda'], $data['fecha_emision']);
        $detalle = (array) ($comprobante->detalle_facturacion ?? []);
        $detalle['carga_directa'] = true;
        unset($detalle['manual']);
        $detalle['facturar_a_destino'] = (bool) $data['facturar_a_destino'];
        $detalle['origen_cuenta_id'] = (int) $cuentaOrigen->id;
        $detalle['destino_cuenta_id'] = (int) $cuentaDestino->id;
        $detalle['arca_tipo_solicitado'] = $data['tipo_arca'];
        $detalle['observacion'] = $data['observacion'] ?? null;
        $detalle['disponible_para_hoja_ruta_solicitada'] = (bool) ($data['disponible_para_hoja_ruta'] ?? false);
        $detalle['items'] = $items->map(fn (array $item) => collect($item)->except('pedido_id')->all())->all();
        $detalle['calculo'] = array_merge((array) ($detalle['calculo'] ?? []), [
            'moneda' => $data['moneda'],
            'iva_pct' => $ivaPorcentaje,
            'total_importe' => $totalImporte,
            'total_seguro' => $totalSeguro,
            'total_cr' => $totalCr,
            'subtotal_gravado' => $subtotal,
            'iva' => $iva,
            'tributos_total' => $tributos,
            'total' => $total,
            'cotizacion' => $cotizacion,
        ]);

        DB::transaction(function () use (
            $request,
            $comprobante,
            $cuentaOrigen,
            $cuentaDestino,
            $cuentaFacturacion,
            $data,
            $tipoArca,
            $items,
            $detalle,
            $cotizacion,
            $subtotal,
            $iva,
            $tributos,
            $total,
            $contabilizador,
            $contrarreembolso,
        ): void {
            $documento = Comprobante::query()->whereKey($comprobante->id)->lockForUpdate()->firstOrFail();
            if (! $this->esCargaDirectaPendiente($documento)) {
                throw ValidationException::withMessages([
                    'comprobante' => 'La factura ya no está pendiente de autorización ARCA y no se puede modificar.',
                ]);
            }

            if (DB::table('recibo_aplicaciones')->where('comprobante_id', $documento->id)->exists()
                || DB::table('pre_recibo_aplicaciones')->where('comprobante_id', $documento->id)->exists()
                || DB::table('hoja_ruta_items')->where('comprobante_id', $documento->id)->exists()) {
                throw ValidationException::withMessages([
                    'comprobante' => 'No se puede modificar: la factura ya tiene pagos o está incluida en una hoja de ruta.',
                ]);
            }

            $pedidos = $documento->pedidos()->orderBy('pedidos.id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $item) {
                $pedido = $pedidos->get($item['pedido_id']);
                if (! $pedido) {
                    throw ValidationException::withMessages([
                        'items' => 'No se encontró uno de los pedidos asociados a la factura.',
                    ]);
                }

                $pedido->update([
                    'remitente_tercero_id' => $cuentaOrigen->tercero_id,
                    'destinatario_tercero_id' => $cuentaDestino->tercero_id,
                    'remitente_cuenta_id' => $cuentaOrigen->id,
                    'destinatario_cuenta_id' => $cuentaDestino->id,
                    'paga' => $data['facturar_a_destino'] ? 'destino' : 'origen',
                    'remito_numero' => $item['remito'],
                    'bultos' => $item['tipo'] === 'bultos' ? $item['cantidad'] : 0,
                    'palets' => $item['tipo'] === 'palets' ? $item['cantidad'] : 0,
                    'valor_declarado' => $item['valor_declarado'],
                    'cr_importe' => $item['cr'] > 0 ? $item['cr'] : null,
                    'observacion' => $item['descripcion'] ?: null,
                    'estado' => 'facturado',
                    'recepcion_estado' => 'correcto',
                ]);
            }

            $documento->update([
                'facturar_cuenta_id' => $cuentaFacturacion->id,
                'entrega_cuenta_id' => $cuentaDestino->id,
                'tipo' => 'factura_interna',
                'estado' => 'emitida',
                'moneda' => $data['moneda'],
                'total' => $total,
                'subtotal' => $subtotal,
                'iva_total' => $iva,
                'tributos_total' => $tributos,
                'fecha_emision' => $data['fecha_emision'],
                'requiere_autorizacion_arca' => true,
                'arca_tipo_cbte' => null,
                'arca_numero' => null,
                'arca_cae' => null,
                'arca_cae_vto' => null,
                'arca_resultado' => null,
                'arca_error' => null,
                'arca_request_id' => null,
                'detalle_facturacion' => $detalle,
            ]);

            $movimientos = CtaCteMovimiento::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $documento->id)
                ->get();
            if ($movimientos->isEmpty()) {
                CtaCteMovimiento::query()->create([
                    'empresa_id' => $documento->empresa_id,
                    'tercero_cuenta_id' => $cuentaFacturacion->id,
                    'fecha' => $data['fecha_emision'],
                    'tipo' => 'factura',
                    'moneda' => $data['moneda'],
                    'cotizacion_ars' => $cotizacion['tasa_ars'],
                    'importe_signed' => $total,
                    'referencia_tipo' => 'comprobante',
                    'referencia_id' => $documento->id,
                    'observacion' => 'Carga directa #'.$documento->id,
                ]);
            } else {
                foreach ($movimientos as $movimiento) {
                    $movimiento->update([
                        'empresa_id' => $documento->empresa_id,
                        'tercero_cuenta_id' => $cuentaFacturacion->id,
                        'fecha' => $data['fecha_emision'],
                        'tipo' => 'factura',
                        'moneda' => $data['moneda'],
                        'cotizacion_ars' => $cotizacion['tasa_ars'],
                        'importe_signed' => $total,
                        'observacion' => 'Carga directa #'.$documento->id,
                    ]);
                }
            }

            $pedidoIds = $pedidos->keys();
            $idsConContrarreembolso = $items->filter(fn (array $item) => $item['cr'] > 0)->pluck('pedido_id');
            $contrarreembolsosAEliminar = Contrarreembolso::query()
                ->whereIn('pedido_id', $pedidoIds)
                ->whereNotIn('pedido_id', $idsConContrarreembolso)
                ->lockForUpdate()
                ->get();
            if ($contrarreembolsosAEliminar->contains(fn (Contrarreembolso $contra) => $contra->cobros()->exists() || $contra->aplicaciones()->exists())) {
                throw ValidationException::withMessages([
                    'items' => 'No se puede quitar el contrarreembolso de un pedido que ya tiene cobros o liquidaciones.',
                ]);
            }
            $contrarreembolsosAEliminar->each->delete();
            $contrarreembolso->sincronizarDesdeComprobante($documento->fresh(['pedidos']));

            AsientoContable::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $documento->id)
                ->get()
                ->each(function (AsientoContable $asiento): void {
                    $asiento->lineas()->delete();
                    $asiento->delete();
                });
            $contabilizador->contabilizarVenta($documento->fresh(['empresa', 'facturarCuenta']));

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.carga_directa_pendiente_arca_actualizada',
                'subject_type' => Comprobante::class,
                'subject_id' => $documento->id,
                'context' => [
                    'total' => $total,
                    'tipo_arca' => $tipoArca['arca'],
                    'items_count' => $items->count(),
                    'facturar_cuenta_id' => $cuentaFacturacion->id,
                    'entrega_cuenta_id' => $cuentaDestino->id,
                ],
            ]);
        });

        return back()->with('success', 'Datos actualizados. La factura quedó pendiente para volver a enviarla a ARCA.');
    }

    private function esCargaDirectaPendiente(Comprobante $comprobante): bool
    {
        return (string) $comprobante->tipo === 'factura_interna'
            && $comprobante->estado === 'emitida'
            && (bool) data_get($comprobante->detalle_facturacion, 'carga_directa')
            && (bool) $comprobante->requiere_autorizacion_arca
            && ! $comprobante->arca_cae
            && strtoupper((string) $comprobante->arca_resultado) !== 'A';
    }

    private function actualizarFacturaManual(
        Request $request,
        Comprobante $comprobante,
        TipoCambioResolver $tipoCambioResolver,
        ContabilizadorService $contabilizador
    ): RedirectResponse {
        $data = $request->validate([
            'facturar_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'entrega_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'fecha_emision' => ['required', 'date'],
            'moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'tipo_arca' => ['nullable', 'string', 'in:nota_credito_manual,nota_debito_manual,'.implode(',', array_keys(self::TIPOS_FACTURA_MANUAL))],
            'total' => ['required', 'numeric', 'gt:0'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'iva_total' => ['nullable', 'numeric', 'min:0'],
            'tributos_total' => ['nullable', 'numeric', 'min:0'],
            'discrimina' => ['nullable', 'boolean'],
            'disponible_para_hoja_ruta' => ['nullable', 'boolean'],
            'arca_punto_venta' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'arca_numero' => ['nullable', 'integer', 'min:1'],
            'arca_cae' => ['nullable', 'string', 'max:20'],
            'arca_cae_vto' => ['nullable', 'date'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $cuenta = TerceroCuenta::query()->where('empresa_id', $comprobante->empresa_id)->findOrFail($data['facturar_cuenta_id']);
        $cuentaEntrega = TerceroCuenta::query()->where('empresa_id', $comprobante->empresa_id)->findOrFail($data['entrega_cuenta_id']);
        $tipoArcaSeleccionado = (string) ($data['tipo_arca'] ?? '');
        $tipoArca = self::TIPOS_FACTURA_MANUAL[$tipoArcaSeleccionado] ?? null;
        $esNotaCreditoManual = $tipoArcaSeleccionado === 'nota_credito_manual';
        $esNotaDebitoManual = $tipoArcaSeleccionado === 'nota_debito_manual';
        $tieneCae = trim((string) ($data['arca_cae'] ?? '')) !== '';

        if ($tieneCae && (! $tipoArca || $esNotaCreditoManual || $esNotaDebitoManual)) {
            return back()->withErrors(['tipo_arca' => 'Seleccioná el tipo ARCA que corresponda al CAE.'])->withInput();
        }
        $esNotaCreditoArca = str_starts_with((string) ($tipoArca['tipo'] ?? ''), 'nota_credito');
        $esNotaDebitoArca = str_starts_with((string) ($tipoArca['tipo'] ?? ''), 'nota_debito');
        if (! $tieneCae && ($esNotaCreditoArca || $esNotaDebitoArca)) {
            return back()->withErrors(['arca_cae' => 'Las notas ARCA requieren CAE; si no tienen CAE, elegí el tipo manual.'])->withInput();
        }
        if (! $tieneCae && $tipoArca && ! $tipoArca['puede_pendiente']) {
            return back()->withErrors(['arca_cae' => 'Este tipo de factura requiere que cargues el CAE.'])->withInput();
        }

        $requiereAutorizacionArca = ! $esNotaCreditoManual && ! $tieneCae && (bool) ($tipoArca['puede_pendiente'] ?? false);
        $tipo = $esNotaCreditoManual
            ? 'nota_credito_manual'
            : ($esNotaDebitoManual
                ? 'nota_debito_manual'
                : ($requiereAutorizacionArca ? 'factura_interna' : ($tipoArca['tipo'] ?? 'factura_manual')));
        $esNotaCredito = $esNotaCreditoManual || $esNotaCreditoArca;
        $esNotaDebito = $esNotaDebitoManual || $esNotaDebitoArca;
        $arcaTipoCbte = $tieneCae ? $tipoArca['arca'] : null;
        $discrimina = (bool) ($data['discrimina'] ?? false);
        $subtotalComprobante = $discrimina
            ? (float) ($data['subtotal'] ?? $data['total'])
            : abs((float) $data['total']);
        $ivaComprobante = $discrimina ? (float) ($data['iva_total'] ?? 0) : 0.0;
        $disponibleHojaRuta = ! $esNotaCredito && ! $esNotaDebito && (bool) ($data['disponible_para_hoja_ruta'] ?? false);
        $cotizacion = ['tasa_ars' => 1];
        if ($requiereAutorizacionArca && $data['moneda'] !== 'ARS') {
            $cotizacion = $tipoCambioResolver->resolver($comprobante->empresa, $data['moneda'], $data['fecha_emision']);
        }

        $detalle = $comprobante->detalle_facturacion ?? [];
        $detalle['manual'] = true;
        $detalle['observacion'] = $data['observacion'] ?? null;
        $detalle['discrimina'] = $discrimina;
        $detalle['nota_credito_manual'] = $esNotaCreditoManual;
        $detalle['nota_debito_manual'] = $esNotaDebitoManual;
        $detalle['motivo_nota_credito'] = $esNotaCredito
            ? ($data['observacion'] ?: 'Nota de crédito')
            : null;
        $detalle['motivo_nota_debito'] = $esNotaDebito
            ? ($data['observacion'] ?: 'Nota de débito')
            : null;
        $detalle['arca_tipo_solicitado'] = $tipoArcaSeleccionado ?: null;
        $detalle['disponible_para_hoja_ruta_solicitada'] = $disponibleHojaRuta;
        $detalle['calculo'] = array_merge((array) ($detalle['calculo'] ?? []), [
            'total' => (float) $data['total'],
            'moneda' => $data['moneda'],
            'subtotal_gravado' => $subtotalComprobante,
            'iva' => $ivaComprobante,
            'tributos_total' => (float) ($data['tributos_total'] ?? 0),
        ]);
        if ($requiereAutorizacionArca) {
            $detalle['calculo']['cotizacion'] = $cotizacion;
        }

        $valoresAnteriores = [
            'facturar_cuenta_id' => $comprobante->facturar_cuenta_id,
            'entrega_cuenta_id' => $comprobante->entrega_cuenta_id,
            'tipo' => $comprobante->tipo,
            'moneda' => $comprobante->moneda,
            'total' => $comprobante->total,
            'subtotal' => $comprobante->subtotal,
            'iva_total' => $comprobante->iva_total,
            'tributos_total' => $comprobante->tributos_total,
            'fecha_emision' => $comprobante->fecha_emision?->toDateString(),
        ];

        DB::transaction(function () use (
            $request,
            $comprobante,
            $cuenta,
            $cuentaEntrega,
            $data,
            $tipo,
            $tipoArcaSeleccionado,
            $esNotaCredito,
            $esNotaDebito,
            $arcaTipoCbte,
            $requiereAutorizacionArca,
            $discrimina,
            $disponibleHojaRuta,
            $cotizacion,
            $detalle,
            $valoresAnteriores,
            $contabilizador
        ) {
            $comprobante->update([
                'facturar_cuenta_id' => $cuenta->id,
                'entrega_cuenta_id' => $cuentaEntrega->id,
                'tipo' => $tipo,
                'moneda' => $data['moneda'],
                'total' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
                'subtotal' => $subtotalComprobante,
                'iva_total' => $ivaComprobante,
                'tributos_total' => (float) ($data['tributos_total'] ?? 0),
                'fecha_emision' => $data['fecha_emision'],
                'disponible_para_hoja_ruta' => $disponibleHojaRuta,
                'requiere_autorizacion_arca' => $requiereAutorizacionArca,
                'arca_punto_venta' => $data['arca_punto_venta'] ?? null,
                'arca_tipo_cbte' => $arcaTipoCbte,
                'arca_numero' => $data['arca_numero'] ?? null,
                'arca_cae' => $data['arca_cae'] ?? null,
                'arca_cae_vto' => $data['arca_cae_vto'] ?? null,
                'arca_resultado' => null,
                'arca_error' => null,
                'arca_request_id' => null,
                'detalle_facturacion' => $detalle,
                'motivo' => $esNotaCredito || $esNotaDebito
                    ? ($data['observacion'] ?: ($esNotaCredito ? 'Nota de crédito' : 'Nota de débito'))
                    : $comprobante->motivo,
            ]);

            $movimiento = CtaCteMovimiento::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $comprobante->id);
            $valoresMovimiento = [
                'empresa_id' => $comprobante->empresa_id,
                'tercero_cuenta_id' => $cuenta->id,
                'fecha' => $data['fecha_emision'],
                'tipo' => $esNotaCredito ? 'nota_credito' : ($esNotaDebito ? 'nota_debito' : 'factura'),
                'moneda' => $data['moneda'],
                'cotizacion_ars' => $cotizacion['tasa_ars'] ?? 1,
                'importe_signed' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
                'observacion' => $esNotaCredito || $esNotaDebito
                    ? ($data['observacion'] ?: ($esNotaCredito ? 'Nota de crédito' : 'Nota de débito'))
                    : 'Carga manual #'.$comprobante->id,
            ];
            if ($movimiento->exists()) {
                $movimiento->update($valoresMovimiento);
            } else {
                CtaCteMovimiento::query()->create($valoresMovimiento + [
                    'referencia_tipo' => 'comprobante',
                    'referencia_id' => $comprobante->id,
                ]);
            }

            $asientos = AsientoContable::query()
                ->where('referencia_tipo', 'comprobante')
                ->where('referencia_id', $comprobante->id)
                ->get();
            foreach ($asientos as $asiento) {
                $asiento->lineas()->delete();
                $asiento->delete();
            }
            $comprobanteActualizado = $comprobante->fresh(['empresa', 'facturarCuenta']);
            if ($esNotaCredito) {
                $contabilizador->contabilizarNotaCredito($comprobanteActualizado);
            } else {
                $contabilizador->contabilizarVenta($comprobanteActualizado);
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'comprobante.factura_manual_actualizada',
                'subject_type' => Comprobante::class,
                'subject_id' => $comprobante->id,
                'context' => [
                    'anterior' => $valoresAnteriores,
                    'nuevo' => [
                        'facturar_cuenta_id' => $cuenta->id,
                        'entrega_cuenta_id' => $cuentaEntrega->id,
                        'tipo' => $tipo,
                        'tipo_arca' => $tipoArcaSeleccionado,
                        'moneda' => $data['moneda'],
                        'total' => $esNotaCredito ? -abs((float) $data['total']) : abs((float) $data['total']),
                        'subtotal' => $data['subtotal'] ?? null,
                        'iva_total' => $data['iva_total'] ?? null,
                        'tributos_total' => $data['tributos_total'] ?? 0,
                        'fecha_emision' => $data['fecha_emision'],
                    ],
                ],
            ]);
        });

        return back()->with('success', 'Factura manual actualizada.');
    }

    private function esFacturaManual(Comprobante $comprobante): bool
    {
        return ! $comprobante->arca_cae
            && strtoupper((string) $comprobante->arca_resultado) !== 'A'
            && (bool) data_get($comprobante->detalle_facturacion, 'manual')
            && (str_starts_with((string) $comprobante->tipo, 'factura')
                || in_array((string) $comprobante->tipo, [
                    'nota_credito_manual', 'nota_credito_a', 'nota_credito_b', 'nota_credito_c', 'nota_credito_e', 'nota_credito_m',
                    'nota_debito_manual', 'nota_debito_a', 'nota_debito_b', 'nota_debito_c', 'nota_debito_e', 'nota_debito_m',
                ], true));
    }
}
