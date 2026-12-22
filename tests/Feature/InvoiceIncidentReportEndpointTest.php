<?php

namespace Tests\Feature;

use App\Http\Controllers\VentaController;
use App\Support\SufeSectorUnoValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvoiceIncidentReportEndpointTest extends TestCase
{
    private function setReportUser(object $user): void
    {
        $guard = new class($user) {
            public function __construct(private object $account) {}
            public function user(): object { return $this->account; }
        };
        Auth::shouldReceive('guard')->with('api')->andReturn($guard);
    }

    public function test_report_respects_period_branch_and_account_scope(): void
    {
        $this->setReportUser((object) [
            'email' => 'cajera@example.test', 'alias' => 'cajera', 'numero_carnet' => '123 45',
        ]);
        $controller = new IncidentReportTestController(new SufeSectorUnoValidator());
        $controller->rows = [
            ['id' => 1, 'estado_sufe' => 'OBSERVADA', 'total' => '10.50', 'numeroFactura' => '123',
                'sucursal' => ['codigoSucursal' => 0, 'puntoVenta' => 0]],
            ['id' => 2, 'estado_sufe' => 'RECHAZADA', 'total' => '20.00',
                'sucursal' => ['codigoSucursal' => 2, 'puntoVenta' => 0]],
        ];
        $request = Request::create('/admin/ventas/reportes/incidencias-facturas', 'GET', [
            'fechaInicio' => '2026-12-01', 'fechaFin' => '2026-12-22', 'codigoSucursal' => 0, 'puntoVenta' => 0,
        ]);
        $data = $controller->reporteIncidenciasFacturas($request)->getData(true);
        $this->assertSame('cuenta', $data['alcance']);
        $this->assertTrue($controller->seenFiscalMetadata);
        $this->assertSame('cajera@example.test', $controller->seenFilters['origen_usuario_email']);
        $this->assertSame('12345', $controller->seenFilters['origen_usuario_carnet']);
        $this->assertSame('2026-12-01', $controller->seenFilters['fechaInicio']);
        $this->assertCount(1, $data['incidencias']);
        $this->assertSame('123', $data['incidencias'][0]['numeroFactura']);
        $this->assertEquals(10.50, $data['resumen']['importe']);
    }

    public function test_regional_filter_is_applied_before_sefe_lookups(): void
    {
        $this->setReportUser((object) ['email' => 'cajera@example.test']);
        $controller = new IncidentReportTestController(new SufeSectorUnoValidator());
        $controller->rows = [
            ['id' => 1, 'estado_sufe' => 'OBSERVADA', 'total' => '10.00',
                'sucursal' => ['codigoSucursal' => 2, 'puntoVenta' => 0]],
            ['id' => 2, 'estado_sufe' => 'OBSERVADA', 'total' => '20.00',
                'sucursal' => ['codigoSucursal' => 1, 'puntoVenta' => 0]],
        ];
        $request = Request::create('/admin/ventas/reportes/incidencias-facturas', 'GET', [
            'fechaInicio' => '2026-12-22', 'fechaFin' => '2026-12-22',
            'filtrarAmbitos' => '1', 'ambitos' => ['002-0'],
        ]);
        $data = $controller->reporteIncidenciasFacturas($request)->getData(true);
        $this->assertCount(1, $data['incidencias']);
        $this->assertSame(1, $data['incidencias'][0]['id']);
    }

    public function test_reversed_period_is_rejected(): void
    {
        $controller = new IncidentReportTestController(new SufeSectorUnoValidator());
        $request = Request::create('/admin/ventas/reportes/incidencias-facturas', 'GET', [
            'fechaInicio' => '2026-12-22', 'fechaFin' => '2026-12-01',
        ]);
        $this->expectException(ValidationException::class);
        $controller->reporteIncidenciasFacturas($request);
    }
}

class IncidentReportTestController extends VentaController
{
    public array $rows = [];
    public array $seenFilters = [];
    public bool $seenFiscalMetadata = false;

    public function financialReportRows(array $filters, bool $includeFiscalMetadata = false): \Generator
    {
        $this->seenFilters = $filters;
        $this->seenFiscalMetadata = $includeFiscalMetadata;
        yield from $this->rows;
    }
}
