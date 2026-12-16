<?php

namespace Tests\Feature;

use App\Services\DireccionComercialEvidenciaFiscal;
use App\Services\DireccionComercialFacturacion;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DireccionComercialLecturaTest extends TestCase
{
    public function test_routes_require_a_configured_token(): void
    {
        config(['direccion_comercial.token'=>'secret-test']);
        $this->getJson('/api/direccion-comercial/codigos?desde=2026-12-01&hasta=2026-12-02')->assertUnauthorized();
        $this->withToken('incorrect')->postJson('/api/direccion-comercial/consultar', ['codigos'=>['ABC']])->assertUnauthorized();
    }

    public function test_codes_and_fiscal_evidence_are_verified_before_caching(): void
    {
        $this->assertSame('EE123BO', DireccionComercialFacturacion::codigo(' SRVE-3-EE123BO '));
        config(['cache.stores.file'=>['driver'=>'array'], 'services.agetic.base_url'=>'https://sefe.test',
            'services.agetic.token'=>'test']);
        $sale = (object) ['id'=>1,'codigoSeguimiento'=>'TRACK','cuf'=>'CUF','numero_factura'=>'42','total'=>100];
        Http::fake(['*'=>Http::response(['estado'=>'PROCESADO','detalleFactura'=>['cabecera'=>[
            'numeroFactura'=>'42','cuf'=>'CUF','codigoMoneda'=>1,'montoTotalMoneda'=>100,'numeroDocumento'=>'123',
        ],'detalle'=>[]]])]);
        $store = new DireccionComercialEvidenciaFiscal();
        $this->assertTrue($store->fetch($sale));
        $this->assertSame('CUF', $store->get($sale)['cabecera']['cuf']);
        $sale->cuf = 'OTRO';
        $this->assertNull($store->get($sale));
        $this->assertFalse($store->fetch($sale));
    }

    public function test_tracking_codes_preserve_leading_zeroes(): void
    {
        $service = new DireccionComercialFacturacion();
        $method = new \ReflectionMethod($service, 'codigosUnicos');
        $this->assertSame(['012345', '12345'], $method->invoke($service, ['012345', '12345', '012345'])->all());
    }

    public function test_commercial_totals_use_the_invoiced_amount_for_each_guide(): void
    {
        config(['cache.stores.file'=>['driver'=>'array']]);
        $service = new DireccionComercialFacturacion();
        $method = new \ReflectionMethod($service, 'factura');
        $sale = (object) ['id'=>8,'codigoSeguimiento'=>'TRACK','cuf'=>'CUF','numero_factura'=>'42',
            'total'=>100,'contrato_cobro_estado'=>null];
        $cart = (object) ['id'=>1,'emitido_en'=>'2026-12-05','respuesta_emision'=>json_encode([
            'consultaSefe'=>['detalleFactura'=>['cabecera'=>['numeroFactura'=>'42','cuf'=>'CUF',
                'codigoMoneda'=>1,'montoTotalMoneda'=>100,'totalPrecioNeto'=>87,'iva'=>13]]],
        ])];
        $fact = $method->invoke($service, 'ABC', $sale, 100.0, $cart, collect());
        $this->assertSame(100.0, $fact['importe_facturado']);
        $this->assertArrayNotHasKey('neto_sin_iva', $fact);
        $line = $method->invoke($service, 'ABC', $sale, 40.0, null, collect());
        $this->assertSame(40.0, $line['importe_facturado']);
        $this->assertNull($line['cobro_venta']);
    }
}
