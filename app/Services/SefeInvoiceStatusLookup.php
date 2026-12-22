<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Read-only SEFE lookups for the incident report. */
final class SefeInvoiceStatusLookup
{
    public const BATCH_SIZE = 8;

    private function target(array $sale): ?array
    {
        $tracking = trim((string) ($sale['codigoSeguimiento'] ?? ''));
        if ($this->validIdentifier($tracking) && !str_starts_with(strtolower($tracking), 'pendiente-')) {
            return ['id' => $tracking, 'byOrder' => false];
        }

        $order = trim((string) ($sale['codigoOrden'] ?? ''));
        $state = strtoupper((string) data_get($sale, 'financiero.estadoFiscal', ''));
        if ($this->validIdentifier($order)
            && (data_get($sale, 'financiero.documentoEmitido', false)
                || preg_match('/CONTINGENCIA|OBSERVAD|RECHAZ|RECEPCIONAD|EMISION_INCIERTA|PENDIENT/', $state))) {
            return ['id' => $order, 'byOrder' => true];
        }

        return null;
    }

    private function validIdentifier(string $value): bool
    {
        return !in_array($value, ['', '-', '0'], true)
            && (bool) preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value);
    }

    /**
     * The endpoint is read-only. Results are checked against the local
     * tracking, order, invoice number and CUF when those identifiers exist.
     */
    public function fetch(array $sales, ?string $skipReason = null): array
    {
        if (count($sales) > self::BATCH_SIZE) {
            throw new \InvalidArgumentException('El lote excede el tamaño permitido.');
        }

        $results = [];
        $targets = [];
        foreach ($sales as $index => $sale) {
            $target = $this->target($sale);
            $results[$index] = ['estado' => null, 'error' => null, 'consultada' => false, 'sinCodigo' => $target === null];
            if ($target !== null) {
                $targets[$index] = $target;
            }
        }
        if ($targets === []) {
            return ['resultados' => $results, 'detener' => null];
        }

        if ($skipReason !== null) {
            foreach ($targets as $index => $target) {
                $results[$index]['error'] = $skipReason;
            }
            return ['resultados' => $results, 'detener' => $skipReason];
        }

        $base = rtrim((string) config('services.agetic.base_url'), '/');
        $token = (string) config('services.agetic.token');
        if (!str_starts_with($base, 'https://') || $token === '') {
            $reason = 'Conexión con SEFE sin configurar';
            foreach ($targets as $index => $target) {
                $results[$index]['error'] = $reason;
            }
            return ['resultados' => $results, 'detener' => $reason];
        }

        try {
            $responses = Http::pool(function ($pool) use ($targets, $base, $token) {
                $requests = [];
                foreach ($targets as $index => $target) {
                    $request = $pool->as((string) $index)->withToken($token)->acceptJson()
                        ->connectTimeout(5)->timeout(12)
                        ->withOptions([
                            'verify' => (bool) config('services.agetic.verify', true),
                            'allow_redirects' => false,
                            'force_ip_resolve' => 'v4',
                        ]);
                    $requests[] = $request->get(
                        $base.'/consulta/'.rawurlencode($target['id']),
                        $target['byOrder'] ? ['tipo' => 'CO'] : []
                    );
                }
                return $requests;
            });
        } catch (Throwable) {
            $responses = [];
        }

        $stop = null;
        $failed = 0;
        foreach ($targets as $index => $target) {
            $results[$index]['consultada'] = true;
            $response = $responses[$index] ?? null;
            if (!$response instanceof Response) {
                $results[$index]['error'] = 'No se pudo consultar SEFE';
                $failed++;
                continue;
            }
            if (!$response->successful()) {
                $status = $response->status();
                $results[$index]['error'] = 'SEFE no confirmó el estado (HTTP '.$status.')';
                if (in_array($status, [401, 403, 429], true)) {
                    $stop = $results[$index]['error'];
                }
                if ($status >= 500) {
                    $failed++;
                }
                continue;
            }

            $body = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $response->body()) ?? '', true);
            $state = strtoupper(trim((string) (is_array($body) ? ($body['estado'] ?? '') : '')));
            if (!in_array($state, ['PROCESADO', 'PENDIENTE', 'OBSERVADO', 'RECHAZADO', 'ANULADO'], true)
                || !$this->matches($sales[$index], $target, is_array($body) ? $body : [], $state)) {
                $results[$index]['error'] = 'Respuesta de SEFE sin estado o identidad verificable';
                continue;
            }
            $results[$index]['estado'] = $state;
        }
        if ($failed === count($targets)) {
            $stop = 'SEFE no está disponible para verificar los estados';
        }
        return ['resultados' => $results, 'detener' => $stop];
    }

    private function matches(array $sale, array $target, array $body, string $state): bool
    {
        $expectedOrder = trim((string) ($sale['codigoOrden'] ?? ''));
        $actualOrder = trim((string) ($body['codigoOrden'] ?? ''));
        $actualTracking = trim((string) ($body['codFactura'] ?? ''));
        $number = trim((string) (($sale['numeroFactura'] ?? '') ?: ($sale['numero_factura'] ?? '')));
        $number = in_array($number, ['-', '0'], true) ? '' : $number;
        $actualNumber = trim((string) ($body['nroFactura'] ?? ''));
        $cuf = strtoupper(trim((string) ($sale['cuf'] ?? '')));
        $cuf = in_array($cuf, ['-', '0'], true) ? '' : $cuf;
        $actualCuf = strtoupper(trim((string) ($body['cuf'] ?? '')));

        if ($target['byOrder'] && $actualOrder !== $target['id']) return false;
        if (!$target['byOrder'] && $actualTracking !== '' && $actualTracking !== $target['id']) return false;
        if ($expectedOrder !== '' && $actualOrder !== '' && $expectedOrder !== $actualOrder) return false;
        if ($number !== '' && $actualNumber !== '' && $number !== $actualNumber) return false;
        if ($cuf !== '' && $actualCuf !== '' && $cuf !== $actualCuf) return false;

        // A processed or annulled invoice must identify the same document.
        if (in_array($state, ['PROCESADO', 'ANULADO'], true)) {
            if (!$target['byOrder'] && $actualTracking !== $target['id']) return false;
            if ($expectedOrder !== '' && $actualOrder !== $expectedOrder) return false;
            if ($number !== '' && $actualNumber !== $number) return false;
            if ($cuf !== '' && $actualCuf !== $cuf) return false;
        }
        return true;
    }
}
