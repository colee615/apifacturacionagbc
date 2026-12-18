<?php

namespace App\Services;

use App\Http\Controllers\VentaController;
use App\Support\FinancialSale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DireccionComercialLibro
{
    private const REVERSO = '/\b(RETOUR|RETORNO|DEVOLUCI[ÓO]N|REEMBOLSO|REVERS[IÓO]+N|NOTA DE CR[EÉ]DITO)\b/iu';

    /** Busca por día candidato con la misma clasificación fiscal usada por el tablero. */
    public function inicio(?string $desde = null): array
    {
        $limite = $desde ? Carbon::parse($desde, 'America/La_Paz')->toDateString() : null;
        $ventas = DB::table('ventas')->whereNotNull('cuf')->whereRaw("trim(cuf) <> ''");
        if ($limite) $ventas->where('created_at', '>=', $limite);
        $fechas = array_filter([$ventas->min('created_at')]);
        if (Schema::hasTable('facturacion_carts')) {
            $fecha = Schema::hasColumn('facturacion_carts', 'emitido_en') ? 'COALESCE(emitido_en, created_at)' : 'created_at';
            $carts = DB::table('facturacion_carts');
            if ($limite) $carts->whereRaw($fecha.' >= ?', [$limite]);
            $fechas = array_filter([...$fechas, $carts->selectRaw('MIN('.$fecha.') as fecha')->first()->fecha ?? null]);
        }
        $hoy = Carbon::now('America/La_Paz')->toDateString();
        if (!$fechas || ($primera = substr((string) min($fechas), 0, 10)) > $hoy) {
            return ['fecha'=>null, 'siguiente'=>null];
        }
        $dia = Carbon::parse($primera, 'America/La_Paz')->startOfDay();
        $primeraVigente = null;
        foreach ($this->leer($dia->toDateString(), $dia->toDateString())['documentos'] as $doc) {
            if ($doc['estado'] === 'vigente' && (!$primeraVigente || $doc['fecha'] < $primeraVigente)) {
                $primeraVigente = $doc['fecha'];
            }
        }
        return ['fecha'=>$primeraVigente, 'siguiente'=>$primeraVigente ? null : $dia->addDay()->toDateString()];
    }

    public function leer(string $desde, string $hasta): array
    {
        $duplicados = DB::table('ventas')->whereNotNull('cuf')->whereRaw("trim(cuf) <> ''")
            ->selectRaw('upper(trim(cuf)) as clave')->groupByRaw('upper(trim(cuf))')
            ->havingRaw('count(*) > 1')->pluck('clave')->flip();
        $motivos = DB::table('ventas')->whereNotNull('motivo')
            ->where('created_at', '>=', $desde)->where('created_at', '<', date('Y-m-d', strtotime($hasta.' +1 day')))
            ->pluck('motivo', 'id');
        $filas = [];
        $reporte = app(VentaController::class)->controlDireccionComercial($desde, $hasta,
            function (array $venta, callable $servicio) use (&$filas, $duplicados, $motivos) {
                $cuf = strtoupper(trim((string) ($venta['cuf'] ?? '')));
                $filas[] = $this->documento($venta, $servicio, $duplicados->has($cuf),
                    (string) $motivos->get($venta['id'] ?? '', ''));
            }, true);
        $control = $reporte['resumen'];
        $servicios = [];
        foreach ($reporte['servicios'] as $servicio) {
            // El informe financiero aporta el control independiente por servicio, sin datos personales.
            $servicios[mb_strtoupper(trim($servicio['servicio']))] = [
                'total'=>FinancialSale::cents($servicio['totalMonto']),
                'vendido'=>FinancialSale::cents($servicio['totalMontoVendido']),
                'anulado'=>FinancialSale::cents($servicio['totalMontoAnulado']),
                'ajuste'=>FinancialSale::cents($servicio['totalMontoAjusteCabeceraDetalle']),
            ];
        }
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
            'control_servicios' => $servicios,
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
            // Datos de origen conservados en la venta, incluidos los puntos de venta.
            'oficina_facturacion' => [
                'nombre' => data_get($venta, 'sucursal.nombre'),
                'codigo_sucursal' => data_get($venta, 'sucursal.codigoSucursal'),
                'punto_venta' => data_get($venta, 'sucursal.puntoVenta'),
                'departamento' => data_get($venta, 'sucursal.departamento'),
                'municipio' => $venta['municipio'] ?? null,
            ],
            'estado' => $estado, 'categoria' => $f['categoria'], 'importe' => $f['importeCentavos'],
            'vendido' => $f['incluidaEnTotalVendido'], 'ajuste' => $ajuste, 'lineas' => $lineas,
        ];
    }
}
