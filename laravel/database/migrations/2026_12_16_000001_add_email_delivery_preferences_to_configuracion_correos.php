<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuracion_correos', function (Blueprint $table) {
            $table->boolean('auto_send_invoices')->default(true);
            $table->boolean('auto_send_receipts_default')->default(true);
            $table->boolean('auto_send_delivery_sheets')->default(true);
            $table->boolean('auto_send_pre_receipts_default')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('configuracion_correos', function (Blueprint $table) {
            $table->dropColumn([
                'auto_send_invoices',
                'auto_send_receipts_default',
                'auto_send_delivery_sheets',
                'auto_send_pre_receipts_default',
            ]);
        });
    }
};
