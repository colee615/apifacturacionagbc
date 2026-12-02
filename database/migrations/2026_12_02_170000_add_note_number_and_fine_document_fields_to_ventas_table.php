<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ventas')) {
            return;
        }

        Schema::table('ventas', function (Blueprint $table) {
            if (! Schema::hasColumn('ventas', 'nota_factura_numero')) {
                $table->string('nota_factura_numero', 80)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_documento_path')) {
                $table->string('multa_documento_path', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_documento_nombre')) {
                $table->string('multa_documento_nombre', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_documento_mime')) {
                $table->string('multa_documento_mime', 120)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_documento_size')) {
                $table->unsignedBigInteger('multa_documento_size')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_numero')) {
                $table->string('multa_numero', 80)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_importe')) {
                $table->decimal('multa_importe', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_fecha')) {
                $table->date('multa_fecha')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_subido_at')) {
                $table->timestamp('multa_subido_at')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_subido_por_user_id')) {
                $table->unsignedBigInteger('multa_subido_por_user_id')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_subido_por_nombre')) {
                $table->string('multa_subido_por_nombre', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'multa_subido_por_email')) {
                $table->string('multa_subido_por_email', 120)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ventas')) {
            return;
        }

        Schema::table('ventas', function (Blueprint $table) {
            foreach ([
                'multa_subido_por_email',
                'multa_subido_por_nombre',
                'multa_subido_por_user_id',
                'multa_subido_at',
                'multa_fecha',
                'multa_importe',
                'multa_numero',
                'multa_documento_size',
                'multa_documento_mime',
                'multa_documento_nombre',
                'multa_documento_path',
                'nota_factura_numero',
            ] as $column) {
                if (Schema::hasColumn('ventas', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
