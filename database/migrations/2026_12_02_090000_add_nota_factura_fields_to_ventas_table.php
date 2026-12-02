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
            if (! Schema::hasColumn('ventas', 'nota_factura_pdf_path')) {
                $table->string('nota_factura_pdf_path', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_pdf_nombre')) {
                $table->string('nota_factura_pdf_nombre', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_pdf_mime')) {
                $table->string('nota_factura_pdf_mime', 120)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_pdf_size')) {
                $table->unsignedBigInteger('nota_factura_pdf_size')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_importe')) {
                $table->decimal('nota_factura_importe', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_fecha')) {
                $table->date('nota_factura_fecha')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_subido_at')) {
                $table->timestamp('nota_factura_subido_at')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_subido_por_user_id')) {
                $table->unsignedBigInteger('nota_factura_subido_por_user_id')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_subido_por_nombre')) {
                $table->string('nota_factura_subido_por_nombre', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'nota_factura_subido_por_email')) {
                $table->string('nota_factura_subido_por_email', 120)->nullable();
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
                'nota_factura_subido_por_email',
                'nota_factura_subido_por_nombre',
                'nota_factura_subido_por_user_id',
                'nota_factura_subido_at',
                'nota_factura_fecha',
                'nota_factura_importe',
                'nota_factura_pdf_size',
                'nota_factura_pdf_mime',
                'nota_factura_pdf_nombre',
                'nota_factura_pdf_path',
            ] as $column) {
                if (Schema::hasColumn('ventas', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
