<?php

namespace Tests\Unit;

use App\Support\InvoiceIncidentReport;
use PHPUnit\Framework\TestCase;

class InvoiceIncidentReportTest extends TestCase
{
    private function sale(array $overrides = []): array
    {
        return array_replace([
            'id' => 1,
            'estado_sufe' => 'PROCESADA',
            'estado_pago' => '',
            'metodoPago' => 1,
            'numeroFactura' => '7066',
            'codigoOrden' => 'VFC-0000014581',
            'total' => '25.10',
            'usuario' => ['nombre' => 'Ana Siles'],
            'razonSocial' => 'Cliente de prueba',
            'sucursal' => ['codigoSucursal' => 0, 'puntoVenta' => 0, 'departamento' => 'La Paz'],
        ], $overrides);
    }

    public function test_classifies_fiscal_incidents_and_missing_invoice_numbers(): void
    {
        foreach ([
            ['OBSERVADA', 'OBSERVADA'],
            ['ANULACION_OBSERVADA', 'OBSERVADA'],
            ['RECHAZADA', 'RECHAZADA'],
            ['ERROR', 'PENDIENTE'],
            ['RECEPCIONADA', 'PENDIENTE'],
            ['EMISION_INCIERTA', 'PENDIENTE'],
            ['ANULACION_SOLICITADA', 'PENDIENTE'],
        ] as [$state, $type]) {
            $row = InvoiceIncidentReport::row($this->sale(['estado_sufe' => $state, 'numeroFactura' => null]));
            $this->assertSame($type, $row['tipo'], $state);
            $this->assertNull($row['numeroFactura']);
            $this->assertSame('Ana Siles', $row['persona']);
            $this->assertSame('EFECTIVO', $row['medioPago']);
            $this->assertSame(2510, $row['importeCentavos']);
        }
    }

    public function test_unlinked_emission_status_and_payment_incidents_are_included(): void
    {
        $rejected = InvoiceIncidentReport::row($this->sale([
            'estado_sufe' => '', 'estado_emision' => 'RECHAZADA', 'numeroFactura' => null,
        ]));
        $this->assertSame('RECHAZADA', $rejected['tipo']);
        $discarded = InvoiceIncidentReport::row($this->sale([
            'estado_sufe' => 'DESCARTADA', 'estado_emision' => 'RECHAZADA',
        ]));
        $this->assertSame('RECHAZADA', $discarded['tipo']);
        $this->assertNull(InvoiceIncidentReport::row($this->sale(['estado_sufe' => 'DESCARTADA'])));

        foreach (['pendiente', 'pagado', 'confirmado'] as $payment) {
            $row = InvoiceIncidentReport::row($this->sale([
                'estado_sufe' => 'NO_APLICA', 'estado_pago' => $payment,
                'metodoPago' => 5, 'numeroFactura' => null,
            ]));
            $this->assertSame('PENDIENTE', $row['tipo'], $payment);
            $this->assertSame('QR', $row['medioPago']);
        }

        $failed = InvoiceIncidentReport::row($this->sale([
            'estado_sufe' => 'NO_APLICA', 'estado_pago' => 'fallido',
            'metodo_pago' => 'tarjeta', 'numeroFactura' => null,
        ]));
        $this->assertSame('RECHAZADA', $failed['tipo']);
        $this->assertSame('TARJETA NFC', $failed['medioPago']);

        $pendingPayment = InvoiceIncidentReport::row($this->sale(['metodoPago' => 5, 'estado_pago' => 'pendiente']));
        $this->assertSame('Factura emitida con pago pendiente', $pendingPayment['motivo']);
    }

    public function test_issued_annulled_and_documented_contingency_are_handled_separately(): void
    {
        $this->assertNull(InvoiceIncidentReport::row($this->sale()));
        $this->assertNull(InvoiceIncidentReport::row($this->sale(['estado_sufe' => 'ANULADA'])));
        $this->assertNull(InvoiceIncidentReport::row($this->sale(['estado_sufe' => 'REGISTRADA_OFICIAL'])));
        $contingency = InvoiceIncidentReport::row($this->sale([
            'estado_sufe' => 'CONTINGENCIA_CREADA', 'cuf' => 'CUF123',
        ]));
        $this->assertSame('PENDIENTE', $contingency['tipo']);
        $this->assertStringContainsString('regularización', $contingency['motivo']);
        $this->assertSame('PENDIENTE', InvoiceIncidentReport::row($this->sale([
            'estado_sufe' => 'CONTINGENCIA_CREADA', 'cuf' => '',
        ]))['tipo']);
    }

    public function test_created_contingencies_with_local_success_remain_in_the_pending_report(): void
    {
        $sale = $this->sale([
            'estado_sufe' => 'PROCESADA', 'tipoEmisionSufe' => 'CONTINGENCIA',
            'numeroFactura' => '8891', 'cuf' => 'CUF123',
        ]);
        $report = InvoiceIncidentReport::build([$sale]);
        $this->assertCount(1, $report['incidencias']);
        $this->assertSame(1, $report['resumen']['porTipo']['PENDIENTE']);
        $this->assertSame('8891', $report['incidencias'][0]['numeroFactura']);
        $this->assertStringContainsString('regularización', $report['incidencias'][0]['motivo']);

        $this->assertNull(InvoiceIncidentReport::row(array_replace($sale, ['tipoEmisionSufe' => 'EMISION'])));
        $this->assertNull(InvoiceIncidentReport::row(array_replace($sale, ['estado_sufe' => 'ANULADA'])));
        $this->assertSame('OBSERVADA', InvoiceIncidentReport::row(array_replace($sale, ['estado_sufe' => 'OBSERVADA']))['tipo']);
    }

    public function test_filters_branch_and_point_including_zero_and_sums_cents(): void
    {
        $rows = [
            $this->sale(['estado_sufe' => 'OBSERVADA', 'total' => '0.10']),
            $this->sale(['id' => 2, 'estado_sufe' => 'RECHAZADA', 'total' => '0.20']),
            $this->sale(['id' => 3, 'estado_sufe' => 'PENDIENTE', 'sucursal' => [
                'codigoSucursal' => 10, 'puntoVenta' => 1, 'departamento' => 'El Alto',
            ]]),
        ];
        $report = InvoiceIncidentReport::build($rows, 0, 0);
        $this->assertCount(2, $report['incidencias']);
        $this->assertSame(['OBSERVADA' => 1, 'RECHAZADA' => 1, 'PENDIENTE' => 0], $report['resumen']['porTipo']);
        $this->assertEquals(0.30, $report['resumen']['importe']);
        $this->assertCount(1, InvoiceIncidentReport::build($rows, 10, 1)['incidencias']);
        $this->assertCount(0, InvoiceIncidentReport::build($rows, 10, 0)['incidencias']);
    }
}
