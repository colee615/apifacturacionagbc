<?php

use App\Http\Controllers\DireccionComercialFacturacionController;
use App\Http\Middleware\AuthenticateDireccionComercial;
use Illuminate\Support\Facades\Route;

Route::middleware(AuthenticateDireccionComercial::class)->group(function (): void {
    Route::get('/inicio', [DireccionComercialFacturacionController::class, 'inicio']);
    Route::post('/consultar', [DireccionComercialFacturacionController::class, 'consultar']);
    Route::get('/facturas', [DireccionComercialFacturacionController::class, 'facturas']);
    Route::get('/codigos', [DireccionComercialFacturacionController::class, 'codigos']);
});
