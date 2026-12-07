<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reportes_tesoreria_cortes', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->char('token_hash', 64)->unique();
            $table->char('snapshot_hash', 64);
            $table->longText('snapshot_json');
            $table->unsignedBigInteger('generado_por_user_id')->nullable();
            $table->string('generado_por_nombre', 160)->nullable();
            $table->string('generado_por_email', 160)->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reportes_tesoreria_cortes');
    }
};
