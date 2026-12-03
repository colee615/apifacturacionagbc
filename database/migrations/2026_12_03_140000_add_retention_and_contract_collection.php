<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('servicios_contrato_clientes')) {
            Schema::create('servicios_contrato_clientes', function (Blueprint $table) {
                $table->id();
                $table->char('cliente_key', 64)->unique();
                $table->string('razon_social', 255);
                $table->decimal('retencion_porcentaje', 7, 4)->default(0);
                $table->unsignedBigInteger('actualizado_por_user_id')->nullable();
                $table->string('actualizado_por_nombre', 255)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ventas')) {
            return;
        }

        Schema::table('ventas', function (Blueprint $table) {
            if (! Schema::hasColumn('ventas', 'contrato_cobro_estado')) {
                $table->string('contrato_cobro_estado', 20)->default('PENDIENTE');
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobro_retencion_porcentaje')) {
                $table->decimal('contrato_cobro_retencion_porcentaje', 7, 4)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobro_retencion_importe')) {
                $table->decimal('contrato_cobro_retencion_importe', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobro_multa_importe')) {
                $table->decimal('contrato_cobro_multa_importe', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobro_total')) {
                $table->decimal('contrato_cobro_total', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobro_importe_nota')) {
                $table->decimal('contrato_cobro_importe_nota', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobrado_at')) {
                $table->timestamp('contrato_cobrado_at')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobrado_por_user_id')) {
                $table->unsignedBigInteger('contrato_cobrado_por_user_id')->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobrado_por_nombre')) {
                $table->string('contrato_cobrado_por_nombre', 255)->nullable();
            }
            if (! Schema::hasColumn('ventas', 'contrato_cobrado_por_email')) {
                $table->string('contrato_cobrado_por_email', 120)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('ventas')) {
            Schema::table('ventas', function (Blueprint $table) {
                foreach ([
                    'contrato_cobrado_por_email',
                    'contrato_cobrado_por_nombre',
                    'contrato_cobrado_por_user_id',
                    'contrato_cobrado_at',
                    'contrato_cobro_importe_nota',
                    'contrato_cobro_total',
                    'contrato_cobro_multa_importe',
                    'contrato_cobro_retencion_importe',
                    'contrato_cobro_retencion_porcentaje',
                    'contrato_cobro_estado',
                ] as $column) {
                    if (Schema::hasColumn('ventas', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        Schema::dropIfExists('servicios_contrato_clientes');
    }
};
