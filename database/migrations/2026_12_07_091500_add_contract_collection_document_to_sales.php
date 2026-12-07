<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->string('contrato_cobro_documento_numero', 80)->nullable();
            $table->date('contrato_cobro_documento_fecha')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn(['contrato_cobro_documento_numero', 'contrato_cobro_documento_fecha']);
        });
    }
};
