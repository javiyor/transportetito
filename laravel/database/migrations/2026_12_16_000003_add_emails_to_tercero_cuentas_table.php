<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tercero_cuentas', function (Blueprint $table) {
            $table->text('emails_facturas')->nullable()->after('email');
            $table->text('emails_recibos')->nullable()->after('emails_facturas');
            $table->text('emails_hojas_ruta')->nullable()->after('emails_recibos');
            $table->text('emails_pre_recibos')->nullable()->after('emails_hojas_ruta');
        });
    }

    public function down(): void
    {
        Schema::table('tercero_cuentas', function (Blueprint $table) {
            $table->dropColumn(['emails_facturas', 'emails_recibos', 'emails_hojas_ruta', 'emails_pre_recibos']);
        });
    }
};
