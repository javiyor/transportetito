<?php

namespace App\Http\Controllers\Cobranzas;

use App\Http\Controllers\Controller;
use App\Mail\ReciboConfirmadoMail;
use App\Models\Banco;
use App\Models\Cheque;
use App\Models\Comprobante;
use App\Models\CtaCteMovimiento;
use App\Models\MovimientoBancario;
use App\Models\Recibo;
use App\Models\ReciboAplicacion;
use App\Models\ReciboItem;
use App\Models\TerceroCuenta;
use App\Services\Cobranzas\CuentaCorrienteAccess;
use App\Services\Contabilidad\ContabilizadorService;
use App\Services\Mail\CompanyEmailRecipients;
use App\Services\Moneda\TipoCambioResolver;
use App\Services\Navigation\SafeInternalReturnUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CuentaCorrienteReciboStoreController extends Controller
{
    public function __construct(
        private ContabilizadorService $contabilizador
    ) {}

    public function __invoke(Request $request, TerceroCuenta $cuenta, CuentaCorrienteAccess $access, TipoCambioResolver $tipoCambioResolver, CompanyEmailRecipients $emailRecipients, SafeInternalReturnUrl $returnUrl): RedirectResponse
    {
        abort_unless($access->puedeAcceder($request->user(), $cuenta), 404);

        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'comprobante_ids' => ['nullable', 'array'],
            'comprobante_ids.*' => ['integer', 'distinct', 'exists:comprobantes,id'],
            'send_email' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medio' => ['required', 'string', 'max:64', Rule::notIn(['cheque_propio'])],
            'items.*.moneda' => ['required', 'in:ARS,USD,EUR,BRL'],
            'items.*.importe' => ['required', 'numeric', 'gt:0'],
            'items.*.banco_id' => ['nullable', 'integer', 'exists:bancos,id'],
            'items.*.detalle' => ['nullable', 'string', 'max:500'],
            'items.*.cheque_tipo' => ['nullable', 'required_if:items.*.medio,cheque_tercero', 'in:fisico,echeq'],
            'items.*.cheque_numero' => ['nullable', 'string', 'max:64'],
            'items.*.cheque_banco' => ['nullable', 'string', 'max:255'],
            'items.*.cheque_fecha_vencimiento' => ['nullable', 'date'],
            'items.*.cheque_titular' => ['nullable', 'string', 'max:255'],
            'retenciones' => ['nullable', 'array'],
            'retenciones.iibb' => ['nullable', 'array'],
            'retenciones.iibb.descripcion' => ['nullable', 'string', 'max:255'],
            'retenciones.iibb.importe' => ['nullable', 'numeric', 'min:0'],
            'retenciones.iva' => ['nullable', 'array'],
            'retenciones.iva.descripcion' => ['nullable', 'string', 'max:255'],
            'retenciones.iva.importe' => ['nullable', 'numeric', 'min:0'],
            'retenciones.ganancias' => ['nullable', 'array'],
            'retenciones.ganancias.descripcion' => ['nullable', 'string', 'max:255'],
            'retenciones.ganancias.importe' => ['nullable', 'numeric', 'min:0'],
        ]);

        $chequesRegistrados = [];
        foreach ($data['items'] as $index => $item) {
            if (($item['medio'] ?? null) !== 'cheque_tercero') {
                continue;
            }

            $numero = preg_replace('/\s+/u', '', trim((string) ($item['cheque_numero'] ?? '')));
            if ($numero === '') {
                continue;
            }

            $clave = implode('|', [
                mb_strtolower(trim((string) ($item['cheque_tipo'] ?? ''))),
                mb_strtolower($numero),
                mb_strtolower(trim((string) ($item['cheque_banco'] ?? ''))),
            ]);

            if (isset($chequesRegistrados[$clave])) {
                throw ValidationException::withMessages([
                    "items.{$index}.cheque_numero" => 'Este cheque está repetido en otro medio de pago del recibo.',
                ]);
            }

            $chequesRegistrados[$clave] = true;
        }

        foreach ($data['items'] as $index => $item) {
            if (($item['medio'] ?? null) !== 'transferencia') {
                continue;
            }

            if (empty($item['banco_id']) || ! Banco::query()
                ->where('activo', true)
                ->where('es_propio', true)
                ->whereKey($item['banco_id'])
                ->exists()) {
                throw ValidationException::withMessages([
                    "items.{$index}.banco_id" => 'Seleccioná la cuenta bancaria propia donde ingresó la transferencia.',
                ]);
            }
        }

        $empresa = $cuenta->empresa()->firstOrFail();
        $empresaReciboId = (int) $cuenta->empresa_id;
        $comprobantesSeleccionados = collect();
        if (! empty($data['comprobante_ids'])) {
            $comprobantesSeleccionados = Comprobante::query()
                ->whereIn('id', $data['comprobante_ids'])
                ->get(['id', 'empresa_id', 'facturar_cuenta_id', 'total']);
            if ($comprobantesSeleccionados->count() !== count($data['comprobante_ids'])) {
                throw ValidationException::withMessages(['comprobante_ids' => 'No se encontraron todos los comprobantes seleccionados.']);
            }
            foreach ($comprobantesSeleccionados as $comprobante) {
                if ((int) $comprobante->facturar_cuenta_id !== (int) $cuenta->id
                    || (int) $comprobante->empresa_id !== $empresaReciboId) {
                    throw ValidationException::withMessages([
                        'comprobante_ids' => 'Cada recibo debe corresponder a facturas emitidas por una sola empresa. Abrí la cuenta de esa empresa para emitir su recibo.',
                    ]);
                }
            }
        }
        $empresaCotizacion = $empresa;
        $cotizacion = $tipoCambioResolver->resolver($empresaCotizacion, $data['moneda'], $data['fecha']);

        $total = collect($data['items'])->sum(fn ($i) => (float) $i['importe']);
        $retencionesSum = 0;
        if (! empty($data['retenciones'])) {
            foreach (['iibb', 'iva', 'ganancias'] as $k) {
                $retencionesSum += (float) ($data['retenciones'][$k]['importe'] ?? 0);
            }
        }
        $totalAplicar = $total + $retencionesSum;

        $empresaRecibo = $empresaCotizacion;

        $maxInterno = Recibo::query()->where('empresa_id', $empresaReciboId)->max('numero_interno') ?? 0;

        $recibo = Recibo::query()->create([
            'empresa_id' => $empresaReciboId,
            'deposito_id' => null,
            'tercero_cuenta_id' => $cuenta->id,
            'pre_recibo_id' => null,
            'sentido' => 'cobro',
            'numero_interno' => $maxInterno + 1,
            'estado' => 'confirmado',
            'moneda' => $data['moneda'],
            'cotizacion_ars' => $cotizacion['tasa_ars'],
            'total' => $total,
            'fecha' => $data['fecha'],
            'confirmado_por_user_id' => $request->user()->id,
            'retenciones' => $data['retenciones'] ?? null,
        ]);

        foreach ($data['items'] as $item) {
            $detalle = [];

            if (! empty($item['detalle'])) {
                $detalle['detalle'] = $item['detalle'];
            }

            if ($item['medio'] === 'transferencia') {
                $detalle['banco_id'] = (int) $item['banco_id'];
            }

            if ($item['medio'] === 'cheque_tercero') {
                $detalle['tipo'] = $item['cheque_tipo'] ?? 'fisico';
                $detalle['numero'] = $item['cheque_numero'] ?? null;
                $detalle['banco'] = $item['cheque_banco'] ?? null;
                $detalle['fecha_vencimiento'] = $item['cheque_fecha_vencimiento'] ?? null;
                $detalle['titular'] = $item['cheque_titular'] ?? null;
            }

            $reciboItem = ReciboItem::query()->create([
                'recibo_id' => $recibo->id,
                'medio' => $item['medio'],
                'moneda' => $item['moneda'],
                'cotizacion_ars' => $cotizacion['tasa_ars'],
                'importe' => $item['importe'],
                'detalle' => ! empty($detalle) ? $detalle : null,
            ]);

            if ($item['medio'] === 'transferencia') {
                MovimientoBancario::query()->create([
                    'empresa_id' => $empresaReciboId,
                    'banco_id' => $item['banco_id'],
                    'fecha' => $data['fecha'],
                    'tipo' => 'ingreso',
                    'concepto' => 'Transferencia recibida · Recibo #'.$recibo->numero_interno,
                    'importe' => $item['importe'],
                    'moneda' => $item['moneda'],
                    'referencia_tipo' => 'recibo',
                    'referencia_id' => $recibo->id,
                    'referencia_item_id' => $reciboItem->id,
                    'contabilizado' => true,
                    'creado_por_user_id' => $request->user()->id,
                ]);
            }

            if ($item['medio'] === 'cheque_tercero') {
                Cheque::query()->create([
                    'empresa_id' => $cuenta->empresa_id,
                    'tipo' => $item['cheque_tipo'] ?? 'fisico',
                    'origen' => 'tercero',
                    'numero' => $item['cheque_numero'] ?? null,
                    'banco' => $item['cheque_banco'] ?? null,
                    'importe' => $item['importe'],
                    'moneda' => $item['moneda'],
                    'titular' => $item['cheque_titular'] ?? null,
                    'fecha_emision' => $data['fecha'],
                    'fecha_vencimiento' => $item['cheque_fecha_vencimiento'] ?? null,
                    'estado' => 'en_cartera',
                    'librado_por' => $cuenta->tercero->razon_social ?? null,
                    'recibo_id' => $recibo->id,
                    'recibo_item_id' => $reciboItem->id,
                ]);
            }
        }

        $aplicadoTotal = 0;

        if (! empty($data['comprobante_ids'])) {
            foreach ($comprobantesSeleccionados as $comprobante) {
                $aplicar = min((float) $comprobante->total, $totalAplicar - $aplicadoTotal);
                if ($aplicar <= 0) {
                    break;
                }

                ReciboAplicacion::query()->create([
                    'recibo_id' => $recibo->id,
                    'comprobante_id' => $comprobante->id,
                    'modo' => 'a_factura',
                    'moneda' => $data['moneda'],
                    'cotizacion_ars' => $cotizacion['tasa_ars'],
                    'importe' => $aplicar,
                ]);

                $aplicadoTotal += $aplicar;
            }
        }

        $sobrante = $totalAplicar - $aplicadoTotal;
        if ($sobrante > 0) {
            ReciboAplicacion::query()->create([
                'recibo_id' => $recibo->id,
                'comprobante_id' => null,
                'modo' => 'a_cuenta',
                'moneda' => $data['moneda'],
                'cotizacion_ars' => $cotizacion['tasa_ars'],
                'importe' => $sobrante,
            ]);
        }

        CtaCteMovimiento::query()->create([
            'empresa_id' => $cuenta->empresa_id,
            'tercero_cuenta_id' => $cuenta->id,
            'fecha' => $data['fecha'],
            'tipo' => 'cobro',
            'moneda' => $data['moneda'],
            'cotizacion_ars' => $cotizacion['tasa_ars'],
            'importe_signed' => (-1 * $totalAplicar),
            'referencia_tipo' => 'recibo',
            'referencia_id' => $recibo->id,
            'observacion' => 'Recibo manual'.($retencionesSum > 0 ? ' (incluye retenciones $'.number_format($retencionesSum, 2, ',', '.').')' : ''),
        ]);

        try {
            $this->contabilizador->contabilizarCobro($recibo);
        } catch (\Throwable $e) {
            Log::warning('No se pudo contabilizar recibo', [
                'recibo_id' => $recibo->id,
                'error' => $e->getMessage(),
            ]);
        }

        if (! empty($data['send_email'])) {
            try {
                $emails = $cuenta->empresa
                    ? $emailRecipients->resolve($cuenta->empresa, 'recibos', $cuenta->emailAddressesFor('recibos'))
                    : $cuenta->emailAddressesFor('recibos');
                if ($emails !== []) {
                    Mail::to($emails)->send(new ReciboConfirmadoMail($recibo));
                }
            } catch (\Throwable $e) {
                Log::error('Error enviando email de recibo manual', [
                    'recibo_id' => $recibo->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $fallback = route('cobranzas.recibos.show', $recibo->id);

        return redirect()->to($returnUrl->resolve($request, $fallback))->with('flash.success', 'Recibo emitido.');
    }
}
