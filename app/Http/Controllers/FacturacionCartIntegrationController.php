<?php

namespace App\Http\Controllers;

use App\Http\Requests\FacturacionCartItemRequest;
use App\Models\Notificacione;
use App\Models\Venta;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class FacturacionCartIntegrationController extends Controller
{
    private const DEFAULT_BILLING_EMAIL = 'safe@correos.gob.bo';
    private const PAYMENT_METHODS = ['efectivo', 'qr'];
    private const PAYMENT_STATES = ['pendiente', 'pagado', 'fallido', 'cancelado'];
    private const LOCKED_EMISSIONS = ['EMITIENDO', 'EMISION_INCIERTA', 'PENDIENTE'];
    public const STALE_EMISSION_MINUTES = 5;
    private static array $packageReferenceColumnCache = [];

    public function context(Request $request): JsonResponse
    {
        $userId = (string) $request->validate(['origen_usuario_id' => 'required|string|max:60'])['origen_usuario_id'];

        return response()->json([
            'ok' => true,
            'draft' => $this->latestCart($userId, 'borrador'),
            'last' => $this->latestCart($userId, null),
        ]);
    }

    public function updateBilling(Request $request): JsonResponse
    {
        return $this->withDraftRequestLock($request, fn () => $this->saveBilling($request));
    }

    private function saveBilling(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'cart_id' => 'nullable|integer|min:1',
            'origen_usuario_nombre' => 'nullable|string|max:255',
            'origen_usuario_email' => 'nullable|string|max:255',
            'origen_usuario_alias' => 'nullable|string|max:80',
            'origen_usuario_carnet' => 'nullable|string|max:40',
            'origen_sucursal_id' => 'nullable|string|max:60',
            'origen_sucursal_codigo' => 'nullable|string|max:60',
            'origen_sucursal_nombre' => 'nullable|string|max:255',
            'modalidad_facturacion' => 'nullable|in:con_datos,sin_cliente',
            'canal_emision' => 'nullable|in:factura_electronica,qr',
            'tipo_documento' => 'nullable|string|max:20',
            'numero_documento' => 'nullable|string|max:80',
            'complemento_documento' => 'nullable|string|max:30',
            'razon_social' => 'nullable|string|max:255',
            'correo_facturacion' => 'nullable|email|max:50',
            'canal_operativo' => 'nullable|in:normal,contrato',
            'contabiliza_en_caja' => 'nullable|boolean',
            'es_cuenta_por_cobrar' => 'nullable|boolean',
            'empresa_id' => 'nullable|integer|min:1',
            'empresa_codigo_cliente' => 'nullable|string|max:60',
            'empresa_nombre' => 'nullable|string|max:255',
            'empresa_sigla' => 'nullable|string|max:60',
        ]);

        $draftQuery = DB::table('facturacion_carts')
            ->where('origen_usuario_id', (string) $v['origen_usuario_id']);
        if (!empty($v['cart_id'])) {
            $draftQuery->where('id', (int) $v['cart_id']);
        } else {
            $draftQuery = $this->editableDraftQuery($v['origen_usuario_id']);
        }
        $draft = $draftQuery->latest('id')->first();

        if (!$draft) {
            return response()->json([
                'ok' => true,
                'cart' => null,
                'draft_missing' => true,
            ]);
        }

        $cartState = strtolower(trim((string) ($draft->estado ?? '')));
        $emissionState = strtoupper(trim((string) ($draft->estado_emision ?? '')));
        $hasLinkedFiscalInvoice = Venta::query()
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->where('origen_venta_id', (string) $draft->id)
            ->where(function ($query) {
                $query->where('estado_sufe', 'PROCESADA')
                    ->orWhere(function ($invoiceQuery) {
                        $invoiceQuery->whereNotNull('numero_factura')
                            ->where('numero_factura', '<>', '');
                    })
                    ->orWhere(function ($cufQuery) {
                        $cufQuery->whereNotNull('cuf')
                            ->where('cuf', '<>', '');
                    });
            })
            ->exists();
        $billingLocked = $cartState !== 'borrador'
            || in_array($emissionState, ['FACTURADA', 'PROCESADA', 'EMITIENDO', 'EMISION_INCIERTA', 'PENDIENTE'], true)
            || trim((string) ($draft->numero_factura ?? '')) !== ''
            || $hasLinkedFiscalInvoice;

        if ($billingLocked) {
            Log::warning('facturacion_cart.billing_update.blocked_locked_cart', [
                'cart_id' => (int) $draft->id,
                'origen_usuario_id' => (string) $v['origen_usuario_id'],
                'cart_state' => $cartState,
                'emission_state' => $emissionState,
                'has_linked_fiscal_invoice' => $hasLinkedFiscalInvoice,
                'actor_id' => $request->user()?->getAuthIdentifier(),
                'request_id' => $request->header('X-Request-ID'),
                'ip' => $request->ip(),
                'provided_fields' => array_values(array_diff(array_keys($v), ['origen_usuario_id', 'cart_id'])),
            ]);

            return response()->json([
                'ok' => false,
                'code' => 'cart_billing_locked',
                'message' => 'Este carrito ya fue cerrado o tiene una factura vinculada. Sus datos no se pueden modificar; inicia un nuevo carrito.',
            ], 409);
        }

        $mode = array_key_exists('modalidad_facturacion', $v)
            ? (in_array((string) $v['modalidad_facturacion'], ['con_datos', 'sin_cliente'], true) ? (string) $v['modalidad_facturacion'] : 'con_datos')
            : (string) ($draft->modalidad_facturacion ?? 'con_datos');
        $canal = array_key_exists('canal_emision', $v)
            ? (in_array((string) $v['canal_emision'], ['factura_electronica', 'qr'], true) ? (string) $v['canal_emision'] : 'factura_electronica')
            : (string) ($draft->canal_emision ?? 'factura_electronica');
        $metodoPago = $canal === 'qr'
            ? 'qr'
            : ((string) ($draft->metodo_pago ?? 'efectivo') === 'qr' && (string) ($draft->estado_pago ?? 'pendiente') === 'pagado'
                ? 'qr'
                : 'efectivo');
        $estadoPago = $canal === 'qr'
            ? ((string) ($draft->estado_pago ?? 'pendiente') === 'pagado' ? 'pagado' : 'pendiente')
            : 'pagado';

        $tipo = $mode === 'sin_cliente'
            ? null
            : (array_key_exists('tipo_documento', $v)
                ? $this->nullBlank($v['tipo_documento'])
                : $this->nullBlank($draft->tipo_documento ?? null));
        $numero = $mode === 'sin_cliente'
            ? null
            : (array_key_exists('numero_documento', $v)
                ? $this->nullBlank($v['numero_documento'])
                : $this->nullBlank($draft->numero_documento ?? null));
        $numero = $numero !== null ? Str::upper(trim((string) $numero)) : null;
        $razon = $mode === 'sin_cliente'
            ? null
            : (array_key_exists('razon_social', $v)
                ? Str::upper((string) $this->nullBlank($v['razon_social']))
                : ($draft->razon_social !== null ? Str::upper((string) $draft->razon_social) : null));
        $correoFacturacion = array_key_exists('correo_facturacion', $v)
            ? $this->nullBlank($v['correo_facturacion'])
            : $this->nullBlank($draft->correo_facturacion ?? null);
        $correoFacturacion = $correoFacturacion !== null ? strtolower($correoFacturacion) : null;
        $complemento = $mode === 'sin_cliente' || !in_array((string) $tipo, ['1', '2'], true)
            ? null
            : (array_key_exists('complemento_documento', $v)
                ? Str::upper((string) $this->nullBlank($v['complemento_documento']))
                : ($draft->complemento_documento !== null ? Str::upper((string) $draft->complemento_documento) : null));
        $canalOperativo = array_key_exists('canal_operativo', $v)
            ? (in_array((string) $v['canal_operativo'], ['normal', 'contrato'], true) ? (string) $v['canal_operativo'] : 'normal')
            : (string) ($draft->canal_operativo ?? 'normal');
        $esCuentaPorCobrar = array_key_exists('es_cuenta_por_cobrar', $v)
            ? (bool) $v['es_cuenta_por_cobrar']
            : ((bool) ($draft->es_cuenta_por_cobrar ?? false) || $canalOperativo === 'contrato');
        $contabilizaEnCaja = array_key_exists('contabiliza_en_caja', $v)
            ? (bool) $v['contabiliza_en_caja']
            : (isset($draft->contabiliza_en_caja) ? (bool) $draft->contabiliza_en_caja : true);
        if ($canalOperativo === 'contrato') {
            $esCuentaPorCobrar = true;
            $contabilizaEnCaja = false;
        }

        $updates = array_merge([
            'origen_usuario_nombre' => array_key_exists('origen_usuario_nombre', $v) ? $this->nullBlank($v['origen_usuario_nombre']) : $this->nullBlank($draft->origen_usuario_nombre ?? null),
            'origen_usuario_email' => array_key_exists('origen_usuario_email', $v) ? $this->nullBlank($v['origen_usuario_email']) : $this->nullBlank($draft->origen_usuario_email ?? null),
            'origen_sucursal_id' => array_key_exists('origen_sucursal_id', $v) ? $this->nullBlank($v['origen_sucursal_id']) : $this->nullBlank($draft->origen_sucursal_id ?? null),
            'origen_sucursal_codigo' => array_key_exists('origen_sucursal_codigo', $v) ? $this->nullBlank($v['origen_sucursal_codigo']) : $this->nullBlank($draft->origen_sucursal_codigo ?? null),
            'origen_sucursal_nombre' => array_key_exists('origen_sucursal_nombre', $v) ? $this->nullBlank($v['origen_sucursal_nombre']) : $this->nullBlank($draft->origen_sucursal_nombre ?? null),
            'modalidad_facturacion' => $mode,
            'canal_emision' => $canal,
            'metodo_pago' => $metodoPago,
            'estado_pago' => $estadoPago,
            'tipo_documento' => $tipo,
            'numero_documento' => $numero,
            'complemento_documento' => $complemento,
            'razon_social' => $razon,
            'correo_facturacion' => $correoFacturacion,
            'canal_operativo' => $canalOperativo,
            'contabiliza_en_caja' => $contabilizaEnCaja,
            'es_cuenta_por_cobrar' => $esCuentaPorCobrar,
            'empresa_id' => array_key_exists('empresa_id', $v) ? ($v['empresa_id'] ?? null) : ($draft->empresa_id ?? null),
            'empresa_codigo_cliente' => array_key_exists('empresa_codigo_cliente', $v) ? $this->nullBlank($v['empresa_codigo_cliente']) : $this->nullBlank($draft->empresa_codigo_cliente ?? null),
            'empresa_nombre' => array_key_exists('empresa_nombre', $v) ? $this->nullBlank($v['empresa_nombre']) : $this->nullBlank($draft->empresa_nombre ?? null),
            'empresa_sigla' => array_key_exists('empresa_sigla', $v) ? $this->nullBlank($v['empresa_sigla']) : $this->nullBlank($draft->empresa_sigla ?? null),
        ], $this->identityColumnsForCart($v));

        if (!empty($v['cart_id'])) {
            $updated = DB::table('facturacion_carts')
                ->where('id', (int) $draft->id)
                ->where('origen_usuario_id', (string) $v['origen_usuario_id'])
                ->where('estado', 'borrador')
                ->whereRaw("upper(coalesce(estado_emision, '')) not in ('FACTURADA', 'PROCESADA', 'EMITIENDO', 'EMISION_INCIERTA', 'PENDIENTE')")
                ->where(function ($query) {
                    $query->whereNull('numero_factura')
                        ->orWhere('numero_factura', '');
                })
                ->update(array_merge($updates, ['updated_at' => now()]));

            if ($updated !== 1) {
                Log::warning('facturacion_cart.billing_update.blocked_cart_changed_during_request', [
                    'cart_id' => (int) $draft->id,
                    'origen_usuario_id' => (string) $v['origen_usuario_id'],
                    'actor_id' => $request->user()?->getAuthIdentifier(),
                    'request_id' => $request->header('X-Request-ID'),
                    'ip' => $request->ip(),
                ]);

                return response()->json([
                    'ok' => false,
                    'code' => 'cart_billing_locked',
                    'message' => 'El carrito cambió de estado y ya no se puede editar. Actualiza la pantalla e inicia un nuevo carrito.',
                ], 409);
            }

            $this->logBillingUpdate($request, (int) $draft->id, $draft, $v, $razon, $numero);

            return response()->json(['ok' => true, 'cart' => $this->cartById((int) $draft->id)]);
        }

        $cartId = $this->ensureDraft((string) $v['origen_usuario_id'], $updates);
        $this->logBillingUpdate($request, $cartId, $draft, $v, $razon, $numero);

        return response()->json(['ok' => true, 'cart' => $this->cartById($cartId)]);
    }

    public function upsertItem(FacturacionCartItemRequest $request): JsonResponse
    {
        return $this->withCartMutationLock(
            (string) $request->validated('origen_usuario_id'),
            fn () => $this->saveCartItem($request),
        );
    }

    private function saveCartItem(FacturacionCartItemRequest $request): JsonResponse
    {
        $v = $request->validated();

        Log::info('facturacion_cart.upsert_item.request', [
            'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
            'origen_tipo' => (string) ($v['origen_tipo'] ?? ''),
            'origen_id' => (int) ($v['origen_id'] ?? 0),
            'codigo' => (string) ($v['codigo'] ?? ''),
            'cantidad' => (int) ($v['cantidad'] ?? 1),
            'monto_base' => round((float) ($v['monto_base'] ?? 0), 2),
            'total_linea' => round((float) ($v['total_linea'] ?? 0), 2),
            'resumen' => $this->summarizeResumenForLog((array) ($v['resumen_origen'] ?? [])),
        ]);

        $origenTipo = strtolower(trim((string) ($v['origen_tipo'] ?? '')));
        if ($origenTipo === strtolower('App\\Models\\SolicitudCliente')) {
            $solicitudId = (int) ($v['origen_id'] ?? 0);
            $solicitudCode = strtoupper(trim((string) ($v['codigo'] ?? '')));
            $existingPaidOrInvoiced = $this->findPaidOrInvoicedCartForSolicitud($solicitudId, $solicitudCode);
            $this->assertDraftEmissionEditable($existingPaidOrInvoiced->estado_emision ?? null);
            if ($existingPaidOrInvoiced && !filter_var($v['confirmar_reagregar'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                Log::warning('facturacion_cart.upsert_item.solicitud_already_paid_or_invoiced', [
                    'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
                    'solicitud_id' => $solicitudId,
                    'codigo_solicitud' => $solicitudCode,
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_estado_pago' => (string) ($existingPaidOrInvoiced->estado_pago ?? ''),
                    'existing_estado_emision' => (string) ($existingPaidOrInvoiced->estado_emision ?? ''),
                ]);

                return $this->solicitudAlreadyPaidResponse($existingPaidOrInvoiced, $solicitudCode);
            }
            if ($existingPaidOrInvoiced) {
                Log::warning('facturacion_cart.upsert_item.solicitud_duplicate_confirmation_accepted', [
                    'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
                    'solicitud_id' => $solicitudId,
                    'codigo_solicitud' => $solicitudCode,
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_numero_factura' => (string) ($existingPaidOrInvoiced->numero_factura ?? ''),
                ]);
            }
        }

        $packageLabels = [
            strtolower('App\\Models\\PaqueteEms') => 'Paquete EMS',
            strtolower('App\\Models\\PaqueteCerti') => 'Paquete certificado',
            strtolower('App\\Models\\PaqueteOrdi') => 'Paquete ordinario',
            strtolower('App\\Models\\PaqueteInt') => 'Paquete interno',
            strtolower('App\\Models\\Recojo') => 'Paquete contrato',
        ];
        if (isset($packageLabels[$origenTipo])) {
            $packageId = (int) ($v['origen_id'] ?? 0);
            $packageCode = strtoupper(trim((string) ($v['codigo'] ?? '')));
            $existingPaidOrInvoiced = $this->findPaidOrInvoicedCartForPackage(
                (string) $v['origen_tipo'],
                $packageId,
                $packageCode
            );
            $this->assertDraftEmissionEditable($existingPaidOrInvoiced->estado_emision ?? null);

            if ($existingPaidOrInvoiced && !filter_var($v['confirmar_reagregar'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                Log::warning('facturacion_cart.upsert_item.paquete_already_paid_or_invoiced', [
                    'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
                    'origen_tipo' => (string) $v['origen_tipo'],
                    'paquete_id' => $packageId,
                    'codigo_paquete' => $packageCode,
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_estado_pago' => (string) ($existingPaidOrInvoiced->estado_pago ?? ''),
                    'existing_estado_emision' => (string) ($existingPaidOrInvoiced->estado_emision ?? ''),
                ]);

                return $this->packageAlreadyPaidResponse($existingPaidOrInvoiced, $packageCode, $packageLabels[$origenTipo]);
            }

            if ($existingPaidOrInvoiced) {
                Log::warning('facturacion_cart.upsert_item.package_duplicate_confirmation_accepted', [
                    'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
                    'origen_tipo' => (string) $v['origen_tipo'],
                    'paquete_id' => $packageId,
                    'codigo_paquete' => $packageCode,
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_numero_factura' => (string) ($existingPaidOrInvoiced->numero_factura ?? ''),
                ]);
            }
        }

        $internationalPackage = $this->internationalPackageReference($v);
        if ($internationalPackage !== null) {
            $confirmedPackageCode = strtoupper(trim((string) ($v['confirmar_reagregar_codigo'] ?? '')));
            $confirmsThisPackage = filter_var($v['confirmar_reagregar'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || in_array($confirmedPackageCode, [
                    $internationalPackage['package_code'],
                    $internationalPackage['item_code'],
                ], true);
            $existingPaidOrInvoiced = $this->findPaidOrInvoicedCartForPackage(
                'App\\Models\\ConceptoFacturacion',
                0,
                $internationalPackage['item_code']
            );
            $this->assertDraftEmissionEditable($existingPaidOrInvoiced->estado_emision ?? null);

            if ($existingPaidOrInvoiced && !$confirmsThisPackage) {
                Log::warning('facturacion_cart.upsert_item.paquete_internacional_already_paid_or_invoiced', [
                    'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
                    'concepto_id' => (int) ($v['resumen_origen']['concepto_facturacion_id'] ?? 0),
                    'codigo_paquete' => $internationalPackage['package_code'],
                    'codigo_item' => $internationalPackage['item_code'],
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_estado_pago' => (string) ($existingPaidOrInvoiced->estado_pago ?? ''),
                    'existing_estado_emision' => (string) ($existingPaidOrInvoiced->estado_emision ?? ''),
                ]);

                return $this->packageAlreadyPaidResponse(
                    $existingPaidOrInvoiced,
                    $internationalPackage['package_code'],
                    'Paquete internacional'
                );
            }

            if ($existingPaidOrInvoiced) {
                Log::warning('facturacion_cart.upsert_item.international_package_duplicate_confirmation_accepted', [
                    'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
                    'codigo_paquete' => $internationalPackage['package_code'],
                    'codigo_item' => $internationalPackage['item_code'],
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_numero_factura' => (string) ($existingPaidOrInvoiced->numero_factura ?? ''),
                ]);
            }
        }

        $cartUpdates = array_merge([
            'origen_usuario_nombre' => $this->nullBlank($v['origen_usuario_nombre'] ?? null),
            'origen_usuario_email' => $this->nullBlank($v['origen_usuario_email'] ?? null),
            'origen_sucursal_id' => $this->nullBlank($v['origen_sucursal_id'] ?? null),
            'origen_sucursal_codigo' => $this->nullBlank($v['origen_sucursal_codigo'] ?? null),
            'origen_sucursal_nombre' => $this->nullBlank($v['origen_sucursal_nombre'] ?? null),
        ], $this->identityColumnsForCart($v));
        $cartId = strtolower(trim((string) $v['origen_tipo'])) === 'cliente_online'
            ? $this->ensureClienteOnlineAttemptDraft((string) $v['origen_usuario_id'], $v, $cartUpdates)
            : $this->ensureDraft((string) $v['origen_usuario_id'], $cartUpdates);

        $existing = $this->findExistingCartItemForUpsert($cartId, $v);
        $incomingCode = trim((string) ($v['codigo'] ?? ''));
        $incomingType = (string) ($v['origen_tipo'] ?? '');
        if (!$existing && $incomingCode !== '' && !$this->isConceptoFacturacionOrigin($incomingType)) {
            $duplicateCode = DB::table('facturacion_cart_items')
                ->where('cart_id', $cartId)
                ->where('codigo', $incomingCode)
                ->exists();
            if ($duplicateCode) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Ya existe un item con ese codigo en el carrito.',
                ], 422);
            }
        }

        $data = [
            'cart_id' => $cartId,
            'origen_tipo' => (string) $v['origen_tipo'],
            'origen_id' => (int) $v['origen_id'],
            'codigo' => $this->nullBlank($v['codigo'] ?? null),
            'titulo' => (string) $v['titulo'],
            'nombre_servicio' => $this->nullBlank($v['nombre_servicio'] ?? null),
            'nombre_destinatario' => $this->nullBlank($v['nombre_destinatario'] ?? null),
            'servicios_extra' => json_encode((array) ($v['servicios_extra'] ?? []), JSON_UNESCAPED_UNICODE),
            'resumen_origen' => json_encode((array) ($v['resumen_origen'] ?? []), JSON_UNESCAPED_UNICODE),
            'cantidad' => max(1, (int) ($v['cantidad'] ?? 1)),
            'monto_base' => round((float) ($v['monto_base'] ?? 0), 2),
            'monto_extras' => round((float) ($v['monto_extras'] ?? 0), 2),
            'total_linea' => round((float) ($v['total_linea'] ?? 0), 2),
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('facturacion_cart_items')->where('id', $existing->id)->update($data);
        } else {
            $data['created_at'] = now();
            DB::table('facturacion_cart_items')->insert($data);
        }

        Log::info('facturacion_cart.upsert_item.persisted', [
            'cart_id' => $cartId,
            'existing_item_id' => $existing->id ?? null,
            'saved' => $this->summarizeCartRowsForLog($cartId),
        ]);

        $this->recalc($cartId);
        return response()->json(['ok' => true, 'cart' => $this->cartById($cartId)]);
    }

    public function clienteOnline(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'qr_attempt_id' => 'nullable|uuid',
            'origen_id' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $base = DB::table('facturacion_carts as c')
            ->where('c.origen_usuario_id', (string) $v['origen_usuario_id'])
            ->whereExists(function ($items): void {
                $items->selectRaw('1')
                    ->from('facturacion_cart_items as i')
                    ->whereColumn('i.cart_id', 'c.id')
                    ->where('i.origen_tipo', 'cliente_online');
            });

        if (!empty($v['qr_attempt_id'])) {
            $itemCode = 'SOLQR-'.strtoupper(str_replace('-', '', strtolower((string) $v['qr_attempt_id'])));
            $cartId = (clone $base)
                ->whereExists(function ($items) use ($itemCode): void {
                    $items->selectRaw('1')
                        ->from('facturacion_cart_items as i')
                        ->whereColumn('i.cart_id', 'c.id')
                        ->where('i.origen_tipo', 'cliente_online')
                        ->where('i.codigo', $itemCode);
                })
                ->orderByDesc('c.id')
                ->value('c.id');

            if (!$cartId && !empty($v['origen_id'])) {
                $originId = (int) $v['origen_id'];
                $cartId = (clone $base)
                    ->whereExists(function ($items) use ($originId): void {
                        $items->selectRaw('1')
                            ->from('facturacion_cart_items as i')
                            ->whereColumn('i.cart_id', 'c.id')
                            ->where('i.origen_tipo', 'cliente_online')
                            ->where('i.origen_id', $originId);
                    })
                    ->orderByDesc('c.id')
                    ->value('c.id');
            }

            $cart = $cartId ? $this->cartById((int) $cartId) : null;
            if (is_array($cart)) {
                $storedAttemptId = strtolower(trim((string) data_get(
                    collect((array) ($cart['items'] ?? []))
                        ->first(fn (array $item): bool => strtolower((string) ($item['origen_tipo'] ?? '')) === 'cliente_online'),
                    'resumen_origen.qr_attempt_id',
                    ''
                )));
                $requestedAttemptId = strtolower((string) $v['qr_attempt_id']);
                if ($storedAttemptId !== '' && $storedAttemptId !== $requestedAttemptId) {
                    $cart = null;
                }
            }

            return response()->json([
                'ok' => true,
                'cart' => $cart,
            ]);
        }

        $perPage = (int) ($v['per_page'] ?? 20);
        $page = (int) ($v['page'] ?? 1);
        $total = (clone $base)->count();
        $cartIds = $base
            ->orderByDesc('c.updated_at')
            ->orderByDesc('c.id')
            ->forPage($page, $perPage)
            ->pluck('c.id');

        return response()->json([
            'ok' => true,
            'data' => [
                'carts' => $cartIds
                    ->map(function ($id): ?array {
                        $cart = $this->cartById((int) $id);
                        if (!$cart) {
                            return null;
                        }

                        // The list only needs lookup/status metadata. Keep QR images and full
                        // shipment data for the exact lookup endpoint used when opening one.
                        $cart['respuesta_emision'] = [];
                        $cart['items'] = array_map(function (array $item): array {
                            $summary = (array) ($item['resumen_origen'] ?? []);
                            $item['resumen_origen'] = array_intersect_key($summary, array_flip([
                                'qr_attempt_id',
                                'solicitud_cliente_id',
                                'solicitud_codigo',
                            ]));

                            return $item;
                        }, (array) ($cart['items'] ?? []));

                        return $cart;
                    })
                    ->filter()
                    ->values()
                    ->all(),
                'pagination' => [
                    'total' => $total,
                    'per_page' => $perPage,
                    'current_page' => $page,
                    'last_page' => (int) ceil(max($total, 1) / $perPage),
                ],
            ],
        ]);
    }

    /**
     * Minimal cross-customer queue used by Bolipost's scheduled payment and
     * paid-order reconciliation. It exposes QR identifiers only, never billing
     * or shipment personal data. The integration token protects this endpoint.
     */
    public function listarPendientesClienteOnline(Request $request): JsonResponse
    {
        $v = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
            'after_id' => 'nullable|integer|min:0',
        ]);

        $perPage = (int) ($v['per_page'] ?? 100);
        $afterId = (int) ($v['after_id'] ?? 0);
        $cutoff = now()->subHours(48);
        $stalePendingCutoff = now()->subHour();

        $base = DB::table('facturacion_carts as c')
            ->where('c.canal_emision', 'qr')
            ->where('c.metodo_pago', 'qr')
            ->whereRaw("upper(coalesce(c.mensaje_emision, '')) not like '%QR_AMOUNT_MISMATCH%'")
            ->whereRaw("upper(coalesce(c.mensaje_emision, '')) not like '%QR_MISSING_SHIPMENT_DATA%'")
            ->where(function ($paymentState): void {
                $paymentState
                    ->whereRaw("lower(coalesce(c.estado_pago, 'pendiente')) in ('pendiente', 'cancelado', 'fallido', 'failed', 'expired', 'rejected')")
                    ->orWhere(function ($paid): void {
                        $paid->whereRaw("lower(coalesce(c.estado_pago, '')) in ('pagado', 'paid', 'success', 'completed', 'approved', 'confirmed')")
                            ->where(function ($needsWork): void {
                                $needsWork->whereRaw("upper(coalesce(c.estado_emision, '')) not in ('FACTURADA', 'PROCESADA')")
                                    ->orWhereNotExists(function ($items): void {
                                        $items->selectRaw('1')
                                            ->from('facturacion_cart_items as i')
                                            ->whereColumn('i.cart_id', 'c.id')
                                            ->where('i.origen_tipo', 'cliente_online');
                                        $this->whereClienteOnlineSolicitudLinked($items);
                                    });
                            });
                    });
            })
            ->where(function ($query): void {
                $query->whereNotNull('c.qr_transaction_id')
                    ->orWhereRaw("lower(coalesce(c.estado, '')) = 'pendiente_pago'");
            })
            ->whereExists(function ($items): void {
                $items->selectRaw('1')
                    ->from('facturacion_cart_items as i')
                    ->whereColumn('i.cart_id', 'c.id')
                    ->where('i.origen_tipo', 'cliente_online');
            })
            ->where(function ($query) use ($cutoff, $stalePendingCutoff): void {
                $query->where(function ($recent) use ($cutoff): void {
                    $recent->where('c.created_at', '>=', $cutoff)
                        ->whereRaw("lower(coalesce(c.estado_pago, 'pendiente')) = 'pendiente'");
                })->orWhereRaw("lower(coalesce(c.estado_pago, '')) in ('pagado', 'paid', 'success', 'completed', 'approved', 'confirmed')")
                ->orWhere(function ($stalePending) use ($cutoff, $stalePendingCutoff): void {
                    $stalePending
                        ->where('c.created_at', '<', $cutoff)
                        ->where('c.updated_at', '<=', $stalePendingCutoff)
                        ->whereRaw("lower(coalesce(c.estado_pago, 'pendiente')) = 'pendiente'");
                })
                ->orWhereExists(function ($items): void {
                    // Retain older non-paid carts only while they still point
                    // to a local request that needs the 48-hour decision.
                    $items
                        ->selectRaw('1')
                        ->from('facturacion_cart_items as i')
                        ->whereColumn('i.cart_id', 'c.id')
                        ->where('i.origen_tipo', 'cliente_online');
                    $this->whereClienteOnlineSolicitudLinked($items);
                });
            })
            ->where('c.id', '>', $afterId);

        $cartIds = (clone $base)
            ->orderBy('c.id')
            ->limit($perPage)
            ->pluck('c.id');

        $carts = $cartIds->map(function ($id): ?array {
            $cart = DB::table('facturacion_carts')
                ->where('id', (int) $id)
                ->first([
                    'id', 'origen_usuario_id', 'estado', 'metodo_pago', 'estado_pago',
                    'qhantuy_payment_method', 'qr_transaction_id', 'created_at', 'updated_at',
                ]);
            if (!$cart) {
                return null;
            }

            $item = DB::table('facturacion_cart_items')
                ->where('cart_id', (int) $id)
                ->where('origen_tipo', 'cliente_online')
                ->orderBy('id')
                ->first(['origen_tipo', 'origen_id', 'codigo', 'resumen_origen']);
            if (!$item) {
                return null;
            }

            $summary = $this->decode((string) ($item->resumen_origen ?? ''));

            return [
                'id' => (int) $cart->id,
                'origen_usuario_id' => (string) $cart->origen_usuario_id,
                'estado' => (string) $cart->estado,
                'metodo_pago' => (string) $cart->metodo_pago,
                'qhantuy_payment_method' => strtoupper((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE')),
                'estado_pago' => (string) $cart->estado_pago,
                'qr_transaction_id' => $cart->qr_transaction_id,
                'created_at' => $cart->created_at,
                'updated_at' => $cart->updated_at,
                'items' => [[
                    'origen_tipo' => (string) $item->origen_tipo,
                    'origen_id' => (int) $item->origen_id,
                    'codigo' => (string) ($item->codigo ?? ''),
                    'resumen_origen' => array_intersect_key((array) $summary, array_flip([
                        'qr_attempt_id',
                        'solicitud_cliente_id',
                        'solicitud_codigo',
                    ])),
                ]],
            ];
        })->filter()->values()->all();

        return response()->json([
            'ok' => true,
            'data' => [
                'carts' => $carts,
                'pagination' => [
                    'per_page' => $perPage,
                    'next_after_id' => $cartIds->isNotEmpty() ? (int) $cartIds->last() : $afterId,
                ],
            ],
        ]);
    }

    private function whereClienteOnlineSolicitudLinked($query): void
    {
        $driver = DB::connection()->getDriverName();

        match ($driver) {
            'mysql', 'mariadb' => $query->whereRaw("NULLIF(JSON_UNQUOTE(JSON_EXTRACT(i.resumen_origen, '$.solicitud_cliente_id')), 'null') IS NOT NULL"),
            'pgsql' => $query->whereRaw("(i.resumen_origen::jsonb ->> 'solicitud_cliente_id') IS NOT NULL"),
            'sqlite' => $query->whereRaw("json_extract(i.resumen_origen, '$.solicitud_cliente_id') IS NOT NULL"),
            default => $query->where('i.resumen_origen', 'like', '%"solicitud_cliente_id"%'),
        };
    }

    private function findPaidOrInvoicedCartForSolicitud(int $solicitudId, string $solicitudCode, int $excludeCartId = 0): ?object
    {
        if ($solicitudId <= 0 && $solicitudCode === '') {
            return null;
        }

        $query = DB::table('facturacion_cart_items as i')
            ->join('facturacion_carts as c', 'c.id', '=', 'i.cart_id')
            ->where(function ($match) use ($solicitudId, $solicitudCode): void {
                if ($solicitudId > 0) {
                    $match->where(function ($source) use ($solicitudId): void {
                        $source->whereRaw('lower(i.origen_tipo) = ?', [strtolower('App\\Models\\SolicitudCliente')])
                            ->where('i.origen_id', $solicitudId);
                    });

                    $driver = DB::connection()->getDriverName();
                    $idExpression = match ($driver) {
                        'mysql', 'mariadb' => "JSON_UNQUOTE(JSON_EXTRACT(i.resumen_origen, '$.solicitud_cliente_id')) = ?",
                        'pgsql' => "(i.resumen_origen::jsonb ->> 'solicitud_cliente_id') = ?",
                        'sqlite' => "json_extract(i.resumen_origen, '$.solicitud_cliente_id') = ?",
                        default => null,
                    };
                    if ($idExpression !== null) {
                        $match->orWhereRaw($idExpression, [(string) $solicitudId]);
                    }
                }

                if ($solicitudCode !== '') {
                    $match->orWhereRaw('upper(trim(coalesce(i.codigo, ?))) = ?', ['', $solicitudCode]);

                    $driver = DB::connection()->getDriverName();
                    $codeExpression = match ($driver) {
                        'mysql', 'mariadb' => "upper(trim(JSON_UNQUOTE(JSON_EXTRACT(i.resumen_origen, '$.solicitud_codigo')))) = ?",
                        'pgsql' => "upper(btrim(coalesce(i.resumen_origen::jsonb ->> 'solicitud_codigo', ''))) = ?",
                        'sqlite' => "upper(trim(coalesce(json_extract(i.resumen_origen, '$.solicitud_codigo'), ''))) = ?",
                        default => null,
                    };
                    if ($codeExpression !== null) {
                        $match->orWhereRaw($codeExpression, [$solicitudCode]);
                    }
                }
            })
            ->where(function ($state): void {
                $state->whereRaw("lower(coalesce(c.estado_pago, '')) in ('pagado','paid','success','completed','approved','confirmed')")
                    ->orWhereRaw("upper(coalesce(c.estado_emision, '')) in ('FACTURADA','PROCESADA','PENDIENTE','EMITIENDO','EMISION_INCIERTA','REGISTRADA_OFICIAL')")
                    ->orWhereExists(function ($sales): void {
                        $sales->selectRaw('1')
                            ->from('ventas as v')
                            ->whereIn('v.origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                            ->whereRaw('cast(v.origen_venta_id as varchar) = cast(c.id as varchar)')
                            ->whereRaw("upper(coalesce(v.estado_sufe, '')) not in ('ANULADA','ANULADO','RECHAZADA')")
                            ->where(function ($fiscal): void {
                                $fiscal->whereRaw("upper(coalesce(v.estado_sufe, '')) in ('PROCESADA','REGISTRADA_OFICIAL')")
                                    ->orWhereRaw("trim(coalesce(v.cuf, '')) <> ''");
                            });
                    });
            });

        if ($excludeCartId > 0) {
            $query->where('c.id', '<>', $excludeCartId);
        }

        return $query
            ->orderByDesc('c.id')
            ->first($this->paidCartSelectColumns());
    }

    private function internationalPackageReference(array $item): ?array
    {
        if (strtolower(trim((string) ($item['origen_tipo'] ?? ''))) !== strtolower('App\\Models\\ConceptoFacturacion')) {
            return null;
        }

        $summary = (array) ($item['resumen_origen'] ?? []);
        $serviceCode = strtoupper(trim((string) ($summary['codigo_servicio'] ?? '')));
        $packageCode = strtoupper(trim((string) ($summary['codigo_paquete'] ?? '')));
        $itemCode = strtoupper(trim((string) ($item['codigo'] ?? '')));
        $internationalServiceCodes = ['SRVE-2', 'SRVE-3', 'SRVE-4', 'SRVE-11', 'SRVE-12'];

        if (
            !in_array($serviceCode, $internationalServiceCodes, true)
            || $packageCode === ''
            || $itemCode !== $serviceCode.'-'.$packageCode
        ) {
            return null;
        }

        return [
            'package_code' => $packageCode,
            'item_code' => $itemCode,
        ];
    }

    private function findPaidOrInvoicedCartForPackage(string $originType, int $packageId, string $packageCode, int $excludeCartId = 0): ?object
    {
        $originType = strtolower(trim($originType));
        $packageCode = strtoupper(trim($packageCode));
        if ($originType === '' || ($packageId <= 0 && $packageCode === '')) {
            return null;
        }

        $query = DB::table('facturacion_cart_items as i')
            ->join('facturacion_carts as c', 'c.id', '=', 'i.cart_id')
            ->whereRaw('lower(i.origen_tipo) = ?', [$originType])
            ->where(function ($match) use ($packageId, $packageCode): void {
                if ($packageId > 0) {
                    $match->where('i.origen_id', $packageId);
                }
                if ($packageCode !== '') {
                    $match->orWhereRaw('upper(trim(coalesce(i.codigo, ?))) = ?', ['', $packageCode]);
                }
            })
            ->where(function ($state): void {
                $state->whereRaw("lower(coalesce(c.estado_pago, '')) in ('pagado','paid','success','completed','approved','confirmed')")
                    ->orWhereRaw("upper(coalesce(c.estado_emision, '')) in ('FACTURADA','PROCESADA','PENDIENTE','EMITIENDO','EMISION_INCIERTA','REGISTRADA_OFICIAL')")
                    ->orWhereExists(function ($sales): void {
                        $sales->selectRaw('1')
                            ->from('ventas as v')
                            ->whereIn('v.origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                            ->whereRaw('cast(v.origen_venta_id as varchar) = cast(c.id as varchar)')
                            ->whereRaw("upper(coalesce(v.estado_sufe, '')) not in ('ANULADA','ANULADO','RECHAZADA')")
                            ->where(function ($fiscal): void {
                                $fiscal->whereRaw("upper(coalesce(v.estado_sufe, '')) in ('PROCESADA','REGISTRADA_OFICIAL')")
                                    ->orWhereRaw("trim(coalesce(v.cuf, '')) <> ''");
                            });
                    });
            });

        if ($excludeCartId > 0) {
            $query->where('c.id', '<>', $excludeCartId);
        }

        return $query
            ->orderByDesc('c.id')
            ->first($this->paidCartSelectColumns());
    }

    private function paidCartSelectColumns(): array
    {
        return [
            'c.id as cart_id',
            'c.codigo_orden',
            Schema::hasColumn('facturacion_carts', 'numero_factura')
                ? 'c.numero_factura'
                : DB::raw('NULL as numero_factura'),
            'c.estado_pago',
            'c.estado_emision',
        ];
    }

    private function solicitudAlreadyPaidResponse(object $existingCart, string $solicitudCode): JsonResponse
    {
        $reference = trim((string) ($existingCart->codigo_orden ?? ''));
        $invoice = trim((string) ($existingCart->numero_factura ?? ''));
        $details = array_values(array_filter([
            $reference !== '' ? 'orden '.$reference : null,
            $invoice !== '' ? 'factura '.$invoice : null,
        ]));
        $suffix = $details !== [] ? ' ('.implode(', ', $details).')' : '';

        return response()->json([
            'ok' => false,
            'code' => 'solicitud_ya_pagada_o_facturada',
            'message' => 'La solicitud '.$solicitudCode.' ya tiene un pago confirmado o una factura vinculada'.$suffix.'.',
            'requires_confirmation' => true,
            'solicitud_codigo' => $solicitudCode,
            'existing' => [
                'cart_id' => (int) ($existingCart->cart_id ?? 0),
                'codigo_orden' => $reference !== '' ? $reference : null,
                'numero_factura' => $invoice !== '' ? $invoice : null,
                'estado_pago' => (string) ($existingCart->estado_pago ?? ''),
                'estado_emision' => (string) ($existingCart->estado_emision ?? ''),
            ],
        ], 409);
    }

    private function packageAlreadyPaidResponse(object $existingCart, string $packageCode, string $packageLabel): JsonResponse
    {
        $reference = trim((string) ($existingCart->codigo_orden ?? ''));
        $invoice = trim((string) ($existingCart->numero_factura ?? ''));
        $details = array_values(array_filter([
            $reference !== '' ? 'orden '.$reference : null,
            $invoice !== '' ? 'factura '.$invoice : null,
        ]));
        $suffix = $details !== [] ? ' ('.implode(', ', $details).')' : '';

        return response()->json([
            'ok' => false,
            'code' => 'paquete_ya_pagado_o_facturado',
            'message' => 'El '.$packageLabel.' '.$packageCode.' ya tiene un pago confirmado o una factura vinculada'.$suffix.'.',
            'requires_confirmation' => true,
            'item_codigo' => $packageCode,
            'item_tipo' => $packageLabel,
            'existing' => [
                'cart_id' => (int) ($existingCart->cart_id ?? 0),
                'codigo_orden' => $reference !== '' ? $reference : null,
                'numero_factura' => $invoice !== '' ? $invoice : null,
                'estado_pago' => (string) ($existingCart->estado_pago ?? ''),
                'estado_emision' => (string) ($existingCart->estado_emision ?? ''),
            ],
        ], 409);
    }

    public function vincularSolicitudClienteOnline(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'qr_attempt_id' => 'required|uuid',
            'origen_id' => 'required|integer|min:1',
            'solicitud_cliente_id' => 'required|integer|min:1',
            'codigo_solicitud' => 'required|string|max:120',
        ]);
        $attemptId = strtolower((string) $v['qr_attempt_id']);
        $itemCode = 'SOLQR-'.strtoupper(str_replace('-', '', $attemptId));
        $originId = (int) $v['origen_id'];

        $result = DB::transaction(function () use ($v, $attemptId, $itemCode, $originId): array {
            $itemQuery = DB::table('facturacion_cart_items as i')
                ->join('facturacion_carts as c', 'c.id', '=', 'i.cart_id')
                ->where('c.origen_usuario_id', (string) $v['origen_usuario_id'])
                ->where('i.origen_tipo', 'cliente_online');
            $item = (clone $itemQuery)
                ->where('i.codigo', $itemCode)
                ->lockForUpdate()
                ->first(['i.id', 'i.cart_id', 'i.resumen_origen', 'c.estado_pago', 'c.estado_emision']);

            if (!$item) {
                $item = (clone $itemQuery)
                    ->where('i.origen_id', $originId)
                    ->lockForUpdate()
                    ->first(['i.id', 'i.cart_id', 'i.resumen_origen', 'c.estado_pago', 'c.estado_emision']);
            }

            if (!$item) {
                return ['missing' => true];
            }
            if (strtolower(trim((string) ($item->estado_pago ?? 'pendiente'))) !== 'pagado') {
                return ['unpaid' => true];
            }

            $summary = $this->decode((string) ($item->resumen_origen ?? ''));
            $storedAttemptId = strtolower(trim((string) ($summary['qr_attempt_id'] ?? '')));
            if ($storedAttemptId !== '' && $storedAttemptId !== $attemptId) {
                return ['conflict' => true];
            }
            $linkedRequestId = (int) ($summary['solicitud_cliente_id'] ?? 0);
            if ($linkedRequestId > 0 && $linkedRequestId !== (int) $v['solicitud_cliente_id']) {
                return ['conflict' => true];
            }

            $summary['qr_attempt_id'] = $attemptId;
            $summary['solicitud_cliente_id'] = (int) $v['solicitud_cliente_id'];
            $solicitudCode = trim((string) $v['codigo_solicitud']);
            $summary['solicitud_codigo'] = $solicitudCode;
            $invoiceState = strtoupper(trim((string) ($item->estado_emision ?? '')));
            $invoiceFinalized = in_array($invoiceState, ['FACTURADA', 'PROCESADA', 'PENDIENTE', 'EMITIENDO', 'EMISION_INCIERTA', 'REGISTRADA_OFICIAL'], true)
                || $this->activeLinkedFiscalVentaForCart((int) $item->cart_id) !== null;
            $itemUpdates = [
                'resumen_origen' => json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ];
            if (!$invoiceFinalized) {
                $summary['codigo'] = $solicitudCode;
                $summary['codigo_paquete'] = $solicitudCode;
                $summary['codigo_detalle_enviado'] = $solicitudCode;
                $itemUpdates['codigo'] = $solicitudCode;
                $itemUpdates['resumen_origen'] = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            DB::table('facturacion_cart_items')->where('id', (int) $item->id)->update($itemUpdates);

            Log::info('facturacion_cart.cliente_online.solicitud_linked', [
                'cart_id' => (int) $item->cart_id,
                'cart_item_id' => (int) $item->id,
                'solicitud_cliente_id' => (int) $v['solicitud_cliente_id'],
                'solicitud_codigo' => $solicitudCode,
                'invoice_detail_code_updated' => !$invoiceFinalized,
            ]);

            return ['cart_id' => (int) $item->cart_id];
        });

        if (!empty($result['missing'])) {
            return response()->json(['ok' => false, 'message' => 'No se encontro el intento QR solicitado.'], 404);
        }
        if (!empty($result['conflict'])) {
            return response()->json(['ok' => false, 'message' => 'Este pago QR ya esta vinculado a otro envio.'], 409);
        }
        if (!empty($result['unpaid'])) {
            return response()->json(['ok' => false, 'message' => 'El pago QR aun no figura como pagado.'], 409);
        }

        return response()->json([
            'ok' => true,
            'cart' => $this->cartById((int) $result['cart_id']),
        ]);
    }

    /**
     * Persist a paid online QR that cannot be converted into a shipment because
     * its original quote metadata is incomplete. Existing cart columns are
     * used so this remains compatible with installations without migrations.
     */
    public function reportarIncidenciaClienteOnline(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'cart_id' => 'required|integer|min:1',
            'qr_attempt_id' => 'required|uuid',
            'missing_fields' => 'required|array|min:1|max:20',
            'missing_fields.*' => 'required|string|max:80',
        ]);
        $attemptId = strtolower((string) $v['qr_attempt_id']);
        $itemCode = 'SOLQR-'.strtoupper(str_replace('-', '', $attemptId));

        $result = DB::transaction(function () use ($v, $attemptId, $itemCode): array {
            $cart = DB::table('facturacion_carts')
                ->where('id', (int) $v['cart_id'])
                ->where('origen_usuario_id', (string) $v['origen_usuario_id'])
                ->lockForUpdate()
                ->first(['id', 'estado_pago', 'mensaje_emision']);
            if (!$cart) {
                return ['missing' => true];
            }
            if (!in_array(strtolower(trim((string) $cart->estado_pago)), ['pagado', 'paid', 'success', 'completed', 'approved', 'confirmed'], true)) {
                return ['unpaid' => true];
            }

            $item = DB::table('facturacion_cart_items')
                ->where('cart_id', (int) $cart->id)
                ->where('origen_tipo', 'cliente_online')
                ->where(function ($query) use ($itemCode, $attemptId): void {
                    $query->where('codigo', $itemCode)
                        ->orWhere('resumen_origen', 'like', '%'.$attemptId.'%');
                })
                ->first(['id', 'resumen_origen']);
            if (!$item) {
                return ['missing' => true];
            }

            $summary = $this->decode((string) ($item->resumen_origen ?? ''));
            if (strtolower(trim((string) ($summary['qr_attempt_id'] ?? ''))) !== $attemptId) {
                return ['conflict' => true];
            }

            $missing = array_values(array_unique(array_map(
                static fn ($field): string => preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) $field),
                (array) $v['missing_fields']
            )));
            $marker = '[QR_MISSING_SHIPMENT_DATA]';
            $details = $marker.' Intento '.$attemptId.'; faltan: '.implode(', ', $missing).'. Requiere revisión operativa.';
            $currentMessage = trim((string) ($cart->mensaje_emision ?? ''));
            $nextMessage = str_contains(strtoupper($currentMessage), $marker)
                ? $currentMessage
                : trim($details.($currentMessage !== '' ? ' | '.$currentMessage : ''));

            DB::table('facturacion_carts')->where('id', (int) $cart->id)->update([
                'mensaje_emision' => mb_substr($nextMessage, 0, 1000),
                'updated_at' => now(),
            ]);

            return ['cart_id' => (int) $cart->id];
        });

        if (!empty($result['missing'])) {
            return response()->json(['ok' => false, 'message' => 'No se encontro el pago QR asociado a este intento.'], 404);
        }
        if (!empty($result['conflict'])) {
            return response()->json(['ok' => false, 'message' => 'El intento QR no coincide con los datos del carrito.'], 409);
        }
        if (!empty($result['unpaid'])) {
            return response()->json(['ok' => false, 'message' => 'La incidencia solo puede registrarse después de confirmar el pago.'], 409);
        }

        return response()->json([
            'ok' => true,
            'cart_id' => (int) $result['cart_id'],
            'message' => 'Incidencia registrada para revisión operativa.',
        ]);
    }

    private function findExistingCartItemForUpsert(int $cartId, array $payload): ?object
    {
        $query = DB::table('facturacion_cart_items')
            ->where('cart_id', $cartId)
            ->where('origen_tipo', (string) ($payload['origen_tipo'] ?? ''))
            ->where('origen_id', (int) ($payload['origen_id'] ?? 0));

        $existingRows = $query->orderBy('id')->get();
        if ($existingRows->isEmpty()) {
            return null;
        }

        if (!$this->isConceptoFacturacionOrigin((string) ($payload['origen_tipo'] ?? ''))) {
            return $existingRows->first();
        }

        $incomingResumen = (array) ($payload['resumen_origen'] ?? []);
        $incomingUnitAmount = round((float) ($payload['monto_base'] ?? 0), 2);
        $incomingDescription = trim((string) ($incomingResumen['descripcion_servicio'] ?? ''));
        $incomingCode = $this->resolveConceptVariantCodeFromPayload($payload);

        foreach ($existingRows as $existing) {
            $existingResumen = $this->decode((string) ($existing->resumen_origen ?? ''));
            $existingUnitAmount = round((float) ($existing->monto_base ?? 0), 2);
            $existingDescription = trim((string) ($existingResumen['descripcion_servicio'] ?? ''));
            $existingCode = $this->resolveConceptVariantCodeFromRow($existing);

            $sameVariant = $incomingCode !== ''
                && $existingCode !== ''
                && mb_strtolower($this->extractVariantBaseCode($incomingCode)) === mb_strtolower($this->extractVariantBaseCode($existingCode))
                && $incomingUnitAmount === $existingUnitAmount
                && mb_strtolower($incomingDescription) === mb_strtolower($existingDescription);

            if ($sameVariant) {
                return $existing;
            }
        }

        $existing = $existingRows->first();
        $existingResumen = $this->decode((string) ($existing->resumen_origen ?? ''));
        $existingUnitAmount = round((float) ($existing->monto_base ?? 0), 2);
        $existingDescription = trim((string) ($existingResumen['descripcion_servicio'] ?? ''));
        $existingCode = $this->resolveConceptVariantCodeFromRow($existing);
        Log::info('facturacion_cart.upsert_item.force_insert_variant', [
            'cart_id' => $cartId,
            'origen_id' => (int) ($payload['origen_id'] ?? 0),
            'existing_item_id' => (int) ($existing->id ?? 0),
            'incoming_code' => $incomingCode,
            'existing_code' => $existingCode,
            'incoming_monto_base' => $incomingUnitAmount,
            'existing_monto_base' => $existingUnitAmount,
            'incoming_descripcion' => $incomingDescription,
            'existing_descripcion' => $existingDescription,
        ]);

        return null;
    }

    public function updateItem(Request $request, int $itemId): JsonResponse
    {
        return $this->withDraftRequestLock($request, fn () => $this->saveItemUpdate($request, $itemId));
    }

    private function saveItemUpdate(Request $request, int $itemId): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'codigo' => 'required|string|max:120',
            'titulo' => 'required|string|max:255',
            'nombre_servicio' => 'nullable|string|max:255',
            'nombre_destinatario' => 'nullable|string|max:255',
            'cantidad' => 'nullable|integer|min:1|max:999',
            'contenido' => 'nullable|string|max:255',
            'direccion' => 'nullable|string|max:255',
            'ciudad' => 'nullable|string|max:255',
            'peso' => 'nullable|numeric|min:0',
            'precio' => 'nullable|numeric|min:0',
            'monto_base' => 'nullable|numeric|min:0',
            'monto_extras' => 'nullable|numeric|min:0',
            'total_linea' => 'nullable|numeric|min:0',
            'confirmar_reagregar' => 'sometimes|boolean',
            'actividad_economica' => 'nullable|string|max:20',
            'codigo_sin' => 'nullable|string|max:50',
            'codigo_producto' => 'nullable|string|max:50',
            'codigo_detalle_enviado' => 'nullable|string|max:120',
            'codigo_producto_fiscal' => 'nullable|string|max:120',
            'codigo_paquete' => 'nullable|string|max:120',
            'descripcion_servicio' => 'nullable|string|max:255',
            'unidad_medida' => 'nullable|integer|min:1',
        ]);

        Log::info('facturacion_cart.update_item.request', [
            'item_id' => $itemId,
            'origen_usuario_id' => (string) ($v['origen_usuario_id'] ?? ''),
            'codigo' => (string) ($v['codigo'] ?? ''),
            'cantidad' => array_key_exists('cantidad', $v) ? (int) $v['cantidad'] : null,
            'precio' => array_key_exists('precio', $v) ? round((float) $v['precio'], 2) : null,
            'monto_base' => array_key_exists('monto_base', $v) ? round((float) $v['monto_base'], 2) : null,
            'total_linea' => array_key_exists('total_linea', $v) ? round((float) $v['total_linea'], 2) : null,
            'descripcion_servicio' => (string) ($v['descripcion_servicio'] ?? ''),
            'codigo_producto' => (string) ($v['codigo_producto'] ?? ''),
            'codigo_detalle_enviado' => (string) ($v['codigo_detalle_enviado'] ?? ''),
            'codigo_producto_fiscal' => (string) ($v['codigo_producto_fiscal'] ?? ''),
            'codigo_paquete' => (string) ($v['codigo_paquete'] ?? ''),
        ]);

        $row = DB::table('facturacion_cart_items as i')
            ->join('facturacion_carts as c', 'c.id', '=', 'i.cart_id')
            ->where('i.id', $itemId)
            ->where('c.origen_usuario_id', $v['origen_usuario_id'])
            ->where('c.estado', 'borrador')
            ->select('i.*', 'c.id as cart_id_ref', 'c.estado_emision as cart_emission_state')
            ->first();
        if (!$row) {
            return response()->json(['ok' => false, 'message' => 'Item no encontrado.'], 404);
        }

        $this->assertDraftEmissionEditable($row->cart_emission_state);
        $r = $this->decode((string) ($row->resumen_origen ?? ''));
        $resolvedCodigo = trim((string) ($v['codigo'] ?? ($r['codigo'] ?? '')));
        if (strtolower(trim((string) ($row->origen_tipo ?? ''))) === strtolower('App\\Models\\SolicitudCliente')) {
            $existingPaidOrInvoiced = $this->findPaidOrInvoicedCartForSolicitud(
                (int) ($row->origen_id ?? 0),
                strtoupper($resolvedCodigo),
                (int) $row->cart_id_ref
            );
            if ($existingPaidOrInvoiced && !filter_var($v['confirmar_reagregar'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return $this->solicitudAlreadyPaidResponse($existingPaidOrInvoiced, strtoupper($resolvedCodigo));
            }
            if ($existingPaidOrInvoiced) {
                Log::warning('facturacion_cart.update_item.solicitud_duplicate_confirmation_accepted', [
                    'item_id' => $itemId,
                    'origen_usuario_id' => (string) $v['origen_usuario_id'],
                    'solicitud_id' => (int) ($row->origen_id ?? 0),
                    'codigo_solicitud' => strtoupper($resolvedCodigo),
                    'existing_cart_id' => (int) $existingPaidOrInvoiced->cart_id,
                    'existing_codigo_orden' => (string) ($existingPaidOrInvoiced->codigo_orden ?? ''),
                    'existing_numero_factura' => (string) ($existingPaidOrInvoiced->numero_factura ?? ''),
                ]);
            }
        }
        $r['codigo'] = $resolvedCodigo;
        $r['codigo_detalle_enviado'] = trim((string) ($v['codigo_detalle_enviado'] ?? ($resolvedCodigo !== '' ? $resolvedCodigo : ($r['codigo_detalle_enviado'] ?? ''))));
        $r['contenido'] = trim((string) ($v['contenido'] ?? ($r['contenido'] ?? '')));
        $r['peso'] = isset($v['peso']) ? round((float) $v['peso'], 3) : (float) ($r['peso'] ?? 0);
        $r['destinatario'] = trim((string) ($v['nombre_destinatario'] ?? ($r['destinatario'] ?? '')));
        $r['direccion'] = trim((string) ($v['direccion'] ?? ($r['direccion'] ?? '')));
        $r['ciudad'] = trim((string) ($v['ciudad'] ?? ($r['ciudad'] ?? '')));
        $r['actividad_economica'] = trim((string) ($v['actividad_economica'] ?? ($r['actividad_economica'] ?? '')));
        $r['codigo_sin'] = trim((string) ($v['codigo_sin'] ?? ($r['codigo_sin'] ?? '')));
        $r['codigo_producto'] = trim((string) ($v['codigo_producto'] ?? ($r['codigo_producto'] ?? '')));
        $r['codigo_paquete'] = trim((string) ($v['codigo_paquete'] ?? ($r['codigo_paquete'] ?? $resolvedCodigo)));
        $r['codigo_producto_fiscal'] = trim((string) ($v['codigo_producto_fiscal'] ?? ($r['codigo_producto_fiscal'] ?? $r['codigo_producto'] ?? $resolvedCodigo)));
        $r['descripcion_servicio'] = trim((string) ($v['descripcion_servicio'] ?? ($r['descripcion_servicio'] ?? '')));
        $r['unidad_medida'] = isset($v['unidad_medida']) ? (int) $v['unidad_medida'] : ($r['unidad_medida'] ?? null);

        $cantidad = isset($v['cantidad'])
            ? max(1, (int) $v['cantidad'])
            : max(1, (int) ($row->cantidad ?? 1));
        $montoExtras = isset($v['monto_extras']) ? round((float) $v['monto_extras'], 2) : round((float) ($row->monto_extras ?? 0), 2);
        $montoBase = isset($v['precio'])
            ? round((float) $v['precio'], 2)
            : (isset($v['monto_base']) ? round((float) $v['monto_base'], 2) : round((float) ($row->monto_base ?? 0), 2));
        $totalLinea = isset($v['total_linea'])
            ? round((float) $v['total_linea'], 2)
            : round((($montoBase + $montoExtras) * $cantidad), 2);

        $r['precio'] = $montoBase;
        $r['monto_base'] = $montoBase;
        $r['monto_extras'] = $montoExtras;
        $r['total_linea'] = $totalLinea;

        DB::table('facturacion_cart_items')->where('id', $itemId)->update([
            'codigo' => $resolvedCodigo,
            'titulo' => trim((string) $v['titulo']),
            'nombre_servicio' => $this->nullBlank($v['nombre_servicio'] ?? null),
            'nombre_destinatario' => $this->nullBlank($v['nombre_destinatario'] ?? null),
            'resumen_origen' => json_encode($r, JSON_UNESCAPED_UNICODE),
            'cantidad' => $cantidad,
            'monto_base' => $montoBase,
            'monto_extras' => $montoExtras,
            'total_linea' => $totalLinea,
            'updated_at' => now(),
        ]);

        Log::info('facturacion_cart.update_item.persisted', [
            'item_id' => $itemId,
            'cart_id' => (int) $row->cart_id_ref,
            'saved_row' => [
                'codigo' => $resolvedCodigo,
                'cantidad' => $cantidad,
                'monto_base' => $montoBase,
                'monto_extras' => $montoExtras,
                'total_linea' => $totalLinea,
                'resumen' => $this->summarizeResumenForLog($r),
            ],
            'cart_rows_before_recalc' => $this->summarizeCartRowsForLog((int) $row->cart_id_ref),
        ]);

        $this->recalc((int) $row->cart_id_ref);
        return response()->json(['ok' => true, 'cart' => $this->cartById((int) $row->cart_id_ref)]);
    }

    public function removeItem(Request $request, int $itemId): JsonResponse
    {
        return $this->withDraftRequestLock($request, fn () => $this->removeDraftItem($request, $itemId));
    }

    private function removeDraftItem(Request $request, int $itemId): JsonResponse
    {
        $validated = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'cantidad' => 'nullable|integer|min:1|max:999',
            'current_quantity' => 'nullable|integer|min:1|max:999',
        ]);
        $userId = (string) $validated['origen_usuario_id'];
        $row = DB::table('facturacion_cart_items as i')
            ->join('facturacion_carts as c', 'c.id', '=', 'i.cart_id')
            ->where('i.id', $itemId)->where('c.origen_usuario_id', $userId)->where('c.estado', 'borrador')
            ->select('i.*', 'c.id as cart_id_ref', 'c.estado_emision as cart_emission_state')->first();
        if (!$row) {
            return response()->json(['ok' => false, 'message' => 'Item no encontrado.'], 404);
        }

        $this->assertDraftEmissionEditable($row->cart_emission_state);
        $cantidadActual = max(
            1,
            (int) ($row->cantidad ?? 1),
            (int) ($validated['current_quantity'] ?? 1)
        );
        $cantidadAQuitar = max(1, min($cantidadActual, (int) ($validated['cantidad'] ?? $cantidadActual)));

        if ($cantidadAQuitar < $cantidadActual) {
            $montoBase = round((float) ($row->monto_base ?? 0), 2);
            $montoExtras = round((float) ($row->monto_extras ?? 0), 2);
            $cantidadRestante = max(1, $cantidadActual - $cantidadAQuitar);

            DB::table('facturacion_cart_items')->where('id', $itemId)->update([
                'cantidad' => $cantidadRestante,
                'total_linea' => round(($montoBase + $montoExtras) * $cantidadRestante, 2),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('facturacion_cart_items')->where('id', $itemId)->delete();
        }

        $this->recalc((int) $row->cart_id_ref);
        return response()->json(['ok' => true, 'cart' => $this->cartById((int) $row->cart_id_ref)]);
    }

    public function clear(Request $request): JsonResponse
    {
        return $this->withDraftRequestLock($request, fn () => $this->clearDraft($request));
    }

    private function clearDraft(Request $request): JsonResponse
    {
        $userId = (string) $request->validate(['origen_usuario_id' => 'required|string|max:60'])['origen_usuario_id'];
        $draft = $this->editableDraftQuery($userId)->latest('id')->first();
        if (!$draft) return response()->json(['ok' => true, 'cart' => null]);

        $this->assertDraftEmissionEditable($draft->estado_emision);
        DB::table('facturacion_cart_items')->where('cart_id', $draft->id)->delete();
        DB::table('facturacion_carts')->where('id', (int) $draft->id)->delete();

        return response()->json([
            'ok' => true,
            'cart' => null,
            'draft_deleted' => true,
            'deleted_cart_id' => (int) $draft->id,
        ]);
    }

    public function discardRejected(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cart_id' => 'required|integer|min:1',
            'note' => 'nullable|string|max:500',
        ]);

        $cart = DB::table('facturacion_carts')->where('id', (int) $validated['cart_id'])->first();
        if (!$cart) {
            return response()->json([
                'ok' => false,
                'message' => 'No se encontro la venta rechazada indicada.',
            ], 404);
        }

        $estadoEmision = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        if ($estadoEmision !== 'RECHAZADA') {
            return response()->json([
                'ok' => false,
                'message' => 'Solo se puede descartar localmente una venta rechazada.',
            ], 422);
        }

        $note = trim((string) ($validated['note'] ?? '')) ?: 'Venta rechazada descartada localmente.';
        $reviewer = auth()->user();
        $reviewedBy = trim((string) (
            $reviewer->email
            ?? $reviewer->name
            ?? $reviewer->nombre
            ?? $reviewer->id
            ?? 'sistema'
        ));
        $reviewNote = 'Factura rechazada descartada y revisada automaticamente al anular la venta.';

        DB::table('facturacion_carts')
            ->where('id', (int) $cart->id)
            ->update([
                'estado' => 'descartado',
                'mensaje_emision' => $note,
                'anulada_at' => now(),
                'anulada_por_user_id' => $reviewer->id ?? null,
                'anulada_por_nombre' => trim((string) ($reviewer->nombre ?? $reviewer->name ?? $reviewer->email ?? '')) ?: null,
                'anulada_por_email' => trim((string) ($reviewer->email ?? '')) ?: null,
                'anulacion_motivo' => $note,
                'anulacion_tipo' => 'DESCARTE_LOCAL_RECHAZADA',
                'incidencia_revisada_at' => now(),
                'incidencia_revisada_por' => $reviewedBy,
                'incidencia_revision_nota' => $reviewNote,
                'updated_at' => now(),
            ]);

        return response()->json([
            'ok' => true,
            'message' => $note,
            'cart' => $this->cartById((int) $cart->id),
            'local_only' => true,
        ]);
    }

    public function payment(Request $request): JsonResponse
    {
        return $this->withDraftRequestLock($request, fn () => $this->saveDraftPayment($request));
    }

    private function saveDraftPayment(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'metodo_pago' => 'required|in:efectivo,qr',
            'estado_pago' => 'nullable|in:pendiente,pagado,fallido,cancelado',
        ]);

        $cart = $this->editableDraftQuery((string) $v['origen_usuario_id'])
            ->latest('id')
            ->first();

        if (!$cart) {
            return response()->json(['ok' => false, 'message' => 'No se encontro un borrador de facturacion activo.'], 422);
        }

        $this->assertDraftEmissionEditable($cart->estado_emision);
        $metodoPago = (string) $v['metodo_pago'];
        $estadoPago = (string) ($v['estado_pago'] ?? ($metodoPago === 'efectivo' ? 'pagado' : 'pendiente'));

        DB::table('facturacion_carts')->where('id', $cart->id)->update([
            'metodo_pago' => $metodoPago,
            'estado_pago' => $estadoPago,
            'updated_at' => now(),
        ]);

        return response()->json(['ok' => true, 'cart' => $this->cartById((int) $cart->id)]);
    }

    public function emitir(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'cart_id' => 'nullable|integer|min:1',
            'modalidad_facturacion' => 'nullable|in:con_datos,sin_cliente',
            'canal_emision' => 'nullable|in:factura_electronica,qr',
            'tipo_documento' => 'nullable|string|max:20',
            'numero_documento' => 'nullable|string|max:80',
            'complemento_documento' => 'nullable|string|max:30',
            'razon_social' => 'nullable|string|max:255',
            'correo_facturacion' => 'nullable|email|max:50',
            'codigo_orden_mode' => 'nullable|in:same,new',
            'reintentar_si_no_encontrada' => 'nullable|boolean',
            'qr_payment_method' => 'nullable|in:QRSIMPLE,T2P',
            'canal_operativo' => 'nullable|in:normal,contrato',
            'contabiliza_en_caja' => 'nullable|boolean',
            'es_cuenta_por_cobrar' => 'nullable|boolean',
            'empresa_id' => 'nullable|integer|min:1',
            'empresa_codigo_cliente' => 'nullable|string|max:60',
            'empresa_nombre' => 'nullable|string|max:255',
            'empresa_sigla' => 'nullable|string|max:60',
        ]);
        $userId = (string) $validated['origen_usuario_id'];
        $cartId = isset($validated['cart_id']) ? (int) $validated['cart_id'] : 0;
        $retryUncertainFiscalOrder = filter_var($validated['reintentar_si_no_encontrada'] ?? false, FILTER_VALIDATE_BOOL);
        $lock = Cache::lock($this->emitLockKey($userId), 300);
        if (!$lock->get()) {
            return response()->json([
                'ok' => false,
                'message' => 'Ya existe una emision en curso para este usuario. Espera unos segundos y vuelve a intentar.',
            ], 429);
        }

        try {
        if ($retryUncertainFiscalOrder) {
            if ($cartId <= 0) {
                return response()->json(['ok' => false, 'message' => 'El reintento requiere el carrito original.'], 422);
            }

            $retryCart = DB::table('facturacion_carts')
                ->where('id', $cartId)
                ->where('origen_usuario_id', $userId)
                ->where('canal_emision', 'factura_electronica')
                ->where('estado', 'borrador')
                ->whereRaw("upper(coalesce(estado_emision, '')) = 'EMISION_INCIERTA'")
                ->whereRaw("lower(coalesce(estado_pago, '')) = 'pagado'")
                ->where(function ($payment) {
                    $payment->whereRaw("lower(coalesce(metodo_pago, '')) = 'efectivo'")
                        ->orWhere(function ($qr) {
                            $qr->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                                ->whereNotNull('qr_transaction_id')
                                ->where('qr_transaction_id', '<>', '');
                        });
                })
                ->whereNotNull('codigo_orden')
                ->where('codigo_orden', '<>', '')
                ->first();

            if (!$retryCart) {
                return response()->json([
                    'ok' => false,
                    'message' => 'La reemisión solo está disponible para una venta en efectivo o QR, pagada y en emisión incierta.',
                ], 409);
            }

            $cartPaymentMethod = strtolower(trim((string) $retryCart->metodo_pago));
            if (!in_array($cartPaymentMethod, ['efectivo', 'qr'], true)) {
                return response()->json(['ok' => false, 'message' => 'El medio de pago no permite reemitir esta factura.'], 409);
            }

            if ($cartPaymentMethod === 'qr') {
                $paymentMethod = strtoupper(trim((string) ($retryCart->qhantuy_payment_method ?? 'QRSIMPLE')));
                if (!in_array($paymentMethod, ['QRSIMPLE', 'T2P'], true)) {
                    return response()->json(['ok' => false, 'message' => 'No se pudo verificar el medio de pago QR registrado.'], 409);
                }

                $paymentQuery = DB::table('qhantuy_qr_payments')
                    ->where('internal_code', $retryCart->codigo_orden)
                    ->where('transaction_id', (int) $retryCart->qr_transaction_id)
                    ->where('payment_status', 'success')
                    ->where('payment_method', $paymentMethod)
                    ->where('checkout_amount', round((float) $retryCart->total, 2))
                    ->where('checkout_currency', 'BOB');
                if ($paymentMethod === 'T2P') {
                    $paymentQuery->where('qhantuy_cart_id', $cartId);
                } else {
                    $paymentQuery->where(function ($query) use ($cartId) {
                        $query->whereNull('qhantuy_cart_id')->orWhere('qhantuy_cart_id', $cartId);
                    });
                }
                if (!$paymentQuery->exists()) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'El pago QR no coincide con la orden, monto y transacción registrados. No se reemitió la factura.',
                    ], 409);
                }
            }

            $order = trim((string) $retryCart->codigo_orden);
            $hasPriorSale = DB::table('ventas')->where(function ($query) use ($order, $cartId) {
                $query->where('codigoOrden', $order)
                    ->orWhere(function ($origin) use ($cartId) {
                        $origin->whereRaw('cast(origen_venta_id as varchar) = cast(? as varchar)', [$cartId])
                            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote']);
                    });
            })->exists();
            if ($hasPriorSale) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Esta orden ya tiene un registro de factura local. Se requiere conciliarlo antes de reemitir.',
                ], 409);
            }

            $lookup = app(FacturaVentaApiController::class)->lookupFiscalInvoiceByOrder($order);
            if (($lookup['result'] ?? '') === 'found') {
                if ($this->recoverUncertainFiscalEmission($cartId, $lookup['invoice'])) {
                    return $this->recoveredCartResponse($cartId);
                }

                return response()->json([
                    'ok' => true,
                    'cart' => $this->cartById($cartId),
                    'respuesta' => [
                        'estado' => 'EMISION_INCIERTA',
                        'codigoOrden' => $order,
                        'mensaje' => 'SEFE encontró esta orden, pero SAFE no pudo vincularla automáticamente. No se envió otra factura.',
                    ],
                    'status_code' => 202,
                ], 202);
            }
            if (($lookup['result'] ?? '') === 'pending') {
                return response()->json([
                    'ok' => true,
                    'cart' => $this->cartById($cartId),
                    'respuesta' => [
                        'estado' => 'EMISION_INCIERTA',
                        'codigoOrden' => $order,
                        'mensaje' => 'SEFE todavía muestra la orden en proceso. No se reenvió la factura; consulta nuevamente en unos instantes.',
                    ],
                    'status_code' => 202,
                ], 202);
            }
            if (($lookup['result'] ?? '') !== 'not_found') {
                return response()->json([
                    'ok' => false,
                    'cart' => $this->cartById($cartId),
                    'message' => 'No se pudo confirmar en SEFE que la orden no exista. No se reenvió la factura; inténtalo más tarde.',
                    'status_code' => 503,
                ], 503);
            }

            Log::info('FacturacionCart reemision incierta autorizada tras confirmar orden ausente en SEFE.', [
                'user_id' => $userId,
                'cart_id' => $cartId,
                'codigo_orden' => $order,
                'metodo_pago' => $cartPaymentMethod,
            ]);
        }

        $cartQuery = DB::table('facturacion_carts')
            ->where('origen_usuario_id', $userId);
        if ($retryUncertainFiscalOrder) {
            $cartQuery->where('id', $cartId)
                ->where('canal_emision', 'factura_electronica')
                ->where('estado', 'borrador')
                ->whereRaw("upper(coalesce(estado_emision, '')) = 'EMISION_INCIERTA'")
                ->whereRaw("lower(coalesce(estado_pago, '')) = 'pagado'")
                ->where(function ($payment) {
                    $payment->whereRaw("lower(coalesce(metodo_pago, '')) = 'efectivo'")
                        ->orWhere(function ($qr) {
                            $qr->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                                ->whereNotNull('qr_transaction_id')
                                ->where('qr_transaction_id', '<>', '');
                        });
                });
        } else {
            $cartQuery->whereRaw("upper(coalesce(estado_emision, '')) not in ('EMITIENDO','EMISION_INCIERTA','PENDIENTE')");
        }

        if ($cartId > 0) {
            $cartQuery->where('id', $cartId);
            if ($retryUncertainFiscalOrder) {
                $cartQuery->whereNotNull('codigo_orden')->where('codigo_orden', '<>', '');
            } else {
                $cartQuery->where(function ($query) {
                    $query->where('estado', 'borrador')
                        ->orWhere(function ($qr) {
                            $qr->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                                ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pagado'")
                                ->whereNotNull('qr_transaction_id')
                                ->whereRaw("upper(coalesce(estado_emision, 'NO_APLICA')) in ('NO_APLICA','ERROR','RECHAZADA','ANULADA')");
                        })
                        ->orWhere(function ($qr) {
                            $qr->where('estado', 'pendiente_pago')
                                ->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                                ->whereRaw("lower(coalesce(estado_pago, '')) in ('cancelado','fallido','failed','expired','rejected')")
                                ->whereRaw("upper(coalesce(estado_emision, 'NO_APLICA')) in ('NO_APLICA','ERROR','RECHAZADA','ANULADA')");
                        });
                });
            }
        } else {
            $cartQuery->where(function ($query) {
                $query->where('estado', 'borrador')
                    ->orWhere(function ($qr) {
                        $qr->where('estado', 'pendiente_pago')
                            ->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                            ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) <> 'pagado'");
                    });
            });
        }

        if ($cartId > 0) {
            $cart = $cartQuery->latest('id')->first();
        } else {
            $candidates = (clone $cartQuery)->orderByDesc('id')->limit(2)->get();
            if ($candidates->count() > 1) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Hay varios borradores activos. Envía el cart_id del carrito que quieres emitir.',
                ], 409);
            }
            $cart = $candidates->first();
        }
        if (!$cart) {
            $blockedQuery = DB::table('facturacion_carts')->where('origen_usuario_id', $userId);
            if ($cartId > 0) {
                $blockedQuery->where('id', $cartId);
            } else {
                $blockedQuery->whereRaw("upper(coalesce(estado_emision, '')) in ('EMITIENDO','EMISION_INCIERTA','PENDIENTE')");
            }
            $blockedCart = $blockedQuery->latest('id')->first(['id', 'codigo_orden', 'estado_emision', 'canal_emision']);
            $blockedState = strtoupper(trim((string) ($blockedCart->estado_emision ?? '')));

            if ($blockedCart && $blockedCart->canal_emision === 'factura_electronica'
                && in_array($blockedState, self::LOCKED_EMISSIONS, true) && filled($blockedCart->codigo_orden)) {
                $this->recoverUncertainFiscalEmission((int) $blockedCart->id);

                return $this->recoveredCartResponse((int) $blockedCart->id);
            }
            if ($blockedState === 'FACTURADA') {
                return $this->recoveredCartResponse((int) $blockedCart->id);
            }
            if ($blockedState === 'EMITIENDO') {
                return response()->json([
                    'ok' => false,
                    'estado' => 'EMITIENDO',
                    'message' => 'La emision sigue en curso. Consulta el estado antes de intentar nuevamente.',
                    'codigo_orden' => $blockedCart->codigo_orden ?? null,
                ], 409);
            }
            if ($blockedState === 'PENDIENTE') {
                return response()->json([
                    'ok' => false,
                    'estado' => 'PENDIENTE',
                    'message' => 'La factura esta pendiente de respuesta fiscal. Consulta su estado; no se emitira otra factura.',
                    'codigo_orden' => $blockedCart->codigo_orden ?? null,
                ], 409);
            }

            return response()->json(['ok' => false, 'message' => 'No se encontro un borrador de facturacion activo.'], 422);
        }

        if ($request->attributes->get('settle_confirmed_card')
            && (!self::unsettledCardCarts()->where('id', $cart->id)->exists()
                || $cart->estado_pago !== 'pagado'
                || app(QhantuyQrController::class)->confirmedCardPaymentForCart($cart) === null)) {
            return response()->json(['ok' => false, 'message' => 'El cobro de tarjeta requiere verificación.'], 409);
        }

        $activeLinkedVenta = $this->activeLinkedFiscalVentaForCart((int) $cart->id);
        if ($activeLinkedVenta) {
            return response()->json([
                'ok' => false,
                'message' => 'Este carrito ya tiene una factura fiscal activa. No se emitio otra factura; revisa la venta existente por su CUF.',
                'factura_existente' => [
                    'venta_id' => (int) $activeLinkedVenta->id,
                    'codigoOrden' => $activeLinkedVenta->codigoOrden,
                    'numeroFactura' => $activeLinkedVenta->numero_factura,
                    'cuf' => $activeLinkedVenta->cuf,
                    'estadoSufe' => $activeLinkedVenta->estado_sufe,
                ],
            ], 409);
        }

        $overrideCanal = in_array((string) ($validated['canal_emision'] ?? ''), ['factura_electronica', 'qr'], true)
            ? (string) $validated['canal_emision']
            : strtolower(trim((string) ($cart->canal_emision ?? 'factura_electronica')));
        if (!in_array($overrideCanal, ['factura_electronica', 'qr'], true)) {
            $overrideCanal = 'factura_electronica';
        }

        $overrideMode = in_array((string) ($validated['modalidad_facturacion'] ?? ''), ['con_datos', 'sin_cliente'], true)
            ? (string) $validated['modalidad_facturacion']
            : (string) ($cart->modalidad_facturacion ?? 'con_datos');
        $codigoOrdenMode = in_array((string) ($validated['codigo_orden_mode'] ?? 'same'), ['same', 'new'], true)
            ? (string) ($validated['codigo_orden_mode'] ?? 'same')
            : 'same';
        $preservePaidQrPayment = strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'qr'
            && strtolower(trim((string) ($cart->estado_pago ?? ''))) === 'pagado'
            && trim((string) ($cart->qr_transaction_id ?? '')) !== '';
        $storedQrPaymentMethod = strtoupper(trim((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE')));
        if (!in_array($storedQrPaymentMethod, ['QRSIMPLE', 'T2P'], true)) {
            $storedQrPaymentMethod = 'QRSIMPLE';
        }
        $currentQrOrderCode = trim((string) ($cart->codigo_orden ?? ''));
        $currentQrOrderCode = $currentQrOrderCode !== ''
            ? $this->normalizeBridgeCodigoOrden($currentQrOrderCode, 'qr')
            : '';
        $currentQrPayment = $currentQrOrderCode !== ''
            ? DB::table('qhantuy_qr_payments')->where('internal_code', $currentQrOrderCode)->first()
            : null;
        $attemptPaymentMethod = strtoupper(trim((string) ($currentQrPayment->payment_method ?? '')));
        if (in_array($attemptPaymentMethod, ['QRSIMPLE', 'T2P'], true)) {
            $storedQrPaymentMethod = $attemptPaymentMethod;
        }
        $requestedQrPaymentMethod = strtoupper(trim((string) ($validated['qr_payment_method'] ?? $storedQrPaymentMethod)));
        if (!in_array($requestedQrPaymentMethod, ['QRSIMPLE', 'T2P'], true)) {
            $requestedQrPaymentMethod = $storedQrPaymentMethod;
        }
        $hasPreviousQrAttempt = $currentQrPayment !== null || trim((string) ($cart->qr_transaction_id ?? '')) !== '';
        $previousQrAttemptStatus = strtolower(trim((string) (
            $currentQrPayment->payment_status
            ?? $cart->estado_pago
            ?? 'holding'
        )));
        $previousQrAttemptClosed = in_array($previousQrAttemptStatus, [
            'cancelled', 'canceled', 'cancelado', 'rejected', 'fallido', 'failed', 'failure', 'expired', 'error',
        ], true);
        if ($overrideCanal === 'qr'
            && !$preservePaidQrPayment
            && $hasPreviousQrAttempt
            && !$previousQrAttemptClosed
            && $requestedQrPaymentMethod !== $storedQrPaymentMethod) {
            return response()->json([
                'ok' => false,
                'code' => 'qr_payment_method_conflict',
                'payment_method' => $storedQrPaymentMethod,
                'message' => 'Esta venta ya tiene un cobro pendiente con otro medio. Consulta o termina esa orden antes de iniciar una distinta.',
            ], 409);
        }
        $resolvedQrPaymentMethod = $preservePaidQrPayment
            ? $storedQrPaymentMethod
            : ($overrideCanal === 'qr' ? $requestedQrPaymentMethod : $storedQrPaymentMethod);
        $resolvedMetodoPago = $preservePaidQrPayment
            ? 'qr'
            : ($overrideCanal === 'qr' ? 'qr' : 'efectivo');
        $resolvedEstadoPago = $preservePaidQrPayment
            ? 'pagado'
            : ($overrideCanal === 'qr' ? 'pendiente' : 'pagado');
        $resolvedQrTransactionId = $preservePaidQrPayment
            ? ($cart->qr_transaction_id ?? null)
            : ($overrideCanal === 'qr' && !$previousQrAttemptClosed ? ($cart->qr_transaction_id ?? null) : null);
        $canalOperativo = in_array((string) ($validated['canal_operativo'] ?? ($cart->canal_operativo ?? 'normal')), ['normal', 'contrato'], true)
            ? (string) ($validated['canal_operativo'] ?? ($cart->canal_operativo ?? 'normal'))
            : 'normal';
        $esCuentaPorCobrar = array_key_exists('es_cuenta_por_cobrar', $validated)
            ? (bool) $validated['es_cuenta_por_cobrar']
            : ((bool) ($cart->es_cuenta_por_cobrar ?? false) || $canalOperativo === 'contrato');
        $contabilizaEnCaja = array_key_exists('contabiliza_en_caja', $validated)
            ? (bool) $validated['contabiliza_en_caja']
            : (isset($cart->contabiliza_en_caja) ? (bool) $cart->contabiliza_en_caja : true);
        if ($canalOperativo === 'contrato') {
            $esCuentaPorCobrar = true;
            $contabilizaEnCaja = false;
        }
        $isPaidQrInvoiceConversion = $preservePaidQrPayment && $overrideCanal === 'factura_electronica';
        $latestLinkedVenta = $this->latestLinkedVentaForCart((int) ($cart->id ?? 0));
        $latestLinkedVentaStatus = strtoupper(trim((string) ($latestLinkedVenta->estado_sufe ?? '')));
        $shouldForceNewCodigoOrden = $isPaidQrInvoiceConversion
            && in_array($latestLinkedVentaStatus, ['ANULADA', 'ANULADO'], true);
        $effectiveCodigoOrdenMode = $shouldForceNewCodigoOrden ? 'new' : $codigoOrdenMode;
        Log::info('FacturacionCartIntegrationController emitir: configuracion de reintento.', [
            'user_id' => $userId,
            'cart_id' => $cart->id ?? null,
            'codigo_orden_actual' => $cart->codigo_orden ?? null,
            'codigo_orden_mode' => $codigoOrdenMode,
            'effective_codigo_orden_mode' => $effectiveCodigoOrdenMode,
            'override_canal' => $overrideCanal,
            'preserve_paid_qr_payment' => $preservePaidQrPayment,
            'is_paid_qr_invoice_conversion' => $isPaidQrInvoiceConversion,
            'should_force_new_codigo_orden' => $shouldForceNewCodigoOrden,
            'linked_venta_id' => $latestLinkedVenta->id ?? null,
            'linked_venta_status' => $latestLinkedVentaStatus !== '' ? $latestLinkedVentaStatus : null,
            'estado_pago' => $cart->estado_pago ?? null,
            'estado_emision' => $cart->estado_emision ?? null,
            'qr_transaction_id' => $cart->qr_transaction_id ?? null,
        ]);

        DB::table('facturacion_carts')->where('id', $cart->id)->update([
            'modalidad_facturacion' => $overrideMode,
            'canal_emision' => $overrideCanal,
            'metodo_pago' => $resolvedMetodoPago,
            'qhantuy_payment_method' => $resolvedQrPaymentMethod,
            'estado_pago' => $resolvedEstadoPago,
            'qr_transaction_id' => $resolvedQrTransactionId,
            'codigo_seguimiento_fiscal' => $overrideCanal === 'qr' ? ($cart->codigo_seguimiento_fiscal ?? null) : null,
            'tipo_documento' => $validated['tipo_documento'] ?? $cart->tipo_documento,
            'numero_documento' => $validated['numero_documento'] ?? $cart->numero_documento,
            'complemento_documento' => $validated['complemento_documento'] ?? $cart->complemento_documento,
            'razon_social' => isset($validated['razon_social']) ? Str::upper((string) $validated['razon_social']) : $cart->razon_social,
            'correo_facturacion' => $validated['correo_facturacion'] ?? $cart->correo_facturacion,
            'canal_operativo' => $canalOperativo,
            'contabiliza_en_caja' => $contabilizaEnCaja,
            'es_cuenta_por_cobrar' => $esCuentaPorCobrar,
            'empresa_id' => $validated['empresa_id'] ?? ($cart->empresa_id ?? null),
            'empresa_codigo_cliente' => $validated['empresa_codigo_cliente'] ?? ($cart->empresa_codigo_cliente ?? null),
            'empresa_nombre' => $validated['empresa_nombre'] ?? ($cart->empresa_nombre ?? null),
            'empresa_sigla' => $validated['empresa_sigla'] ?? ($cart->empresa_sigla ?? null),
            'updated_at' => now(),
        ]);
        $cart->qhantuy_payment_method = $resolvedQrPaymentMethod;
        $cart = DB::table('facturacion_carts')->where('id', $cart->id)->first();

        $items = DB::table('facturacion_cart_items')->where('cart_id', $cart->id)->orderBy('id')->get()->map(function ($i) {
            $i->resumen_origen = $this->decode((string) ($i->resumen_origen ?? ''));
            return $i;
        });
        if ($items->isEmpty()) return response()->json(['ok' => false, 'message' => 'El borrador no tiene items para emitir.'], 422);
        $canalEmision = strtolower(trim((string) ($cart->canal_emision ?? 'factura_electronica')));
        if (!in_array($canalEmision, ['factura_electronica', 'qr'], true)) {
            $canalEmision = 'factura_electronica';
        }

        if ($this->isQrOriginCart($cart) && $this->shouldReusePendingQr($cart)) {
            $existingResponse = $this->buildReusableQrResponse($cart);

            if ($existingResponse !== null) {
                return response()->json([
                    'ok' => true,
                    'cart' => $this->cartById((int) $cart->id),
                    'respuesta' => $existingResponse,
                    'status_code' => 200,
                    'reused_active_qr' => true,
                ]);
            }
        }

        $reusePaidQrInvoiceCode = $isPaidQrInvoiceConversion && $effectiveCodigoOrdenMode !== 'new';

        // Si la factura QR previa fue anulada, la reemision debe ir con un nuevo codigo de orden.
        $codigoOrdenIntento = $reusePaidQrInvoiceCode
            ? trim((string) ($cart->codigo_orden ?? ''))
            : (($isPaidQrInvoiceConversion || $effectiveCodigoOrdenMode === 'new')
                ? $this->nextBridgeCodigoOrden($canalEmision)
                : $this->normalizeBridgeCodigoOrden($cart->codigo_orden ?? null, $canalEmision));
        if ($codigoOrdenIntento === '') {
            $codigoOrdenIntento = ($isPaidQrInvoiceConversion || $effectiveCodigoOrdenMode === 'new')
                ? $this->nextBridgeCodigoOrden($canalEmision)
                : $this->normalizeBridgeCodigoOrden($cart->codigo_orden ?? null, $canalEmision);
        }
        if ($canalEmision === 'qr' && trim((string) $cart->codigo_orden) !== '') {
            $previousQrOrder = $this->normalizeBridgeCodigoOrden($cart->codigo_orden, 'qr');
            $previousPayment = DB::table('qhantuy_qr_payments')->where('internal_code', $previousQrOrder)->first();
            if ($previousPayment) {
                $sameCart = !isset($previousPayment->qhantuy_cart_id) || (int) $previousPayment->qhantuy_cart_id === (int) $cart->id;
                $paymentClosed = in_array(strtolower((string) $previousPayment->payment_status), [
                    'cancelled', 'canceled', 'cancelado', 'rejected', 'fallido', 'failed', 'failure', 'expired', 'error',
                ], true);
                // Keep the existing order during reconciliation. A closed attempt gets its own history.
                $codigoOrdenIntento = $sameCart && !$paymentClosed ? $previousQrOrder : $this->nextBridgeCodigoOrden('qr');
            } elseif ($previousQrAttemptClosed && trim((string) ($cart->qr_transaction_id ?? '')) !== '') {
                $codigoOrdenIntento = $this->nextBridgeCodigoOrden('qr');
            }
        }
        Log::info('FacturacionCartIntegrationController emitir: codigo orden resuelto.', [
            'user_id' => $userId,
            'cart_id' => $cart->id ?? null,
            'codigo_orden_mode' => $codigoOrdenMode,
            'effective_codigo_orden_mode' => $effectiveCodigoOrdenMode,
            'reuse_paid_qr_invoice_code' => $reusePaidQrInvoiceCode,
            'codigo_orden_anterior' => $cart->codigo_orden ?? null,
            'codigo_orden_intento' => $codigoOrdenIntento,
        ]);

        // Validate fiscal data before claiming the emission. A local payload
        // error must not leave the cart locked in EMITIENDO when no request
        // has been sent to the fiscal provider.
        $payloadCart = clone $cart;
        $payloadCart->codigo_orden = $codigoOrdenIntento;
        $payloadCart->qhantuy_payment_method = $resolvedQrPaymentMethod;
        if ($canalEmision === 'qr' && $resolvedQrPaymentMethod === 'T2P') {
            // La tarjeta se factura automáticamente, así que el borrador
            // debe ser fiscalmente utilizable antes de iniciar el cobro.
            app(\App\Support\SufeSectorUnoValidator::class)->validateIndividualPayload(
                $this->payloadFromCart($payloadCart, $items),
            );
        }
        $emissionPayload = $canalEmision === 'qr'
            ? $this->qrCheckoutPayloadFromCart($payloadCart, $items)
            : $this->payloadFromCart($payloadCart, $items);

        $claimState = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        $claimed = DB::table('facturacion_carts')
            ->where('id', (int) $cart->id)
            ->whereRaw("upper(coalesce(estado_emision, '')) = ?", [$claimState])
            ->update([
                'estado_emision' => 'EMITIENDO',
                'codigo_orden' => $codigoOrdenIntento,
                'qr_transaction_id' => $preservePaidQrPayment ? ($cart->qr_transaction_id ?? null) : null,
                'codigo_seguimiento' => null,
                'codigo_seguimiento_fiscal' => null,
                'emitido_en' => null,
                'updated_at' => now(),
            ]);
        if ($claimed !== 1) {
            return response()->json([
                'ok' => false,
                'message' => 'Este carrito ya esta siendo emitido. Consulta el estado antes de volver a intentar.',
            ], 409);
        }

        $codigoOrdenAnterior = trim((string) ($cart->codigo_orden ?? ''));
        $cart->codigo_orden = $codigoOrdenIntento;

        $emitStartedAt = microtime(true);
        if ($canalEmision === 'qr') {
            $qrPayload = $emissionPayload;
            Log::debug('FacturacionCart emitir QR payload preparado', [
                'user_id' => $userId,
                'cart_id' => $cart->id ?? null,
                'codigo_orden_intento' => $codigoOrdenIntento,
                'qr_payload_keys' => array_keys($qrPayload),
                'qr_payload' => [
                    'internal_code' => $qrPayload['internal_code'] ?? null,
                    'customer_email' => $qrPayload['customer_email'] ?? null,
                    'callback_url' => $qrPayload['callback_url'] ?? null,
                    'payment_method' => $qrPayload['payment_method'] ?? null,
                    'payment_type' => $qrPayload['payment_type'] ?? null,
                    'image_method' => $qrPayload['image_method'] ?? null,
                    'detail' => $qrPayload['detail'] ?? null,
                    'items_count' => count((array) ($qrPayload['items'] ?? [])),
                    'items_preview' => collect($qrPayload['items'] ?? [])->map(fn ($item) => [
                        'name' => $item['name'] ?? null,
                        'quantity' => $item['quantity'] ?? null,
                        'price' => $item['price'] ?? null,
                    ])->values()->all(),
                ],
            ]);
            $emitReq = Request::create('/api/factura-venta/qr/checkout', 'POST', $qrPayload);
            $emitReq->headers->set('Accept', 'application/json');
            $emitRes = app(QhantuyQrController::class)->checkoutForCart($emitReq, $cart);
        } else {
            $facturaPayload = $emissionPayload;
            Log::debug('FacturacionCart emitir factura payload preparado', [
                'user_id' => $userId,
                'cart_id' => $cart->id ?? null,
                'canal_emision' => $canalEmision,
                'codigo_orden_intento' => $codigoOrdenIntento,
                'factura_payload' => $facturaPayload,
            ]);
            $emitReq = Request::create('/api/factura-venta/emitir', 'POST', $facturaPayload);
            $emitReq->headers->set('Accept', 'application/json');
            $emitReq->attributes->set('claimed_fiscal_cart', (int) $cart->id);
            $emitRes = app(FacturaVentaApiController::class)->emitir($emitReq);
        }
        $body = json_decode($emitRes->getContent(), true);
        if (!is_array($body)) $body = ['ok' => false, 'estado' => 'ERROR', 'mensaje' => 'Respuesta no valida'];
        $emitStatusCode = $emitRes->getStatusCode();
        $emitElapsedMs = (int) round((microtime(true) - $emitStartedAt) * 1000);

        Log::debug('FacturacionCart emitir respuesta recibida', [
            'user_id' => $userId,
            'cart_id' => $cart->id ?? null,
            'canal_emision' => $canalEmision,
            'codigo_orden_intento' => $codigoOrdenIntento,
            'elapsed_ms' => $emitElapsedMs,
            'http_status' => $emitStatusCode,
            'body_keys' => array_keys($body),
            'body_summary' => [
                'ok' => $body['ok'] ?? null,
                'message' => $body['message'] ?? null,
                'estado' => $body['estado'] ?? null,
                'internal_code' => $body['internal_code'] ?? null,
                'transaction_id' => $body['transaction_id'] ?? null,
                'payment_status' => $body['payment_status'] ?? null,
                'has_qr_url' => !empty($body['qr_url']),
                'has_image_data' => !empty($body['image_data']),
            ],
        ]);

        $ok = (bool) ($body['ok'] ?? false);
        $codigoOrdenEmitido = trim((string) ($body['codigoOrden'] ?? ''));
        $codigoSeguimientoEmitido = trim((string) ($body['codigoSeguimiento'] ?? data_get($body, 'sefe.datos.codigoSeguimiento', '')));
        $qrTransactionId = null;
        $qrPaymentState = 'pendiente';
        if ($canalEmision === 'qr') {
            $codigoOrdenEmitido = trim((string) ($body['internal_code'] ?? $codigoOrdenEmitido));
            $qrTransactionId = trim((string) ($body['transaction_id'] ?? ''));
            $codigoSeguimientoEmitido = '';
            $body['estado'] = $this->mapQrPaymentStatusToEmissionState((string) ($body['payment_status'] ?? 'holding'));
            $body['mensaje'] = ($body['code'] ?? null) === 'qr_amount_mismatch'
                ? 'QR_AMOUNT_MISMATCH: '.(string) ($body['message'] ?? 'Diferencia de monto; requiere revisión manual.')
                : (string) ($body['message'] ?? 'QR generado correctamente. Solo se confirmara el pago.');
            $qrPaymentState = $this->mapQrPaymentStatusToPaymentState((string) ($body['payment_status'] ?? 'holding'));
            if (!$ok) {
                $body['estado'] = 'ERROR';
                if (!in_array((string) ($body['code'] ?? ''), ['qr_amount_mismatch', 'qr_checkout_unconfirmed', 'qr_order_conflict', 'qr_checkout_cancelled', 'qr_payment_method_conflict'], true)) {
                    $providerCode = trim((string) ($body['code'] ?? ''));
                    $body['provider_code'] = $providerCode !== '' ? $providerCode : null;
                    $body['code'] = 'qr_checkout_failed';
                    $providerMessage = trim((string) ($body['message'] ?? ''));
                    $body['provider_message'] = $providerMessage !== '' ? $providerMessage : null;
                    $body['mensaje'] = 'No se pudo generar o confirmar el QR en Qhantuy. La misma venta sigue guardada y la caja queda disponible. Reintenta el QR desde esta venta; no crees otra venta.';
                    $body['message'] = $body['mensaje'];
                }
                $qrPaymentState = 'pendiente';
            }
        }
        if ($codigoOrdenEmitido === '') {
            $ventaLocal = DB::table('ventas')
                ->where('origen_venta_id', (string) $cart->id)
                ->where('origen_venta_tipo', 'facturacion_cart_remote')
                ->where('codigoOrden', $codigoOrdenIntento)
                ->orderByDesc('id')
                ->first();

            $codigoOrdenEmitido = trim((string) ($ventaLocal->codigoOrden ?? ''));
            if ($canalEmision !== 'qr' && $codigoSeguimientoEmitido === '') {
                $codigoSeguimientoEmitido = trim((string) ($ventaLocal->codigoSeguimiento ?? ''));
            }
        }
        if ($codigoOrdenEmitido === '') {
            $codigoOrdenEmitido = $codigoOrdenIntento;
        }

        $codigoOrdenEmitido = $isPaidQrInvoiceConversion
            ? trim((string) $codigoOrdenEmitido)
            : $this->normalizeBridgeCodigoOrden($codigoOrdenEmitido, $canalEmision);

        if ($shouldForceNewCodigoOrden && $ok && $canalEmision !== 'qr') {
            $body['qr_reemision'] = [
                'preserved_paid_qr_payment' => true,
                'reemitida_desde_codigo_orden' => $codigoOrdenAnterior !== '' ? $codigoOrdenAnterior : null,
                'reemitida_hacia_codigo_orden' => $codigoOrdenEmitido !== '' ? $codigoOrdenEmitido : null,
                'venta_anulada_id' => $latestLinkedVenta->id ?? null,
                'factura_anulada_numero' => $latestLinkedVenta->numero_factura ?? null,
                'factura_anulada_cuf' => $latestLinkedVenta->cuf ?? null,
                'factura_anulada_estado' => $latestLinkedVentaStatus !== '' ? $latestLinkedVentaStatus : null,
                'reemitida_at' => now()->toIso8601String(),
                'motivo' => 'Pago QR conservado. Factura reemitida con nuevo codigo de orden por anulacion previa.',
            ];
        }

        if (!$ok || $emitStatusCode >= 400) {
            Log::warning('FacturacionCart emitir con respuesta no exitosa', [
                'user_id' => $userId,
                'cart_id' => $cart->id ?? null,
                'http_status' => $emitStatusCode,
                'ok' => $ok,
                'codigo_orden_intento' => $codigoOrdenIntento,
                'codigo_orden_emitido' => $codigoOrdenEmitido,
                'codigo_seguimiento_emitido' => $codigoSeguimientoEmitido,
                'estado_respuesta' => $body['estado'] ?? null,
                'mensaje_respuesta' => $body['mensaje'] ?? ($body['message'] ?? null),
                'body_completo' => $body,
            ]);
        }

        $isFailedPaidQrInvoiceConversion = $preservePaidQrPayment
            && $canalEmision !== 'qr'
            && (!$ok || $emitStatusCode >= 400);

        // QR checkout failures belong to Qhantuy, not fiscal SAFE emission.
        // Keep the cart as a retryable draft; fiscal 5xx responses stay ambiguous.
        $hasAmbiguousEmissionResult = $canalEmision !== 'qr' && !$ok && $emitStatusCode >= 500;
        $resolvedEstadoEmision = $hasAmbiguousEmissionResult
            ? 'EMISION_INCIERTA'
            : (string) ($body['estado'] ?? (
                $ok
                    ? ($canalEmision === 'qr' ? 'NO_APLICA' : 'PENDIENTE')
                    : ($isFailedPaidQrInvoiceConversion ? 'ERROR' : 'RECHAZADA')
            ));
        $shouldKeepPaidQrSaleVisible = $preservePaidQrPayment && $canalEmision !== 'qr';

        $resolvedCartEstado = $ok
            ? ($canalEmision === 'qr'
                ? ($qrPaymentState === 'pagado' ? 'emitido' : 'pendiente_pago')
                : 'emitido')
            : ($shouldKeepPaidQrSaleVisible ? 'emitido' : 'borrador');
        $resolvedEstadoPago = $shouldKeepPaidQrSaleVisible
            ? 'pagado'
            : ($preservePaidQrPayment ? 'pagado' : ($canalEmision === 'qr' ? $qrPaymentState : 'pagado'));
        $resolvedEmitidoEn = $ok
            ? ($canalEmision !== 'qr' || $qrPaymentState === 'pagado' ? now() : null)
            : ($shouldKeepPaidQrSaleVisible ? ($cart->emitido_en ?? now()) : null);
        $resolvedCerradoEn = $ok
            ? ($canalEmision !== 'qr' || $qrPaymentState === 'pagado' ? now() : null)
            : ($shouldKeepPaidQrSaleVisible ? ($cart->cerrado_en ?? now()) : null);

        $saved = DB::table('facturacion_carts')->where('id', $cart->id)
            ->where('codigo_orden', $codigoOrdenIntento)->where('estado_emision', 'EMITIENDO')->update([
            'codigo_orden' => $codigoOrdenEmitido,
            'qr_transaction_id' => $canalEmision === 'qr'
                ? $qrTransactionId
                : ($preservePaidQrPayment ? ($cart->qr_transaction_id ?? null) : null),
            'codigo_seguimiento' => $canalEmision === 'qr' ? null : $codigoSeguimientoEmitido,
            'codigo_seguimiento_fiscal' => $canalEmision === 'qr' ? null : $codigoSeguimientoEmitido,
            'estado_emision' => $resolvedEstadoEmision,
            'mensaje_emision' => (string) ($body['mensaje'] ?? $body['message'] ?? ''),
            'respuesta_emision' => json_encode($body, JSON_UNESCAPED_UNICODE),
            'estado' => $resolvedCartEstado,
            'metodo_pago' => $preservePaidQrPayment ? 'qr' : ($canalEmision === 'qr' ? 'qr' : 'efectivo'),
            'qhantuy_payment_method' => $resolvedQrPaymentMethod,
            'estado_pago' => $resolvedEstadoPago,
            'emitido_en' => $resolvedEmitidoEn,
            'cerrado_en' => $resolvedCerradoEn,
            'updated_at' => now(),
        ]);

        if ($saved !== 1) {
            return $this->recoveredCartResponse((int) $cart->id);
        }

        if ($canalEmision === 'factura_electronica' && $ok && filled($codigoSeguimientoEmitido)
            && app(NotificacioneController::class)->syncStoredNotification($codigoSeguimientoEmitido)) {
            $snapshot = $this->cartById((int) $cart->id);
            $body = $snapshot['respuesta_emision'] ?? $body;
        }

        if ($ok && $resolvedCartEstado === 'emitido') {
            $itemsParaTrazabilidad = $canalEmision === 'qr'
                ? $items->filter(function ($item): bool {
                    $origen = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) ($item->origen_tipo ?? '')) ?? '');

                    return str_contains($origen, 'conceptofacturacion');
                })->values()
                : $items;

            if ($itemsParaTrazabilidad->isNotEmpty()) {
                $ventaId = $this->resolveLinkedVentaIdForCart(
                    (int) $cart->id,
                    $this->normalizeBridgeCodigoOrden($codigoOrdenEmitido, $canalEmision)
                );
                if ($ventaId > 0) {
                    $this->persistTariffTraceabilityForSale((int) $cart->id, $ventaId, $itemsParaTrazabilidad);
                } else {
                    Log::warning('No se pudo asociar la trazabilidad tarifaria a la venta emitida; el resumen permanece en el carrito.', [
                        'cart_id' => (int) $cart->id,
                        'codigo_orden' => $codigoOrdenEmitido,
                    ]);
                }
            }
        }

        $cartSnapshot = DB::table('facturacion_carts')
            ->where('id', $cart->id)
            ->first([
                'id',
                'codigo_orden',
                'qr_transaction_id',
                'estado',
                'estado_pago',
                'estado_emision',
                'codigo_seguimiento',
                'codigo_seguimiento_fiscal',
                'emitido_en',
                'cerrado_en',
                'updated_at',
            ]);

        Log::info('FacturacionCart emitir estado final persistido', [
            'user_id' => $userId,
            'cart_id' => $cart->id ?? null,
            'canal_emision' => $canalEmision,
            'elapsed_ms' => $emitElapsedMs,
            'ok' => $ok,
            'http_status' => $emitStatusCode,
            'codigo_orden_intento' => $codigoOrdenIntento,
            'codigo_orden_emitido' => $codigoOrdenEmitido,
            'qr_transaction_id' => $qrTransactionId,
            'qr_payment_state' => $qrPaymentState,
            'snapshot' => $cartSnapshot,
        ]);

        if ($hasAmbiguousEmissionResult) {
            $this->recoverUncertainFiscalEmission((int) $cart->id);

            return $this->recoveredCartResponse((int) $cart->id);
        }

        return response()->json(['ok' => $ok, 'cart' => $this->cartById((int) $cart->id), 'respuesta' => $body, 'status_code' => $emitStatusCode]);
        } catch (\Throwable $error) {
            $claimedCartId = isset($claimed, $cart->id) && (int) $claimed === 1 ? (int) $cart->id : 0;
            $claimedOrder = trim((string) ($codigoOrdenIntento ?? ''));
            $claimedChannel = strtolower(trim((string) ($canalEmision ?? '')));

            if ($claimedCartId === 0 && $error instanceof \Illuminate\Validation\ValidationException) {
                throw $error;
            }

            if ($claimedCartId > 0 && $claimedOrder !== '') {
                $isFiscalEmission = $claimedChannel !== 'qr';
                $recoveryState = $isFiscalEmission ? 'EMISION_INCIERTA' : 'NO_APLICA';
                $recoveryMessage = $isFiscalEmission
                    ? 'No se pudo confirmar la respuesta de SEFE. SAFE verificará esta misma orden; no se emitirá otra factura automáticamente.'
                    : 'No se pudo confirmar la respuesta del cobro. SAFE conservará esta orden para verificar el pago.';

                try {
                    DB::table('facturacion_carts')->where('id', $claimedCartId)
                        ->where('codigo_orden', $claimedOrder)
                        ->where('estado_emision', 'EMITIENDO')
                        ->update([
                            'estado_emision' => $recoveryState,
                            'mensaje_emision' => $recoveryMessage,
                            'respuesta_emision' => json_encode([
                                'estado' => $recoveryState,
                                'codigoOrden' => $claimedOrder,
                                'error_class' => get_class($error),
                                'mensaje' => $recoveryMessage,
                            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'updated_at' => now(),
                        ]);
                } catch (\Throwable) {
                    // The original failure must not be hidden by diagnostics or logging.
                }

                try {
                    Log::error('FacturacionCart emitir unexpected exception after claim', [
                        'cart_id' => $claimedCartId,
                        'codigo_orden' => $claimedOrder,
                        'canal_emision' => $claimedChannel,
                        'error_class' => get_class($error),
                    ]);
                } catch (\Throwable) {
                    // Preserve the state transition even if the configured log writer is unavailable.
                }

                if ($isFiscalEmission) {
                    try {
                        $this->recoverUncertainFiscalEmission($claimedCartId);
                        return $this->recoveredCartResponse($claimedCartId);
                    } catch (\Throwable) {
                        // Keep EMISION_INCIERTA for the scheduled reconciler; never issue again here.
                    }

                    return response()->json([
                        'ok' => true,
                        'cart' => $this->cartById($claimedCartId),
                        'respuesta' => [
                            'estado' => 'EMISION_INCIERTA',
                            'codigoOrden' => $claimedOrder,
                            'mensaje' => $recoveryMessage,
                        ],
                        'status_code' => 202,
                    ], 202);
                }

                return response()->json([
                    'ok' => false,
                    'cart' => $this->cartById($claimedCartId),
                    'respuesta' => [
                        'estado' => 'NO_APLICA',
                        'codigoOrden' => $claimedOrder,
                        'mensaje' => $recoveryMessage,
                    ],
                    'status_code' => 502,
                ], 502);
            }

            try {
                Log::error('FacturacionCart emitir failed before claim completed', [
                    'cart_id' => isset($cart->id) ? (int) $cart->id : null,
                    'error_class' => get_class($error),
                ]);
            } catch (\Throwable) {
                // Logging is best effort; return a controlled response either way.
            }

            return response()->json([
                'ok' => false,
                'message' => 'No se pudo iniciar la emisión. La venta sigue guardada; consulta su estado antes de reintentar.',
            ], 500);
        } finally {
            optional($lock)->release();
        }
    }

    private function latestLinkedVentaForCart(int $cartId): ?object
    {
        if ($cartId <= 0) {
            return null;
        }

        return DB::table('ventas')
            ->whereRaw('cast(origen_venta_id as varchar) = cast(? as varchar)', [$cartId])
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->orderByDesc('id')
            ->first([
                'id',
                'codigoOrden',
                'estado_sufe',
                'numero_factura',
                'cuf',
                'codigoSeguimiento',
                'created_at',
            ]);
    }

    private function persistTariffTraceabilityForSale(int $cartId, int $ventaId, \Illuminate\Support\Collection $items): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('facturacion_tarifa_trazas')) {
            return;
        }

        foreach ($items as $item) {
            $origenTipo = (string) ($item->origen_tipo ?? '');
            $origenNormalizado = strtolower(preg_replace('/[^a-z0-9]/i', '', $origenTipo) ?? '');
            $esEms = str_contains($origenNormalizado, 'paqueteems');
            $esConceptoManual = str_contains($origenNormalizado, 'conceptofacturacion');
            if (! $esEms && ! $esConceptoManual) {
                continue;
            }

            $resumen = is_array($item->resumen_origen ?? null) ? $item->resumen_origen : [];
            $ahora = now();
            if ($esConceptoManual) {
                if (! Schema::hasColumn('facturacion_tarifa_trazas', 'manual_version_id')) {
                    continue;
                }

                $manualSnapshot = data_get($resumen, 'tarifario_manual_referencia');
                $manualSnapshot = is_array($manualSnapshot) ? $manualSnapshot : null;
                $manualVersionId = (int) data_get($manualSnapshot, 'version_id', 0);
                $manualVersionCode = trim((string) data_get($manualSnapshot, 'version_codigo', ''));
                $traceState = $manualVersionId > 0 && $manualVersionCode !== ''
                    ? 'VERSION_REFERENCIA_MANUAL'
                    : 'LEGACY_SIN_VERSION';

                DB::table('facturacion_tarifa_trazas')->insertOrIgnore([
                    'venta_id' => $ventaId,
                    'cart_id' => $cartId,
                    'cart_item_id' => (int) $item->id,
                    'origen_tipo' => $origenTipo !== '' ? $origenTipo : null,
                    'origen_id' => isset($item->origen_id) ? (int) $item->origen_id : null,
                    'codigo_paquete' => trim((string) ($item->codigo ?? '')) ?: null,
                    'estado_trazabilidad' => $traceState,
                    'tarifario_version_id' => null,
                    'source_tarifario_id' => null,
                    'version_codigo' => null,
                    'version_checksum' => null,
                    'tarifario_snapshot' => null,
                    'manual_version_id' => $manualVersionId > 0 ? $manualVersionId : null,
                    'manual_version_codigo' => $manualVersionCode !== '' ? $manualVersionCode : null,
                    'manual_version_nombre' => trim((string) data_get($manualSnapshot, 'version_nombre', '')) ?: null,
                    'manual_version_snapshot' => $manualSnapshot !== null ? json_encode($manualSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'importe_facturado' => round((float) ($item->total_linea ?? $item->monto_base ?? 0), 2),
                    'moneda' => 'BOB',
                    'capturado_en' => $ahora,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);

                continue;
            }

            $snapshot = data_get($resumen, 'tarifario_snapshot');
            $snapshot = is_array($snapshot) ? $snapshot : null;
            $versionId = (int) (data_get($resumen, 'tarifario_version_id') ?: data_get($snapshot, 'version_id') ?: 0);
            $sourceTarifarioId = (int) (data_get($resumen, 'tarifario_id') ?: data_get($snapshot, 'source_tarifario_id') ?: 0);
            $versionCode = trim((string) data_get($snapshot, 'version_codigo', ''));
            $tipoCorrespondencia = strtoupper(trim((string) data_get($resumen, 'tipo_correspondencia', '')));
            $fueraDeAlcance = str_contains($tipoCorrespondencia, 'OFICIAL') || str_contains($tipoCorrespondencia, 'CERTIFIC');
            $traceState = $fueraDeAlcance
                ? 'NO_APLICA'
                : ($versionId > 0 && $snapshot !== null
                    ? 'VERSIONADA'
                    : ($versionId > 0 ? 'VERSION_SIN_DETALLE' : 'LEGACY_SIN_VERSION'));
            $now = $ahora;

            DB::table('facturacion_tarifa_trazas')->insertOrIgnore([
                array_merge(
                    ['venta_id' => $ventaId, 'cart_item_id' => (int) $item->id],
                    [
                    'cart_id' => $cartId,
                    'origen_tipo' => $origenTipo !== '' ? $origenTipo : null,
                    'origen_id' => isset($item->origen_id) ? (int) $item->origen_id : null,
                    'codigo_paquete' => trim((string) ($item->codigo ?? '')) ?: null,
                    'estado_trazabilidad' => $traceState,
                    'tarifario_version_id' => $versionId > 0 ? $versionId : null,
                    'source_tarifario_id' => $sourceTarifarioId > 0 ? $sourceTarifarioId : null,
                    'version_codigo' => $versionCode !== '' ? $versionCode : null,
                    'version_checksum' => trim((string) data_get($snapshot, 'checksum', '')) ?: null,
                    'tarifario_snapshot' => $snapshot !== null ? json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'importe_facturado' => round((float) ($item->total_linea ?? $item->monto_base ?? 0), 2),
                    'moneda' => 'BOB',
                    'capturado_en' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                    ]
                ),
            ]);
        }
    }

    public function consultar(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'cart_id' => 'nullable|integer|min:1',
            'auto_emit_invoice' => 'nullable|boolean',
            'reintentar_si_no_encontrada' => 'nullable|boolean',
        ]);
        $autoEmitInvoice = array_key_exists('auto_emit_invoice', $v)
            ? filter_var($v['auto_emit_invoice'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false
            : true;
        $retryUncertainFiscalOrder = filter_var($v['reintentar_si_no_encontrada'] ?? false, FILTER_VALIDATE_BOOL);
        $q = DB::table('facturacion_carts')
            ->where('origen_usuario_id', $v['origen_usuario_id'])
            ->where(function ($query) {
                $query->whereNotNull('codigo_seguimiento_fiscal')
                    ->orWhereNotNull('qr_transaction_id')
                    ->orWhereNotNull('codigo_seguimiento')
                    ->orWhere(function ($uncertain) {
                        $uncertain->whereIn('estado_emision', self::LOCKED_EMISSIONS)->whereNotNull('codigo_orden');
                    });
            });
        if (!empty($v['cart_id'])) $q->where('id', (int) $v['cart_id']);
        $cart = $q->orderByDesc('emitido_en')->orderByDesc('id')->first();
        if (!$cart) return response()->json(['ok' => false, 'message' => 'No existe una emision previa para consultar.'], 422);

        $canalEmision = strtolower(trim((string) ($cart->canal_emision ?? 'factura_electronica')));
        $metodoPago = strtolower(trim((string) ($cart->metodo_pago ?? '')));
        $estadoPagoActual = strtolower(trim((string) ($cart->estado_pago ?? 'pendiente')));
        $estadoEmisionActual = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        if ($canalEmision === 'factura_electronica'
            && (in_array($estadoEmisionActual, ['EMISION_INCIERTA', 'EMITIENDO'], true)
                || ($estadoEmisionActual === 'PENDIENTE' && blank($cart->codigo_seguimiento_fiscal)))) {
            if ($retryUncertainFiscalOrder) {
                if (!$autoEmitInvoice || $estadoEmisionActual !== 'EMISION_INCIERTA') {
                    return response()->json([
                        'ok' => false,
                        'message' => 'El reintento solo se permite para una orden en emisión incierta.',
                    ], 409);
                }

                $emitRequest = Request::create('/api/factura-venta/cart/emitir', 'POST', [
                    'origen_usuario_id' => (string) $v['origen_usuario_id'],
                    'cart_id' => (int) $cart->id,
                    'canal_emision' => 'factura_electronica',
                    'codigo_orden_mode' => 'same',
                    'reintentar_si_no_encontrada' => true,
                ]);
                $emitRequest->headers->set('Accept', 'application/json');

                return $this->emitir($emitRequest);
            }

            $this->recoverUncertainFiscalEmission((int) $cart->id);

            return $this->recoveredCartResponse((int) $cart->id);
        }
        $latestLinkedVenta = $this->latestLinkedVentaForCart((int) ($cart->id ?? 0));
        $latestLinkedVentaStatus = strtoupper(trim((string) ($latestLinkedVenta->estado_sufe ?? '')));
        $shouldUseNewCodigoOrden = in_array($latestLinkedVentaStatus, ['ANULADA', 'ANULADO'], true);
        $codigoSeguimientoFiscal = trim((string) ($cart->codigo_seguimiento_fiscal ?? $cart->codigo_seguimiento ?? ''));
        $hasQrTransaction = trim((string) ($cart->qr_transaction_id ?? '')) !== '';
        $isQrOrigin = $this->isQrOriginCart($cart);
        $shouldAutoEmitStoredPaidQr = $autoEmitInvoice
            && $metodoPago === 'qr'
            && $hasQrTransaction
            && $estadoPagoActual === 'pagado'
            && in_array($estadoEmisionActual, ['', 'NO_APLICA', 'RECHAZADA', 'ANULADA'], true);

        if ($shouldAutoEmitStoredPaidQr) {
            $emitRequest = Request::create('/api/factura-venta/cart/emitir', 'POST', [
                'origen_usuario_id' => (string) $v['origen_usuario_id'],
                'cart_id' => (int) $cart->id,
                'canal_emision' => 'factura_electronica',
                'codigo_orden_mode' => $shouldUseNewCodigoOrden ? 'new' : 'same',
            ]);
            $emitRequest->headers->set('Accept', 'application/json');

            return $this->emitir($emitRequest);
        }

        $shouldConsultQr = $canalEmision === 'qr'
            || (
                $metodoPago === 'qr'
                && $hasQrTransaction
                && $codigoSeguimientoFiscal === ''
                && in_array($estadoEmisionActual, ['', 'NO_APLICA'], true)
                && in_array($estadoPagoActual, ['pendiente', 'pagado', 'cancelado'], true)
            );

        if ($shouldConsultQr) {
            $transactionId = (int) trim((string) ($cart->qr_transaction_id ?? $cart->codigo_seguimiento ?? ''));
            if ($transactionId <= 0) {
                return response()->json(['ok' => false, 'message' => 'No existe transaction_id QR para consultar.'], 422);
            }
            $cReq = Request::create('/api/factura-venta/qr/check-payments', 'POST', [
                'payment_ids' => [$transactionId],
                'internal_code' => (string) ($cart->codigo_orden ?? ''),
            ]);
            $cReq->headers->set('Accept', 'application/json');
            $cRes = app(QhantuyQrController::class)->checkPayments($cReq);
        } else {
            $consultaCandidates = [];
            if ($codigoSeguimientoFiscal !== '') {
                $consultaCandidates[] = ['identifier' => $codigoSeguimientoFiscal, 'tipo' => null];
            }
            $codigoOrden = trim((string) ($cart->codigo_orden ?? ''));
            if ($codigoOrden !== '') {
                $consultaCandidates[] = ['identifier' => $codigoOrden, 'tipo' => 'CO'];
            }

            $cartRespuesta = json_decode((string) ($cart->respuesta_emision ?? '{}'), true);
            $cuf = trim((string) (
                $cart->cuf
                ?? data_get($cartRespuesta, 'factura.cuf')
                ?? data_get($cartRespuesta, 'respuesta.factura.cuf')
                ?? data_get($cartRespuesta, 'cuf')
                ?? ''
            ));
            if ($cuf === '') {
                $ventaLink = DB::table('ventas')
                    ->whereRaw("cast(origen_venta_id as varchar) = cast(? as varchar)", [$cart->id])
                    ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                    ->orderByDesc('id')
                    ->first(['cuf']);
                $cuf = trim((string) ($ventaLink->cuf ?? ''));
            }
            if ($cuf !== '') {
                $consultaCandidates[] = ['identifier' => $cuf, 'tipo' => 'CUF'];
            }

            $cRes = null;
            $lastFailedResponse = null;
            foreach (collect($consultaCandidates)->unique(fn ($item) => ($item['tipo'] ?? 'TRACKING') . '|' . ($item['identifier'] ?? '')) as $candidate) {
                $identifier = trim((string) ($candidate['identifier'] ?? ''));
                if ($identifier === '') {
                    continue;
                }
                $query = [];
                if (!empty($candidate['tipo'])) {
                    $query['tipo'] = $candidate['tipo'];
                }
                $cReq = Request::create('/api/factura-venta/consultar/' . urlencode($identifier), 'GET', $query);
                $cReq->headers->set('Accept', 'application/json');
                $attemptResponse = app(FacturaVentaApiController::class)->consultar($cReq, $identifier);
                if ($attemptResponse->getStatusCode() < 400) {
                    $cRes = $attemptResponse;
                    break;
                }
                $lastFailedResponse = $attemptResponse;
            }

            if (!$cRes) {
                if ($lastFailedResponse) {
                    $cRes = $lastFailedResponse;
                } else {
                    return response()->json(['ok' => false, 'message' => 'No existe identificador fiscal valido para consultar.'], 422);
                }
            }
        }
        $body = json_decode($cRes->getContent(), true);
        if (!is_array($body)) $body = ['ok' => false, 'estado' => 'ERROR', 'mensaje' => 'Respuesta no valida'];
        $statusCode = $cRes->getStatusCode();
        if ($shouldConsultQr && ($body['code'] ?? null) === 'qr_amount_mismatch') {
            $body['mensaje'] = 'QR_AMOUNT_MISMATCH: '.(string) ($body['message'] ?? 'Diferencia de monto; requiere revisión manual.');
            DB::table('facturacion_carts')->where('id', (int) $cart->id)->update([
                'mensaje_emision' => $body['mensaje'],
                'respuesta_emision' => json_encode($body, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
            return response()->json([
                'ok' => false,
                'code' => 'qr_amount_mismatch',
                'message' => (string) ($body['message'] ?? 'El QR tiene una diferencia de monto y requiere revisión manual.'),
                'cart' => $this->cartById((int) $cart->id),
                'respuesta' => $body,
                'status_code' => 409,
            ], 409);
        }
        if ($statusCode >= 400 || strtoupper((string) ($body['estado'] ?? '')) === 'ERROR') {
            Log::warning('FacturacionCart consultar con respuesta no exitosa', [
                'user_id' => $v['origen_usuario_id'],
                'cart_id' => $cart->id ?? null,
                'codigo_orden' => $cart->codigo_orden ?? null,
                'http_status' => $statusCode,
                'body_estado' => $body['estado'] ?? null,
                'body_mensaje' => $body['mensaje'] ?? ($body['message'] ?? null),
                'body_payment_status' => $body['payment_status'] ?? null,
                'body_codigo_seguimiento' => $body['codigoSeguimiento'] ?? null,
                'body_numero_factura' => data_get($body, 'factura.nroFactura') ?? data_get($body, 'nroFactura'),
            ]);
        }
        if ($shouldConsultQr && ($statusCode >= 400 || ($body['ok'] ?? null) !== true || empty($body['payment_status']))) {
            return response()->json([
                'ok' => false,
                'code' => $body['code'] ?? 'qr_status_unavailable',
                'message' => $body['message'] ?? 'No se pudo verificar el pago. Se conserva el último estado confirmado.',
                'cart' => $this->cartById((int) $cart->id),
                'status_code' => $statusCode >= 400 ? $statusCode : 502,
            ], $statusCode >= 400 ? $statusCode : 502)->withHeaders(
                $cRes->headers->has('Retry-After') ? ['Retry-After' => $cRes->headers->get('Retry-After')] : []
            );
        }
        if ($shouldConsultQr) {
            $resolvedPaymentStatus = (string) ($body['payment_status'] ?? 'holding');
            $resolvedPaymentState = $this->mapQrPaymentStatusToPaymentState($resolvedPaymentStatus);
            $resolvedQrPaymentMethod = strtoupper(trim((string) (
                $body['payment_method']
                ?? $cart->qhantuy_payment_method
                ?? 'QRSIMPLE'
            )));
            if (!in_array($resolvedQrPaymentMethod, ['QRSIMPLE', 'T2P'], true)) {
                $resolvedQrPaymentMethod = 'QRSIMPLE';
            }
            $body['payment_method'] = $resolvedQrPaymentMethod;
            $paymentLabel = $resolvedQrPaymentMethod === 'T2P' ? 'tarjeta sin contacto' : 'QR';
            $body['estado'] = $this->mapQrPaymentStatusToEmissionState($resolvedPaymentStatus);
            $body['mensaje'] = match ($resolvedPaymentState) {
                'pagado' => $autoEmitInvoice
                    ? 'Pago con ' . $paymentLabel . ' confirmado. Se continuará automáticamente con la factura electrónica.'
                    : 'Pago con ' . $paymentLabel . ' confirmado. La venta quedó registrada como cobro.',
                'cancelado' => 'El cobro con ' . $paymentLabel . ' no se completó o fue cancelado.',
                default => $resolvedQrPaymentMethod === 'T2P'
                    ? 'La solicitud de tarjeta sigue pendiente en QPOS.'
                    : 'El QR sigue pendiente de pago.',
            };
        }

        $existingResponse = json_decode((string) ($cart->respuesta_emision ?? '{}'), true);
        if (!is_array($existingResponse)) {
            $existingResponse = [];
        }
        $consultSucceeded = $statusCode < 400 && strtoupper((string) ($body['estado'] ?? '')) !== 'ERROR';
        $mergedResponse = $consultSucceeded
            ? array_replace_recursive($existingResponse, $body)
            : $existingResponse;
        $mergedResponse = $this->enrichCartResponseWithFiscalBackfill($cart, $mergedResponse);

        $updates = [
            'estado_emision' => $consultSucceeded
                ? (string) ($body['estado'] ?? ($cart->estado_emision ?? 'ERROR'))
                : (string) ($cart->estado_emision ?? 'ERROR'),
            'mensaje_emision' => (string) ($body['mensaje'] ?? ($body['message'] ?? ($cart->mensaje_emision ?? ''))),
            'respuesta_emision' => json_encode($mergedResponse, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ];

        if ($shouldConsultQr) {
            $updates['estado_pago'] = $this->mapQrPaymentStatusToPaymentState((string) ($body['payment_status'] ?? 'holding'));
            $updates['qr_transaction_id'] = trim((string) ($body['transaction_id'] ?? ($cart->qr_transaction_id ?? ''))) ?: null;
            $fiscalSeguimiento = trim((string) ($body['codigoSeguimiento'] ?? data_get($body, 'sefe.datos.codigoSeguimiento', '')));
            if ($fiscalSeguimiento !== '') {
                $updates['codigo_seguimiento'] = $fiscalSeguimiento;
                $updates['codigo_seguimiento_fiscal'] = $fiscalSeguimiento;
            }
            if (strtolower((string) ($updates['estado_pago'] ?? '')) === 'pagado') {
                $updates['estado'] = 'emitido';
                $updates['emitido_en'] = $cart->emitido_en ?? now();
                $updates['cerrado_en'] = $cart->cerrado_en ?? now();
            } elseif (strtolower((string) ($updates['estado_pago'] ?? '')) === 'cancelado') {
                $updates['estado'] = 'pendiente_pago';
                $updates['emitido_en'] = null;
                $updates['cerrado_en'] = null;
            } else {
                $updates['estado'] = 'pendiente_pago';
                $updates['emitido_en'] = null;
                $updates['cerrado_en'] = null;
            }
        }

        $cartUpdate = DB::table('facturacion_carts')->where('id', $cart->id);
        if ($shouldConsultQr) {
            $cartUpdate->where('codigo_orden', $cart->codigo_orden)
                ->where('qr_transaction_id', $cart->qr_transaction_id)
                ->where('canal_emision', $cart->canal_emision)
                ->where(fn ($state) => $state->whereNull('estado_emision')
                    ->orWhereNotIn('estado_emision', ['FACTURADA', 'EMITIENDO', 'EMISION_INCIERTA', 'PENDIENTE']))
                ->when(in_array($updates['estado_pago'], ['pendiente', 'cancelado'], true),
                    fn ($query) => $query->whereRaw("coalesce(estado_pago, '') <> 'pagado'"));
        }
        if ($cartUpdate->update($updates) !== 1 && $shouldConsultQr) {
            return response()->json([
                'ok' => true,
                'cart' => $this->cartById((int) $cart->id),
                'status_code' => 200,
            ]);
        }
        $this->syncLinkedVentaFiscalData($cart, $mergedResponse);

        $shouldAutoEmitInvoice = $shouldConsultQr
            && $autoEmitInvoice
            && $consultSucceeded
            && strtolower((string) ($updates['estado_pago'] ?? '')) === 'pagado'
            && strtoupper((string) ($updates['estado_emision'] ?? '')) !== 'FACTURADA';

        if ($shouldAutoEmitInvoice) {
            $emitRequest = Request::create('/api/factura-venta/cart/emitir', 'POST', [
                'origen_usuario_id' => (string) $v['origen_usuario_id'],
                'cart_id' => (int) $cart->id,
                'canal_emision' => 'factura_electronica',
                'codigo_orden_mode' => $shouldUseNewCodigoOrden ? 'new' : 'same',
            ]);
            $emitRequest->headers->set('Accept', 'application/json');

            return $this->emitir($emitRequest);
        }

        $updatedCart = $this->cartById((int) $cart->id);
        $downloadPdf = $this->buildDownloadPdfPayloadFromCartResponse($updatedCart);

        return response()->json([
            'ok' => true,
            'cart' => $updatedCart,
            'respuesta' => $body,
            'download_pdf' => $downloadPdf,
            'status_code' => $statusCode,
        ]);
    }

    public static function recoverableFiscalCarts()
    {
        return DB::table('facturacion_carts')->where('canal_emision', 'factura_electronica')
            ->whereNotNull('codigo_orden')->where('codigo_orden', '<>', '')
            ->where(function ($states) {
                $states->whereIn('estado_emision', ['EMISION_INCIERTA', 'PENDIENTE'])
                    ->orWhere(fn ($stale) => $stale->where('estado_emision', 'EMITIENDO')
                        ->where('updated_at', '<=', now()->subMinutes(self::STALE_EMISSION_MINUTES)));
            });
    }

    public static function unsettledCardCarts()
    {
        return DB::table('facturacion_carts')->where('canal_emision', 'qr')
            ->where('qhantuy_payment_method', 'T2P')->whereNotNull('codigo_orden')
            ->where(function ($states) {
                $states->whereNull('estado_emision')->orWhereIn('estado_emision', ['', 'NO_APLICA', 'ERROR'])
                    ->orWhere(fn ($stale) => $stale->where('estado_emision', 'EMITIENDO')
                        ->where('updated_at', '<=', now()->subMinutes(self::STALE_EMISSION_MINUTES)));
            })
            ->whereExists(function ($payment) {
                $payment->selectRaw('1')->from('qhantuy_qr_payments')
                    ->whereColumn('qhantuy_cart_id', 'facturacion_carts.id')
                    ->whereColumn('internal_code', 'facturacion_carts.codigo_orden')
                    ->where('payment_method', 'T2P')
                    ->whereIn('payment_status', [QhantuyQrController::CHECKOUT_REQUESTED, 'holding', 'success']);
            });
    }

    public function settleCardCart(int $cartId): bool
    {
        $lock = Cache::lock('cerrar-cobro-tarjeta:'.$cartId, 120);
        if (!$lock->get()) {
            return false;
        }

        try {
            $cart = self::unsettledCardCarts()->where('id', $cartId)->first();
            if (!$cart || !app(QhantuyQrController::class)->verifyCardPaymentForCart($cart)) {
                return false;
            }

            $request = Request::create('/', 'POST', [
                'origen_usuario_id' => $cart->origen_usuario_id,
                'cart_id' => $cartId,
                'canal_emision' => 'factura_electronica',
                'codigo_orden_mode' => 'same',
            ]);
            $request->headers->set('Accept', 'application/json');
            $request->attributes->set('settle_confirmed_card', true);
            $response = $this->emitir($request);
            $state = $response->getData(true)['cart']['estado_emision'] ?? '';

            return in_array($state, ['FACTURADA', 'PENDIENTE', 'EMISION_INCIERTA'], true);
        } catch (\Throwable $error) {
            try {
                Log::warning('factura.tarjeta.consolidacion_fallo', ['cart_id' => $cartId, 'error_class' => get_class($error)]);
            } catch (\Throwable) {
                // A failed logger must not break the Qhantuy callback response.
            }

            return false;
        } finally {
            $lock->release();
        }
    }

    public function recoverUncertainFiscalEmission(int $cartId, ?array $invoice = null): bool
    {
        $order = self::recoverableFiscalCarts()->where('id', $cartId)->value('codigo_orden');
        if (!$order) {
            return false;
        }

        $lock = Cache::lock('factura-recuperacion:'.sha1($order), 30);
        if (!$lock->get()) {
            return false;
        }

        try {
            self::recoverableFiscalCarts()->where('id', $cartId)->where('codigo_orden', $order)
                ->where('estado_emision', 'EMITIENDO')->update([
                    'estado_emision' => 'EMISION_INCIERTA',
                    'mensaje_emision' => 'La orden sigue en verificación con SEFE.',
                    'updated_at' => now(),
                ]);
            $fiscal = app(FacturaVentaApiController::class);
            if ($invoice === null) {
                if (!Cache::add('factura-recuperacion-consulta:'.$cartId, true, 20)) {
                    return false;
                }
                $invoice = $fiscal->fetchProcessedInvoice($order);
            }

            if ($invoice === null) {
                return false;
            }
            if (in_array($invoice['estado'] ?? '', ['OBSERVADO', 'RECHAZADO'], true)) {
                return $fiscal->linkRejectedCartOrder($cartId, $order, $invoice);
            }

            $items = collect();
            return $fiscal->linkRecoveredCartInvoice(
                $cartId,
                $order,
                $invoice,
                function ($cart) use (&$items) {
                    $items = DB::table('facturacion_cart_items')->where('cart_id', $cart->id)->orderBy('id')->get()
                        ->map(function ($item) {
                            $item->resumen_origen = $this->decode((string) ($item->resumen_origen ?? ''));
                            return $item;
                        });

                    return $this->payloadFromCart($cart, $items);
                },
                function (int $saleId) use ($cartId, &$items) {
                    $this->persistTariffTraceabilityForSale($cartId, $saleId, $items);
                },
            );
        } catch (\Throwable $error) {
            try {
                Log::warning('factura.recuperacion.fallo', ['cart_id' => $cartId, 'orden' => $order, 'error_class' => get_class($error)]);
            } catch (\Throwable) {
                // Preserve the uncertain state even if the log writer is unavailable.
            }

            return false;
        } finally {
            $lock->release();
        }
    }

    public function recoverFiscalNotification(string $tracking): void
    {
        try {
            $invoice = app(FacturaVentaApiController::class)->fetchProcessedInvoice($tracking, false);
            if ((string) ($invoice['codFactura'] ?? '') !== $tracking || empty($invoice['codigoOrden'])) {
                return;
            }

            $cartId = self::recoverableFiscalCarts()->where('codigo_orden', $invoice['codigoOrden'])->value('id');
            if ($cartId) {
                $this->recoverUncertainFiscalEmission((int) $cartId, $invoice);
            }
        } catch (\Throwable $error) {
            Log::warning('factura.recuperacion.notificacion_fallo', ['seguimiento' => $tracking, 'error_class' => get_class($error)]);
        }
    }

    private function recoveredCartResponse(int $cartId): JsonResponse
    {
        $cart = $this->cartById($cartId);
        $state = $cart['estado_emision'] ?? 'EMISION_INCIERTA';
        if ($state === 'FACTURADA') {
            return response()->json([
                'ok' => true,
                'cart' => $cart,
                'respuesta' => $cart['respuesta_emision'] ?? [],
                'download_pdf' => $this->buildDownloadPdfPayloadFromCartResponse($cart),
                'status_code' => 200,
            ]);
        }
        if ($state === 'RECHAZADA') {
            return response()->json([
                'ok' => false,
                'cart' => $cart,
                'respuesta' => ['estado' => $state, 'mensaje' => $cart['mensaje_emision']],
                'status_code' => 422,
            ]);
        }

        return response()->json([
            'ok' => true,
            'cart' => $cart,
            'respuesta' => [
                'estado' => $state,
                'codigoOrden' => $cart['codigo_orden'] ?? null,
                'mensaje' => 'La orden sigue en verificación con SEFE.',
            ],
            'status_code' => 202,
        ]);
    }

    public function verQr(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'cart_id' => 'required|integer|min:1',
        ]);

        $cart = DB::table('facturacion_carts')
            ->where('id', (int) $v['cart_id'])
            ->where('origen_usuario_id', (string) $v['origen_usuario_id'])
            ->first();

        if (!$cart) {
            return response()->json([
                'ok' => false,
                'message' => 'No se encontro la venta QR solicitada.',
            ], 404);
        }

        $consultRequest = Request::create('/api/factura-venta/cart/consultar', 'POST', [
            'origen_usuario_id' => (string) $v['origen_usuario_id'],
            'cart_id' => (int) $v['cart_id'],
            'auto_emit_invoice' => 0,
        ]);
        $consultRequest->headers->set('Accept', 'application/json');

        $consultResponse = $this->consultar($consultRequest);
        $payload = json_decode($consultResponse->getContent(), true);
        if (!is_array($payload)) {
            $payload = ['ok' => false, 'message' => 'Respuesta no valida al consultar QR.'];
        }

        if (($consultResponse->getStatusCode() >= 400) || empty($payload['ok'])) {
            if ($this->isQrOriginCart($cart) && $this->shouldReusePendingQr($cart)) {
                $existingResponse = $this->buildReusableQrResponse($cart);
                $qrData = is_array($existingResponse)
                    ? $this->extractQrSessionData(
                        $existingResponse,
                        (string) ($cart->codigo_orden ?? ''),
                        true
                    )
                    : null;

                if (is_array($qrData) && $qrData !== []) {
                    return response()->json([
                        'ok' => true,
                        'feedback' => [
                            'type' => 'info',
                            'title' => strtoupper((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE')) === 'T2P' ? 'Cobro NFC vigente' : 'QR vigente',
                            'message' => strtoupper((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE')) === 'T2P'
                                ? 'La consulta no respondió, pero la solicitud de tarjeta sigue registrada.'
                                : 'La consulta del QR no respondió, pero el último QR pendiente sigue disponible.',
                            'detail' => strtoupper((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE')) === 'T2P'
                                ? 'Revisa QPOS y consulta nuevamente antes de volver a cobrar.'
                                : 'Se muestra el respaldo local para continuar con el cobro.',
                            'action' => 'ver_qr',
                        ],
                        'qr_data' => $qrData,
                        'force_open_qr' => true,
                        'cart' => $this->cartById((int) $cart->id),
                        'status_code' => 200,
                        'reused_active_qr' => true,
                    ]);
                }
            }

            return response()->json($payload, $consultResponse->getStatusCode());
        }

        $cart = (array) ($payload['cart'] ?? []);
        $respuesta = (array) ($payload['respuesta'] ?? []);
        $qrData = $this->extractQrSessionData(
            $respuesta,
            (string) ($cart['codigo_orden'] ?? ''),
            strtolower(trim((string) ($cart['canal_emision'] ?? ''))) === 'qr'
        );
        $shouldOpenQrViewer = $this->shouldShowQrSessionData($qrData);
        if (!$shouldOpenQrViewer && strtolower(trim((string) ($cart['estado_pago'] ?? 'pendiente'))) === 'pendiente') {
            $existingResponse = $this->buildReusableQrResponse((object) $cart);
            $fallbackQrData = is_array($existingResponse)
                ? $this->extractQrSessionData(
                    $existingResponse,
                    (string) ($cart['codigo_orden'] ?? ''),
                    true
                )
                : null;

            if (is_array($fallbackQrData) && $fallbackQrData !== []) {
                $qrData = $fallbackQrData;
                $shouldOpenQrViewer = true;
            }
        }
        if ($shouldOpenQrViewer && !is_array($qrData)) {
            $qrData = [
                'image_data' => '',
                'payment_status' => (string) ($cart['estado_pago'] ?? 'pendiente'),
                'transaction_id' => (string) ($cart['qr_transaction_id'] ?? ''),
                'internal_code' => (string) ($cart['codigo_orden'] ?? ''),
                'message' => (string) ($respuesta['mensaje'] ?? $respuesta['message'] ?? 'QR vigente.'),
            ];
        }
        $feedback = $this->buildQrViewerFeedback($respuesta, $shouldOpenQrViewer);

        return response()->json([
            'ok' => true,
            'feedback' => $feedback,
            'qr_data' => $qrData,
            'force_open_qr' => $shouldOpenQrViewer,
            'cart' => $cart,
            'status_code' => (int) ($payload['status_code'] ?? $consultResponse->getStatusCode()),
        ]);
    }

    public function ventas(Request $request): JsonResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'estado' => 'nullable|in:all,borrador,pendiente_pago,emitido',
            'estado_emision' => 'nullable|in:all,FACTURADA,PENDIENTE,RECHAZADA,ERROR,NO_APLICA,EMITIENDO,EMISION_INCIERTA',
            'from' => 'nullable|date', 'to' => 'nullable|date', 'q' => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:10|max:100', 'page' => 'nullable|integer|min:1',
        ]);

        $f = ['estado' => (string) ($v['estado'] ?? 'all'), 'estado_emision' => (string) ($v['estado_emision'] ?? 'all'), 'from' => $v['from'] ?? null, 'to' => $v['to'] ?? null, 'q' => trim((string) ($v['q'] ?? '')), 'per_page' => (int) ($v['per_page'] ?? 20), 'page' => (int) ($v['page'] ?? 1)];
        $base = DB::table('facturacion_carts')->where('origen_usuario_id', $v['origen_usuario_id']);
        $this->applyFilters($base, $f);
        $total = (clone $base)->count();
        $rows = $base->orderByDesc('emitido_en')->orderByDesc('id')->forPage($f['page'], $f['per_page'])->get();

        $sum = DB::table('facturacion_carts')->where('origen_usuario_id', $v['origen_usuario_id']);
        $this->applyFilters($sum, $f);
        $summary = [
            'totalVentas' => (clone $sum)->where('estado', 'emitido')->count(),
            'totalBorradores' => (clone $sum)->where('estado', 'borrador')->count(),
            'facturadas' => (clone $sum)->whereRaw("upper(coalesce(estado_emision, '')) = 'FACTURADA'")->count(),
            'pendientes' => (clone $sum)->whereRaw("upper(coalesce(estado_emision, '')) = 'PENDIENTE'")->count(),
            'inciertas' => (clone $sum)->whereRaw("upper(coalesce(estado_emision, '')) = 'EMISION_INCIERTA'")->count(),
            'rechazadas' => (clone $sum)->where(function ($query) {
                $query->whereRaw("upper(coalesce(estado_emision, '')) = 'RECHAZADA'")
                    ->orWhere(function ($qr) {
                        $qr->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                            ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'cancelado'");
                    });
            })->count(),
            'qrPagados' => (clone $sum)->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                ->where('estado', 'emitido')
                ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pagado'")
                ->count(),
            'qrPendientes' => (clone $sum)->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                ->where('estado', 'pendiente_pago')
                ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pendiente'")
                ->count(),
            'montoQr' => (float) ((clone $sum)
                ->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                ->where('estado', 'emitido')
                ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pagado'")
                ->whereRaw("upper(coalesce(estado_emision, 'NO_APLICA')) <> 'ANULADA'")
                ->sum('total')),
            'montoTotal' => (float) ((clone $sum)
                ->where('estado', 'emitido')
                ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pagado'")
                ->whereRaw("upper(coalesce(estado_emision, 'NO_APLICA')) <> 'ANULADA'")
                ->whereRaw("coalesce(contabiliza_en_caja, true) = true")
                ->sum('total')),
        ];

        return response()->json(['ok' => true, 'data' => [
            'carts' => $rows->map(fn ($r) => $this->cartById((int) $r->id))->values()->all(),
            'pagination' => ['total' => $total, 'per_page' => $f['per_page'], 'current_page' => $f['page'], 'last_page' => (int) ceil(max($total, 1) / $f['per_page'])],
            'summary' => $summary, 'filters' => $f,
        ]]);
    }

    public function ventasPdf(Request $request): HttpResponse
    {
        $v = $request->validate([
            'origen_usuario_id' => 'required|string|max:60',
            'estado' => 'nullable|in:all,borrador,pendiente_pago,emitido',
            'estado_emision' => 'nullable|in:all,FACTURADA,PENDIENTE,RECHAZADA,ERROR,NO_APLICA,EMITIENDO,EMISION_INCIERTA',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'q' => 'nullable|string|max:120',
            'responsable_nombre' => 'nullable|string|max:255',
            'oficina_postal' => 'nullable|string|max:255',
            'ventanilla' => 'nullable|string|max:255',
        ]);

        $filters = [
            'estado' => (string) ($v['estado'] ?? 'all'),
            'estado_emision' => (string) ($v['estado_emision'] ?? 'all'),
            'from' => $v['from'] ?? null,
            'to' => $v['to'] ?? null,
            'q' => trim((string) ($v['q'] ?? '')),
        ];

        $base = DB::table('facturacion_carts')->where('origen_usuario_id', $v['origen_usuario_id']);
        $this->applyFilters($base, $filters);
        $carts = $base
            ->orderByDesc('emitido_en')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($r) => $this->cartById((int) $r->id))
            ->filter()
            ->values();

        $rows = $this->buildPdfRows($carts);
        $totals = [
            'parcial' => round((float) $rows
                ->filter(fn ($row) => (bool) data_get($row, 'contabiliza_en_caja', true))
                ->sum('importe_parcial'), 2),
            'general' => round((float) $rows
                ->filter(fn ($row) => (bool) data_get($row, 'contabiliza_en_caja', true))
                ->sum('importe_general'), 2),
            'qr' => round((float) $rows
                ->filter(fn ($row) => strtolower((string) data_get($row, 'metodo_pago', '')) === 'qr')
                ->sum('importe_general'), 2),
        ];

        $firstCart = (array) ($carts->first() ?? []);
        $user = (object) [
            'name' => trim((string) ($v['responsable_nombre'] ?? ($firstCart['origen_usuario_nombre'] ?? $v['origen_usuario_id']))),
            'sucursal' => (object) [
                'nombre' => trim((string) ($v['oficina_postal'] ?? ($firstCart['origen_sucursal_nombre'] ?? ''))),
                'descripcion' => trim((string) ($v['oficina_postal'] ?? ($firstCart['origen_sucursal_nombre'] ?? ''))),
                'municipio' => '',
                'puntoVenta' => (string) ($firstCart['origen_sucursal_id'] ?? ''),
            ],
        ];

        $html = view('facturacion.mis-ventas-kardex-pdf', [
            'user' => $user,
            'filters' => $filters,
            'carts' => $this->normalizeCarts($carts),
            'rows' => $rows,
            'totals' => $totals,
            'generatedAt' => now(),
            'forceVentanilla' => trim((string) ($v['ventanilla'] ?? '')),
        ])->render();

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Serif');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'kardex-facturacion-' . now()->format('Ymd-His') . '.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function show(Request $request, int $cartId): JsonResponse
    {
        $userId = (string) $request->validate(['origen_usuario_id' => 'required|string|max:60'])['origen_usuario_id'];
        $cart = DB::table('facturacion_carts')->where('id', $cartId)->where('origen_usuario_id', $userId)->first();
        if (!$cart) return response()->json(['ok' => false, 'message' => 'No se encontro la venta solicitada.'], 404);
        return response()->json(['ok' => true, 'cart' => $this->cartById((int) $cart->id)]);
    }

    private function resolveCartSucursalContext(object $cart, int $codigoSucursal, int $puntoVenta): array
    {
        $nombre = trim((string) ($cart->origen_sucursal_nombre ?? ''));
        $municipio = '';
        $departamento = '';
        $telefono = '';

        $sucursal = null;
        if (Schema::hasTable('sucursales')) {
            $sucursal = DB::table('sucursales')
                ->select('nombre', 'municipio', 'departamento', 'telefono', 'codigosucursal')
                ->where('codigosucursal', $codigoSucursal)
                ->first();
        }

        if ($nombre === '') {
            $nombre = trim((string) ($sucursal->nombre ?? ''));
        }

        if ($nombre === '') {
            $nombre = 'Sucursal ' . $codigoSucursal . ' / PV ' . $puntoVenta;
        }

        $municipio = trim((string) ($sucursal->municipio ?? ''));
        $departamento = trim((string) ($sucursal->departamento ?? ''));
        $telefono = $this->normalizeFacturaTelefono($sucursal->telefono ?? null);

        if ($municipio === '') {
            $municipio = 'LA PAZ';
        }

        [$municipio, $departamento] = $this->normalizeFiscalLocation($municipio, $departamento);

        return [
            'nombre' => $nombre,
            'municipio' => $municipio,
            'departamento' => $departamento,
            'telefono' => $telefono,
        ];
    }

    private function normalizeFacturaTelefono(mixed $raw): string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return '2222222';
        }

        $primary = trim((string) preg_split('/[-\/]/', $value)[0]);
        $digits = preg_replace('/\D+/', '', $primary) ?? '';
        if ($digits === '') {
            $digits = preg_replace('/\D+/', '', $value) ?? '';
        }

        if (strlen($digits) > 8) {
            $digits = substr($digits, 0, 8);
        }

        if (strlen($digits) < 7) {
            return '2222222';
        }

        return $digits;
    }

    private function normalizeFiscalLocation(string $municipio, string $departamento): array
    {
        $municipio = mb_strtoupper(trim($municipio));
        $departamento = mb_strtoupper(trim($departamento));

        $aliases = [
            'SANTA CRUZ DE LA SIERRA' => 'SANTA CRUZ',
            'NUESTRA SENORA DE LA PAZ' => 'LA PAZ',
            'LA SANTISIMA TRINIDAD' => 'TRINIDAD',
        ];

        $municipio = $aliases[$municipio] ?? $municipio;
        $departamento = $aliases[$departamento] ?? $departamento;

        if ($departamento !== '' && strcasecmp($municipio, $departamento) !== 0) {
            $combinedLength = mb_strlen($municipio . '-' . $departamento);
            if ($combinedLength > 25) {
                $municipio = $this->shrinkLocationLabel($municipio, 25 - mb_strlen($departamento) - 1);
            }
        }

        return [$municipio, $departamento];
    }

    private function shrinkLocationLabel(string $value, int $limit): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
        if ($limit <= 0 || mb_strlen($value) <= $limit) {
            return $value;
        }

        $replacements = [
            ' DE LA SIERRA' => '',
            ' DE LA' => '',
            ' DEL' => '',
            ' DE' => '',
        ];

        $reduced = $value;
        foreach ($replacements as $search => $replace) {
            $candidate = str_replace($search, $replace, $reduced);
            if (mb_strlen($candidate) <= $limit) {
                return trim(preg_replace('/\s+/', ' ', $candidate) ?? $candidate);
            }
            $reduced = $candidate;
        }

        return trim(mb_substr($reduced, 0, $limit));
    }

    private function payloadFromCart(object $cart, $items): array
    {
        $linkedVenta = $this->resolveLinkedVentaForCartPayload($cart);
        $resolvedTipoDocumento = $cart->tipo_documento ?? ($linkedVenta->tipoDocumentoIdentidad ?? null);
        $resolvedNumeroDocumento = $cart->numero_documento ?? ($linkedVenta->documentoIdentidad ?? null);
        $resolvedRazonSocial = $cart->razon_social ?? ($linkedVenta->razonSocial ?? null);
        $sinCliente = (string) ($cart->modalidad_facturacion ?? 'con_datos') === 'sin_cliente';
        $tipo = $sinCliente ? 5 : (int) ($resolvedTipoDocumento ?: 1);
        $doc = $sinCliente ? '99003' : Str::upper(trim((string) ($resolvedNumeroDocumento ?: '')));
        $razon = $sinCliente ? 'SIN NOMBRE' : (string) ($resolvedRazonSocial ?: '');
        if (!$sinCliente && ($doc === '' || $razon === '' || blank($resolvedTipoDocumento))) abort(422, 'Completa tipo de documento, numero de documento y razon social antes de emitir.');

        $rawCodigoSucursal = $cart->origen_sucursal_codigo;
        $rawPuntoVenta = $cart->origen_sucursal_id;
        if (!is_numeric($rawCodigoSucursal) || !is_numeric($rawPuntoVenta)) {
            abort(422, 'La sucursal de origen no tiene codigoSucursal/puntoVenta validos para emitir.');
        }

        $codigoSucursal = (int) $rawCodigoSucursal;
        $puntoVenta = (int) $rawPuntoVenta;
        if ($codigoSucursal < 0 || $puntoVenta < 0) {
            abort(422, 'La sucursal de origen no tiene codigoSucursal/puntoVenta validos para emitir.');
        }
        $sucursalContext = $this->resolveCartSucursalContext($cart, $codigoSucursal, $puntoVenta);

        $origenUsuarioEmail = trim((string) ($cart->origen_usuario_email ?? ''));
        if ($origenUsuarioEmail !== '' && !filter_var($origenUsuarioEmail, FILTER_VALIDATE_EMAIL)) {
            $origenUsuarioEmail = '';
        }
        $correo = trim((string) ($cart->correo_facturacion ?? ''));
        if (
            $correo === ''
            || !filter_var($correo, FILTER_VALIDATE_EMAIL)
            || ($origenUsuarioEmail !== '' && strtolower($correo) === strtolower($origenUsuarioEmail))
        ) {
            $correo = self::DEFAULT_BILLING_EMAIL;
        }

        $detalle = collect($items)->map(function ($i) {
            $r = (array) ($i->resumen_origen ?? []);
            $ae = trim((string) ($r['actividad_economica'] ?? ''));
            $cs = trim((string) ($r['codigo_sin'] ?? ''));
            $cp = trim((string) ($r['codigo_producto'] ?? ''));
            $codigoPaquete = trim((string) (
                $r['codigo_detalle_enviado']
                ?? $i->codigo
                ?? $r['codigo_producto_fiscal']
                ?? $r['codigo_producto']
                ?? $r['codigo']
                ?? ''
            ));
            $de = trim((string) ($r['descripcion_servicio'] ?? ''));
            $um = is_numeric($r['unidad_medida'] ?? null) ? (int) $r['unidad_medida'] : 0;
            if ($ae === '' || $cs === '' || $cp === '' || $de === '' || $um <= 0 || mb_strlen($cp) < 3) abort(422, 'El borrador tiene items sin datos SIN completos.');
            $codigoDetalle = $this->buildDetalleCodigo($codigoPaquete, $cp);
            $cantidad = max(1, (int) ($i->cantidad ?? 1));
            $totalLinea = round((float) ($i->total_linea ?? 0), 2);
            $montoBase = round((float) ($i->monto_base ?? 0), 2);
            $montoExtras = round((float) ($i->monto_extras ?? 0), 2);
            $montoUnitario = $totalLinea > 0
                ? round($totalLinea / $cantidad, 2)
                : round(($montoBase + $montoExtras) / $cantidad, 2);

            if ($montoUnitario <= 0) {
                $montoUnitario = $montoBase > 0 ? $montoBase : round($montoExtras, 2);
            }

            return [
                'actividadEconomica' => $ae,
                'codigoSin' => $cs,
                'codigo' => $codigoDetalle,
                'descripcion' => Str::limit(Str::upper($de), 250, ''),
                'unidadMedida' => $um,
                'precioUnitario' => round($montoUnitario, 2),
                'cantidad' => $cantidad,
            ];
        })->values()->all();

        $isPaidQrInvoiceConversion = strtolower((string) ($cart->metodo_pago ?? 'efectivo')) === 'qr'
            && strtolower((string) ($cart->estado_pago ?? 'pendiente')) === 'pagado'
            && trim((string) ($cart->qr_transaction_id ?? '')) !== '';
        $codigoOrden = $isPaidQrInvoiceConversion
            ? trim((string) ($cart->codigo_orden ?? ''))
            : $this->normalizeBridgeCodigoOrden($cart->codigo_orden ?? null, 'factura_electronica');
        if ($codigoOrden === '') {
            $codigoOrden = $this->normalizeBridgeCodigoOrden($cart->codigo_orden ?? null, 'factura_electronica');
        }

        $canalEmision = 'factura_electronica';
        $motivo = 'factura electronica';

        return [
            'codigoOrden' => $codigoOrden,
            'origenVenta' => ['id' => (string) $cart->id, 'tipo' => 'facturacion_cart_remote'],
            'origenUsuario' => [
                'id' => (string) $cart->origen_usuario_id,
                'nombre' => (string) ($cart->origen_usuario_nombre ?? ''),
                'email' => $origenUsuarioEmail,
                'alias' => (string) ($cart->origen_usuario_alias ?? ''),
                'carnet' => (string) ($cart->origen_usuario_carnet ?? ''),
            ],
            'origenSucursal' => ['id' => (string) $cart->origen_sucursal_id, 'codigo' => (string) $cart->origen_sucursal_codigo, 'nombre' => $sucursalContext['nombre']],
            'codigoSucursal' => $codigoSucursal, 'puntoVenta' => $puntoVenta, 'documentoSector' => 1,
            'canalEmision' => $canalEmision,
            'canalOperativo' => (string) ($cart->canal_operativo ?? 'normal'),
            'contabilizaEnCaja' => isset($cart->contabiliza_en_caja) ? (bool) $cart->contabiliza_en_caja : true,
            'esCuentaPorCobrar' => isset($cart->es_cuenta_por_cobrar) ? (bool) $cart->es_cuenta_por_cobrar : false,
            'empresaContrato' => [
                'id' => $cart->empresa_id ?? null,
                'codigoCliente' => $cart->empresa_codigo_cliente ?? null,
                'nombre' => $cart->empresa_nombre ?? null,
                'sigla' => $cart->empresa_sigla ?? null,
            ],
            'municipio' => $sucursalContext['municipio'], 'departamento' => $sucursalContext['departamento'], 'telefono' => $sucursalContext['telefono'],
            'codigoCliente' => $sinCliente ? 'SN-' . str_pad((string) $cart->id, 8, '0', STR_PAD_LEFT) : Str::limit($this->sanitizeCodigoClienteFromDocument($doc), 35, ''),
            'razonSocial' => Str::upper($razon), 'documentoIdentidad' => $doc, 'tipoDocumentoIdentidad' => $tipo, 'correo' => $correo,
            'metodoPago' => strtolower((string) ($cart->metodo_pago ?? 'efectivo')) === 'qr' ? 5 : 1, 'formatoFactura' => 'rollo', 'montoTotal' => round((float) $cart->total, 2), 'detalle' => $detalle,
            'motivo' => $motivo,
        ];
    }

    private function qrCheckoutPayloadFromCart(object $cart, $items): array
    {
        $codigoOrden = $this->normalizeBridgeCodigoOrden($cart->codigo_orden ?? null, 'qr');

        $correo = trim((string) ($cart->correo_facturacion ?? ''));
        if ($correo === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            $correo = self::DEFAULT_BILLING_EMAIL;
        }

        $fullName = trim((string) ($cart->razon_social ?? ''));
        if ($fullName === '') {
            $fullName = 'SIN CLIENTE';
        }
        $parts = preg_split('/\s+/', $fullName) ?: [];
        $firstName = trim((string) ($parts[0] ?? 'SIN'));
        $lastName = trim((string) (count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'CLIENTE'));

        $itemsPayload = collect($items)->map(function ($i) {
            $nombre = trim((string) ($i->titulo ?? $i->nombre_servicio ?? 'Servicio postal'));
            $cantidad = max(1, (int) ($i->cantidad ?? 1));
            $totalLinea = round((float) ($i->total_linea ?? 0), 2);
            $montoBase = round((float) ($i->monto_base ?? 0), 2);
            $montoExtras = round((float) ($i->monto_extras ?? 0), 2);
            $precio = round($totalLinea / max(1, $cantidad), 2);
            if ($precio <= 0) {
                $precio = round(($montoBase + $montoExtras) / max(1, $cantidad), 2);
            }
            if ($precio <= 0) {
                $precio = $montoBase;
            }
            if ($precio <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'cart_id' => 'No se puede generar un QR porque uno de los artículos tiene un importe inválido.',
                ]);
            }

            return [
                'name' => Str::limit($nombre, 120, ''),
                'quantity' => $cantidad,
                'price' => $precio,
            ];
        })->values()->all();

        $expectedAmount = round((float) ($cart->total ?? 0), 2);
        $payloadAmount = round((float) collect($itemsPayload)->sum(
            fn (array $item): float => (float) $item['quantity'] * (float) $item['price']
        ), 2);
        if ($expectedAmount <= 0 || abs($payloadAmount - $expectedAmount) >= 0.01) {
            Log::warning('Se bloqueó la generación de QR por diferencia entre carrito y artículos.', [
                'cart_id' => (int) ($cart->id ?? 0),
                'cart_total' => $expectedAmount,
                'payload_total' => $payloadAmount,
            ]);

            throw \Illuminate\Validation\ValidationException::withMessages([
                'cart_id' => 'No se puede generar el QR: el total del carrito no coincide con sus artículos. Actualiza el carrito y vuelve a intentar.',
            ]);
        }

        $conceptCode = trim((string) data_get(collect($items)->first(), 'codigo', ''));
        if ($conceptCode === '') {
            $conceptCode = trim((string) $codigoOrden);
        }

        return [
            'customer_email' => $correo,
            'customer_first_name' => Str::limit($firstName, 120, ''),
            'customer_last_name' => Str::limit($lastName, 120, ''),
            'currency_code' => (string) config('services.qhantuy_checkout.currency_code', 'BOB'),
            'internal_code' => $codigoOrden,
            'callback_url' => (string) config('services.qhantuy_checkout.callback_url', url('/api/qhantuy/callback')),
            'payment_method' => strtoupper(trim((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE'))),
            'detail' => 'Pago venta qr - ' . Str::limit($conceptCode, 80, ''),
            'items' => $itemsPayload,
        ] + (strtoupper(trim((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE'))) === 'QRSIMPLE'
            ? ['image_method' => (string) config('services.qhantuy_checkout.image_method', 'URL')]
            : []);
    }

    private function mapQrPaymentStatusToEmissionState(string $status): string
    {
        return 'NO_APLICA';
    }

    private function mapQrPaymentStatusToPaymentState(string $status): string
    {
        return match (strtolower(trim($status))) {
            'success', 'successful', 'succeeded', 'paid', 'completed', 'approved', 'confirmed' => 'pagado',
            'cancelled', 'canceled', 'rejected', 'failed', 'failure', 'expired', 'error' => 'cancelado',
            default => 'pendiente',
        };
    }

    private function resolveLinkedVentaForCartPayload(object $cart): ?object
    {
        $canal = strtolower(trim((string) ($cart->canal_emision ?? 'factura_electronica')));
        if (!in_array($canal, ['factura_electronica', 'qr'], true)) {
            $canal = strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'qr' ? 'qr' : 'factura_electronica';
        }

        $linkedVentaId = $this->resolveLinkedVentaIdForCart((int) ($cart->id ?? 0), $this->normalizeBridgeCodigoOrden($cart->codigo_orden ?? null, $canal));
        if ($linkedVentaId <= 0) {
            return null;
        }

        return DB::table('ventas')
            ->where('id', $linkedVentaId)
            ->first(['id', 'razonSocial', 'documentoIdentidad', 'tipoDocumentoIdentidad', 'codigoCliente']);
    }

    private function extractQrSessionData(array $respuesta, string $defaultInternalCode = '', bool $forceQr = false): ?array
    {
        $imageData = $this->extractFirstPayloadValue($respuesta, [
            'image_data',
            'qr_data.image_data',
            'qr_url',
            'qr_data.qr_url',
            'qrUrl',
            'image_url',
            'imageUrl',
            'qhantuy.qr_url',
            'items.0.qr_url',
        ]);
        $transactionId = $this->extractFirstPayloadValue($respuesta, [
            'transaction_id',
            'qr_data.transaction_id',
            'transactionId',
            'payment_id',
            'paymentId',
            'items.0.id',
        ]);
        $paymentStatus = strtoupper(trim($this->extractFirstPayloadValue($respuesta, [
            'payment_status',
            'qr_data.payment_status',
            'paymentStatus',
            'payment_state',
            'paymentState',
            'estado_pago',
            'estadoPago',
            'items.0.payment_status',
            'items.0.payment_status ',
        ])));
        $internalCode = trim($this->extractFirstPayloadValue($respuesta, [
            'internal_code',
            'internalCode',
            'codigoOrden',
            'codigo_orden',
        ]));
        $message = trim($this->extractFirstPayloadValue($respuesta, [
            'message',
            'mensaje',
            'detail',
            'descripcion',
        ]));
        $paymentMethod = strtoupper(trim($this->extractFirstPayloadValue($respuesta, [
            'payment_method',
            'qr_data.payment_method',
            'qhantuy_payment_method',
            'qr_data.qhantuy_payment_method',
        ])));
        if (!in_array($paymentMethod, ['QRSIMPLE', 'T2P'], true)) {
            $paymentMethod = 'QRSIMPLE';
        }

        $hasQrMarkers = $forceQr
            || $imageData !== ''
            || $transactionId !== ''
            || $paymentStatus !== '';

        if (!$hasQrMarkers) {
            return null;
        }

        if ($imageData === '' && $transactionId === '') {
            return null;
        }

        return [
            'image_data' => $imageData,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus !== '' ? $paymentStatus : 'HOLDING',
            'transaction_id' => $transactionId,
            'internal_code' => $internalCode !== '' ? $internalCode : $defaultInternalCode,
            'message' => $message !== '' ? $message : ($paymentMethod === 'T2P'
                ? 'Solicitud enviada a QPOS. Espera la confirmación del pago con tarjeta.'
                : 'QR generado.'),
        ];
    }

    private function shouldShowQrSessionData(?array $qrPayload): bool
    {
        if (!is_array($qrPayload) || $qrPayload === []) {
            return false;
        }

        $status = strtolower(trim((string) ($qrPayload['payment_status'] ?? 'holding')));

        return !in_array($status, [
            'pagado',
            'success',
            'paid',
            'completed',
            'approved',
            'confirmed',
            'cancelado',
            'cancelled',
            'rejected',
            'failed',
            'expired',
        ], true);
    }

    private function extractFirstPayloadValue(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            $value = trim((string) data_get($payload, $key, ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function buildQrViewerFeedback(array $respuesta, bool $shouldOpenQrViewer): array
    {
        $isT2P = strtoupper(trim((string) data_get($respuesta, 'payment_method', data_get($respuesta, 'qr_data.payment_method', 'QRSIMPLE')))) === 'T2P';
        $paymentLabel = $isT2P ? 'tarjeta sin contacto' : 'QR';

        if ($shouldOpenQrViewer) {
            return [
                'type' => 'info',
                'title' => $isT2P ? 'Cobro NFC actualizado' : 'QR actualizado',
                'message' => 'Se consultó el estado actual del cobro y sigue disponible para continuar.',
                'detail' => $isT2P
                    ? 'Revisa la solicitud en QPOS y confirma el pago antes de entregar.'
                    : 'Si el cliente aún no pagó, puedes volver a mostrar este mismo QR.',
                'action' => 'ver_qr',
            ];
        }

        $estadoPago = strtolower(trim((string) (
            data_get($respuesta, 'estado_pago')
            ?? data_get($respuesta, 'payment_status')
            ?? ''
        )));
        $mensaje = trim((string) (
            data_get($respuesta, 'mensaje')
            ?? data_get($respuesta, 'message')
            ?? ''
        ));

        if (in_array($estadoPago, ['pagado', 'success', 'paid', 'completed', 'approved', 'confirmed'], true)) {
            return [
                'type' => 'success',
                'title' => 'Pago con ' . $paymentLabel . ' confirmado',
                'message' => $mensaje !== '' ? $mensaje : 'El cobro ya fue confirmado.',
                'detail' => 'La venta ya no requiere volver a mostrar la solicitud de cobro.',
                'action' => 'ver_qr',
            ];
        }

        if (in_array($estadoPago, ['cancelado', 'cancelled', 'rejected', 'failed', 'expired'], true)) {
            return [
                'type' => 'warning',
                'title' => 'Pago no concretado',
                'message' => $mensaje !== '' ? $mensaje : 'El cobro fue cancelado o ya no está vigente.',
                'detail' => 'Si el cliente desea reintentar, sera necesario generar un nuevo cobro.',
                'action' => 'ver_qr',
            ];
        }

        return [
            'type' => 'info',
            'title' => $isT2P ? 'Estado de tarjeta actualizado' : 'Estado QR actualizado',
            'message' => $mensaje !== '' ? $mensaje : ($isT2P ? 'Se actualizó el estado del cobro con tarjeta.' : 'Se actualizó el estado del QR.'),
            'detail' => '',
            'action' => 'ver_qr',
        ];
    }


    private function nextBridgeCodigoOrden(string $canalEmision = 'factura_electronica'): string
    {
        $canalEmision = strtolower(trim($canalEmision));
        if (!in_array($canalEmision, ['factura_electronica', 'qr'], true)) {
            $canalEmision = 'factura_electronica';
        }

        $prefix = $canalEmision === 'qr' ? Venta::CODIGO_ORDEN_QR_PREFIX : Venta::CODIGO_ORDEN_PREFIX;
        $padLength = Venta::CODIGO_ORDEN_PAD;
        $next = 1;
        $pattern = '/^' . preg_quote($prefix, '/') . '(\d{' . $padLength . '})$/';

        $ventasCodes = DB::table('ventas')
            ->whereNotNull('codigoOrden')
            ->where('codigoOrden', 'like', $prefix . '%')
            ->pluck('codigoOrden');

        foreach ($ventasCodes as $code) {
            $code = trim((string) $code);
            if (preg_match($pattern, $code, $m)) {
                $next = max($next, ((int) $m[1]) + 1);
            }
        }

        $cartCodes = DB::table('facturacion_carts')
            ->whereNotNull('codigo_orden')
            ->where('codigo_orden', 'like', $prefix . '%')
            ->pluck('codigo_orden');

        foreach ($cartCodes as $code) {
            $code = trim((string) $code);
            if (preg_match($pattern, $code, $m)) {
                $next = max($next, ((int) $m[1]) + 1);
            }
        }

        if ($canalEmision === 'qr') {
            $payments = DB::table('qhantuy_qr_payments')
                ->select('internal_code')
                ->whereBetween('internal_code', [$prefix . str_repeat('0', $padLength), $prefix . str_repeat('9', $padLength)])
                ->orderByDesc('internal_code')
                ->cursor();
            foreach ($payments as $payment) {
                if (preg_match($pattern, (string) $payment->internal_code, $m)) {
                    $next = max($next, ((int) $m[1]) + 1);
                    break;
                }
            }
        }

        return $prefix . str_pad((string) $next, $padLength, '0', STR_PAD_LEFT);
    }

    private function normalizeBridgeCodigoOrden(?string $codigoOrden, string $canalEmision): string
    {
        $codigoOrden = trim((string) $codigoOrden);
        $canalEmision = strtolower(trim($canalEmision));
        $prefix = $canalEmision === 'qr' ? Venta::CODIGO_ORDEN_QR_PREFIX : Venta::CODIGO_ORDEN_PREFIX;
        $padLength = Venta::CODIGO_ORDEN_PAD;

        if ($codigoOrden === '') {
            return $this->nextBridgeCodigoOrden($canalEmision);
        }

        if (preg_match('/^(?:qv|fvc|fqc|vfc|vqc)-(\d+)$/i', $codigoOrden, $matches)) {
            return $prefix . str_pad((string) max((int) $matches[1], 1), $padLength, '0', STR_PAD_LEFT);
        }

        return $codigoOrden;
    }

    private function buildDetalleCodigo(string $codigoPaquete, string $codigoProductoFallback): string
    {
        $paq = trim($codigoPaquete);

        // Requerimiento: usar solo el codigo del paquete.
        // Fallback defensivo: si falta codigo de paquete, usar codigo de producto.
        $source = $paq !== '' ? $paq : trim($codigoProductoFallback);

        return Str::limit($this->sanitizeDetalleCodigo($source), 50, '');
    }

    private function sanitizeCodigoClienteFromDocument(string $document): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\-_]/', '', strtoupper(trim($document))) ?? '';
        return $clean !== '' ? $clean : 'SN';
    }

    private function sanitizeDetalleCodigo(string $value): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\-_\. ]/', '', strtoupper(trim($value))) ?? '';
        $clean = preg_replace('/\s+/', '-', $clean) ?? '';
        return trim($clean, '-_. ');
    }

    private function latestCart(string $userId, ?string $estado): ?array
    {
        $q = $estado === 'borrador'
            ? $this->editableDraftQuery($userId)
            : DB::table('facturacion_carts')->where('origen_usuario_id', $userId);
        if ($estado !== null && $estado !== 'borrador') $q->where('estado', $estado);
        $row = $q->orderByDesc('emitido_en')->orderByDesc('id')->first();
        return $row ? $this->cartById((int) $row->id) : null;
    }

    private function logBillingUpdate(Request $request, int $cartId, object $draft, array $validated, ?string $razon, ?string $numero): void
    {
        $providedFields = array_values(array_diff(array_keys($validated), ['origen_usuario_id', 'cart_id']));

        Log::info('facturacion_cart.billing_update.persisted', [
            'cart_id' => $cartId,
            'origen_usuario_id' => (string) ($validated['origen_usuario_id'] ?? ''),
            'actor_id' => $request->user()?->getAuthIdentifier(),
            'request_id' => $request->header('X-Request-ID'),
            'ip' => $request->ip(),
            'provided_fields' => $providedFields,
            'razon_social_before' => $draft->razon_social ?? null,
            'razon_social_after' => $razon,
            'documento_before_masked' => $this->maskBillingDocument($draft->numero_documento ?? null),
            'documento_after_masked' => $this->maskBillingDocument($numero),
        ]);
    }

    private function maskBillingDocument(?string $document): ?string
    {
        $normalized = trim((string) $document);
        if ($normalized === '') {
            return null;
        }

        return str_repeat('*', max(0, strlen($normalized) - 4)) . substr($normalized, -4);
    }

    private function cartById(int $id): ?array
    {
        $c = DB::table('facturacion_carts')->where('id', $id)->first();
        if (!$c) return null;
        $items = DB::table('facturacion_cart_items')->where('cart_id', $id)->orderBy('id')->get()->map(function ($i) {
            $resumen = $this->decode((string) ($i->resumen_origen ?? ''));
            $origenTipo = (string) $i->origen_tipo;
            $normalizado = strtolower(preg_replace('/[^a-z0-9]/i', '', $origenTipo) ?? '');
            $esPaqueteEms = str_contains($normalizado, 'paqueteems');
            $esConceptoManual = str_contains($normalizado, 'conceptofacturacion');
            $tarifarioSnapshot = data_get($resumen, 'tarifario_snapshot');
            $tarifarioSnapshot = is_array($tarifarioSnapshot) ? $tarifarioSnapshot : null;
            $versionId = (int) (data_get($resumen, 'tarifario_version_id') ?: data_get($tarifarioSnapshot, 'version_id') ?: 0);
            $manualVersionSnapshot = data_get($resumen, 'tarifario_manual_referencia');
            $manualVersionSnapshot = is_array($manualVersionSnapshot) ? $manualVersionSnapshot : null;
            $manualVersionId = (int) data_get($manualVersionSnapshot, 'version_id', 0);
            $manualVersionCode = trim((string) data_get($manualVersionSnapshot, 'version_codigo', ''));

            return $this->enrichCartItemPayload([
                'id' => (int) $i->id,
                'cart_id' => (int) $i->cart_id,
                'origen_tipo' => $origenTipo,
                'origen_id' => (int) $i->origen_id,
                'codigo' => $i->codigo,
                'titulo' => $i->titulo,
                'nombre_servicio' => $i->nombre_servicio,
                'nombre_destinatario' => $i->nombre_destinatario,
                'servicios_extra' => $this->decode((string) ($i->servicios_extra ?? '')),
                'resumen_origen' => $resumen,
                'cantidad' => (int) $i->cantidad,
                'monto_base' => (float) $i->monto_base,
                'monto_extras' => (float) $i->monto_extras,
                'total_linea' => (float) $i->total_linea,
                'trazabilidad_tarifaria' => [
                    'estado' => $esPaqueteEms
                        ? ((str_contains(strtoupper((string) data_get($resumen, 'tipo_correspondencia', '')), 'OFICIAL') || str_contains(strtoupper((string) data_get($resumen, 'tipo_correspondencia', '')), 'CERTIFIC'))
                            ? 'NO_APLICA'
                            : ($versionId > 0 && $tarifarioSnapshot !== null ? 'VERSIONADA' : 'SIN_VERSION_REGISTRADA'))
                        : 'NO_APLICA',
                    'version_id' => $versionId > 0 ? $versionId : null,
                    'version_codigo' => data_get($tarifarioSnapshot, 'version_codigo'),
                    'source_tarifario_id' => data_get($resumen, 'tarifario_id') ?: data_get($tarifarioSnapshot, 'source_tarifario_id'),
                    'snapshot' => $tarifarioSnapshot,
                    'importe_facturado' => round((float) ($i->total_linea ?? 0), 2),
                    'moneda' => 'BOB',
                ],
                'trazabilidad_version_manual' => [
                    'estado' => $esConceptoManual
                        ? ($manualVersionId > 0 && $manualVersionCode !== '' ? 'VERSION_REFERENCIA_MANUAL' : 'SIN_VERSION_REGISTRADA')
                        : 'NO_APLICA',
                    'version_id' => $manualVersionId > 0 ? $manualVersionId : null,
                    'version_codigo' => $manualVersionCode !== '' ? $manualVersionCode : null,
                    'version_nombre' => data_get($manualVersionSnapshot, 'version_nombre'),
                    'snapshot' => $manualVersionSnapshot,
                    'importe_facturado' => round((float) ($i->total_linea ?? 0), 2),
                    'moneda' => 'BOB',
                ],
            ], $origenTipo, (int) $i->origen_id);
        })->values()->all();
        $canal = strtolower(trim((string) ($c->canal_emision ?? 'factura_electronica')));
        if (!in_array($canal, ['factura_electronica', 'qr'], true)) {
            $canal = strtolower(trim((string) ($c->metodo_pago ?? ''))) === 'qr' ? 'qr' : 'factura_electronica';
        }
        $linkedVentaId = $this->resolveLinkedVentaIdForCart((int) $c->id, $this->normalizeBridgeCodigoOrden($c->codigo_orden, $canal));
        $linkedVenta = $linkedVentaId > 0
            ? DB::table('ventas')
                ->where('id', $linkedVentaId)
                ->first(['id', 'estado', 'estado_sufe', 'cuf', 'numero_factura', 'codigoOrden', 'codigoSeguimiento', 'razonSocial', 'documentoIdentidad', 'tipoDocumentoIdentidad', 'codigoCliente', 'url_pdf', 'url_xml', 'created_at', 'total'])
            : null;
        $status = $this->facturacionCartStatusPayload($c, $linkedVenta);
        $respuestaEmision = $this->decode((string) ($c->respuesta_emision ?? ''));
        $responseCodigoOrden = trim((string) (
            data_get($respuestaEmision, 'codigoOrden')
            ?: data_get($respuestaEmision, 'codigo_orden')
            ?: data_get($respuestaEmision, 'factura.codigoOrden')
            ?: data_get($respuestaEmision, 'sefe.datos.codigoOrden')
            ?: ''
        ));
        $linkedCodigoOrden = trim((string) ($linkedVenta->codigoOrden ?? ''));
        $respuestaEmisionDesalineada = $responseCodigoOrden !== ''
            && $linkedCodigoOrden !== ''
            && $responseCodigoOrden !== $linkedCodigoOrden;
        $linkedVentaStatus = strtoupper(trim((string) ($linkedVenta->estado_sufe ?? '')));
        $hasLinkedFiscalSnapshot = $linkedVenta && (
            trim((string) ($linkedVenta->numero_factura ?? '')) !== ''
            || trim((string) ($linkedVenta->cuf ?? '')) !== ''
            || $linkedVentaStatus === 'PROCESADA'
        );
        $allowLinkedFiscalFallback = !in_array($linkedVentaStatus, ['ANULADA', 'ANULADO'], true);
        if (!$allowLinkedFiscalFallback) {
            unset($respuestaEmision['cuf'], $respuestaEmision['pdfUrl'], $respuestaEmision['xmlUrl'], $respuestaEmision['codigoSeguimiento']);
            if (isset($respuestaEmision['factura']) && is_array($respuestaEmision['factura'])) {
                unset(
                    $respuestaEmision['factura']['cuf'],
                    $respuestaEmision['factura']['nroFactura'],
                    $respuestaEmision['factura']['numeroFactura'],
                    $respuestaEmision['factura']['pdfUrl'],
                    $respuestaEmision['factura']['xmlUrl']
                );
                if ($respuestaEmision['factura'] === []) {
                    unset($respuestaEmision['factura']);
                }
            }
            $respuestaEmision['facturada'] = false;
            $respuestaEmision['estado'] = 'NO_APLICA';
        }
        $resolvedTipoDocumento = $hasLinkedFiscalSnapshot
            ? ($linkedVenta->tipoDocumentoIdentidad ?? $c->tipo_documento)
            : ($c->tipo_documento ?? ($linkedVenta->tipoDocumentoIdentidad ?? null));
        $resolvedNumeroDocumento = $hasLinkedFiscalSnapshot
            ? ($linkedVenta->documentoIdentidad ?? $c->numero_documento)
            : ($c->numero_documento ?? ($linkedVenta->documentoIdentidad ?? null));
        $resolvedRazonSocial = $hasLinkedFiscalSnapshot
            ? ($linkedVenta->razonSocial ?? $c->razon_social)
            : ($c->razon_social ?? ($linkedVenta->razonSocial ?? null));
        $codigoSeguimientoFiscal = trim((string) (
            ($c->codigo_seguimiento_fiscal ?? null)
            ?: ($c->codigo_seguimiento ?? null)
            ?: ($allowLinkedFiscalFallback ? ($linkedVenta->codigoSeguimiento ?? '') : '')
        ));
        $detalleNotificacionFiscal = $allowLinkedFiscalFallback && $codigoSeguimientoFiscal !== ''
            ? $this->latestNotificationDetailBySeguimiento($codigoSeguimientoFiscal)
            : [];
        $facturaRespuesta = trim((string) (
            ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'factura.nroFactura'))
            ?: ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'factura.numeroFactura'))
            ?: ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'nroFactura'))
            ?: ''
        ));
        $facturaCart = trim((string) ($c->numero_factura ?? ''));
        $facturaVenta = trim((string) ($allowLinkedFiscalFallback ? ($linkedVenta->numero_factura ?? '') : ''));
        $facturaNotificacion = trim((string) (
            data_get($detalleNotificacionFiscal, 'nroFactura')
            ?: data_get($detalleNotificacionFiscal, 'numeroFactura')
            ?: ''
        ));
        $resolvedNumeroFactura = $facturaRespuesta ?: $facturaCart ?: $facturaVenta ?: $facturaNotificacion;
        $numeroFacturaFuente = $facturaRespuesta !== ''
            ? 'respuesta_emision'
            : ($facturaCart !== ''
                ? 'facturacion_carts'
                : ($facturaVenta !== '' ? 'venta' : ($facturaNotificacion !== '' ? 'notificacion_sefe' : 'sin_dato')));
        $resolvedCuf = trim((string) (
            ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'factura.cuf'))
            ?: ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'cuf'))
            ?: ($allowLinkedFiscalFallback ? ($linkedVenta->cuf ?? '') : '')
            ?: data_get($detalleNotificacionFiscal, 'cuf')
        ));
        $resolvedPdfUrl = trim((string) (
            ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'factura.pdfUrl'))
            ?: ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'pdfUrl'))
            ?: ($allowLinkedFiscalFallback ? ($linkedVenta->url_pdf ?? '') : '')
            ?: data_get($detalleNotificacionFiscal, 'urlPdf')
        ));
        $resolvedXmlUrl = trim((string) (
            ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'factura.xmlUrl'))
            ?: ($respuestaEmisionDesalineada ? null : data_get($respuestaEmision, 'xmlUrl'))
            ?: ($allowLinkedFiscalFallback ? ($linkedVenta->url_xml ?? '') : '')
            ?: data_get($detalleNotificacionFiscal, 'urlXml')
        ));
        $qrReemision = data_get($respuestaEmision, 'qr_reemision');
        $historialQr = [];
        if (is_array($qrReemision) && (
            !empty($qrReemision['factura_anulada_numero'])
            || !empty($qrReemision['reemitida_desde_codigo_orden'])
            || !empty($qrReemision['factura_anulada_cuf'])
        )) {
            $historialQr[] = [
                'id' => $qrReemision['venta_anulada_id'] ?? null,
                'codigoOrden' => $qrReemision['reemitida_desde_codigo_orden'] ?? null,
                'codigoSeguimiento' => null,
                'numeroFactura' => $qrReemision['factura_anulada_numero'] ?? null,
                'cuf' => $qrReemision['factura_anulada_cuf'] ?? null,
                'fecha' => $qrReemision['reemitida_at'] ?? null,
                'total' => (float) ($c->total ?? 0),
                'qr_transaction_id' => $c->qr_transaction_id ?? null,
                'estadoSufe' => $qrReemision['factura_anulada_estado'] ?? 'ANULADA',
                'timelineRole' => 'original_anulada',
                'anulacion' => [
                    'numeroFactura' => $qrReemision['factura_anulada_numero'] ?? null,
                    'codigoOrden' => $qrReemision['reemitida_desde_codigo_orden'] ?? null,
                    'cuf' => $qrReemision['factura_anulada_cuf'] ?? null,
                    'estadoSufe' => $qrReemision['factura_anulada_estado'] ?? 'ANULADA',
                    'motivo' => $qrReemision['motivo'] ?? null,
                ],
            ];
        }
        Log::info('facturacion_cart.cart_by_id.payload', [
            'cart_id' => $id,
            'venta_id' => $linkedVentaId > 0 ? $linkedVentaId : null,
            'codigo_seguimiento_fiscal_final' => $codigoSeguimientoFiscal !== '' ? substr($codigoSeguimientoFiscal, -5) : null,
            'estado_emision' => strtoupper(trim((string) ($c->estado_emision ?? ''))),
            'estado_sufe_venta' => $linkedVentaStatus !== '' ? $linkedVentaStatus : null,
            'numero_factura' => $resolvedNumeroFactura !== '' ? $resolvedNumeroFactura : null,
            'numero_factura_fuente' => $numeroFacturaFuente,
            'tiene_cuf' => $resolvedCuf !== '',
            'tiene_pdf' => $resolvedPdfUrl !== '',
            'db_cantidad_items' => (int) ($c->cantidad_items ?? 0),
            'db_total' => (float) ($c->total ?? 0),
            'items' => collect($items)->map(function ($item) {
                return [
                    'id' => (int) ($item['id'] ?? 0),
                    'codigo' => (string) ($item['codigo'] ?? ''),
                    'cantidad' => (int) ($item['cantidad'] ?? 0),
                    'monto_base' => round((float) ($item['monto_base'] ?? 0), 2),
                    'total_linea' => round((float) ($item['total_linea'] ?? 0), 2),
                    'resumen' => $this->summarizeResumenForLog((array) ($item['resumen_origen'] ?? [])),
                ];
            })->values()->all(),
        ]);

        if (
            $resolvedNumeroFactura === ''
            && (
                strtoupper(trim((string) ($c->estado_emision ?? ''))) === 'FACTURADA'
                || $linkedVentaStatus === 'PROCESADA'
                || $resolvedCuf !== ''
            )
        ) {
            Log::warning('facturacion_cart.invoice_number_missing_on_processed_sale', [
                'cart_id' => $id,
                'venta_id' => $linkedVentaId > 0 ? $linkedVentaId : null,
                'codigo_seguimiento_fiscal_final' => $codigoSeguimientoFiscal !== '' ? substr($codigoSeguimientoFiscal, -5) : null,
                'estado_emision' => strtoupper(trim((string) ($c->estado_emision ?? ''))),
                'estado_sufe_venta' => $linkedVentaStatus !== '' ? $linkedVentaStatus : null,
                'tiene_cuf' => $resolvedCuf !== '',
                'tiene_pdf' => $resolvedPdfUrl !== '',
                'notificacion_trae_numero' => $facturaNotificacion !== '',
            ]);
        }

        return ['id' => (int) $c->id, 'venta_id' => $linkedVentaId > 0 ? $linkedVentaId : null, 'origen_usuario_id' => (string) $c->origen_usuario_id, 'origen_usuario_nombre' => $c->origen_usuario_nombre, 'origen_usuario_email' => $c->origen_usuario_email, 'origen_usuario_alias' => $c->origen_usuario_alias ?? null, 'origen_usuario_carnet' => $c->origen_usuario_carnet ?? null, 'origen_sucursal_id' => $c->origen_sucursal_id, 'origen_sucursal_codigo' => $c->origen_sucursal_codigo, 'origen_sucursal_nombre' => $c->origen_sucursal_nombre, 'estado' => (string) $c->estado, 'modalidad_facturacion' => $c->modalidad_facturacion, 'canal_emision' => $c->canal_emision, 'canal_operativo' => $c->canal_operativo ?? 'normal', 'contabiliza_en_caja' => isset($c->contabiliza_en_caja) ? (bool) $c->contabiliza_en_caja : true, 'es_cuenta_por_cobrar' => isset($c->es_cuenta_por_cobrar) ? (bool) $c->es_cuenta_por_cobrar : false, 'empresa_id' => $c->empresa_id ?? null, 'empresa_codigo_cliente' => $c->empresa_codigo_cliente ?? null, 'empresa_nombre' => $c->empresa_nombre ?? null, 'empresa_sigla' => $c->empresa_sigla ?? null, 'metodo_pago' => $c->metodo_pago ?? 'efectivo', 'qhantuy_payment_method' => strtoupper((string) ($c->qhantuy_payment_method ?? 'QRSIMPLE')), 'estado_pago' => $c->estado_pago ?? 'pendiente', 'tipo_documento' => $resolvedTipoDocumento, 'numero_documento' => $resolvedNumeroDocumento, 'complemento_documento' => $c->complemento_documento, 'razon_social' => $resolvedRazonSocial, 'correo_facturacion' => $c->correo_facturacion ?? null, 'codigo_orden' => $this->normalizeBridgeCodigoOrden($c->codigo_orden, $canal), 'codigo_seguimiento' => $c->codigo_seguimiento, 'codigo_seguimiento_fiscal' => $c->codigo_seguimiento_fiscal ?? $c->codigo_seguimiento, 'qr_transaction_id' => $c->qr_transaction_id ?? null, 'estado_emision' => $c->estado_emision, 'mensaje_emision' => $c->mensaje_emision, 'respuesta_emision' => $respuestaEmision, 'respuesta_emision_desalineada' => $respuestaEmisionDesalineada, 'codigo_orden_respuesta' => $responseCodigoOrden !== '' ? $responseCodigoOrden : null, 'numero_factura' => $resolvedNumeroFactura !== '' ? $resolvedNumeroFactura : null, 'cuf' => $resolvedCuf !== '' ? $resolvedCuf : null, 'pdf_url' => $resolvedPdfUrl !== '' ? $resolvedPdfUrl : null, 'xml_url' => $resolvedXmlUrl !== '' ? $resolvedXmlUrl : null, 'cantidad_items' => (int) $c->cantidad_items, 'subtotal' => (float) $c->subtotal, 'total_extras' => (float) $c->total_extras, 'total' => (float) $c->total, 'abierto_en' => $c->abierto_en, 'cerrado_en' => $c->cerrado_en, 'emitido_en' => $c->emitido_en, 'created_at' => $c->created_at, 'updated_at' => $c->updated_at, 'status' => $status, 'historial_qr' => $historialQr, 'items' => $items];
    }

    private function facturacionCartStatusPayload(object $cart, ?object $linkedVenta = null): array
    {
        $canal = strtolower(trim((string) ($cart->canal_emision ?? '')));
        $estado = strtolower(trim((string) ($cart->estado ?? '')));
        $estadoPago = strtolower(trim((string) ($cart->estado_pago ?? 'pendiente')));
        $estadoEmision = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        $canConsult = $this->canConsultFacturacionCart($cart);
        $respuestaEmision = $this->decode((string) ($cart->respuesta_emision ?? ''));

        $cuf = trim((string) (
            data_get($respuestaEmision, 'cuf')
            ?: data_get($respuestaEmision, 'factura.cuf')
            ?: data_get($respuestaEmision, 'datos.cuf')
            ?: data_get($respuestaEmision, 'detalle.cuf')
            ?: ($linkedVenta->cuf ?? '')
            ?: ''
        ));
        $codigoSeguimientoFiscal = trim((string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')));
        $linkedVentaStatus = strtoupper(trim((string) ($linkedVenta->estado_sufe ?? '')));
        $isLinkedVentaAnnulled = in_array($linkedVentaStatus, ['ANULADA', 'ANULADO'], true);
        $isLinkedVentaAnnulmentPending = $linkedVentaStatus === 'ANULACION_SOLICITADA';
        $isLinkedVentaAnnulmentObserved = $linkedVentaStatus === 'ANULACION_OBSERVADA';
        $canAnnul = $estadoEmision === 'FACTURADA'
            && $cuf !== ''
            && !$isLinkedVentaAnnulled
            && !$isLinkedVentaAnnulmentPending;
        $hasLinkedFiscalBilling = !$isLinkedVentaAnnulled
            && !$isLinkedVentaAnnulmentPending
            && ($estadoEmision === 'FACTURADA'
                || $linkedVentaStatus === 'PROCESADA'
                || !blank($linkedVenta->cuf ?? null));

        if (in_array($estadoEmision, ['EMITIENDO', 'EMISION_INCIERTA'], true)) {
            return $this->makeFacturacionCartStatusPayload($estadoEmision, [
                'can_emit' => false,
                'can_consult' => $canConsult,
                'can_retry_uncertain_invoice' => $estadoEmision === 'EMISION_INCIERTA'
                    && $canal === 'factura_electronica'
                    && $estadoPago === 'pagado'
                    && ($cart->estado ?? null) === 'borrador'
                    && (
                        strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'efectivo'
                        || (
                            strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'qr'
                            && (int) ($cart->qr_transaction_id ?? 0) > 0
                        )
                    ),
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        if ($estadoEmision === 'PENDIENTE' && $canal !== 'qr') {
            return $this->makeFacturacionCartStatusPayload('PENDIENTE', [
                'can_emit' => false,
                'can_consult' => $canConsult,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        if ($estado === 'descartado') {
            return $this->makeFacturacionCartStatusPayload('DESCARTADA', [
                'can_consult' => false,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        $isQrTrackedSale = $canal === 'qr'
            || strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'qr'
            || trim((string) ($cart->qr_transaction_id ?? '')) !== '';

        if ($isQrTrackedSale) {
            $hasActiveFiscalAttempt = $canal !== 'qr'
                && in_array($estadoEmision, ['PENDIENTE', 'RECHAZADA', 'ERROR', 'FACTURADA'], true)
                && ($codigoSeguimientoFiscal !== '' || $cuf !== '');

            if ($hasActiveFiscalAttempt) {
                return match ($estadoEmision) {
                    'FACTURADA' => $this->makeFacturacionCartStatusPayload('FACTURADA', [
                        'can_annul' => $canAnnul,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    'PENDIENTE' => $this->makeFacturacionCartStatusPayload('PENDIENTE', [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    'RECHAZADA' => $this->makeFacturacionCartStatusPayload('RECHAZADA', [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    'ERROR' => $this->makeFacturacionCartStatusPayload('ERROR', [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    default => $this->makeFacturacionCartStatusPayload($estadoEmision, [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                };
            }
            if ($isLinkedVentaAnnulmentPending || $estadoEmision === 'ANULACION_SOLICITADA') {
                return $this->makeFacturacionCartStatusPayload('ANULACION_SOLICITADA', [
                    'can_consult' => true,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($isLinkedVentaAnnulled || $estadoEmision === 'ANULADA') {
                return $this->makeFacturacionCartStatusPayload('QR_PAGADO', [
                    'can_emit' => true,
                    'can_emit_same_data' => true,
                    'emit_payload' => [
                        'canal_emision' => 'factura_electronica',
                        'codigo_orden_mode' => 'new',
                        'reuse_cart_billing_data' => true,
                        'preserve_paid_qr_payment' => true,
                    ],
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($isLinkedVentaAnnulmentObserved || $estadoEmision === 'ANULACION_OBSERVADA') {
                return $this->makeFacturacionCartStatusPayload('ANULACION_OBSERVADA', [
                    'can_consult' => true,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($hasLinkedFiscalBilling && ($estadoPago === 'pagado' || $estado === 'emitido')) {
                return $this->makeFacturacionCartStatusPayload('FACTURADA', [
                    'can_annul' => $canAnnul,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if (($estadoPago === 'pagado' || $estado === 'emitido') && $canal !== 'qr' && in_array($estadoEmision, ['PENDIENTE', 'RECHAZADA', 'ERROR'], true)) {
                return $this->makeFacturacionCartStatusPayload($estadoEmision, [
                    'can_consult' => $canConsult,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($estadoPago === 'pagado' || $estado === 'emitido') {
                return $this->makeFacturacionCartStatusPayload('QR_PAGADO', [
                    'can_emit' => true,
                    'can_emit_same_data' => true,
                    'can_consult' => $canConsult,
                    'emit_payload' => [
                        'canal_emision' => 'factura_electronica',
                        'codigo_orden_mode' => 'same',
                        'reuse_cart_billing_data' => true,
                        'preserve_paid_qr_payment' => true,
                    ],
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($estadoPago === 'cancelado') {
                return $this->makeFacturacionCartStatusPayload('QR_ANULADO', [
                    'can_consult' => $canConsult,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }

            return $this->makeFacturacionCartStatusPayload('QR_PENDIENTE', [
                'can_cancel' => true,
                'can_consult' => $canConsult,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        return match ($estadoEmision) {
            'FACTURADA' => $this->makeFacturacionCartStatusPayload('FACTURADA', ['can_annul' => $canAnnul, 'cuf' => $cuf !== '' ? $cuf : null]),
            'PENDIENTE' => $this->makeFacturacionCartStatusPayload('PENDIENTE', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            'RECHAZADA' => $this->makeFacturacionCartStatusPayload('RECHAZADA', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            'ERROR' => $this->makeFacturacionCartStatusPayload('ERROR', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            'NO_APLICA' => $this->makeFacturacionCartStatusPayload('NO_APLICA', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            default => $this->makeFacturacionCartStatusPayload(strtoupper($estado !== '' ? $estado : 'SIN_ESTADO'), ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
        };
    }

    private function canConsultFacturacionCart(object $cart): bool
    {
        $estadoEmision = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        $estadoPago = strtolower(trim((string) ($cart->estado_pago ?? 'pendiente')));
        $codigoSeguimiento = trim((string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')));
        $transactionId = trim((string) ($cart->qr_transaction_id ?? ''));

        if (in_array($estadoEmision, self::LOCKED_EMISSIONS, true)
            && $cart->canal_emision === 'factura_electronica' && filled($cart->codigo_orden)) {
            return true;
        }

        if ($codigoSeguimiento !== '' && in_array($estadoEmision, ['FACTURADA', 'PENDIENTE', 'ERROR', 'RECHAZADA', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true)) {
            return true;
        }

        return $transactionId !== ''
            && in_array($estadoPago, ['pendiente', 'pagado', 'cancelado'], true)
            && in_array($estadoEmision, ['', 'NO_APLICA', 'PENDIENTE', 'ERROR', 'RECHAZADA', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true);
    }

    private function makeFacturacionCartStatusPayload(string $key, array $overrides = []): array
    {
        return array_merge([
            'key' => $key,
            'label' => $key,
            'normalized' => 'UNKNOWN',
            'group' => 'unknown',
            'ui_class' => 'desconocido',
            'help' => 'No hay informacion adicional del estado.',
            'can_emit' => false,
            'can_emit_same_data' => false,
            'can_massive' => false,
            'can_cafc' => false,
            'can_consult' => false,
            'can_annul' => false,
            'can_cancel' => false,
            'emit_payload' => null,
            'notification_state' => null,
            'tipoEmision' => null,
            'cuf' => null,
        ], (array) config("venta_statuses.cart.{$key}", []), $overrides);
    }

    private function resolveLinkedVentaIdForCart(int $cartId, string $codigoOrden = ''): int
    {
        if ($cartId <= 0) {
            return 0;
        }

        $ventaId = (int) (DB::table('ventas')
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->whereRaw("origen_venta_id ~ '^[0-9]+$'")
            ->whereRaw('cast(origen_venta_id as bigint) = ?', [$cartId])
            ->orderByDesc('id')
            ->value('id') ?? 0);

        if ($ventaId > 0) {
            return $ventaId;
        }

        if ($codigoOrden !== '') {
            return (int) (DB::table('ventas')
                ->where('codigoOrden', $codigoOrden)
                ->orderByDesc('id')
                ->value('id') ?? 0);
        }

        return 0;
    }

    private function ensureDraft(string $userId, array $updates): int
    {
        $draft = $this->editableDraftQuery($userId)->latest('id')->first();
        if ($draft) {
            DB::table('facturacion_carts')->where('id', $draft->id)->update(array_merge($updates, ['updated_at' => now()]));
            return (int) $draft->id;
        }
        return (int) DB::table('facturacion_carts')->insertGetId(array_merge(['origen_usuario_id' => $userId, 'estado' => 'borrador', 'modalidad_facturacion' => 'con_datos', 'canal_emision' => 'factura_electronica', 'canal_operativo' => 'normal', 'contabiliza_en_caja' => true, 'es_cuenta_por_cobrar' => false, 'metodo_pago' => 'efectivo', 'qhantuy_payment_method' => 'QRSIMPLE', 'estado_pago' => 'pendiente', 'cantidad_items' => 0, 'subtotal' => 0, 'total_extras' => 0, 'total' => 0, 'abierto_en' => now(), 'created_at' => now(), 'updated_at' => now()], $updates));
    }

    private function editableDraftQuery(string $userId)
    {
        return DB::table('facturacion_carts')->where('origen_usuario_id', $userId)->where('estado', 'borrador')
            ->whereRaw("upper(coalesce(estado_emision, '')) not in ('EMITIENDO','EMISION_INCIERTA','PENDIENTE')");
    }

    private function ensureClienteOnlineAttemptDraft(string $userId, array $payload, array $updates): int
    {
        $attemptId = strtolower(trim((string) data_get($payload, 'resumen_origen.qr_attempt_id')));
        $code = trim((string) ($payload['codigo'] ?? ''));
        $existing = DB::table('facturacion_cart_items as i')
            ->join('facturacion_carts as c', 'c.id', '=', 'i.cart_id')
            ->where('c.origen_usuario_id', $userId)
            ->where('i.origen_tipo', 'cliente_online')
            ->where('i.codigo', $code)
            ->orderByDesc('c.id')
            ->first(['c.id', 'c.estado', 'c.estado_emision', 'i.resumen_origen']);

        if ($existing) {
            $storedAttemptId = strtolower(trim((string) data_get(
                $this->decode((string) ($existing->resumen_origen ?? '')),
                'qr_attempt_id',
                ''
            )));
            if ($storedAttemptId !== $attemptId) {
                abort(409, 'El codigo del intento QR ya esta asociado a otros datos. Inicia una nueva solicitud.');
            }
            if (strtolower(trim((string) $existing->estado)) !== 'borrador') {
                abort(409, 'Este intento QR ya fue emitido. Consulta su estado en Mis solicitudes.');
            }

            $this->assertDraftEmissionEditable($existing->estado_emision);
            return (int) $existing->id;
        }

        // Cada envío online emite desde un carrito dedicado. El cliente contable puede ser
        // el mismo, pero el QR nunca debe sumar líneas de otro intento o un borrador viejo.
        return (int) DB::table('facturacion_carts')->insertGetId(array_merge([
            'origen_usuario_id' => $userId,
            'estado' => 'borrador',
            'modalidad_facturacion' => 'con_datos',
            'canal_emision' => 'factura_electronica',
            'canal_operativo' => 'normal',
            'contabiliza_en_caja' => true,
            'es_cuenta_por_cobrar' => false,
            'metodo_pago' => 'efectivo',
            'qhantuy_payment_method' => 'QRSIMPLE',
            'estado_pago' => 'pendiente',
            'cantidad_items' => 0,
            'subtotal' => 0,
            'total_extras' => 0,
            'total' => 0,
            'abierto_en' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $updates));
    }

    private function recalc(int $cartId): void
    {
        Log::info('facturacion_cart.recalc.before', [
            'cart_id' => $cartId,
            'rows' => $this->summarizeCartRowsForLog($cartId),
        ]);
        $this->normalizeCartVariantCodes($cartId);
        $it = DB::table('facturacion_cart_items')->where('cart_id', $cartId)->get();
        DB::table('facturacion_carts')->where('id', $cartId)->update([
            'cantidad_items' => (int) $it->sum(fn ($item) => max(1, (int) ($item->cantidad ?? 1))),
            'subtotal' => round((float) $it->sum(fn ($item) => round((float) ($item->monto_base ?? 0), 2) * max(1, (int) ($item->cantidad ?? 1))), 2),
            'total_extras' => round((float) $it->sum(fn ($item) => round((float) ($item->monto_extras ?? 0), 2) * max(1, (int) ($item->cantidad ?? 1))), 2),
            'total' => round((float) $it->sum('total_linea'), 2),
            'updated_at' => now(),
        ]);
        Log::info('facturacion_cart.recalc.after', [
            'cart_id' => $cartId,
            'rows' => $this->summarizeCartRowsForLog($cartId),
            'totals' => DB::table('facturacion_carts')
                ->where('id', $cartId)
                ->first(['cantidad_items', 'subtotal', 'total_extras', 'total']),
        ]);
    }

    private function normalizeCartVariantCodes(int $cartId): void
    {
        $rows = DB::table('facturacion_cart_items')
            ->where('cart_id', $cartId)
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $groups = $rows
            ->map(function ($row) {
                $resumen = $this->decode((string) ($row->resumen_origen ?? ''));
                $currentCode = trim((string) ($row->codigo ?? ''));
                $fallbackCode = trim((string) (
                    $resumen['codigo_producto_fiscal']
                    ?? $resumen['codigo_detalle_enviado']
                    ?? $resumen['codigo_producto']
                    ?? $resumen['codigo']
                    ?? ''
                ));
                $baseCode = $this->extractVariantBaseCode($currentCode !== '' ? $currentCode : $fallbackCode);
                $conceptoId = (int) ($resumen['concepto_facturacion_id'] ?? 0);

                return (object) [
                    'id' => (int) $row->id,
                    'origen_tipo' => (string) ($row->origen_tipo ?? ''),
                    'concepto_id' => $conceptoId,
                    'base_code' => $baseCode,
                    'monto_base' => round((float) ($row->monto_base ?? 0), 2),
                    'descripcion' => trim((string) ($resumen['descripcion_servicio'] ?? '')),
                    'codigo' => $currentCode,
                    'resumen' => $resumen,
                ];
            })
            ->filter(function ($row) {
                return $row->concepto_id > 0
                    && $row->base_code !== ''
                    && Str::endsWith($row->origen_tipo, 'ConceptoFacturacion');
            })
            ->groupBy(fn ($row) => $row->concepto_id . '|' . mb_strtolower($row->base_code));

        foreach ($groups as $group) {
            $variantGroups = collect($group)
                ->groupBy(function ($row) {
                    return number_format($row->monto_base, 2, '.', '') . '|' . mb_strtolower($row->descripcion);
                })
                ->sortBy(function ($variantRows) {
                    $first = collect($variantRows)->sortBy('id')->first();
                    return [
                        number_format((float) ($first->monto_base ?? 0), 2, '.', ''),
                        (string) ($first->descripcion ?? ''),
                        (int) ($first->id ?? 0),
                    ];
                })
                ->values();

            Log::info('facturacion_cart.normalize_variant_codes.group', [
                'cart_id' => $cartId,
                'group_items' => collect($group)->map(fn ($row) => [
                    'id' => $row->id,
                    'codigo' => $row->codigo,
                    'base_code' => $row->base_code,
                    'monto_base' => $row->monto_base,
                    'descripcion' => $row->descripcion,
                ])->values()->all(),
                'variant_groups' => $variantGroups->map(function ($variantRows, $index) {
                    $first = collect($variantRows)->first();
                    return [
                        'index' => $index,
                        'expected_base' => $first->base_code ?? null,
                        'rows' => collect($variantRows)->map(fn ($row) => [
                            'id' => $row->id,
                            'codigo' => $row->codigo,
                            'monto_base' => $row->monto_base,
                            'descripcion' => $row->descripcion,
                        ])->values()->all(),
                    ];
                })->values()->all(),
            ]);

            foreach ($variantGroups as $variantIndex => $variantRows) {
                $expectedCode = $variantIndex === 0
                    ? collect($variantRows)->first()->base_code
                    : $this->buildVariantCode(collect($variantRows)->first()->base_code, $variantIndex + 1);

                foreach ($variantRows as $variantRow) {
                    $resumen = (array) $variantRow->resumen;
                    $needsUpdate = trim((string) $variantRow->codigo) !== $expectedCode
                        || trim((string) ($resumen['codigo'] ?? '')) !== $expectedCode
                        || trim((string) ($resumen['codigo_producto'] ?? '')) !== $expectedCode
                        || trim((string) ($resumen['codigo_paquete'] ?? '')) !== $expectedCode
                        || trim((string) ($resumen['codigo_detalle_enviado'] ?? '')) !== $expectedCode
                        || trim((string) ($resumen['codigo_producto_fiscal'] ?? '')) !== $expectedCode;

                    if (!$needsUpdate) {
                        continue;
                    }

                    $resumen['codigo'] = $expectedCode;
                    $resumen['codigo_producto'] = $expectedCode;
                    $resumen['codigo_paquete'] = $expectedCode;
                    $resumen['codigo_detalle_enviado'] = $expectedCode;
                    $resumen['codigo_producto_fiscal'] = $expectedCode;

                    DB::table('facturacion_cart_items')
                        ->where('id', $variantRow->id)
                        ->update([
                            'codigo' => $expectedCode,
                            'resumen_origen' => json_encode($resumen, JSON_UNESCAPED_UNICODE),
                            'updated_at' => now(),
                        ]);

                    Log::info('facturacion_cart.normalize_variant_codes.updated', [
                        'cart_id' => $cartId,
                        'item_id' => $variantRow->id,
                        'expected_code' => $expectedCode,
                        'resumen' => $this->summarizeResumenForLog($resumen),
                    ]);
                }
            }
        }
    }

    private function summarizeCartRowsForLog(int $cartId): array
    {
        return DB::table('facturacion_cart_items')
            ->where('cart_id', $cartId)
            ->orderBy('id')
            ->get()
            ->map(function ($item) {
                $resumen = $this->decode((string) ($item->resumen_origen ?? ''));

                return [
                    'id' => (int) ($item->id ?? 0),
                    'origen_id' => (int) ($item->origen_id ?? 0),
                    'codigo' => (string) ($item->codigo ?? ''),
                    'cantidad' => (int) ($item->cantidad ?? 0),
                    'monto_base' => round((float) ($item->monto_base ?? 0), 2),
                    'monto_extras' => round((float) ($item->monto_extras ?? 0), 2),
                    'total_linea' => round((float) ($item->total_linea ?? 0), 2),
                    'resumen' => $this->summarizeResumenForLog($resumen),
                ];
            })
            ->values()
            ->all();
    }

    private function isConceptoFacturacionOrigin(string $origenTipo): bool
    {
        return Str::endsWith(ltrim($origenTipo, '\\'), 'ConceptoFacturacion');
    }

    private function resolveConceptVariantCodeFromPayload(array $payload): string
    {
        $resumen = (array) ($payload['resumen_origen'] ?? []);

        foreach ([
            trim((string) ($payload['codigo'] ?? '')),
            trim((string) ($resumen['codigo_producto_fiscal'] ?? '')),
            trim((string) ($resumen['codigo_detalle_enviado'] ?? '')),
            trim((string) ($resumen['codigo_producto'] ?? '')),
            trim((string) ($resumen['codigo'] ?? '')),
        ] as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private function resolveConceptVariantCodeFromRow(object $row): string
    {
        $resumen = $this->decode((string) ($row->resumen_origen ?? ''));

        foreach ([
            trim((string) ($row->codigo ?? '')),
            trim((string) ($resumen['codigo_producto_fiscal'] ?? '')),
            trim((string) ($resumen['codigo_detalle_enviado'] ?? '')),
            trim((string) ($resumen['codigo_producto'] ?? '')),
            trim((string) ($resumen['codigo'] ?? '')),
        ] as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private function summarizeResumenForLog(array $resumen): array
    {
        return [
            'codigo' => (string) ($resumen['codigo'] ?? ''),
            'codigo_producto' => (string) ($resumen['codigo_producto'] ?? ''),
            'codigo_paquete' => (string) ($resumen['codigo_paquete'] ?? ''),
            'codigo_detalle_enviado' => (string) ($resumen['codigo_detalle_enviado'] ?? ''),
            'codigo_producto_fiscal' => (string) ($resumen['codigo_producto_fiscal'] ?? ''),
            'descripcion_servicio' => (string) ($resumen['descripcion_servicio'] ?? ''),
            'concepto_facturacion_id' => (int) ($resumen['concepto_facturacion_id'] ?? 0),
            'precio' => isset($resumen['precio']) ? round((float) $resumen['precio'], 2) : null,
            'monto_base' => isset($resumen['monto_base']) ? round((float) $resumen['monto_base'], 2) : null,
            'total_linea' => isset($resumen['total_linea']) ? round((float) $resumen['total_linea'], 2) : null,
        ];
    }

    private function extractVariantBaseCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return '';
        }

        return preg_replace('/\.\d+$/', '', $code) ?: $code;
    }

    private function buildVariantCode(string $baseCode, int $position): string
    {
        $baseCode = trim($baseCode);
        if ($baseCode === '') {
            return '';
        }

        $suffix = '.' . max(1, $position - 1);
        $maxBaseLength = max(1, 120 - strlen($suffix));

        return substr($baseCode, 0, $maxBaseLength) . $suffix;
    }

    private function applyFilters($q, array $f): void
    {
        if (($f['estado'] ?? 'all') !== 'all') $q->where('estado', $f['estado']);
        if (($f['estado_emision'] ?? 'all') !== 'all') $q->whereRaw('upper(coalesce(estado_emision, ?)) = ?', ['', strtoupper((string) $f['estado_emision'])]);
        if (!empty($f['from'])) $q->whereRaw('DATE(COALESCE(emitido_en, created_at)) >= ?', [$f['from']]);
        if (!empty($f['to'])) $q->whereRaw('DATE(COALESCE(emitido_en, created_at)) <= ?', [$f['to']]);
        if (!empty($f['q'])) {
            $like = '%' . $f['q'] . '%';
            $q->where(function ($s) use ($like) {
                $s->where('codigo_orden', 'like', $like)
                    ->orWhere('codigo_seguimiento', 'like', $like)
                    ->orWhere('codigo_seguimiento_fiscal', 'like', $like)
                    ->orWhere('qr_transaction_id', 'like', $like)
                    ->orWhere('numero_documento', 'like', $like)
                    ->orWhere('razon_social', 'like', $like)
                    ->orWhere('mensaje_emision', 'like', $like);
            });
        }
    }

    private function decode(string $json): array
    {
        $d = json_decode($json, true);
        return is_array($d) ? $d : [];
    }

    private function enrichCartItemPayload(array $payload, string $origenTipo = '', int $origenId = 0): array
    {
        $payload['resumen_origen'] = is_array($payload['resumen_origen'] ?? null) ? $payload['resumen_origen'] : [];

        $reference = $this->resolvePackageReferenceFromPayload($payload, $origenTipo, $origenId);
        if ($reference === '') {
            return $payload;
        }

        if (trim((string) ($payload['codigo_paquete'] ?? '')) === '') {
            $payload['codigo_paquete'] = $reference;
        }
        if (trim((string) ($payload['codigo_item'] ?? '')) === '') {
            $payload['codigo_item'] = $reference;
        }
        if (trim((string) ($payload['codigo_detalle_enviado'] ?? '')) === '') {
            $payload['codigo_detalle_enviado'] = $reference;
        }
        if (trim((string) data_get($payload, 'resumen_origen.codigo_paquete', '')) === '') {
            $payload['resumen_origen']['codigo_paquete'] = $reference;
        }
        if (trim((string) data_get($payload, 'resumen_origen.codigo_item', '')) === '') {
            $payload['resumen_origen']['codigo_item'] = $reference;
        }
        if (trim((string) data_get($payload, 'resumen_origen.codigo_detalle_enviado', '')) === '') {
            $payload['resumen_origen']['codigo_detalle_enviado'] = $reference;
        }

        return $payload;
    }

    private function resolvePackageReferenceFromPayload(array $payload, string $origenTipo = '', int $origenId = 0): string
    {
        $candidates = [
            trim((string) ($payload['codigo_referencia'] ?? '')),
            trim((string) ($payload['codigo_paquete'] ?? '')),
            trim((string) ($payload['codigo_item'] ?? '')),
            trim((string) ($payload['codigo_detalle_enviado'] ?? '')),
            trim((string) data_get($payload, 'resumen_origen.codigo_paquete', '')),
            trim((string) data_get($payload, 'resumen_origen.codigo_item', '')),
            trim((string) data_get($payload, 'resumen_origen.codigo_detalle_enviado', '')),
            trim((string) data_get($payload, 'resumen_origen.codigo', '')),
            trim((string) ($payload['codigo'] ?? '')),
        ];

        foreach ($candidates as $candidate) {
            $candidate = $this->extractPackageCodeFromServiceReference($candidate);
            if ($candidate !== '' && ! $this->isServiceReferenceCode($candidate)) {
                return $candidate;
            }
        }

        return $this->resolvePackageReferenceFromOrigin($origenTipo, $origenId);
    }

    private function resolvePackageReferenceFromOrigin(string $origenTipo, int $origenId): string
    {
        if ($origenId <= 0 || $origenTipo === '') {
            return '';
        }

        $origins = [
            ['match' => 'PaqueteEms', 'table' => 'paquetes_ems', 'columns' => ['cod_especial', 'codigo']],
            ['match' => 'PaqueteInt', 'table' => 'paquetes_int', 'columns' => ['cod_especial', 'codigo']],
            ['match' => 'PaqueteOrdi', 'table' => 'paquetes_ordi', 'columns' => ['cod_especial', 'codigo']],
            ['match' => 'PaqueteCerti', 'table' => 'paquetes_certi', 'columns' => ['cod_especial', 'codigo']],
            ['match' => 'SolicitudCliente', 'table' => 'solicitud_clientes', 'columns' => ['cod_especial', 'codigo_solicitud']],
            ['match' => 'Recojo', 'table' => 'paquetes_contrato', 'columns' => ['cod_especial', 'codigo_madre']],
        ];

        foreach ($origins as $origin) {
            if (!Str::endsWith($origenTipo, $origin['match'])) {
                continue;
            }

            return $this->findPackageReferenceInTable($origin['table'], $origenId, $origin['columns']);
        }

        return '';
    }

    private function findPackageReferenceInTable(string $table, int $id, array $columns): string
    {
        if (!Schema::hasTable($table)) {
            return '';
        }

        $cacheKey = $table . '|' . implode(',', $columns);
        if (!array_key_exists($cacheKey, self::$packageReferenceColumnCache)) {
            self::$packageReferenceColumnCache[$cacheKey] = array_values(array_filter(
                $columns,
                fn ($column) => Schema::hasColumn($table, $column)
            ));
        }

        $availableColumns = self::$packageReferenceColumnCache[$cacheKey];
        if ($availableColumns === []) {
            return '';
        }

        $row = DB::table($table)->where('id', $id)->first($availableColumns);
        if (!$row) {
            return '';
        }

        foreach ($availableColumns as $column) {
            $value = trim((string) ($row->{$column} ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function isServiceReferenceCode(string $reference): bool
    {
        $reference = strtoupper(trim($reference));

        return $reference !== ''
            && (Str::startsWith($reference, 'SRVE-')
                || Str::startsWith($reference, 'SERV-')
                || Str::startsWith($reference, 'SERVICIO-'));
    }

    private function latestNotificationDetailBySeguimiento(?string $codigoSeguimiento): array
    {
        $codigoSeguimiento = trim((string) $codigoSeguimiento);
        if ($codigoSeguimiento === '') {
            return [];
        }

        $notification = Notificacione::query()
            ->where('codigo_seguimiento', $codigoSeguimiento)
            ->latest('id')
            ->first();

        if (!$notification) {
            return [];
        }

        $detalle = json_decode((string) $notification->detalle, true);
        return is_array($detalle) ? $detalle : [];
    }

    private function enrichCartResponseWithFiscalBackfill(object $cart, array $response): array
    {
        $response = is_array($response) ? $response : [];
        $codigoSeguimiento = trim((string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')));

        $linkedVenta = Venta::query()
            ->whereRaw('cast(origen_venta_id as varchar) = cast(? as varchar)', [$cart->id])
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->latest('id')
            ->first(['codigoSeguimiento', 'numero_factura', 'cuf', 'url_pdf', 'url_xml']);

        if ($codigoSeguimiento === '' && !blank($linkedVenta?->codigoSeguimiento)) {
            $codigoSeguimiento = trim((string) $linkedVenta->codigoSeguimiento);
        }

        $detalleNotificacion = $this->latestNotificationDetailBySeguimiento($codigoSeguimiento);

        $cuf = trim((string) (
            data_get($response, 'factura.cuf')
            ?: data_get($response, 'cuf')
            ?: ($linkedVenta->cuf ?? '')
            ?: ($detalleNotificacion['cuf'] ?? '')
        ));
        $numeroFactura = trim((string) (
            data_get($response, 'factura.nroFactura')
            ?: data_get($response, 'nroFactura')
            ?: ($linkedVenta->numero_factura ?? '')
            ?: ($detalleNotificacion['nroFactura'] ?? '')
        ));
        $pdfUrl = trim((string) (
            data_get($response, 'factura.pdfUrl')
            ?: data_get($response, 'pdfUrl')
            ?: ($linkedVenta->url_pdf ?? '')
            ?: ($detalleNotificacion['urlPdf'] ?? '')
        ));
        $xmlUrl = trim((string) (
            data_get($response, 'factura.xmlUrl')
            ?: data_get($response, 'xmlUrl')
            ?: ($linkedVenta->url_xml ?? '')
            ?: ($detalleNotificacion['urlXml'] ?? '')
        ));

        if ($cuf !== '') {
            data_set($response, 'factura.cuf', $cuf);
        }
        if ($numeroFactura !== '') {
            data_set($response, 'factura.nroFactura', $numeroFactura);
        }
        if ($pdfUrl !== '') {
            data_set($response, 'factura.pdfUrl', $pdfUrl);
        }
        if ($xmlUrl !== '') {
            data_set($response, 'factura.xmlUrl', $xmlUrl);
        }

        return $response;
    }

    private function buildDownloadPdfPayloadFromCartResponse(?array $cart): ?array
    {
        if (!is_array($cart)) {
            return null;
        }

        $pdfUrl = trim((string) (
            data_get($cart, 'pdf_url')
            ?: data_get($cart, 'respuesta_emision.factura.pdfUrl')
            ?: data_get($cart, 'respuesta_emision.pdfUrl')
            ?: ''
        ));

        if ($pdfUrl === '') {
            return null;
        }

        return [
            'url' => $pdfUrl,
            'key' => (string) (
                data_get($cart, 'codigo_orden')
                ?: data_get($cart, 'numero_factura')
                ?: now()->timestamp
            ),
        ];
    }

    private function syncLinkedVentaFiscalData(object $cart, array $response): void
    {
        $numeroFactura = trim((string) (
            data_get($response, 'factura.nroFactura')
            ?: data_get($response, 'nroFactura')
            ?: ''
        ));
        $cuf = trim((string) (
            data_get($response, 'factura.cuf')
            ?: data_get($response, 'cuf')
            ?: ''
        ));
        $pdfUrl = trim((string) (
            data_get($response, 'factura.pdfUrl')
            ?: data_get($response, 'pdfUrl')
            ?: ''
        ));
        $xmlUrl = trim((string) (
            data_get($response, 'factura.xmlUrl')
            ?: data_get($response, 'xmlUrl')
            ?: ''
        ));
        $codigoSeguimiento = trim((string) (
            data_get($response, 'codigoSeguimiento')
            ?: $cart->codigo_seguimiento_fiscal
            ?: $cart->codigo_seguimiento
            ?: ''
        ));
        $codigoOrden = trim((string) (
            data_get($response, 'codigoOrden')
            ?: $cart->codigo_orden
            ?: ''
        ));

        $linkedVentaQuery = Venta::query()
            ->whereRaw('cast(origen_venta_id as varchar) = cast(? as varchar)', [$cart->id])
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote']);

        // Puede haber varias emisiones para un mismo carrito. El seguimiento o
        // el codigo de orden identifican el intento correcto; usar siempre la
        // ultima fila podia completar fiscalmente una emision distinta.
        if ($codigoSeguimiento !== '') {
            $linkedVentaQuery->where('codigoSeguimiento', $codigoSeguimiento);
        } elseif ($codigoOrden !== '') {
            $linkedVentaQuery->where('codigoOrden', $codigoOrden);
        } else {
            $linkedVentaQuery->latest('id');
        }

        $linkedVenta = $linkedVentaQuery->latest('id')->first();

        if (!$linkedVenta) {
            return;
        }

        $updates = [];

        if ($numeroFactura !== '' && blank($linkedVenta->numero_factura)) {
            $updates['numero_factura'] = $numeroFactura;
        }
        if ($cuf !== '' && blank($linkedVenta->cuf)) {
            $updates['cuf'] = $cuf;
        }
        if ($pdfUrl !== '' && blank($linkedVenta->url_pdf)) {
            $updates['url_pdf'] = $pdfUrl;
        }
        if ($xmlUrl !== '' && blank($linkedVenta->url_xml)) {
            $updates['url_xml'] = $xmlUrl;
        }
        if ($codigoSeguimiento !== '' && blank($linkedVenta->codigoSeguimiento)) {
            $updates['codigoSeguimiento'] = $codigoSeguimiento;
        }

        if ($updates === []) {
            return;
        }

        $updates['updated_at'] = now();
        DB::table('ventas')
            ->where('id', $linkedVenta->id)
            ->update($updates);
    }

    private function nullBlank(mixed $value): ?string
    {
        $clean = trim((string) $value);
        return $clean === '' ? null : $clean;
    }

    private function normalizeCarnet(mixed $value): ?string
    {
        $clean = strtoupper(trim((string) $value));
        if ($clean === '') {
            return null;
        }

        return preg_replace('/\s+/', '', $clean) ?: null;
    }

    private function identityColumnsForCart(array $v): array
    {
        $updates = [];
        if (Schema::hasColumn('facturacion_carts', 'origen_usuario_alias')) {
            $updates['origen_usuario_alias'] = $this->nullBlank($v['origen_usuario_alias'] ?? null);
        }
        if (Schema::hasColumn('facturacion_carts', 'origen_usuario_carnet')) {
            $updates['origen_usuario_carnet'] = $this->normalizeCarnet($v['origen_usuario_carnet'] ?? null);
        }

        return $updates;
    }

    private function buildPdfRows(Collection $carts): Collection
    {
        return $carts->flatMap(function ($cart) {
            $cart = is_array($cart) ? (object) $cart : $cart;
            $items = $this->normalizeItems(data_get($cart, 'items', []));
            $respuesta = (array) data_get($cart, 'respuesta_emision', []);
            $numeroFactura = trim((string) (
                data_get($respuesta, 'factura.nroFactura') ??
                data_get($respuesta, 'factura.numeroFactura') ??
                data_get($respuesta, 'consultaSefe.nroFactura') ??
                data_get($cart, 'id')
            ));

            return $items->map(function ($item) use ($cart, $numeroFactura) {
                $resumen = (array) data_get($item, 'resumen_origen', []);
                $fecha = data_get($cart, 'emitido_en') ?: data_get($cart, 'created_at');
                $origenTipo = trim((string) data_get($item, 'origen_tipo', ''));
                $nombreServicio = trim((string) data_get($item, 'nombre_servicio', ''));
                $titulo = trim((string) data_get($item, 'titulo', ''));
                $codigo = trim((string) data_get($item, 'codigo', ''));
                $itemId = (int) data_get($item, 'id', 0);
                $codigoPaquete = $this->resolveKardexPackageCode($item, $origenTipo, (int) data_get($item, 'origen_id', 0));
                $canalEmision = strtolower(trim((string) data_get($cart, 'canal_emision', 'factura_electronica')));
                if (!in_array($canalEmision, ['factura_electronica', 'qr', 'oficial'], true)) {
                    $canalEmision = 'factura_electronica';
                }
                $estadoEmision = strtoupper(trim((string) data_get($cart, 'estado_emision', 'NO_APLICA')));
                $esCuentaPorCobrar = (bool) data_get($cart, 'es_cuenta_por_cobrar', false);
                $contabilizaEnCaja = (bool) data_get($cart, 'contabiliza_en_caja', ($canalEmision !== 'qr' && $estadoEmision !== 'ANULADA'));
                $contabilizaEnCaja = $contabilizaEnCaja && $estadoEmision !== 'ANULADA';
                $emisionLabel = $esCuentaPorCobrar ? 'Cuenta por cobrar' : $this->labelCanalEmision($canalEmision);

                return [
                    'fecha' => $fecha ? date('d/m/Y', strtotime((string) $fecha)) : '-',
                    'origen' => trim((string) ($resumen['ciudad'] ?? $resumen['origen'] ?? $origenTipo)) ?: '-',
                    'tipo_envio' => $nombreServicio !== '' ? $nombreServicio : ($titulo !== '' ? $titulo : 'SIN SERVICIO'),
                    'codigo_item' => $codigoPaquete !== ''
                        ? $codigoPaquete
                        : trim((string) (($resumen['codigo'] ?? null) ?: $codigo ?: ('ITEM-' . $itemId))),
                    'peso' => (float) ($resumen['peso'] ?? 0),
                    'cantidad' => max(1, (int) data_get($item, 'cantidad', 1)),
                    'canal_emision' => $canalEmision,
                    'emision_label' => $emisionLabel,
                    'contabiliza_en_caja' => $contabilizaEnCaja,
                    'es_cuenta_por_cobrar' => $esCuentaPorCobrar,
                    'empresa_nombre' => trim((string) data_get($cart, 'empresa_nombre', '')),
                    'numero_factura' => $numeroFactura !== '' ? $numeroFactura : '-',
                    'importe_parcial' => round((float) data_get($item, 'monto_base', 0), 2),
                    'importe_general' => round((float) data_get($item, 'total_linea', 0), 2),
                ];
            });
        })->values();
    }

    private function resolveKardexPackageCode(mixed $item, string $origenTipo, int $origenId): string
    {
        $resumen = (array) data_get($item, 'resumen_origen', []);
        $candidates = [
            trim((string) data_get($item, 'codigo_paquete', '')),
            trim((string) ($resumen['codigo_paquete'] ?? '')),
            trim((string) data_get($item, 'codigo_detalle_enviado', '')),
            trim((string) ($resumen['codigo_detalle_enviado'] ?? '')),
        ];

        foreach ($candidates as $candidate) {
            $candidate = $this->extractPackageCodeFromServiceReference($candidate);
            if ($candidate !== '' && ! $this->isServiceReferenceCode($candidate) && ! $this->isInternalSaleReference($candidate)) {
                return $candidate;
            }
        }

        return $this->resolvePackageReferenceFromOrigin($origenTipo, $origenId);
    }

    private function extractPackageCodeFromServiceReference(string $reference): string
    {
        $reference = trim($reference);
        if (preg_match('/^SRVE-\d+\s*-\s*(.+)$/i', $reference, $matches)) {
            return trim($matches[1]);
        }

        return $reference;
    }

    private function isInternalSaleReference(string $reference): bool
    {
        return (bool) preg_match('/^(VFC|VQC|OFI)-/i', trim($reference));
    }

    private function labelCanalEmision(string $canalEmision): string
    {
        return match (strtolower(trim($canalEmision))) {
            'qr' => 'QR',
            'oficial' => 'Envio oficial',
            default => 'Factura electronica',
        };
    }

    private function emitLockKey(string $userId): string
    {
        return 'facturacion-cart-emitir:' . trim($userId);
    }

    private function withDraftRequestLock(Request $request, callable $operation): JsonResponse
    {
        $userId = (string) $request->validate(['origen_usuario_id' => 'required|string|max:60'])['origen_usuario_id'];

        return $this->withCartMutationLock($userId, $operation);
    }

    private function withCartMutationLock(string $userId, callable $operation): JsonResponse
    {
        $lock = Cache::lock($this->emitLockKey($userId), 30);
        if (!$lock->get()) {
            return response()->json(['ok' => false, 'message' => 'La caja está procesando otra operación. Consulta la orden antes de modificar el carrito.'], 409);
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    private function assertDraftEmissionEditable(?string $state): void
    {
        abort_if(in_array($state, self::LOCKED_EMISSIONS, true), 409,
            'La orden está en verificación fiscal. Consulta su estado antes de modificar el carrito.');
    }

    private function activeLinkedFiscalVentaForCart(int $cartId): ?object
    {
        if ($cartId <= 0) {
            return null;
        }

        return DB::table('ventas')
            ->whereRaw('cast(origen_venta_id as varchar) = cast(? as varchar)', [$cartId])
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->whereRaw("upper(coalesce(estado_sufe, '')) not in ('ANULADA','ANULADO','RECHAZADA')")
            ->where(function ($fiscal) {
                $fiscal->whereRaw("upper(coalesce(estado_sufe, '')) = 'PROCESADA'")
                    ->orWhereRaw("btrim(coalesce(cuf, '')) <> ''")
                    ->orWhereRaw("btrim(coalesce(numero_factura, '')) <> ''")
                    ->orWhereRaw("btrim(coalesce(\"codigoSeguimiento\", '')) <> ''");
            })
            ->orderByDesc('id')
            ->first([
                'id',
                'codigoOrden',
                'numero_factura',
                'cuf',
                'estado_sufe',
            ]);
    }

    private function shouldReusePendingQr(object $cart): bool
    {
        return $this->isQrOriginCart($cart)
            && strtolower(trim((string) ($cart->estado ?? ''))) === 'pendiente_pago'
            && strtolower(trim((string) ($cart->estado_pago ?? 'pendiente'))) === 'pendiente'
            && trim((string) ($cart->qr_transaction_id ?? '')) !== '';
    }

    private function isQrOriginCart(object $cart): bool
    {
        $canalEmision = strtolower(trim((string) ($cart->canal_emision ?? '')));
        $metodoPago = strtolower(trim((string) ($cart->metodo_pago ?? '')));
        $transactionId = trim((string) ($cart->qr_transaction_id ?? ''));

        return $canalEmision === 'qr' || $metodoPago === 'qr' || $transactionId !== '';
    }

    private function buildReusableQrResponse(object $cart): ?array
    {
        $response = $this->decode((string) ($cart->respuesta_emision ?? ''));
        $transactionId = trim((string) (
            $cart->qr_transaction_id
            ?? data_get($response, 'transaction_id')
            ?? data_get($response, 'payment_id')
            ?? data_get($response, 'items.0.id')
            ?? ''
        ));
        $imageData = trim((string) (
            data_get($response, 'image_data')
            ?? data_get($response, 'qr_url')
            ?? data_get($response, 'items.0.image_data')
            ?? data_get($response, 'items.0.qr_url')
            ?? ''
        ));

        if ($transactionId === '' && $imageData === '') {
            return null;
        }

        return array_merge($response, [
            'ok' => true,
            'estado' => 'NO_APLICA',
            'estado_pago' => 'pendiente',
            'payment_method' => strtoupper(trim((string) (
                $cart->qhantuy_payment_method
                ?? data_get($response, 'payment_method')
                ?? 'QRSIMPLE'
            ))),
            'payment_status' => (string) (
                data_get($response, 'payment_status')
                ?: data_get($response, 'items.0.payment_status')
                ?: 'holding'
            ),
            'transaction_id' => $transactionId !== '' ? $transactionId : (
                data_get($response, 'transaction_id')
                ?: data_get($response, 'items.0.id')
            ),
            'internal_code' => $this->normalizeBridgeCodigoOrden(
                trim((string) ($cart->codigo_orden ?? data_get($response, 'internal_code', ''))),
                'qr'
            ),
            'message' => strtoupper(trim((string) ($cart->qhantuy_payment_method ?? data_get($response, 'payment_method', 'QRSIMPLE')))) === 'T2P'
                ? 'Ya existe una solicitud de tarjeta pendiente para esta venta. Se reutiliza la orden vigente.'
                : 'Ya existe un QR pendiente para esta venta. Se reutiliza el código vigente.',
            'mensaje' => strtoupper(trim((string) ($cart->qhantuy_payment_method ?? data_get($response, 'payment_method', 'QRSIMPLE')))) === 'T2P'
                ? 'Ya existe una solicitud de tarjeta pendiente para esta venta. Se reutiliza la orden vigente.'
                : 'Ya existe un QR pendiente para esta venta. Se reutiliza el código vigente.',
        ]);
    }

    private function normalizeCarts(mixed $carts): Collection
    {
        return collect($carts)
            ->map(fn ($cart) => is_array($cart) ? (object) $cart : $cart)
            ->filter(fn ($cart) => is_object($cart))
            ->values();
    }

    private function normalizeItems(mixed $items): Collection
    {
        $rows = $items instanceof Collection
            ? $items
            : (is_array($items) ? collect($items) : collect());

        return $rows
            ->map(fn ($item) => is_array($item) ? (object) $item : $item)
            ->filter(fn ($item) => is_object($item))
            ->values();
    }
}




