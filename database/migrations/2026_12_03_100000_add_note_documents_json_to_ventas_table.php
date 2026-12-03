<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ventas') || Schema::hasColumn('ventas', 'nota_factura_documentos')) {
            return;
        }

        Schema::table('ventas', function (Blueprint $table) {
            $table->longText('nota_factura_documentos')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ventas') || ! Schema::hasColumn('ventas', 'nota_factura_documentos')) {
            return;
        }

        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn('nota_factura_documentos');
        });
    }
};
