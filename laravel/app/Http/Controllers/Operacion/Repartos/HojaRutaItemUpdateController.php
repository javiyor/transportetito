<?php

namespace App\Http\Controllers\Operacion\Repartos;

use App\Http\Controllers\Controller;
use App\Models\HojaRuta;
use App\Models\HojaRutaItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HojaRutaItemUpdateController extends Controller
{
    public function __invoke(Request $request, HojaRuta $hoja, HojaRutaItem $item): RedirectResponse
    {
        abort_unless($item->hoja_ruta_id === $hoja->id, 404);

        $data = $request->validate([
            'estado_entrega' => ['nullable', 'in:pendiente,entregado,entregado_con_diferencia,no_entregado'],
            'observacion_operador' => ['nullable', 'string', 'max:1000'],
            'orden' => ['nullable', 'integer', 'min:1'],
            'recibe_nombre' => ['nullable', 'string', 'max:255'],
            'recibe_dni' => ['nullable', 'string', 'max:32'],
            'firma_recibo' => ['nullable', 'string'],
            'email_contacto' => ['nullable', 'email', 'max:255'],
            'forma_pago' => ['nullable', 'in:cuenta_corriente,efectivo,cheque,transferencia'],
            'importe_cobrado' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (isset($data['estado_entrega']) && in_array($data['estado_entrega'], ['entregado', 'entregado_con_diferencia']) && ! in_array($item->estado_entrega, ['entregado', 'entregado_con_diferencia'])) {
            $data['fecha_entrega'] = now();
        }

        if (! empty($data['firma_recibo'])) {
            $data['firma_recibo_at'] = now();
        }

        if (! empty($data['email_contacto'])) {
            $item->entregaCuenta()->update(['email' => $data['email_contacto']]);
        }

        if ($request->hasFile('foto_comprobante_pago')) {
            $data['foto_comprobante_pago'] = $request->file('foto_comprobante_pago')->store('comprobantes-pago', 'public');
        }

        if ($request->hasFile('foto_remito_firmado')) {
            $data['foto_remito_firmado'] = $request->file('foto_remito_firmado')->store('remitos-firmados', 'public');
        }

        $item->fill(array_filter($data, static fn ($v) => $v !== null));
        if (array_key_exists('forma_pago', $data) || array_key_exists('importe_cobrado', $data) || array_key_exists('estado_entrega', $data)) {
            $medioCobro = match ($data['forma_pago'] ?? $item->forma_pago) {
                'efectivo' => 'efectivo',
                'transferencia' => 'transferencia',
                'cheque' => 'cheque',
                default => null,
            };
            $importeCobrado = round((float) ($data['importe_cobrado'] ?? $item->importe_cobrado ?? 0), 2);
            $cobroValido = in_array($data['estado_entrega'] ?? $item->estado_entrega, ['entregado', 'entregado_con_diferencia'], true)
                && $medioCobro !== null
                && $importeCobrado > 0;
            $item->cobro_estado = $cobroValido ? 'cobrado' : 'no_cobrado';
            $item->cobro_medio = $cobroValido ? $medioCobro : null;
            $item->cobro_importe = $cobroValido ? $importeCobrado : null;
            $item->cobro_moneda = $item->comprobante()->value('moneda') ?: 'ARS';
            $item->cobro_destino = 'a_factura';
            $item->cobro_detalle = $cobroValido ? ['forma_pago_repartidor' => $data['forma_pago'] ?? $item->forma_pago] : null;
            $item->cobro_registrado_por_user_id = $cobroValido ? $request->user()->id : null;
            $item->cobro_registrado_at = $cobroValido ? now() : null;
        }
        $item->save();

        return back();
    }
}
