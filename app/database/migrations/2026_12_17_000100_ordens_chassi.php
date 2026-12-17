<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chassi na OS sem placa (carro de concessionária ainda sem placa), 17/12/2026. Vai para a nota e o boleto. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordens', fn (Blueprint $t) => $t->string('chassi', 17)->nullable()->after('item_descricao'));
    }

    public function down(): void
    {
        Schema::table('ordens', fn (Blueprint $t) => $t->dropColumn('chassi'));
    }
};
