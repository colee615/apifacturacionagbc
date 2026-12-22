<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CajaDiariaController;
use App\Http\Controllers\FacturacionCartIntegrationController;
use App\Http\Controllers\IntegrationTokenController;
use App\Http\Controllers\QhantuyQrController;
use App\Http\Controllers\RbacController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\VentaController;

Route::post('login', 'UsuarioController@login')->middleware('throttle:8,1');
Route::post('request-password-reset', [UsuarioController::class, 'requestPasswordReset'])->middleware('throttle:4,1');
Route::post('reset-password/{token}', [UsuarioController::class, 'resetPassword'])->middleware('throttle:6,1');
Route::get('/reportes/tesoreria/verificar/{token}', [VentaController::class, 'verificarReporteTesoreria'])
   ->whereAlphaNumeric('token')
   ->middleware('throttle:30,1')
   ->name('reportes.tesoreria.verificar');

Route::middleware(['jwt.auth'])->group(function () {
   Route::get('me', [UsuarioController::class, 'me']);
   Route::post('logout', [UsuarioController::class, 'logout']);
   Route::get('/ventas', 'VentaController@index')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/kardex-usuarios', 'VentaController@kardexUsuarios')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/kardex-regionales', 'VentaController@kardexRegionales')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/facturas', 'VentaController@reporteFacturas')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/dashboard', 'VentaController@dashboardVentas')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/servicios', 'VentaController@reporteServicios')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/servicios/detalle', 'VentaController@reporteServicioDetalle')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/servicios-contrato', 'VentaController@reporteServiciosContrato')->middleware('permission:ventas.read');
   Route::post('/ventas/reportes/servicios-contrato/tesoreria', [VentaController::class, 'crearReporteTesoreriaServiciosContrato'])->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/servicios-contrato/detalle', 'VentaController@reporteServiciosContratoDetalle')->middleware('permission:ventas.read');
   Route::put('/ventas/reportes/servicios-contrato/retencion', 'VentaController@guardarRetencionServiciosContrato')->middleware('permission:ventas.write|ventas.contratos.cobros');
   Route::get('/ventas/reportes/resumen', 'VentaController@reporteVentas')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/auditoria-financiera', 'VentaController@auditoriaFinanciera')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/trazabilidad-tarifas', 'VentaController@trazabilidadTarifas')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/sucursales', 'VentaController@reporteSucursales')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/sucursales/totales', 'VentaController@reporteSucursalesTotales')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/sucursales/usuarios', 'VentaController@reporteSucursalesUsuarios')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/sucursales/incidencias', 'VentaController@reporteSucursalesIncidencias')->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/incidencias-facturas', [VentaController::class, 'reporteIncidenciasFacturas'])->middleware('permission:ventas.read');
   Route::get('/ventas/reportes/anulaciones', 'VentaController@reporteAnulaciones')->middleware('permission:ventas.read');
   Route::get('/ventas/operables', 'VentaController@operables')->middleware('permission:ventas.read');
   Route::post('/ventas/emitir-seleccion', 'VentaController@emitirVentasSeleccionadas')->middleware('permission:ventas.write');
   Route::post('/ventas/consultar-seleccion', 'VentaController@consultarVentasSeleccionadas')->middleware('permission:ventas.read');
   Route::post('/ventas/masiva', 'VentaController@emitirFacturasMasivas')->middleware('permission:ventas.write');
   Route::post('/ventas/contingencia-cafc', 'VentaController@emitirContingenciaCafc')->middleware('permission:ventas.write');
   Route::post('/ventas/contingencia-cafc-seleccion', 'VentaController@emitirContingenciaCafcSeleccionadas')->middleware('permission:ventas.write');
   Route::post('/ventas/{venta}/contrato-pdf', 'VentaController@uploadContratoPdf')->middleware('permission:ventas.write');
   Route::post('/ventas/{venta}/nota-factura', 'VentaController@guardarNotaFactura')->defaults('nota', 'principal')->middleware('permission:ventas.write|ventas.contratos.cobros');
   Route::post('/ventas/{venta}/notas-factura/{nota?}', 'VentaController@guardarNotaFactura')->middleware('permission:ventas.write|ventas.contratos.cobros');
   Route::delete('/ventas/{venta}/notas-factura/{nota}', 'VentaController@eliminarNotaFactura')->middleware('permission:ventas.write|ventas.contratos.cobros');
   Route::get('/ventas/{venta}/notas-factura/{nota}/documentos/{documento}', 'VentaController@verDocumentoNotaFactura')
      ->whereNumber('documento')->middleware('permission:ventas.read');
   Route::post('/ventas/{venta}/cobrar-conforme', 'VentaController@cobrarConformeServiciosContrato')->middleware('permission:ventas.write|ventas.contratos.cobros');
   Route::put('/ventas/{venta}/documento-cobro', 'VentaController@guardarDocumentoCobroServiciosContrato')->middleware('permission:ventas.write|ventas.contratos.cobros');
   Route::get('/ventas/consultar-paquete/{codigoSeguimientoPaquete}', 'VentaController@consultarPaquete')->middleware('permission:ventas.read');
   Route::get('/ventas/consultar/{codigoSeguimiento}', 'VentaController@consultarVenta')->middleware('permission:ventas.read');
   Route::get('/ventas/anulacion/guard-status', 'VentaController@anulacionGuardStatus')->middleware('permission:ventas.read');
   Route::post('/ventas/anulacion/autorizar', 'VentaController@autorizarAnulacion')->middleware('permission:ventas.read');
   Route::delete('/ventas/anulacion/autorizar', 'VentaController@revocarAutorizacionAnulacion')->middleware('permission:ventas.read');
   Route::post('/ventas/anulacion/guard/toggle', 'VentaController@toggleAnulacionGuard')->middleware('permission:ventas.anulacion.guard.manage');
   Route::patch('/ventas/anular/{cuf}', 'VentaController@anularFactura')->middleware('permission:ventas.read,ventas.void');
   Route::post('/ventas/rechazadas/descartar', [FacturacionCartIntegrationController::class, 'discardRejected'])->middleware('permission:ventas.read');
   Route::get('/ventas/{venta}', 'VentaController@show')->middleware('permission:ventas.read');

   Route::get('/caja/estado', [CajaDiariaController::class, 'estado'])->middleware('permission:ventas.read');
   Route::get('/caja/bloqueadas', [CajaDiariaController::class, 'bloqueadas'])->middleware('permission:ventas.read');
   Route::post('/caja/bloqueadas/{cartId}/liberar', [CajaDiariaController::class, 'liberarEmisionAtascada'])->whereNumber('cartId')->middleware('permission:ventas.write');
   Route::post('/caja/abrir', [CajaDiariaController::class, 'abrir'])->middleware('permission:ventas.write');
   Route::post('/caja/cerrar', [CajaDiariaController::class, 'cerrar'])->middleware('permission:ventas.write');
   Route::get('/caja/fichas/stock', [CajaDiariaController::class, 'fichasStock'])->middleware('permission:ventas.read');
   Route::get('/caja/fichas/sucursal/stock', [CajaDiariaController::class, 'sucursalStock'])->middleware('permission:ventas.read');
   Route::get('/caja/fichas/cajeros/saldos', [CajaDiariaController::class, 'fichasCajerosSaldos'])->middleware('permission:ventas.read');
   Route::post('/caja/fichas/sucursal/abastecer', [CajaDiariaController::class, 'abastecerSucursal'])->middleware('permission:ventas.write');
   Route::post('/caja/fichas/asignar', [CajaDiariaController::class, 'asignarFichas'])->middleware('permission:ventas.write');
   Route::get('/caja/arqueos', [CajaDiariaController::class, 'arqueos'])->middleware('permission:ventas.read');
   Route::get('/caja/reporte-diario', [CajaDiariaController::class, 'reporteDiario'])->middleware('permission:ventas.read');
   Route::get('/caja/conciliaciones', [CajaDiariaController::class, 'conciliaciones'])->middleware('permission:ventas.read');
   Route::get('/caja/conciliaciones/detalle', [CajaDiariaController::class, 'conciliacionDetalle'])->middleware('permission:ventas.read');
   Route::post('/caja/conciliaciones/comprobantes', [CajaDiariaController::class, 'storeConciliacionComprobante'])->middleware('permission:ventas.read,ventas.write');
   Route::delete('/caja/conciliaciones/comprobantes/{comprobanteId}', [CajaDiariaController::class, 'deleteConciliacionComprobante'])->middleware('permission:ventas.read,ventas.write');
   Route::post('/qr/cancel-payment', [QhantuyQrController::class, 'cancelPayment'])->middleware('permission:ventas.read,ventas.write');
   Route::post('/qr/incidencia/revisar', [QhantuyQrController::class, 'markIncidentReviewed'])->middleware('permission:ventas.write');
});

Route::middleware(['jwt.auth'])->group(function () {
   Route::get('/usuarios', 'UsuarioController@index')->middleware('permission:usuarios.manage');
   Route::get('/usuarios/{usuario}', 'UsuarioController@show')->whereNumber('usuario')->middleware('permission:usuarios.manage');
   Route::post('/usuarios', 'UsuarioController@store')->middleware('permission:usuarios.manage,usuarios.create');
   Route::put('/usuarios/{usuario}', 'UsuarioController@update')->whereNumber('usuario')->middleware('permission:usuarios.manage,usuarios.update');
   Route::patch('/usuarios/{usuario}', 'UsuarioController@update')->whereNumber('usuario')->middleware('permission:usuarios.manage,usuarios.update');
   Route::delete('/usuarios/{usuario}', 'UsuarioController@destroy')->whereNumber('usuario')->middleware('permission:usuarios.manage,usuarios.delete');
   Route::put('/usuarios/activar/{id}', 'UsuarioController@activar')->middleware('permission:usuarios.manage,usuarios.update');

});

Route::middleware(['jwt.auth', 'permission:dashboard.view'])->group(function () {
   Route::get('/notificaciones', 'NotificacioneController@index');
   Route::get('/notificaciones/{notificacione}', 'NotificacioneController@show');
});

Route::middleware(['jwt.auth', 'permission:rbac.manage'])->prefix('rbac')->group(function () {
   Route::get('/roles', [RbacController::class, 'roles']);
   Route::post('/roles', [RbacController::class, 'storeRole']);
   Route::put('/roles/{role}', [RbacController::class, 'updateRole']);
   Route::patch('/roles/{role}', [RbacController::class, 'updateRole']);
   Route::delete('/roles/{role}', [RbacController::class, 'deleteRole']);

   Route::get('/permissions', [RbacController::class, 'permissions']);
   Route::post('/permissions', [RbacController::class, 'storePermission']);
   Route::put('/permissions/{permission}', [RbacController::class, 'updatePermission']);
   Route::patch('/permissions/{permission}', [RbacController::class, 'updatePermission']);
   Route::delete('/permissions/{permission}', [RbacController::class, 'deletePermission']);

   Route::get('/views', [RbacController::class, 'views']);
   Route::post('/views', [RbacController::class, 'storeView']);
   Route::put('/views/{view}', [RbacController::class, 'updateView']);
   Route::patch('/views/{view}', [RbacController::class, 'updateView']);
   Route::delete('/views/{view}', [RbacController::class, 'deleteView']);

   Route::post('/roles/{role}/permissions', [RbacController::class, 'syncRolePermissions']);
   Route::post('/roles/{role}/views', [RbacController::class, 'syncRoleViews']);
   Route::post('/users/{usuario}/roles', [RbacController::class, 'syncUserRoles']);
   Route::get('/users/{usuario}/access', [RbacController::class, 'userAccess']);
});

Route::middleware(['integration.tokens.admin'])->prefix('integration-tokens')->group(function () {
   Route::get('/', [IntegrationTokenController::class, 'index']);
   Route::post('/', [IntegrationTokenController::class, 'store']);
   Route::put('/{integrationToken}', [IntegrationTokenController::class, 'update']);
   Route::patch('/{integrationToken}', [IntegrationTokenController::class, 'update']);
   Route::get('/{integrationToken}/reveal', [IntegrationTokenController::class, 'reveal']);
   Route::put('/{integrationToken}/activate', [IntegrationTokenController::class, 'activate']);
   Route::put('/{integrationToken}/deactivate', [IntegrationTokenController::class, 'deactivate']);
   Route::delete('/{integrationToken}', [IntegrationTokenController::class, 'destroy']);
});
