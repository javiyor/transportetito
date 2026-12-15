<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\AsientoContable;
use App\Models\AuditLog;
use App\Models\Banco;
use App\Models\Comprobante;
use App\Models\CuentaContable;
use App\Models\MovimientoBancario;
use App\Models\TerceroCuenta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AsientoUpdateController extends Controller
{
    public function __invoke(Request $request, AsientoContable $asiento): RedirectResponse
    {
        abort_unless(in_array($asiento->referencia_tipo, ['manual', 'comprobante'], true), 403);

        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        abort_unless((int) $asiento->empresa_id === $empresaId, 403);

        if ($asiento->referencia_tipo === 'comprobante') {
            $comprobante = Comprobante::query()
                ->whereKey($asiento->referencia_id)
                ->where('empresa_id', $empresaId)
                ->firstOrFail();
            if (! empty($comprobante->arca_cae)) {
                return back()->with('flash.error', 'No se edita el asiento de un comprobante autorizado por ARCA. Registrá un asiento de ajuste para conservar la trazabilidad fiscal.');
            }
        }
        if ($asiento->estado === 'revertido') {
            return back()->with('flash.error', 'No se puede editar un asiento que ya fue revertido.');
        }

        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'moneda' => ['sometimes', 'string', 'in:ARS,USD,EUR,BRL'],
            'lineas' => ['required', 'array', 'min:2'],
            'lineas.*.cuenta_contable_id' => ['required', 'integer', 'exists:cuentas_contables,id'],
            'lineas.*.debe' => ['nullable', 'numeric', 'min:0'],
            'lineas.*.haber' => ['nullable', 'numeric', 'min:0'],
            'lineas.*.descripcion' => ['nullable', 'string', 'max:500'],
            'lineas.*.tercero_cuenta_id' => ['nullable', 'integer', 'exists:tercero_cuentas,id'],
            'lineas.*.banco_id' => ['nullable', 'integer', 'exists:bancos,id'],
        ]);

        $moneda = $data['moneda'] ?? 'ARS';
        $descripcion = trim((string) ($data['descripcion'] ?? '')) ?: 'Asiento manual';

        $cuentaIds = collect($data['lineas'])->pluck('cuenta_contable_id')->unique()->values();
        $cuentasValidas = CuentaContable::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', $cuentaIds)
            ->where('activo', true)
            ->where('contabilizable', true)
            ->pluck('id')->all();

        $invalidas = $cuentaIds->diff($cuentasValidas);
        if ($invalidas->isNotEmpty()) {
            return back()->withErrors(['lineas' => 'Alguna cuenta no pertenece a la empresa, no está activa o no es imputable.'])->withInput();
        }

        $terceroCuentaIds = collect($data['lineas'])->pluck('tercero_cuenta_id')->filter()->unique()->values();
        $tercerosValidos = TerceroCuenta::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', $terceroCuentaIds)
            ->pluck('id');
        if ($terceroCuentaIds->diff($tercerosValidos)->isNotEmpty()) {
            return back()->withErrors(['lineas' => 'Alguna cuenta corriente de tercero no pertenece a la empresa activa.'])->withInput();
        }

        $cuentasPorId = CuentaContable::query()->whereIn('id', $cuentaIds)->get(['id', 'codigo_completo', 'codigo'])->keyBy('id');
        $bancoIds = collect($data['lineas'])->pluck('banco_id')->filter()->unique();
        $bancosValidos = Banco::query()->where('activo', true)->where('es_propio', true)->whereIn('id', $bancoIds)->pluck('id');
        foreach ($data['lineas'] as $idx => $linea) {
            $cuenta = $cuentasPorId->get((int) $linea['cuenta_contable_id']);
            $esCuentaBanco = str_starts_with((string) ($cuenta?->codigo_completo ?: $cuenta?->codigo), '1.01.002');
            if ($esCuentaBanco && empty($linea['banco_id'])) {
                return back()->withErrors(['lineas' => 'Línea '.($idx + 1).': seleccioná el banco de la cuenta.'])->withInput();
            }
            if (! empty($linea['banco_id']) && ! $bancosValidos->contains((int) $linea['banco_id'])) {
                return back()->withErrors(['lineas' => 'Línea '.($idx + 1).': el banco debe ser una cuenta propia activa.'])->withInput();
            }
            if (! $esCuentaBanco && ! empty($linea['banco_id'])) {
                return back()->withErrors(['lineas' => 'Línea '.($idx + 1).': el banco solo se asigna a cuentas contables bancarias.'])->withInput();
            }
        }

        $totalDebe = 0;
        $totalHaber = 0;
        foreach ($data['lineas'] as $idx => $linea) {
            $debe = round((float) ($linea['debe'] ?? 0), 2);
            $haber = round((float) ($linea['haber'] ?? 0), 2);

            if ($debe < 0 || $haber < 0) {
                return back()->withErrors(['lineas' => 'Línea '.($idx + 1).': importes no pueden ser negativos.'])->withInput();
            }
            if ($debe > 0 && $haber > 0) {
                return back()->withErrors(['lineas' => 'Línea '.($idx + 1).': debe o haber, no ambos.'])->withInput();
            }
            if ($debe == 0 && $haber == 0) {
                return back()->withErrors(['lineas' => 'Línea '.($idx + 1).': debe tener Debe o Haber > 0.'])->withInput();
            }

            $totalDebe += $debe;
            $totalHaber += $haber;
        }

        $totalDebe = round($totalDebe, 2);
        $totalHaber = round($totalHaber, 2);

        if ($totalDebe <= 0 || $totalHaber <= 0) {
            return back()->withErrors(['lineas' => 'El asiento debe tener al menos un movimiento.'])->withInput();
        }

        if (abs($totalDebe - $totalHaber) > 0.01) {
            return back()->withErrors(['lineas' => "Asiento desbalanceado: Debe {$totalDebe} != Haber {$totalHaber}."])->withInput();
        }

        DB::transaction(function () use ($asiento, $data, $descripcion, $moneda, $request) {
            $asiento = AsientoContable::query()->whereKey($asiento->id)->lockForUpdate()->with('lineas')->firstOrFail();
            abort_unless((int) $asiento->empresa_id === (int) $request->user()->current_empresa_id, 403);
            if ($asiento->estado === 'revertido') {
                throw \Illuminate\Validation\ValidationException::withMessages(['asiento' => 'No se puede editar un asiento que ya fue revertido.']);
            }
            $lineasAnteriores = $asiento->lineas->map(fn ($linea) => [
                'cuenta_contable_id' => $linea->cuenta_contable_id,
                'tercero_cuenta_id' => $linea->tercero_cuenta_id,
                'banco_id' => $linea->banco_id,
                'debe' => (float) $linea->debe,
                'haber' => (float) $linea->haber,
                'descripcion' => $linea->descripcion,
            ])->all();
            $valoresAnteriores = [
                'fecha' => $asiento->fecha?->toDateString(),
                'moneda' => $asiento->moneda,
                'descripcion' => $asiento->descripcion,
                'lineas' => $lineasAnteriores,
            ];
            $asiento->update([
                'fecha' => $data['fecha'],
                'moneda' => $moneda,
                'descripcion' => $descripcion,
            ]);

            $asiento->lineas()->delete();

            foreach ($data['lineas'] as $linea) {
                $asiento->lineas()->create([
                    'cuenta_contable_id' => $linea['cuenta_contable_id'],
                    'tercero_cuenta_id' => $linea['tercero_cuenta_id'] ?? null,
                    'banco_id' => $linea['banco_id'] ?? null,
                    'debe' => round((float) ($linea['debe'] ?? 0), 2),
                    'haber' => round((float) ($linea['haber'] ?? 0), 2),
                    'descripcion' => $linea['descripcion'] ?? null,
                ]);
            }

            if ($asiento->referencia_tipo === 'manual') {
                MovimientoBancario::sincronizarAsientoManual($asiento->fresh(), $data['lineas'], $request->user()->id);
            }

            AuditLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'asiento.actualizado',
                'subject_type' => AsientoContable::class,
                'subject_id' => $asiento->id,
                'context' => [
                    'anterior' => $valoresAnteriores,
                    'nuevo' => [
                        'fecha' => $data['fecha'],
                        'moneda' => $moneda,
                        'descripcion' => $descripcion,
                        'lineas' => $data['lineas'],
                    ],
                ],
            ]);
        });

        return back()->with('flash.success', "Asiento #{$asiento->id} actualizado.");
    }
}
