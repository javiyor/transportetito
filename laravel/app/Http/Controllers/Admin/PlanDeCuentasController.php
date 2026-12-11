<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracionContable;
use App\Models\CuentaContable;
use App\Models\Empresa;
use App\Services\Contabilidad\ProveedorImpuestoCuentaResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlanDeCuentasController extends Controller
{
    public function index(Request $request): Response
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $tipoFiltro = $request->query('tipo', '');
        $clavesPercepcion = array_keys(ProveedorImpuestoCuentaResolver::PERCEPCIONES);
        $clavesRetencion = array_keys(ProveedorImpuestoCuentaResolver::RETENCIONES);
        $clavesImpuestos = array_merge(
            array_map(fn (string $clave) => 'percepciones.'.$clave, $clavesPercepcion),
            array_map(fn (string $clave) => 'retenciones_proveedor.'.$clave, $clavesRetencion),
        );
        $configuracionesImpuestos = ConfiguracionContable::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('clave', $clavesImpuestos)
            ->pluck('cuenta_contable_id', 'clave');

        $mapeosImpuestos = [
            'percepciones' => [],
            'retenciones_proveedor' => [],
        ];
        foreach ($clavesPercepcion as $clave) {
            $mapeosImpuestos['percepciones'][$clave] = $configuracionesImpuestos['percepciones.'.$clave] ?? '';
        }
        foreach ($clavesRetencion as $clave) {
            $mapeosImpuestos['retenciones_proveedor'][$clave] = $configuracionesImpuestos['retenciones_proveedor.'.$clave] ?? '';
        }

        $columnasArbol = ['id', 'parent_id', 'codigo', 'codigo_completo', 'codigo_corto', 'nombre', 'naturaleza', 'nivel', 'tipo', 'activo', 'contabilizable', 'orden'];

        $capitulos = CuentaContable::query()
            ->where('empresa_id', $empresaId)
            ->where('nivel', 'capitulo')
            ->when($tipoFiltro, fn ($q) => $q->where('tipo', $tipoFiltro))
            ->orderBy('orden')
            ->get($columnasArbol);

        // Show non-chapter roots too: a cuenta created without a parent (or
        // whose parent belongs to another company) would otherwise be invisible.
        $raicesSueltas = CuentaContable::query()
            ->where('empresa_id', $empresaId)
            ->where('nivel', '!=', 'capitulo')
            ->where(function ($query) use ($empresaId) {
                $query->whereNull('parent_id')
                    ->orWhereDoesntHave('parent', fn ($parent) => $parent->where('empresa_id', $empresaId));
            })
            ->when($tipoFiltro, fn ($q) => $q->where('tipo', $tipoFiltro))
            ->get($columnasArbol);

        $arbol = $this->ordenarPorNumeracion($capitulos->concat($raicesSueltas))
            ->map(fn ($c) => $this->buildTree($c, $empresaId));

        return Inertia::render('Admin/PlanDeCuentas/Index', [
            'arbol' => $arbol,
            'empresaId' => $empresaId,
            'filtroTipo' => $tipoFiltro,
            'mapeosImpuestos' => $mapeosImpuestos,
            'catalogosImpuestos' => [
                'percepciones' => collect(ProveedorImpuestoCuentaResolver::PERCEPCIONES)
                    ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                    ->values(),
                'retenciones_proveedor' => collect(ProveedorImpuestoCuentaResolver::RETENCIONES)
                    ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                    ->values(),
            ],
            'cuentasImpuestos' => CuentaContable::query()
                ->where('empresa_id', $empresaId)
                ->where('activo', true)
                ->where('contabilizable', true)
                ->orderBy('codigo_completo')
                ->get(['id', 'codigo', 'codigo_completo', 'nombre', 'tipo', 'naturaleza']),
            'totales' => [
                'capitulos' => CuentaContable::where('empresa_id', $empresaId)->where('nivel', 'capitulo')->count(),
                'cuentas' => CuentaContable::where('empresa_id', $empresaId)->whereIn('nivel', ['cuenta', 'subcuenta'])->count(),
            ],
        ]);
    }

    public function updateConfiguracionImpuestos(Request $request): RedirectResponse
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $rules = [
            'mapeos' => ['required', 'array'],
            'mapeos.percepciones' => ['required', 'array'],
            'mapeos.retenciones_proveedor' => ['required', 'array'],
        ];
        foreach (array_keys(ProveedorImpuestoCuentaResolver::PERCEPCIONES) as $clave) {
            $rules['mapeos.percepciones.'.$clave] = ['nullable', 'integer'];
        }
        foreach (array_keys(ProveedorImpuestoCuentaResolver::RETENCIONES) as $clave) {
            $rules['mapeos.retenciones_proveedor.'.$clave] = ['nullable', 'integer'];
        }
        $data = $request->validate($rules);

        $configuraciones = [];
        foreach (ProveedorImpuestoCuentaResolver::PERCEPCIONES as $clave => $label) {
            $configuraciones['percepciones.'.$clave] = [
                'id' => $data['mapeos']['percepciones'][$clave] ?? null,
                'label' => $label,
                'tipo' => 'activo',
                'naturaleza' => 'deudor',
            ];
        }
        foreach (ProveedorImpuestoCuentaResolver::RETENCIONES as $clave => $label) {
            $configuraciones['retenciones_proveedor.'.$clave] = [
                'id' => $data['mapeos']['retenciones_proveedor'][$clave] ?? null,
                'label' => $label,
                'tipo' => 'pasivo',
                'naturaleza' => 'acreedor',
            ];
        }

        foreach ($configuraciones as $configKey => $config) {
            if (empty($config['id'])) {
                ConfiguracionContable::query()
                    ->where('empresa_id', $empresaId)
                    ->where('clave', $configKey)
                    ->delete();

                continue;
            }

            $cuenta = CuentaContable::query()
                ->where('empresa_id', $empresaId)
                ->where('activo', true)
                ->where('contabilizable', true)
                ->find((int) $config['id']);

            if (! $cuenta || $cuenta->tipo !== $config['tipo'] || $cuenta->naturaleza !== $config['naturaleza']) {
                return back()->withErrors([
                    'mapeos' => "La cuenta seleccionada para {$config['label']} debe ser activa, contabilizable y de tipo {$config['tipo']} con naturaleza {$config['naturaleza']}.",
                ])->withInput();
            }

            ConfiguracionContable::query()->updateOrCreate(
                ['empresa_id' => $empresaId, 'clave' => $configKey],
                ['cuenta_contable_id' => $cuenta->id],
            );
        }

        return back()->with('flash.success', 'Cuentas contables de impuestos de compras actualizadas.');
    }

    public function store(Request $request): RedirectResponse
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);

        $data = $request->validate([
            'parent_id' => ['nullable', 'integer', Rule::exists('cuentas_contables', 'id')->where('empresa_id', $empresaId)],
            'codigo' => ['required', 'string', 'max:50', Rule::unique('cuentas_contables')->where('empresa_id', $empresaId)],
            'nombre' => ['required', 'string', 'max:255'],
            'tipo' => ['required', 'in:activo,pasivo,patrimonio_neto,ingreso,egreso'],
            'naturaleza' => ['nullable', 'in:deudor,acreedor'],
            'nivel' => ['required', 'in:capitulo,rubro,cuenta_madre,cuenta,subcuenta'],
            'contabilizable' => ['sometimes', 'boolean'],
            'orden' => ['nullable', 'integer', 'min:0'],
        ]);

        $parent = ! empty($data['parent_id'])
            ? CuentaContable::query()->where('empresa_id', $empresaId)->findOrFail($data['parent_id'])
            : null;
        $codigoIngresado = trim($data['codigo']);

        // If a full hierarchical code is entered without selecting a parent,
        // attach it to the existing account represented by its prefix.
        if (! $parent && $data['nivel'] !== 'capitulo' && str_contains($codigoIngresado, '.')) {
            $separador = strrpos($codigoIngresado, '.');
            $codigoPadre = substr($codigoIngresado, 0, $separador);
            $parent = CuentaContable::query()
                ->where('empresa_id', $empresaId)
                ->where(fn ($query) => $query
                    ->where('codigo_completo', $codigoPadre)
                    ->orWhere('codigo', $codigoPadre))
                ->first();

            if ($parent) {
                $data['parent_id'] = $parent->id;
            }
        }

        $codigoCompleto = $codigoIngresado;
        if ($parent) {
            $prefijoPadre = rtrim((string) ($parent->codigo_completo ?: $parent->codigo), '.').'.';
            while (str_starts_with($codigoIngresado, $prefijoPadre)) {
                $codigoIngresado = substr($codigoIngresado, strlen($prefijoPadre));
            }
            $codigoCompleto = $prefijoPadre.$codigoIngresado;
        }

        CuentaContable::create([
            'empresa_id' => $empresaId,
            'parent_id' => $data['parent_id'],
            'codigo' => $data['codigo'],
            'codigo_completo' => $codigoCompleto,
            'codigo_corto' => $request->input('codigo_corto'),
            'nombre' => $data['nombre'],
            'tipo' => $data['tipo'],
            'naturaleza' => $data['naturaleza'],
            'nivel' => $data['nivel'],
            'activo' => true,
            'contabilizable' => $request->boolean('contabilizable', true),
            'orden' => $data['orden'] ?? 0,
        ]);

        return back()->with('success', 'Cuenta creada.');
    }

    public function update(Request $request, CuentaContable $cuentaContable): RedirectResponse
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);

        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:50', Rule::unique('cuentas_contables')->where('empresa_id', $empresaId)->ignore($cuentaContable->id)],
            'nombre' => ['required', 'string', 'max:255'],
            'tipo' => ['required', 'in:activo,pasivo,patrimonio_neto,ingreso,egreso'],
            'naturaleza' => ['nullable', 'in:deudor,acreedor'],
            'nivel' => ['required', 'in:capitulo,rubro,cuenta_madre,cuenta,subcuenta'],
            'contabilizable' => ['sometimes', 'boolean'],
            'orden' => ['nullable', 'integer', 'min:0'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        $parent = $cuentaContable->parent;
        $codigoIngresado = trim($data['codigo']);
        if ($parent) {
            $prefijoPadre = rtrim((string) ($parent->codigo_completo ?: $parent->codigo), '.').'.';
            // Cuentas importadas pueden tener codigo completo y cuentas creadas
            // en UI solo el segmento. Quitar todos los prefijos ya presentes
            // antes de recomponer el codigo jerarquico para no duplicarlo.
            while (str_starts_with($codigoIngresado, $prefijoPadre)) {
                $codigoIngresado = substr($codigoIngresado, strlen($prefijoPadre));
            }
            $codigoCompleto = $prefijoPadre.$codigoIngresado;
        } else {
            $codigoCompleto = $codigoIngresado;
        }

        $cuentaContable->update([
            'codigo' => $data['codigo'],
            'codigo_completo' => $codigoCompleto,
            'codigo_corto' => $request->input('codigo_corto'),
            'nombre' => $data['nombre'],
            'tipo' => $data['tipo'],
            'naturaleza' => $data['naturaleza'],
            'nivel' => $data['nivel'],
            'activo' => $request->boolean('activo', true),
            'contabilizable' => $request->boolean('contabilizable', true),
            'orden' => $data['orden'] ?? 0,
        ]);

        return back()->with('success', 'Cuenta actualizada.');
    }

    public function destroy(CuentaContable $cuentaContable): RedirectResponse
    {
        // No permitir borrar capitulos sistema
        if ($cuentaContable->nivel === 'capitulo') {
            return back()->withErrors(['codigo' => 'No se puede eliminar un capítulo del plan de cuentas.']);
        }

        // No permitir borrar si tiene hijos
        $hasChildren = CuentaContable::where('parent_id', $cuentaContable->id)->exists();
        if ($hasChildren) {
            return back()->withErrors(['codigo' => 'No se puede eliminar: tiene subcuentas. Elimine primero las subcuentas.']);
        }

        // No permitir borrar si tiene movimientos contables
        $hasMovimientos = \App\Models\AsientoLinea::where('cuenta_contable_id', $cuentaContable->id)->exists();
        if ($hasMovimientos) {
            return back()->withErrors(['codigo' => 'No se puede eliminar: la cuenta tiene asientos contables.']);
        }

        $hasGastosPasivo = \App\Models\GastoOperativo::where('cuenta_pasivo_id', $cuentaContable->id)->exists();
        $hasCategorias = \Illuminate\Support\Facades\DB::table('gasto_operativo_categorias')->where('cuenta_contable_id', $cuentaContable->id)->exists()
            || \Illuminate\Support\Facades\DB::table('ingreso_operativo_categorias')->where('cuenta_contable_id', $cuentaContable->id)->exists();
        $hasConfig = \App\Models\ConfiguracionContable::where('cuenta_contable_id', $cuentaContable->id)->exists();

        if ($hasGastosPasivo || $hasCategorias || $hasConfig) {
            return back()->withErrors(['codigo' => 'No se puede eliminar: la cuenta está en uso (gastos, categorías o configuración).']);
        }

        $cuentaContable->delete();
        return back()->with('success', 'Cuenta eliminada.');
    }

    public function export(Request $request): StreamedResponse
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        $empresa = Empresa::find($empresaId);

        $cuentas = CuentaContable::where('empresa_id', $empresaId)
            ->orderBy('orden')
            ->get(['codigo_completo', 'codigo_corto', 'nombre', 'naturaleza', 'nivel', 'tipo', 'activo', 'contabilizable', 'orden']);
        $cuentas = $cuentas->sort(function ($a, $b) {
            return strcmp((string) $a->codigo_completo, (string) $b->codigo_completo);
        })->values();

        return response()->streamDownload(function () use ($cuentas) {
            $fh = fopen('php://output', 'w');
            fputcsv($fh, ['Codigo', 'Codigo Corto', 'Denominacion', 'Naturaleza', 'Nivel', 'Tipo', 'Activo', 'Contabilizable']);
            foreach ($cuentas as $c) {
                fputcsv($fh, [
                    $c->codigo_completo,
                    $c->codigo_corto,
                    $c->nombre,
                    $c->naturaleza ?? '',
                    $c->nivel,
                    $c->tipo,
                    $c->activo ? 'Si' : 'No',
                    $c->contabilizable ? 'Si' : 'No',
                ]);
            }
            fclose($fh);
        }, 'plan_de_cuentas.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Orden alfabético por código (1.01, 1.02, ..., 1.1, ...).
     */
    private function ordenarPorNumeracion($cuentas)
    {
        return $cuentas->sort(function ($a, $b) {
            return strcmp(
                (string) ($a->codigo_completo ?? $a->codigo ?? ''),
                (string) ($b->codigo_completo ?? $b->codigo ?? ''),
            );
        })->values();
    }

    private function buildTree(CuentaContable $cuenta, int $empresaId): array
    {
        $children = CuentaContable::where('empresa_id', $empresaId)
            ->where('parent_id', $cuenta->id)
            ->orderBy('orden')
            ->get(['id', 'codigo', 'codigo_completo', 'codigo_corto', 'nombre', 'naturaleza', 'nivel', 'tipo', 'activo', 'contabilizable', 'orden']);
        $children = $this->ordenarPorNumeracion($children);

        return [
            'id' => $cuenta->id,
            'codigo' => $cuenta->codigo,
            'codigo_completo' => $cuenta->codigo_completo,
            'codigo_corto' => $cuenta->codigo_corto,
            'nombre' => $cuenta->nombre,
            'naturaleza' => $cuenta->naturaleza,
            'nivel' => $cuenta->nivel,
            'tipo' => $cuenta->tipo,
            'activo' => $cuenta->activo,
            'contabilizable' => $cuenta->contabilizable,
            'children' => $children->map(fn ($c) => $this->buildTree($c, $empresaId)),
        ];
    }
}
