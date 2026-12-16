<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DireccionComercialEvidenciaFiscal
{
    private function key(object $sale): string
    {
        return 'direccion-comercial:fiscal:v1:'.hash('sha256', implode('|', [
            $sale->id, $sale->codigoSeguimiento, $sale->cuf, $sale->numero_factura, $sale->total,
        ]));
    }

    public function get(object $sale): ?array
    {
        $data = Cache::store('file')->get($this->key($sale));
        return is_array($data) ? $data : null;
    }

    /** Consulta SEFE sin ejecutar la sincronización de ventas de la aplicación. */
    public function fetch(object $sale): bool
    {
        $base = rtrim((string) config('services.agetic.base_url'), '/');
        $token = (string) config('services.agetic.token');
        if (! str_starts_with($base, 'https://') || $token === '') {
            throw new RuntimeException('La conexión fiscal no está configurada.');
        }
        $response = Http::withToken($token)->acceptJson()->connectTimeout(10)->timeout(45)
            ->withOptions(['verify' => (bool) config('services.agetic.verify', true), 'allow_redirects' => false])
            ->get($base.'/consulta/'.rawurlencode($sale->codigoSeguimiento));
        if (! $response->successful()) throw new RuntimeException('SEFE respondió HTTP '.$response->status().'.');
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $response->body()) ?? '', true);
        $header = data_get($data, 'detalleFactura.cabecera');
        if (! is_array($header) || ! in_array(strtoupper((string) ($data['estado'] ?? '')), ['PROCESADO','PROCESADA','REGISTRADA_OFICIAL'], true)
            || (string) ($header['numeroFactura'] ?? '') !== (string) $sale->numero_factura
            || ! $sale->cuf || (string) ($header['cuf'] ?? '') !== (string) $sale->cuf
            || (string) ($header['codigoMoneda'] ?? '') !== '1'
            || ! is_numeric($header['montoTotalMoneda'] ?? null)
            || abs((float) $header['montoTotalMoneda'] - (float) $sale->total) > .01) return false;

        $allowed = ['numeroFactura','cuf','fechaEmision','codigoMoneda','montoTotalMoneda','codigoDocumentoSector',
            'codigoExcepcion','montoGiftCard','montoTasa','montoTotalSujetoIva','descuentoAdicional','montoIva',
            'importeIva','iva','totalPrecioNeto','codigoTipoDocumentoIdentidad','numeroDocumento','nombreRazonSocial','complemento'];
        $details = data_get($data, 'detalleFactura.detalle', []);
        $details = is_array($details) ? array_values(array_map(fn ($line) =>
            is_array($line) ? array_intersect_key($line, array_flip(['codigoProducto','subTotal'])) : [], $details)) : [];
        Cache::store('file')->put($this->key($sale), [
            'cabecera' => array_intersect_key($header, array_flip($allowed)), 'detalle' => $details,
        ], now()->addDays(90));
        return true;
    }
}
