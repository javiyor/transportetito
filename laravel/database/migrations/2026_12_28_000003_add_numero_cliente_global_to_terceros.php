<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('terceros', function (Blueprint $table) {
            $table->unsignedBigInteger('numero_cliente_global')->nullable()->unique();
        });

        $accounts = DB::table('tercero_cuentas')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'tercero_id', 'numero_cliente']);
        $groups = [];
        foreach ($accounts as $account) {
            $groups[$account->tercero_id] ??= [];
            $groups[$account->tercero_id][] = $account;
        }

        $nextUnused = ((int) DB::table('tercero_cuentas')->max('numero_cliente')) + 1;
        $usedNumbers = [];
        foreach ($groups as $terceroId => $terceroAccounts) {
            $preferred = (int) ($terceroAccounts[0]->numero_cliente ?? 0);
            if ($preferred > 0 && ! isset($usedNumbers[$preferred])) {
                $numeroGlobal = $preferred;
            } else {
                while (isset($usedNumbers[$nextUnused])) {
                    $nextUnused++;
                }
                $numeroGlobal = $nextUnused++;
            }

            $usedNumbers[$numeroGlobal] = true;
            DB::table('terceros')->where('id', $terceroId)->update(['numero_cliente_global' => $numeroGlobal]);
        }
    }

    public function down(): void
    {
        Schema::table('terceros', function (Blueprint $table) {
            $table->dropUnique(['numero_cliente_global']);
            $table->dropColumn('numero_cliente_global');
        });
    }
};
