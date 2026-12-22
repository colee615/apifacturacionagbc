<?php

namespace App\Support;

/** Read-only classification for the invoice incident report. */
final class InvoiceIncidentReport
{
    public static function row(array $sale): ?array
    {
        $financial = $sale['financiero'] ?? FinancialSale::classify($sale);
        $state = strtoupper(trim((string) ($financial['estadoFiscal'] ?? FinancialSale::fiscalState($sale))));
        $state = preg_replace('/[\s-]+/', '_', $state) ?: 'SIN_ESTADO';
        $emissionState = strtoupper(trim((string) ($sale['estado_emision'] ?? '')));
        $emissionType = strtoupper(trim((string) ($sale['tipoEmisionSufe'] ?? $sale['tipo_emision_sufe'] ?? '')));
        if (in_array($state, ['SIN_ESTADO', 'NO_APLICA'], true)
            && preg_match('/OBSERVAD|RECHAZ|ERROR|FALLID|DESCARTAD|PENDIENT|EMISION_INCIERTA|EMITIENDO|EN_PROCESO|PROCESANDO/', $emissionState)) {
            $state = $emissionState;
        }
        $payment = strtolower(trim((string) ($financial['estadoPago'] ?? $sale['estado_pago'] ?? '')));
        $medium = (string) ($financial['medioPago'] ?? 'SIN DATO');

        $discardedWithIncident = str_contains($state, 'DESCARTAD') && preg_match('/RECHAZ|ERROR|FALLID/', $emissionState);
        if ((($financial['anulada'] ?? false) && !$discardedWithIncident)
            || ($financial['categoria'] ?? '') === 'OFICIAL'
            || strtoupper((string) ($sale['origenVentaTipo'] ?? '')) === 'ENTREGA_MANUAL') {
            return null;
        }

        $type = null;
        $reason = '';
        $verificationError = trim((string) ($sale['errorConsultaSefe'] ?? ''));
        if ($verificationError !== '') {
            $type = 'POR_VERIFICAR';
            $reason = $verificationError;
        } elseif (str_contains($state, 'OBSERVAD')) {
            $type = 'OBSERVADA';
            $reason = str_contains($state, 'ANULACION') ? 'Anulación observada' : 'Factura observada';
        } elseif (str_contains($state, 'RECHAZ') || ($discardedWithIncident && str_contains($emissionState, 'RECHAZ'))) {
            $type = 'RECHAZADA';
            $reason = $discardedWithIncident ? 'Rechazo descartado localmente' : 'Emisión rechazada';
        } elseif (preg_match('/ERROR|FALLID/', $state) || $discardedWithIncident) {
            $type = 'PENDIENTE';
            $reason = 'Error de emisión pendiente de verificación';
        } elseif (preg_match('/PENDIENT|RECEPCIONAD|EMISION_INCIERTA|EMITIENDO|EN_PROCESO|PROCESANDO|ANULACION_SOLICITADA/', $state)) {
            $type = 'PENDIENTE';
            $reason = str_contains($state, 'ANULACION') ? 'Anulación pendiente' : 'Procesamiento fiscal pendiente';
        } elseif ($state === 'CONTINGENCIA_CREADA') {
            // The event type records how the invoice was created. It does not
            // establish the current status in SEFE.
            $type = 'POR_VERIFICAR';
            $reason = 'Contingencia creada, estado actual de SEFE sin confirmar';
        } elseif (in_array($medium, ['QR', 'TARJETA NFC'], true)
            && in_array($payment, ['rechazado', 'rechazada', 'fallido'], true)
            && !($financial['documentoEmitido'] ?? false)) {
            $type = 'RECHAZADA';
            $reason = 'Pago rechazado o fallido sin factura vigente';
        } elseif (!($financial['pagoCancelado'] ?? false)
            && in_array($medium, ['QR', 'TARJETA NFC'], true)
            && in_array($payment, ['pendiente', 'pagado', 'confirmado'], true)
            && !($financial['documentoEmitido'] ?? false)) {
            $type = 'PENDIENTE';
            $reason = in_array($payment, ['pagado', 'confirmado'], true) ? 'Pago confirmado sin factura vigente' : 'Pago pendiente';
        } elseif (!($financial['pagoCancelado'] ?? false)
            && in_array($medium, ['QR', 'TARJETA NFC'], true)
            && $payment === 'pendiente' && ($financial['documentoEmitido'] ?? false)) {
            $type = 'PENDIENTE';
            $reason = 'Factura emitida con pago pendiente';
        }

        if ($type === null) {
            return null;
        }

        $branch = (array) ($sale['sucursal'] ?? []);
        $code = $branch['codigoSucursal'] ?? $sale['codigoSucursal'] ?? null;
        $point = $branch['puntoVenta'] ?? $sale['puntoVenta'] ?? null;
        $number = trim((string) (($sale['numeroFactura'] ?? '') ?: ($sale['numero_factura'] ?? '')));
        $amount = (int) ($financial['importeCentavos'] ?? FinancialSale::cents($sale['total'] ?? 0));
        $person = trim((string) data_get($sale, 'usuario.nombre', ''))
            ?: trim((string) data_get($sale, 'usuario.alias', ''))
            ?: trim((string) data_get($sale, 'usuario.email', ''))
            ?: trim((string) data_get($sale, 'usuario.carnet', ''));
        $customer = trim((string) ($sale['razonSocial'] ?? ''))
            ?: trim((string) data_get($sale, 'cliente.razonSocial', ''));

        return [
            'id' => $sale['id'] ?? null,
            'codigoSucursal' => is_numeric($code) ? (int) $code : null,
            'puntoVenta' => is_numeric($point) ? (int) $point : null,
            'regional' => trim((string) (($branch['departamento'] ?? '') ?: ($branch['nombre'] ?? '') ?: ($sale['departamento'] ?? ''))) ?: 'Sin regional',
            'fecha' => $sale['fecha'] ?? null,
            'numeroFactura' => in_array($number, ['', '-', '0'], true) ? null : $number,
            'codigoOrden' => trim((string) ($sale['codigoOrden'] ?? '')) ?: null,
            'persona' => $person ?: 'Sin usuario',
            'cliente' => $customer ?: 'Sin cliente',
            'medioPago' => $medium,
            'estadoFactura' => $state,
            'tipoEmision' => $emissionType !== '' ? $emissionType : null,
            'estadoPago' => $payment !== '' ? strtoupper($payment) : 'SIN EVIDENCIA',
            'tipo' => $type,
            'motivo' => $reason,
            'importeCentavos' => $amount,
            'importe' => $amount / 100,
        ];
    }

    public static function matchesScope(array $sale, ?int $branchCode, ?int $point): bool
    {
        $branch = (array) ($sale['sucursal'] ?? []);
        $code = $branch['codigoSucursal'] ?? $sale['codigoSucursal'] ?? null;
        $salePoint = $branch['puntoVenta'] ?? $sale['puntoVenta'] ?? null;
        return ($branchCode === null || (is_numeric($code) && (int) $code === $branchCode))
            && ($point === null || (is_numeric($salePoint) && (int) $salePoint === $point));
    }

    public static function build(iterable $sales, ?int $branchCode = null, ?int $point = null): array
    {
        $rows = [];
        $counts = ['OBSERVADA' => 0, 'RECHAZADA' => 0, 'PENDIENTE' => 0, 'POR_VERIFICAR' => 0];
        $total = 0;
        foreach ($sales as $sale) {
            $row = self::row($sale);
            if ($row === null) {
                continue;
            }
            if (($branchCode !== null && $row['codigoSucursal'] !== $branchCode)
                || ($point !== null && $row['puntoVenta'] !== $point)) {
                continue;
            }
            $rows[] = $row;
            $counts[$row['tipo']]++;
            $total += $row['importeCentavos'];
        }

        return ['incidencias' => $rows, 'resumen' => [
            'cantidad' => count($rows), 'porTipo' => $counts, 'importe' => $total / 100,
        ]];
    }
}
