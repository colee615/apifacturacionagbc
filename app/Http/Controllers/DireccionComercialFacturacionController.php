<?php

namespace App\Http\Controllers;

use App\Services\DireccionComercialFacturacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DireccionComercialFacturacionController extends Controller
{
    public function inicio(Request $request, \App\Services\DireccionComercialLibro $libro): JsonResponse
    {
        @set_time_limit(240);
        $data = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d']]);
        $result = $this->readOnly(fn () => $libro->inicio($data['desde'] ?? null));

        return response()->json(['ok' => true, 'version' => 1] + $result)
            ->header('Cache-Control', 'private, no-store');
    }

    public function consultar(Request $request, DireccionComercialFacturacion $service): JsonResponse
    {
        $data = $request->validate([
            'codigos' => ['required', 'array', 'min:1', 'max:500'],
            'codigos.*' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/D'],
        ]);

        $result = $this->readOnly(fn () => $service->consultar($data['codigos']));

        return response()->json(['ok' => true, 'resultados' => $result])
            ->header('Cache-Control', 'private, no-store');
    }

    public function facturas(Request $request, \App\Services\DireccionComercialLibro $libro): JsonResponse
    {
        @set_time_limit(240);
        $data = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);
        if (substr($data['desde'], 0, 7) !== substr($data['hasta'], 0, 7)) {
            throw ValidationException::withMessages(['hasta' => 'Consulte un mes calendario por solicitud.']);
        }
        $result = $this->readOnly(fn () => $libro->leer($data['desde'], $data['hasta']));

        return response()->json(['ok' => true] + $result)->header('Cache-Control', 'private, no-store');
    }

    public function codigos(Request $request, DireccionComercialFacturacion $service): JsonResponse
    {
        $data = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'cursor' => ['nullable', 'integer', 'min:0'],
        ]);
        if (strtotime($data['hasta']) - strtotime($data['desde']) > 366 * 86400) {
            throw ValidationException::withMessages(['hasta' => 'El rango máximo es de 367 días.']);
        }
        $result = $this->readOnly(fn () => $service->codigos($data['desde'], $data['hasta'], (int) ($data['cursor'] ?? 0)));

        return response()->json(['ok' => true] + $result)->header('Cache-Control', 'private, no-store');
    }

    private function readOnly(callable $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION READ ONLY');
            }

            return $operation();
        });
    }
}
