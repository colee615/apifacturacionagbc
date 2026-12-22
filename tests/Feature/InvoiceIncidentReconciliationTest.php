<?php

namespace Tests\Feature;

use App\Services\InvoiceIncidentReportService;
use App\Services\SefeInvoiceStatusLookup;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InvoiceIncidentReconciliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.agetic.base_url' => 'https://sefe.test', 'services.agetic.token' => 'test-token']);
    }

    private function sale(int $id, array $overrides = []): array
    {
        return array_replace([
            'id' => $id,
            'codigoOrden' => 'VFC-'.$id,
            'codigoSeguimiento' => 'tracking'.$id,
            'numeroFactura' => (string) (4900 + $id),
            'cuf' => 'CUF'.$id,
            'estado_sufe' => 'PROCESADA',
            'tipoEmisionSufe' => 'CONTINGENCIA',
            'metodoPago' => 1,
            'total' => '20.00',
            'sucursal' => ['codigoSucursal' => 2, 'puntoVenta' => 0, 'departamento' => 'Cochabamba'],
        ], $overrides);
    }

    private function response(int $id, string $state): array
    {
        return [
            'estado' => $state, 'codFactura' => 'tracking'.$id, 'codigoOrden' => 'VFC-'.$id,
            'nroFactura' => (string) (4900 + $id), 'cuf' => 'CUF'.$id, 'tipoEvento' => 'CONTINGENCIA',
        ];
    }

    public function test_current_sefe_status_wins_over_the_historical_emission_type(): void
    {
        $states = [1 => 'PROCESADO', 2 => 'PENDIENTE', 3 => 'PROCESADO', 4 => 'OBSERVADO',
            5 => 'RECHAZADO', 6 => 'ANULADO', 7 => 'PROCESADO'];
        Http::fake(function ($request) use ($states) {
            $id = (int) str_replace('tracking', '', basename(parse_url($request->url(), PHP_URL_PATH)));
            if ($id === 7) return Http::response(array_replace($this->response($id, 'PROCESADO'), ['cuf' => 'OTRO-CUF']));
            return Http::response($this->response($id, $states[$id]));
        });

        $sales = [];
        foreach (array_keys($states) as $id) {
            $sales[] = $this->sale($id, $id === 3 ? ['estado_sufe' => 'OBSERVADA'] : []);
        }
        $report = app(InvoiceIncidentReportService::class)->build($sales);
        $this->assertSame(['2', '4', '5', '7'], array_map('strval', array_column($report['incidencias'], 'id')));
        $this->assertSame(['OBSERVADA' => 1, 'RECHAZADA' => 1, 'PENDIENTE' => 1, 'POR_VERIFICAR' => 1], $report['resumen']['porTipo']);
        $this->assertSame(6, $report['verificacionSefe']['verificadas']);
        $this->assertSame(1, $report['verificacionSefe']['sinVerificar']);
        Http::assertSentCount(7);
    }

    public function test_scope_and_local_payment_pending_are_preserved(): void
    {
        Http::fake(fn () => Http::response($this->response(1, 'PROCESADO')));
        $sales = [
            $this->sale(1),
            $this->sale(2, ['sucursal' => ['codigoSucursal' => 0, 'puntoVenta' => 0]]),
            $this->sale(3, ['codigoOrden' => null, 'codigoSeguimiento' => null, 'numeroFactura' => null,
                'cuf' => null, 'estado_sufe' => 'NO_APLICA', 'metodoPago' => 5, 'estado_pago' => 'pagado']),
        ];
        $report = app(InvoiceIncidentReportService::class)->build($sales, 2, 0);
        $this->assertCount(1, $report['incidencias']);
        $this->assertSame('PENDIENTE', $report['incidencias'][0]['tipo']);
        $this->assertSame('Pago confirmado sin factura vigente', $report['incidencias'][0]['motivo']);
        Http::assertSentCount(1);
    }

    public function test_only_selected_branches_are_queried(): void
    {
        Http::fake(fn () => Http::response($this->response(1, 'PROCESADO')));
        $sales = [
            $this->sale(1),
            $this->sale(2, ['sucursal' => ['codigoSucursal' => 0, 'puntoVenta' => 0]]),
        ];
        $service = app(InvoiceIncidentReportService::class);
        $report = $service->build($sales, null, null, ['002-0']);
        $this->assertSame(1, $report['verificacionSefe']['verificadas']);
        Http::assertSentCount(1);
        $empty = $service->build($sales, null, null, []);
        $this->assertSame(0, $empty['verificacionSefe']['consultadas']);
        Http::assertSentCount(1);
    }

    public function test_lookup_by_order_checks_the_document_identity(): void
    {
        Http::fake(fn () => Http::response($this->response(1, 'PROCESADO')));
        $report = app(InvoiceIncidentReportService::class)->build([$this->sale(1, ['codigoSeguimiento' => null])]);
        $this->assertCount(0, $report['incidencias']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/consulta/VFC-1?tipo=CO'));
    }

    public function test_unavailable_sefe_is_reported_separately_and_stops_further_lookups(): void
    {
        Http::fake(fn () => Http::response([], 429));
        $sales = array_map(fn ($id) => $this->sale($id), range(1, SefeInvoiceStatusLookup::BATCH_SIZE + 2));
        $report = app(InvoiceIncidentReportService::class)->build($sales);
        $this->assertSame(0, $report['resumen']['porTipo']['PENDIENTE']);
        $this->assertSame(count($sales), $report['resumen']['porTipo']['POR_VERIFICAR']);
        $this->assertSame(0, $report['verificacionSefe']['verificadas']);
        Http::assertSentCount(SefeInvoiceStatusLookup::BATCH_SIZE);
    }

    public function test_a_processed_invoice_does_not_hide_an_open_annulment_request(): void
    {
        Http::fake(fn () => Http::response($this->response(1, 'PROCESADO')));
        $report = app(InvoiceIncidentReportService::class)->build([
            $this->sale(1, ['estado_sufe' => 'ANULACION_SOLICITADA']),
        ]);
        $this->assertSame('PENDIENTE', $report['incidencias'][0]['tipo']);
        $this->assertSame('Anulación pendiente', $report['incidencias'][0]['motivo']);
    }
}
