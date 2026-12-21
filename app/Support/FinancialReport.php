<?php

namespace App\Support;

final class FinancialReport
{
    public static function emptyTotals(): array
    {
        return array_fill_keys(['totalVendido', 'totalQrFacturado', 'totalTarjetaFacturada', 'totalEfectivoFacturado',
            'totalQrPorDetalle', 'totalTarjetaPorDetalle', 'totalEfectivoPorDetalle',
            'totalFacturasAnuladas', 'totalQrCancelado', 'totalQrPendiente',
            'totalQrPagadoPendienteFactura', 'totalTarjetaCancelado', 'totalTarjetaPendiente',
            'totalTarjetaPagadoPendienteFactura', 'totalEcaFacturado', 'totalContratosNoSumados',
            'totalOficial', 'totalNoIncluido', 'totalRegistros', 'diferenciaCabeceraDetalle',
            'diferenciaCabeceraDetalleQr', 'diferenciaCabeceraDetalleTarjeta', 'diferenciaCabeceraDetalleEfectivo',
            'totalContingencia'], 0.0)
            + array_fill_keys(['cantidadRegistros', 'facturadas', 'qrFacturadas', 'tarjetaFacturadas', 'electronicasFacturadas',
                'facturasAnuladas', 'qrCancelado', 'qrPendiente', 'qrPagadoPendienteFactura',
                'tarjetaCancelado', 'tarjetaPendiente', 'tarjetaPagadoPendienteFactura',
                'ecaFacturadas', 'contratosNoSumados', 'oficiales', 'observadas', 'cantidadContingencia'], 0);
    }

    public static function branchKey(array $sale): string
    {
        return (int) data_get($sale, 'sucursal.codigoSucursal', $sale['codigoSucursal'] ?? 0).'-'.(int) data_get($sale, 'sucursal.puntoVenta', $sale['puntoVenta'] ?? 0);
    }

    public static function totals(iterable $sales): array
    {
        return self::build($sales, 0)['resumen'];
    }

    public static function build(iterable $sales, int $issueLimit = 500, bool $includeInvoiceDetails = false): array
    {
        $summary = self::emptyTotals();
        $branches = $users = $days = $issues = $activeCufs = $activePayments = $seenPaidQr = $annulledPaidQr = $canceledPayments = [];
        $invoiceDetails = [];
        $issueCount = 0;
        $paidQrCents = 0;
        foreach ($sales as $sale) {
            $f = FinancialSale::classify($sale);
            $key = self::branchKey($sale);
            $branch = (array) ($sale['sucursal'] ?? []);
            $branches[$key] ??= self::emptyTotals() + ['codigoSucursal'=>(int) ($branch['codigoSucursal'] ?? 0), 'puntoVenta'=>(int) ($branch['puntoVenta'] ?? 0), 'nombre'=>$branch['departamento'] ?? $branch['nombre'] ?? $key];
            $userKey = $key.'|'.(string) data_get($sale,'usuario.id','sin-usuario');
            $users[$userKey] ??= self::emptyTotals() + ['usuario'=>$sale['usuario']??null, 'sucursal'=>$branch];
            $day = substr((string) ($sale['fecha'] ?? ''), 0, 10);
            $days[$day] ??= self::emptyTotals() + ['fecha'=>$day];
            $delta = self::emptyTotals();
            $amount = $f['importeCentavos'] /100.0;
            $detailCents = FinancialSale::detailCents($sale);
            $detailDifference = $f['importeCentavos'] - $detailCents;
            if ($includeInvoiceDetails && $f['incluidaEnTotalVendido']) {
                $invoiceNumber = trim((string) ($sale['numeroFactura'] ?? $sale['numero_factura'] ?? ''));
                $invoiceDetails[] = [
                    'numeroFactura' => $invoiceNumber !== '' ? $invoiceNumber : null,
                    'fecha' => $sale['fecha'] ?? null,
                    'usuario' => trim((string) data_get($sale, 'usuario.nombre', '')) ?: 'Sin usuario',
                    'sucursal' => $branch,
                    'estadoFiscal' => $f['estadoFiscal'],
                    'facturaEnContingencia' => $f['facturaEnContingencia'],
                    'total' => $amount,
                ];
            }
            $delta['cantidadRegistros'] = 1;
            $delta['totalRegistros'] = $amount;
            if ($f['incluidaEnTotalVendido']) {
                $delta['totalVendido'] = $amount;
                $delta['facturadas'] = 1;
                if ($f['facturaEnContingencia']) {
                    $delta['totalContingencia'] = $amount;
                    $delta['cantidadContingencia'] = 1;
                }
                if ($f['medioPago'] === 'QR') {
                    $delta['totalQrFacturado'] = $amount;
                    $delta['totalQrPorDetalle'] = $detailCents / 100.0;
                    $delta['diferenciaCabeceraDetalleQr'] = $detailDifference / 100.0;
                } elseif ($f['medioPago'] === 'TARJETA NFC') {
                    $delta['totalTarjetaFacturada'] = $amount;
                    $delta['totalTarjetaPorDetalle'] = $detailCents / 100.0;
                    $delta['diferenciaCabeceraDetalleTarjeta'] = $detailDifference / 100.0;
                } else {
                    $delta['totalEfectivoFacturado'] = $amount;
                    $delta['totalEfectivoPorDetalle'] = $detailCents / 100.0;
                    $delta['diferenciaCabeceraDetalleEfectivo'] = $detailDifference / 100.0;
                }
                $delta[match ($f['medioPago']) {
                    'QR' => 'qrFacturadas',
                    'TARJETA NFC' => 'tarjetaFacturadas',
                    default => 'electronicasFacturadas',
                }] = 1;
            } else {
                $delta['totalNoIncluido'] = $amount;
            }
            if ($f['anulada']) {
                $delta['totalFacturasAnuladas'] = $amount;
                $delta['facturasAnuladas'] = 1;
            } elseif ($f['documentoEmitido'] || $f['categoria']==='OFICIAL') {
                $field = ['CONTRATO'=>'totalContratosNoSumados','ECA'=>'totalEcaFacturado','OFICIAL'=>'totalOficial'][$f['categoria']] ?? null;
                if ($field) {
                    $delta[$field] = $amount;
                    $delta[['CONTRATO'=>'contratosNoSumados','ECA'=>'ecaFacturadas','OFICIAL'=>'oficiales'][$f['categoria']]] = 1;
                }
            }
            $paymentKey = $key.'|'.($sale['qr_transaction_id'] ?? $sale['cartId'] ?? $sale['origenVentaId'] ?? $sale['id'] ?? '');
            if (in_array($f['medioPago'], ['QR', 'TARJETA NFC'], true)) {
                $cancelTotalField = $f['medioPago'] === 'TARJETA NFC' ? 'totalTarjetaCancelado' : 'totalQrCancelado';
                $cancelCountField = $f['medioPago'] === 'TARJETA NFC' ? 'tarjetaCancelado' : 'qrCancelado';
                $pendingTotalField = $f['medioPago'] === 'TARJETA NFC' ? 'totalTarjetaPendiente' : 'totalQrPendiente';
                $pendingCountField = $f['medioPago'] === 'TARJETA NFC' ? 'tarjetaPendiente' : 'qrPendiente';
                $unbilledTotalField = $f['medioPago'] === 'TARJETA NFC' ? 'totalTarjetaPagadoPendienteFactura' : 'totalQrPagadoPendienteFactura';
                $unbilledCountField = $f['medioPago'] === 'TARJETA NFC' ? 'tarjetaPagadoPendienteFactura' : 'qrPagadoPendienteFactura';
                if ($f['pagoCancelado'] && ($f['medioPago'] === 'TARJETA NFC' || !isset($canceledPayments[$paymentKey]))) {
                    $delta[$cancelTotalField] = $amount;
                    $delta[$cancelCountField] = 1;
                    if ($f['medioPago'] === 'QR') $canceledPayments[$paymentKey] = true;
                }
                elseif (!$f['pagoCancelado'] && !$f['anulada'] && !$f['pagoConfirmado']) {
                    $delta[$pendingTotalField] = $amount;
                    $delta[$pendingCountField] = 1;
                }
                elseif (!$f['pagoCancelado'] && !$f['anulada'] && !$f['documentoEmitido']) {
                    $delta[$unbilledTotalField] = $amount;
                    $delta[$unbilledCountField] = 1;
                }
            }
            if (!$f['documentoEmitido'] && !$f['anulada'] && $f['categoria']!=='OFICIAL') $delta['observadas']=1;
            $delta['diferenciaCabeceraDetalle']=$detailDifference/100.0;
            foreach ($delta as $field=>$value) {
                foreach ([&$summary, &$branches[$key], &$users[$userKey], &$days[$day]] as &$bucket) {
                    $bucket[$field] = is_float($value) ? (FinancialSale::cents($bucket[$field]) + FinancialSale::cents($value))/100.0 : $bucket[$field]+$value;
                }
                unset($bucket);
            }
            $reasons=[];
            if ($detailDifference!==0) $reasons[]='DIFERENCIA_CABECERA_DETALLE';
            if (empty($sale['detalle'])) $reasons[]='SIN_DETALLE';
            if ($f['pagoCancelado'] && $f['documentoEmitido']) $reasons[]='FACTURA_VIGENTE_PAGO_CANCELADO';
            if ($f['motivoExclusion']==='PAGO_SIN_EVIDENCIA') $reasons[]='PAGO_SIN_EVIDENCIA';
            if ($f['motivoExclusion']==='PAGO_PENDIENTE' && $f['documentoEmitido']) $reasons[]='FACTURA_VIGENTE_PAGO_PENDIENTE';
            if ($f['pagoConfirmado'] && !$f['documentoEmitido'] && !$f['anulada'] && $f['categoria']==='NORMAL') $reasons[]='COBRO_SIN_FACTURA_VIGENTE';
            $cuf=trim((string)($sale['cuf']??''));
            $payment=trim((string)($sale['qr_transaction_id']??''));
            if ($f['documentoEmitido']) {
                if ($cuf!=='' && isset($activeCufs[$cuf])) $reasons[]='CUF_VIGENTE_DUPLICADO';
                if ($cuf!=='') $activeCufs[$cuf]=true;
                if ($f['medioPago']==='QR' && $payment!=='') {
                    if (isset($activePayments[$payment])) $reasons[]='QR_COMPARTIDO_ENTRE_FACTURAS_VIGENTES';
                    $activePayments[$payment]=true;
                }
            }
            if ($payment!=='' && $f['medioPago']==='QR' && $f['pagoConfirmado'] && !isset($seenPaidQr[$payment])) {
                $seenPaidQr[$payment] = true;
                $paidQrCents+=$f['importeCentavos'];
                if ($f['anulada']) {
                    $annulledPaidQr[$payment]=['ventaId'=>$sale['id']??null,'cartId'=>$sale['cartId']??$sale['origenVentaId']??null,
                        'fecha'=>$sale['fecha']??null,'numeroFactura'=>$sale['numeroFactura']??null,'codigoOrden'=>$sale['codigoOrden']??null,
                        'sucursal'=>$branch,'total'=>$amount,'diferenciaDetalle'=>$detailDifference/100.0,
                        'motivos'=>['QR_PAGADO_SOLO_FACTURAS_ANULADAS'],'financiero'=>$f];
                }
            }
            if ($reasons!==[]) {
                $issueCount++;
                if (count($issues)<$issueLimit) $issues[]=['ventaId'=>$sale['id']??null,'cartId'=>$sale['cartId']??$sale['origenVentaId']??null,
                    'fecha'=>$sale['fecha']??null,'numeroFactura'=>$sale['numeroFactura']??null,'codigoOrden'=>$sale['codigoOrden']??null,
                    'sucursal'=>$branch,'total'=>$amount,'diferenciaDetalle'=>$detailDifference/100.0,'motivos'=>$reasons,'financiero'=>$f];
            }
        }
        foreach ($annulledPaidQr as $payment => $row) {
            if (!isset($activePayments[$payment])) {
                $issueCount++;
                if (count($issues)<$issueLimit) $issues[]=$row;
            }
        }
        $finalizePaymentDifferences = static function (array &$totals): void {
            $totals['diferenciaMediosPago'] = (FinancialSale::cents($totals['totalVendido'])
                - FinancialSale::cents($totals['totalQrFacturado'])
                - FinancialSale::cents($totals['totalTarjetaFacturada'])
                - FinancialSale::cents($totals['totalEfectivoFacturado'])) / 100.0;
            $totals['diferenciaMediosPagoPorDetalle'] = (FinancialSale::cents($totals['totalVendido'])
                - FinancialSale::cents($totals['totalQrPorDetalle'])
                - FinancialSale::cents($totals['totalTarjetaPorDetalle'])
                - FinancialSale::cents($totals['totalEfectivoPorDetalle'])) / 100.0;
        };
        $finalizePaymentDifferences($summary);
        foreach ($branches as &$bucket) {
            $finalizePaymentDifferences($bucket);
        }
        unset($bucket);
        foreach ($users as &$bucket) {
            $finalizePaymentDifferences($bucket);
        }
        unset($bucket);
        foreach ($days as &$bucket) {
            $finalizePaymentDifferences($bucket);
        }
        unset($bucket);
        $summary['cantidadVentas']=$summary['facturadas'];
        ksort($branches); ksort($days);
        $report = ['version'=>FinancialSale::VERSION,'resumen'=>$summary,'sucursales'=>array_values($branches),'porUsuarios'=>array_values($users),'porFecha'=>array_values($days),
            'pagosQr'=>['cantidadTransaccionesIdentificadas'=>count($seenPaidQr),'importeVinculadoSinDuplicar'=>$paidQrCents/100.0,
                'alcance'=>'Importes asociados en la base local; requiere contraste con extracto bancario. No representa devoluciones.'],
            'incidencias'=>$issues,'meta'=>['cantidadIncidencias'=>$issueCount,'incidenciasTruncadas'=>$issueCount>count($issues),'limiteIncidencias'=>$issueLimit,
            'criterio'=>'Total vendido = efectivo + QR + tarjeta NFC con factura vigente o documento de contingencia creado y pago confirmado. La contingencia se incluye en el total y se muestra también por separado. Las columnas PorDetalle y diferenciaCabeceraDetalle comparan las líneas con el total de factura. Anuladas y pagos cancelados no suman. ECA, contratos y oficiales se informan por separado.']];
        if ($includeInvoiceDetails) {
            usort($invoiceDetails, fn ($left, $right) => strcmp((string) ($right['fecha'] ?? ''), (string) ($left['fecha'] ?? '')));
            $report['facturas'] = $invoiceDetails;
        }

        return $report;
    }
}
