<?php

namespace App\Console\Commands;

use App\Services\DireccionComercialEvidenciaFiscal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class CompletarEvidenciaComercial extends Command
{
    protected $signature = 'direccion-comercial:completar-fiscal {--limite=20 : Ventas por ejecución} {--reiniciar : Volver al inicio}';
    protected $description = 'Consulta evidencia fiscal y guarda una copia de lectura en archivos';

    public function handle(DireccionComercialEvidenciaFiscal $evidence): int
    {
        $cache = Cache::store('file');
        return $cache->lock('direccion-comercial:fiscal:proceso', 3600)->get(function () use ($cache, $evidence): int {
            $key = 'direccion-comercial:fiscal:cursor';
            if ($this->option('reiniciar')) $cache->forget($key);
            $cursor = (int) $cache->get($key, 0);
            $limit = max(1, min(30, (int) $this->option('limite')));
            $sales = DB::transaction(function () use ($cursor, $limit) {
                if (DB::connection()->getDriverName() === 'pgsql') DB::statement('SET TRANSACTION READ ONLY');
                return DB::table('ventas')->where('id', '>', $cursor)->where('estado', 1)->whereNull('anulada_at')
                    ->whereIn('estado_sufe', ['PROCESADA','PROCESADO','FACTURADA','EMITIDO','REGISTRADA_OFICIAL'])
                    ->whereNotNull('cuf')->whereNotNull('numero_factura')->orderBy('id')->limit($limit)->get([
                        'id','codigoSeguimiento','cuf','numero_factura','total',
                    ]);
            });
            if ($sales->isEmpty()) {
                $cache->forget($key);
                $this->info('Recorrido completado. El siguiente ciclo revisará desde el inicio.');
                return self::SUCCESS;
            }
            $count = 0;
            foreach ($sales as $sale) {
                try {
                    if (! $evidence->get($sale)) {
                        if ($evidence->fetch($sale)) $count++;
                        usleep(max(1000, min(60000, (int) config('direccion_comercial.fiscal_delay_ms', 2000))) * 1000);
                    }
                    $cache->forever($key, $sale->id);
                } catch (Throwable) {
                    $this->error('La consulta fiscal falló. El cursor conserva la venta pendiente.');
                    return self::FAILURE;
                }
            }
            $this->info("Evidencias nuevas: {$count}. Cursor: ".$cache->get($key));
            return self::SUCCESS;
        }) ?? self::FAILURE;
    }
}
