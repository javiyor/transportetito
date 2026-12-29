<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tercero_cuenta_cobrador', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tercero_cuenta_id')->constrained('tercero_cuentas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['tercero_cuenta_id', 'user_id'], 'tercero_cuenta_cobrador_unique');
            $table->index(['user_id', 'tercero_cuenta_id'], 'tercero_cuenta_cobrador_user_index');
        });

        $now = now();
        DB::table('tercero_cuentas')
            ->whereNotNull('cobrador_user_id')
            ->orderBy('id')
            ->get(['id', 'cobrador_user_id'])
            ->each(function (object $cuenta) use ($now): void {
                DB::table('tercero_cuenta_cobrador')->insert([
                    'tercero_cuenta_id' => $cuenta->id,
                    'user_id' => $cuenta->cobrador_user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('tercero_cuenta_cobrador');
    }
};
