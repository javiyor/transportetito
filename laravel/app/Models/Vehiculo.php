<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vehiculo extends Model
{
    protected $table = 'vehiculos';

    protected $fillable = [
        'empresa_id',
        'tipo_unidad_id',
        'patente',
        'marca',
        'modelo',
        'activo',
        'titulo_archivo',
        'rto_archivo',
        'seguro_archivo',
        'observaciones',
    ];

    protected $casts = [
        'activo' => 'bool',
    ];

    public function getTituloUrlAttribute(): ?string
    {
        return $this->titulo_archivo ? $this->archivoUrl($this->titulo_archivo) : null;
    }

    public function getRtoUrlAttribute(): ?string
    {
        return $this->rto_archivo ? $this->archivoUrl($this->rto_archivo) : null;
    }

    public function getSeguroUrlAttribute(): ?string
    {
        return $this->seguro_archivo ? $this->archivoUrl($this->seguro_archivo) : null;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function tipoUnidad(): BelongsTo
    {
        return $this->belongsTo(TipoUnidad::class);
    }

    public function controles(): HasMany
    {
        return $this->hasMany(VehiculoControl::class);
    }

    public function hojasRuta(): HasMany
    {
        return $this->hasMany(HojaRuta::class, 'vehiculo_id');
    }

    private function archivoUrl(string $archivo): string
    {
        $path = str_starts_with($archivo, 'vehiculos/') ? $archivo : 'vehiculos/'.$archivo;

        return asset('storage/'.$path);
    }
}
