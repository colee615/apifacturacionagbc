<?php

namespace Tests\Feature;

use App\Services\DireccionComercialLibro;
use Tests\TestCase;

class DireccionComercialLibroTest extends TestCase
{
    public function test_endpoint_requires_authorization_and_a_single_month(): void
    {
        config(['direccion_comercial.token'=>'local-test']);
        $url = '/api/direccion-comercial/facturas?desde=2026-10-30&hasta=2026-11-01';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken('local-test')->getJson($url)->assertUnprocessable();
    }

    public function test_handles_returns_status_conflicts_adjustments_and_unlinked_services(): void
    {
        $service = new DireccionComercialLibro;
        $sale = ['id'=>22, 'fecha'=>'2026-12-10', 'estado_sufe'=>'PROCESADA', 'numeroFactura'=>'50',
            'cuf'=>'ABC', 'total'=>'10.25', 'detalle'=>[['descripcion'=>'Casilla','total_linea'=>'10.25']]];
        $label = fn ($s) => $s;
        $ok = $service->documento($sale, $label);
        $this->assertSame('vigente', $ok['estado']);
        $this->assertSame('', $ok['lineas'][0]['codigo']);
        $this->assertSame(1025, $ok['importe']);
        $this->assertArrayNotHasKey('cuf', $ok);
        $this->assertSame('duplicada', $service->documento($sale, $label, true)['estado']);
        $this->assertSame('devolucion', $service->documento($sale, $label, false, 'DEVOLUCIÓN')['estado']);
        $this->assertSame('anulacion_discrepante', $service->documento(['anulada_at'=>'2026-12-11']+$sale, $label)['estado']);
        $this->assertSame('anulada', $service->documento(['estado_sufe'=>'ANULADA']+$sale, $label)['estado']);
        $adjusted = $service->documento(['total'=>'10.24']+$sale, $label);
        $this->assertSame('ajuste', $adjusted['estado']);
        $this->assertSame(-1, $adjusted['ajuste']);
    }

    public function test_preserves_the_fiscal_office_and_zero_point_from_the_sale(): void
    {
        $sale = ['id'=>22, 'fecha'=>'2026-12-10', 'estado_sufe'=>'PROCESADA', 'numeroFactura'=>'50',
            'cuf'=>'ABC', 'total'=>'10.25', 'detalle'=>[['descripcion'=>'Casilla','total_linea'=>'10.25']],
            'sucursal'=>['nombre'=>'LA PAZ','codigoSucursal'=>0,'puntoVenta'=>0,'departamento'=>'LA PAZ'],
            'municipio'=>'LA PAZ'];
        $doc = (new DireccionComercialLibro)->documento($sale, fn ($s) => $s);
        $this->assertSame(['nombre'=>'LA PAZ','codigo_sucursal'=>0,'punto_venta'=>0,
            'departamento'=>'LA PAZ','municipio'=>'LA PAZ'], $doc['oficina_facturacion']);
    }
}
