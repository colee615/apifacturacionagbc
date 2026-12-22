<?php

namespace App\Services;

use App\Support\FinancialSale;
use App\Support\InvoiceIncidentReport;
use RuntimeException;

/** Reconciles report rows against current SEFE status without changing sales. */
final class InvoiceIncidentReportService
{
    public function __construct(private SefeInvoiceStatusLookup $lookup) {}

    public function build(iterable $sales, ?int $branchCode = null, ?int $point = null, ?array $allowedScopes = null): array
    {
        // Finish the read-only database snapshot before making network calls.
        // The temporary stream spills to disk for large periods and is closed below.
        $stream = fopen('php://temp/maxmemory:5242880', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('No se pudo preparar el reporte.');
        }

        $fields = array_flip([
            'id', 'fecha', 'numeroFactura', 'numero_factura', 'codigoOrden', 'codigoSeguimiento',
            'cuf', 'sucursal', 'codigoSucursal', 'puntoVenta', 'departamento', 'usuario',
            'razonSocial', 'cliente', 'origenVentaTipo', 'estado_emision', 'tipoEmisionSufe',
            'tipo_emision_sufe', 'total', 'financiero',
        ]);
        $verification = ['consultadas' => 0, 'verificadas' => 0, 'sinVerificar' => 0, 'sinCodigo' => 0];
        $stop = null;
        $allowed = $allowedScopes === null ? null : array_fill_keys($allowedScopes, true);

        try {
            foreach ($sales as $sale) {
                if (!InvoiceIncidentReport::matchesScope($sale, $branchCode, $point)) continue;
                if ($allowed !== null) {
                    $code = data_get($sale, 'sucursal.codigoSucursal', $sale['codigoSucursal'] ?? null);
                    $salePoint = data_get($sale, 'sucursal.puntoVenta', $sale['puntoVenta'] ?? null);
                    $salePoint = $salePoint === null || $salePoint === '' ? 0 : $salePoint;
                    $key = is_numeric($code) && is_numeric($salePoint)
                        ? str_pad((string) (int) $code, 3, '0', STR_PAD_LEFT).'-'.(int) $salePoint : '';
                    if (!isset($allowed[$key])) continue;
                }
                $financial = $sale['financiero'] ?? FinancialSale::classify($sale);
                if (($financial['categoria'] ?? '') === 'OFICIAL'
                    || strtoupper((string) ($sale['origenVentaTipo'] ?? '')) === 'ENTREGA_MANUAL'
                    || (($financial['anulada'] ?? false) && ($financial['estadoFiscal'] ?? '') !== 'DESCARTADA')) {
                    continue;
                }
                $row = array_intersect_key($sale, $fields);
                $row['financiero'] = $financial;
                $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ."\n";
                if (fwrite($stream, $line) !== strlen($line)) {
                    throw new RuntimeException('No se pudo guardar el detalle temporal del reporte.');
                }
            }

            rewind($stream);
            $reconciled = (function () use ($stream, &$verification, &$stop) {
                $batch = [];
                while (($line = fgets($stream)) !== false) {
                    $batch[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                    if (count($batch) === SefeInvoiceStatusLookup::BATCH_SIZE) {
                        foreach ($this->reconcile($batch, $verification, $stop) as $row) yield $row;
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    foreach ($this->reconcile($batch, $verification, $stop) as $row) yield $row;
                }
            })();

            $report = InvoiceIncidentReport::build($reconciled);
            $verification['consultadoEn'] = now()->toIso8601String();
            return $report + ['verificacionSefe' => $verification];
        } finally {
            fclose($stream);
        }
    }

    private function reconcile(array $sales, array &$verification, ?string &$stop): array
    {
        $lookup = $this->lookup->fetch($sales, $stop);
        $stop ??= $lookup['detener'];
        foreach ($sales as $index => &$sale) {
            $result = $lookup['resultados'][$index];
            if ($result['consultada']) $verification['consultadas']++;
            if ($result['sinCodigo']) $verification['sinCodigo']++;

            if ($result['estado'] !== null) {
                $verification['verificadas']++;
                $this->applyState($sale, $result['estado']);
            } elseif ($result['error'] !== null) {
                $verification['sinVerificar']++;
                $sale['errorConsultaSefe'] = $result['error'];
            } elseif (($sale['financiero']['documentoEmitido'] ?? false)
                || preg_match('/CONTINGENCIA|OBSERVAD|RECHAZ|RECEPCIONAD|EMISION_INCIERTA/',
                    (string) ($sale['financiero']['estadoFiscal'] ?? ''))) {
                $verification['sinVerificar']++;
                $sale['errorConsultaSefe'] = 'Sin código para verificar el documento en SEFE';
            }
        }
        unset($sale);
        return $sales;
    }

    private function applyState(array &$sale, string $remote): void
    {
        $local = (string) ($sale['financiero']['estadoFiscal'] ?? '');
        $state = match ($remote) {
            'PROCESADO' => 'PROCESADA',
            'PENDIENTE' => 'RECEPCIONADA',
            'OBSERVADO' => 'OBSERVADA',
            'RECHAZADO' => 'RECHAZADA',
            'ANULADO' => 'ANULADA',
        };
        // An invoice can remain processed while its annulment is in progress.
        if ($remote === 'PROCESADO' && in_array($local, ['ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true)) {
            $state = $local;
        } elseif ($remote === 'OBSERVADO' && str_starts_with($local, 'ANULACION_')) {
            $state = 'ANULACION_OBSERVADA';
        }

        $sale['financiero']['estadoFiscal'] = $state;
        $sale['financiero']['anulada'] = $state === 'ANULADA';
        $sale['financiero']['facturaVigente'] = in_array($state, FinancialSale::ACTIVE, true);
        $sale['financiero']['documentoEmitido'] = in_array($state, FinancialSale::ACTIVE, true);
    }
}
