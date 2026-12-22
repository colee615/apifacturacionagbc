<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Venta;
use App\Models\Notificacione;
use App\Support\FinancialSale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait StreamsServiceReports
{
    private static ?array $serviceReportCartColumnCache = null;

    /**
     * Reads report inputs in bounded batches. A cart is emitted only when it
     * has no fiscal sale visible in the current filters; linked fiscal sales
     * are emitted individually so reissues and annulments remain auditable.
     */
    private function mergedServiceReportVentaStream(
        array $filters,
        bool $includeAnnulled = false,
        bool $financialOnly = false,
        bool $contractsOnly = false,
        bool $includeContractNotes = false,
        bool $includeFiscalMetadata = false
    ): \Generator
    {
        $batchSize = 3000;
        $cartQuery = Schema::hasTable('facturacion_carts')
            ? $this->buildFacturacionCartReportQuery($filters)
            : null;
        if ($contractsOnly && $cartQuery) {
            $this->applyServiceContractCartCandidateFilter($cartQuery);
        }

        $ventasQuery = $this->applyVentaFilters(Venta::query(), $filters);
        if ($contractsOnly) {
            $this->applyServiceContractVentaCandidateFilter($ventasQuery);
            if (isset($filters['importeFactura'])) {
                // Totals may be stored as floating point values. Use a one-cent
                // window here; the report builder confirms the rounded amount.
                $importe = round((float) $filters['importeFactura'], 2);
                $rangoImporte = [max(0, $importe - 0.005), $importe + 0.005];
                $ventasQuery->whereBetween('total', $rangoImporte);
                $cartQuery?->whereBetween('total', $rangoImporte);
            }
        }
        if (!$includeAnnulled) {
            $ventasQuery->where(function ($query) {
                $query->whereRaw("upper(coalesce(estado_sufe, '')) in ('PROCESADA', 'REGISTRADA_OFICIAL', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA')")
                    ->orWhere(function ($contingency) {
                        $contingency->whereRaw("upper(coalesce(estado_sufe, '')) = 'CONTINGENCIA_CREADA'")
                            ->whereRaw("trim(coalesce(cast(numero_factura as varchar), '')) not in ('', '-', '0')")
                            ->whereRaw("trim(coalesce(cuf, '')) <> ''");
                    });
            });
        }

        if ($cartQuery && ! $includeAnnulled) {
            $cartQuery->whereRaw("upper(coalesce(estado_emision, '')) not in ('ANULADA', 'ANULADO')");
        }

        if ($cartQuery) {
            $lastCartId = 0;
            while (true) {
                $cartRows = (clone $cartQuery)
                    ->reorder()
                    ->where('id', '>', $lastCartId)
                    ->orderBy('id')
                    ->limit($batchSize)
                    ->select($this->serviceReportCartColumns())
                    ->get();

                if ($cartRows->isEmpty()) {
                    break;
                }

                $lastCartId = (int) $cartRows->last()->id;

                $cartIds = $cartRows->pluck('id')->map(fn ($id) => (string) $id)->all();
                // A linked invoice outside the period must not reappear as a cart sale.
                $linkedCartIds = Venta::query()->where('estado', 1)
                    ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                    ->whereIn(DB::raw('cast(origen_venta_id as varchar)'), $cartIds)
                    ->pluck('origen_venta_id')
                    ->map(fn ($id) => (string) $id)
                    ->flip()
                    ->all();

                $unlinkedCartRows = $cartRows
                    ->reject(fn ($cart) => isset($linkedCartIds[(string) $cart->id]))
                    ->values();

                if ($unlinkedCartRows->isEmpty()) continue;
                foreach ($this->mapServiceReportCartChunk($unlinkedCartRows, $includeAnnulled, $financialOnly, $includeFiscalMetadata) as $payload) {
                    yield $payload;
                }
                unset($cartRows);
            }
        }

        $ventaColumns = array_values(array_filter([
            'id', 'created_at', 'codigoOrden', 'codigoSeguimiento', 'numero_factura',
            'origen_venta_id', 'origen_venta_tipo', 'origen_usuario_id', 'origen_usuario_nombre',
            $this->hasOrigenUsuarioEmailColumn() ? 'origen_usuario_email' : null,
            $this->hasOrigenUsuarioAliasColumn() ? 'origen_usuario_alias' : null,
            $this->hasOrigenUsuarioCarnetColumn() ? 'origen_usuario_carnet' : null,
            'origen_sucursal_id', 'origen_sucursal_nombre',
            $this->hasOrigenSucursalCodigoColumn() ? 'origen_sucursal_codigo' : null,
            'codigoSucursal', 'puntoVenta', 'razonSocial', 'documentoIdentidad', 'codigoCliente',
            'total', 'estado_sufe', 'tipo_emision_sufe', 'cuf', 'url_pdf', 'url_xml',
            'metodoPago',
            'observacion_sufe', 'fecha_notificacion_sufe', 'departamento',
            Schema::hasColumn('ventas', 'canal_operativo') ? 'canal_operativo' : null,
            Schema::hasColumn('ventas', 'metodo_pago') ? 'metodo_pago' : null,
            Schema::hasColumn('ventas', 'canal_emision') ? 'canal_emision' : null,
            Schema::hasColumn('ventas', 'estado_pago') ? 'estado_pago' : null,
            Schema::hasColumn('ventas', 'estado_emision') ? 'estado_emision' : null,
            Schema::hasColumn('ventas', 'qr_transaction_id') ? 'qr_transaction_id' : null,
            Schema::hasColumn('ventas', 'anulada_at') ? 'anulada_at' : null,
            Schema::hasColumn('ventas', 'es_cuenta_por_cobrar') ? 'es_cuenta_por_cobrar' : null,
            Schema::hasColumn('ventas', 'empresa_nombre') ? 'empresa_nombre' : null,
            Schema::hasColumn('ventas', 'empresa_sigla') ? 'empresa_sigla' : null,
            Schema::hasColumn('ventas', 'empresa_codigo_cliente') ? 'empresa_codigo_cliente' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_numero') ? 'nota_factura_numero' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_pdf_path') ? 'nota_factura_pdf_path' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_documentos') ? 'nota_factura_documentos' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'notas_cobranza') ? 'notas_cobranza' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_pdf_nombre') ? 'nota_factura_pdf_nombre' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_pdf_mime') ? 'nota_factura_pdf_mime' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_pdf_size') ? 'nota_factura_pdf_size' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_importe') ? 'nota_factura_importe' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_fecha') ? 'nota_factura_fecha' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_subido_at') ? 'nota_factura_subido_at' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_subido_por_user_id') ? 'nota_factura_subido_por_user_id' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_subido_por_nombre') ? 'nota_factura_subido_por_nombre' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'nota_factura_subido_por_email') ? 'nota_factura_subido_por_email' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_estado') ? 'contrato_cobro_estado' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_retencion_porcentaje') ? 'contrato_cobro_retencion_porcentaje' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_retencion_importe') ? 'contrato_cobro_retencion_importe' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_multa_importe') ? 'contrato_cobro_multa_importe' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_total') ? 'contrato_cobro_total' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_importe_nota') ? 'contrato_cobro_importe_nota' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_pago_importe') ? 'contrato_pago_importe' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_pago_fecha') ? 'contrato_pago_fecha' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_pago_numero') ? 'contrato_pago_numero' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_pagos') ? 'contrato_pagos' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_documento_numero') ? 'contrato_cobro_documento_numero' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobro_documento_fecha') ? 'contrato_cobro_documento_fecha' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobrado_at') ? 'contrato_cobrado_at' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobrado_por_user_id') ? 'contrato_cobrado_por_user_id' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobrado_por_nombre') ? 'contrato_cobrado_por_nombre' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'contrato_cobrado_por_email') ? 'contrato_cobrado_por_email' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_documento_path') ? 'multa_documento_path' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_documento_nombre') ? 'multa_documento_nombre' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_documento_mime') ? 'multa_documento_mime' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_documento_size') ? 'multa_documento_size' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_numero') ? 'multa_numero' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_importe') ? 'multa_importe' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_fecha') ? 'multa_fecha' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_subido_at') ? 'multa_subido_at' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_subido_por_user_id') ? 'multa_subido_por_user_id' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_subido_por_nombre') ? 'multa_subido_por_nombre' : null,
            $includeContractNotes && Schema::hasColumn('ventas', 'multa_subido_por_email') ? 'multa_subido_por_email' : null,
        ]));

        $useDateCursor = ! empty($filters['fechaInicio']) || ! empty($filters['fechaFin']);
        $lastVentaId = 0;
        $lastVentaCreatedAt = null;
        while (true) {
            $ventaQuery = (clone $ventasQuery)->reorder();
            if ($useDateCursor && $lastVentaCreatedAt !== null) {
                $ventaQuery->where(function ($cursor) use ($lastVentaCreatedAt, $lastVentaId): void {
                    $cursor->where('created_at', '>', $lastVentaCreatedAt)
                        ->orWhere(function ($sameTimestamp) use ($lastVentaCreatedAt, $lastVentaId): void {
                            $sameTimestamp->where('created_at', '=', $lastVentaCreatedAt)
                                ->where('id', '>', $lastVentaId);
                        });
                });
            } else {
                $ventaQuery->where('id', '>', $lastVentaId);
            }
            $ventaQuery->orderBy($useDateCursor ? 'created_at' : 'id');
            if ($useDateCursor) {
                $ventaQuery->orderBy('id');
            }
            $ventaRows = $ventaQuery->limit($batchSize)->get($ventaColumns);

            if ($ventaRows->isEmpty()) {
                break;
            }

            $lastVenta = $ventaRows->last();
            $lastVentaId = (int) $lastVenta->id;
            $lastVentaCreatedAt = $useDateCursor && $lastVenta->created_at
                ? $lastVenta->created_at->format('Y-m-d H:i:s.u')
                : null;
            foreach ($this->mapServiceReportVentaChunk($ventaRows, $includeAnnulled, $financialOnly, $includeContractNotes, $includeFiscalMetadata) as $payload) {
                yield $payload;
            }
            unset($ventaRows);
        }
    }

    /**
     * Contract and ECA reports only need records whose detail can contain one
     * of those services. This is intentionally a broad SQL candidate filter;
     * exact description checks remain in buildContractCustomerReportFromVentas().
     */
    private function applyServiceContractCartCandidateFilter($query): void
    {
        if (! Schema::hasTable('facturacion_cart_items')
            || ! Schema::hasColumn('facturacion_cart_items', 'cart_id')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereExists(function ($items): void {
            $items->selectRaw('1')
                ->from('facturacion_cart_items as contract_item')
                ->whereColumn('contract_item.cart_id', 'facturacion_carts.id')
                ->where(function ($labels): void {
                    $this->addContractCandidateLabelConditions($labels, 'contract_item');
                });
        });
    }

    private function applyServiceContractVentaCandidateFilter($query): void
    {
        $hasSaleDetails = Schema::hasTable('detalle_ventas')
            && Schema::hasColumn('detalle_ventas', 'venta_id')
            && Schema::hasColumn('detalle_ventas', 'descripcion');
        $hasCartItems = Schema::hasTable('facturacion_cart_items')
            && Schema::hasColumn('facturacion_cart_items', 'cart_id');

        $query->where(function ($candidates) use ($hasSaleDetails, $hasCartItems): void {
            if ($hasSaleDetails) {
                $candidates->whereExists(function ($details): void {
                    $details->selectRaw('1')
                        ->from('detalle_ventas as contract_detail')
                        ->whereColumn('contract_detail.venta_id', 'ventas.id')
                        ->where(function ($labels): void {
                            $labels->whereRaw("lower(coalesce(contract_detail.descripcion, '')) like ?", ['%contrat%'])
                                ->orWhereRaw("lower(coalesce(contract_detail.descripcion, '')) like ?", ['%eca%']);
                        });
                });
            }

            if ($hasCartItems) {
                $fallback = function ($saleWithoutDetails) use ($hasSaleDetails): void {
                    $saleWithoutDetails->whereIn('ventas.origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote']);

                    if ($hasSaleDetails) {
                        $saleWithoutDetails->whereNotExists(function ($details): void {
                            $details->selectRaw('1')
                                ->from('detalle_ventas as existing_detail')
                                ->whereColumn('existing_detail.venta_id', 'ventas.id');
                        });
                    }

                    $saleWithoutDetails->whereExists(function ($items): void {
                        $items->selectRaw('1')
                            ->from('facturacion_cart_items as contract_item')
                            ->whereRaw('cast(contract_item.cart_id as varchar) = cast(ventas.origen_venta_id as varchar)')
                            ->where(function ($labels): void {
                                $this->addContractCandidateLabelConditions($labels, 'contract_item');
                            });
                    });
                };

                if ($hasSaleDetails) {
                    $candidates->orWhere($fallback);
                } else {
                    $fallback($candidates);
                }
            }

            if (! $hasSaleDetails && ! $hasCartItems) {
                $candidates->whereRaw('1 = 0');
            }
        });
    }

    private function addContractCandidateLabelConditions($query, string $alias): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        $hasCandidateColumns = false;
        foreach (['titulo', 'nombre_servicio'] as $column) {
            if (! Schema::hasColumn('facturacion_cart_items', $column)) {
                continue;
            }

            $wrapped = $grammar->wrap($alias.'.'.$column);
            $query->orWhere(function ($serviceLabels) use ($wrapped): void {
                $serviceLabels->whereRaw("lower(coalesce({$wrapped}, '')) like ?", ['%contrat%'])
                    ->orWhereRaw("lower(coalesce({$wrapped}, '')) like ?", ['%eca%']);
            });
            $hasCandidateColumns = true;
        }

        if (Schema::hasColumn('facturacion_cart_items', 'resumen_origen')) {
            $wrapped = $grammar->wrap($alias.'.resumen_origen->descripcion_servicio');
            $query->orWhere(function ($serviceLabels) use ($wrapped): void {
                $serviceLabels->whereRaw("lower(coalesce({$wrapped}, '')) like ?", ['%contrat%'])
                    ->orWhereRaw("lower(coalesce({$wrapped}, '')) like ?", ['%eca%']);
            });
            $hasCandidateColumns = true;
        }

        if (! $hasCandidateColumns) {
            $query->whereRaw('1 = 0');
        }
    }

    private function mapServiceReportCartChunk(Collection $cartRows, bool $includeAnnulled, bool $financialOnly = false, bool $includeFiscalMetadata = false): Collection
    {
        // Financial summaries only load item metadata needed to distinguish
        // contracts and ECA; they do not load full line amounts or recipients.
        $cartItemsMap = $financialOnly ? [] : $this->serviceReportCartItemsMapFromRows($cartRows);
        $financialCategoryMap = $financialOnly ? $this->serviceReportFinancialCategoryMapFromCartRows($cartRows) : [];
        $cartFiscalBackfillMap = $this->facturacionCartFiscalBackfillMap($cartRows);
        $seguimientos = $cartRows
            ->map(fn ($cart) => (string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')))
            ->filter()
            ->values()
            ->all();
        [$cartNotificationBackfillMap] = $this->serviceReportNotificationMaps($seguimientos);

        $payloads = $cartRows
            ->map(function ($cart) use ($cartItemsMap, $cartFiscalBackfillMap, $cartNotificationBackfillMap, $includeFiscalMetadata) {
                $linkedVenta = $cartFiscalBackfillMap[(string) $cart->id] ?? null;
                $tracking = (string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? ''));
                $notification = $cartNotificationBackfillMap[$tracking] ?? null;
                $payload = $this->mapFacturacionCartToVentaPayload(
                    $cart, $cartItemsMap[(int) $cart->id] ?? [], $linkedVenta, $notification, false
                );
                if ($includeFiscalMetadata) {
                    $payload['tipoEmisionSufe'] = $this->serviceReportEmissionType($notification?->detalle ?? null)
                        ?: strtoupper(trim((string) data_get($linkedVenta, 'tipo_emision_sufe', '')))
                        ?: $this->serviceReportEmissionType($cart->respuesta_emision ?? null);
                }
                return $payload;
            })
            ->map(function (array $payload) use ($cartFiscalBackfillMap, $financialCategoryMap, $financialOnly, $includeAnnulled) {
                $cartId = (int) ($payload['cartId'] ?? 0);
                if ($financialOnly && isset($financialCategoryMap[$cartId])) {
                    $payload['categoria_financiera'] = $financialCategoryMap[$cartId];
                }

                if ($includeAnnulled) {
                    $linkedVenta = (array) data_get($cartFiscalBackfillMap, (string) $cartId, []);
                    $payload['estado_sufe'] = strtoupper(trim((string) ($linkedVenta['estado_sufe'] ?? '')));
                    $payload['anulada_at'] = $linkedVenta['anulada_at'] ?? data_get($payload, 'anulacion.anuladaAt');
                }

                return $payload;
            })
            ->reject(fn (array $payload) => !$includeAnnulled && $this->shouldExcludeCartFromServiceReport($payload, $cartFiscalBackfillMap, false))
            ->map(function (array $payload) use ($includeAnnulled) {
                if ($includeAnnulled) {
                    $payload['anulada'] = $this->isServiceReportAnnulled($payload);
                    $payload['estadoFiscal'] = $this->serviceReportFiscalStatus($payload);
                    $payload['estadoPago'] = trim((string) ($payload['estado_pago'] ?? '')) !== ''
                        ? strtolower(trim((string) $payload['estado_pago']))
                        : null;
                    $payload['medioPago'] = FinancialSale::classify($payload)['medioPago'];
                    $payload['incluidaEnTotales'] = ! $payload['anulada'];
                }

                // These fields are not part of the service report response.
                unset(
                    $payload['respuesta_emision'], $payload['historial_qr'], $payload['qrCancelacion'],
                    $payload['tipo_documento'], $payload['mensaje_emision'], $payload['incidencia_revisada_at'],
                    $payload['incidencia_revisada_por'], $payload['incidencia_revision_nota'],
                    $payload['modalidad_facturacion'], $payload['anulacion']
                );

                return $payload;
            })
            ->values();

        return $financialOnly ? $payloads : $this->attachServiceReportRegional($payloads);
    }

    private function mapServiceReportVentaChunk(
        Collection $ventas,
        bool $includeAnnulled,
        bool $financialOnly = false,
        bool $includeNotaFactura = false,
        bool $includeFiscalMetadata = false
    ): Collection
    {
        // Keep financial summaries light, but retain the service category so
        // contract and ECA invoices are not counted as ordinary sales.
        $financialCategoryMaps = $financialOnly
            ? $this->serviceReportFinancialCategoryMapsFromRows($ventas)
            : ['venta' => [], 'cart' => []];
        $detalleMaps = $financialOnly
            ? ['detalle' => [], 'cart' => []]
            : $this->serviceReportDetalleMapsFromRows($ventas);
        $itemsCountMaps = $financialOnly ? ['detalle' => [], 'cart' => []] : $this->itemsCountMapsFromRows($ventas);
        $seguimientos = $financialOnly && ! $includeFiscalMetadata
            ? $ventas->filter(fn (Venta $venta) => trim((string) ($venta->numero_factura ?? '')) === '')->pluck('codigoSeguimiento')->all()
            : $ventas->pluck('codigoSeguimiento')->all();
        if ($financialOnly) {
            [$notificationsMap, $numeroFacturaMap] = $this->serviceReportNotificationMaps($seguimientos);
            if (! $includeFiscalMetadata) {
                $notificationsMap = [];
            }
            $bridgeRowsNeedingInvoiceFallback = $ventas->filter(function (Venta $venta) use ($numeroFacturaMap): bool {
                $tracking = trim((string) ($venta->codigoSeguimiento ?? ''));
                return trim((string) ($venta->numero_factura ?? '')) === ''
                    && ($tracking === '' || ! isset($numeroFacturaMap[$tracking]));
            });
            $numeroFacturaBridgeMap = $this->numeroFacturaMapFromBridgeCartRows($bridgeRowsNeedingInvoiceFallback);
        } else {
            [$notificationsMap, $numeroFacturaMap] = $this->serviceReportNotificationMaps($seguimientos);
            $numeroFacturaBridgeMap = $this->numeroFacturaMapFromBridgeCartRows($ventas);
        }
        $bridgeCartMetaMap = $this->bridgeCartMetaMapFromVentasRows($ventas, true, $includeFiscalMetadata);

        $payloads = $ventas->map(function (Venta $venta) use ($detalleMaps, $itemsCountMaps, $notificationsMap, $numeroFacturaMap, $numeroFacturaBridgeMap, $bridgeCartMetaMap, $financialCategoryMaps, $includeAnnulled, $financialOnly, $includeNotaFactura, $includeFiscalMetadata) {
            $ventaId = (int) $venta->id;
            $cartId = (int) ($venta->origen_venta_id ?? 0);
            $bridgeCart = in_array($venta->origen_venta_tipo, ['facturacion_cart', 'facturacion_cart_remote'], true)
                ? ($bridgeCartMetaMap[$cartId] ?? null) : null;
            $codigoSeguimiento = trim((string) ($venta->codigoSeguimiento ?? ''));
            $notification = $codigoSeguimiento !== '' ? ($notificationsMap[$codigoSeguimiento] ?? null) : null;
            $cuf = trim((string) ($venta->cuf ?? ''));
            if ($includeFiscalMetadata && $cuf === '') {
                $cuf = $this->serviceReportCufFromFiscalMetadata($notification?->detalle ?? null);
            }
            if ($includeFiscalMetadata && $cuf === '' && $bridgeCart) {
                $cuf = $this->serviceReportCufFromFiscalMetadata($bridgeCart->respuesta_emision ?? null);
            }
            $cufd = $includeFiscalMetadata
                ? $this->serviceReportCufdFromFiscalMetadata($notification?->detalle ?? null)
                : '';
            if ($includeFiscalMetadata && $cufd === '' && $bridgeCart) {
                $cufd = $this->serviceReportCufdFromFiscalMetadata($bridgeCart->respuesta_emision ?? null);
            }
            $status = $financialOnly ? null : $this->protocolStatusFromVentaNotification($venta, $notification);
            $numeroFactura = trim((string) (
                $venta->numero_factura
                ?: ($numeroFacturaMap[$codigoSeguimiento] ?? ($numeroFacturaBridgeMap[$cartId] ?? ''))
            ));
            $detalle = $detalleMaps['detalle'][$ventaId] ?? [];
            if ($detalle === [] && $cartId > 0) {
                $detalle = $detalleMaps['cart'][$cartId] ?? [];
            }
            $itemsCount = (int) ($itemsCountMaps['detalle'][$ventaId] ?? 0);
            if ($itemsCount === 0 && $cartId > 0) {
                $itemsCount = (int) ($itemsCountMaps['cart'][$cartId] ?? 0);
            }
            $notas = $includeNotaFactura ? $this->notasCobranzaActivas($this->notasCobranzaGuardadas($venta)) : [];
            $notasFactura = $this->notasCobranzaPayload($venta, $notas);

            $payload = [
                'id' => $venta->id,
                'fecha' => optional($venta->created_at)->format('Y-m-d H:i:s'),
                'codigoOrden' => $venta->codigoOrden,
                'codigoSeguimiento' => $venta->codigoSeguimiento,
                'numeroFactura' => $numeroFactura !== '' ? $numeroFactura : null,
                'numero_factura' => $numeroFactura !== '' ? $numeroFactura : null,
                'razonSocial' => $venta->razonSocial,
                'documentoIdentidad' => $venta->documentoIdentidad,
                'cliente' => [
                    'razonSocial' => $venta->razonSocial,
                    'documentoIdentidad' => $venta->documentoIdentidad,
                ],
                'origenVentaId' => $venta->origen_venta_id,
                'origenVentaTipo' => $venta->origen_venta_tipo,
                'usuario' => [
                    'id' => $venta->origen_usuario_id,
                    'nombre' => $venta->origen_usuario_nombre,
                    'email' => $venta->origen_usuario_email,
                    'alias' => $venta->origen_usuario_alias,
                    'carnet' => $venta->origen_usuario_carnet,
                ],
                'sucursal' => [
                    'id' => $venta->origen_sucursal_id,
                    'nombre' => $venta->origen_sucursal_nombre,
                    'codigoSucursal' => $venta->origen_sucursal_codigo ?: (int) $venta->codigoSucursal,
                    'puntoVenta' => (int) $venta->puntoVenta,
                    'departamento' => $venta->departamento,
                ],
                'detalle' => $detalle,
                'itemsCount' => $itemsCount,
                'cantidad' => max(1, $itemsCount ?: count($detalle)),
                'total' => (float) $venta->total,
                'cuf' => $cuf,
                'cufd' => $cufd,
                'metodoPago' => (int) ($venta->metodoPago ?? 0),
                'notaFactura' => $notasFactura[0] ?? null,
                'notasFactura' => $notasFactura,
                'multaFactura' => $includeNotaFactura ? $this->multaFacturaPayloadForVenta($venta, $notas) : null,
                'contratoCobro' => $includeNotaFactura ? $this->contratoCobroPayload($venta) : null,
                'canal_operativo' => $venta->canal_operativo ?? 'normal',
                'es_cuenta_por_cobrar' => (bool) ($venta->es_cuenta_por_cobrar ?? false),
                'empresa_nombre' => (string) ($venta->empresa_nombre ?? ''),
                'empresa_sigla' => (string) ($venta->empresa_sigla ?? ''),
                'empresaCodigoCliente' => (string) ($venta->empresa_codigo_cliente ?? ''),
                'status' => $status,
            ];

            if ($includeFiscalMetadata) {
                $payload['tipoEmisionSufe'] = $this->serviceReportEmissionType($notification?->detalle ?? null)
                    ?: strtoupper(trim((string) ($venta->tipo_emision_sufe ?? '')))
                    ?: $this->serviceReportEmissionType($bridgeCart->respuesta_emision ?? null);
            }

            $category = $financialCategoryMaps['venta'][$ventaId]
                ?? ($cartId > 0 ? ($financialCategoryMaps['cart'][$cartId] ?? null) : null);
            if ($financialOnly && $category !== null) {
                $payload['categoria_financiera'] = $category;
            }

            {
                $payload['estado_sufe'] = strtoupper(trim((string) ($venta->estado_sufe ?? '')));
                $payload['metodo_pago'] = strtolower(trim((string) ($venta->metodo_pago ?? $bridgeCart->metodo_pago ?? '')));
                $payload['qhantuy_payment_method'] = strtoupper(trim((string) ($bridgeCart->qhantuy_payment_method ?? 'QRSIMPLE')));
                $payload['canal_emision'] = strtolower(trim((string) ($venta->canal_emision ?? $bridgeCart->canal_emision ?? '')));
                $payload['estado_pago'] = strtolower(trim((string) ($venta->estado_pago ?? $bridgeCart->estado_pago ?? '')));
                $payload['estado_emision'] = strtoupper(trim((string) ($venta->estado_emision ?? $bridgeCart->estado_emision ?? '')));
                $payload['qr_transaction_id'] = $venta->qr_transaction_id ?? $bridgeCart->qr_transaction_id ?? null;
                $payload['anulada_at'] = $venta->anulada_at ?? null;
                $payload['anulada'] = $this->isServiceReportAnnulled($payload);
                $payload['estadoFiscal'] = $this->serviceReportFiscalStatus($payload);
                $payload['estadoPago'] = $payload['estado_pago'] !== '' ? $payload['estado_pago'] : null;
                $payload['medioPago'] = FinancialSale::classify($payload)['medioPago'];
                $payload['incluidaEnTotales'] = ! $payload['anulada'];
            }

            return $payload;
        })->values();

        return $financialOnly ? $payloads : $this->attachServiceReportRegional($payloads);
    }

    private function serviceReportEmissionType($metadata): string
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        if (!is_array($metadata)) {
            return '';
        }
        foreach (['tipoEmision', 'detalle.tipoEmision', 'datos.detalle.tipoEmision', 'factura.tipoEmision'] as $path) {
            $type = strtoupper(trim((string) data_get($metadata, $path, '')));
            if ($type !== '') {
                return $type;
            }
        }
        return '';
    }

    private function serviceReportCufFromFiscalMetadata($metadata): string
    {
        if (is_string($metadata)) {
            $decoded = json_decode($metadata, true);
            $metadata = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($metadata)) {
            return '';
        }

        $findCuf = function (array $value) use (&$findCuf): string {
            foreach ($value as $key => $item) {
                if (strtolower((string) $key) === 'cuf' && is_scalar($item)) {
                    $cuf = trim((string) $item);
                    if ($cuf !== '') {
                        return $cuf;
                    }
                }
                if (is_array($item)) {
                    $cuf = $findCuf($item);
                    if ($cuf !== '') {
                        return $cuf;
                    }
                }
            }

            return '';
        };

        return $findCuf($metadata);
    }

    private function serviceReportCufdFromFiscalMetadata($metadata): string
    {
        if (is_string($metadata)) {
            $decoded = json_decode($metadata, true);
            $metadata = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($metadata)) {
            return '';
        }

        $findCufd = function (array $value) use (&$findCufd): string {
            foreach ($value as $key => $item) {
                if (strtolower((string) $key) === 'cufd' && is_scalar($item)) {
                    $cufd = trim((string) $item);
                    if ($cufd !== '') {
                        return $cufd;
                    }
                }
                if (is_array($item)) {
                    $cufd = $findCufd($item);
                    if ($cufd !== '') {
                        return $cufd;
                    }
                }
            }

            return '';
        };

        return $findCufd($metadata);
    }

    private function serviceReportCartColumns(): array
    {
        if (self::$serviceReportCartColumnCache !== null) {
            return self::$serviceReportCartColumnCache;
        }

        $columns = [
            'id', 'created_at', 'emitido_en', 'respuesta_emision', 'codigo_orden',
            'codigo_seguimiento', 'codigo_seguimiento_fiscal', 'canal_emision', 'estado',
            'estado_pago', 'estado_emision', 'metodo_pago', 'qhantuy_payment_method', 'qr_transaction_id', 'tipo_documento',
            'numero_documento', 'razon_social', 'total', 'cantidad_items', 'origen_usuario_id',
            'origen_usuario_nombre', 'origen_usuario_email', 'origen_usuario_alias', 'origen_usuario_carnet',
            'origen_sucursal_id', 'origen_sucursal_codigo',
            'origen_sucursal_nombre', 'anulada_at', 'anulada_por_user_id', 'anulada_por_nombre',
            'anulada_por_email', 'anulacion_motivo', 'anulacion_tipo',
            'anulacion_autorizada_por_user_id', 'anulacion_autorizada_por_email', 'qr_cancelado_at',
            'qr_cancelado_por_user_id', 'qr_cancelado_por_nombre', 'qr_cancelado_por_email',
            'qr_cancelacion_motivo', 'qr_cancelacion_origen', 'qr_cancelacion_transaction_id',
            'qr_cancelacion_mensaje', 'mensaje_emision', 'incidencia_revisada_at',
            'incidencia_revisada_por', 'incidencia_revision_nota', 'modalidad_facturacion',
            'canal_operativo', 'es_cuenta_por_cobrar', 'empresa_nombre', 'empresa_sigla', 'empresa_codigo_cliente',
        ];
        $available = array_flip(Schema::getColumnListing('facturacion_carts'));
        return self::$serviceReportCartColumnCache = array_values(array_filter(
            array_unique($columns),
            fn ($column) => array_key_exists($column, $available)
        ));
    }

    private function serviceReportNotificationMaps(array $seguimientos): array
    {
        $seguimientos = array_values(array_unique(array_filter(array_map(
            fn ($value) => trim((string) $value),
            $seguimientos
        ))));
        if ($seguimientos === []) {
            return [[], []];
        }

        $notifications = [];
        $numeroFactura = [];
        $rows = Notificacione::query()
            ->whereIn('codigo_seguimiento', $seguimientos)
            ->orderByDesc('id')
            ->get(['id', 'codigo_seguimiento', 'estado', 'detalle']);

        foreach ($rows as $row) {
            $codigo = trim((string) $row->codigo_seguimiento);
            if ($codigo === '') {
                continue;
            }
            if (! array_key_exists($codigo, $notifications)) {
                $notifications[$codigo] = $row;
            }
            if (! array_key_exists($codigo, $numeroFactura)) {
                $numero = $this->extractNumeroFacturaFromDetalle((string) $row->detalle);
                if ($numero !== null) {
                    $numeroFactura[$codigo] = $numero;
                }
            }
        }

        return [$notifications, $numeroFactura];
    }

    private function serviceReportCartItemsMapFromRows(Collection $cartRows): array
    {
        if ($cartRows->isEmpty() || ! $this->hasFacturacionCartItemsTable()) {
            return [];
        }

        $cartIds = $cartRows->pluck('id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        if ($cartIds === []) {
            return [];
        }

        return DB::table('facturacion_cart_items')
            ->whereIn('cart_id', $cartIds)
            ->orderBy('id')
            ->get([
                'cart_id', 'id', 'codigo', 'titulo', 'nombre_servicio', 'nombre_destinatario',
                'origen_tipo', 'origen_id', 'resumen_origen', 'cantidad', 'monto_base',
                'monto_extras', 'total_linea',
            ])
            ->groupBy('cart_id')
            ->map(function ($items) {
                return collect($items)->map(function ($item) {
                    $resumen = json_decode((string) ($item->resumen_origen ?? ''), true);
                    if (! is_array($resumen)) {
                        $resumen = [];
                    }

                    $cantidad = (float) ($item->cantidad ?? 1);
                    $base = (float) ($item->monto_base ?? 0);
                    $extras = (float) ($item->monto_extras ?? 0);
                    $totalLinea = (float) ($item->total_linea ?? round(($base + $extras) * max(1, $cantidad), 2));
                    $descripcionServicio = trim((string) ($resumen['descripcion_servicio'] ?? ''));
                    $titulo = trim((string) ($item->titulo ?? ''));
                    $nombreServicio = trim((string) ($item->nombre_servicio ?? ''));
                    $descripcion = $descripcionServicio !== ''
                        ? $descripcionServicio
                        : ($titulo !== '' ? $titulo : ($nombreServicio !== '' ? $nombreServicio : 'Sin detalle'));

                    return [
                        'id' => (int) ($item->id ?? 0),
                        'codigo' => (string) (($item->codigo ?? '') !== '' ? $item->codigo : ('ITEM-'.(int) $item->id)),
                        'descripcion' => $descripcion,
                        'titulo' => $descripcion,
                        'nombre_servicio' => $nombreServicio !== '' ? $nombreServicio : $titulo,
                        'nombre_destinatario' => (string) ($item->nombre_destinatario ?? ''),
                        'origen_tipo' => (string) ($item->origen_tipo ?? ''),
                        'origen_id' => (int) ($item->origen_id ?? 0),
                        'resumen_origen' => $resumen,
                        'cantidad' => $cantidad,
                        'precio' => $base,
                        'monto_base' => $base,
                        'monto_extras' => $extras,
                        'total_linea' => $totalLinea,
                    ];
                })->values()->all();
            })
            ->toArray();
    }

    private function serviceReportFinancialCategoryMapFromCartRows(Collection $cartRows): array
    {
        $cartIds = $cartRows->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        return $this->serviceReportFinancialCategoryMapFromCartIds($cartIds);
    }

    private function serviceReportFinancialCategoryMapFromCartIds(array $cartIds): array
    {
        if ($cartIds === [] || ! $this->hasFacturacionCartItemsTable()) {
            return [];
        }

        $itemsByCart = DB::table('facturacion_cart_items')
            ->whereIn('cart_id', $cartIds)
            ->orderBy('id')
            ->get(['cart_id', 'codigo', 'titulo', 'nombre_servicio', 'resumen_origen'])
            ->groupBy('cart_id');

        $categories = [];
        foreach ($itemsByCart as $cartId => $items) {
            $details = $items->map(function ($item) {
                $summary = json_decode((string) ($item->resumen_origen ?? ''), true);
                if (! is_array($summary)) {
                    $summary = [];
                }

                return [
                    'codigo' => (string) ($item->codigo ?? ''),
                    'descripcion' => (string) ($summary['descripcion_servicio'] ?? ''),
                    'titulo' => (string) ($item->titulo ?? ''),
                    'nombre_servicio' => (string) ($item->nombre_servicio ?? ''),
                    'resumen_origen' => $summary,
                ];
            })->all();
            $category = FinancialSale::category(['detalle' => $details]);
            if ($category !== 'NORMAL') {
                $categories[(int) $cartId] = $category;
            }
        }

        return $categories;
    }

    private function serviceReportFinancialCategoryMapsFromRows(Collection $ventas): array
    {
        $ventaIds = $ventas->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $detailsByVenta = $ventaIds !== []
            ? DB::table('detalle_ventas')
                ->whereIn('venta_id', $ventaIds)
                ->orderBy('id')
                ->get(['venta_id', 'codigo', 'descripcion'])
                ->groupBy('venta_id')
            : collect();

        $ventaCategories = [];
        foreach ($detailsByVenta as $ventaId => $items) {
            $details = $items->map(fn ($item) => [
                'codigo' => (string) ($item->codigo ?? ''),
                'descripcion' => (string) ($item->descripcion ?? ''),
                'titulo' => (string) ($item->descripcion ?? ''),
                'nombre_servicio' => (string) ($item->descripcion ?? ''),
            ])->all();
            $category = FinancialSale::category(['detalle' => $details]);
            if ($category !== 'NORMAL') {
                $ventaCategories[(int) $ventaId] = $category;
            }
        }

        $salesWithDetails = array_fill_keys(
            $detailsByVenta->keys()->map(fn ($id) => (string) $id)->all(),
            true
        );
        $cartIdsWithoutVentaDetails = $ventas
            ->filter(function (Venta $venta) use ($salesWithDetails): bool {
                return in_array((string) ($venta->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true)
                    && ! isset($salesWithDetails[(string) $venta->id])
                    && is_numeric($venta->origen_venta_id ?? null);
            })
            ->pluck('origen_venta_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        return [
            'venta' => $ventaCategories,
            'cart' => $this->serviceReportFinancialCategoryMapFromCartIds($cartIdsWithoutVentaDetails),
        ];
    }

    private function serviceReportDetalleMapsFromRows(Collection $ventas): array
    {
        $ventaIds = $ventas->pluck('id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $detalleVentasMap = [];
        if ($ventaIds !== []) {
            $detalleVentasMap = DB::table('detalle_ventas')
                ->whereIn('venta_id', $ventaIds)
                ->orderBy('id')
                ->get(['venta_id', 'id', 'codigo', 'descripcion', 'cantidad', 'precio'])
                ->groupBy('venta_id')
                ->map(function ($items) {
                    return collect($items)->map(function ($item) {
                        $cantidad = (float) ($item->cantidad ?? 1);
                        $precio = (float) ($item->precio ?? 0);

                        return [
                            'id' => (int) ($item->id ?? 0),
                            'codigo' => (string) ($item->codigo ?? ''),
                            'descripcion' => (string) ($item->descripcion ?? 'Sin detalle'),
                            'titulo' => (string) ($item->descripcion ?? 'Sin detalle'),
                            'nombre_servicio' => (string) ($item->descripcion ?? 'Sin detalle'),
                            'nombre_destinatario' => null,
                            'origen_tipo' => 'detalle_venta',
                            'resumen_origen' => [],
                            'cantidad' => $cantidad,
                            'precio' => $precio,
                            'monto_base' => $precio,
                            'monto_extras' => 0.0,
                            'total_linea' => round($cantidad * $precio, 2),
                        ];
                    })->values()->all();
                })
                ->toArray();
        }

        $cartIds = $ventas
            ->filter(fn ($venta) => in_array((string) ($venta->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true))
            ->pluck('origen_venta_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $cartItemsMap = [];
        if ($cartIds !== [] && $this->hasFacturacionCartItemsTable()) {
            $cartItemsMap = DB::table('facturacion_cart_items')
                ->whereIn('cart_id', $cartIds)
                ->orderBy('id')
                ->get([
                    'cart_id', 'id', 'origen_tipo', 'origen_id', 'codigo', 'titulo',
                    'nombre_servicio', 'nombre_destinatario', 'resumen_origen', 'cantidad',
                    'monto_base', 'monto_extras', 'total_linea',
                ])
                ->groupBy('cart_id')
                ->map(function ($items) {
                    return collect($items)->map(function ($item) {
                        $resumen = json_decode((string) ($item->resumen_origen ?? ''), true);
                        if (! is_array($resumen)) {
                            $resumen = [];
                        }
                        $cantidad = (float) ($item->cantidad ?? 1);
                        $base = (float) ($item->monto_base ?? 0);
                        $extras = (float) ($item->monto_extras ?? 0);
                        $totalLinea = (float) ($item->total_linea ?? round(($base + $extras) * max(1, $cantidad), 2));
                        $descripcionServicio = trim((string) ($resumen['descripcion_servicio'] ?? ''));
                        $titulo = trim((string) ($item->titulo ?? ''));
                        $nombreServicio = trim((string) ($item->nombre_servicio ?? ''));
                        $descripcion = $descripcionServicio !== ''
                            ? $descripcionServicio
                            : ($titulo !== '' ? $titulo : ($nombreServicio !== '' ? $nombreServicio : 'Sin detalle'));

                        return [
                            'id' => (int) ($item->id ?? 0),
                            'codigo' => (string) (($item->codigo ?? '') !== '' ? $item->codigo : ('ITEM-'.(int) $item->id)),
                            'descripcion' => $descripcion,
                            'titulo' => $descripcion,
                            'nombre_servicio' => $nombreServicio !== '' ? $nombreServicio : $titulo,
                            'nombre_destinatario' => (string) ($item->nombre_destinatario ?? ''),
                            'origen_tipo' => (string) ($item->origen_tipo ?? ''),
                            'origen_id' => (int) ($item->origen_id ?? 0),
                            'resumen_origen' => $resumen,
                            'cantidad' => $cantidad,
                            'precio' => $base,
                            'monto_base' => $base,
                            'monto_extras' => $extras,
                            'total_linea' => $totalLinea,
                        ];
                    })->values()->all();
                })
                ->toArray();
        }

        return ['detalle' => $detalleVentasMap, 'cart' => $cartItemsMap];
    }

    private function attachServiceReportRegional(Collection $payloads): Collection
    {
        if ($payloads->isEmpty()) {
            return $payloads;
        }

        $regionalLookupRows = $payloads->map(fn (array $row) => [
            'origen_sucursal_codigo' => data_get($row, 'sucursal.codigoSucursal'),
            'codigoSucursal' => data_get($row, 'sucursal.codigoSucursal'),
        ]);
        $regionalMap = $this->kardexRegionalMap($regionalLookupRows);

        return $payloads->map(function (array $row) use ($regionalMap) {
            $codigoSucursal = trim((string) data_get($row, 'sucursal.codigoSucursal', ''));
            $regional = $regionalMap->get($codigoSucursal);
            $regionalNombre = $this->resolveKardexRegionalName([
                'origen_sucursal_departamento' => data_get($row, 'sucursal.departamento'),
                'origen_sucursal_nombre' => data_get($row, 'sucursal.nombre'),
            ], $regional);
            $row['regional'] = [
                'nombre' => $regionalNombre !== '-' ? $regionalNombre : 'SIN REGIONAL',
                'codigoSucursal' => data_get($row, 'sucursal.codigoSucursal'),
            ];

            return $row;
        })->values();
    }

    private function newServiceReportRowSpool(): array
    {
        return ['buffer' => [], 'paths' => [], 'rowCount' => 0];
    }

    private function appendServiceReportSpoolRow(array &$spool, array $row): void
    {
        $spool['buffer'][] = $row;
        $spool['rowCount']++;
        if (count($spool['buffer']) >= 5000) {
            $this->flushServiceReportSpool($spool);
        }
    }

    private function flushServiceReportSpool(array &$spool): void
    {
        if ($spool['buffer'] === []) {
            return;
        }

        usort($spool['buffer'], fn (array $left, array $right) =>
            (strtotime((string) ($right['fecha'] ?? '1970-01-01 00:00:00')) ?: 0)
            <=> (strtotime((string) ($left['fecha'] ?? '1970-01-01 00:00:00')) ?: 0)
        );
        $path = tempnam(sys_get_temp_dir(), 'service-report-rows-');
        if ($path === false) {
            throw new \RuntimeException('No se pudo crear el archivo temporal para el detalle del reporte.');
        }
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            @unlink($path);
            throw new \RuntimeException('No se pudo abrir el archivo temporal para el detalle del reporte.');
        }

        try {
            foreach ($spool['buffer'] as $row) {
                $serialized = serialize($row);
                $record = pack('N', strlen($serialized)).$serialized;
                $written = 0;
                while ($written < strlen($record)) {
                    $bytes = fwrite($handle, substr($record, $written));
                    if ($bytes === false || $bytes === 0) {
                        throw new \RuntimeException('No se pudo escribir el detalle temporal del reporte.');
                    }
                    $written += $bytes;
                }
            }
        } catch (\Throwable $exception) {
            fclose($handle);
            @unlink($path);
            throw $exception;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $spool['paths'][] = $path;
        $spool['buffer'] = [];
    }

    private function serviceReportDetailStreamResponse(array $filters, array $detail, array $spool)
    {
        unset($detail['rows']);

        return new StreamedResponse(function () use ($filters, $detail, $spool) {
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
            $handles = [];
            try {
                echo '{"filters":'.json_encode($filters, $flags).',"servicio":{';
                $firstField = true;
                foreach ($detail as $key => $value) {
                    if (! $firstField) {
                        echo ',';
                    }
                    echo json_encode((string) $key, $flags).':'.json_encode($value, $flags);
                    $firstField = false;
                }
                if (! $firstField) {
                    echo ',';
                }
                echo '"rows":[';

                $queue = new \SplPriorityQueue();
                $queue->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
                $sequence = 0;
                foreach ($spool['paths'] as $runIndex => $path) {
                    $handle = fopen($path, 'rb');
                    if ($handle === false) {
                        throw new \RuntimeException('No se pudo leer el detalle temporal del reporte.');
                    }
                    $handles[$runIndex] = $handle;
                    $row = $this->readServiceReportSpoolRow($handle);
                    if ($row === null) {
                        continue;
                    }
                    $timestamp = strtotime((string) ($row['fecha'] ?? '1970-01-01 00:00:00')) ?: 0;
                    $queue->insert(['run' => $runIndex, 'row' => $row], [$timestamp, -$sequence++]);
                }

                $firstRow = true;
                while (! $queue->isEmpty()) {
                    $entry = $queue->extract();
                    if (! $firstRow) {
                        echo ',';
                    }
                    echo json_encode($entry['data']['row'], $flags);
                    $firstRow = false;

                    $runIndex = $entry['data']['run'];
                    $row = $this->readServiceReportSpoolRow($handles[$runIndex]);
                    if ($row === null) {
                        continue;
                    }
                    $timestamp = strtotime((string) ($row['fecha'] ?? '1970-01-01 00:00:00')) ?: 0;
                    $queue->insert(['run' => $runIndex, 'row' => $row], [$timestamp, -$sequence++]);
                }
                echo ']}}';
            } finally {
                foreach ($handles as $handle) {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                }
                $this->deleteServiceReportSpool($spool);
            }
        }, 200, ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    private function readServiceReportSpoolRow($handle): ?array
    {
        $header = fread($handle, 4);
        if ($header === false || $header === '') {
            return null;
        }
        if (strlen($header) !== 4) {
            throw new \RuntimeException('El archivo temporal del detalle está incompleto.');
        }

        $length = unpack('Nlength', $header)['length'] ?? 0;
        if ($length <= 0) {
            return null;
        }

        $serialized = '';
        while (strlen($serialized) < $length) {
            $chunk = fread($handle, min(1024 * 1024, $length - strlen($serialized)));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('El archivo temporal del detalle está incompleto.');
            }
            $serialized .= $chunk;
        }

        $row = @unserialize($serialized, ['allowed_classes' => false]);

        if (! is_array($row)) {
            throw new \RuntimeException('El archivo temporal del detalle no contiene una fila válida.');
        }

        return $row;
    }

    private function deleteServiceReportSpool(array $spool): void
    {
        foreach ($spool['paths'] ?? [] as $path) {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
    }
}
