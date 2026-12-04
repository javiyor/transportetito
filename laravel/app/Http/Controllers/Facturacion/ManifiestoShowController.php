<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\ManifiestoIngreso;
use App\Models\TarifaRelacion;
use App\Models\TerceroCuenta;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use App\Services\Moneda\TipoCambioResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ManifiestoShowController extends Controller
{
    public function __invoke(Request $request, ManifiestoIngreso $manifiesto, ArcaTipoComprobanteResolver $arcaTipos, TipoCambioResolver $tipoCambioResolver)
    {
        $empresa = Empresa::query()->findOrFail($manifiesto->empresa_id, ['id', 'razon_social', 'permite_guias_no_fiscales', 'factura_sin_iva', 'condicion_iva', 'moneda_base']);

        $comprobantes = Comprobante::query()
            ->where('empresa_id', $manifiesto->empresa_id)
            ->whereHas('pedidos', function ($q) use ($manifiesto) {
                $q->where('manifiesto_ingreso_id', $manifiesto->id);
            })
            ->with([
                'entregaCuenta.tercero:id,razon_social,cuit,domicilio_fiscal',
                'entregaCuenta:id,empresa_id,tercero_id,numero_cliente,nombre_cuenta,direccion,direccion_entrega,localidad,provincia_id,cp',
                'entregaCuenta.provincia:id,nombre',
                'facturarCuenta.tercero:id,razon_social,cuit,condicion_iva',
                'facturarCuenta:id,empresa_id,tercero_id,numero_cliente,nombre_cuenta',
                'comprobanteOrigen:id,arca_tipo_cbte',
            ])
            ->orderByDesc('id')
            ->get();

        $comprobantes = $comprobantes->map(function (Comprobante $comprobante) use ($empresa, $arcaTipos) {
            $item = $comprobante->toArray();
            $item['arca_tipo_opciones'] = (string) $comprobante->tipo === 'factura_interna'
                ? $arcaTipos->opcionesFactura(
                    $empresa->condicion_iva,
                    $comprobante->facturarCuenta?->tercero?->condicion_iva,
                    (float) $comprobante->total,
                    $comprobante->facturarCuenta?->tercero?->cuit,
                )
                : [];

            return $item;
        });

        $manifiesto->load([
            'empresa:id,razon_social,permite_guias_no_fiscales,factura_sin_iva,condicion_iva,moneda_base',
            'deposito:id,nombre',
            'pedidos' => function ($q) {
                $q->with([
                    'remitente:id,cuit,razon_social',
                    'destinatario:id,cuit,razon_social',
                    'remitenteCuenta.tercero:id,razon_social,cuit,empresa_facturadora_preferida_id',
                    'destinatarioCuenta.tercero:id,razon_social,cuit,domicilio_fiscal,empresa_facturadora_preferida_id',
                    'destinatarioCuenta:id,empresa_id,tercero_id,numero_cliente,nombre_cuenta,direccion,direccion_entrega,localidad,provincia_id,localidad_id,cp,telefono',
                    'destinatarioCuenta.provincia:id,nombre',
                    'comprobantes:id',
                ])->orderByDesc('id');
            },
        ]);

        if (empty($manifiesto->chofer)) {
            try {
                $pedidoExternalIds = $manifiesto->pedidos->pluck('external_carga_id')->filter()->toArray();
                if (! empty($pedidoExternalIds)) {
                    $row = DB::connection('mysql_external')->selectOne(
                        'select cd.nomchof as chofer from carga c left join cargaporenvio cpe on cpe.idcarga = c.id left join hojaderuta hr on cpe.idenvio = hr.id left join conductores cd on hr.idchofer = cd.nrochof where c.id in ('.implode(',', array_fill(0, count($pedidoExternalIds), '?')).') and cd.nomchof is not null limit 1',
                        $pedidoExternalIds
                    );
                    if ($row && ! empty($row->chofer)) {
                        $manifiesto->chofer = $row->chofer;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        $tarifas = TarifaRelacion::query()
            ->where('activo', true)
            ->with([
                'remitente:id,razon_social,cuit',
                'destinatario:id,razon_social,cuit',
                'empresa:id,razon_social',
            ])
            ->orderByDesc('id')
            ->get();

        $cotizacionesReferencia = [];
        foreach (TipoCambioResolver::MONEDAS as $moneda) {
            try {
                $cotizacionesReferencia[$moneda] = $tipoCambioResolver->resolver($empresa, $moneda, $manifiesto->fecha->toDateString());
            } catch (\Throwable) {
                $cotizacionesReferencia[$moneda] = null;
            }
        }

        $empresas = Empresa::query()->orderBy('razon_social')->get(['id', 'razon_social', 'factura_sin_iva']);
        $cuentas = TerceroCuenta::query()
            ->where('empresa_id', $manifiesto->empresa_id)
            ->with('tercero:id,cuit,razon_social,condicion_iva,empresa_facturadora_preferida_id')
            ->orderBy('nombre_cuenta')
            ->get(['id', 'empresa_id', 'tercero_id', 'nombre_cuenta', 'numero_cliente']);

        return Inertia::render('Facturacion/Manifiestos/Show', [
            'manifiesto' => $manifiesto,
            'comprobantes' => $comprobantes,
            'tarifas' => $tarifas,
            'cotizacionesReferencia' => $cotizacionesReferencia,
            'empresas' => $empresas,
            'cuentas' => $cuentas,
        ]);
    }
}
