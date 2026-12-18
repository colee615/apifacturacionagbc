<?php
namespace Tests\Feature;

use App\Services\DireccionComercialFacturacion;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DireccionComercialOficialTest extends TestCase
{
    public function test_official_sales_are_excluded_from_code_and_invoice_lookups(): void
    {
        config([
            'database.default'=>'comercial_test',
            'database.connections.comercial_test'=>['driver'=>'sqlite', 'database'=>':memory:', 'prefix'=>''],
            'cache.stores.file'=>['driver'=>'array'],
        ]);
        $db = DB::connection();
        $db->getPdo()->sqliteCreateFunction('regexp_replace',
            fn ($value) => preg_replace('/^SRVE-\d+-/', '', $value), 3);
        $db->statement('CREATE TEMP TABLE ventas (
            id INTEGER, estado INTEGER, created_at TEXT, anulada_at TEXT, estado_sufe TEXT, numero_factura TEXT, cuf TEXT, total NUMERIC,
            codigoSeguimiento TEXT, origen_venta_tipo TEXT, motivo TEXT, contrato_cobro_estado TEXT,
            contrato_cobro_total NUMERIC, contrato_cobro_retencion_importe NUMERIC, contrato_cobro_multa_importe NUMERIC,
            contrato_pagos TEXT, contrato_pago_importe NUMERIC, contrato_pago_fecha TEXT)');
        $db->statement('CREATE TEMP TABLE detalle_ventas (
            venta_id INTEGER, codigo TEXT, descripcion TEXT, precio NUMERIC, cantidad NUMERIC)');
        $db->table('ventas')->insert([
            ['id'=>1,'estado'=>1,'estado_sufe'=>'PROCESADA','numero_factura'=>'42','cuf'=>'CUF-1','total'=>100],
            ['id'=>2,'estado'=>1,'estado_sufe'=>'REGISTRADA_OFICIAL','numero_factura'=>'43','cuf'=>'CUF-2','total'=>50],
            ['id'=>3,'estado'=>1,'estado_sufe'=>'PROCESADA','numero_factura'=>'44','cuf'=>null,'total'=>10],
        ]);
        $db->table('detalle_ventas')->insert([
            ['venta_id'=>1,'codigo'=>'COMERCIAL','descripcion'=>'EMS','precio'=>40,'cantidad'=>1],
            ['venta_id'=>1,'codigo'=>'COMPARTIDO','descripcion'=>'EMS','precio'=>60,'cantidad'=>1],
            ['venta_id'=>2,'codigo'=>'OFICIAL','descripcion'=>'Oficial','precio'=>25,'cantidad'=>1],
            ['venta_id'=>2,'codigo'=>'COMPARTIDO','descripcion'=>'Oficial','precio'=>25,'cantidad'=>1],
            ['venta_id'=>3,'codigo'=>'SINCUF','descripcion'=>'EMS','precio'=>10,'cantidad'=>1],
        ]);
        $service = new DireccionComercialFacturacion;
        $sales = (new \ReflectionMethod($service, 'ventasVigentes'))->invoke($service)->pluck('v.id')->all();
        $this->assertSame([1], $sales);
        $rows = collect($service->consultar(['COMERCIAL','OFICIAL','COMPARTIDO','SINCUF']))->keyBy('codigo');
        $this->assertSame('verificada', $rows['COMERCIAL']['estado']);
        $this->assertSame('sin_factura', $rows['OFICIAL']['estado']);
        $this->assertSame('1', $rows['COMPARTIDO']['venta_id']);
        $this->assertSame('pendiente', $rows['SINCUF']['estado']);
    }
}
