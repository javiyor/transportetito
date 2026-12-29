<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\TipoUnidad;
use App\Models\Vehiculo;
use App\Models\VehiculoControl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class VehiculoAdminController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'empresa_id' => ['nullable', 'integer', 'exists:empresas,id'],
            'patente' => ['nullable', 'string', 'max:20'],
        ]);

        $empresaId = (int) ($request->query('empresa_id') ?: 0);
        $patente = trim((string) $request->query('patente', ''));

        $query = Vehiculo::query()
            ->select('vehiculos.*')
            ->with(['empresa:id,razon_social', 'tipoUnidad:id,nombre', 'controles'])
            ->withCount('hojasRuta')
            ->orderBy('empresa_id')
            ->orderBy('patente');
        if ($empresaId > 0) {
            $query->where('empresa_id', $empresaId);
        }
        if ($patente !== '') {
            $query->whereRaw('LOWER(patente) LIKE ?', ['%'.mb_strtolower($patente).'%']);
        }

        $vehiculos = $query->get();

        $alertasCount = VehiculoControl::query()
            ->whereHas('vehiculo', fn($q) => $q)
            ->whereBetween('fecha_vencimiento', [now()->toDateString(), now()->addDays(10)->toDateString()])
            ->count();

        return Inertia::render('Admin/Vehiculos/Index', [
            'empresas' => Empresa::query()->orderBy('razon_social')->get(['id', 'razon_social']),
            'empresaId' => $empresaId > 0 ? $empresaId : null,
            'patente' => $patente,
            'vehiculos' => $vehiculos,
            'tiposUnidad' => TipoUnidad::where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'alertasCount' => $alertasCount,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'tipo_unidad_id' => ['nullable', 'integer', 'exists:tipos_unidad,id'],
            'patente' => ['required', 'string', 'max:20'],
            'marca' => ['nullable', 'string', 'max:255'],
            'modelo' => ['nullable', 'string', 'max:255'],
            'activo' => ['sometimes', 'boolean'],
            'titulo_archivo' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'rto_archivo' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'seguro_archivo' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'controles' => ['nullable', 'array'],
            'controles.*.tipo' => ['required', 'string', 'max:100'],
            'controles.*.fecha_vencimiento' => ['required', 'date'],
            'controles.*.observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $data['patente'] = $this->normalizarPatente($data['patente']);
        if ($data['patente'] === '') {
            return back()->withErrors(['patente' => 'Ingresá una patente válida.']);
        }
        $exists = $this->patenteYaExiste($data['patente']);
        if ($exists) {
            return back()->withErrors(['patente' => 'Ya existe un vehículo con esa patente. Las patentes son únicas entre todas las empresas.']);
        }

        $data['titulo_archivo'] = $request->hasFile('titulo_archivo') ? $request->file('titulo_archivo')->store('vehiculos', 'public') : null;
        $data['rto_archivo'] = $request->hasFile('rto_archivo') ? $request->file('rto_archivo')->store('vehiculos', 'public') : null;
        $data['seguro_archivo'] = $request->hasFile('seguro_archivo') ? $request->file('seguro_archivo')->store('vehiculos', 'public') : null;

        $controles = $data['controles'] ?? [];
        unset($data['controles']);

        $vehiculo = Vehiculo::query()->create($data);

        foreach ($controles as $c) {
            $vehiculo->controles()->create($c);
        }

        return back();
    }

    public function update(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'tipo_unidad_id' => ['nullable', 'integer', 'exists:tipos_unidad,id'],
            'patente' => ['required', 'string', 'max:20'],
            'marca' => ['nullable', 'string', 'max:255'],
            'modelo' => ['nullable', 'string', 'max:255'],
            'activo' => ['sometimes', 'boolean'],
            'titulo_archivo' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'rto_archivo' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'seguro_archivo' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'controles' => ['nullable', 'array'],
            'controles.*.tipo' => ['required', 'string', 'max:100'],
            'controles.*.fecha_vencimiento' => ['required', 'date'],
            'controles.*.observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $data['patente'] = $this->normalizarPatente($data['patente']);
        if ($data['patente'] === '') {
            return back()->withErrors(['patente' => 'Ingresá una patente válida.']);
        }
        $exists = $this->patenteYaExiste($data['patente'], $vehiculo->id);
        if ($exists) {
            return back()->withErrors(['patente' => 'Ya existe un vehículo con esa patente. Las patentes son únicas entre todas las empresas.']);
        }

        if ($request->hasFile('titulo_archivo')) {
            if ($vehiculo->titulo_archivo) {
                Storage::disk('public')->delete($this->rutaArchivo($vehiculo->titulo_archivo));
            }
            $data['titulo_archivo'] = $request->file('titulo_archivo')->store('vehiculos', 'public');
        } else {
            unset($data['titulo_archivo']);
        }

        if ($request->hasFile('rto_archivo')) {
            if ($vehiculo->rto_archivo) {
                Storage::disk('public')->delete($this->rutaArchivo($vehiculo->rto_archivo));
            }
            $data['rto_archivo'] = $request->file('rto_archivo')->store('vehiculos', 'public');
        } else {
            unset($data['rto_archivo']);
        }

        if ($request->hasFile('seguro_archivo')) {
            if ($vehiculo->seguro_archivo) {
                Storage::disk('public')->delete($this->rutaArchivo($vehiculo->seguro_archivo));
            }
            $data['seguro_archivo'] = $request->file('seguro_archivo')->store('vehiculos', 'public');
        } else {
            unset($data['seguro_archivo']);
        }

        $controles = $data['controles'] ?? [];
        unset($data['controles']);

        $vehiculo->update($data);

        $vehiculo->controles()->delete();
        foreach ($controles as $c) {
            $vehiculo->controles()->create($c);
        }

        return back();
    }

    public function destroy(Vehiculo $vehiculo): RedirectResponse
    {
        $movimientos = $vehiculo->hojasRuta()->count();
        if ($movimientos > 0) {
            return back()->with('flash.error', "No se puede eliminar este vehículo: tiene {$movimientos} movimiento(s) en hojas de ruta. Inactivá el vehículo para quitarlo de las selecciones operativas.");
        }

        $vehiculo->controles()->delete();
        foreach ([$vehiculo->titulo_archivo, $vehiculo->rto_archivo, $vehiculo->seguro_archivo] as $archivo) {
            if ($archivo) {
                Storage::disk('public')->delete($this->rutaArchivo($archivo));
            }
        }
        $vehiculo->delete();
        return back()->with('flash.success', 'Vehículo eliminado.');
    }

    public function inactivar(Vehiculo $vehiculo): RedirectResponse
    {
        $vehiculo->update(['activo' => false]);

        return back()->with('flash.success', 'Vehículo inactivado y quitado de las selecciones operativas.');
    }

    private function normalizarPatente(string $patente): string
    {
        return strtoupper(preg_replace('/[\s-]+/u', '', trim($patente)) ?? trim($patente));
    }

    private function patenteYaExiste(string $patente, ?int $exceptId = null): bool
    {
        return Vehiculo::query()
            ->whereRaw("UPPER(REPLACE(REPLACE(TRIM(patente), ' ', ''), '-', '')) = ?", [$patente])
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    private function rutaArchivo(string $archivo): string
    {
        return str_starts_with($archivo, 'vehiculos/') ? $archivo : 'vehiculos/'.$archivo;
    }
}
