<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DireccionComercialFacturacion
{
    private const VIGENTES = ['PROCESADA', 'PROCESADO', 'FACTURADA', 'EMITIDO', 'REGISTRADA_OFICIAL'];
    private const TAMANO_PAGINA = 500;

    public static function codigo(?string $value): string
    {
        return preg_replace('/^SRVE-\d+-/', '', strtoupper(trim((string) $value))) ?? '';
    }

    private function codigosUnicos(array $codes): Collection
    {
        // Los ceros iniciales forman parte del código de seguimiento.
        return collect($codes)->map(fn ($code) => self::codigo($code))->uniqueStrict()->values();
    }

    private function codigoSql(): string
    {
        return "regexp_replace(upper(trim(d.codigo)), '^SRVE-[0-9]+-', '')";
    }

    private function ventasVigentes()
    {
        return DB::table('ventas as v')->where('v.estado', 1)->whereNull('v.anulada_at')
            ->whereIn(DB::raw('upper(trim(v.estado_sufe))'), self::VIGENTES)
            ->whereNotNull('v.numero_factura')->whereRaw("trim(v.numero_factura) <> ''");
    }

    public function codigos(string $desde, string $hasta, int $cursor): array
    {
        $ventas = $this->ventasVigentes()->where('v.id', '>', $cursor)
            ->whereExists(function ($q) use ($desde, $hasta): void {
                $q->selectRaw('1')->from('facturacion_carts as c')
                    ->whereNotNull('c.emitido_en')
                    ->where('c.emitido_en', '>=', \Carbon\Carbon::parse($desde)->subDay()->toDateString().' 00:00:00')
                    ->where('c.emitido_en', '<', \Carbon\Carbon::parse($hasta)->addDays(2)->toDateString().' 00:00:00')
                    ->where(function ($q): void {
                        $q->whereColumn('c.codigo_seguimiento', 'v.codigoSeguimiento')
                            ->orWhereColumn('c.codigo_seguimiento_fiscal', 'v.codigoSeguimiento');
                    });
            })->orderBy('v.id')->limit(self::TAMANO_PAGINA + 1)->pluck('v.id');

        $more = $ventas->count() > self::TAMANO_PAGINA;
        $ids = $ventas->take(self::TAMANO_PAGINA);
        $codes = $ids->isEmpty() ? [] : DB::table('detalle_ventas as d')->whereIn('d.venta_id', $ids)
            ->selectRaw($this->codigoSql().' as codigo')->distinct()->pluck('codigo')
            ->filter(fn ($code) => is_string($code) && preg_match('/^[A-Z0-9-]{1,100}$/D', $code))->values()->all();

        return ['codigos' => $codes, 'siguiente' => $more ? (int) $ids->last() : null];
    }

    public function consultar(array $codes): array
    {
        $codes = $this->codigosUnicos($codes);
        $matches = DB::table('detalle_ventas as d')->whereIn(DB::raw($this->codigoSql()), $codes)
            ->selectRaw($this->codigoSql().' as codigo, d.venta_id')->distinct()->limit(10001)->get();
        if ($matches->count() > 10000) {
            throw new \RuntimeException('La consulta tiene demasiadas coincidencias.');
        }
        $saleIds = $matches->pluck('venta_id')->unique()->values();
        $sales = $saleIds->isEmpty() ? collect() : DB::table('ventas')->whereIn('id', $saleIds)->get([
            'id', 'estado', 'anulada_at', 'estado_sufe', 'numero_factura', 'cuf', 'total',
            'codigoSeguimiento', 'origen_venta_tipo', 'motivo', 'contrato_cobro_estado',
            'contrato_cobro_total', 'contrato_cobro_retencion_importe', 'contrato_cobro_multa_importe',
            'contrato_pagos', 'contrato_pago_importe', 'contrato_pago_fecha',
        ])->keyBy('id');
        $lines = $saleIds->isEmpty() ? collect() : DB::table('detalle_ventas')->whereIn('venta_id', $saleIds)
            ->get(['venta_id', 'codigo', 'descripcion', 'precio', 'cantidad'])->groupBy('venta_id');
        $tracking = $sales->pluck('codigoSeguimiento')->filter(fn ($code) => $code !== null && trim((string) $code) !== '')->uniqueStrict()->values();
        $carts = $tracking->isEmpty() ? collect() : DB::table('facturacion_carts')
            ->where(function ($q) use ($tracking): void {
                $q->whereIn('codigo_seguimiento', $tracking)->orWhereIn('codigo_seguimiento_fiscal', $tracking);
            })->get(['id', 'codigo_seguimiento', 'codigo_seguimiento_fiscal', 'emitido_en', 'respuesta_emision']);
        $cartIndex = [];
        foreach ($carts as $cart) {
            if (! $cart->emitido_en) continue;
            foreach (array_unique([$cart->codigo_seguimiento, $cart->codigo_seguimiento_fiscal]) as $code) {
                if ($code) $cartIndex[$code][$cart->id] = $cart;
            }
        }
        $cartIds = $carts->pluck('id');
        $payments = $cartIds->isEmpty() ? collect() : DB::table('qhantuy_qr_payments')
            ->whereIn('qhantuy_cart_id', $cartIds)->where('payment_status', 'success')
            ->whereNotNull('paid_at')->where('checkout_currency', 'BOB')
            ->get(['qhantuy_cart_id', 'checkout_amount', 'paid_at'])->groupBy('qhantuy_cart_id');
        $byCode = $matches->groupBy('codigo');

        return $codes->map(function (string $code) use ($byCode, $sales, $lines, $cartIndex, $payments): array {
            $valid = [];
            $pending = false;
            foreach ($byCode->get($code, collect()) as $match) {
                $sale = $sales->get($match->venta_id);
                if (! $sale || $sale->anulada_at || ! $sale->estado) continue;
                $state = strtoupper(trim((string) $sale->estado_sufe));
                if (! in_array($state, self::VIGENTES, true)) {
                    if (! in_array($state, ['ANULADA', 'ANULADO'], true)) $pending = true;
                    continue;
                }
                if (! trim((string) $sale->numero_factura)) { $pending = true; continue; }
                $saleLines = $lines->get($sale->id, collect());
                if (preg_match('/\b(RETOUR|RETORNO|DEVOLUCI[ÓO]N)\b/iu',
                    implode(' ', [$sale->origen_venta_tipo, $sale->motivo, ...$saleLines->pluck('descripcion')->all()]))) continue;
                $amount = $saleLines->filter(fn ($line) => self::codigo($line->codigo) === $code)
                    ->sum(fn ($line) => round((float) $line->precio * (float) $line->cantidad, 2));
                if ($amount < 0 || $amount > (float) $sale->total + .01) { $pending = true; continue; }
                $linked = $cartIndex[$sale->codigoSeguimiento] ?? [];
                $cart = count($linked) === 1 ? reset($linked) : null;
                $valid[] = $this->factura($code, $sale, $amount, $cart, $payments);
            }
            if (count($valid) > 1) return ['codigo' => $code, 'estado' => 'ambigua'];
            if (count($valid) === 1 && ! $pending) return $valid[0];
            return ['codigo' => $code, 'estado' => $pending ? 'pendiente' : 'sin_factura'];
        })->all();
    }

    private function factura(string $code, object $sale, float $amount, ?object $cart, Collection $payments): array
    {
        $payload = $cart ? json_decode((string) $cart->respuesta_emision, true) : [];
        $header = data_get($payload, 'consultaSefe.detalleFactura.cabecera', []);
        $lines = data_get($payload, 'consultaSefe.detalleFactura.detalle', []);
        $cached = app(DireccionComercialEvidenciaFiscal::class)->get($sale);
        if ($cached) {
            $header = $cached['cabecera'] ?? $header;
            $lines = $cached['detalle'] ?? $lines;
        }
        $total = round((float) $sale->total, 2);
        $verified = is_array($header) && (string) ($header['numeroFactura'] ?? '') === (string) $sale->numero_factura
            && (! $sale->cuf || (string) ($header['cuf'] ?? '') === (string) $sale->cuf)
            && (string) ($header['codigoMoneda'] ?? '') === '1' && is_numeric($header['montoTotalMoneda'] ?? null)
            && abs((float) $header['montoTotalMoneda'] - $total) <= .01;
        $cartDate = $cart ? $this->fecha($cart->emitido_en) : null;
        $fiscalDate = $verified ? $this->fecha($header['fechaEmision'] ?? null) : null;
        $date = $cartDate && $fiscalDate && abs(strtotime($cartDate) - strtotime($fiscalDate)) > 86400
            ? null : ($fiscalDate ?? $cartDate);
        $net = $verified ? $this->neto($header, is_array($lines) ? $lines : [], $code, $total, $amount) : null;
        $identity = $verified && array_key_exists('codigoExcepcion', $header)
            && in_array($header['codigoExcepcion'], [null, '', 0, '0'], true)
            && in_array((string) ($header['codigoTipoDocumentoIdentidad'] ?? ''), ['1','2','3','4','5'], true)
            && trim((string) ($header['numeroDocumento'] ?? '')) !== ''
            && ! preg_match('/^0+$/D', trim((string) $header['numeroDocumento']));
        $paid = null;
        $paidAt = null;
        if ($cart) {
            $qr = $payments->get($cart->id, collect());
            if ($qr->count() === 1 && abs((float) $qr->first()->checkout_amount - $total) <= .01) {
                $paid = $total;
                $paidAt = $qr->first()->paid_at;
            }
        }
        if ($paid === null && strtoupper((string) $sale->contrato_cobro_estado) === 'COBRADO'
            && is_numeric($sale->contrato_cobro_total) && abs((float) $sale->contrato_cobro_total - $total) <= .01
            && (float) ($sale->contrato_cobro_retencion_importe ?? 0) === 0.0
            && (float) ($sale->contrato_cobro_multa_importe ?? 0) === 0.0) {
            $entries = json_decode((string) $sale->contrato_pagos, true);
            if (is_array($entries) && $entries && collect($entries)->every(fn ($p) =>
                is_numeric($p['importePagado'] ?? null) && (float) $p['importePagado'] > 0 && ! empty($p['fechaPago']))) {
                $sum = round(collect($entries)->sum('importePagado'), 2);
                if ($sum <= $total + .01) { $paid = $sum; $paidAt = collect($entries)->max('fechaPago'); }
            } elseif (is_numeric($sale->contrato_pago_importe) && $sale->contrato_pago_fecha
                && (float) $sale->contrato_pago_importe > 0 && (float) $sale->contrato_pago_importe <= $total + .01) {
                $paid = (float) $sale->contrato_pago_importe;
                $paidAt = $sale->contrato_pago_fecha;
            }
        }

        return [
            'codigo' => $code, 'estado' => 'verificada', 'venta_id' => (string) $sale->id,
            'numero_factura' => (string) $sale->numero_factura, 'cuf' => $sale->cuf,
            'fecha_factura' => $date, 'importe_facturado' => round($amount, 2), 'neto_sin_iva' => $net,
            'total_venta' => $total, 'cobro_venta' => $paid, 'fecha_cobro' => $paidAt,
            'cliente_fiscal_tipo' => $identity ? (string) $header['codigoTipoDocumentoIdentidad'] : null,
            'cliente_fiscal_documento' => $identity ? trim((string) $header['numeroDocumento']) : null,
            'cliente_fiscal_nombre' => $identity ? ($header['nombreRazonSocial'] ?? null) : null,
            'cliente_fiscal_complemento' => $identity ? ($header['complemento'] ?? null) : null,
        ];
    }

    private function fecha(mixed $value): ?string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $value, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;
        return substr((string) $value, 0, 10);
    }

    private function neto(array $h, array $lines, string $code, float $total, float $amount): ?float
    {
        if (abs($total - $amount) <= .01) {
            if (is_numeric($h['totalPrecioNeto'] ?? null) && is_numeric($h['iva'] ?? null)) {
                $net = (float) $h['totalPrecioNeto'];
                $tax = (float) $h['iva'];
                if ($net >= 0 && $tax >= 0 && abs($net + $tax - $total) <= .01) return round($net, 2);
                return null;
            }
            foreach (['montoIva', 'importeIva'] as $key) {
                if (isset($h[$key]) && is_numeric($h[$key]) && $h[$key] >= 0 && $h[$key] <= $total)
                    return round($total - (float) $h[$key], 2);
            }
        }
        $until = config('direccion_comercial.iva_incluido_hasta');
        $date = $this->fecha($h['fechaEmision'] ?? null);
        if (! $until || ! $date || $date > $until || (string) ($h['codigoDocumentoSector'] ?? '') !== '1'
            || ! array_key_exists('codigoExcepcion', $h) || ! in_array($h['codigoExcepcion'], [null,'',0,'0',1,'1'], true)
            || ! array_key_exists('montoGiftCard', $h) || (float) $h['montoGiftCard'] !== 0.0
            || (float) ($h['montoTasa'] ?? 0) !== 0.0 || ! is_numeric($h['montoTotalSujetoIva'] ?? null)
            || abs((float) $h['montoTotalSujetoIva'] - $total) > .01) return null;
        $invoiceNet = round($total - round($total * .13, 2), 2);
        if (abs($total - $amount) <= .01) return $invoiceNet;
        if (! array_key_exists('descuentoAdicional', $h) || (float) $h['descuentoAdicional'] !== 0.0 || ! $lines) return null;
        $sum = $matched = $tax = 0;
        $items = [];
        foreach (array_values($lines) as $index => $line) {
            if (! is_numeric($line['subTotal'] ?? null) || (float) $line['subTotal'] < 0) return null;
            $cents = (int) round((float) $line['subTotal'] * 100);
            $match = self::codigo($line['codigoProducto'] ?? '') === $code;
            $part = intdiv($cents * 13, 100);
            $items[] = ['cents'=>$cents, 'tax'=>$part, 'remainder'=>($cents * 13) % 100, 'match'=>$match, 'index'=>$index];
            $sum += $cents; $tax += $part;
            if ($match) $matched += $cents;
        }
        $remaining = (int) round(($total - $invoiceNet) * 100) - $tax;
        if ($sum !== (int) round($total * 100) || $matched !== (int) round($amount * 100)
            || $matched <= 0 || $remaining < 0 || $remaining > count($items)) return null;
        usort($items, fn ($a, $b) => ($b['remainder'] <=> $a['remainder']) ?: ($a['index'] <=> $b['index']));
        for ($i = 0; $i < $remaining; $i++) $items[$i]['tax']++;
        return array_sum(array_map(fn ($item) => $item['match'] ? $item['cents'] - $item['tax'] : 0, $items)) / 100;
    }
}
