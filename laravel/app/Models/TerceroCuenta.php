<?php

namespace App\Models;

use App\Services\Mail\EmailAddressList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TerceroCuenta extends Model
{
    protected $table = 'tercero_cuentas';

    protected static function booted(): void
    {
        static::creating(function (self $cuenta): void {
            if ($cuenta->tercero_id) {
                Tercero::query()->find($cuenta->tercero_id)?->asegurarNumeroClienteGlobal();
            }
        });
    }

    protected $fillable = [
        'empresa_id',
        'tercero_id',
        'numero_cliente',
        'nombre_cuenta',
        'direccion',
        'direccion_entrega',
        'localidad',
        'barrio',
        'provincia_id',
        'localidad_id',
        'zona_id',
        'cp',
        'telefono',
        'email',
        'emails_facturas',
        'emails_recibos',
        'emails_hojas_ruta',
        'emails_pre_recibos',
        'whatsapp_numero',
        'enviar_comprobantes_por_email',
        'cobrador_user_id',
        'activo',
        'cuenta_contable_proveedor_id',
    ];

    protected $casts = [
        'numero_cliente' => 'int',
        'provincia_id' => 'int',
        'localidad_id' => 'int',
        'zona_id' => 'int',
        'cobrador_user_id' => 'int',
        'enviar_comprobantes_por_email' => 'bool',
        'activo' => 'bool',
    ];

    public function getNumeroClienteAttribute(mixed $value): ?int
    {
        $tercero = $this->relationLoaded('tercero') ? $this->getRelation('tercero') : $this->tercero;
        if ($tercero && ! array_key_exists('numero_cliente_global', $tercero->getAttributes())) {
            $tercero->setAttribute(
                'numero_cliente_global',
                Tercero::query()->whereKey($tercero->getKey())->value('numero_cliente_global'),
            );
        }

        return $tercero?->numero_cliente_global ? (int) $tercero->numero_cliente_global : ($value !== null ? (int) $value : null);
    }

    public function scopeOrderByNombreCliente(Builder $query): Builder
    {
        return $query->orderByRaw("LOWER(COALESCE(NULLIF((SELECT razon_social FROM terceros WHERE terceros.id = tercero_cuentas.tercero_id), ''), NULLIF(tercero_cuentas.nombre_cuenta, ''), ''))");
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** @return array<int, string> */
    public function emailAddressesFor(string $documentType): array
    {
        $field = match ($documentType) {
            'facturas' => 'emails_facturas',
            'recibos' => 'emails_recibos',
            'hojas_ruta' => 'emails_hojas_ruta',
            'pre_recibos' => 'emails_pre_recibos',
            default => null,
        };
        $emails = $field ? EmailAddressList::parse($this->{$field}) : [];

        return $emails !== [] ? $emails : EmailAddressList::parse($this->email);
    }

    public function tercero(): BelongsTo
    {
        return $this->belongsTo(Tercero::class);
    }

    public function zona(): BelongsTo
    {
        return $this->belongsTo(Zona::class);
    }

    public function provincia(): BelongsTo
    {
        return $this->belongsTo(Provincia::class);
    }

    public function localidadRel(): BelongsTo
    {
        return $this->belongsTo(Localidad::class, 'localidad_id');
    }

    public function movimientosCtaCte(): HasMany
    {
        return $this->hasMany(CtaCteMovimiento::class, 'tercero_cuenta_id');
    }

    public function cobradorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cobrador_user_id');
    }

    public function cobradores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tercero_cuenta_cobrador', 'tercero_cuenta_id', 'user_id')
            ->withTimestamps();
    }

    public function cuentaContableProveedor(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_contable_proveedor_id');
    }
}
