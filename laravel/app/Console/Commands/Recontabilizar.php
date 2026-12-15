<?php

namespace App\Console\Commands;

use App\Models\AsientoContable;
use App\Models\Comprobante;
use App\Models\GastoOperativo;
use App\Models\IngresoOperativo;
use App\Models\MovimientoBancario;
use App\Models\OrdenPago;
use App\Models\ProveedorComprobante;
use App\Models\Recibo;
use App\Services\Contabilidad\ContabilizadorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class Recontabilizar extends Command
{
    protected $signature = 'contabilidad:recontabilizar
        {--tipo= : Tipo de documento a procesar (ventas,compras,cobros,pagos,gastos,ingresos,movimientos,todos)}
        {--desde= : Fecha desde (Y-m-d)}
        {--hasta= : Fecha hasta (Y-m-d)}
        {--empresa_id= : Solo una empresa}
        {--recibo_id= : Solo un recibo (requiere --tipo=cobros)}
        {--dry-run : Solo mostrar que se procesaria sin crear asientos}
        {--force : Re-contabilizar incluso si ya existe asiento}';

    protected $description = 'Re-contabiliza documentos existentes que no tengan asiento contable';

    public function handle(ContabilizadorService $contabilizador): int
    {
        $tipo = $this->option('tipo') ?? 'todos';
        $desde = $this->option('desde');
        $hasta = $this->option('hasta');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $empresaId = $this->option('empresa_id') ? (int) $this->option('empresa_id') : null;
        $reciboId = $this->option('recibo_id') ? (int) $this->option('recibo_id') : null;

        if ($reciboId && $tipo !== 'cobros') {
            $this->error('La opción --recibo_id requiere --tipo=cobros.');

            return self::FAILURE;
        }

        $procesados = 0;
        $omitidos = 0;
        $errores = 0;

        $tipos = $tipo === 'todos' ? ['ventas', 'notas_credito', 'compras', 'cobros', 'pagos', 'gastos', 'ingresos', 'movimientos'] : [$tipo];

        foreach ($tipos as $t) {
            $this->info("Procesando: {$t}");
            $result = match ($t) {
                'ventas' => $this->recontabilizarVentas($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId),
                'notas_credito' => $this->recontabilizarNotasCredito($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId),
                'compras' => $this->recontabilizarCompras($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId),
                'cobros' => $this->recontabilizarCobros($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId, $reciboId),
                'pagos' => $this->recontabilizarPagos($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId),
                'gastos' => $this->recontabilizarGastos($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId),
                'ingresos' => $this->recontabilizarIngresos($contabilizador, $desde, $hasta, $dryRun, $force, $empresaId),
                'movimientos' => $this->recontabilizarMovimientos($desde, $hasta, $dryRun, $force, $empresaId),
                default => [0, 0, 0],
            };
            $procesados += $result[0];
            $omitidos += $result[1];
            $errores += $result[2];
        }

        $this->table(
            ['Metrica', 'Valor'],
            [
                ['Procesados', $procesados],
                ['Omitidos (ya contabilizados)', $omitidos],
                ['Errores', $errores],
            ]
        );

        return 0;
    }

    private function porEmpresa($query, ?int $empresaId)
    {
        if ($empresaId) {
            $query->where('empresa_id', $empresaId);
        }

        return $query;
    }

    private function recontabilizarVentas(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(Comprobante::query(), $empresaId)
            ->where(function ($q) {
                $q->whereNotIn('tipo', [
                    'nota_credito_a', 'nota_credito_b', 'nota_credito_c', 'nota_credito_e', 'nota_credito_m',
                    'nota_credito_interna', 'nota_credito_manual',
                ])->orWhereNull('tipo');
            });

        if ($desde) $query->whereDate('fecha_emision', '>=', $desde);
        if ($hasta) $query->whereDate('fecha_emision', '<=', $hasta);

        return $this->procesarQuery($query, $contabilizador, 'contabilizarVenta', 'comprobante', $dryRun, $force);
    }

    private function recontabilizarNotasCredito(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(Comprobante::query(), $empresaId)
            ->whereIn('tipo', [
                'nota_credito_a', 'nota_credito_b', 'nota_credito_c', 'nota_credito_e', 'nota_credito_m',
                'nota_credito_interna', 'nota_credito_manual',
            ]);

        if ($desde) $query->whereDate('fecha_emision', '>=', $desde);
        if ($hasta) $query->whereDate('fecha_emision', '<=', $hasta);

        return $this->procesarQuery($query, $contabilizador, 'contabilizarNotaCredito', 'comprobante', $dryRun, $force);
    }

    private function recontabilizarCompras(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(ProveedorComprobante::query(), $empresaId);

        if ($desde) $query->whereDate('fecha_emision', '>=', $desde);
        if ($hasta) $query->whereDate('fecha_emision', '<=', $hasta);

        return $this->procesarQuery($query, $contabilizador, 'contabilizarCompra', 'proveedor_comprobante', $dryRun, $force);
    }

    private function recontabilizarCobros(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null, ?int $reciboId = null): array
    {
        $query = $this->porEmpresa(Recibo::query(), $empresaId)->where('estado', '!=', 'anulada');
        if ($reciboId) {
            $query->whereKey($reciboId);
        }

        if ($desde) $query->whereDate('fecha', '>=', $desde);
        if ($hasta) $query->whereDate('fecha', '<=', $hasta);

        return $this->procesarQuery($query, $contabilizador, 'contabilizarCobro', 'recibo', $dryRun, $force);
    }

    private function recontabilizarPagos(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(OrdenPago::query(), $empresaId)->where('estado', '!=', 'anulada');

        if ($desde) $query->whereDate('fecha', '>=', $desde);
        if ($hasta) $query->whereDate('fecha', '<=', $hasta);

        return $this->procesarQuery($query, $contabilizador, 'contabilizarPagoProveedor', 'orden_pago', $dryRun, $force);
    }

    private function recontabilizarGastos(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(GastoOperativo::query(), $empresaId)->with('categorias');

        if ($desde) $query->whereDate('fecha', '>=', $desde);
        if ($hasta) $query->whereDate('fecha', '<=', $hasta);

        // Si no tiene categorias pero tiene cuenta_contable_id, crear una provisoria para contabilizar (gastos simples)
        return $this->procesarQueryConBackfill($query, $contabilizador, 'contabilizarGastoOperativo', 'gasto_operativo', $dryRun, $force, function ($gasto) {
            if ($gasto->categorias->isEmpty() && $gasto->cuenta_contable_id) {
                $gasto->categorias()->create([
                    'cuenta_contable_id' => $gasto->cuenta_contable_id,
                    'importe' => $gasto->importe,
                ]);
                $gasto->load('categorias');
            }
        });
    }

    private function recontabilizarIngresos(ContabilizadorService $contabilizador, ?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(IngresoOperativo::query(), $empresaId)->with('categorias');

        if ($desde) $query->whereDate('fecha', '>=', $desde);
        if ($hasta) $query->whereDate('fecha', '<=', $hasta);

        return $this->procesarQueryConBackfill($query, $contabilizador, 'contabilizarIngresoOperativo', 'ingreso_operativo', $dryRun, $force, function ($ingreso) {
            if ($ingreso->categorias->isEmpty() && $ingreso->cuenta_contable_id) {
                $ingreso->categorias()->create([
                    'cuenta_contable_id' => $ingreso->cuenta_contable_id,
                    'importe' => $ingreso->importe,
                ]);
                $ingreso->load('categorias');
            }
        });
    }

    private function recontabilizarMovimientos(?string $desde, ?string $hasta, bool $dryRun, bool $force, ?int $empresaId = null): array
    {
        $query = $this->porEmpresa(MovimientoBancario::query(), $empresaId);
        if ($desde) $query->whereDate('fecha', '>=', $desde);
        if ($hasta) $query->whereDate('fecha', '<=', $hasta);

        $procesados = 0; $omitidos = 0; $errores = 0;
        $query->chunk(100, function ($movs) use ($desde, $hasta, $dryRun, $force, &$procesados, &$omitidos, &$errores) {
            foreach ($movs as $mov) {
                $existe = AsientoContable::query()->where('referencia_tipo', 'movimiento_bancario')->where('referencia_id', $mov->id)->exists();
                if ($existe && !$force) { $omitidos++; continue; }
                $procesados++;
                if ($dryRun) { $this->line("  [DRY-RUN] movimiento_bancario #{$mov->id}"); continue; }
                try {
                    DB::transaction(function () use ($mov, $force) {
                        if ($force) AsientoContable::query()->where('referencia_tipo', 'movimiento_bancario')->where('referencia_id', $mov->id)->delete();
                        $empresa = $mov->empresa;
                        $cuentaGastos = $empresa?->getCuentaContable('gastos_bancarios') ?? $empresa?->getCuentaContable('gastos_default');
                        $cuentaMedio = $empresa?->getCuentaContable('medio_pago.transferencia') ?? $empresa?->getCuentaContable('caja_default');
                        if (! $cuentaGastos || ! $cuentaMedio) throw new \RuntimeException('Cuentas contables no configuradas para movimiento #'.$mov->id);
                        $asiento = AsientoContable::create([
                            'empresa_id' => $mov->empresa_id,
                            'fecha' => $mov->fecha,
                            'moneda' => $mov->moneda,
                            'estado' => 'confirmado',
                            'referencia_tipo' => 'movimiento_bancario',
                            'referencia_id' => $mov->id,
                            'descripcion' => 'Movimiento bancario: '.$mov->concepto,
                        ]);
                        $esIngreso = in_array($mov->tipo, ['ingreso', 'deposito'], true);
                        if ($esIngreso) {
                            \App\Models\AsientoLinea::create(['asiento_id' => $asiento->id, 'cuenta_contable_id' => $cuentaMedio->id, 'debe' => (float)$mov->importe, 'haber' => 0, 'descripcion' => $mov->concepto]);
                            \App\Models\AsientoLinea::create(['asiento_id' => $asiento->id, 'cuenta_contable_id' => $cuentaGastos->id, 'debe' => 0, 'haber' => (float)$mov->importe, 'descripcion' => 'Ingreso bancario']);
                        } else {
                            \App\Models\AsientoLinea::create(['asiento_id' => $asiento->id, 'cuenta_contable_id' => $cuentaGastos->id, 'debe' => (float)$mov->importe, 'haber' => 0, 'descripcion' => $mov->concepto]);
                            \App\Models\AsientoLinea::create(['asiento_id' => $asiento->id, 'cuenta_contable_id' => $cuentaMedio->id, 'debe' => 0, 'haber' => (float)$mov->importe, 'descripcion' => 'Debito bancario']);
                        }
                        $mov->update(['contabilizado' => true]);
                    });
                } catch (\Throwable $e) { $this->error("  Error movimiento_bancario #{$mov->id}: {$e->getMessage()}"); $errores++; }
            }
        });
        return [$procesados, $omitidos, $errores];
    }

    private function procesarQuery($query, ContabilizadorService $contabilizador, string $metodo, string $refTipo, bool $dryRun, bool $force): array
    {
        $procesados = 0;
        $omitidos = 0;
        $errores = 0;

        $query->chunk(100, function ($documentos) use ($contabilizador, $metodo, $refTipo, $dryRun, $force, &$procesados, &$omitidos, &$errores) {
            foreach ($documentos as $doc) {
                $existe = AsientoContable::query()
                    ->where('referencia_tipo', $refTipo)
                    ->where('referencia_id', $doc->id)
                    ->exists();

                if ($existe && ! $force) {
                    $omitidos++;
                    continue;
                }

                $procesados++;

                if ($dryRun) {
                    $this->line("  [DRY-RUN] {$metodo} {$refTipo} #{$doc->id}");
                    continue;
                }

                try {
                    DB::transaction(function () use ($contabilizador, $metodo, $doc, $refTipo, $force) {
                        if ($force) {
                            $asientosAReemplazar = AsientoContable::query()
                                ->where('referencia_tipo', $refTipo)
                                ->where('referencia_id', $doc->id);
                            if ($refTipo === 'recibo') {
                                // Keep historical receipt seats and their contraentries; replace only the active seat.
                                $asientosAReemplazar->where('estado', 'confirmado');
                            }
                            $asientosAReemplazar->delete();
                        }
                        $contabilizador->$metodo($doc);
                    });
                } catch (\Throwable $e) {
                    $this->error("  Error {$metodo} {$refTipo} #{$doc->id}: {$e->getMessage()}");
                    $errores++;
                }
            }
        });

        return [$procesados, $omitidos, $errores];
    }

    private function procesarQueryConBackfill($query, ContabilizadorService $contabilizador, string $metodo, string $refTipo, bool $dryRun, bool $force, ?callable $backfill = null): array
    {
        $procesados = 0; $omitidos = 0; $errores = 0;
        $query->chunk(100, function ($documentos) use ($contabilizador, $metodo, $refTipo, $dryRun, $force, $backfill, &$procesados, &$omitidos, &$errores) {
            foreach ($documentos as $doc) {
                $existe = AsientoContable::query()->where('referencia_tipo', $refTipo)->where('referencia_id', $doc->id)->exists();
                if ($existe && ! $force) { $omitidos++; continue; }
                $procesados++;
                if ($dryRun) { $this->line("  [DRY-RUN] {$metodo} {$refTipo} #{$doc->id}"); continue; }
                try {
                    DB::transaction(function () use ($contabilizador, $metodo, $doc, $refTipo, $force, $backfill) {
                        if ($force) AsientoContable::query()->where('referencia_tipo', $refTipo)->where('referencia_id', $doc->id)->delete();
                        if ($backfill) $backfill($doc);
                        $contabilizador->$metodo($doc);
                    });
                } catch (\Throwable $e) { $this->error("  Error {$metodo} {$refTipo} #{$doc->id}: {$e->getMessage()}"); $errores++; }
            }
        });
        return [$procesados, $omitidos, $errores];
    }
}
