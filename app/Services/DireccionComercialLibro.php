<?php

namespace App\Services;

use App\Http\Controllers\VentaController;
use App\Support\FinancialSale;
use Illuminate\Support\Facades\DB;

final class DireccionComercialLibro
{
    private const REVERSO = '/\b(RETOUR|RETORNO|DEVOLUCI[ÓO]N|REEMBOLSO|REVERS[IÓO]+N|NOTA DE CR[EÉ]DITO)\b/iu';

    public function leer(string $desde, string $hasta): array
    {
        $duplicados = DB::table('ventas')->whereNotNull('cuf')->whereRaw("trim(cuf) <> ''")
            ->selectRaw('upper(trim(cuf)) as clave')->groupByRaw('upper(trim(cuf))')
            ->havingRaw('count(*) > 1')->pluck('clave')->flip();
        $motivos = DB::table('ventas')->whereNotNull('motivo')
            ->where('created_at', '>=', $desde)->where('created_at', '<', date('Y-m-d', strtotime($hasta.' +1 day')))
            ->pluck('motivo', 'id');
        $filas = [];
        $control = app(VentaController::class)->controlDireccionComercial($desde, $hasta,
            function (array $venta, callable $servicio) use (&$filas, $duplicados, $motivos) {
                $cuf = strtoupper(trim((string) ($venta['cuf'] ?? '')));
                $filas[] = $this->documento($venta, $servicio, $duplicados->has($cuf),
                    (string) $motivos->get($venta['id'] ?? '', ''));
            });
        return [
            'version' => 1, 'desde' => $desde, 'hasta' => $hasta, 'registros' => count($filas),
            'inicio_ventas' => substr((string) DB::table('ventas')->where('estado', 1)
                ->whereNotNull('cuf')->min('created_at'), 0, 10),
            'control' => [
                'movimientos' => (int) $control['cantidadVentasConAnuladas'],
                'total' => FinancialSale::cents($control['totalMonto']),
                'vendido' => FinancialSale::cents($control['totalMontoVendido']),
                'anulado' => FinancialSale::cents($control['totalMontoAnulado']),
                'ajuste' => FinancialSale::cents($control['totalMontoAjusteCabeceraDetalle']),
            ],
            'documentos' => $filas,
        ];
    }

    /** Solo se transmiten la referencia, dimensiones comerciales e importes en centavos. */
    public function documento(array $venta, callable $servicio, bool $duplicado = false, string $motivo = ''): array
    {
        $f = FinancialSale::classify($venta);
        $cuf = strtoupper(trim((string) ($venta['cuf'] ?? '')));
        $numero = trim((string) ($venta['numeroFactura'] ?? $venta['numero_factura'] ?? ''));
        $reverso = preg_match(self::REVERSO, ($venta['origenVentaTipo'] ?? '').' '.$motivo);
        $lineas = [];
        $ajuste = 0;
        foreach (FinancialSale::reconciledDetails($venta) as $item) {
            $item = (array) $item;
            $descripcion = (string) ($item['descripcion'] ?? $item['nombre_servicio'] ?? $item['titulo'] ?? 'SIN DETALLE');
            $importe = FinancialSale::detailCents(['detalle' => [$item]]);
            $esAjuste = ($item['tipoLinea'] ?? '') === 'conciliacion';
            if ($esAjuste) {
                $ajuste += $importe;
            } elseif ($importe < 0 || preg_match(self::REVERSO, $descripcion)) {
                $reverso = true;
            }
            $codigo = DireccionComercialFacturacion::codigo($item['codigo'] ?? '');
            $lineas[] = [
                'codigo' => preg_match('/^[A-Z0-9-]{1,100}$/D', $codigo) && !str_starts_with($codigo, 'ITEM-') ? $codigo : '',
                'servicio' => $esAjuste ? 'Ajuste de cabecera' : $servicio($descripcion),
                'importe' => $importe,
            ];
        }
        $estado = match (true) {
            $f['anulada'] => 'anulada',
            !empty($venta['anulada_at']) => 'anulacion_discrepante',
            $f['categoria'] === 'OFICIAL' => 'oficial',
            $duplicado => 'duplicada',
            $reverso || $f['importeCentavos'] < 0 => 'devolucion',
            $f['pagoCancelado'] => 'pago_cancelado',
            !$f['facturaVigente'] || $numero === '' || $cuf === '' => 'sin_respaldo',
            $ajuste !== 0 || empty($venta['detalle']) || !is_numeric($venta['total'] ?? null)
                || array_sum(array_column($lineas, 'importe')) !== $f['importeCentavos'] => 'ajuste',
            str_starts_with($f['estadoFiscal'], 'ANULACION_') => 'anulacion_pendiente',
            default => 'vigente',
        };

        return [
            'clave' => hash('sha256', $cuf !== '' ? 'cuf:'.$cuf : 'registro:'.json_encode([
                $venta['id'] ?? null, $venta['cartId'] ?? null, $venta['codigoSeguimiento'] ?? null, $venta['fecha'] ?? null,
            ])),
            'numero' => $numero, 'fecha' => substr((string) ($venta['fecha'] ?? ''), 0, 10),
            'referencia' => (string) ($venta['id'] ?? $venta['cartId'] ?? ''),
            'regional' => data_get($venta, 'regional.nombre'), 'oficina' => data_get($venta, 'sucursal.nombre'),
            'estado' => $estado, 'categoria' => $f['categoria'], 'importe' => $f['importeCentavos'],
            'vendido' => $f['incluidaEnTotalVendido'], 'ajuste' => $ajuste, 'lineas' => $lineas,
        ];
    }
}
