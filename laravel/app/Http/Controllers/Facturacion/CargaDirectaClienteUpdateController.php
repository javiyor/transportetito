<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\CondicionIva;
use App\Models\TerceroCuenta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CargaDirectaClienteUpdateController extends Controller
{
    public function __invoke(Request $request, TerceroCuenta $cuenta): RedirectResponse
    {
        abort_unless((int) $cuenta->empresa_id === (int) $request->user()->current_empresa_id, 404);

        $data = $request->validate([
            'razon_social' => ['required', 'string', 'max:255'],
            'condicion_iva_id' => ['nullable', 'integer', 'exists:condiciones_iva,id'],
            'nombre_cuenta' => ['nullable', 'string', 'max:255'],
            'direccion' => ['nullable', 'string', 'max:255'],
            'direccion_entrega' => ['nullable', 'string', 'max:255'],
            'localidad' => ['nullable', 'string', 'max:255'],
            'provincia_fiscal' => ['nullable', 'string', 'max:255'],
            'barrio' => ['nullable', 'string', 'max:255'],
            'cp' => ['nullable', 'string', 'max:32'],
            'telefono' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $tercero = $cuenta->tercero;
        abort_unless($tercero, 404);
        $condicionIva = ! empty($data['condicion_iva_id'])
            ? CondicionIva::query()->findOrFail($data['condicion_iva_id'])
            : null;
        $razonSocialAnterior = $tercero->razon_social;

        DB::transaction(function () use ($cuenta, $tercero, $data, $condicionIva, $razonSocialAnterior): void {
            $tercero->forceFill([
                'razon_social' => $data['razon_social'],
                'condicion_iva_id' => $condicionIva?->id,
                'condicion_iva' => $condicionIva?->nombre,
                'domicilio_fiscal' => array_replace((array) $tercero->domicilio_fiscal, [
                    'calle' => $data['direccion'] ?? null,
                    'ciudad' => $data['localidad'] ?? null,
                    'provincia' => $data['provincia_fiscal'] ?? null,
                    'codigo_postal' => $data['cp'] ?? null,
                ]),
            ])->save();
            $tercero->syncAccountNamesWithLegalName($razonSocialAnterior);

            $cuenta->forceFill([
                'nombre_cuenta' => $data['nombre_cuenta'] ?: $tercero->razon_social,
                'direccion' => array_key_exists('direccion_entrega', $data) ? ($data['direccion_entrega'] ?: null) : $cuenta->direccion,
                'direccion_entrega' => array_key_exists('direccion_entrega', $data) ? ($data['direccion_entrega'] ?: null) : $cuenta->direccion_entrega,
                'barrio' => $data['barrio'] ?: null,
                'telefono' => $data['telefono'] ?: null,
                'email' => $data['email'] ?: null,
            ])->save();
        });

        return back()->with('flash.success', 'Datos del cliente actualizados.');
    }

}
