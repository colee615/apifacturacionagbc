<?php

use App\Http\Controllers\FacturaVentaApiController;
use App\Http\Controllers\FacturacionCartIntegrationController;
use App\Http\Controllers\CajaDiariaController;
use App\Http\Controllers\PaqueteFacturaController;
use App\Http\Controllers\QhantuyQrCashierAssignmentController;
use App\Http\Controllers\QhantuyQrController;
use App\Http\Controllers\VentaController;
use App\Http\Middleware\AuthenticateQrCashierAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::match(['GET', 'PUT', 'DELETE'], '/factura-venta/qr/cashier-assignment', QhantuyQrCashierAssignmentController::class)
    ->middleware(AuthenticateQrCashierAssignment::class);

Route::middleware('factura.auth')->prefix('factura-venta')->group(function () {
    Route::post('/emitir', [FacturaVentaApiController::class, 'emitir']);
    Route::post('/registrar-oficial', [FacturaVentaApiController::class, 'registrarOficial']);
    Route::post('/registrar-entrega-manual', [FacturaVentaApiController::class, 'registrarEntregaManual']);
    Route::patch('/anular/{cuf}', [FacturaVentaApiController::class, 'anular']);
    Route::get('/consultar/{codigoSeguimiento}', [FacturaVentaApiController::class, 'consultar']);
    Route::get('/pdf/{codigoSeguimiento}', [FacturaVentaApiController::class, 'pdf']);
    Route::post('/paquetes/consultar-facturas', [PaqueteFacturaController::class, 'consultar']);
    Route::get('/paquetes/{codigoPaquete}/facturas', [PaqueteFacturaController::class, 'consultarUno']);
    Route::get('/cart/context', [FacturacionCartIntegrationController::class, 'context']);
    Route::put('/cart/billing', [FacturacionCartIntegrationController::class, 'updateBilling']);
    Route::post('/cart/items/upsert', [FacturacionCartIntegrationController::class, 'upsertItem']);
    Route::put('/cart/items/{itemId}', [FacturacionCartIntegrationController::class, 'updateItem']);
    Route::delete('/cart/items/{itemId}', [FacturacionCartIntegrationController::class, 'removeItem']);
    Route::post('/cart/clear', [FacturacionCartIntegrationController::class, 'clear']);
    Route::post('/cart/payment', [FacturacionCartIntegrationController::class, 'payment']);
    Route::post('/cart/emitir', [FacturacionCartIntegrationController::class, 'emitir']);
    Route::post('/cart/consultar', [FacturacionCartIntegrationController::class, 'consultar']);
    Route::post('/cart/ver-qr', [FacturacionCartIntegrationController::class, 'verQr']);
    Route::post('/cart/descartar-rechazada', [FacturacionCartIntegrationController::class, 'discardRejected']);
    Route::get('/cart/ventas', [FacturacionCartIntegrationController::class, 'ventas']);
    Route::post('/cart/cliente-online/pendientes', [FacturacionCartIntegrationController::class, 'listarPendientesClienteOnline']);
    Route::post('/cart/cliente-online', [FacturacionCartIntegrationController::class, 'clienteOnline']);
    Route::post('/cart/cliente-online/vincular', [FacturacionCartIntegrationController::class, 'vincularSolicitudClienteOnline']);
    Route::post('/cart/cliente-online/incidencia', [FacturacionCartIntegrationController::class, 'reportarIncidenciaClienteOnline']);
    Route::get('/cart/ventas/pdf', [FacturacionCartIntegrationController::class, 'ventasPdf']);
    Route::get('/cart/ventas/{cartId}', [FacturacionCartIntegrationController::class, 'show']);
    Route::get('/caja/estado', [CajaDiariaController::class, 'estado']);
    Route::get('/caja/bloqueadas', [CajaDiariaController::class, 'bloqueadas']);
    Route::post('/caja/abrir', [CajaDiariaController::class, 'abrir']);
    Route::post('/caja/cerrar', [CajaDiariaController::class, 'cerrar']);
    Route::get('/caja/fichas/stock', [CajaDiariaController::class, 'fichasStock']);
    Route::get('/caja/fichas/sucursal/stock', [CajaDiariaController::class, 'sucursalStock']);
    Route::get('/caja/fichas/cajeros/saldos', [CajaDiariaController::class, 'fichasCajerosSaldos']);
    Route::post('/caja/fichas/sucursal/abastecer', [CajaDiariaController::class, 'abastecerSucursal']);
    Route::post('/caja/fichas/asignar', [CajaDiariaController::class, 'asignarFichas']);
    Route::get('/caja/arqueos', [CajaDiariaController::class, 'arqueos']);
    Route::get('/caja/reporte-diario', [CajaDiariaController::class, 'reporteDiario']);
    Route::get('/ventas/reportes/kardex-usuarios', [VentaController::class, 'kardexUsuarios']);
    Route::get('/ventas/reportes/kardex-sucursal', [VentaController::class, 'kardexSucursal']);
    Route::post('/ventas/reportes/kardex-sucursal', [VentaController::class, 'kardexSucursal']);
    Route::get('/ventas/reportes/kardex-regionales', [VentaController::class, 'kardexRegionales']);
    Route::get('/ventas/reportes/servicios', [VentaController::class, 'reporteServicios']);
    Route::post('/ventas/reportes/servicios', [VentaController::class, 'reporteServicios']);
    Route::get('/ventas/reportes/servicios/detalle', [VentaController::class, 'reporteServicioDetalle']);
    Route::get('/ventas/reportes/sucursales', [VentaController::class, 'reporteSucursales']);
    Route::get('/ventas/reportes/sucursales/totales', [VentaController::class, 'reporteSucursalesTotales']);
    Route::get('/ventas/reportes/auditoria-financiera', [VentaController::class, 'auditoriaFinanciera']);
    Route::get('/ventas/reportes/sucursales/usuarios', [VentaController::class, 'reporteSucursalesUsuarios']);
    Route::get('/ventas/reportes/sucursales/incidencias', [VentaController::class, 'reporteSucursalesIncidencias']);
    Route::get('/ventas/reportes/incidencias-facturas', [VentaController::class, 'reporteIncidenciasFacturas']);
    Route::get('/ventas/reportes/anulaciones', [VentaController::class, 'reporteAnulaciones']);
    Route::get('/ventas/reportes/trazabilidad-tarifas', [VentaController::class, 'trazabilidadTarifas']);
    Route::get('/ventas/consultar/{codigoSeguimiento}', [VentaController::class, 'consultarVenta']);
    Route::get('/ventas/{venta}', [VentaController::class, 'show']);
    Route::post('/qr/checkout', [QhantuyQrController::class, 'checkout']);
    Route::post('/qr/check-payments', [QhantuyQrController::class, 'checkPayments']);
    Route::post('/qr/cancel-payment', [QhantuyQrController::class, 'cancelPayment']);
    Route::post('/qr/incidencia/revisar', [QhantuyQrController::class, 'markIncidentReviewed']);
});

Route::middleware('factura.auth')->prefix('facturacion')->group(function () {
    Route::post('/emision/individual', [FacturaVentaApiController::class, 'emitir']);
    Route::patch('/anulacion/{cuf}', [FacturaVentaApiController::class, 'anular']);
    Route::post('/contingencia', [FacturaVentaApiController::class, 'contingenciaCafc']);
});

Route::get('/qhantuy/callback', [QhantuyQrController::class, 'callback']);
