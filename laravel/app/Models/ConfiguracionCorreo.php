<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionCorreo extends Model
{
    protected $table = 'configuracion_correos';

    protected $fillable = [
        'mailer',
        'scheme',
        'host',
        'port',
        'username',
        'password',
        'from_address',
        'from_name',
        'auto_send_invoices',
        'auto_send_receipts_default',
        'auto_send_delivery_sheets',
        'auto_send_pre_receipts_default',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'password' => 'encrypted',
        'port' => 'integer',
        'auto_send_invoices' => 'boolean',
        'auto_send_receipts_default' => 'boolean',
        'auto_send_delivery_sheets' => 'boolean',
        'auto_send_pre_receipts_default' => 'boolean',
    ];
}
