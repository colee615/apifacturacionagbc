<?php

namespace Tests\Feature;

use App\Http\Controllers\VentaController;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class DireccionComercialInicioTest extends TestCase
{
    public function test_first_valid_commercial_invoice_skips_official_and_annulled_months(): void
    {
        config(['direccion_comercial.token'=>'local-test', 'database.default'=>'inicio_test',
            'database.connections.inicio_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::statement('CREATE TABLE ventas (id INTEGER, cuf TEXT, estado INTEGER, created_at TEXT, motivo TEXT)');
        DB::table('ventas')->insert([
            ['id'=>1,'cuf'=>'A','estado'=>1,'created_at'=>'2020-01-02','motivo'=>null],
            ['id'=>2,'cuf'=>'B','estado'=>1,'created_at'=>'2020-02-03','motivo'=>null],
            ['id'=>3,'cuf'=>'C','estado'=>1,'created_at'=>'2020-03-04','motivo'=>null],
        ]);
        $controller = Mockery::mock(VentaController::class);
        $controller->shouldReceive('controlDireccionComercial')->andReturnUsing(function ($from, $to, $register) {
            foreach (DB::table('ventas')->whereBetween('created_at', [$from, $to])->get() as $sale) {
                $register(['id'=>$sale->id,'cuf'=>$sale->cuf,'fecha'=>$sale->created_at,
                    'estado_sufe'=>[1=>'REGISTRADA_OFICIAL',2=>'ANULADA',3=>'PROCESADA'][$sale->id],
                    'numeroFactura'=>(string) $sale->id,'total'=>10,
                    'detalle'=>[['descripcion'=>'EMS','total_linea'=>10]]], fn ($name) => $name);
            }
            return ['resumen'=>['cantidadVentasConAnuladas'=>0,'totalMonto'=>0,'totalMontoVendido'=>0,
                'totalMontoAnulado'=>0,'totalMontoAjusteCabeceraDetalle'=>0], 'servicios'=>[]];
        });
        $this->app->instance(VentaController::class, $controller);
        $url = '/api/direccion-comercial/inicio';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken('local-test')->getJson($url)->assertOk()->assertJsonPath('siguiente', '2020-01-03');
        $this->withToken('local-test')->getJson($url.'?desde=2020-01-03')->assertOk()->assertJsonPath('siguiente', '2020-02-04');
        $this->withToken('local-test')->getJson($url.'?desde=2020-02-04')->assertOk()->assertJsonPath('fecha', '2020-03-04');
    }
}
