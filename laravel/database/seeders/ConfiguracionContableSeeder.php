<?php

namespace Database\Seeders;

use App\Models\ConfiguracionContable;
use App\Models\CuentaContable;
use App\Models\Empresa;
use Illuminate\Database\Seeder;

class ConfiguracionContableSeeder extends Seeder
{
    public function run(): void
    {
        $empresas = Empresa::all();

        if ($empresas->isEmpty()) {
            $this->command->warn('No hay empresas para cargar la configuracion contable.');

            return;
        }

        // codigo = plan nuevo (CSV externo), corto = plan anterior. Se prueba codigo primero.
        $defaults = [
            'caja_default' => ['codigo' => '1.01.001.008', 'corto' => '1001'],
            'deudores_ventas' => ['codigo' => '1.03.001.001', 'corto' => '1300'],
            'iva_debito' => ['codigo' => '2.05.001.001.001', 'corto' => '2300'],
            'iva_credito' => ['codigo' => '1.03.003.003.001', 'corto' => '1400'],
            'ventas_default' => ['codigo' => '4.01.001.001', 'corto' => '4000'],
            'compras_default' => ['codigo' => '5.01.001.001', 'corto' => '5000'],
            'proveedores_default' => ['codigo' => '2.01.001.004', 'corto' => '2003'],
            'tributos_ventas' => ['codigo' => '2.05.001.006.001', 'corto' => '2301'],
            'retenciones_ganancias' => ['codigo' => '1.03.003.001.003', 'corto' => '2303'],
            'retenciones_iibb' => ['codigo' => '1.03.003.004.100', 'corto' => '1370'],
            'retenciones_iva' => ['codigo' => '1.03.003.003.004', 'corto' => '1403'],
            'credito_combustible' => ['codigo' => '1.03.003.005.003', 'corto' => '1396'],
            'percepciones.iva' => ['codigo' => '1.03.003.003.005', 'codigo_alternativo' => '1.04.001.005', 'corto' => '1355', 'corto_alternativo' => '1404', 'tipo' => 'activo', 'naturaleza' => 'deudor'],
            'percepciones.ganancias' => ['codigo' => '1.03.003.001.004', 'codigo_alternativo' => '1.04.003.003', 'corto' => '1344', 'corto_alternativo' => '1422', 'tipo' => 'activo', 'naturaleza' => 'deudor'],
            'percepciones.iibb' => ['codigo' => '1.04.002.003', 'corto' => '1412', 'tipo' => 'activo', 'naturaleza' => 'deudor'],
            'percepciones.municipal' => ['codigo' => '1.03.003.005.004', 'corto' => '1397', 'tipo' => 'activo', 'naturaleza' => 'deudor'],
            'percepciones.aduana' => ['codigo' => '1.03.003.011.000', 'tipo' => 'activo', 'naturaleza' => 'deudor'],
            'percepciones.internos' => ['codigo' => '1.03.003.005.006', 'corto' => '1399', 'tipo' => 'activo', 'naturaleza' => 'deudor'],
            'retenciones_proveedor.iva' => ['codigo' => '2.04.001.005', 'corto' => '2304', 'tipo' => 'pasivo', 'naturaleza' => 'acreedor'],
            'retenciones_proveedor.ganancias' => ['codigo' => '2.04.001.004', 'corto' => '2303', 'tipo' => 'pasivo', 'naturaleza' => 'acreedor'],
            'retenciones_proveedor.iibb' => ['codigo' => '2.04.002.002', 'corto' => '2311', 'tipo' => 'pasivo', 'naturaleza' => 'acreedor'],
            'retenciones_proveedor.suss' => ['codigo' => '2.04.001.006', 'corto' => '2305', 'tipo' => 'pasivo', 'naturaleza' => 'acreedor'],
            'gastos_bancarios' => ['codigo' => '5.02.002.001.004', 'corto' => '5621'],
            'gastos_default' => ['codigo' => '5.02.002.001.004', 'corto' => '5621'],
            'contrarreembolso_default' => ['codigo' => '2.05.001.005', 'corto' => '2404'],
            'medio_pago.efectivo' => ['codigo' => '1.01.001.008', 'corto' => '1001'],
            'medio_pago.transferencia' => ['codigo' => '1.01.002.001', 'corto' => '1100'],
            'medio_pago.cheque_propio' => ['codigo' => '1.01.002.001', 'corto' => '1100'],
            'medio_pago.cheque_tercero' => ['codigo' => '1.01.001.004', 'corto' => '1004'],
            'medio_pago.echeq' => ['codigo' => '1.01.002.001', 'corto' => '1100'],
            'medio_pago.tarjeta' => ['codigo' => '1.01.002.001', 'corto' => '1100'],
            'medio_pago.cheque' => ['codigo' => '1.01.001.004', 'corto' => '1004'],
            'medio_pago.cheque_diferido' => ['codigo' => '1.03.001.003', 'corto' => '1302'],
            'medio_pago.cuenta_corriente' => ['codigo' => '1.03.001.001', 'corto' => '1300'],
        ];

        foreach ($empresas as $empresa) {
            foreach ($defaults as $clave => $ref) {
                $cuenta = null;
                foreach (['codigo', 'codigo_alternativo'] as $campo) {
                    if (! empty($ref[$campo])) {
                        $cuenta = CuentaContable::query()
                            ->where('empresa_id', $empresa->id)
                            ->where(fn ($query) => $query->where('codigo', $ref[$campo])->orWhere('codigo_completo', $ref[$campo]))
                            ->first();
                        if ($cuenta) break;
                    }
                }
                foreach (['corto', 'corto_alternativo'] as $campo) {
                    if (! $cuenta && ! empty($ref[$campo])) {
                        $cuenta = CuentaContable::query()
                            ->where('empresa_id', $empresa->id)
                            ->where('codigo_corto', $ref[$campo])
                            ->first();
                    }
                }

                if ($cuenta && ((! empty($ref['tipo']) && $cuenta->tipo !== $ref['tipo'])
                    || (! empty($ref['naturaleza']) && $cuenta->naturaleza !== $ref['naturaleza'])
                    || ! $cuenta->activo
                    || ! $cuenta->contabilizable)) {
                    $cuenta = null;
                }

                if (! $cuenta) {
                    $this->command->warn("ConfigContable [{$empresa->id}] clave '{$clave}': no se encontró una cuenta activa y contabilizable para el mapeo.");

                    continue;
                }

                ConfiguracionContable::query()->firstOrCreate(
                    ['empresa_id' => $empresa->id, 'clave' => $clave],
                    ['cuenta_contable_id' => $cuenta->id],
                );
            }
        }

        $this->command->info('Configuracion contable cargada para '.$empresas->count().' empresa(s).');
    }
}
