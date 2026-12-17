<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->text('emails_facturas')->nullable();
            $table->text('emails_recibos')->nullable();
            $table->text('emails_hojas_ruta')->nullable();
            $table->text('emails_pre_recibos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn([
                'emails_facturas',
                'emails_recibos',
                'emails_hojas_ruta',
                'emails_pre_recibos',
            ]);
        });
    }
};
