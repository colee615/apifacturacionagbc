<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsServiceReports;
use App\Models\DetalleVenta;
use App\Models\Notificacione;
use App\Models\Venta;
use App\Support\SufeSectorUnoValidator;
use App\Support\FinancialSale;
use App\Support\FinancialReport;
use App\Support\VistaPreviaWord;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VentaController extends Controller
{
    use StreamsServiceReports;
    use \App\Http\Controllers\Concerns\FinancialReports;

    private const REPORT_ACTIVE_FISCAL_STATES = [
        'PROCESADA',
        'REGISTRADA_OFICIAL',
        'ANULACION_SOLICITADA',
        'ANULACION_OBSERVADA',
    ];

    private const REPORT_REVENUE_FISCAL_STATES = [
        'PROCESADA',
        'ANULACION_SOLICITADA',
        'ANULACION_OBSERVADA',
    ];

    private const REPORT_FINAL_ANNULLED_STATES = ['ANULADA', 'ANULADO'];

    private static ?bool $hasOrigenUsuarioAliasColumn = null;

    private static ?bool $hasOrigenUsuarioCarnetColumn = null;

    private static ?bool $hasOrigenUsuarioEmailColumn = null;

    private static ?bool $hasOrigenSucursalCodigoColumn = null;

    private static ?bool $hasVentaContratoPdfColumns = null;

    private static ?bool $hasVentaNotaFacturaColumns = null;

    private static ?bool $hasVentaMultaColumns = null;

    private static ?bool $hasCartOrigenUsuarioEmailColumn = null;

    private static ?bool $hasCartOrigenUsuarioAliasColumn = null;

    private static ?bool $hasCartOrigenUsuarioCarnetColumn = null;

    private static ?bool $hasCartOrigenSucursalCodigoColumn = null;

    private static ?bool $hasCartOrigenSucursalIdColumn = null;

    private static ?bool $hasFacturacionCartItemsTable = null;

    private static array $packageReferenceColumnCache = [];

    public function __construct(
        private readonly SufeSectorUnoValidator $sufeValidator
    ) {}

    private function reportLogContext(Request $request, array $extra = []): array
    {
        return array_merge([
            'route' => $request->path(),
            'method' => $request->method(),
            'query' => $request->query(),
            'user_id' => optional(Auth::guard('api')->user() ?? $request->user())->id,
        ], $extra);
    }

    private function reportStartedAt(): float
    {
        return microtime(true);
    }

    private function reportElapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function enrichCartItemPayload(array $payload, string $origenTipo = '', int $origenId = 0): array
    {
        $payload['resumen_origen'] = is_array($payload['resumen_origen'] ?? null) ? $payload['resumen_origen'] : [];
        if ($origenId > 0 && (int) ($payload['origen_id'] ?? 0) <= 0) {
            $payload['origen_id'] = $origenId;
        }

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
            if (! Str::endsWith($origenTipo, $origin['match'])) {
                continue;
            }

            return $this->findPackageReferenceInTable($origin['table'], $origenId, $origin['columns']);
        }

        return '';
    }

    private function findPackageReferenceInTable(string $table, int $id, array $columns): string
    {
        if (! Schema::hasTable($table)) {
            return '';
        }

        $cacheKey = $table.'|'.implode(',', $columns);
        if (! array_key_exists($cacheKey, self::$packageReferenceColumnCache)) {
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
        if (! $row) {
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

    private function ageticBaseUrl(): string
    {
        return rtrim(config('services.agetic.base_url', 'https://sefe.demo.agetic.gob.bo'), '/');
    }

    private function ageticClient()
    {
        $token = config('services.agetic.token');

        return Http::withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])
            ->withOptions([
                'force_ip_resolve' => 'v4',
            ])
            ->connectTimeout(20)
            ->timeout(60)
            // Reintenta solo si es problema de conexiÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â³n (timeouts, etc.)
            ->retry(3, 800, function ($exception) {
                return $exception instanceof ConnectionException;
            });
    }

    // =========================
    //  codigoOrden desde ID
    // =========================
    private function codigoOrdenFromId(int $id): string
    {
        return Venta::formatCodigoOrdenFromNumber($id);
    }

    private function loadVentaRelations(Venta $venta): Venta
    {
        return $venta->loadMissing(['detalleVentas']);
    }

    private function latestNotificationForVenta(Venta $venta): ?Notificacione
    {
        if (blank($venta->codigoSeguimiento) || Str::startsWith($venta->codigoSeguimiento, 'pendiente-')) {
            return null;
        }

        return Notificacione::where('codigo_seguimiento', $venta->codigoSeguimiento)
            ->latest('id')
            ->first();
    }

    private function latestEmissionNotificationForVenta(Venta $venta): ?Notificacione
    {
        if (blank($venta->codigoSeguimiento) || Str::startsWith($venta->codigoSeguimiento, 'pendiente-')) {
            return null;
        }

        return Notificacione::query()
            ->where('codigo_seguimiento', $venta->codigoSeguimiento)
            ->orderByDesc('id')
            ->get()
            ->first(function (Notificacione $notification): bool {
                $detalle = json_decode((string) $notification->detalle, true);

                return strtoupper(trim((string) data_get($detalle, 'tipoEmision'))) === 'EMISION';
            });
    }

    private function latestNotificationsMapFromSeguimientos(array $seguimientos, ?string $tipoEmision = null): array
    {
        $seguimientos = array_values(array_unique(array_filter(array_map(
            fn ($value) => trim((string) $value),
            $seguimientos
        ))));

        if ($seguimientos === []) {
            return [];
        }

        $map = [];
        $notificaciones = Notificacione::query()
            ->whereIn('codigo_seguimiento', $seguimientos)
            ->orderByDesc('id')
            ->get();

        foreach ($notificaciones as $notificacion) {
            $codigoSeguimiento = trim((string) $notificacion->codigo_seguimiento);
            if ($codigoSeguimiento === '' || array_key_exists($codigoSeguimiento, $map)) {
                continue;
            }

            if ($tipoEmision !== null) {
                $detalle = json_decode((string) $notificacion->detalle, true);
                if (strtoupper(trim((string) data_get($detalle, 'tipoEmision'))) !== strtoupper(trim($tipoEmision))) {
                    continue;
                }
            }

            $map[$codigoSeguimiento] = $notificacion;
        }

        return $map;
    }

    private function statusCatalog(string $channel, string $key): array
    {
        $catalog = (array) config("venta_statuses.{$channel}.{$key}", []);

        if ($catalog !== []) {
            return $catalog;
        }

        return [
            'label' => ucfirst(strtolower(str_replace('_', ' ', $key))),
            'normalized' => 'UNKNOWN',
            'group' => 'unknown',
            'ui_class' => 'desconocido',
            'help' => 'No hay informacion adicional del estado.',
        ];
    }

    private function makeStatusPayload(string $channel, string $key, array $overrides = []): array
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
        ], $this->statusCatalog($channel, $key), $overrides);
    }

    private function protocolStatusFromVentaNotification(
        Venta $venta,
        ?Notificacione $notification,
        ?Notificacione $emissionNotification = null
    ): array
    {
        $detalle = $notification ? json_decode((string) $notification->detalle, true) : [];
        $estadoSufe = strtoupper((string) ($venta->estado_sufe ?? ''));
        $estadoNotificacion = strtoupper(trim((string) ($notification->estado ?? '')));
        $tipoEmision = strtoupper(trim((string) data_get($detalle, 'tipoEmision')));
        $cuf = trim((string) (data_get($detalle, 'cuf') ?: ($venta->cuf ?? '')));

        if (in_array($estadoSufe, ['ANULADA', 'ANULADO'], true)) {
            return $this->makeStatusPayload('fiscal', 'ANULADA', [
                'can_consult' => true,
                'notification_state' => $notification?->estado,
                'tipoEmision' => $tipoEmision !== '' ? $tipoEmision : $venta->tipo_emision_sufe,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        if (blank($venta->codigoSeguimiento) || Str::startsWith((string) $venta->codigoSeguimiento, 'pendiente-')) {
            return $this->makeStatusPayload('fiscal', 'PENDIENTE', [
                'can_emit' => true,
                'can_massive' => true,
                'can_cafc' => true,
            ]);
        }

        if ($tipoEmision === 'ANULACION') {
            if ($estadoNotificacion === 'EXITO') {
                return $this->makeStatusPayload('fiscal', 'ANULADA', [
                    'can_consult' => true,
                    'notification_state' => $notification?->estado,
                    'tipoEmision' => 'ANULACION',
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }

            if (in_array($estadoNotificacion, ['OBSERVADO', 'RECHAZADA'], true)) {
                $emision = $emissionNotification ?? $this->latestEmissionNotificationForVenta($venta);

                if ($emision) {
                    return $this->protocolStatusFromVentaNotification($venta, $emision);
                }

                if (in_array($estadoSufe, ['PROCESADA', 'PROCESADO', 'ANULACION_OBSERVADA'], true) || $cuf !== '') {
                    return $this->makeStatusPayload('fiscal', 'PROCESADO', [
                        'can_consult' => true,
                        'can_annul' => $cuf !== '',
                        'notification_state' => $notification?->estado,
                        'tipoEmision' => 'EMISION',
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]);
                }
            }

            if (in_array($estadoNotificacion, ['CREADO', 'PENDIENTE'], true)) {
                return $this->makeStatusPayload('fiscal', 'ANULACION_SOLICITADA', [
                    'can_consult' => true,
                    'notification_state' => $notification?->estado,
                    'tipoEmision' => 'ANULACION',
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
        }

        if ($estadoSufe === 'ANULACION_SOLICITADA') {
            return $this->makeStatusPayload('fiscal', 'ANULACION_SOLICITADA', [
                'can_consult' => true,
                'notification_state' => $notification?->estado,
                'tipoEmision' => $venta->tipo_emision_sufe ?: 'ANULACION',
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        if (! $notification) {
            if ($estadoSufe === 'ANULADA') {
                return $this->makeStatusPayload('fiscal', 'ANULADA', [
                    'can_consult' => true,
                    'tipoEmision' => $venta->tipo_emision_sufe,
                    'cuf' => $venta->cuf,
                ]);
            }

            if ($estadoSufe === 'ANULACION_SOLICITADA') {
                return $this->makeStatusPayload('fiscal', 'ANULACION_SOLICITADA', [
                    'can_consult' => true,
                    'tipoEmision' => $venta->tipo_emision_sufe,
                    'cuf' => $venta->cuf,
                ]);
            }

            if ($estadoSufe === 'REGISTRADA_OFICIAL') {
                return $this->makeStatusPayload('fiscal', 'REGISTRADA_OFICIAL');
            }

            if ($estadoSufe === 'PROCESADA' || ! blank($venta->cuf)) {
                return $this->makeStatusPayload('fiscal', 'PROCESADO', [
                    'can_consult' => true,
                    'can_annul' => ! blank($venta->cuf),
                    'tipoEmision' => $venta->tipo_emision_sufe,
                    'cuf' => $venta->cuf,
                ]);
            }

            if ($estadoSufe === 'OBSERVADA') {
                return $this->makeStatusPayload('fiscal', 'OBSERVADO', [
                    'can_emit' => true,
                    'can_massive' => true,
                    'can_cafc' => true,
                    'can_consult' => true,
                    'tipoEmision' => $venta->tipo_emision_sufe,
                    'cuf' => $venta->cuf,
                ]);
            }

            if ($estadoSufe === 'CONTINGENCIA_CREADA') {
                return $this->makeStatusPayload('fiscal', 'CONTINGENCIA_CREADA', [
                    'can_consult' => true,
                    'tipoEmision' => $venta->tipo_emision_sufe,
                    'cuf' => $venta->cuf,
                ]);
            }

            if ($estadoSufe === 'RECEPCIONADA' || $estadoSufe === '') {
                return $this->makeStatusPayload('fiscal', 'RECEPCIONADA', [
                    'can_consult' => true,
                    'tipoEmision' => $venta->tipo_emision_sufe,
                    'cuf' => $venta->cuf,
                ]);
            }

            return $this->makeStatusPayload('fiscal', 'PENDIENTE_CONFIRMACION', [
                'can_consult' => true,
                'tipoEmision' => $venta->tipo_emision_sufe,
                'cuf' => $venta->cuf,
            ]);
        }

        $estado = $notification->estado;
        $tipoEmision = data_get($detalle, 'tipoEmision');
        $cuf = data_get($detalle, 'cuf');

        if ($estado === 'EXITO') {
            return $this->makeStatusPayload('fiscal', 'PROCESADO', [
                'can_consult' => true,
                'can_annul' => ! blank($cuf),
                'notification_state' => $estado,
                'tipoEmision' => $tipoEmision,
                'cuf' => $cuf,
            ]);
        }

        if ($estado === 'OBSERVADO') {
            return $this->makeStatusPayload('fiscal', 'OBSERVADO', [
                'can_emit' => true,
                'can_massive' => true,
                'can_cafc' => true,
                'can_consult' => true,
                'notification_state' => $estado,
                'tipoEmision' => $tipoEmision,
                'cuf' => $cuf,
            ]);
        }

        if ($estado === 'CREADO') {
            return $this->makeStatusPayload('fiscal', 'CONTINGENCIA_CREADA', [
                'can_consult' => true,
                'notification_state' => $estado,
                'tipoEmision' => $tipoEmision,
                'cuf' => $cuf,
            ]);
        }

        return $this->makeStatusPayload('fiscal', 'DESCONOCIDO', [
            'can_consult' => true,
            'notification_state' => $estado,
            'tipoEmision' => $tipoEmision,
            'cuf' => $cuf,
        ]);
    }

    private function protocolStatusForVenta(Venta $venta): array
    {
        $notification = $this->latestNotificationForVenta($venta);
        $detalle = $notification ? json_decode((string) $notification->detalle, true) : [];
        $tipoEmision = strtoupper(trim((string) data_get($detalle, 'tipoEmision')));
        $emissionNotification = $tipoEmision === 'ANULACION'
            ? $this->latestEmissionNotificationForVenta($venta)
            : null;

        return $this->protocolStatusFromVentaNotification($venta, $notification, $emissionNotification);
    }

    private function buildAnulacionAuditData($currentUser, array $guard, array $requestData): array
    {
        $allowedBy = (string) ($guard['allowed_by'] ?? 'NONE');
        $authorizedUserId = null;
        $authorizedEmail = null;

        if ($allowedBy === 'SUPERVISOR_UNLOCK') {
            $authorizedUserId = data_get($guard, 'user_unlock.authorized_by_user_id');
            $authorizedEmail = data_get($guard, 'user_unlock.authorized_by_email');
        } elseif ($allowedBy === 'GLOBAL_SWITCH') {
            $authorizedUserId = data_get($guard, 'global.enabled_by_user_id');
            $authorizedEmail = data_get($guard, 'global.enabled_by_email');
        } elseif ($allowedBy === 'ROL_SUPERIOR' && $currentUser) {
            $authorizedUserId = $currentUser->id ?? null;
            $authorizedEmail = $currentUser->email ?? null;
        }

        return [
            'anulada_at' => now(),
            'anulada_por_user_id' => $currentUser->id ?? null,
            'anulada_por_nombre' => trim((string) data_get($currentUser, 'nombre', data_get($currentUser, 'name', data_get($currentUser, 'email', '')))) ?: null,
            'anulada_por_email' => trim((string) ($currentUser->email ?? '')) ?: null,
            'anulacion_motivo' => trim((string) ($requestData['motivo'] ?? '')) ?: null,
            'anulacion_tipo' => isset($requestData['tipoAnulacion']) ? ('TIPO '.(string) $requestData['tipoAnulacion']) : null,
            'anulacion_autorizada_por_user_id' => $authorizedUserId,
            'anulacion_autorizada_por_email' => $authorizedEmail,
        ];
    }

    private function storeAnulacionRespaldo(Request $request, string $cuf): array
    {
        return [];
    }

    private function anulacionRespaldoUrl(?string $path): ?string
    {
        $cleanPath = trim((string) $path);
        if ($cleanPath === '') {
            return null;
        }

        return url(str_replace('\\', '/', ltrim($cleanPath, '/')));
    }

    private function hasVentaContratoPdfColumns(): bool
    {
        if (self::$hasVentaContratoPdfColumns !== null) {
            return self::$hasVentaContratoPdfColumns;
        }

        self::$hasVentaContratoPdfColumns = Schema::hasTable('ventas')
            && Schema::hasColumn('ventas', 'contrato_pdf_path')
            && Schema::hasColumn('ventas', 'contrato_pdf_nombre')
            && Schema::hasColumn('ventas', 'contrato_pdf_mime')
            && Schema::hasColumn('ventas', 'contrato_pdf_size');

        return self::$hasVentaContratoPdfColumns;
    }

    private function contratoPdfUrl(?string $path): ?string
    {
        $cleanPath = trim((string) $path);
        if ($cleanPath === '') {
            return null;
        }

        return url(str_replace('\\', '/', ltrim($cleanPath, '/')));
    }

    private function contratoPdfPayloadForVenta(Venta $venta): ?array
    {
        if (! $this->hasVentaContratoPdfColumns()) {
            return null;
        }

        $path = trim((string) ($venta->contrato_pdf_path ?? ''));
        if ($path === '') {
            return null;
        }

        return [
            'path' => $path,
            'url' => $this->contratoPdfUrl($path),
            'nombre' => $venta->contrato_pdf_nombre,
            'mime' => $venta->contrato_pdf_mime,
            'size' => isset($venta->contrato_pdf_size) ? (int) $venta->contrato_pdf_size : null,
            'subidoAt' => $venta->contrato_pdf_subido_at,
            'subidoPorUserId' => $venta->contrato_pdf_subido_por_user_id,
            'subidoPorNombre' => $venta->contrato_pdf_subido_por_nombre,
            'subidoPorEmail' => $venta->contrato_pdf_subido_por_email,
        ];
    }

    private function hasVentaNotaFacturaColumns(): bool
    {
        if (self::$hasVentaNotaFacturaColumns !== null) {
            return self::$hasVentaNotaFacturaColumns;
        }

        $requiredColumns = [
            'nota_factura_numero', 'nota_factura_pdf_path', 'nota_factura_pdf_nombre', 'nota_factura_pdf_mime',
            'nota_factura_pdf_size', 'nota_factura_importe', 'nota_factura_fecha',
            'nota_factura_subido_at', 'nota_factura_subido_por_user_id',
            'nota_factura_subido_por_nombre', 'nota_factura_subido_por_email',
        ];
        self::$hasVentaNotaFacturaColumns = Schema::hasTable('ventas')
            && collect($requiredColumns)->every(fn ($column) => Schema::hasColumn('ventas', $column));

        return self::$hasVentaNotaFacturaColumns;
    }

    private function notaFacturaUrl(?string $path): ?string
    {
        $cleanPath = trim((string) $path);
        if ($cleanPath === '') {
            return null;
        }

        return url(str_replace('\\', '/', ltrim($cleanPath, '/')));
    }

    private function serviciosContratoClienteKey(?string $razonSocial): string
    {
        $normalized = Str::ascii(mb_strtolower($this->normalizeServiceReportDescription((string) $razonSocial)));
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized) ?? '';
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? '');

        return hash('sha256', $normalized);
    }

    private function retencionesServiciosContratoParaClientes(array $clientes): array
    {
        if (! Schema::hasTable('servicios_contrato_clientes')) {
            return [];
        }

        $keys = collect($clientes)
            ->map(fn ($cliente) => $this->serviciosContratoClienteKey($cliente['razonSocial'] ?? ''))
            ->unique()
            ->values();
        if ($keys->isEmpty()) {
            return [];
        }

        return DB::table('servicios_contrato_clientes')
            ->whereIn('cliente_key', $keys->all())
            ->get(['cliente_key', 'retencion_porcentaje'])
            ->mapWithKeys(fn ($row) => [$row->cliente_key => (float) $row->retencion_porcentaje])
            ->all();
    }

    private function retencionServiciosContratoPorcentaje(?string $razonSocial): float
    {
        if (! Schema::hasTable('servicios_contrato_clientes')) {
            return 0.0;
        }

        return round((float) DB::table('servicios_contrato_clientes')
            ->where('cliente_key', $this->serviciosContratoClienteKey($razonSocial))
            ->value('retencion_porcentaje'), 4);
    }

    private function notasCobranzaGuardadas(Venta $venta): array
    {
        if (is_array($venta->notas_cobranza)) {
            return $venta->notas_cobranza;
        }

        $notaAnterior = $this->notaCobranzaAnterior($venta);

        return $notaAnterior === null ? [] : [$notaAnterior];
    }

    private function notasCobranzaActivas(array $notas): array
    {
        return array_values(array_filter($notas, static fn (array $nota) => empty($nota['eliminadaAt'])));
    }

    private function notaCobranzaAnterior(Venta $venta): ?array
    {
        if (! $this->hasVentaNotaFacturaColumns()) {
            return null;
        }

        $documentos = $this->documentosNotaCobranzaAnterior($venta);
        if (! $documentos && $venta->nota_factura_numero === null
            && $venta->nota_factura_fecha === null && $venta->nota_factura_importe === null) {
            return null;
        }

        return [
            'id' => 'anterior',
            'numero' => $venta->nota_factura_numero,
            'fecha' => $venta->nota_factura_fecha,
            'importe' => isset($venta->nota_factura_importe) ? (float) $venta->nota_factura_importe : null,
            'multaImporte' => isset($venta->multa_importe) ? (float) $venta->multa_importe : null,
            'documentos' => $documentos,
            'subidoAt' => $venta->nota_factura_subido_at,
            'subidoPorUserId' => $venta->nota_factura_subido_por_user_id,
            'subidoPorNombre' => $venta->nota_factura_subido_por_nombre,
            'subidoPorEmail' => $venta->nota_factura_subido_por_email,
        ];
    }

    private function notasCobranzaPayload(Venta $venta, array $notas): array
    {
        $importeFactura = round((float) $venta->total, 2);

        return array_map(function (array $nota) use ($importeFactura): array {
            $nota['documentos'] = array_map(fn (array $documento): array => $documento + [
                'url' => $this->notaFacturaUrl($documento['path']),
            ], $nota['documentos']);
            $principal = $nota['documentos'][0] ?? [];
            $diferencia = $nota['importe'] === null ? null : round($nota['importe'] - $importeFactura, 2);

            return $nota + [
                'path' => $principal['path'] ?? null,
                'url' => $principal['url'] ?? null,
                'nombre' => $principal['nombre'] ?? null,
                'mime' => $principal['mime'] ?? null,
                'size' => $principal['size'] ?? null,
                'fechaLimitePago' => $nota['fecha'] ? Carbon::parse($nota['fecha'])->addDays(30)->toDateString() : null,
                'importeFactura' => $importeFactura,
                'diferencia' => $diferencia,
                'coincide' => $diferencia !== null && abs($diferencia) <= 0.01,
            ];
        }, $notas);
    }

    private function documentosNotaCobranzaAnterior(Venta $venta): array
    {
        $raw = $venta->getAttributes()['nota_factura_documentos'] ?? null;
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        $documentos = [];

        foreach (is_array($decoded) ? $decoded : [] as $documento) {
            if (! is_array($documento)) {
                continue;
            }

            $path = trim((string) ($documento['path'] ?? ''));
            if ($path === '') {
                continue;
            }

            $documentos[] = [
                'path' => $path,
                'nombre' => $documento['nombre'] ?? null,
                'mime' => $documento['mime'] ?? null,
                'size' => isset($documento['size']) ? (int) $documento['size'] : null,
                'subidoAt' => $documento['subidoAt'] ?? null,
            ];
        }

        // Include notes uploaded before multiple-document support was added.
        $legacyPath = trim((string) ($venta->nota_factura_pdf_path ?? ''));
        $legacyExists = $legacyPath !== '' && collect($documentos)->contains('path', $legacyPath);
        if ($legacyPath !== '' && ! $legacyExists) {
            array_unshift($documentos, [
                'path' => $legacyPath,
                'nombre' => $venta->nota_factura_pdf_nombre,
                'mime' => $venta->nota_factura_pdf_mime,
                'size' => isset($venta->nota_factura_pdf_size) ? (int) $venta->nota_factura_pdf_size : null,
                'subidoAt' => $venta->nota_factura_subido_at,
            ]);
        }

        return $documentos;
    }

    private function hasVentaMultaColumns(): bool
    {
        if (self::$hasVentaMultaColumns !== null) {
            return self::$hasVentaMultaColumns;
        }

        $requiredColumns = [
            'multa_documento_path', 'multa_documento_nombre', 'multa_documento_mime',
            'multa_documento_size', 'multa_numero', 'multa_importe', 'multa_fecha',
            'multa_subido_at', 'multa_subido_por_user_id', 'multa_subido_por_nombre',
            'multa_subido_por_email',
        ];
        self::$hasVentaMultaColumns = Schema::hasTable('ventas')
            && collect($requiredColumns)->every(fn ($column) => Schema::hasColumn('ventas', $column));

        return self::$hasVentaMultaColumns;
    }

    private function importeMultasContrato(Venta $venta, array $notas): ?float
    {
        $multas = array_filter(array_column($notas, 'multaImporte'), static fn ($importe) => $importe !== null);

        // Una multa histórica que se registró sin nota sigue perteneciendo a la factura.
        if ($venta->multa_importe !== null && $this->notaCobranzaAnterior($venta) === null) {
            $multas[] = (float) $venta->multa_importe;
        }

        return $multas ? round(array_sum($multas), 2) : null;
    }

    private function multaFacturaPayloadForVenta(Venta $venta, array $notas): ?array
    {
        $importe = $this->importeMultasContrato($venta, $notas);
        if (! $this->hasVentaMultaColumns()) {
            return $importe === null ? null : ['importe' => $importe];
        }

        $path = trim((string) ($venta->multa_documento_path ?? ''));
        $hasFineDetails = trim((string) ($venta->multa_numero ?? '')) !== ''
            || $importe !== null
            || $venta->multa_fecha !== null;
        if ($path === '' && ! $hasFineDetails) {
            return null;
        }

        return [
            'numero' => $venta->multa_numero,
            'path' => $path,
            'url' => $this->notaFacturaUrl($path),
            'nombre' => $venta->multa_documento_nombre,
            'mime' => $venta->multa_documento_mime,
            'size' => isset($venta->multa_documento_size) ? (int) $venta->multa_documento_size : null,
            'importe' => $importe,
            'fecha' => $venta->multa_fecha,
            'subidoAt' => $venta->multa_subido_at,
            'subidoPorUserId' => $venta->multa_subido_por_user_id,
            'subidoPorNombre' => $venta->multa_subido_por_nombre,
            'subidoPorEmail' => $venta->multa_subido_por_email,
        ];
    }

    private function isContractVenta(Venta $venta): bool
    {
        if (mb_strtolower(trim((string) ($venta->canal_operativo ?? ''))) === 'contrato') {
            return true;
        }

        $venta->loadMissing('detalleVentas');

        if ($venta->detalleVentas->contains(fn ($detalle) => $this->isContractServiceDescription((string) ($detalle->descripcion ?? '')))) {
            return true;
        }

        $cartId = (int) ($venta->origen_venta_id ?? 0);
        if ($cartId > 0 && Schema::hasTable('facturacion_cart_items')) {
            $columns = array_values(array_filter([
                Schema::hasColumn('facturacion_cart_items', 'nombre_servicio') ? 'nombre_servicio' : null,
                Schema::hasColumn('facturacion_cart_items', 'titulo') ? 'titulo' : null,
            ]));

            if ($columns === []) {
                return false;
            }

            return DB::table('facturacion_cart_items')
                ->where('cart_id', $cartId)
                ->get($columns)
                ->contains(function ($item) {
                    return $this->isContractServiceDescription((string) ($item->nombre_servicio ?? ''))
                        || $this->isContractServiceDescription((string) ($item->titulo ?? ''));
                });
        }

        return false;
    }

    private function isEcaVenta(Venta $venta): bool
    {
        $venta->loadMissing('detalleVentas');

        if ($venta->detalleVentas->contains(fn ($detalle) => $this->isEcaServiceDescription((string) ($detalle->descripcion ?? '')))) {
            return true;
        }

        $cartId = (int) ($venta->origen_venta_id ?? 0);
        if ($cartId <= 0 || ! Schema::hasTable('facturacion_cart_items')) {
            return false;
        }

        $columns = array_values(array_filter([
            Schema::hasColumn('facturacion_cart_items', 'nombre_servicio') ? 'nombre_servicio' : null,
            Schema::hasColumn('facturacion_cart_items', 'titulo') ? 'titulo' : null,
            Schema::hasColumn('facturacion_cart_items', 'resumen_origen') ? 'resumen_origen' : null,
        ]));
        if ($columns === []) {
            return false;
        }

        return DB::table('facturacion_cart_items')
            ->where('cart_id', $cartId)
            ->get($columns)
            ->contains(function ($item): bool {
                $resumen = $item->resumen_origen ?? null;
                if (is_string($resumen)) {
                    $resumen = json_decode($resumen, true);
                }
                $descripcionResumen = is_array($resumen) ? (string) data_get($resumen, 'descripcion_servicio', '') : '';

                return $this->isEcaServiceDescription((string) ($item->nombre_servicio ?? ''))
                    || $this->isEcaServiceDescription((string) ($item->titulo ?? ''))
                    || $this->isEcaServiceDescription($descripcionResumen);
            });
    }

    private function isServicioContratoOEcaVenta(Venta $venta): bool
    {
        return $this->isContractVenta($venta) || $this->isEcaVenta($venta);
    }

    private function anulacionPayloadForVenta(Venta $venta): array
    {
        return [
            'anuladaAt' => $venta->anulada_at,
            'anuladaPorUserId' => $venta->anulada_por_user_id,
            'anuladaPorNombre' => $venta->anulada_por_nombre,
            'anuladaPorEmail' => $venta->anulada_por_email,
            'motivo' => $venta->anulacion_motivo,
            'tipo' => $venta->anulacion_tipo,
            'autorizadaPorUserId' => $venta->anulacion_autorizada_por_user_id,
            'autorizadaPorEmail' => $venta->anulacion_autorizada_por_email,
            'respaldoPath' => $venta->anulacion_respaldo_path,
            'respaldoNombre' => $venta->anulacion_respaldo_nombre,
            'respaldoMime' => $venta->anulacion_respaldo_mime,
            'respaldoSize' => $venta->anulacion_respaldo_size,
            'respaldoUrl' => $this->anulacionRespaldoUrl($venta->anulacion_respaldo_path),
            'numeroFactura' => $venta->numero_factura,
            'codigoOrden' => $venta->codigoOrden,
            'cuf' => $venta->cuf,
        ];
    }

    private function persistAnulacionAuditForVenta(?Venta $venta, array $auditData, ?string $message = null): void
    {
        if (! $venta) {
            return;
        }

        $estadoSufe = strtoupper(trim((string) ($venta->estado_sufe ?? '')));
        $ventaUpdates = array_filter([
            'motivo' => $auditData['anulacion_motivo'] ?? null,
            'updated_at' => now(),
        ] + $auditData, fn ($value, $key) => $value !== null || $key === 'updated_at', ARRAY_FILTER_USE_BOTH);

        if ($message !== null && trim($message) !== '') {
            $ventaUpdates['observacion_sufe'] = trim($message);
        }

        DB::table('ventas')
            ->where('id', (int) $venta->id)
            ->update($ventaUpdates);

        if (
            ! Schema::hasTable('facturacion_carts')
            || ! in_array((string) ($venta->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true)
            || (int) ($venta->origen_venta_id ?? 0) <= 0
        ) {
            return;
        }

        $cartRow = DB::table('facturacion_carts')
            ->where('id', (int) $venta->origen_venta_id)
            ->first([
                'id',
                'metodo_pago',
                'estado_pago',
                'qr_transaction_id',
            ]);
        $isPaidQrCart = $cartRow
            && strtolower(trim((string) ($cartRow->metodo_pago ?? ''))) === 'qr'
            && strtolower(trim((string) ($cartRow->estado_pago ?? 'pendiente'))) === 'pagado'
            && trim((string) ($cartRow->qr_transaction_id ?? '')) !== '';

        $cartUpdates = array_filter([
            'updated_at' => now(),
        ] + $auditData, fn ($value, $key) => $value !== null || $key === 'updated_at', ARRAY_FILTER_USE_BOTH);

        if ($message !== null && trim($message) !== '') {
            $cartUpdates['mensaje_emision'] = trim($message);
        }

        if ($estadoSufe === 'ANULADA') {
            if ($isPaidQrCart) {
                $cartUpdates['estado'] = 'emitido';
                $cartUpdates['estado_emision'] = 'NO_APLICA';
                $cartUpdates['codigo_seguimiento'] = null;
                $cartUpdates['codigo_seguimiento_fiscal'] = null;
            } else {
                $cartUpdates['estado'] = 'descartado';
                $cartUpdates['estado_emision'] = 'ANULADA';
            }
        } elseif (in_array($estadoSufe, ['ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true)) {
            $cartUpdates['estado_emision'] = $estadoSufe;
        }

        DB::table('facturacion_carts')
            ->where('id', (int) $venta->origen_venta_id)
            ->update($cartUpdates);
    }

    private function syncVentaFromConsulta(string $codigoSeguimiento, array $payload): void
    {
        $estadoConsulta = strtoupper((string) ($payload['estado'] ?? ''));

        $estadoSufe = match ($estadoConsulta) {
            'PROCESADO' => 'PROCESADA',
            'OBSERVADO' => 'OBSERVADA',
            'ANULADO' => 'ANULADA',
            'PENDIENTE' => 'RECEPCIONADA',
            default => null,
        };

        $update = array_filter([
            'estado_sufe' => $estadoSufe,
            'cuf' => $payload['cuf'] ?? null,
            'observacion_sufe' => $payload['observacion'] ?? null,
            'updated_at' => now(),
        ], function ($value, $key) {
            if ($key === 'updated_at') {
                return true;
            }

            return $value !== null;
        }, ARRAY_FILTER_USE_BOTH);

        if (! empty($update)) {
            Venta::query()
                ->where('codigoSeguimiento', $codigoSeguimiento)
                ->update($update);
        }
    }

    private function detalleVentaPayload(DetalleVenta $detalleVenta): array
    {
        return [
            'actividadEconomica' => $detalleVenta->actividadEconomica,
            'codigoSin' => $detalleVenta->codigoSin,
            'codigo' => $detalleVenta->codigo,
            'descripcion' => $detalleVenta->descripcion,
            'precioUnitario' => (float) $detalleVenta->precio,
            'cantidad' => (float) $detalleVenta->cantidad,
            'unidadMedida' => (int) $detalleVenta->unidadMedida,
        ];
    }

    private function normalizeFacturacionCartCodigoOrden(object $cart): string
    {
        $codigoOrden = trim((string) ($cart->codigo_orden ?? ''));
        if ($codigoOrden === '') {
            return '';
        }

        $canalEmision = strtolower(trim((string) ($cart->canal_emision ?? 'factura_electronica')));
        if (! in_array($canalEmision, ['factura_electronica', 'qr'], true)) {
            $canalEmision = strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'qr' ? 'qr' : 'factura_electronica';
        }

        if (preg_match('/^(?:qv|fvc|vfc)-(\d+)$/i', $codigoOrden, $matches)) {
            return Venta::formatCodigoOrdenFromNumberWithPrefix(
                (int) $matches[1],
                $canalEmision === 'qr' ? Venta::CODIGO_ORDEN_QR_PREFIX : Venta::CODIGO_ORDEN_PREFIX
            );
        }

        if (preg_match('/^(?:fqc|vqc)-(\d+)$/i', $codigoOrden, $matches)) {
            return Venta::formatCodigoOrdenFromNumberWithPrefix((int) $matches[1], Venta::CODIGO_ORDEN_QR_PREFIX);
        }

        return $codigoOrden;
    }

    private function individualPayloadFromVenta(Venta $venta, ?string $codigoOrden = null): array
    {
        $venta = $this->loadVentaRelations($venta);

        return [
            'codigoOrden' => $codigoOrden ?: $venta->codigoOrden,
            'codigoSucursal' => (int) $venta->codigoSucursal,
            'puntoVenta' => (int) $venta->puntoVenta,
            'documentoSector' => (int) $venta->documentoSector,
            'municipio' => $venta->municipio,
            'departamento' => $venta->departamento,
            'telefono' => $venta->telefono,
            'razonSocial' => $venta->razonSocial,
            'documentoIdentidad' => $venta->documentoIdentidad,
            'tipoDocumentoIdentidad' => (int) $venta->tipoDocumentoIdentidad,
            'complemento' => $venta->complemento,
            'correo' => $venta->correo,
            'codigoCliente' => $venta->codigoCliente,
            'metodoPago' => (int) $venta->metodoPago,
            'montoTotal' => (float) $venta->total,
            'montoDescuentoAdicional' => (float) $venta->monto_descuento_adicional,
            'formatoFactura' => $venta->formatoFactura,
            'detalle' => $venta->detalleVentas->map(fn ($detalleVenta) => $this->detalleVentaPayload($detalleVenta))->values()->all(),
        ];
    }

    private function massiveItemFromVenta(Venta $venta, ?string $codigoOrden = null): array
    {
        $payload = $this->individualPayloadFromVenta($venta, $codigoOrden);
        $payload['fechaEmision'] = optional($venta->created_at)->format('Y-m-d H:i:s');
        unset($payload['codigoSucursal'], $payload['puntoVenta'], $payload['documentoSector']);

        return $payload;
    }

    private function cafcItemFromVenta(Venta $venta, int $nroFactura, ?string $codigoOrden = null): array
    {
        $payload = $this->individualPayloadFromVenta($venta, $codigoOrden);
        $payload['nroFactura'] = $nroFactura;
        $payload['fechaEmision'] = optional($venta->created_at)->format('Y-m-d');
        unset($payload['codigoSucursal'], $payload['puntoVenta'], $payload['documentoSector']);

        return $payload;
    }

    private function ventasFromIds(array $ventaIds)
    {
        $ventas = Venta::whereIn('id', $ventaIds)
            ->where('estado', 1)
            ->with(['detalleVentas'])
            ->get()
            ->keyBy('id');

        if ($ventas->count() !== count(array_unique($ventaIds))) {
            throw ValidationException::withMessages([
                'venta_ids' => ['Una o mÃƒÆ’Ã‚Â¡s ventas no existen o no estÃƒÆ’Ã‚Â¡n disponibles.'],
            ]);
        }

        return collect($ventaIds)->map(fn ($id) => $ventas[(int) $id])->values();
    }

    private function assertSameOperationalContext($ventas): void
    {
        $first = $ventas->first();
        foreach ($ventas as $venta) {
            if (
                (int) $venta->codigoSucursal !== (int) $first->codigoSucursal ||
                (int) $venta->puntoVenta !== (int) $first->puntoVenta ||
                (int) $venta->documentoSector !== (int) $first->documentoSector
            ) {
                throw ValidationException::withMessages([
                    'venta_ids' => ['Todas las ventas seleccionadas deben pertenecer a la misma sucursal, punto de venta y documento sector.'],
                ]);
            }
        }
    }

    private function canOperateVenta(Venta $venta): bool
    {
        $status = $this->protocolStatusForVenta($venta);

        return $status['can_emit'] || $status['can_massive'] || $status['can_cafc'];
    }

    private function operationRow(Venta $venta): array
    {
        $venta = $this->loadVentaRelations($venta);
        $status = $this->protocolStatusForVenta($venta);
        $isOficial = strtoupper((string) ($venta->estado_sufe ?? '')) === 'REGISTRADA_OFICIAL';

        return [
            'id' => $venta->id,
            'codigoOrden' => $venta->codigoOrden,
            'codigoSeguimiento' => $venta->codigoSeguimiento,
            'fecha' => optional($venta->created_at)->format('Y-m-d H:i:s'),
            'cliente' => [
                'id' => null,
                'razonSocial' => $venta->razonSocial,
                'documentoIdentidad' => $isOficial ? null : $venta->documentoIdentidad,
                'codigoCliente' => $venta->codigoCliente,
            ],
            'total' => (float) $venta->total,
            'codigoSucursal' => (int) $venta->codigoSucursal,
            'puntoVenta' => (int) $venta->puntoVenta,
            'documentoSector' => (int) $venta->documentoSector,
            'status' => $status,
            'detalle' => $venta->detalleVentas->map(function ($detalleVenta) {
                return [
                    'codigo' => $detalleVenta->codigo,
                    'descripcion' => $detalleVenta->descripcion,
                    'cantidad' => (float) $detalleVenta->cantidad,
                    'precio' => (float) $detalleVenta->precio,
                ];
            })->values()->all(),
        ];
    }

    private function validateVentaReportFilters(Request $request): array
    {
        return $request->validate([
            'fechaInicio' => ['nullable', 'date_format:Y-m-d'],
            'fechaFin' => ['nullable', 'date_format:Y-m-d'],
            'mes' => ['nullable', 'integer', 'min:1', 'max:12'],
            'anio' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'origen_usuario_id' => ['nullable', 'string', 'max:100'],
            'origen_usuario_email' => ['nullable', 'string', 'max:120'],
            'origen_usuario_alias' => ['nullable', 'string', 'max:80'],
            'origen_usuario_carnet' => ['nullable', 'string', 'max:40'],
            'origen_sucursal_id' => ['nullable', 'string', 'max:100'],
            'origen_venta_id' => ['nullable', 'string', 'max:100'],
            'origen_venta_tipo' => ['nullable', 'string', 'max:100'],
            'codigoSucursal' => ['nullable', 'integer', 'min:0'],
            'puntoVenta' => ['nullable', 'integer', 'min:0'],
            'estado_sufe' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:500'],
            'pagina' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'servicios' => ['sometimes', 'array', 'max:200'],
            'servicios.*' => ['string', 'distinct', 'max:180'],
            'excluirGruposConteo' => ['sometimes', 'array', 'max:2'],
            'excluirGruposConteo.*' => ['string', 'distinct', 'in:contratos,eca_internacional'],
            'incluirGruposConteo' => ['sometimes', 'array', 'max:2'],
            'incluirGruposConteo.*' => ['string', 'distinct', 'in:contratos,eca_internacional'],
            'excluirUsuariosConteo' => ['sometimes', 'array', 'max:200'],
            'excluirUsuariosConteo.*' => ['string', 'distinct', 'max:120'],
            'regionalConteo' => ['nullable', 'string', 'max:120'],
            'incluirDetalleAnuladas' => ['sometimes', 'boolean'],
            'regionalDetalle' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function normalizeCarnet(?string $value): ?string
    {
        $clean = strtoupper(trim((string) $value));
        if ($clean === '') {
            return null;
        }

        return preg_replace('/\s+/', '', $clean) ?: null;
    }

    private function resolveIdentityFilters(Request $request, array $filters): array
    {
        $filters = $this->normalizeVentaReportPeriodFilters($filters);
        $usuario = Auth::guard('api')->user() ?? $request->user();
        $canViewGlobalReports = $this->isAnulacionSupervisor($usuario);

        if ($canViewGlobalReports) {
            $filters['origen_usuario_email'] = strtolower(trim((string) ($filters['origen_usuario_email'] ?? ''))) ?: null;
            $filters['origen_usuario_alias'] = strtolower(trim((string) ($filters['origen_usuario_alias'] ?? ''))) ?: null;
            $filters['origen_usuario_carnet'] = $this->normalizeCarnet($filters['origen_usuario_carnet'] ?? null);

            return $filters;
        }

        if (! $usuario) {
            return $filters;
        }

        $filters['origen_usuario_email'] = strtolower(trim((string) ($usuario->email ?? ''))) ?: null;
        $filters['origen_usuario_alias'] = strtolower(trim((string) ($usuario->alias ?? ''))) ?: null;
        $filters['origen_usuario_carnet'] = $this->normalizeCarnet((string) ($usuario->numero_carnet ?? ''));

        return $filters;
    }

    private function normalizeVentaReportPeriodFilters(array $filters): array
    {
        $hasExplicitDates = ! empty($filters['fechaInicio']) || ! empty($filters['fechaFin']);
        $month = isset($filters['mes']) ? (int) $filters['mes'] : 0;
        $year = isset($filters['anio']) ? (int) $filters['anio'] : 0;

        if ($hasExplicitDates) {
            return $filters;
        }

        if ($month > 0) {
            $resolvedYear = $year > 0 ? $year : (int) now()->format('Y');
            $start = Carbon::create($resolvedYear, $month, 1)->startOfMonth();
            $end = (clone $start)->endOfMonth();
            $filters['anio'] = $resolvedYear;
            $filters['fechaInicio'] = $start->format('Y-m-d');
            $filters['fechaFin'] = $end->format('Y-m-d');

            return $filters;
        }

        if ($year > 0) {
            $start = Carbon::create($year, 1, 1)->startOfYear();
            $end = (clone $start)->endOfYear();
            $filters['fechaInicio'] = $start->format('Y-m-d');
            $filters['fechaFin'] = $end->format('Y-m-d');
        }

        return $filters;
    }

    private function buildVentaReportQuery(array $filters)
    {
        $query = Venta::query();

        return $this->applyVentaFilters($query, $filters);
    }

    private function applySettledVentaFilters($query)
    {
        return $query->where(function ($scope) {
            $scope->whereRaw("upper(coalesce(estado_sufe, '')) in ('PROCESADA', 'REGISTRADA_OFICIAL')")
                ->orWhereNotNull('cuf');
        });
    }

    private function applyNonContractVentaFilters($query)
    {
        if (Schema::hasColumn('ventas', 'canal_operativo')) {
            $query->whereRaw("lower(coalesce(canal_operativo, 'normal')) <> 'contrato'");
        }

        if (Schema::hasColumn('ventas', 'es_cuenta_por_cobrar')) {
            $query->where(function ($scope) {
                $scope->whereNull('es_cuenta_por_cobrar')
                    ->orWhere('es_cuenta_por_cobrar', false);
            });
        }

        return $query;
    }

    private function applyNonContractFacturacionCartFilters($query)
    {
        if (Schema::hasColumn('facturacion_carts', 'canal_operativo')) {
            $query->whereRaw("lower(coalesce(canal_operativo, 'normal')) <> 'contrato'");
        }

        if (Schema::hasColumn('facturacion_carts', 'es_cuenta_por_cobrar')) {
            $query->where(function ($scope) {
                $scope->whereNull('es_cuenta_por_cobrar')
                    ->orWhere('es_cuenta_por_cobrar', false);
            });
        }

        return $query;
    }

    private function applyVentaFilters($query, array $filters)
    {
        $query = $query->where('estado', 1);

        if (Schema::hasTable('facturacion_carts')) {
            $query->where(function ($scope) {
                $scope->whereNotIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                    ->orWhereNull('origen_venta_tipo')
                    ->orWhereNotExists(function ($draftCart) {
                        $draftCart->select(DB::raw('1'))
                            ->from('facturacion_carts as fc')
                            ->whereRaw('cast(fc.id as varchar) = cast(ventas.origen_venta_id as varchar)')
                            ->whereRaw("lower(coalesce(fc.estado, '')) = 'borrador'");
                    });
            });
        }

        if (! empty($filters['fechaInicio'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['fechaInicio'])->startOfDay());
        }

        if (! empty($filters['fechaFin'])) {
            $query->where('created_at', '<', Carbon::parse($filters['fechaFin'])->addDay()->startOfDay());
        }

        foreach (['origen_usuario_id', 'origen_sucursal_id', 'origen_venta_id', 'origen_venta_tipo'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, (string) $filters[$field]);
            }
        }

        if (! empty($filters['origen_usuario_email']) && $this->hasOrigenUsuarioEmailColumn()) {
            $query->whereRaw('lower(coalesce(origen_usuario_email, ?)) = ?', ['', strtolower((string) $filters['origen_usuario_email'])]);
        }

        if (! empty($filters['origen_usuario_alias']) && $this->hasOrigenUsuarioAliasColumn()) {
            $query->whereRaw('lower(coalesce(origen_usuario_alias, ?)) = ?', ['', strtolower((string) $filters['origen_usuario_alias'])]);
        }

        if (! empty($filters['origen_usuario_carnet']) && $this->hasOrigenUsuarioCarnetColumn()) {
            $query->whereRaw("upper(replace(coalesce(origen_usuario_carnet, ''), ' ', '')) = ?", [(string) $filters['origen_usuario_carnet']]);
        }

        $this->applyKardexIdentitySetFilter($query, $filters, 'ventas');

        if (array_key_exists('codigoSucursal', $filters) && $filters['codigoSucursal'] !== null) {
            $query->where('codigoSucursal', (int) $filters['codigoSucursal']);
        }

        if (array_key_exists('puntoVenta', $filters) && $filters['puntoVenta'] !== null) {
            $query->where('puntoVenta', (int) $filters['puntoVenta']);
        }

        if (! empty($filters['estado_sufe'])) {
            $query->whereRaw('upper(coalesce(estado_sufe, ?)) = ?', ['', strtoupper((string) $filters['estado_sufe'])]);
        }

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function ($search) use ($term) {
                $search->where('codigoOrden', 'like', $term)
                    ->orWhere('codigoSeguimiento', 'like', $term)
                    ->orWhere('razonSocial', 'like', $term)
                    ->orWhere('documentoIdentidad', 'like', $term)
                    ->orWhere('codigoCliente', 'like', $term)
                    ->orWhere('origen_usuario_id', 'like', $term)
                    ->orWhere('origen_usuario_nombre', 'like', $term)
                    ->orWhere('origen_sucursal_nombre', 'like', $term);

                if ($this->hasOrigenUsuarioEmailColumn()) {
                    $search->orWhere('origen_usuario_email', 'like', $term);
                }
                if ($this->hasOrigenUsuarioAliasColumn()) {
                    $search->orWhere('origen_usuario_alias', 'like', $term);
                }
                if ($this->hasOrigenUsuarioCarnetColumn()) {
                    $search->orWhere('origen_usuario_carnet', 'like', $term);
                }
            });
        }

        return $query;
    }

    /** Apply a safely scoped OR-filter for the identities in a branch Kardex request. */
    private function applyKardexIdentitySetFilter($query, array $filters, string $table): void
    {
        if (empty($filters['origen_usuario_ids'])
            && empty($filters['origen_usuario_emails'])
            && empty($filters['origen_usuario_aliases'])
            && empty($filters['origen_usuario_carnets'])) {
            return;
        }

        $identityColumns = [
            'origen_usuario_id' => array_values(array_filter((array) ($filters['origen_usuario_ids'] ?? []))),
            'origen_usuario_email' => array_values(array_filter((array) ($filters['origen_usuario_emails'] ?? []))),
            'origen_usuario_alias' => array_values(array_filter((array) ($filters['origen_usuario_aliases'] ?? []))),
            'origen_usuario_carnet' => array_values(array_filter((array) ($filters['origen_usuario_carnets'] ?? []))),
        ];
        $available = array_filter(
            $identityColumns,
            fn (array $values, string $column) => $values !== [] && Schema::hasColumn($table, $column),
            ARRAY_FILTER_USE_BOTH
        );

        // Fail closed if the request contains no identity this table can match.
        $query->where(function ($scope) use ($available): void {
            if ($available === []) {
                $scope->whereRaw('1 = 0');
                return;
            }

            foreach ($available as $column => $values) {
                if ($column === 'origen_usuario_email' || $column === 'origen_usuario_alias') {
                    $normalized = array_values(array_unique(array_map(fn ($value) => mb_strtolower(trim((string) $value)), $values)));
                    $scope->orWhereIn(DB::raw('lower('.$column.')'), $normalized);
                } elseif ($column === 'origen_usuario_carnet') {
                    $normalized = array_values(array_unique(array_map(fn ($value) => preg_replace('/\\s+/', '', mb_strtoupper(trim((string) $value))), $values)));
                    $scope->orWhereIn(DB::raw("upper(replace(coalesce({$column}, ''), ' ', ''))"), $normalized);
                } else {
                    $scope->orWhereIn($column, $values);
                }
            }
        });
    }

    private function requestIdentityFilters(Request $request): array
    {
        return $this->resolveIdentityFilters($request, [
            'origen_usuario_id' => trim((string) $request->query('origen_usuario_id', '')) ?: null,
            'origen_usuario_email' => trim((string) $request->query('origen_usuario_email', '')) ?: null,
            'origen_usuario_alias' => trim((string) $request->query('origen_usuario_alias', '')) ?: null,
            'origen_usuario_carnet' => trim((string) $request->query('origen_usuario_carnet', '')) ?: null,
            'origen_sucursal_id' => trim((string) $request->query('origen_sucursal_id', '')) ?: null,
            'codigoSucursal' => $request->query('codigoSucursal'),
            'puntoVenta' => $request->query('puntoVenta'),
        ]);
    }

    private function hasOrigenUsuarioAliasColumn(): bool
    {
        if (self::$hasOrigenUsuarioAliasColumn === null) {
            self::$hasOrigenUsuarioAliasColumn = Schema::hasColumn('ventas', 'origen_usuario_alias');
        }

        return self::$hasOrigenUsuarioAliasColumn;
    }

    private function hasOrigenUsuarioCarnetColumn(): bool
    {
        if (self::$hasOrigenUsuarioCarnetColumn === null) {
            self::$hasOrigenUsuarioCarnetColumn = Schema::hasColumn('ventas', 'origen_usuario_carnet');
        }

        return self::$hasOrigenUsuarioCarnetColumn;
    }

    private function hasOrigenUsuarioEmailColumn(): bool
    {
        if (self::$hasOrigenUsuarioEmailColumn === null) {
            self::$hasOrigenUsuarioEmailColumn = Schema::hasColumn('ventas', 'origen_usuario_email');
        }

        return self::$hasOrigenUsuarioEmailColumn;
    }

    private function hasOrigenSucursalCodigoColumn(): bool
    {
        if (self::$hasOrigenSucursalCodigoColumn === null) {
            self::$hasOrigenSucursalCodigoColumn = Schema::hasColumn('ventas', 'origen_sucursal_codigo');
        }

        return self::$hasOrigenSucursalCodigoColumn;
    }

    private function hasCartOrigenUsuarioEmailColumn(): bool
    {
        if (self::$hasCartOrigenUsuarioEmailColumn === null) {
            self::$hasCartOrigenUsuarioEmailColumn = Schema::hasColumn('facturacion_carts', 'origen_usuario_email');
        }

        return self::$hasCartOrigenUsuarioEmailColumn;
    }

    private function hasCartOrigenUsuarioAliasColumn(): bool
    {
        if (self::$hasCartOrigenUsuarioAliasColumn === null) {
            self::$hasCartOrigenUsuarioAliasColumn = Schema::hasColumn('facturacion_carts', 'origen_usuario_alias');
        }

        return self::$hasCartOrigenUsuarioAliasColumn;
    }

    private function hasCartOrigenUsuarioCarnetColumn(): bool
    {
        if (self::$hasCartOrigenUsuarioCarnetColumn === null) {
            self::$hasCartOrigenUsuarioCarnetColumn = Schema::hasColumn('facturacion_carts', 'origen_usuario_carnet');
        }

        return self::$hasCartOrigenUsuarioCarnetColumn;
    }

    private function hasCartOrigenSucursalCodigoColumn(): bool
    {
        if (self::$hasCartOrigenSucursalCodigoColumn === null) {
            self::$hasCartOrigenSucursalCodigoColumn = Schema::hasColumn('facturacion_carts', 'origen_sucursal_codigo');
        }

        return self::$hasCartOrigenSucursalCodigoColumn;
    }

    private function hasCartOrigenSucursalIdColumn(): bool
    {
        if (self::$hasCartOrigenSucursalIdColumn === null) {
            self::$hasCartOrigenSucursalIdColumn = Schema::hasColumn('facturacion_carts', 'origen_sucursal_id');
        }

        return self::$hasCartOrigenSucursalIdColumn;
    }

    private function hasFacturacionCartItemsTable(): bool
    {
        if (self::$hasFacturacionCartItemsTable === null) {
            self::$hasFacturacionCartItemsTable = Schema::hasTable('facturacion_cart_items');
        }

        return self::$hasFacturacionCartItemsTable;
    }

    private function extractNumeroFacturaFromDetalle(?string $detalle): ?string
    {
        if (! $detalle) {
            return null;
        }

        $decoded = json_decode($detalle, true);
        if (! is_array($decoded)) {
            return null;
        }

        $candidates = [
            data_get($decoded, 'nroFactura'),
            data_get($decoded, 'numeroFactura'),
            data_get($decoded, 'factura.nroFactura'),
            data_get($decoded, 'factura.numeroFactura'),
            data_get($decoded, 'consultaSefe.nroFactura'),
            data_get($decoded, 'consultaSefe.numeroFactura'),
            data_get($decoded, 'datos.nroFactura'),
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function numeroFacturaMapFromSeguimientos(array $seguimientos): array
    {
        $seguimientos = array_values(array_unique(array_filter(array_map(
            fn ($v) => trim((string) $v),
            $seguimientos
        ))));

        if ($seguimientos === []) {
            return [];
        }

        $map = [];
        $notificaciones = Notificacione::query()
            ->whereIn('codigo_seguimiento', $seguimientos)
            ->orderByDesc('id')
            ->get(['codigo_seguimiento', 'detalle']);

        foreach ($notificaciones as $notificacion) {
            $codigoSeguimiento = trim((string) $notificacion->codigo_seguimiento);
            if ($codigoSeguimiento === '' || array_key_exists($codigoSeguimiento, $map)) {
                continue;
            }

            $numeroFactura = $this->extractNumeroFacturaFromDetalle((string) $notificacion->detalle);
            if ($numeroFactura !== null) {
                $map[$codigoSeguimiento] = $numeroFactura;
            }
        }

        return $map;
    }

    private function numeroFacturaMapFromBridgeCartRows($ventasRows): array
    {
        $cartIds = collect($ventasRows)
            ->filter(function ($row) {
                return in_array((string) ($row->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true)
                    && trim((string) ($row->origen_venta_id ?? '')) !== '';
            })
            ->pluck('origen_venta_id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        if ($cartIds === []) {
            return [];
        }

        $map = [];
        $rows = DB::table('facturacion_carts')
            ->whereIn('id', $cartIds)
            ->get(['id', 'respuesta_emision']);

        foreach ($rows as $row) {
            $numeroFactura = $this->extractNumeroFacturaFromDetalle((string) ($row->respuesta_emision ?? ''));
            if ($numeroFactura !== null) {
                $map[(int) $row->id] = $numeroFactura;
            }
        }

        return $map;
    }

    private function normalizeNotificationAssetUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }

        return preg_replace('#(?<!:)//+#', '/', $url);
    }

    private function bridgeCartMetaMapFromVentasRows($ventasRows, bool $includeAuditReferences = false, bool $includeFiscalMetadata = false): array
    {
        $originTypes = ['facturacion_cart', 'facturacion_cart_remote'];
        if ($includeAuditReferences) {
            $originTypes[] = 'auditoria_reconstruccion';
        }

        $cartIds = collect($ventasRows)
            ->filter(function ($row) use ($originTypes) {
                // Audit rows may read cart details for display without becoming the active invoice.
                return in_array((string) ($row->origen_venta_tipo ?? ''), $originTypes, true)
                    && trim((string) ($row->origen_venta_id ?? '')) !== '';
            })
            ->pluck('origen_venta_id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        if ($cartIds === []) {
            return [];
        }

        $columns = [
            'id',
            'canal_emision',
            'metodo_pago',
            'estado_pago',
            'estado_emision',
            'qr_transaction_id',
        ];
        if (Schema::hasColumn('facturacion_carts', 'qhantuy_payment_method')) {
            $columns[] = 'qhantuy_payment_method';
        }
        if ($includeFiscalMetadata && Schema::hasColumn('facturacion_carts', 'respuesta_emision')) {
            $columns[] = 'respuesta_emision';
        }

        return DB::table('facturacion_carts')
            ->whereIn('id', $cartIds)
            ->get($columns)
            ->keyBy(fn ($row) => (int) $row->id)
            ->toArray();
    }

    private function itemsCountMapsFromRows($ventasRows): array
    {
        $ventaIds = collect($ventasRows)
            ->pluck('id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        $cartIds = collect($ventasRows)
            ->filter(function ($row) {
                return in_array((string) ($row->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true)
                    && (int) ($row->origen_venta_id ?? 0) > 0;
            })
            ->pluck('origen_venta_id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        $detalleCounts = [];
        if ($ventaIds !== []) {
            $detalleCounts = DB::table('detalle_ventas')
                ->selectRaw('venta_id, count(*) as cantidad')
                ->whereIn('venta_id', $ventaIds)
                ->groupBy('venta_id')
                ->pluck('cantidad', 'venta_id')
                ->map(fn ($count) => (int) $count)
                ->toArray();
        }

        $cartCounts = [];
        if ($cartIds !== [] && Schema::hasTable('facturacion_cart_items')) {
            $cartCounts = DB::table('facturacion_cart_items')
                ->selectRaw('cart_id, count(*) as cantidad')
                ->whereIn('cart_id', $cartIds)
                ->groupBy('cart_id')
                ->pluck('cantidad', 'cart_id')
                ->map(fn ($count) => (int) $count)
                ->toArray();
        }

        return [
            'detalle' => $detalleCounts,
            'cart' => $cartCounts,
        ];
    }

    private function detalleMapsFromRows($ventasRows): array
    {
        $ventaIds = collect($ventasRows)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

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
                        $base = (float) ($item->precio ?? 0);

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
                            'precio' => $base,
                            'monto_base' => $base,
                            'monto_extras' => 0.0,
                            'total_linea' => round($cantidad * $base, 2),
                        ];
                    })->values()->all();
                })
                ->toArray();
        }

        $cartIds = collect($ventasRows)
            ->filter(fn ($venta) => in_array((string) ($venta->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true))
            ->pluck('origen_venta_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $cartItemsMap = [];
        if ($cartIds !== [] && Schema::hasTable('facturacion_cart_items')) {
            $cartItemsMap = DB::table('facturacion_cart_items')
                ->whereIn('cart_id', $cartIds)
                ->orderBy('id')
                ->get([
                    'cart_id',
                    'id',
                    'origen_tipo',
                    'origen_id',
                    'codigo',
                    'titulo',
                    'nombre_servicio',
                    'nombre_destinatario',
                    'origen_tipo',
                    'resumen_origen',
                    'cantidad',
                    'monto_base',
                    'monto_extras',
                    'total_linea',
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
                        $servicio = trim((string) ($item->nombre_servicio ?? ''));
                        $descripcion = $descripcionServicio !== ''
                            ? $descripcionServicio
                            : ($titulo !== '' ? $titulo : ($servicio !== '' ? $servicio : 'Sin detalle'));

                        return $this->enrichCartItemPayload([
                            'id' => (int) ($item->id ?? 0),
                            'codigo' => (string) (($item->codigo ?? '') !== '' ? $item->codigo : ('ITEM-'.(int) $item->id)),
                            'descripcion' => $descripcion,
                            'titulo' => $descripcion,
                            'nombre_servicio' => (string) ($servicio !== '' ? $servicio : $titulo),
                            'nombre_destinatario' => (string) ($item->nombre_destinatario ?? ''),
                            'origen_tipo' => (string) ($item->origen_tipo ?? ''),
                            'resumen_origen' => $resumen,
                            'cantidad' => $cantidad,
                            'precio' => $base,
                            'monto_base' => $base,
                            'monto_extras' => $extras,
                            'total_linea' => $totalLinea,
                        ], (string) ($item->origen_tipo ?? ''), (int) ($item->origen_id ?? 0));
                    })->values()->all();
                })
                ->toArray();
        }

        return [
            'detalle' => $detalleVentasMap,
            'cart' => $cartItemsMap,
        ];
    }

    public function kardexUsuarios(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));

        // SITRA only needs detailed rows for the Kardex. Skip the full
        // financial snapshot so the same records are not scanned twice.
        if ($request->boolean('soloDetalle')) {
            $limit = min(500, max(1, (int) ($filters['limite'] ?? 500)));
            $detail = [];
            foreach ($this->financialReportRows($filters) as $row) {
                $detail[] = $row;
                if (count($detail) >= $limit) {
                    break;
                }
            }

            return response()->json([
                'filters' => $filters,
                'detalle' => $detail,
                'meta' => [
                    'soloDetalle' => true,
                    'detalleLimitado' => count($detail) >= $limit,
                    'limite' => $limit,
                ],
            ]);
        }

        $report = $this->financialReportSnapshot($filters, 0);
        $users = array_map(fn($row) => $row + [
            'usuarioId'=>data_get($row,'usuario.id'), 'usuarioNombre'=>data_get($row,'usuario.nombre'),
            'usuarioEmail'=>data_get($row,'usuario.email'), 'usuarioAlias'=>data_get($row,'usuario.alias'),
            'usuarioCarnet'=>data_get($row,'usuario.carnet'), 'sucursalNombre'=>data_get($row,'sucursal.nombre'),
            'cantidadVentas'=>$row['facturadas'], 'cantidadVentasIncluidasEnTotalVendido'=>$row['facturadas'],
            'cantidadVentasAnuladas'=>$row['facturasAnuladas'], 'totalAnulado'=>$row['totalFacturasAnuladas'],
            'totalImporteRegistros'=>$row['totalRegistros'], 'pendientes'=>$row['qrPendiente'],
        ], $report['porUsuarios']);
        $detail = [];
        if ($request->boolean('incluirDetalle')) {
            foreach ($this->financialReportRows($filters) as $row) $detail[]=$row;
            usort($detail, fn($a,$b)=>strcmp($b['fecha']??'', $a['fecha']??''));
            $detail=array_slice($detail,0,(int)($filters['limite']??500));
        }
        return response()->json(['filters'=>$filters, 'resumen'=>$report['resumen'] + ['usuarios'=>count($users),
            'ventas'=>$report['resumen']['facturadas'], 'ventasAnuladas'=>$report['resumen']['facturasAnuladas'],
            'totalAnulado'=>$report['resumen']['totalFacturasAnuladas'], 'totalImporteRegistros'=>$report['resumen']['totalRegistros']],
            'usuarios'=>$users, 'detalle'=>$detail, 'version'=>$report['version']]);
    }

    /**
     * Return the Kardex rows for multiple cashier identities in one database
     * pass. SITRA consumes this endpoint for branch reports instead of issuing
     * separate Kardex and cart requests for every cashier.
     */
    public function kardexSucursal(Request $request)
    {
        $validated = $request->validate([
            'fechaInicio' => ['nullable', 'date_format:Y-m-d'],
            'fechaFin' => ['nullable', 'date_format:Y-m-d'],
            'origen_usuario_ids' => ['required', 'array', 'min:1', 'max:200'],
            'origen_usuario_ids.*' => ['required', 'string', 'max:100', 'distinct'],
            'origen_usuario_emails' => ['sometimes', 'array', 'max:200'],
            'origen_usuario_emails.*' => ['nullable', 'string', 'max:120', 'distinct'],
            'origen_usuario_aliases' => ['sometimes', 'array', 'max:200'],
            'origen_usuario_aliases.*' => ['nullable', 'string', 'max:80', 'distinct'],
            'origen_usuario_carnets' => ['sometimes', 'array', 'max:200'],
            'origen_usuario_carnets.*' => ['nullable', 'string', 'max:40', 'distinct'],
            'estado_sufe' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $filters = $this->normalizeVentaReportPeriodFilters($validated);
        $filters['origen_usuario_ids'] = array_values(array_unique(array_filter(array_map(
            fn ($value) => trim((string) $value),
            (array) ($validated['origen_usuario_ids'] ?? [])
        ))));
        foreach (['origen_usuario_emails', 'origen_usuario_aliases', 'origen_usuario_carnets'] as $field) {
            $filters[$field] = array_values(array_unique(array_filter(array_map(
                fn ($value) => trim((string) $value),
                (array) ($validated[$field] ?? [])
            ))));
        }

        $detail = [];
        foreach ($this->financialReportRows($filters) as $row) {
            $detail[] = $row;
        }

        // Fiscal rows linked to a facturation cart are initially streamed from
        // `ventas`. Their `detalle_ventas` payload does not carry the cart's
        // postal snapshot (weight, destination and package references), while
        // the personal Kardex obtains those fields from `facturacion_cart_items`.
        // Reattach that same source detail so the branch Kardex uses identical
        // service and package data without adding a duplicate sale row.
        if (Schema::hasTable('facturacion_carts') && Schema::hasTable('facturacion_cart_items')) {
            $cartIds = collect($detail)
                ->filter(fn (array $row): bool => in_array(
                    trim((string) ($row['origenVentaTipo'] ?? $row['origen_venta_tipo'] ?? '')),
                    ['facturacion_cart', 'facturacion_cart_remote'],
                    true
                ))
                ->map(fn (array $row): int => (int) (
                    $row['cartId']
                    ?? $row['origenVentaId']
                    ?? $row['origen_venta_id']
                    ?? 0
                ))
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values();

            if ($cartIds->isNotEmpty()) {
                $itemsByCart = [];
                foreach ($cartIds->chunk(1000) as $cartIdChunk) {
                    $cartRows = DB::table('facturacion_carts')
                        ->whereIn('id', $cartIdChunk->all())
                        ->get(['id']);
                    $itemsByCart += $this->serviceReportCartItemsMapFromRows($cartRows);
                }

                $detail = array_map(function (array $row) use ($itemsByCart): array {
                    $cartId = (int) (
                        $row['cartId']
                        ?? $row['origenVentaId']
                        ?? $row['origen_venta_id']
                        ?? 0
                    );
                    $cartItems = $itemsByCart[$cartId] ?? [];
                    if ($cartItems !== []) {
                        $row['items'] = $cartItems;
                    }

                    return $row;
                }, $detail);
            }
        }

        $responseFilters = $filters;
        unset(
            $responseFilters['origen_usuario_ids'],
            $responseFilters['origen_usuario_emails'],
            $responseFilters['origen_usuario_aliases'],
            $responseFilters['origen_usuario_carnets']
        );

        return response()->json([
            'filters' => $responseFilters,
            'detalle' => $detail,
            'meta' => [
                'detalleLimitado' => false,
                'limite' => null,
                'totalFilas' => count($detail),
                'alcance' => 'Ventas de los cajeros cuyas identidades fueron enviadas, incluidas las identidades históricas de correo, alias y carnet.',
            ],
        ]);
    }

    public function kardexRegionales(Request $request)
    {
        $filters = $this->normalizeVentaReportPeriodFilters($this->validateVentaReportFilters($request));
        $limite = max(1, min((int) ($filters['limite'] ?? 500), 500));
        $filters['limite'] = $limite;

        $cartRows = Schema::hasTable('facturacion_carts')
            ? $this->buildFacturacionCartReportQuery($filters)
                ->orderByDesc('emitido_en')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($limite)
                ->get()
            : collect();

        $selectedCartIds = $cartRows
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $cartIdsWithFiscalVentas = $selectedCartIds === []
            ? []
            : Venta::query()
                ->where('estado', 1)
                ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                ->whereIn(DB::raw('cast(origen_venta_id as varchar)'), $selectedCartIds)
                ->pluck('origen_venta_id')
                ->map(fn ($id) => (string) $id)
                ->flip()
                ->all();
        $cartRows = $cartRows
            ->reject(fn ($cart) => isset($cartIdsWithFiscalVentas[(string) $cart->id]))
            ->values();

        $ventasQuery = $this->applyVentaFilters(Venta::query(), $filters);
        if ($selectedCartIds !== []) {
            $filteredVentaIds = (clone $ventasQuery)->select('ventas.id');
            $linkedVentaIds = Venta::query()
                ->where('estado', 1)
                ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                ->whereIn(DB::raw('cast(origen_venta_id as varchar)'), $selectedCartIds)
                ->select('ventas.id');
            $ventasQuery = Venta::query()->where(function ($query) use ($filteredVentaIds, $linkedVentaIds) {
                $query->whereIn('ventas.id', clone $filteredVentaIds)
                    ->orWhereIn('ventas.id', clone $linkedVentaIds);
            });
        }

        $ventasRows = $ventasQuery
            ->latest('created_at')
            ->limit($limite)
            ->get(array_values(array_filter([
                'id',
                'created_at',
                'codigoOrden',
                'codigoSeguimiento',
                'numero_factura',
                'origen_venta_id',
                'origen_venta_tipo',
                'origen_usuario_id',
                'origen_usuario_nombre',
                $this->hasOrigenUsuarioEmailColumn() ? 'origen_usuario_email' : null,
                $this->hasOrigenUsuarioAliasColumn() ? 'origen_usuario_alias' : null,
                $this->hasOrigenUsuarioCarnetColumn() ? 'origen_usuario_carnet' : null,
                'origen_sucursal_id',
                'origen_sucursal_nombre',
                $this->hasOrigenSucursalCodigoColumn() ? 'origen_sucursal_codigo' : null,
                'codigoSucursal',
                'puntoVenta',
                'razonSocial',
                'documentoIdentidad',
                'codigoCliente',
                'total',
                'metodoPago',
                'estado_sufe',
                'tipo_emision_sufe',
                'cuf',
                'url_pdf',
                'url_xml',
                'observacion_sufe',
                'fecha_notificacion_sufe',
                'departamento',
                Schema::hasColumn('ventas', 'peso_total') ? 'peso_total' : null,
                Schema::hasColumn('ventas', 'canal_operativo') ? 'canal_operativo' : null,
                Schema::hasColumn('ventas', 'es_cuenta_por_cobrar') ? 'es_cuenta_por_cobrar' : null,
                Schema::hasColumn('ventas', 'empresa_nombre') ? 'empresa_nombre' : null,
                Schema::hasColumn('ventas', 'empresa_sigla') ? 'empresa_sigla' : null,
            ])));

        $numeroFacturaMap = $this->numeroFacturaMapFromSeguimientos($ventasRows->pluck('codigoSeguimiento')->all());
        $numeroFacturaBridgeMap = $this->numeroFacturaMapFromBridgeCartRows($ventasRows);
        $bridgeCartMetaMap = $this->bridgeCartMetaMapFromVentasRows($ventasRows);
        $detalleMaps = $this->detalleMapsFromRows($ventasRows);
        $regionalMap = $this->kardexRegionalMap($ventasRows->concat($cartRows));

        $rows = $this->buildPdfRowsFromVentas($ventasRows, $detalleMaps['detalle'] ?? [], $numeroFacturaMap, $numeroFacturaBridgeMap, $bridgeCartMetaMap)
            ->concat($this->buildPdfRowsFromFacturacionCarts($cartRows))
            ->flatMap(fn ($row) => $this->expandKardexRegionalRow($row))
            ->sortByDesc(fn ($row) => (int) data_get($row, 'fecha_sort', 0))
            ->take($limite)
            ->values()
            ->map(fn ($row, $index) => $this->formatKardexRegionalRow($row, $regionalMap, $index));

        $financial = $this->financialReportSnapshot($filters, 0);
        return response()->json([
            'filters' => $filters,
            'resumen' => [
                'ventas' => $rows->count(),
                'cantidad' => (int) $rows->sum('cantidad'),
                'peso' => round((float) $rows->sum(fn ($row) => (float) $row['peso']), 3),
                'totalVendido' => $financial['resumen']['totalVendido'],
                'totalImporteRegistrosMostrados' => round((float) $rows->sum(fn ($row) => (float) $row['importe']), 2),
                'totalQrFacturado' => $financial['resumen']['totalQrFacturado'],
                'totalTarjetaFacturada' => $financial['resumen']['totalTarjetaFacturada'],
                'totalEfectivoFacturado' => $financial['resumen']['totalEfectivoFacturado'],
                'regionales' => $rows->pluck('regionalRegistro')->filter()->unique()->count(),
            ],
            'detalle' => $rows,
            'meta' => ['detalleLimitado'=>true,'limite'=>$limite,'alcanceTotales'=>'Período completo, sin límite de filas'],
        ]);
    }

    public function reporteServicios(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $limite = max(1, min((int) ($filters['limite'] ?? 200), 1000));
        $pagina = max(1, (int) ($filters['pagina'] ?? 1));
        $serviciosFiltro = array_key_exists('servicios', $filters)
            ? array_values(array_unique(array_map(fn ($service) => mb_strtoupper(trim((string) $service)), $filters['servicios'])))
            : null;
        $countFilters = [
            'excludeGroups' => $filters['excluirGruposConteo'] ?? [],
            'includeGroups' => $filters['incluirGruposConteo'] ?? [],
            'excludeUsers' => $filters['excluirUsuariosConteo'] ?? [],
            'regional' => trim((string) ($filters['regionalConteo'] ?? '')),
        ];
        $includeAnnulledDetails = (bool) ($filters['incluirDetalleAnuladas'] ?? false);
        $annulledDetailsRegional = trim((string) ($filters['regionalDetalle'] ?? ''));
        $report = $this->buildServiceReportFromVentas(
            $this->mergedServiceReportVentaStream($filters, true),
            $includeAnnulledDetails,
            null,
            null,
            $serviciosFiltro,
            $countFilters,
            $includeAnnulledDetails,
            $annulledDetailsRegional
        );
        $allServices = collect($report['servicios'] ?? [])
            ->map(function (array $item) use ($includeAnnulledDetails) {
                if (! $includeAnnulledDetails) {
                    unset($item['rows']);
                }

                return $item;
            });
        $servicios = $allServices
            ->slice(($pagina - 1) * $limite, $limite)
            ->values();
        $resumen = $report['resumen'] ?? [
            'cantidadServicios' => 0,
            'cantidadVentas' => 0,
            'cantidadVentasAnuladas' => 0,
            'cantidadVentasConAnuladas' => 0,
            'cantidadDetalles' => 0,
            'cantidadDetallesAnuladas' => 0,
            'totalCantidad' => 0,
            'totalCantidadAnulada' => 0,
            'totalMonto' => 0,
            'totalMontoDetalle' => 0,
            'totalMontoAjusteCabeceraDetalle' => 0,
            'totalMontoAnulado' => 0,
            'totalMontoAnuladoDetalle' => 0,
            'totalMontoAnuladoAjusteCabeceraDetalle' => 0,
        ];

        return response()->json([
            'filters' => array_merge($filters, ['limite' => $limite, 'pagina' => $pagina]),
            'resumen' => $resumen,
            'servicios' => $servicios,
            'meta' => [
                'versionReportes' => 3,
                'conteoVentasUnicas' => true,
                'reconciliacionMontos' => [
                    'totalMonto' => 'Importe conciliado con cabecera de factura cuando todo el detalle pertenece a un servicio.',
                    'totalMontoDetalle' => 'Suma de las líneas originales, sin ajustes de cabecera.',
                    'totalMontoAjusteCabeceraDetalle' => 'Cabecera de factura menos suma de líneas originales.',
                    'detalleMixto' => 'El ajuste queda en el grupo AJUSTE CABECERA/DETALLE cuando no puede asignarse a un solo servicio.',
                ],
                'detalleAnulacionesIncluido' => $includeAnnulledDetails,
                'auditoriaMediosPagoIncluida' => $includeAnnulledDetails,
                'regionalDetalle' => $includeAnnulledDetails && $annulledDetailsRegional !== ''
                    ? $annulledDetailsRegional
                    : null,
                'totalServiciosSinLimite' => $allServices->count(),
                'totalVentasSinLimite' => (int) ($report['resumen']['cantidadVentas'] ?? 0),
                'totalVentasAnuladasSinLimite' => (int) ($report['resumen']['cantidadVentasAnuladas'] ?? 0),
                'cantidadDetallesSinLimite' => (int) ($report['resumen']['cantidadDetalles'] ?? 0),
                'cantidadDetallesAnuladasSinLimite' => (int) ($report['resumen']['cantidadDetallesAnuladas'] ?? 0),
                'paginacionServicios' => [
                    'pagina' => $pagina,
                    'porPagina' => $limite,
                    'total' => $allServices->count(),
                    'totalPaginas' => (int) max(1, ceil($allServices->count() / $limite)),
                ],
            ],
        ]);
    }

    public function reporteServicioDetalle(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $servicio = $this->normalizeServiceReportDescription((string) ($request->query('servicio', $request->input('servicio', ''))));
        if ($servicio === '') {
            return response()->json([
                'message' => 'Debes enviar el nombre del servicio agrupado.',
            ], 422);
        }

        $serviceKey = mb_strtoupper($servicio);
        $spool = $this->newServiceReportRowSpool();
        try {
            $report = $this->buildServiceReportFromVentas(
                $this->mergedServiceReportVentaStream($filters, true),
                false,
                $serviceKey,
                function (array $row) use (&$spool) {
                    $this->appendServiceReportSpoolRow($spool, $row);
                }
            );
            $this->flushServiceReportSpool($spool);
        } catch (\Throwable $exception) {
            $this->deleteServiceReportSpool($spool);
            throw $exception;
        }
        $detalle = collect($report['servicios'] ?? [])
            ->first(fn ($item) => mb_strtoupper((string) ($item['servicio'] ?? '')) === $serviceKey);

        if (! $detalle) {
            $this->deleteServiceReportSpool($spool);

            return response()->json([
                'message' => 'No se encontro el servicio solicitado para los filtros enviados.',
                'servicio' => $servicio,
            ], 404);
        }

        return $this->serviceReportDetailStreamResponse($filters, $detalle, $spool);
    }

    public function reporteServiciosContrato(Request $request)
    {
        $startedAt = $this->reportStartedAt();
        $filtrosFactura = $request->validate([
            'numeroFactura' => ['nullable', 'string', 'max:40'],
            'importeFactura' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
        ]);
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request) + $filtrosFactura);
        $limite = max(1, min((int) ($filters['limite'] ?? 200), 1000));
        $includeRows = filter_var($request->query('includeRows', $request->input('includeRows', false)), FILTER_VALIDATE_BOOL);
        Log::info('ventas.reporteServiciosContrato.start', $this->reportLogContext($request, [
            'limite' => $limite,
            'include_rows' => $includeRows,
            'candidate_filter' => 'contract_or_eca_detail_exists',
        ]));
        // Keep the initial screen light: it only needs aggregates, not every
        // invoice row. Stream records so the full history is not materialized
        // in memory before aggregation.
        $report = $this->buildContractCustomerReportFromVentas(
            $this->mergedServiceReportVentaStream($filters, false, false, true, $includeRows),
            $includeRows,
            $filtrosFactura
        );
        $clientes = collect($report['clientes'] ?? [])
            ->map(function (array $item) use ($includeRows) {
                if (! $includeRows) {
                    unset($item['rows']);
                }

                return $item;
            })
            ->slice(0, $limite)
            ->values();
        $retenciones = $this->retencionesServiciosContratoParaClientes($clientes->all());
        $clientes = $clientes->map(function (array $item) use ($retenciones) {
            $key = $this->serviciosContratoClienteKey($item['razonSocial'] ?? '');
            $item['retencionPorcentaje'] = $retenciones[$key] ?? 0.0;
            return $item;
        })->values();
        $resumen = $report['resumen'] ?? [
            'cantidadClientes' => 0,
            'cantidadVentas' => 0,
            'cantidadDetalles' => 0,
            'totalCantidad' => 0,
            'totalMonto' => 0,
        ];

        Log::info('ventas.reporteServiciosContrato.ready', $this->reportLogContext($request, [
            'elapsed_ms' => $this->reportElapsedMs($startedAt),
            'clientes_total' => (int) ($resumen['cantidadClientes'] ?? 0),
            'ventas_total' => (int) ($resumen['cantidadVentas'] ?? 0),
            'clientes_returned' => $clientes->count(),
            'include_rows' => $includeRows,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]));

        return response()->json([
            'filters' => array_merge($filters, ['limite' => $limite, 'includeRows' => $includeRows]),
            'resumen' => $resumen,
            'clientes' => $clientes,
            'meta' => [
                'totalClientesSinLimite' => (int) count($report['clientes'] ?? []),
                'totalVentasSinLimite' => (int) ($report['resumen']['cantidadVentas'] ?? 0),
                'cantidadDetallesSinLimite' => (int) ($report['resumen']['cantidadDetalles'] ?? 0),
                'reconciliacionMontos' => 'totalMonto incluye diferencia cabecera-detalle en facturas compuestas únicamente por Contratos, ECA o ambos; los campos totalMontoDetalle y totalMontoAjusteCabeceraDetalle exponen ambos importes.',
            ],
        ]);
    }

    public function crearReporteTesoreriaServiciosContrato(Request $request)
    {
        abort_unless(Schema::hasTable('reportes_tesoreria_cortes'), 409,
            'Aplica la migración del registro de reportes de Tesorería antes de generar el corte.');

        $validated = $request->validate([
            'fechaInicio' => ['nullable', 'date_format:Y-m-d'],
            'fechaFin' => ['nullable', 'date_format:Y-m-d'],
            'buscar' => ['nullable', 'string', 'max:100'],
            'numeroFactura' => ['nullable', 'string', 'max:40'],
            'importeFactura' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'estadoCobro' => ['nullable', 'in:TODOS,PENDIENTE,PAGO_PARCIAL,COBRADO,VENCIDO,SIN_NOTA,SIN_RESPALDO,NOTA_SIN_IMPORTE,NOTA_DIFIERE,CALCULO_DIFIERE,INCONSISTENTE'],
            'tipoServicio' => ['nullable', 'in:TODOS,CONTRATO,ECA'],
        ]);

        $fechaInicio = $validated['fechaInicio'] ?? null;
        $fechaFin = $validated['fechaFin'] ?? null;
        if ($fechaInicio && $fechaFin
            && Carbon::createFromFormat('Y-m-d', $fechaInicio)->gt(Carbon::createFromFormat('Y-m-d', $fechaFin))) {
            throw ValidationException::withMessages([
                'fechaFin' => 'La fecha hasta no puede ser anterior a la fecha desde.',
            ]);
        }

        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $filtrosFactura = array_filter([
            'numeroFactura' => $validated['numeroFactura'] ?? null,
            'importeFactura' => $validated['importeFactura'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');
        $report = $this->buildContractCustomerReportFromVentas(
            $this->mergedServiceReportVentaStream($filters, false, false, true, true),
            true,
            $filtrosFactura
        );

        $clientes = $report['clientes'] ?? [];
        $retenciones = $this->retencionesServiciosContratoParaClientes($clientes);
        $buscar = $this->normalizeServiceReportSearch((string) ($validated['buscar'] ?? ''));
        $estadoFiltro = strtoupper((string) ($validated['estadoCobro'] ?? 'TODOS'));
        $tipoFiltro = strtoupper((string) ($validated['tipoServicio'] ?? 'TODOS'));
        $hoy = now()->startOfDay();
        $facturas = [];

        foreach ($clientes as $cliente) {
            $razonSocial = trim((string) ($cliente['razonSocial'] ?? ''));
            $clienteKey = $this->serviciosContratoClienteKey($razonSocial);
            foreach (($cliente['rows'] ?? []) as $row) {
                if (trim((string) ($row['numeroFactura'] ?? '')) === '') {
                    continue;
                }
                $ventaId = (int) ($row['ventaId'] ?? 0);
                $key = $ventaId > 0
                    ? 'venta:'.$ventaId
                    : 'factura:'.trim((string) ($row['numeroFactura'] ?? '')).'|'.trim((string) ($row['codigoOrden'] ?? ''));
                if (! isset($facturas[$key])) {
                    $cobro = is_array($row['contratoCobro'] ?? null) ? $row['contratoCobro'] : [];
                    $totalFactura = round((float) ($row['totalFactura'] ?? 0), 2);
                    $notas = collect($row['notasFactura'] ?? [])
                        ->map(function ($nota) {
                            $documentos = collect(is_array($nota['documentos'] ?? null) ? $nota['documentos'] : [])
                                ->map(fn ($documento) => trim((string) data_get(
                                    $documento,
                                    'nombre',
                                    data_get($documento, 'originalName', basename((string) data_get($documento, 'path', '')))
                                )))
                                ->filter()
                                ->values()
                                ->all();
                            $importeNota = isset($nota['importe']) ? round((float) $nota['importe'], 2) : null;
                            return [
                                'numero' => trim((string) ($nota['numero'] ?? '')),
                                'fecha' => trim((string) ($nota['fecha'] ?? '')),
                                'fechaLimitePago' => trim((string) ($nota['fechaLimitePago'] ?? '')),
                                'importe' => $importeNota,
                                'multa' => round((float) ($nota['multaImporte'] ?? 0), 2),
                                'documentos' => $documentos,
                            ];
                        })->values()->all();
                    $notasSinImporte = collect($notas)->contains(fn ($nota) => $nota['importe'] === null);
                    $importeNotasTotal = $notas && ! $notasSinImporte
                        ? round((float) collect($notas)->sum('importe'), 2)
                        : null;
                    $diferenciaNotasFactura = $importeNotasTotal === null
                        ? null
                        : round($importeNotasTotal - $totalFactura, 2);
                    $notasCoincidenFactura = $diferenciaNotasFactura !== null
                        && abs($diferenciaNotasFactura) <= 0.01;
                    $multa = round((float) (data_get($cobro, 'multaImporte') ?? data_get($row, 'multaFactura.importe', 0)), 2);
                    $multaFactura = is_array($row['multaFactura'] ?? null) ? $row['multaFactura'] : [];
                    $multaDetalle = array_filter([
                        'numero' => trim((string) ($multaFactura['numero'] ?? '')),
                        'fecha' => trim((string) ($multaFactura['fecha'] ?? '')),
                        'documento' => trim((string) ($multaFactura['nombre'] ?? '')),
                    ], static fn ($value) => $value !== '');
                    $retencionPorcentaje = data_get($cobro, 'retencionPorcentaje');
                    if ($retencionPorcentaje === null) {
                        $retencionPorcentaje = $retenciones[$clienteKey] ?? 0.0;
                    }
                    $retencionPorcentaje = round((float) $retencionPorcentaje, 4);
                    $retencion = data_get($cobro, 'retencionImporte');
                    $retencion = $retencion === null
                        ? round(max(0, $totalFactura) * $retencionPorcentaje / 100, 2)
                        : round((float) $retencion, 2);
                    $netoCalculado = round(max(0, $totalFactura - $multa - $retencion), 2);
                    $netoGuardado = data_get($cobro, 'total');
                    $neto = $netoGuardado === null ? $netoCalculado : round((float) $netoGuardado, 2);
                    $calculoDifiere = $netoGuardado !== null && abs($neto - $netoCalculado) > 0.01;
                    $pagos = is_array($cobro['pagos'] ?? null) ? $cobro['pagos'] : [];
                    $pagado = $pagos
                        ? round((float) collect($pagos)->sum(fn ($pago) => (float) ($pago['importePagado'] ?? 0)), 2)
                        : round((float) ($cobro['importePagado'] ?? 0), 2);
                    $saldo = round(max(0, $neto - $pagado), 2);
                    $estadoCobro = strtoupper((string) ($cobro['estado'] ?? 'PENDIENTE'));
                    $estadoCobroGuardado = $estadoCobro;
                    if ($saldo <= 0.01 && $pagado > 0) {
                        $estadoCobro = 'COBRADO';
                    } elseif ($pagado > 0 && $saldo > 0.01) {
                        $estadoCobro = 'PAGO_PARCIAL';
                    } elseif (! in_array($estadoCobro, ['PENDIENTE', 'PAGO_PARCIAL', 'COBRADO'], true)) {
                        $estadoCobro = 'PENDIENTE';
                    }
                    $estadoCobroEsperado = $saldo <= 0.01 && $pagado > 0
                        ? 'COBRADO'
                        : ($pagado > 0 ? 'PAGO_PARCIAL' : 'PENDIENTE');
                    $inconsistente = $pagado > round($neto + 0.01, 2)
                        || (in_array($estadoCobroGuardado, ['PENDIENTE', 'PAGO_PARCIAL', 'COBRADO'], true)
                            && $estadoCobroGuardado !== $estadoCobroEsperado);
                    if ($inconsistente) {
                        $estadoCobro = 'INCONSISTENTE';
                    }
                    $fechaVencimiento = collect($notas)
                        ->pluck('fechaLimitePago')->filter()->sort()->first();
                    if (! $fechaVencimiento) {
                        $primeraFechaNota = collect($notas)->pluck('fecha')->filter()->sort()->first();
                        $fechaVencimiento = $primeraFechaNota
                            ? Carbon::parse($primeraFechaNota)->addDays(30)->toDateString()
                            : null;
                    }
                    $diasVencido = $fechaVencimiento && $saldo > 0.01
                        ? max(0, Carbon::parse($fechaVencimiento)->startOfDay()->diffInDays($hoy, false))
                        : 0;
                    $facturas[$key] = [
                        'ventaId' => $ventaId ?: null,
                        'fechaFactura' => substr((string) ($row['fecha'] ?? ''), 0, 10),
                        'numeroFactura' => trim((string) ($row['numeroFactura'] ?? '')) ?: 'Sin número',
                        'codigoOrden' => trim((string) ($row['codigoOrden'] ?? '')),
                        'cuf' => trim((string) ($row['cuf'] ?? '')),
                        'estadoFiscal' => strtoupper(trim((string) ($row['estadoFiscal'] ?? ''))),
                        'razonSocial' => $razonSocial ?: 'Sin razón social',
                        'nit' => trim((string) ($row['nit'] ?? '')) ?: 'Sin NIT',
                        'unidadCliente' => trim((string) ($row['empresaCodigoCliente'] ?? '')) ?: 'Sin unidad asignada',
                        'tiposServicio' => [],
                        'servicios' => [],
                        'totalFactura' => $totalFactura,
                        'multa' => $multa,
                        'multaDetalle' => $multaDetalle,
                        'retencionPorcentaje' => $retencionPorcentaje,
                        'retencion' => $retencion,
                        'netoCalculado' => $netoCalculado,
                        'netoACobrar' => $neto,
                        'calculoDifiere' => $calculoDifiere,
                        'pagado' => $pagado,
                        'saldoPendiente' => $saldo,
                        'estadoCobro' => $estadoCobro,
                        'estadoCobroGuardado' => $estadoCobroGuardado,
                        'inconsistenteCobro' => $inconsistente,
                        'estadoReporte' => $saldo > 0.01 && $diasVencido > 0 ? 'VENCIDO' : $estadoCobro,
                        'fechaVencimiento' => $fechaVencimiento,
                        'diasVencido' => $diasVencido,
                        'tieneNota' => count($notas) > 0,
                        'notas' => $notas,
                        'importeNotasTotal' => $importeNotasTotal,
                        'diferenciaNotasFactura' => $diferenciaNotasFactura,
                        'notasCoincidenFactura' => $notasCoincidenFactura,
                        'notasSinImporte' => $notasSinImporte,
                        'pagos' => collect($pagos)->map(fn ($pago) => [
                            'numero' => trim((string) ($pago['numeroPago'] ?? '')),
                            'fecha' => trim((string) ($pago['fechaPago'] ?? '')),
                            'importe' => round((float) ($pago['importePagado'] ?? 0), 2),
                            'registradoAt' => trim((string) ($pago['registradoAt'] ?? '')),
                            'registradoPorUserId' => $pago['registradoPorUserId'] ?? null,
                        ])->values()->all(),
                        'numeroDocumentoCobro' => trim((string) data_get($cobro, 'numeroDocumento', '')),
                        'fechaDocumentoCobro' => trim((string) data_get($cobro, 'fechaDocumento', '')),
                    ];
                }

                if (! empty($row['tipoServicio']) && ! in_array($row['tipoServicio'], $facturas[$key]['tiposServicio'], true)) {
                    $facturas[$key]['tiposServicio'][] = $row['tipoServicio'];
                }
                if (! empty($row['servicio']) && ! in_array($row['servicio'], $facturas[$key]['servicios'], true)) {
                    $facturas[$key]['servicios'][] = $row['servicio'];
                }
            }
        }

        $facturas = collect(array_values($facturas))
            ->filter(function (array $factura) use ($buscar, $estadoFiltro, $tipoFiltro): bool {
                if ($tipoFiltro !== 'TODOS' && ! in_array($tipoFiltro, $factura['tiposServicio'], true)) {
                    return false;
                }
                if ($estadoFiltro === 'VENCIDO' && $factura['estadoReporte'] !== 'VENCIDO') {
                    return false;
                }
                if ($estadoFiltro === 'SIN_NOTA' && ! empty($factura['notas'])) {
                    return false;
                }
                if ($estadoFiltro === 'SIN_RESPALDO' && (empty($factura['notas'])
                    || ! collect($factura['notas'])->contains(fn ($nota) => empty($nota['documentos'])))) {
                    return false;
                }
                if ($estadoFiltro === 'NOTA_SIN_IMPORTE' && (empty($factura['notas']) || empty($factura['notasSinImporte']))) {
                    return false;
                }
                if ($estadoFiltro === 'NOTA_DIFIERE' && (($factura['diferenciaNotasFactura'] ?? null) === null || ($factura['notasCoincidenFactura'] ?? false))) {
                    return false;
                }
                if ($estadoFiltro === 'CALCULO_DIFIERE' && empty($factura['calculoDifiere'])) {
                    return false;
                }
                if ($estadoFiltro !== 'TODOS' && $estadoFiltro !== 'VENCIDO' && $estadoFiltro !== 'SIN_NOTA' && $estadoFiltro !== 'SIN_RESPALDO' && $estadoFiltro !== 'NOTA_SIN_IMPORTE' && $estadoFiltro !== 'NOTA_DIFIERE' && $estadoFiltro !== 'CALCULO_DIFIERE' && $factura['estadoCobro'] !== $estadoFiltro) {
                    return false;
                }
                if ($buscar !== '') {
                    $notaSearch = collect($factura['notas'])->flatMap(fn ($nota) => array_merge(
                        [(string) ($nota['numero'] ?? ''), (string) ($nota['importe'] ?? '')],
                        (array) ($nota['documentos'] ?? [])
                    ))->implode(' ');
                    $pagoSearch = collect($factura['pagos'])->map(fn ($pago) => ($pago['numero'] ?? '').' '.($pago['importe'] ?? ''))->implode(' ');
                    $texto = $this->normalizeServiceReportSearch(implode(' ', [
                        $factura['razonSocial'], $factura['nit'], $factura['numeroFactura'],
                        $factura['unidadCliente'], $factura['cuf'], $factura['codigoOrden'] ?? '',
                        $factura['numeroDocumentoCobro'], $factura['multaDetalle']['numero'] ?? '',
                        $notaSearch, $pagoSearch, implode(' ', $factura['servicios']),
                    ]));
                    if (! str_contains($texto, $buscar)) {
                        return false;
                    }
                }

                return true;
            })
            ->values();

        $paymentUserIds = $facturas
            ->flatMap(fn ($factura) => collect($factura['pagos'] ?? [])->pluck('registradoPorUserId'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        $paymentUserNames = collect();
        if ($paymentUserIds->isNotEmpty() && Schema::hasTable('usuarios') && Schema::hasColumn('usuarios', 'id')) {
            $userColumns = ['id'];
            foreach (['name', 'alias'] as $column) {
                if (Schema::hasColumn('usuarios', $column)) {
                    $userColumns[] = $column;
                }
            }
            $paymentUserNames = DB::table('usuarios')
                ->whereIn('id', $paymentUserIds->all())
                ->get($userColumns)
                ->mapWithKeys(function ($user): array {
                    $name = trim((string) ($user->name ?? ''));
                    if ($name === '') {
                        $name = trim((string) ($user->alias ?? ''));
                    }

                    return [(int) $user->id => $name];
                });
        }
        if ($paymentUserNames->isNotEmpty()) {
            $facturas = $facturas->map(function (array $factura) use ($paymentUserNames): array {
                foreach ($factura['pagos'] as &$pago) {
                    $userId = (int) ($pago['registradoPorUserId'] ?? 0);
                    $pago['registradoPorNombre'] = $userId > 0 ? (string) ($paymentUserNames[$userId] ?? '') : '';
                }
                unset($pago);

                return $factura;
            })->values();
        }

        $facturas = $facturas->map(function (array $factura) use ($hoy): array {
            $saldo = (float) $factura['saldoPendiente'];
            if ($saldo <= 0.01) {
                $factura['tramoAntiguedad'] = 'COBRADA';
            } elseif (empty($factura['fechaVencimiento'])) {
                $factura['tramoAntiguedad'] = 'SIN_FECHA';
            } elseif ((int) $factura['diasVencido'] <= 0) {
                $factura['tramoAntiguedad'] = 'POR_VENCER';
            } elseif ((int) $factura['diasVencido'] <= 30) {
                $factura['tramoAntiguedad'] = 'VENCIDO_1_30';
            } elseif ((int) $factura['diasVencido'] <= 60) {
                $factura['tramoAntiguedad'] = 'VENCIDO_31_60';
            } elseif ((int) $factura['diasVencido'] <= 90) {
                $factura['tramoAntiguedad'] = 'VENCIDO_61_90';
            } else {
                $factura['tramoAntiguedad'] = 'VENCIDO_MAS_90';
            }

            $factura['observaciones'] = [];
            if (empty($factura['notas'])) {
                $factura['observaciones'][] = 'SIN_NOTA';
            }
            if (! empty($factura['notas']) && collect($factura['notas'])->contains(fn ($nota) => empty($nota['documentos']))) {
                $factura['observaciones'][] = 'SIN_RESPALDO_DOCUMENTAL';
            }
            if (! empty($factura['notas']) && ! empty($factura['notasSinImporte'])) {
                $factura['observaciones'][] = 'NOTA_SIN_IMPORTE';
            }
            if (($factura['diferenciaNotasFactura'] ?? null) !== null && empty($factura['notasCoincidenFactura'])) {
                $factura['observaciones'][] = 'NOTA_DIFIERE_DE_FACTURA';
            }
            if (! empty($factura['inconsistenteCobro'])) {
                $factura['observaciones'][] = 'INCONSISTENCIA_DE_COBRO';
            }
            if (! empty($factura['calculoDifiere'])) {
                $factura['observaciones'][] = 'CALCULO_DIFIERE';
            }

            return $factura;
        });

        $facturas = $facturas->sort(function (array $a, array $b): int {
            $clienteA = $this->normalizeServiceReportDescription($a['razonSocial'] ?? '');
            $clienteB = $this->normalizeServiceReportDescription($b['razonSocial'] ?? '');
            $porCliente = strcmp($clienteA, $clienteB);
            if ($porCliente !== 0) return $porCliente;

            $subgrupoA = mb_strtoupper(($a['nit'] ?? '').'|'.($a['unidadCliente'] ?? ''));
            $subgrupoB = mb_strtoupper(($b['nit'] ?? '').'|'.($b['unidadCliente'] ?? ''));
            $porSubgrupo = strcmp($subgrupoA, $subgrupoB);
            if ($porSubgrupo !== 0) return $porSubgrupo;

            $porSaldo = ((float) ($b['saldoPendiente'] ?? 0)) <=> ((float) ($a['saldoPendiente'] ?? 0));
            if ($porSaldo !== 0) return $porSaldo;

            $porVencimiento = strcmp((string) ($a['fechaVencimiento'] ?? '9999-12-31'), (string) ($b['fechaVencimiento'] ?? '9999-12-31'));
            return $porVencimiento !== 0 ? $porVencimiento : strnatcmp((string) $b['numeroFactura'], (string) $a['numeroFactura']);
        })->values();

        $tramos = [
            'sinFecha' => ['etiqueta' => 'Saldo sin nota/fecha de vencimiento', 'facturas' => 0, 'saldo' => 0.0],
            'porVencer' => ['etiqueta' => 'Por vencer / vigente', 'facturas' => 0, 'saldo' => 0.0],
            'vencido1a30' => ['etiqueta' => 'Vencido 1–30 días', 'facturas' => 0, 'saldo' => 0.0],
            'vencido31a60' => ['etiqueta' => 'Vencido 31–60 días', 'facturas' => 0, 'saldo' => 0.0],
            'vencido61a90' => ['etiqueta' => 'Vencido 61–90 días', 'facturas' => 0, 'saldo' => 0.0],
            'vencidoMas90' => ['etiqueta' => 'Vencido más de 90 días', 'facturas' => 0, 'saldo' => 0.0],
        ];
        $tramoKeys = [
            'SIN_FECHA' => 'sinFecha', 'POR_VENCER' => 'porVencer', 'VENCIDO_1_30' => 'vencido1a30',
            'VENCIDO_31_60' => 'vencido31a60', 'VENCIDO_61_90' => 'vencido61a90', 'VENCIDO_MAS_90' => 'vencidoMas90',
        ];
        foreach ($facturas as $factura) {
            $tramo = $tramoKeys[$factura['tramoAntiguedad'] ?? ''] ?? null;
            if (! $tramo) continue;
            $tramos[$tramo]['facturas']++;
            $tramos[$tramo]['saldo'] = round($tramos[$tramo]['saldo'] + (float) $factura['saldoPendiente'], 2);
        }

        $resumirFacturas = static function (Collection $rows) use ($tramoKeys): array {
            $summary = [
                'facturas' => $rows->count(),
                'totalFacturado' => round((float) $rows->sum('totalFactura'), 2),
                'totalMultas' => round((float) $rows->sum('multa'), 2),
                'retencionCalculada' => round((float) $rows->sum('retencion'), 2),
                'garantiaAcumulada' => round((float) $rows->where('estadoCobro', 'COBRADO')->sum('retencion'), 2),
                'netoCalculado' => round((float) $rows->sum('netoCalculado'), 2),
                'netoACobrar' => round((float) $rows->sum('netoACobrar'), 2),
                // Sum absolute differences only on flagged rows; opposite errors must not cancel each other in the audit total.
                'diferenciaNetoGuardado' => round((float) $rows
                    ->filter(fn ($row) => ! empty($row['calculoDifiere']))
                    ->sum(fn ($row) => abs((float) $row['netoACobrar'] - (float) $row['netoCalculado'])), 2),
                'totalPagado' => round((float) $rows->sum('pagado'), 2),
                'saldoPendiente' => round((float) $rows->sum('saldoPendiente'), 2),
                'saldoVencido' => round((float) $rows->where('estadoReporte', 'VENCIDO')->sum('saldoPendiente'), 2),
                'cantidadVencidas' => $rows->where('estadoReporte', 'VENCIDO')->count(),
                'sinNota' => $rows->filter(fn ($row) => empty($row['notas']))->count(),
                'sinNotaSaldo' => round((float) $rows->filter(fn ($row) => (float) $row['saldoPendiente'] > 0.01 && empty($row['notas']))->sum('saldoPendiente'), 2),
                'facturasParaRevisar' => $rows->filter(fn ($row) => ! empty($row['observaciones']))->count(),
                'saldoParaRevisar' => round((float) $rows->filter(fn ($row) => ! empty($row['observaciones']))->sum('saldoPendiente'), 2),
                'inconsistenciasCobro' => $rows->where('inconsistenteCobro', true)->count(),
                'facturasConNotasDiferentes' => $rows->filter(fn ($row) => ($row['diferenciaNotasFactura'] ?? null) !== null && empty($row['notasCoincidenFactura']))->count(),
                'facturasConNotaSinImporte' => $rows->where('notasSinImporte', true)->count(),
                'facturasConCalculoDiferente' => $rows->where('calculoDifiere', true)->count(),
                'facturasSinRespaldo' => $rows->filter(fn ($row) => ! empty($row['notas'])
                    && collect($row['notas'])->contains(fn ($nota) => empty($nota['documentos'])))->count(),
                'saldoSinRespaldo' => round((float) $rows->filter(fn ($row) => (float) $row['saldoPendiente'] > 0.01
                    && ! empty($row['notas'])
                    && collect($row['notas'])->contains(fn ($nota) => empty($nota['documentos'])))->sum('saldoPendiente'), 2),
            ];
            foreach ($tramoKeys as $tramo => $key) {
                $summary[$key.'Saldo'] = round((float) $rows->where('tramoAntiguedad', $tramo)->sum('saldoPendiente'), 2);
            }

            return $summary;
        };

        $clientesResumen = $facturas
            ->groupBy(fn ($factura) => mb_strtoupper($this->normalizeServiceReportDescription($factura['razonSocial'] ?? 'SIN RAZON SOCIAL')))
            ->map(function (Collection $filasCliente) use ($resumirFacturas): array {
                $subgrupos = $filasCliente
                    ->groupBy(fn ($factura) => mb_strtoupper(($factura['nit'] ?? 'SIN NIT').'|'.($factura['unidadCliente'] ?? 'Sin unidad asignada')))
                    ->map(function (Collection $filasSubgrupo) use ($resumirFacturas): array {
                        $primera = $filasSubgrupo->first();
                        return array_merge([
                            'nit' => $primera['nit'] ?? 'SIN NIT',
                            'unidadCliente' => $primera['unidadCliente'] ?? 'Sin unidad asignada',
                        ], $resumirFacturas($filasSubgrupo));
                    })
                    ->sortByDesc('saldoVencido')->values()->all();
                $primera = $filasCliente->first();

                return array_merge([
                    'razonSocial' => $primera['razonSocial'] ?? 'Sin razón social',
                    'nits' => $filasCliente->pluck('nit')->unique()->values()->all(),
                    'subgrupos' => $subgrupos,
                ], $resumirFacturas($filasCliente));
            })
            ->sort(function (array $a, array $b): int {
                $porVencido = ((float) $b['saldoVencido']) <=> ((float) $a['saldoVencido']);
                if ($porVencido !== 0) return $porVencido;
                $porSaldo = ((float) $b['saldoPendiente']) <=> ((float) $a['saldoPendiente']);
                return $porSaldo !== 0 ? $porSaldo : strnatcasecmp((string) $a['razonSocial'], (string) $b['razonSocial']);
            })
            ->values();

        $summary = [
            'facturas' => $facturas->count(),
            'clientes' => $clientesResumen->count(),
            'totalFacturado' => round((float) $facturas->sum('totalFactura'), 2),
            'totalMultas' => round((float) $facturas->sum('multa'), 2),
            'retencionCalculada' => round((float) $facturas->sum('retencion'), 2),
            'garantiaAcumulada' => round((float) $facturas->where('estadoCobro', 'COBRADO')->sum('retencion'), 2),
            'netoCalculado' => round((float) $facturas->sum('netoCalculado'), 2),
            'netoACobrar' => round((float) $facturas->sum('netoACobrar'), 2),
            // Show the gross discrepancy total so opposite-sign errors cannot hide in the global figure.
            'diferenciaNetoGuardado' => round((float) $facturas
                ->filter(fn ($row) => ! empty($row['calculoDifiere']))
                ->sum(fn ($row) => abs((float) $row['netoACobrar'] - (float) $row['netoCalculado'])), 2),
            'totalPagado' => round((float) $facturas->sum('pagado'), 2),
            'saldoPendiente' => round((float) $facturas->sum('saldoPendiente'), 2),
            'saldoVencido' => round((float) $facturas->where('estadoReporte', 'VENCIDO')->sum('saldoPendiente'), 2),
            'cantidadVencidas' => $facturas->where('estadoReporte', 'VENCIDO')->count(),
            'pendientes' => $facturas->where('estadoCobro', 'PENDIENTE')->count(),
            'parciales' => $facturas->where('estadoCobro', 'PAGO_PARCIAL')->count(),
            'cobradas' => $facturas->where('estadoCobro', 'COBRADO')->count(),
            'facturasSinNota' => $facturas->filter(fn ($row) => empty($row['notas']))->count(),
            'saldoSinNota' => round((float) $facturas->filter(fn ($row) => (float) $row['saldoPendiente'] > 0.01 && empty($row['notas']))->sum('saldoPendiente'), 2),
            'facturasParaRevisar' => $facturas->filter(fn ($row) => ! empty($row['observaciones']))->count(),
            'saldoParaRevisar' => round((float) $facturas->filter(fn ($row) => ! empty($row['observaciones']))->sum('saldoPendiente'), 2),
            'inconsistenciasCobro' => $facturas->where('inconsistenteCobro', true)->count(),
            'facturasConNotasDiferentes' => $facturas->filter(fn ($row) => ($row['diferenciaNotasFactura'] ?? null) !== null && empty($row['notasCoincidenFactura']))->count(),
            'facturasConNotaSinImporte' => $facturas->where('notasSinImporte', true)->count(),
            'facturasConCalculoDiferente' => $facturas->where('calculoDifiere', true)->count(),
            'facturasSinRespaldo' => $facturas->filter(fn ($row) => ! empty($row['notas'])
                && collect($row['notas'])->contains(fn ($nota) => empty($nota['documentos'])))->count(),
            'saldoSinRespaldo' => round((float) $facturas->filter(fn ($row) => (float) $row['saldoPendiente'] > 0.01
                && ! empty($row['notas'])
                && collect($row['notas'])->contains(fn ($nota) => empty($nota['documentos'])))->sum('saldoPendiente'), 2),
            'tramosAntiguedad' => $tramos,
        ];

        $user = Auth::guard('api')->user() ?? $request->user();
        $generatedAt = now();
        $generatedBy = trim((string) data_get($user, 'nombre', data_get($user, 'name', data_get($user, 'email', 'Usuario SAFE'))));
        $token = Str::random(48);
        $code = 'TES-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
        $snapshot = [
            'codigo' => $code,
            'generadoAt' => $generatedAt->toIso8601String(),
            'generadoPor' => $generatedBy,
            'periodo' => ['desde' => $fechaInicio, 'hasta' => $fechaFin],
            'filtros' => [
                'buscar' => trim((string) ($validated['buscar'] ?? '')),
                'numeroFactura' => trim((string) ($validated['numeroFactura'] ?? '')),
                'importeFactura' => $validated['importeFactura'] ?? null,
                'estadoCobro' => $estadoFiltro,
                'tipoServicio' => $tipoFiltro,
            ],
            'resumen' => $summary,
            'clientes' => $clientesResumen->all(),
            'facturas' => $facturas->all(),
        ];
        $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $snapshotHash = hash('sha256', $snapshotJson);

        DB::table('reportes_tesoreria_cortes')->insert([
            'codigo' => $code,
            'token_hash' => hash('sha256', $token),
            'snapshot_hash' => $snapshotHash,
            'snapshot_json' => $snapshotJson,
            'generado_por_user_id' => $user->id ?? null,
            'generado_por_nombre' => $generatedBy,
            'generado_por_email' => trim((string) ($user->email ?? '')) ?: null,
            'created_at' => $generatedAt,
            'updated_at' => $generatedAt,
        ]);

        return response()->json([
            'reporte' => $snapshot,
            'codigo' => $code,
            'snapshotHash' => $snapshotHash,
            'verificationUrl' => route('reportes.tesoreria.verificar', ['token' => $token]),
        ]);
    }

    public function verificarReporteTesoreria(string $token)
    {
        if (! Schema::hasTable('reportes_tesoreria_cortes')) {
            abort(404);
        }

        $corte = DB::table('reportes_tesoreria_cortes')
            ->where('token_hash', hash('sha256', $token))
            ->first();
        if (! $corte) {
            abort(404);
        }

        $snapshotJson = (string) $corte->snapshot_json;
        $snapshot = json_decode($snapshotJson, true);
        $integridadValida = is_array($snapshot)
            && hash_equals((string) $corte->snapshot_hash, hash('sha256', $snapshotJson));

        return response()->view('facturacion.verificacion-tesoreria', [
            'snapshot' => is_array($snapshot) ? $snapshot : [],
            'codigo' => (string) $corte->codigo,
            'snapshotHash' => (string) $corte->snapshot_hash,
            'integridadValida' => $integridadValida,
        ], $integridadValida ? 200 : 409)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function reporteServiciosContratoDetalle(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $nit = trim((string) ($request->query('nit', $request->input('nit', ''))));
        $razonSocial = trim((string) ($request->query('razonSocial', $request->input('razonSocial', ''))));
        $unidadParam = $request->query('empresaCodigoCliente', $request->input('empresaCodigoCliente'));
        $filtrarUnidad = $request->query->has('empresaCodigoCliente') || $request->request->has('empresaCodigoCliente');

        if ($nit === '' && $razonSocial === '') {
            return response()->json([
                'message' => 'Debes enviar el NIT o la razon social del cliente.',
            ], 422);
        }

        $report = $this->buildContractCustomerReportFromVentas(
            $this->mergedServiceReportVentaStream($filters, false, false, true, true)
        );
        $targetNit = mb_strtoupper($nit);
        $targetRazonSocial = mb_strtoupper($this->normalizeServiceReportDescription($razonSocial));

        $empresa = collect($report['clientes'] ?? [])
            ->first(function ($item) use ($targetNit, $targetRazonSocial) {
                $itemNit = mb_strtoupper(trim((string) ($item['nit'] ?? '')));
                $itemRazonSocial = mb_strtoupper($this->normalizeServiceReportDescription((string) ($item['razonSocial'] ?? '')));

                if ($targetRazonSocial !== '') {
                    return $itemRazonSocial === $targetRazonSocial;
                }

                $itemNits = array_map('mb_strtoupper', (array) ($item['nits'] ?? [$itemNit]));
                return $targetNit !== '' && in_array($targetNit, $itemNits, true);
            });

        $detalle = $empresa;
        if ($empresa && $targetNit !== '' && $targetNit !== 'VARIOS') {
            $subgrupos = collect($empresa['subgrupos'] ?? [])->filter(function ($item) use ($targetNit, $filtrarUnidad, $unidadParam) {
                if (mb_strtoupper(trim((string) ($item['nit'] ?? ''))) !== $targetNit) {
                    return false;
                }

                if (! $filtrarUnidad) {
                    return true;
                }

                $itemUnidad = mb_strtoupper(trim((string) ($item['empresaCodigoCliente'] ?? '')));
                $targetUnidad = mb_strtoupper(trim((string) $unidadParam));
                return $targetUnidad === '__SIN_UNIDAD__' ? $itemUnidad === '' : $itemUnidad === $targetUnidad;
            })->values();

            if ($subgrupos->isEmpty()) {
                $detalle = null;
            } elseif ($subgrupos->count() === 1) {
                $subgrupo = $subgrupos->first();
                $detalle = array_merge($empresa, $subgrupo, [
                    'razonSocial' => $empresa['razonSocial'],
                    'nits' => $subgrupo['nit'] === 'SIN NIT' ? [] : [$subgrupo['nit']],
                    'subgrupos' => [$subgrupo],
                    'rows' => $subgrupo['rows'] ?? [],
                ]);
            } else {
                $detalle = array_merge($empresa, [
                    'nit' => $targetNit,
                    'nits' => $targetNit === 'SIN NIT' ? [] : [$targetNit],
                    'subgrupos' => $subgrupos->all(),
                    'rows' => $subgrupos->flatMap(fn ($subgrupo) => $subgrupo['rows'] ?? [])->values()->all(),
                    'cantidadVentas' => (int) $subgrupos->sum('cantidadVentas'),
                    'cantidadDetalles' => (int) $subgrupos->sum('cantidadDetalles'),
                    'totalCantidad' => round((float) $subgrupos->sum('totalCantidad'), 2),
                    'totalMonto' => round((float) $subgrupos->sum('totalMonto'), 2),
                    'totalMontoDetalle' => round((float) $subgrupos->sum('totalMontoDetalle'), 2),
                    'totalMontoAjusteCabeceraDetalle' => round((float) $subgrupos->sum('totalMontoAjusteCabeceraDetalle'), 2),
                ]);
            }
        }

        if (! $detalle) {
            return response()->json([
                'message' => 'No se encontro el cliente solicitado para los filtros enviados.',
                'nit' => $nit,
                'razonSocial' => $razonSocial,
            ], 404);
        }

        $detalle['rows'] = collect($detalle['rows'] ?? [])
            ->sortByDesc(fn ($row) => strtotime((string) ($row['fecha'] ?? '1970-01-01 00:00:00')) ?: 0)
            ->values()
            ->all();
        $detalle['retencionPorcentaje'] = $this->retencionServiciosContratoPorcentaje($detalle['razonSocial'] ?? $razonSocial);
        $detalle['garantiasAnuales'] = $this->garantiasAnualesServiciosContrato($empresa['rows'] ?? []);

        return response()->json([
            'filters' => $filters,
            'cliente' => $detalle,
        ]);
    }

    private function garantiasAnualesServiciosContrato(array $rows): array
    {
        return collect($rows)
            ->filter(fn ($row) => ($row['ventaId'] ?? 0) > 0
                && preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($row['fecha'] ?? ''))
                && data_get($row, 'contratoCobro.estado') === 'COBRADO'
                && (float) data_get($row, 'contratoCobro.retencionImporte', 0) > 0.0)
            ->unique('ventaId')
            ->groupBy(fn ($row) => (int) substr($row['fecha'], 0, 4))
            ->map(fn ($facturas, $gestion) => [
                'gestion' => (int) $gestion,
                'cantidadFacturas' => $facturas->count(),
                'importeRetenido' => round((float) $facturas->sum('contratoCobro.retencionImporte'), 2),
            ])
            ->sortKeysDesc()
            ->values()
            ->all();
    }

    public function guardarRetencionServiciosContrato(Request $request)
    {
        if (! Schema::hasTable('servicios_contrato_clientes')) {
            return response()->json([
                'ok' => false,
                'message' => 'Aplica la migración de retenciones de servicios contrato antes de guardar.',
            ], 409);
        }

        $validated = $request->validate([
            'razonSocial' => ['required', 'string', 'max:255'],
            'retencionPorcentaje' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $razonSocial = trim($validated['razonSocial']);
        if ($razonSocial === '') {
            throw ValidationException::withMessages([
                'razonSocial' => 'La razón social del cliente es obligatoria.',
            ]);
        }

        $user = Auth::guard('api')->user() ?? $request->user();
        $now = now();
        $key = $this->serviciosContratoClienteKey($razonSocial);
        $retencionValues = [
            'razon_social' => $razonSocial,
            'retencion_porcentaje' => round((float) $validated['retencionPorcentaje'], 4),
            'actualizado_por_user_id' => $user->id ?? null,
            'actualizado_por_nombre' => trim((string) data_get($user, 'nombre', data_get($user, 'name', data_get($user, 'email', '')))) ?: null,
            'updated_at' => $now,
        ];
        DB::table('servicios_contrato_clientes')->upsert(
            [$retencionValues + ['cliente_key' => $key, 'created_at' => $now]],
            ['cliente_key'],
            array_keys($retencionValues)
        );

        return response()->json([
            'ok' => true,
            'razonSocial' => $razonSocial,
            'retencionPorcentaje' => round((float) $validated['retencionPorcentaje'], 4),
            'message' => (float) $validated['retencionPorcentaje'] > 0
                ? 'Retención del cliente guardada correctamente.'
                : 'Cliente guardado sin retención.',
        ]);
    }

    public function reporteKardexPdf(Request $request): HttpResponse
    {
        $filters=$this->resolveIdentityFilters($request,$this->validateVentaReportFilters($request));
        $rows=iterator_to_array($this->financialReportRows($filters),false);
        $report=FinancialReport::build($rows,0);
        usort($rows,fn($a,$b)=>strcmp($b['fecha']??'', $a['fecha']??''));
        $options=new Options(); $options->set('isRemoteEnabled',false); $options->set('defaultFont','DejaVu Sans');
        $pdf=new Dompdf($options);
        $pdf->loadHtml(view('facturacion.auditoria-financiera-pdf',['rows'=>$rows,'report'=>$report,'filters'=>$filters,'generatedAt'=>now()])->render(),'UTF-8');
        $pdf->setPaper('A4','landscape'); $pdf->render();
        return response($pdf->output(),200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="auditoria-financiera.pdf"']);
    }

    private function mergedVentasForServiceReport(array $filters, bool $includeAnnulled = false): Collection
    {
        $cartQuery = Schema::hasTable('facturacion_carts')
            ? $this->buildFacturacionCartReportQuery($filters)
            : null;

        if ($cartQuery && ! $includeAnnulled) {
            $cartQuery->whereRaw("upper(coalesce(estado_emision, '')) not in ('ANULADA', 'ANULADO')");
        }

        $cartRows = $cartQuery
            ? $cartQuery
                ->orderByDesc('emitido_en')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
            : collect();

        $cartIds = $cartRows
            ->pluck('id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        $ventasQuery = $this->applyVentaFilters(Venta::query(), $filters);
        if ($includeAnnulled) {
            $ventasQuery->where(function ($statusQuery) {
                $statusQuery->whereRaw("upper(coalesce(estado_sufe, '')) in ('PROCESADA', 'REGISTRADA_OFICIAL', 'ANULADA', 'ANULADO', 'ANULACION_SOLICITADA')");

                if (Schema::hasColumn('ventas', 'anulada_at')) {
                    $statusQuery->orWhereNotNull('anulada_at');
                }
            });
        } else {
            $ventasQuery->whereRaw("upper(coalesce(estado_sufe, '')) in ('PROCESADA', 'REGISTRADA_OFICIAL')");
        }
        if ($cartIds !== []) {
            $ventasQuery->where(function ($query) use ($cartIds) {
                $query->whereNotIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
                    ->orWhereNull('origen_venta_tipo')
                    ->orWhereNotIn('origen_venta_id', $cartIds);
            });
        }

        $ventas = $ventasQuery
            ->latest('created_at')
            ->get(array_values(array_filter([
                'id',
                'created_at',
                'codigoOrden',
                'codigoSeguimiento',
                'numero_factura',
                'origen_venta_id',
                'origen_venta_tipo',
                'origen_usuario_id',
                'origen_usuario_nombre',
                $this->hasOrigenUsuarioEmailColumn() ? 'origen_usuario_email' : null,
                $this->hasOrigenUsuarioAliasColumn() ? 'origen_usuario_alias' : null,
                $this->hasOrigenUsuarioCarnetColumn() ? 'origen_usuario_carnet' : null,
                'origen_sucursal_id',
                'origen_sucursal_nombre',
                $this->hasOrigenSucursalCodigoColumn() ? 'origen_sucursal_codigo' : null,
                'codigoSucursal',
                'puntoVenta',
                'razonSocial',
                'documentoIdentidad',
                'codigoCliente',
                'total',
                'metodoPago',
                'estado_sufe',
                'tipo_emision_sufe',
                'cuf',
                'url_pdf',
                'url_xml',
                'observacion_sufe',
                'fecha_notificacion_sufe',
                'departamento',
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
            ])));

        $detalleMaps = $this->detalleMapsFromRows($ventas);
        $itemsCountMaps = $this->itemsCountMapsFromRows($ventas);
        $seguimientos = $ventas->pluck('codigoSeguimiento')->all();
        $notificationsMap = $this->latestNotificationsMapFromSeguimientos($seguimientos);
        $emissionNotificationsMap = $this->latestNotificationsMapFromSeguimientos($seguimientos, 'EMISION');
        $numeroFacturaMap = $this->numeroFacturaMapFromSeguimientos($ventas->pluck('codigoSeguimiento')->all());
        $numeroFacturaBridgeMap = $this->numeroFacturaMapFromBridgeCartRows($ventas);
        $bridgeCartMetaMap = $this->bridgeCartMetaMapFromVentasRows($ventas, true);

        $list = $ventas->map(function (Venta $venta) use ($detalleMaps, $itemsCountMaps, $notificationsMap, $emissionNotificationsMap, $numeroFacturaMap, $numeroFacturaBridgeMap, $bridgeCartMetaMap, $includeAnnulled) {
            $ventaId = (int) $venta->id;
            $cartId = (int) ($venta->origen_venta_id ?? 0);
            $bridgeCart = $bridgeCartMetaMap[$cartId] ?? null;
            $codigoSeguimiento = trim((string) ($venta->codigoSeguimiento ?? ''));
            $notification = $codigoSeguimiento !== '' ? ($notificationsMap[$codigoSeguimiento] ?? null) : null;
            $emissionNotification = $codigoSeguimiento !== '' ? ($emissionNotificationsMap[$codigoSeguimiento] ?? null) : null;
            $status = $this->protocolStatusFromVentaNotification($venta, $notification, $emissionNotification);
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

            $payload = [
                'id' => $venta->id,
                'fecha' => optional($venta->created_at)->format('Y-m-d H:i:s'),
                'codigoOrden' => $venta->codigoOrden,
                'codigoSeguimiento' => $venta->codigoSeguimiento,
                'numeroFactura' => $numeroFactura !== '' ? $numeroFactura : null,
                'numero_factura' => $numeroFactura !== '' ? $numeroFactura : null,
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
                'status' => $status,
            ];

            if ($includeAnnulled) {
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

        $cartItemsMap = $this->facturacionCartItemsMapFromRows($cartRows);
        $cartFiscalBackfillMap = $this->facturacionCartFiscalBackfillMap($cartRows);
        $cartNotificationBackfillMap = $this->facturacionCartNotificationBackfillMap(
            $cartRows->map(fn ($cart) => (string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')))
                ->filter()
                ->values()
                ->all()
        );

        $cartPayloads = $cartRows
            ->map(fn ($cart) => $this->mapFacturacionCartToVentaPayload(
                $cart,
                $cartItemsMap[(int) $cart->id] ?? [],
                $cartFiscalBackfillMap[(int) $cart->id] ?? null,
                $cartNotificationBackfillMap[(string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? ''))] ?? null
            ))
            ->map(function (array $payload) use ($cartFiscalBackfillMap, $includeAnnulled) {
                if (! $includeAnnulled) {
                    return $payload;
                }

                $cartId = (string) ($payload['cartId'] ?? 0);
                $linkedVenta = (array) data_get($cartFiscalBackfillMap, $cartId, []);
                $payload['estado_sufe'] = strtoupper(trim((string) ($linkedVenta['estado_sufe'] ?? '')));
                $payload['anulada_at'] = $linkedVenta['anulada_at'] ?? data_get($payload, 'anulacion.anuladaAt');

                return $payload;
            })
            ->reject(fn (array $payload) => $this->shouldExcludeCartFromServiceReport($payload, $cartFiscalBackfillMap, $includeAnnulled))
            ->values();

        $merged = $list
            ->concat($cartPayloads)
            ->map(function (array $row) use ($includeAnnulled) {
                if (! $includeAnnulled) {
                    return $row;
                }

                $row['anulada'] = $this->isServiceReportAnnulled($row);
                $row['estadoFiscal'] = $this->serviceReportFiscalStatus($row);
                $row['estadoPago'] = trim((string) ($row['estado_pago'] ?? '')) !== ''
                    ? strtolower(trim((string) $row['estado_pago']))
                    : null;
                $row['medioPago'] = FinancialSale::classify($row)['medioPago'];
                $row['incluidaEnTotales'] = ! $row['anulada'];

                return $row;
            })
            ->sortByDesc(function ($row) {
                return strtotime((string) ($row['fecha'] ?? '1970-01-01 00:00:00')) ?: 0;
            })
            ->values();

        $regionalLookupRows = $merged->map(fn ($row) => [
            'origen_sucursal_codigo' => data_get($row, 'sucursal.codigoSucursal'),
            'codigoSucursal' => data_get($row, 'sucursal.codigoSucursal'),
        ]);
        $regionalMap = $this->kardexRegionalMap($regionalLookupRows);

        return $merged->map(function (array $row) use ($regionalMap) {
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

    private function shouldExcludeCartFromServiceReport(array $payload, array $cartFiscalBackfillMap, bool $includeAnnulled = false): bool
    {
        $cartId = (int) ($payload['cartId'] ?? 0);
        $linkedVenta = (array) data_get($cartFiscalBackfillMap, (string) $cartId, []);
        $linkedStatus = strtoupper(trim((string) ($linkedVenta['estado_sufe'] ?? '')));
        $paymentStatus = strtolower(trim((string) ($payload['estado_pago'] ?? '')));
        $statusKey = strtoupper(trim((string) data_get($payload, 'status.key', '')));
        $paymentMethod = strtolower(trim((string) ($payload['metodo_pago'] ?? '')));
        $contingency = FinancialSale::hasContingencyDocument(array_merge($payload, [
            'estado_sufe' => $linkedStatus ?: data_get($payload, 'respuesta_emision.estadoSufe', ''),
        ]));

        if (! $includeAnnulled) {
            $emissionChannel = strtolower(trim((string) ($payload['canal_emision'] ?? '')));
            $isQr = $paymentMethod === 'qr' || $emissionChannel === 'qr';
            $isCash = ! $isQr && in_array($paymentMethod, ['', 'efectivo', 'cash'], true);
            $isInvoiced = $contingency || in_array($linkedStatus, self::REPORT_ACTIVE_FISCAL_STATES, true)
                || in_array($statusKey, ['FACTURADA', 'PROCESADO', 'REGISTRADA_OFICIAL', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true);

            return ! $isInvoiced
                || (! $isQr && ! $isCash)
                || ($isQr && $paymentStatus !== 'pagado')
                || in_array($linkedStatus, ['ANULADA', 'ANULADO'], true)
                || in_array($paymentStatus, ['cancelado', 'fallido'], true)
                || $statusKey === 'QR_ANULADO';
        }

        $isQr = $this->isQrPaymentRow($payload);
        $isCash = ! $isQr && in_array($paymentMethod, ['', 'efectivo', 'cash'], true);
        $isInvoiced = $contingency || in_array($linkedStatus, self::REPORT_ACTIVE_FISCAL_STATES, true)
            || in_array($statusKey, ['FACTURADA', 'PROCESADO', 'REGISTRADA_OFICIAL', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true);
        $isAnnulled = $this->isServiceReportAnnulled(array_merge($payload, [
            'estado_sufe' => $linkedStatus !== '' ? $linkedStatus : ($payload['estado_sufe'] ?? ''),
        ]));

        if (! $isQr && ! $isCash) {
            return true;
        }

        if (! $isAnnulled && (in_array($paymentStatus, ['cancelado', 'fallido'], true) || $statusKey === 'QR_ANULADO')) {
            return true;
        }

        if ($isAnnulled) {
            return false;
        }

        return ! $isInvoiced || ($isQr && $paymentStatus !== 'pagado');
    }

    private function isServiceReportAnnulled(array $payload): bool
    {
        return in_array(FinancialSale::fiscalState($payload), FinancialSale::ANNULLED, true);
    }

    private function serviceReportFiscalStatus(array $payload): ?string
    {
        return FinancialSale::fiscalState($payload);
    }

    private function serviceReportTotalExclusionReason(array $venta): ?string
    {
        return FinancialSale::classify($venta)['motivoExclusion'];
    }

    /** Comparar con el informe de servicios sobre la misma lectura, sin otra consulta de ventas. */
    public function controlDireccionComercial(string $desde, string $hasta, callable $registrar, bool $porServicio = false): array
    {
        $ventas = $this->mergedServiceReportVentaStream(['fechaInicio' => $desde, 'fechaFin' => $hasta], true);
        $entrada = (function () use ($ventas, $registrar) {
            foreach ($ventas as $venta) {
                $registrar($venta, fn (string $texto) => $this->serviceGroupLabel($texto));
                yield $venta;
            }
        })();

        $reporte = $this->buildServiceReportFromVentas($entrada, false);
        return $porServicio ? $reporte : $reporte['resumen'];
    }

    private function buildServiceReportFromVentas(
        iterable $ventas,
        bool $includeRows = true,
        ?string $onlyService = null,
        ?callable $rowWriter = null,
        ?array $onlyServices = null,
        array $saleCountFilters = [],
        bool $includeAnnulledRowsOnly = false,
        string $annulledRowsRegional = ''
    ): array
    {
        $grouped = [];
        $cantidadVentas = 0;
        $cantidadVentasIncluidas = 0;
        $cantidadVentasNoIncluidas = 0;
        $cantidadVentasAnuladas = 0;
        $onlyServiceKey = $onlyService !== null ? mb_strtoupper($onlyService) : null;
        $onlyServiceKeys = $onlyServices !== null ? array_fill_keys($onlyServices, true) : null;
        $excludedCountGroups = array_fill_keys($saleCountFilters['excludeGroups'] ?? [], true);
        $includedCountGroups = array_fill_keys($saleCountFilters['includeGroups'] ?? [], true);
        $excludedCountUsers = array_fill_keys(array_map(
            fn ($name) => $this->normalizeServiceReportSearch((string) $name),
            $saleCountFilters['excludeUsers'] ?? []
        ), true);
        $countRegional = $this->normalizeServiceReportCountRegional((string) ($saleCountFilters['regional'] ?? ''));

        foreach ($ventas as $venta) {
            $venta = is_array($venta) ? $venta : (array) $venta;
            $isAnnulled = (bool) ($venta['anulada'] ?? $this->isServiceReportAnnulled($venta));
            $medioPago = (string) ($venta['medioPago'] ?? FinancialSale::classify($venta)['medioPago']);
            $detalleOriginal = (array) ($venta['detalle'] ?? []);
            $serviciosOriginales = collect($detalleOriginal)
                ->reject(fn ($item) => strtolower(trim((string) data_get($item, 'tipoLinea', ''))) === 'conciliacion')
                ->map(function ($item) {
                    $item = is_array($item) ? $item : (array) $item;
                    $descripcion = $this->normalizeServiceReportDescription(
                        $item['descripcion'] ?? $item['nombre_servicio'] ?? $item['titulo'] ?? 'SIN DETALLE'
                    );

                    return $this->serviceGroupLabel($descripcion);
                })
                ->unique(fn ($servicio) => mb_strtoupper($servicio))
                ->values();
            // When every source line belongs to one service, the invoice-header
            // adjustment can be assigned there without inventing a new service.
            $servicioAjuste = $serviciosOriginales->count() === 1 ? $serviciosOriginales->first() : null;
            $detalle = FinancialSale::reconciledDetails($venta);
            $exclusionReason = $isAnnulled ? 'ANULADA' : $this->serviceReportTotalExclusionReason($venta);
            $includedInSoldTotal = ! $isAnnulled && $exclusionReason === null;
            $nit = trim((string) (
                $venta['documentoIdentidad']
                ?? $venta['numero_documento']
                ?? data_get($venta, 'cliente.documentoIdentidad', '')
            ));
            $razonSocial = trim((string) (
                $venta['razonSocial']
                ?? $venta['razon_social']
                ?? data_get($venta, 'cliente.razonSocial', '')
            ));
            $saleMatched = false;
            $saleCountMatched = false;
            $saleIncluded = false;
            $saleNotIncluded = false;
            $seenSaleGroups = [];
            $seenRegionalGroups = [];
            $seenPersonGroups = [];

            foreach ($detalle as $item) {
                $item = is_array($item) ? $item : (array) $item;
                $descripcion = $this->normalizeServiceReportDescription(
                    $item['descripcion'] ?? $item['nombre_servicio'] ?? $item['titulo'] ?? 'SIN DETALLE'
                );
                $esAjusteConciliacion = strtolower(trim((string) ($item['tipoLinea'] ?? ''))) === 'conciliacion';
                $servicio = $esAjusteConciliacion && $servicioAjuste !== null
                    ? $servicioAjuste
                    : ($esAjusteConciliacion ? 'AJUSTE CABECERA/DETALLE' : $this->serviceGroupLabel($descripcion));
                $groupKey = mb_strtoupper($servicio);
                if ($onlyServiceKey !== null && $groupKey !== $onlyServiceKey) {
                    continue;
                }
                if ($onlyServiceKeys !== null && ! isset($onlyServiceKeys[$groupKey])) {
                    continue;
                }
                $saleMatched = true;
                $countGroup = $this->serviceReportCountGroup($groupKey);
                $regional = $this->normalizeServiceReportCountRegional((string) data_get($venta, 'regional.nombre', ''));
                $userName = $this->normalizeServiceReportSearch((string) data_get($venta, 'usuario.nombre', ''));
                $countGroupAllowed = ($includedCountGroups === [] || isset($includedCountGroups[$countGroup]))
                    && ! isset($excludedCountGroups[$countGroup]);
                $countRegionalAllowed = $countRegional === '' || $regional === $countRegional;
                $countUserAllowed = ! isset($excludedCountUsers[$userName]);
                if ($countGroupAllowed && $countRegionalAllowed && $countUserAllowed) {
                    $saleCountMatched = true;
                }
                $cantidad = (float) ($item['cantidad'] ?? 0);
                $precio = (float) ($item['precio'] ?? ($item['monto_base'] ?? 0));
                $totalLinea = (float) ($item['total_linea'] ?? ($cantidad * $precio));
                $fecha = (string) ($venta['fecha'] ?? '');

                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'servicio' => $servicio,
                        'cantidadVentas' => 0,
                        'cantidadVentasAnuladas' => 0,
                        'cantidadVentasIncluidasEnTotalVendido' => 0,
                        'cantidadVentasNoIncluidasEnTotalVendido' => 0,
                        'cantidadDetalles' => 0,
                        'cantidadDetallesAnuladas' => 0,
                        'totalCantidad' => 0.0,
                        'totalCantidadAnulada' => 0.0,
                        'totalMonto' => 0.0,
                        'totalMontoDetalle' => 0.0,
                        'totalMontoAjusteCabeceraDetalle' => 0.0,
                        'totalMontoVendido' => 0.0,
                        'totalMontoNoIncluidoEnTotalVendido' => 0.0,
                        'totalMontoAnulado' => 0.0,
                        'totalMontoAnuladoDetalle' => 0.0,
                        'totalMontoAnuladoAjusteCabeceraDetalle' => 0.0,
                        'ultimaFecha' => '',
                        'descripciones' => [],
                        'nits' => [],
                        'rows' => [],
                        'auditoriaMediosPago' => [],
                        'dimensionesRegional' => [],
                        'dimensionesPersona' => [],
                    ];
                }

                if (! isset($seenSaleGroups[$groupKey])) {
                    $seenSaleGroups[$groupKey] = true;
                    if ($isAnnulled) {
                        $grouped[$groupKey]['cantidadVentasAnuladas']++;
                    } else {
                        $grouped[$groupKey]['cantidadVentas']++;
                        if ($includedInSoldTotal) {
                            $grouped[$groupKey]['cantidadVentasIncluidasEnTotalVendido']++;
                        } else {
                            $grouped[$groupKey]['cantidadVentasNoIncluidasEnTotalVendido']++;
                        }
                    }
                }

                if ($nit !== '') {
                    $grouped[$groupKey]['nits'][$nit] = $nit;
                }

                if ($isAnnulled) {
                    if ($esAjusteConciliacion) {
                        $grouped[$groupKey]['totalMontoAnuladoAjusteCabeceraDetalle'] += $totalLinea;
                    } else {
                        $grouped[$groupKey]['cantidadDetallesAnuladas']++;
                        $grouped[$groupKey]['totalCantidadAnulada'] += $cantidad;
                        $grouped[$groupKey]['totalMontoAnuladoDetalle'] += $totalLinea;
                    }
                    $grouped[$groupKey]['totalMontoAnulado'] += $totalLinea;
                } else {
                    if ($esAjusteConciliacion) {
                        $grouped[$groupKey]['totalMontoAjusteCabeceraDetalle'] += $totalLinea;
                    } else {
                        $grouped[$groupKey]['cantidadDetalles']++;
                        $grouped[$groupKey]['totalCantidad'] += $cantidad;
                        $grouped[$groupKey]['totalMontoDetalle'] += $totalLinea;
                    }
                    $grouped[$groupKey]['totalMonto'] += $totalLinea;
                    if ($includedInSoldTotal) {
                        $grouped[$groupKey]['totalMontoVendido'] += $totalLinea;
                        $saleIncluded = true;
                    } else {
                        $grouped[$groupKey]['totalMontoNoIncluidoEnTotalVendido'] += $totalLinea;
                        $saleNotIncluded = true;
                    }

                    $dimensionRow = [
                        'ventaId' => $venta['id'] ?? null,
                        'codigoSeguimiento' => $venta['codigoSeguimiento'] ?? null,
                        'codigoOrden' => $venta['codigoOrden'] ?? null,
                        'regional' => $venta['regional'] ?? null,
                        'usuario' => $venta['usuario'] ?? null,
                        'sucursal' => $venta['sucursal'] ?? null,
                        'medioPago' => $medioPago,
                        'cantidad' => $cantidad,
                        'totalLinea' => $totalLinea,
                        'incluidaEnTotalVendido' => $includedInSoldTotal,
                    ];
                    $regionalKey = $groupKey.'|'.$this->serviceReportDimensionKey($dimensionRow, 'regional');
                    $personKey = $groupKey.'|'.$this->serviceReportDimensionKey($dimensionRow, 'persona');
                    $this->addServiceReportDimensionRow(
                        $grouped[$groupKey]['dimensionesRegional'],
                        $dimensionRow,
                        'regional',
                        ! isset($seenRegionalGroups[$regionalKey])
                    );
                    $this->addServiceReportDimensionRow(
                        $grouped[$groupKey]['dimensionesPersona'],
                        $dimensionRow,
                        'persona',
                        ! isset($seenPersonGroups[$personKey])
                    );
                    $seenRegionalGroups[$regionalKey] = true;
                    $seenPersonGroups[$personKey] = true;
                }

                if ($includeAnnulledRowsOnly) {
                    $paymentStatus = strtoupper(trim((string) (
                        $venta['estadoPago'] ?? $venta['estado_pago'] ?? ''
                    )));
                    $auditCancelled = $isAnnulled || in_array(
                        $paymentStatus,
                        ['ANULADA', 'ANULADO', 'CANCELADA', 'CANCELADO'],
                        true
                    );
                    $requestedRegional = $this->normalizeServiceReportCountRegional($annulledRowsRegional);
                    $rowRegional = $this->normalizeServiceReportCountRegional(
                        (string) data_get($venta, 'regional.nombre', '')
                    );

                    if (! $auditCancelled && ($requestedRegional === '' || $rowRegional === $requestedRegional)) {
                        $usuario = is_array($venta['usuario'] ?? null) ? $venta['usuario'] : [];
                        $auditIdentity = [
                            trim((string) ($usuario['id'] ?? '')),
                            mb_strtolower(trim((string) ($usuario['email'] ?? ''))),
                            mb_strtolower(trim((string) ($usuario['alias'] ?? ''))),
                            mb_strtolower(trim((string) ($usuario['nombre'] ?? ''))),
                        ];
                        $auditKey = hash('sha256', serialize($auditIdentity));
                        if (! isset($grouped[$groupKey]['auditoriaMediosPago'][$auditKey])) {
                            $grouped[$groupKey]['auditoriaMediosPago'][$auditKey] = [
                                'usuarioId' => $usuario['id'] ?? null,
                                'usuarioNombre' => $usuario['nombre'] ?? null,
                                'usuarioEmail' => $usuario['email'] ?? null,
                                'usuarioAlias' => $usuario['alias'] ?? null,
                                'totalMonto' => 0.0,
                                'porMedioPago' => ['qr' => 0.0, 'efectivo' => 0.0, 'otros' => 0.0],
                            ];
                        }

                        $paymentMethod = strtoupper(trim($medioPago));
                        $paymentGroup = str_contains($paymentMethod, 'QR')
                            ? 'qr'
                            : (str_contains($paymentMethod, 'EFECTIVO') ? 'efectivo' : 'otros');
                        $grouped[$groupKey]['auditoriaMediosPago'][$auditKey]['totalMonto'] += $totalLinea;
                        $grouped[$groupKey]['auditoriaMediosPago'][$auditKey]['porMedioPago'][$paymentGroup] += round($totalLinea, 2);
                    }
                }

                if (! $isAnnulled && ! $esAjusteConciliacion && $descripcion !== '') {
                    if (! isset($grouped[$groupKey]['descripciones'][$descripcion])
                        || ($fecha !== '' && $fecha > $grouped[$groupKey]['descripciones'][$descripcion])) {
                        $grouped[$groupKey]['descripciones'][$descripcion] = $fecha;
                    }
                }

                if (! $isAnnulled && $fecha !== '' && ($grouped[$groupKey]['ultimaFecha'] === '' || $fecha > $grouped[$groupKey]['ultimaFecha'])) {
                    $grouped[$groupKey]['ultimaFecha'] = $fecha;
                }

                if ($includeRows || $rowWriter !== null) {
                    if ($includeAnnulledRowsOnly && ! $isAnnulled) {
                        $paymentStatus = strtoupper(trim((string) (
                            $venta['estadoPago'] ?? $venta['estado_pago'] ?? ''
                        )));
                        if (! in_array($paymentStatus, ['ANULADA', 'ANULADO', 'CANCELADA', 'CANCELADO'], true)) {
                            continue;
                        }
                    }
                    if ($includeAnnulledRowsOnly && $annulledRowsRegional !== '') {
                        $rowRegional = $this->normalizeServiceReportCountRegional(
                            (string) data_get($venta, 'regional.nombre', '')
                        );
                        $requestedRegional = $this->normalizeServiceReportCountRegional($annulledRowsRegional);
                        if ($rowRegional !== $requestedRegional) {
                            continue;
                        }
                    }

                    $row = [
                        'ventaId' => $venta['id'] ?? null,
                        'detalleId' => $item['id'] ?? ($item['detalle_id'] ?? null),
                        'nit' => $nit !== '' ? $nit : null,
                        'razonSocial' => $razonSocial !== '' ? $razonSocial : null,
                        'numeroFactura' => $venta['numeroFactura'] ?? null,
                        'descripcion' => $descripcion,
                        'codigoOrden' => $venta['codigoOrden'] ?? '',
                        'codigoSeguimiento' => $venta['codigoSeguimiento'] ?? '',
                        'fecha' => $venta['fecha'] ?? '',
                        'cantidad' => round($cantidad, 2),
                        'precioUnitario' => round($precio, 2),
                        'totalLinea' => round($totalLinea, 2),
                        'tipoLinea' => $item['tipoLinea'] ?? 'servicio',
                        'medioPago' => $medioPago,
                        'estadoFiscal' => $venta['estadoFiscal'] ?? $this->serviceReportFiscalStatus($venta),
                        'estadoPago' => $venta['estadoPago'] ?? ($venta['estado_pago'] ?? null),
                        'anulada' => $isAnnulled,
                        'incluidaEnTotales' => $includedInSoldTotal,
                        'incluidaEnTotalVendido' => $includedInSoldTotal,
                        'motivoNoIncluidaEnTotalVendido' => $exclusionReason,
                        'usuario' => $venta['usuario'] ?? null,
                        'regional' => $venta['regional'] ?? null,
                        'sucursal' => $venta['sucursal'] ?? null,
                    ];
                    if ($rowWriter !== null) {
                        $rowWriter($row);
                    } elseif ($includeRows) {
                        $grouped[$groupKey]['rows'][] = $row;
                    }
                }
            }

            if ($saleCountMatched) {
                if ($isAnnulled) {
                    $cantidadVentasAnuladas++;
                } else {
                    $cantidadVentas++;
                    if ($saleIncluded) {
                        $cantidadVentasIncluidas++;
                    }
                    if ($saleNotIncluded) {
                        $cantidadVentasNoIncluidas++;
                    }
                }
            }
        }

        $servicios = collect(array_values($grouped))
            ->map(function (array $group) {
                $descripcionesPorFecha = $group['descripciones'];
                arsort($descripcionesPorFecha, SORT_STRING);
                $descripciones = array_keys($descripcionesPorFecha);

                return [
                    'servicio' => $group['servicio'],
                    'cantidadVentas' => $group['cantidadVentas'],
                    'cantidadVentasAnuladas' => $group['cantidadVentasAnuladas'],
                    'cantidadVentasConAnuladas' => $group['cantidadVentas'] + $group['cantidadVentasAnuladas'],
                    'cantidadDetalles' => (int) $group['cantidadDetalles'],
                    'cantidadDetallesAnuladas' => (int) $group['cantidadDetallesAnuladas'],
                    'totalCantidad' => round((float) $group['totalCantidad'], 2),
                    'totalCantidadAnulada' => round((float) $group['totalCantidadAnulada'], 2),
                    'totalMonto' => round((float) $group['totalMonto'], 2),
                    'totalMontoDetalle' => round((float) $group['totalMontoDetalle'], 2),
                    'totalMontoAjusteCabeceraDetalle' => round((float) $group['totalMontoAjusteCabeceraDetalle'], 2),
                    'cantidadVentasIncluidasEnTotalVendido' => $group['cantidadVentasIncluidasEnTotalVendido'],
                    'cantidadVentasNoIncluidasEnTotalVendido' => $group['cantidadVentasNoIncluidasEnTotalVendido'],
                    'totalMontoVendido' => round((float) $group['totalMontoVendido'], 2),
                    'totalMontoNoIncluidoEnTotalVendido' => round((float) $group['totalMontoNoIncluidoEnTotalVendido'], 2),
                    'totalMontoAnulado' => round((float) $group['totalMontoAnulado'], 2),
                    'totalMontoAnuladoDetalle' => round((float) $group['totalMontoAnuladoDetalle'], 2),
                    'totalMontoAnuladoAjusteCabeceraDetalle' => round((float) $group['totalMontoAnuladoAjusteCabeceraDetalle'], 2),
                    'ultimaFecha' => $group['ultimaFecha'],
                    'descripciones' => $descripciones,
                    'descripcionMuestra' => implode(' | ', array_slice($descripciones, 0, 3)),
                    'nits' => array_values($group['nits']),
                    'porRegionales' => $this->finishServiceReportDimension($group['dimensionesRegional']),
                    'porPersonas' => $this->finishServiceReportDimension($group['dimensionesPersona']),
                    'auditoriaMediosPago' => collect($group['auditoriaMediosPago'] ?? [])->map(function (array $auditRow): array {
                        $auditRow['totalMonto'] = round((float) ($auditRow['totalMonto'] ?? 0), 2);
                        $auditRow['porMedioPago'] = collect($auditRow['porMedioPago'] ?? [])->map(
                            fn ($amount): float => round((float) $amount, 2)
                        )->all();

                        return $auditRow;
                    })->values()->all(),
                    'rows' => array_values($group['rows']),
                ];
            })
            ->sortByDesc('totalMonto')
            ->values()
            ->all();

        return [
            'resumen' => [
                'cantidadServicios' => count($servicios),
                'cantidadVentas' => $cantidadVentas,
                'cantidadVentasIncluidasEnTotalVendido' => $cantidadVentasIncluidas,
                'cantidadVentasNoIncluidasEnTotalVendido' => $cantidadVentasNoIncluidas,
                'cantidadVentasAnuladas' => $cantidadVentasAnuladas,
                'cantidadVentasConAnuladas' => $cantidadVentas + $cantidadVentasAnuladas,
                'cantidadDetalles' => (int) collect($servicios)->sum('cantidadDetalles'),
                'cantidadDetallesAnuladas' => (int) collect($servicios)->sum('cantidadDetallesAnuladas'),
                'totalCantidad' => round((float) collect($servicios)->sum('totalCantidad'), 2),
                'totalCantidadAnulada' => round((float) collect($servicios)->sum('totalCantidadAnulada'), 2),
                'totalMonto' => round((float) collect($servicios)->sum('totalMonto'), 2),
                'totalMontoDetalle' => round((float) collect($servicios)->sum('totalMontoDetalle'), 2),
                'totalMontoAjusteCabeceraDetalle' => round((float) collect($servicios)->sum('totalMontoAjusteCabeceraDetalle'), 2),
                'totalMontoVendido' => round((float) collect($servicios)->sum('totalMontoVendido'), 2),
                'totalMontoNoIncluidoEnTotalVendido' => round((float) collect($servicios)->sum('totalMontoNoIncluidoEnTotalVendido'), 2),
                'totalMontoAnulado' => round((float) collect($servicios)->sum('totalMontoAnulado'), 2),
                'totalMontoAnuladoDetalle' => round((float) collect($servicios)->sum('totalMontoAnuladoDetalle'), 2),
                'totalMontoAnuladoAjusteCabeceraDetalle' => round((float) collect($servicios)->sum('totalMontoAnuladoAjusteCabeceraDetalle'), 2),
            ],
            'servicios' => $servicios,
        ];
    }

    private function serviceReportCountGroup(string $serviceKey): string
    {
        if (str_contains($serviceKey, 'CONTRAT')) {
            return 'contratos';
        }
        if (str_contains($serviceKey, 'ECA') && str_contains($serviceKey, 'INTERNACIONAL')) {
            return 'eca_internacional';
        }

        return 'otros';
    }

    private function normalizeServiceReportCountRegional(string $regional): string
    {
        $normalized = $this->normalizeServiceReportSearch($regional);
        $aliases = [
            'santa cruz de la sierra' => 'santa cruz',
            'chuquisaca' => 'sucre',
            'pando' => 'cobija',
            'beni' => 'trinidad',
        ];

        return $aliases[$normalized] ?? $normalized;
    }

    private function buildServiceReportDimension(array $rows, string $dimension): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $this->addServiceReportDimensionRow($grouped, $row, $dimension);
        }

        return $this->finishServiceReportDimension($grouped);
    }

    private function serviceReportDimensionKey(array $row, string $dimension): string
    {
        if ($dimension === 'regional') {
            $regional = is_array($row['regional'] ?? null) ? $row['regional'] : [];

            return mb_strtoupper(trim((string) ($regional['nombre'] ?? '')) ?: 'SIN REGIONAL');
        }

        $usuario = is_array($row['usuario'] ?? null) ? $row['usuario'] : [];
        $label = trim((string) ($usuario['nombre'] ?? '')) ?: 'SIN USUARIO';
        foreach ([
            $usuario['id'] ?? null,
            $usuario['email'] ?? null,
            $usuario['alias'] ?? null,
            $usuario['carnet'] ?? null,
            $label,
        ] as $identity) {
            $identity = trim((string) $identity);
            if ($identity !== '') {
                return mb_strtoupper($identity);
            }
        }

        return 'SIN USUARIO';
    }

    private function addServiceReportDimensionRow(array &$grouped, array $row, string $dimension, bool $countSale = true): void
    {
        $isRegional = $dimension === 'regional';
        $usuario = is_array($row['usuario'] ?? null) ? $row['usuario'] : [];
        $regional = is_array($row['regional'] ?? null) ? $row['regional'] : [];
        $sucursal = is_array($row['sucursal'] ?? null) ? $row['sucursal'] : [];

        if ($isRegional) {
            $label = trim((string) ($regional['nombre'] ?? '')) ?: 'SIN REGIONAL';
        } else {
            $label = trim((string) ($usuario['nombre'] ?? '')) ?: 'SIN USUARIO';
        }
        $key = $this->serviceReportDimensionKey($row, $dimension);

        if (! isset($grouped[$key])) {
            $grouped[$key] = array_merge(
                $isRegional
                    ? [
                        'regional' => $label,
                        'codigosSucursal' => [],
                    ]
                    : [
                        'usuarioId' => $usuario['id'] ?? null,
                        'usuarioNombre' => $label,
                        'usuarioEmail' => $usuario['email'] ?? null,
                        'usuarioAlias' => $usuario['alias'] ?? null,
                        'usuarioCarnet' => $usuario['carnet'] ?? null,
                ],
                [
                    'cantidadVentas' => 0,
                    'cantidadDetalles' => 0,
                    'totalCantidad' => 0.0,
                    'totalMonto' => 0.0,
                    'totalMontoVendido' => 0.0,
                ]
            );
        }

        if ($isRegional) {
            $codigoSucursal = trim((string) ($regional['codigoSucursal'] ?? ($sucursal['codigoSucursal'] ?? '')));
            if ($codigoSucursal !== '' && ! in_array($codigoSucursal, $grouped[$key]['codigosSucursal'], true)) {
                $grouped[$key]['codigosSucursal'][] = $codigoSucursal;
            }
        }

        if ($countSale) {
            $grouped[$key]['cantidadVentas']++;
        }

        $grouped[$key]['cantidadDetalles']++;
        $grouped[$key]['totalCantidad'] += (float) ($row['cantidad'] ?? 0);
        $grouped[$key]['totalMonto'] += (float) ($row['totalLinea'] ?? 0);
        if (! empty($row['incluidaEnTotalVendido'])) {
            $grouped[$key]['totalMontoVendido'] += (float) ($row['totalLinea'] ?? 0);
        }
    }

    private function finishServiceReportDimension(array $grouped): array
    {
        return collect(array_values($grouped))
            ->map(function (array $group) {
                $group['cantidadDetalles'] = (int) $group['cantidadDetalles'];
                $group['totalCantidad'] = round((float) $group['totalCantidad'], 2);
                $group['totalMonto'] = round((float) $group['totalMonto'], 2);
                $group['totalMontoVendido'] = round((float) $group['totalMontoVendido'], 2);
                unset($group['ventaIds']);

                return $group;
            })
            ->sortByDesc('totalMonto')
            ->values()
            ->all();
    }

    private function normalizarNumeroFacturaContrato(?string $numero): string
    {
        $numero = mb_strtolower(trim((string) $numero));

        return ctype_digit($numero) ? (ltrim($numero, '0') ?: '0') : $numero;
    }

    private function buildContractCustomerReportFromVentas(iterable $ventas, bool $includeRows = true, array $filtrosFactura = []): array
    {
        $grouped = [];
        $cantidadVentas = 0;
        $ventaKeys = [];

        $numeroBuscado = $this->normalizarNumeroFacturaContrato($filtrosFactura['numeroFactura'] ?? null);
        $importeBuscado = isset($filtrosFactura['importeFactura']) ? round((float) $filtrosFactura['importeFactura'], 2) : null;

        foreach ($ventas as $venta) {
            $venta = is_array($venta) ? $venta : (array) $venta;
            if ($numeroBuscado !== '' && $this->normalizarNumeroFacturaContrato($venta['numeroFactura'] ?? null) !== $numeroBuscado) {
                continue;
            }
            if ($importeBuscado !== null && (! isset($venta['total']) || round((float) $venta['total'], 2) !== $importeBuscado)) {
                continue;
            }
            $ventaKey = (string) ($venta['id'] ?? $venta['codigoSeguimiento'] ?? $venta['codigoOrden'] ?? uniqid('venta_', true));
            $detalleOriginal = collect($venta['detalle'] ?? []);
            $categoriasDetalleOriginal = $detalleOriginal->map(function ($item) {
                $item = is_array($item) ? $item : (array) $item;
                $descripcion = $this->normalizeServiceReportDescription(
                    $item['descripcion'] ?? $item['nombre_servicio'] ?? $item['titulo'] ?? 'SIN DETALLE'
                );

                return $this->tipoServicioContratoReporte($descripcion);
            });
            $soloServiciosIncluidos = $detalleOriginal->isNotEmpty()
                && $categoriasDetalleOriginal->filter()->count() === $detalleOriginal->count();
            $categoriasIncluidas = $categoriasDetalleOriginal->filter()->unique()->values();
            $tipoAjusteConciliacion = $categoriasIncluidas->count() === 1
                ? (string) $categoriasIncluidas->first()
                : 'MIXTO';
            $detalle = $soloServiciosIncluidos
                ? collect(FinancialSale::reconciledDetails($venta))
                : $detalleOriginal;
            $razonSocial = trim((string) ($venta['razonSocial'] ?? data_get($venta, 'cliente.razonSocial', '')));
            $nit = trim((string) ($venta['documentoIdentidad'] ?? data_get($venta, 'cliente.documentoIdentidad', '')));
            $gruposVentaContados = [];

            foreach ($detalle as $item) {
                $item = is_array($item) ? $item : (array) $item;
                $esAjusteConciliacion = strtolower(trim((string) ($item['tipoLinea'] ?? ''))) === 'conciliacion';
                $descripcion = $this->normalizeServiceReportDescription(
                    $item['descripcion'] ?? $item['nombre_servicio'] ?? $item['titulo'] ?? 'SIN DETALLE'
                );

                $tipoServicio = $esAjusteConciliacion
                    ? $tipoAjusteConciliacion
                    : $this->tipoServicioContratoReporte($descripcion);

                if ($tipoServicio === null) {
                    continue;
                }

                $cantidad = (float) ($item['cantidad'] ?? 0);
                $precio = (float) ($item['precio'] ?? ($item['monto_base'] ?? 0));
                $totalLinea = (float) ($item['total_linea'] ?? ($cantidad * $precio));
                $nitKey = $nit !== '' ? $nit : 'SIN-NIT';
                $empresaCodigoCliente = trim((string) ($venta['empresaCodigoCliente'] ?? $venta['empresa_codigo_cliente'] ?? ''));
                $unidadKey = $empresaCodigoCliente !== '' ? mb_strtoupper($empresaCodigoCliente) : 'SIN-UNIDAD';
                $razonSocialKey = $razonSocial !== '' ? $razonSocial : 'SIN RAZON SOCIAL';
                $razonSocialNormalizada = mb_strtoupper($this->normalizeServiceReportDescription($razonSocialKey));
                $groupKey = $razonSocialNormalizada !== '' && $razonSocialNormalizada !== 'SIN RAZON SOCIAL'
                    ? 'RAZON|'.$razonSocialNormalizada
                    : 'NIT|'.mb_strtoupper($nitKey);

                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'nits' => [],
                        'subgrupos' => [],
                        'razonSocial' => $razonSocialKey,
                        'cantidadVentas' => 0,
                        'cantidadDetalles' => 0,
                        'totalCantidad' => 0.0,
                        'totalMonto' => 0.0,
                        'totalMontoDetalle' => 0.0,
                        'totalMontoAjusteCabeceraDetalle' => 0.0,
                        'ultimaFecha' => '',
                        'servicios' => [],
                    ];
                }
                $subgrupoKey = mb_strtoupper($nitKey).'|UNIDAD|'.$unidadKey;
                if (! isset($grouped[$groupKey]['subgrupos'][$subgrupoKey])) {
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey] = [
                        'nitKey' => $nitKey,
                        'empresaCodigoCliente' => $empresaCodigoCliente,
                        'cantidadVentas' => 0,
                        'cantidadDetalles' => 0,
                        'totalCantidad' => 0.0,
                        'totalMonto' => 0.0,
                        'totalMontoDetalle' => 0.0,
                        'totalMontoAjusteCabeceraDetalle' => 0.0,
                        'ultimaFecha' => '',
                        'servicios' => [],
                        'rows' => [],
                    ];
                }
                if ($nitKey !== 'SIN-NIT') {
                    $grouped[$groupKey]['nits'][$nitKey] = true;
                }

                $servicio = $esAjusteConciliacion
                    ? ($tipoServicio === 'ECA' ? 'ECA' : ($tipoServicio === 'CONTRATO' ? 'Contratos' : 'Ajuste factura'))
                    : $this->serviceGroupLabel($descripcion);
                $fecha = (string) ($venta['fecha'] ?? '');

                if ($esAjusteConciliacion) {
                    $grouped[$groupKey]['totalMontoAjusteCabeceraDetalle'] += $totalLinea;
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['totalMontoAjusteCabeceraDetalle'] += $totalLinea;
                } else {
                    $grouped[$groupKey]['cantidadDetalles'] += 1;
                    $grouped[$groupKey]['totalCantidad'] += $cantidad;
                    $grouped[$groupKey]['totalMontoDetalle'] += $totalLinea;
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['cantidadDetalles'] += 1;
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['totalCantidad'] += $cantidad;
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['totalMontoDetalle'] += $totalLinea;
                }
                $grouped[$groupKey]['totalMonto'] += $totalLinea;
                $grouped[$groupKey]['subgrupos'][$subgrupoKey]['totalMonto'] += $totalLinea;
                $ventaSubgrupoKey = $groupKey.'|'.$subgrupoKey;
                if (! isset($gruposVentaContados[$ventaSubgrupoKey])) {
                    $grouped[$groupKey]['cantidadVentas']++;
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['cantidadVentas']++;
                    $gruposVentaContados[$ventaSubgrupoKey] = true;
                }
                if (! isset($ventaKeys[$ventaKey])) {
                    $cantidadVentas++;
                    $ventaKeys[$ventaKey] = true;
                }

                if ($servicio !== '' && ! in_array($servicio, $grouped[$groupKey]['servicios'], true)) {
                    $grouped[$groupKey]['servicios'][] = $servicio;
                }
                if ($servicio !== '' && ! in_array($servicio, $grouped[$groupKey]['subgrupos'][$subgrupoKey]['servicios'], true)) {
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['servicios'][] = $servicio;
                }

                if ($fecha !== '' && ($grouped[$groupKey]['ultimaFecha'] === '' || $fecha > $grouped[$groupKey]['ultimaFecha'])) {
                    $grouped[$groupKey]['ultimaFecha'] = $fecha;
                }
                if ($fecha !== '' && ($grouped[$groupKey]['subgrupos'][$subgrupoKey]['ultimaFecha'] === '' || $fecha > $grouped[$groupKey]['subgrupos'][$subgrupoKey]['ultimaFecha'])) {
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['ultimaFecha'] = $fecha;
                }

                if ($includeRows) {
                    $grouped[$groupKey]['subgrupos'][$subgrupoKey]['rows'][] = [
                        'ventaId' => (int) ($venta['id'] ?? 0),
                        'numeroFactura' => $venta['numeroFactura'] ?? null,
                        'totalFactura' => round((float) ($venta['total'] ?? $totalLinea), 2),
                        'notaFactura' => $venta['notaFactura'] ?? null,
                        'notasFactura' => $venta['notasFactura'] ?? [],
                        'multaFactura' => $venta['multaFactura'] ?? null,
                        'contratoCobro' => $venta['contratoCobro'] ?? null,
                        'nit' => $nitKey,
                        'razonSocial' => $razonSocialKey,
                        'servicio' => $servicio,
                        'tipoServicio' => $tipoServicio,
                        'descripcion' => $descripcion,
                        'codigoOrden' => $venta['codigoOrden'] ?? '',
                        'codigoSeguimiento' => $venta['codigoSeguimiento'] ?? '',
                        'cuf' => $venta['cuf'] ?? '',
                        'estadoFiscal' => $venta['estadoFiscal'] ?? '',
                        'empresaCodigoCliente' => $empresaCodigoCliente,
                        'fecha' => $fecha,
                        'tipoLinea' => $esAjusteConciliacion ? 'conciliacion' : ($item['tipoLinea'] ?? 'servicio'),
                        'totalLinea' => round($totalLinea, 2),
                    ];
                }
            }
        }

        $clientes = collect(array_values($grouped))
            ->map(function (array $group) use ($includeRows) {
                $nits = array_values(array_keys($group['nits']));
                $subgrupos = collect(array_values($group['subgrupos']))
                    ->map(function (array $subgrupo) use ($includeRows) {
                        return [
                            'nit' => $subgrupo['nitKey'] === 'SIN-NIT' ? 'SIN NIT' : $subgrupo['nitKey'],
                            'empresaCodigoCliente' => $subgrupo['empresaCodigoCliente'] !== '' ? $subgrupo['empresaCodigoCliente'] : null,
                            'cantidadVentas' => (int) $subgrupo['cantidadVentas'],
                            'cantidadDetalles' => (int) $subgrupo['cantidadDetalles'],
                            'totalCantidad' => round((float) $subgrupo['totalCantidad'], 2),
                            'totalMonto' => round((float) $subgrupo['totalMonto'], 2),
                            'totalMontoDetalle' => round((float) $subgrupo['totalMontoDetalle'], 2),
                            'totalMontoAjusteCabeceraDetalle' => round((float) $subgrupo['totalMontoAjusteCabeceraDetalle'], 2),
                            'ultimaFecha' => $subgrupo['ultimaFecha'],
                            'servicios' => array_values($subgrupo['servicios']),
                            'servicioMuestra' => implode(' | ', array_slice($subgrupo['servicios'], 0, 3)),
                            'rows' => $includeRows ? array_values($subgrupo['rows']) : [],
                        ];
                    })
                    ->sortByDesc('totalMonto')
                    ->values();
                $rows = $includeRows
                    ? $subgrupos->flatMap(fn (array $subgrupo) => $subgrupo['rows'])->values()->all()
                    : [];

                return [
                    'nit' => count($nits) === 0 ? 'SIN NIT' : (count($nits) === 1 ? $nits[0] : 'VARIOS'),
                    'nits' => $nits,
                    'subgrupos' => $subgrupos->all(),
                    'razonSocial' => $group['razonSocial'],
                    'cantidadVentas' => (int) $group['cantidadVentas'],
                    'cantidadDetalles' => (int) $group['cantidadDetalles'],
                    'totalCantidad' => round((float) $group['totalCantidad'], 2),
                    'totalMonto' => round((float) $group['totalMonto'], 2),
                    'totalMontoDetalle' => round((float) $group['totalMontoDetalle'], 2),
                    'totalMontoAjusteCabeceraDetalle' => round((float) $group['totalMontoAjusteCabeceraDetalle'], 2),
                    'ultimaFecha' => $group['ultimaFecha'],
                    'servicios' => array_values($group['servicios']),
                    'servicioMuestra' => implode(' | ', array_slice($group['servicios'], 0, 3)),
                    'rows' => $rows,
                ];
            })
            ->sortByDesc('totalMonto')
            ->values()
            ->all();

        return [
            'resumen' => [
                'cantidadClientes' => count($clientes),
                'cantidadVentas' => $cantidadVentas,
                'cantidadDetalles' => (int) collect($clientes)->sum('cantidadDetalles'),
                'totalCantidad' => round((float) collect($clientes)->sum('totalCantidad'), 2),
                'totalMonto' => round((float) collect($clientes)->sum('totalMonto'), 2),
                'totalMontoDetalle' => round((float) collect($clientes)->sum('totalMontoDetalle'), 2),
                'totalMontoAjusteCabeceraDetalle' => round((float) collect($clientes)->sum('totalMontoAjusteCabeceraDetalle'), 2),
            ],
            'clientes' => $clientes,
        ];
    }

    private function normalizeServiceReportDescription(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) ($value ?? '')));
    }

    private function serviceGroupLabel(string $value): string
    {
        $normalized = $this->normalizeServiceReportDescription($value);
        if ($normalized === '') {
            return 'SIN DETALLE';
        }

        $parts = explode('-', $normalized, 2);
        $beforeDash = trim((string) ($parts[0] ?? ''));

        return $beforeDash !== '' ? $beforeDash : $normalized;
    }

    private function normalizeServiceReportSearch(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower($value)));
    }

    private function isContractServiceDescription(string $value): bool
    {
        $normalized = $this->normalizeServiceReportSearch($value);

        return str_contains($normalized, 'servicio contratos')
            || str_contains($normalized, 'servicio contrato')
            || $normalized === 'contratos'
            || $normalized === 'contrato';
    }

    private function tipoServicioContratoReporte(string $value): ?string
    {
        if ($this->isContractServiceDescription($value)) {
            return 'CONTRATO';
        }

        return $this->isEcaServiceDescription($value) ? 'ECA' : null;
    }

    private function isEcaServiceDescription(string $value): bool
    {
        return preg_match('/\beca\b/u', $this->normalizeServiceReportSearch($value)) === 1;
    }

    private function buildPdfRowsFromVentas(Collection $ventasRows, array $detalleVentasMap, array $numeroFacturaMap, array $numeroFacturaBridgeMap, array $bridgeCartMetaMap = []): Collection
    {
        return $ventasRows->flatMap(function (Venta $venta) use ($detalleVentasMap, $numeroFacturaMap, $numeroFacturaBridgeMap, $bridgeCartMetaMap) {
            $ventaId = (int) $venta->id;
            $origenVentaId = (int) ($venta->origen_venta_id ?? 0);
            $bridgeCart = $bridgeCartMetaMap[$origenVentaId] ?? null;
            $codigoSeguimiento = trim((string) ($venta->codigoSeguimiento ?? ''));
            $numeroFactura = trim((string) (
                $venta->numero_factura
                ?: ($numeroFacturaMap[$codigoSeguimiento] ?? ($numeroFacturaBridgeMap[$origenVentaId] ?? ''))
            ));
            $detalleVentas = collect($detalleVentasMap[$ventaId] ?? []);
            $items = $detalleVentas->map(function ($item) {
                $cantidad = max(1, (int) ($item->cantidad ?? 1));
                $precio = round((float) ($item->precio ?? 0), 2);
                $descripcion = trim((string) ($item->descripcion ?? 'SIN SERVICIO'));

                return (object) [
                    'codigo' => trim((string) ($item->codigo ?? '')),
                    'descripcion' => $descripcion,
                    'titulo' => $descripcion,
                    'nombre_servicio' => $descripcion,
                    'cantidad' => $cantidad,
                    'precio' => $precio,
                    'monto_base' => $precio,
                    'monto_extras' => 0.0,
                    'total_linea' => round($cantidad * $precio, 2),
                    'peso' => $item->peso ?? null,
                    'resumen_origen' => [],
                ];
            })->values();

            $tipoEnvio = $items
                ->map(fn ($item) => $this->resolveKardexServiceFullName($item))
                ->filter()
                ->unique()
                ->implode(' / ');
            $detalleItems = $items
                ->map(fn ($item) => trim((string) data_get($item, 'titulo', data_get($item, 'nombre_servicio', ''))))
                ->filter()
                ->unique()
                ->implode(' / ');
            $codigoOrden = trim((string) ($venta->codigoOrden ?? '')) ?: '-';
            $codigosPaquete = $this->extractPdfPackageCodesFromItems($items);
            $cantidadTotal = max(1, (int) $items->sum(fn ($item) => (int) data_get($item, 'cantidad', 1)));
            $packageItemsCount = $codigosPaquete->count();
            $serviceItemsCount = max(0, $cantidadTotal - $packageItemsCount);
            $detalleResumen = collect([
                $packageItemsCount > 0 ? $packageItemsCount.' paquete'.($packageItemsCount === 1 ? '' : 's') : null,
                $serviceItemsCount > 0 ? $serviceItemsCount.' servicio'.($serviceItemsCount === 1 ? '' : 's') : null,
            ])->filter()->implode(' + ');
            $canalEmision = strtolower(trim((string) ($bridgeCart->canal_emision ?? 'factura_electronica')));
            $metodoPago = strtolower(trim((string) ($bridgeCart->metodo_pago ?? 'efectivo')));
            $estadoPago = strtolower(trim((string) ($bridgeCart->estado_pago ?? 'pagado')));
            $estadoEmision = strtoupper(trim((string) ($bridgeCart->estado_emision ?? 'FACTURADA')));
            $isManualDelivery = strtoupper(trim((string) ($venta->origen_venta_tipo ?? ''))) === 'ENTREGA_MANUAL';
            if ($isManualDelivery) {
                $canalEmision = 'manual';
                $metodoPago = '';
                $estadoPago = '';
                $estadoEmision = 'ENTREGADO';
            }
            $sectionKey = $isManualDelivery ? 'oficial' : $this->resolvePdfSectionKey([
                'codigo_orden' => $venta->codigoOrden,
                'metodoPago' => $venta->metodoPago,
                'canal_emision' => $canalEmision,
                'metodo_pago' => $metodoPago,
                'estado_pago' => $estadoPago,
                'estado_emision' => $estadoEmision,
                'qr_transaction_id' => $bridgeCart->qr_transaction_id ?? null,
                'estado_sufe' => $venta->estado_sufe,
                'es_oficial' => strtoupper(trim((string) ($venta->estado_sufe ?? ''))) === 'REGISTRADA_OFICIAL',
                'razon_social' => $venta->razonSocial,
            ]);

            $baseRow = [
                'origen_usuario_id' => trim((string) ($venta->origen_usuario_id ?? '')),
                'origen_usuario_nombre' => trim((string) ($venta->origen_usuario_nombre ?? '')),
                'origen_usuario_email' => trim((string) ($venta->origen_usuario_email ?? '')),
                'origen_sucursal_id' => trim((string) ($venta->origen_sucursal_id ?? '')),
                'origen_sucursal_nombre' => trim((string) ($venta->origen_sucursal_nombre ?? '')),
                'origen_sucursal_codigo' => trim((string) ($venta->origen_sucursal_codigo ?? $venta->codigoSucursal ?? '')),
                'origen_sucursal_departamento' => trim((string) ($venta->departamento ?? '')),
                'fecha' => optional($venta->created_at)->format('d/m/Y') ?: '-',
                'fecha_hora' => optional($venta->created_at)->format('d/m/Y H:i') ?: '-',
                'fecha_sort' => optional($venta->created_at)->timestamp ?: 0,
                'cliente' => trim((string) ($venta->razonSocial ?? '')) ?: 'Sin cliente',
                'tipo_envio' => $tipoEnvio !== '' ? $tipoEnvio : 'SIN DETALLE REAL',
                'detalle_items' => $detalleItems !== '' ? $detalleItems : 'Sin detalle real',
                'detalle_resumen' => $detalleResumen,
                'codigo_item' => $codigoOrden,
                'codigo_paquetes' => $codigosPaquete,
                'detalle_codigos' => $items
                    ->map(function ($item) {
                        return [
                            'codigo' => trim((string) (
                                data_get($item, 'codigo_paquete')
                                ?: data_get($item, 'resumen_origen.codigo_paquete')
                                ?: data_get($item, 'codigo')
                            )),
                            'source' => $item,
                        ];
                    })
                    ->filter(fn ($entry) => $this->isKardexPackageCode((string) data_get($entry, 'codigo')))
                    ->values()
                    ->all(),
                'codigo_referencia' => $codigosPaquete->isNotEmpty()
                    ? $codigoOrden."\nPaquetes: ".$codigosPaquete->implode(', ')
                    : $codigoOrden,
                'peso' => Schema::hasColumn('ventas', 'peso_total')
                    ? $this->normalizeKardexWeight($venta->peso_total ?? null)
                    : null,
                'cantidad' => $cantidadTotal,
                'canal_emision' => $canalEmision,
                'metodo_pago' => $metodoPago,
                'estado_pago' => $estadoPago,
                'estado_emision' => $estadoEmision,
                'section_key' => $sectionKey,
                'emision_label' => $isManualDelivery ? 'Entrega manual' : match ($sectionKey) {
                    'qr_facturado' => 'QR pagado + facturado',
                    'qr_pagado_pendiente_factura' => 'QR pagado',
                    'qr_cancelado' => 'QR cancelado',
                    'qr_pendiente' => 'QR pendiente',
                    'oficial' => 'Envio oficial',
                    default => 'Factura electronica',
                },
                'cobro_label' => $isManualDelivery ? 'SIN COBRO' : match ($sectionKey) {
                    'qr_facturado', 'qr_pagado_pendiente_factura' => 'QR / NO CAJA',
                    'qr_cancelado' => 'QR CANCELADO',
                    'qr_pendiente' => 'QR PENDIENTE',
                    'oficial' => 'CAJA / OFICIAL',
                    default => 'CAJA',
                },
                'cobro_detalle' => $isManualDelivery ? 'Entrega manual sin factura, cobro ni importe.' : match ($sectionKey) {
                    'qr_facturado' => 'Cobro QR transformado a factura electronica. No suma a caja.',
                    'qr_pagado_pendiente_factura' => 'Cobro QR confirmado. No suma a caja mientras no sea efectivo.',
                    'qr_cancelado' => 'Intento QR no concretado.',
                    'qr_pendiente' => 'Pendiente de pago QR.',
                    default => 'Cobro registrado en caja.',
                },
                'contabiliza_en_caja' => ! $isManualDelivery
                    && ! in_array($sectionKey, ['qr_facturado', 'qr_pagado_pendiente_factura', 'qr_pendiente', 'qr_cancelado'], true)
                    && $estadoEmision !== 'ANULADA',
                'cobrada' => ! $isManualDelivery,
                'numero_factura' => $numeroFactura !== '' ? $numeroFactura : '-',
                'importe_parcial' => round((float) ($venta->total ?? 0), 2),
                'importe_general' => round((float) ($venta->total ?? 0), 2),
            ];

            if ($items->count() <= 1) {
                return [$baseRow];
            }

            return $items
                ->map(function ($item) use ($baseRow) {
                    $codigoPaquete = $this->cleanKardexPackageReference((string) (
                        data_get($item, 'codigo_paquete')
                        ?: data_get($item, 'resumen_origen.codigo_paquete')
                        ?: data_get($item, 'codigo')
                    ));
                    $codigoPaquete = $this->isKardexPackageCode($codigoPaquete) ? $codigoPaquete : '';
                    $codigoReferencia = $codigoPaquete !== '' ? $codigoPaquete : '';
                    $peso = data_get($item, 'peso');

                    return array_merge($baseRow, [
                        'tipo_envio' => $this->resolveKardexServiceFullName($item) ?: $baseRow['tipo_envio'],
                        'detalle_items' => trim((string) data_get($item, 'titulo', data_get($item, 'nombre_servicio', ''))) ?: $baseRow['detalle_items'],
                        'detalle_resumen' => '',
                        'codigo_item' => $codigoReferencia,
                        'codigo_paquetes' => $codigoPaquete !== '' ? collect([$codigoPaquete]) : collect(),
                        'detalle_codigos' => $codigoPaquete !== '' ? [[
                            'codigo' => $codigoPaquete,
                            'source' => $item,
                        ]] : [],
                        'codigo_referencia' => $codigoReferencia,
                        'peso' => $this->normalizeKardexWeight($peso),
                        'cantidad' => max(1, (int) data_get($item, 'cantidad', 1)),
                        'importe_parcial' => round((float) data_get($item, 'total_linea', 0), 2),
                        'importe_general' => round((float) data_get($item, 'total_linea', 0), 2),
                    ]);
                })
                ->values()
                ->all();
        })->values();
    }

    private function buildPdfRowsFromFacturacionCarts(Collection $cartRows): Collection
    {
        if ($cartRows->isEmpty()) {
            return collect();
        }

        $cartIds = $cartRows->pluck('id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        $cartItemsMap = [];
        if ($cartIds !== [] && Schema::hasTable('facturacion_cart_items')) {
            $cartItemsMap = DB::table('facturacion_cart_items')
                ->whereIn('cart_id', $cartIds)
                ->orderBy('id')
                ->get([
                    'cart_id',
                    'id',
                    'origen_tipo',
                    'origen_id',
                    'codigo',
                    'titulo',
                    'nombre_servicio',
                    'nombre_destinatario',
                    'resumen_origen',
                    'cantidad',
                    'monto_base',
                    'monto_extras',
                    'total_linea',
                ])
                ->groupBy('cart_id')
                ->toArray();
        }

        return $cartRows->flatMap(function ($cart) use ($cartItemsMap) {
            $cart = is_array($cart) ? (object) $cart : $cart;
            $items = collect($cartItemsMap[(int) $cart->id] ?? [])
                ->map(function ($item) {
                    $item = is_array($item) ? (object) $item : $item;
                    $resumen = json_decode((string) ($item->resumen_origen ?? ''), true);
                    $item->resumen_origen = is_array($resumen) ? $resumen : [];

                    return (object) $this->enrichCartItemPayload(
                        (array) $item,
                        (string) ($item->origen_tipo ?? ''),
                        (int) ($item->origen_id ?? 0)
                    );
                })
                ->values();

            $numeroFactura = trim((string) $this->facturacionCartNumeroFactura((string) ($cart->respuesta_emision ?? '')));
            $fechaBase = $cart->emitido_en ?: $cart->created_at;
            $canalEmision = strtolower(trim((string) ($cart->canal_emision ?? 'factura_electronica')));
            $metodoPago = strtolower(trim((string) ($cart->metodo_pago ?? ($canalEmision === 'qr' ? 'qr' : 'efectivo'))));
            $sectionKey = $this->resolvePdfSectionKey([
                'codigo_orden' => $cart->codigo_orden,
                'canal_emision' => $canalEmision,
                'metodo_pago' => $metodoPago,
                'estado_pago' => $cart->estado_pago,
                'estado_emision' => $cart->estado_emision,
                'qr_transaction_id' => $cart->qr_transaction_id,
            ]);
            $contabilizaEnCaja = ! in_array($sectionKey, ['qr_facturado', 'qr_pagado_pendiente_factura', 'qr_pendiente', 'qr_cancelado'], true)
                && strtoupper(trim((string) ($cart->estado_emision ?? 'NO_APLICA'))) !== 'ANULADA';
            $emisionLabel = match ($sectionKey) {
                'qr_facturado' => 'QR pagado + facturado',
                'qr_pagado_pendiente_factura' => 'QR pagado',
                'qr_cancelado' => 'QR cancelado',
                'qr_pendiente' => 'QR pendiente',
                default => $this->labelCanalEmision($canalEmision),
            };
            $cobroLabel = match ($sectionKey) {
                'qr_facturado' => 'QR / NO CAJA',
                'qr_pagado_pendiente_factura' => 'QR / NO CAJA',
                'qr_cancelado' => 'QR CANCELADO',
                'qr_pendiente' => 'QR PENDIENTE',
                default => 'CAJA',
            };
            $cobroDetalle = match ($sectionKey) {
                'qr_facturado' => 'Cobro QR transformado a factura electronica. No suma a caja.',
                'qr_pagado_pendiente_factura' => 'Cobro QR confirmado. No suma a caja mientras no sea efectivo.',
                'qr_cancelado' => 'Intento QR no concretado.',
                'qr_pendiente' => 'Pendiente de pago QR.',
                default => 'Cobro registrado en caja.',
            };
            $tipoEnvio = $items
                ->map(fn ($item) => $this->resolveKardexServiceFullName($item))
                ->filter()
                ->unique()
                ->implode(' / ');
            $detalleItems = $items
                ->map(fn ($item) => trim((string) data_get($item, 'titulo', data_get($item, 'nombre_servicio', ''))))
                ->filter()
                ->unique()
                ->implode(' / ');
            $codigoOrden = trim((string) ($cart->codigo_orden ?? ($cart->codigo_seguimiento ?? ''))) ?: '-';
            $codigosPaquete = $this->extractPdfPackageCodesFromItems($items);
            $pesoTotal = (float) $items->sum(fn ($item) => (float) data_get($item, 'resumen_origen.peso', 0));
            $cantidadTotal = max(1, (int) ($cart->cantidad_items ?? $items->sum(fn ($item) => (int) data_get($item, 'cantidad', 1)) ?: $items->count()));
            $packageItemsCount = $codigosPaquete->count();
            $serviceItemsCount = max(0, $cantidadTotal - $packageItemsCount);
            $detalleResumen = collect([
                $packageItemsCount > 0 ? $packageItemsCount.' paquete'.($packageItemsCount === 1 ? '' : 's') : null,
                $serviceItemsCount > 0 ? $serviceItemsCount.' servicio'.($serviceItemsCount === 1 ? '' : 's') : null,
            ])->filter()->implode(' + ');
            $clienteLabel = trim((string) ($cart->razon_social ?? ''));
            if ($clienteLabel === '') {
                $clienteLabel = 'Sin cliente';
            }

            $baseRow = [
                'origen_usuario_id' => trim((string) ($cart->origen_usuario_id ?? '')),
                'origen_usuario_nombre' => trim((string) ($cart->origen_usuario_nombre ?? '')),
                'origen_usuario_email' => trim((string) ($cart->origen_usuario_email ?? '')),
                'origen_sucursal_id' => trim((string) ($cart->origen_sucursal_id ?? '')),
                'origen_sucursal_nombre' => trim((string) ($cart->origen_sucursal_nombre ?? '')),
                'origen_sucursal_codigo' => trim((string) ($cart->origen_sucursal_codigo ?? $cart->codigoSucursal ?? '')),
                'origen_sucursal_departamento' => trim((string) ($cart->departamento ?? '')),
                'fecha' => $fechaBase ? date('d/m/Y', strtotime((string) $fechaBase)) : '-',
                'fecha_hora' => $fechaBase ? date('d/m/Y H:i', strtotime((string) $fechaBase)) : '-',
                'fecha_sort' => $fechaBase ? strtotime((string) $fechaBase) : 0,
                'cliente' => $clienteLabel,
                'tipo_envio' => $tipoEnvio !== '' ? $tipoEnvio : 'SIN DETALLE REAL',
                'detalle_items' => $detalleItems !== '' ? $detalleItems : 'Sin detalle real',
                'detalle_resumen' => $detalleResumen,
                'codigo_item' => $codigoOrden,
                'codigo_paquetes' => $codigosPaquete,
                'codigo_referencia' => $codigosPaquete->isNotEmpty()
                    ? $codigoOrden."\nPaquetes: ".$codigosPaquete->implode(', ')
                    : $codigoOrden,
                'peso' => $this->normalizeKardexWeight($pesoTotal),
                'cantidad' => $cantidadTotal,
                'canal_emision' => $canalEmision,
                'metodo_pago' => $metodoPago,
                'estado_pago' => strtolower(trim((string) ($cart->estado_pago ?? 'pendiente'))),
                'estado_emision' => strtoupper(trim((string) ($cart->estado_emision ?? 'NO_APLICA'))),
                'section_key' => $sectionKey,
                'emision_label' => $emisionLabel,
                'cobro_label' => $cobroLabel,
                'cobro_detalle' => $cobroDetalle,
                'contabiliza_en_caja' => $contabilizaEnCaja,
                'cobrada' => in_array($sectionKey, ['factura_electronica', 'qr_facturado', 'qr_pagado_pendiente_factura', 'oficial'], true),
                'numero_factura' => $numeroFactura !== '' ? $numeroFactura : '-',
                'importe_parcial' => round((float) ($cart->total ?? 0), 2),
                'importe_general' => round((float) ($cart->total ?? 0), 2),
            ];

            if ($items->count() <= 1) {
                return [$baseRow];
            }

            return $items
                ->map(function ($item) use ($baseRow) {
                    $codigoPaquete = $this->cleanKardexPackageReference((string) (
                        data_get($item, 'codigo_paquete')
                        ?: data_get($item, 'resumen_origen.codigo_paquete')
                        ?: data_get($item, 'codigo')
                    ));
                    $codigoPaquete = $this->isKardexPackageCode($codigoPaquete) ? $codigoPaquete : '';
                    $codigoReferencia = $codigoPaquete !== '' ? $codigoPaquete : '';
                    $peso = data_get($item, 'resumen_origen.peso');
                    $peso = $peso !== null && trim((string) $peso) !== ''
                        ? $peso
                        : data_get($item, 'peso');

                    return array_merge($baseRow, [
                        'tipo_envio' => $this->resolveKardexServiceFullName($item) ?: $baseRow['tipo_envio'],
                        'detalle_items' => trim((string) data_get($item, 'titulo', data_get($item, 'nombre_servicio', ''))) ?: $baseRow['detalle_items'],
                        'detalle_resumen' => '',
                        'codigo_item' => $codigoReferencia,
                        'codigo_paquetes' => $codigoPaquete !== '' ? collect([$codigoPaquete]) : collect(),
                        'detalle_codigos' => $codigoPaquete !== '' ? [[
                            'codigo' => $codigoPaquete,
                            'source' => $item,
                        ]] : [],
                        'codigo_referencia' => $codigoReferencia,
                        'peso' => $this->normalizeKardexWeight($peso),
                        'cantidad' => max(1, (int) data_get($item, 'cantidad', 1)),
                        'importe_parcial' => round((float) data_get($item, 'total_linea', 0), 2),
                        'importe_general' => round((float) data_get($item, 'total_linea', 0), 2),
                    ]);
                })
                ->values()
                ->all();
        })->values();
    }

    private function kardexRegionalMap(Collection $rows): Collection
    {
        if (! Schema::hasTable('sucursales')) {
            return collect();
        }

        $codeColumn = collect(['codigosucursal', 'codigo_sucursal', 'codigoSucursal'])
            ->first(fn ($column) => Schema::hasColumn('sucursales', $column));

        if (! $codeColumn) {
            return collect();
        }

        $codes = $rows
            ->map(fn ($row) => trim((string) (data_get($row, 'origen_sucursal_codigo') ?: data_get($row, 'codigoSucursal'))))
            ->filter()
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            return collect();
        }

        $columns = array_values(array_filter([
            $codeColumn,
            Schema::hasColumn('sucursales', 'municipio') ? 'municipio' : null,
            Schema::hasColumn('sucursales', 'departamento') ? 'departamento' : null,
            Schema::hasColumn('sucursales', 'nombre') ? 'nombre' : null,
        ]));

        return DB::table('sucursales')
            ->whereIn($codeColumn, $codes->all())
            ->get($columns)
            ->keyBy(fn ($row) => trim((string) data_get($row, $codeColumn)));
    }

    private function formatKardexRegionalRow(array $row, Collection $regionalMap, int $index): array
    {
        $codigoSucursal = trim((string) (data_get($row, 'origen_sucursal_codigo') ?: data_get($row, 'codigoSucursal')));
        $regional = $regionalMap->get($codigoSucursal);
        $detalleCodigos = collect(data_get($row, 'detalle_codigos', []));
        $guiaCasilla = $detalleCodigos
            ->pluck('codigo')
            ->map(fn ($codigo) => $this->cleanKardexPackageReference((string) $codigo))
            ->filter()
            ->implode(', ');
        if ($guiaCasilla === '') {
            $guiaCasilla = $this->cleanKardexPackageReference((string) (data_get($row, 'codigo_referencia') ?: data_get($row, 'codigo_item')));
        }

        return [
            'nro' => $index + 1,
            'fecha' => data_get($row, 'fecha', '-'),
            'cantidad' => (int) data_get($row, 'cantidad', 0),
            'regionalRegistro' => $this->resolveKardexRegionalName($row, $regional),
            'tipoServicio' => $this->normalizeKardexServiceText(
                trim((string) data_get($row, 'tipo_envio', '')) ?: 'SIN DETALLE'
            ),
            'guiaCasilla' => $guiaCasilla !== '' ? $guiaCasilla : '-',
            'peso' => $this->normalizeKardexWeight(data_get($row, 'peso')),
            'paisCiudad' => $this->resolveKardexDestinationName($row),
            'numeroFactura' => data_get($row, 'numero_factura', '-'),
            'importe' => round((float) data_get($row, 'importe_general', 0), 2),
            'estadoEmision' => strtoupper(trim((string) data_get($row, 'estado_emision', ''))),
            'codigoSucursal' => $codigoSucursal,
            'sucursalNombre' => trim((string) data_get($row, 'origen_sucursal_nombre', '')),
        ];
    }

    private function expandKardexRegionalRow(array $row): Collection
    {
        $detalleCodigos = collect(data_get($row, 'detalle_codigos', []))
            ->map(function ($entry) {
                data_set($entry, 'codigo', $this->cleanKardexPackageReference((string) data_get($entry, 'codigo')));

                return $entry;
            })
            ->filter(fn ($entry) => trim((string) data_get($entry, 'codigo')) !== '')
            ->values();

        if ($detalleCodigos->isEmpty()) {
            $detalleCodigos = collect(data_get($row, 'codigo_paquetes', []))
                ->map(fn ($codigo) => [
                    'codigo' => $this->cleanKardexPackageReference((string) $codigo),
                    'source' => null,
                ])
                ->filter(fn ($entry) => trim((string) data_get($entry, 'codigo')) !== '')
                ->values();
        }

        if ($detalleCodigos->isEmpty()) {
            $referencia = trim((string) data_get($row, 'codigo_referencia', ''));
            if (preg_match('/Paquetes:\s*(.+)$/is', $referencia, $matches)) {
                $detalleCodigos = collect(explode(',', (string) $matches[1]))
                    ->map(fn ($codigo) => [
                        'codigo' => $this->cleanKardexPackageReference((string) $codigo),
                        'source' => null,
                    ])
                    ->filter(fn ($entry) => trim((string) data_get($entry, 'codigo')) !== '')
                    ->values();
            }
        }

        if ($detalleCodigos->count() <= 1) {
            return collect([$row]);
        }

        $totalImporte = (float) data_get($row, 'importe_general', 0);
        $fallbackImporte = $detalleCodigos->count() > 0 ? round($totalImporte / $detalleCodigos->count(), 2) : 0.0;

        return $detalleCodigos
            ->map(function ($entry) use ($row, $fallbackImporte) {
                $source = data_get($entry, 'source');
                $codigoPaquete = $this->cleanKardexPackageReference((string) data_get($entry, 'codigo'));
                $peso = data_get($source, 'resumen_origen.peso');
                $peso = $peso !== null && trim((string) $peso) !== ''
                    ? $peso
                    : data_get($source, 'peso');
                $peso = $this->normalizeKardexWeight($peso);
                $importe = (float) (
                    data_get($source, 'total_linea')
                    ?: ((float) data_get($source, 'monto_base', 0) + (float) data_get($source, 'monto_extras', 0))
                    ?: data_get($source, 'precio')
                    ?: $fallbackImporte
                );
                $cantidad = max(1, (int) data_get($source, 'cantidad', 1));

                return array_merge($row, [
                    'codigo_item' => $codigoPaquete,
                    'codigo_paquetes' => collect([$codigoPaquete]),
                    'codigo_referencia' => $codigoPaquete,
                    'detalle_codigos' => [[
                        'codigo' => $codigoPaquete,
                        'source' => $source,
                    ]],
                    'peso' => $peso,
                    'cantidad' => $cantidad,
                    'importe_parcial' => round($importe, 2),
                    'importe_general' => round($importe, 2),
                    'tipo_envio' => $this->resolveKardexServiceFullName($source)
                        ?: trim((string) data_get($row, 'tipo_envio')),
                    'detalle_items' => trim((string) (
                        data_get($source, 'titulo')
                        ?: data_get($source, 'nombre_servicio')
                        ?: data_get($row, 'detalle_items')
                    )),
                ]);
            })
            ->values();
    }

    private function resolveKardexRegionalName(array $row, ?object $regional): string
    {
        $value = trim((string) (
            data_get($regional, 'municipio')
            ?: data_get($regional, 'departamento')
            ?: data_get($row, 'origen_sucursal_departamento')
            ?: data_get($row, 'origen_sucursal_nombre')
        ));

        return $value !== '' ? mb_strtoupper($value) : '-';
    }

    private function resolveKardexDestinationName(array $row): string
    {
        $values = collect(data_get($row, 'detalle_codigos', []))
            ->map(function ($entry) {
                $source = data_get($entry, 'source');
                $city = collect([
                    data_get($source, 'resumen_origen.ciudad_destino'),
                    data_get($source, 'resumen_origen.ciudad'),
                    data_get($source, 'ciudad_destino'),
                    data_get($source, 'ciudad'),
                    data_get($source, 'destino_ciudad'),
                ])->first(fn ($value) => trim((string) $value) !== '' && trim((string) $value) !== '-');
                $country = collect([
                    data_get($source, 'resumen_origen.pais_destino'),
                    data_get($source, 'resumen_origen.pais'),
                    data_get($source, 'pais_destino'),
                    data_get($source, 'pais'),
                    data_get($source, 'destino_pais'),
                ])->first(fn ($value) => trim((string) $value) !== '' && trim((string) $value) !== '-');

                $city = $this->cleanKardexDestinationValue((string) $city);
                $country = $this->cleanKardexDestinationValue((string) $country);

                if ($city !== '' && ! $this->isBoliviaDestinationValue($country)) {
                    return trim(implode(' / ', array_filter([$city, $country])));
                }

                if ($city !== '') {
                    return $city;
                }

                if ($country !== '' && ! $this->isBoliviaDestinationValue($country)) {
                    return $country;
                }

                return $this->resolveKardexDestinationFromPackageCode((string) data_get($entry, 'codigo'));
            })
            ->filter()
            ->unique()
            ->values();

        if ($values->isNotEmpty()) {
            return $values->implode(', ');
        }

        return $this->resolveKardexDestinationFromPackageCode((string) data_get($row, 'codigo_referencia')) ?: '-';
    }

    private function cleanKardexDestinationValue(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?: '';

        return $value !== '' ? mb_strtoupper($value) : '';
    }

    private function isBoliviaDestinationValue(string $value): bool
    {
        $value = $this->cleanKardexDestinationValue($value);

        return in_array($value, ['BO', 'BOLIVIA'], true);
    }

    private function resolveKardexDestinationFromPackageCode(string $code): string
    {
        $code = mb_strtoupper(trim($this->cleanKardexPackageReference($code)));
        if (! preg_match('/([A-Z]{2})$/', $code, $matches)) {
            return '';
        }

        $countryCode = $matches[1];
        if ($countryCode === 'BO') {
            return '';
        }

        return $this->kardexIsoCountryNames()[$countryCode] ?? '';
    }

    private function kardexIsoCountryNames(): array
    {
        return [
            'AD' => 'ANDORRA',
            'AE' => 'EMIRATOS ÁRABES UNIDOS (ABU DABI, DUBAI, SHARYA, AYMAN, UMM AL-QAIWAIN, RAS AL-JAIMA Y FUYAIRA)',
            'AF' => 'AFGANISTÁN',
            'AG' => 'ANTIGUA Y BARBUDA',
            'AI' => 'ANGUILA',
            'AL' => 'ALBANIA',
            'AM' => 'ARMENIA',
            'AN' => 'ANTILLAS NEERLANDESAS (CURAÇAO, BONAIRE, SAN EUSTAQUIO, SABA Y LA PARTE MERIDIONAL DE SAN MARTÍN)',
            'AO' => 'ANGOLA (INCLUIDO CABINDA)',
            'AQ' => 'ANTÁRTIDA',
            'AR' => 'ARGENTINA',
            'AS' => 'SAMOA AMERICANA',
            'AT' => 'AUSTRIA',
            'AU' => 'AUSTRALIA',
            'AW' => 'ARUBA',
            'AZ' => 'AZERBAIYÁN',
            'BA' => 'BOSNIA-HERZEGOVINA',
            'BB' => 'BARBADOS',
            'BD' => 'BANGLADESH',
            'BE' => 'BÉLGICA',
            'BF' => 'BURKINA FASO (ALTO VOLTA)',
            'BG' => 'BULGARIA',
            'BH' => 'BAHRÉIN',
            'BI' => 'BURUNDI',
            'BJ' => 'BENÍN',
            'BM' => 'BERMUDAS',
            'BN' => 'BRUNÉI (BRUNÉI DARUSSALAM)',
            'BO' => 'BOLIVIA',
            'BR' => 'BRASIL',
            'BS' => 'BAHAMAS',
            'BT' => 'BUTÁN',
            'BV' => 'BOUVET, ISLA',
            'BW' => 'BOTSUANA',
            'BY' => 'BIELORRUSIA (BELARÚS)',
            'BZ' => 'BELICE',
            'CA' => 'CANADÁ',
            'CC' => 'COCOS, ISLA DE (KEELING)',
            'CD' => 'CONGO, REPÚBLICA DEMOCRÁTICA DEL (ZAIRE)',
            'CF' => 'CENTROAFRICANA, REPÚBLICA',
            'CG' => 'CONGO',
            'CH' => 'SUIZA',
            'CI' => 'COSTA DE MARFIL',
            'CK' => 'COOK, ISLAS',
            'CL' => 'CHILE',
            'CM' => 'CAMERÚN',
            'CN' => 'CHINA',
            'CO' => 'COLOMBIA',
            'CR' => 'COSTA RICA',
            'CS' => 'SERBIA Y MONTENEGRO',
            'CU' => 'CUBA',
            'CV' => 'CABO VERDE, REPÚBLICA DE',
            'CX' => 'NAVIDAD, ISLA',
            'CY' => 'CHIPRE',
            'CZ' => 'CHECA, REPÚBLICA',
            'DE' => 'ALEMANIA (INCLUIDA LA ISLA DE HELGOLAND)',
            'DJ' => 'YIBUTI',
            'DK' => 'DINAMARCA',
            'DM' => 'DOMINICA',
            'DO' => 'DOMINICANA, REPÚBLICA',
            'DZ' => 'ARGELIA',
            'EC' => 'ECUADOR (INCLUIDAS LAS ISLAS GALÁPAGOS)',
            'EE' => 'ESTONIA',
            'EG' => 'EGIPTO',
            'ER' => 'ERITREA',
            'ES' => 'ESPAÑA',
            'ET' => 'ETIOPÍA',
            'FI' => 'FINLANDIA (INCLUIDAS LAS ISLAS ALAND)',
            'FJ' => 'FIYI',
            'FK' => 'MALVINAS, ISLAS (FALKLANDS)',
            'FM' => 'MICRONESIA, FEDERACIÓN DE ESTADOS DE (YAP, KOSRAE, TRUK, POHNPEI)',
            'FO' => 'FEROE, ISLAS',
            'FR' => 'FRANCIA (INCLUIDOS LOS DEPARTAMENTOS FRANCESES DE ULTRAMAR: REUNIÓN, GUADALUPE, MARTINICA Y GUAYANA FRANCESA)',
            'GA' => 'GABÓN',
            'GB' => 'REINO UNIDO',
            'GD' => 'GRANADA (INCLUIDAS LAS ISLAS GRANADINAS DEL SUR)',
            'GE' => 'GEORGIA',
            'GG' => 'GUERNESEY (ISLA ANGLONORMANDA DEL CANAL)',
            'GH' => 'GHANA',
            'GI' => 'GIBRALTAR',
            'GL' => 'GROENLANDIA',
            'GM' => 'GAMBIA',
            'GN' => 'GUINEA',
            'GQ' => 'GUINEA ECUATORIAL',
            'GR' => 'GRECIA',
            'GS' => 'GEORGIA DEL SUR Y LAS ISLAS SANDWICH DEL SUR',
            'GT' => 'GUATEMALA',
            'GU' => 'GUAM',
            'GW' => 'GUINEA-BISSAU',
            'GY' => 'GUYANA',
            'HK' => 'HONG-KONG',
            'HM' => 'HEARD Y MCDONALD, ISLAS',
            'HN' => 'HONDURAS (INCLUIDAS ISLAS DEL CISNE)',
            'HR' => 'CROACIA',
            'HT' => 'HAITÍ',
            'HU' => 'HUNGRÍA',
            'ID' => 'INDONESIA',
            'IE' => 'IRLANDA',
            'IL' => 'ISRAEL',
            'IM' => 'ISLA DE MAN',
            'IN' => 'INDIA',
            'IO' => 'OCÉANO ÍNDICO, TERRITORIO BRITÁNICO DEL (ARCHIPIÉLAGO DE CHAGOS)',
            'IQ' => 'IRAQ',
            'IR' => 'IRÁN',
            'IS' => 'ISLANDIA',
            'IT' => 'ITALIA (INCLUIDO LIVIGNO)',
            'JE' => 'JERSEY (ISLA ANGLONORMANDA DEL CANAL)',
            'JM' => 'JAMAICA',
            'JO' => 'JORDANIA',
            'JP' => 'JAPÓN',
            'KE' => 'KENIA',
            'KG' => 'KIRGUISTÁN',
            'KH' => 'CAMBOYA',
            'KI' => 'KIRIBATI',
            'KM' => 'COMORAS (GRAN COMORA, ANJOUAN Y MOHÉLI)',
            'KN' => 'SAN CRISTÓBAL Y NIEVES (SAINT KITTS Y NEVIS)',
            'KP' => 'COREA DEL NORTE (REPÚBLICA POPULAR DEMOCRÁTICA DE COREA)',
            'KR' => 'COREA DEL SUR (REPÚBLICA DE COREA)',
            'KW' => 'KUWAIT',
            'KY' => 'CAIMÁN, ISLAS',
            'KZ' => 'KAZAJSTÁN',
            'LA' => 'LAOS (LAO)',
            'LB' => 'LÍBANO',
            'LC' => 'SANTA LUCÍA',
            'LI' => 'LIECHTENSTEIN',
            'LK' => 'SRI LANKA',
            'LR' => 'LIBERIA',
            'LS' => 'LESOTHO',
            'LT' => 'LITUANIA',
            'LU' => 'LUXEMBURGO',
            'LV' => 'LETONIA',
            'LY' => 'LIBIA',
            'MA' => 'MARRUECOS',
            'MC' => 'MÓNACO',
            'MD' => 'MOLDAVIA',
            'MG' => 'MADAGASCAR',
            'MH' => 'MARSHALL, ISLAS',
            'MK' => 'MACEDONIA (ANTIGUA REPÚBLICA YUGOSLAVA)',
            'ML' => 'MALI',
            'MM' => 'MYANMAR (ANTIGUA BIRMANIA)',
            'MN' => 'MONGOLIA',
            'MO' => 'MACAO',
            'MP' => 'MARIANAS DEL NORTE, ISLAS',
            'MR' => 'MAURITANIA',
            'MS' => 'MONTSERRAT',
            'MT' => 'MALTA (INCLUIDOS GOZO Y COMINO)',
            'MU' => 'MAURICIO [ISLA MAURICIO, ISLA RODRÍGUES, ISLAS AGALEGA Y CARGADOS, CARAJOS SHOALS (ISLAS SAN BRANDÓN)]',
            'MV' => 'MALDIVAS',
            'MW' => 'MALAWI',
            'MX' => 'MÉXICO',
            'MY' => 'MALASIA',
            'MZ' => 'MOZAMBIQUE',
            'NA' => 'NAMIBIA',
            'NC' => 'NUEVA CALEDONIA (INCLUIDAS LAS ISLAS LEALTAD: MARÉ, LIFOU Y OUVÉA)',
            'NE' => 'NÍGER',
            'NF' => 'NORFOLK, ISLA',
            'NG' => 'NIGERIA',
            'NI' => 'NICARAGUA (INCLUIDAS LAS ISLAS DEL MAÍZ)',
            'NL' => 'PAÍSES BAJOS',
            'NO' => 'NORUEGA (INCLUIDOS LA ISLA JAN MAYEN Y EL ARCHIPIÉLAGO SVALBARD)',
            'NP' => 'NEPAL',
            'NR' => 'NAURU',
            'NU' => 'NIUE, ISLA',
            'NZ' => 'NUEVA ZELANDA',
            'OM' => 'OMÁN',
            'PA' => 'PANAMÁ (INCLUIDA LA ANTIGUA ZONA DEL CANAL)',
            'PE' => 'PERÚ',
            'PF' => 'POLINESIA FRANCESA [ISLAS MARQUESAS, ISLA DE LA SOCIEDAD (INCLUIDO TAHITÍ), ISLAS GAMBIER, ISLAS TUAMOTÚ E ISLAS AUSTRALES INCLUIDA LA ISLA DE CLIPPERTON)]',
            'PG' => 'PAPÚA NUEVA GUINEA [PARTE ORIENTAL DE NUEVA GUINEA; ARCHIPIÉLAGO BISMARCK (INCLUIDAS: NUEVA BRETAÑA, NUEVA IRLANDA, LAVONGAI Y LAS ISLAS DEL ALMIRANTAZGO); ISLAS SALOMÓN DEL NORTE (BOUGAINVILLE Y BUKA); ISLAS TROBRIAND, ISLAS WOODLARK, ISLAS ENTRECASTEAUX Y ARCHIPIÉLAGO DE LA LOUSIADE]',
            'PH' => 'FILIPINAS',
            'PK' => 'PAKISTÁN',
            'PL' => 'POLONIA',
            'PM' => 'SAN PEDRO Y MIQUELÓN',
            'PN' => 'PITCAIRN (INCLUIDAS LAS ISLAS HENDERSON, DUCIE Y OENO)',
            'PR' => 'PUERTO RICO',
            'PS' => 'TERRITORIO PALESTINO OCUPADO (CISJORDANIA Y FRANJA DE GAZA)',
            'PT' => 'PORTUGAL (INCLUIDOS LOS ARCHIPIÉLAGOS DE LAS AZORES Y DE MADEIRA)',
            'PW' => 'PALAU',
            'PY' => 'PARAGUAY',
            'QA' => 'QATAR',
            'RO' => 'RUMANÍA',
            'RU' => 'RUSIA',
            'RW' => 'RUANDA',
            'SA' => 'ARABIA SAUDÍ',
            'SB' => 'SALOMÓN, ISLAS',
            'SC' => 'SEYCHELLES [(ISLAS MAHÉ, ISLA PRASLIN, LA DIGUE, FRAGATA Y SILHOUETTE, ISLAS ALMIRANTES (ENTRE ELLAS DESROCHES, ALPHONSE, PLATE Y COËTIVY); ISLAS FARQUHAR (ENTRE ELLAS PROVIDENCIA); ISLAS ALDABRA E ISLAS COSMOLEDO)]',
            'SD' => 'SUDÁN',
            'SE' => 'SUECIA',
            'SG' => 'SINGAPUR',
            'SH' => 'SANTA ELENA (INCLUIDOS LA ISLA DE LA ASCENSIÓN Y EL ARCHIPIÉLAGO TRISTÁN DA CUHNA)',
            'SI' => 'ESLOVENIA',
            'SK' => 'ESLOVAQUIA',
            'SL' => 'SIERRA LEONA',
            'SM' => 'SAN MARINO',
            'SN' => 'SENEGAL',
            'SO' => 'SOMALIA',
            'SR' => 'SURINAM',
            'ST' => 'SANTO TOMÉ Y PRÍNCIPE',
            'SV' => 'SALVADOR, EL',
            'SY' => 'SIRIA (REPÚBLICA ÁRABE)',
            'SZ' => 'SUAZILANDIA',
            'TC' => 'TURCAS Y CAICOS, ISLAS',
            'TD' => 'CHAD',
            'TF' => 'TIERRAS AUSTRALES FRANCESAS (ISLA DE NUEVA AMSTERDAM, ISLA SAN PABLO, LAS ISLAS CROZET Y KERGUELÉN)',
            'TG' => 'TOGO',
            'TH' => 'TAILANDIA',
            'TJ' => 'TAYIKISTÁN',
            'TK' => 'TOKELAU, ISLAS',
            'TL' => 'TIMOR LESTE',
            'TM' => 'TURKMENISTÁN',
            'TN' => 'TÚNEZ',
            'TO' => 'TONGA',
            'TR' => 'TURQUÍA',
            'TT' => 'TRINIDAD Y TOBAGO',
            'TV' => 'TUVALU',
            'TW' => 'TAIWÁN',
            'TZ' => 'TANZANIA (REPÚBLICA UNIDA DE) (TANGANICA E ISLAS DE ZANZÍBAR Y PEMBA)',
            'UA' => 'UCRANIA',
            'UG' => 'UGANDA',
            'UM' => 'MENORES ALEJADAS DE LOS EE.UU, ISLAS (BAKER, HOWLAND, JARVIS, JOHSTON, KINGMAN REEF, MIDWAY, NAVASSA, PALMIRA Y WAKE)',
            'US' => 'ESTADOS UNIDOS',
            'UY' => 'URUGUAY',
            'UZ' => 'UZBEKISTÁN',
            'VA' => 'VATICANO, CIUDAD DEL (SANTA SEDE)',
            'VC' => 'SAN VICENTE Y LAS GRANADINAS',
            'VE' => 'VENEZUELA',
            'VG' => 'VÍRGENES BRITÁNICAS, ISLAS',
            'VI' => 'VÍRGENES DE LOS EE.UU, ISLAS',
            'VN' => 'VIETNAM',
            'VU' => 'VANUATU',
            'WF' => 'WALLIS Y FUTUNA, ISLAS (INCLUIDA LA ISLA ALOFI)',
            'WS' => 'SAMOA (SAMOA OCCIDENTAL)',
            'XB' => 'BANCO CENTRAL EUROPEO',
            'XG' => 'LUXEMBURGO [POR LO QUE RESPECTA A LAS RENTAS PERCIBIDAS POR LAS SOCIEDADES A QUE SE REFIERE EL PÁRRAFO 1 DEL PROTOCOLO ANEXO AL CONVENIO DE DOBLE IMPOSICIÓN (3 JUNIO 1986)]',
            'XN' => 'ORGANISMOS INTERNACIONALES DISTINTOS DE LAS INSTITUCIONES DE LA UNIÓN EUROPEA Y DEL BANCO CENTRAL EUROPEO',
            'XU' => 'INSTITUCIONES DE LA UNIÓN EUROPEA',
            'YE' => 'YEMEN (YEMEN DEL NORTE Y YEMEN DEL SUR)',
            'YT' => 'MAYOTTE (GRAN TIERRA Y PAMANDZI)',
            'ZA' => 'SUDÁFRICA',
            'ZM' => 'ZAMBIA',
            'ZW' => 'ZIMBABUE',
        ];
    }

    private function resolveKardexServiceFullName(mixed $item): string
    {
        return $this->normalizeKardexServiceText((string) (
            data_get($item, 'resumen_origen.descripcion_servicio')
            ?: data_get($item, 'descripcion')
            ?: data_get($item, 'nombre_servicio')
            ?: data_get($item, 'titulo')
            ?: ''
        ));
    }

    private function normalizeKardexServiceText(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?: '';

        if ($this->isContractServiceDescription($value)) {
            return 'CONTRATOS';
        }

        return $value !== '' ? mb_strtoupper($value) : '';
    }

    private function extractPdfPackageCodesFromItems(Collection $items): Collection
    {
        return $items
            ->flatMap(function ($item) {
                return [
                    trim((string) data_get($item, 'codigo', '')),
                    trim((string) data_get($item, 'codigo_item', '')),
                    trim((string) data_get($item, 'codigo_paquete', '')),
                    trim((string) data_get($item, 'resumen_origen.codigo', '')),
                    trim((string) data_get($item, 'resumen_origen.codigo_item', '')),
                    trim((string) data_get($item, 'resumen_origen.codigo_paquete', '')),
                ];
            })
            ->filter(fn ($code) => $this->isKardexPackageCode((string) $code))
            ->unique()
            ->values();
    }

    private function isKardexPackageCode(string $code): bool
    {
        $code = strtoupper(trim($code));

        return $code !== ''
            && ! preg_match('/^SRVE-\d+\s*-?$/', $code)
            && ! preg_match('/^VFC-\d+$/', $code)
            && ! preg_match('/^VQC-\d+$/', $code);
    }

    private function normalizeKardexWeight(mixed $value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $weight = round((float) str_replace(',', '.', (string) $value), 3);

        return $weight > 0 ? $weight : null;
    }

    private function cleanKardexPackageReference(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value)) ?: '';

        if ($value === '') {
            return '';
        }

        if (preg_match('/Paquetes:\s*(.+)$/i', $value, $matches)) {
            $value = trim((string) $matches[1]);
        }

        return collect(explode(',', $value))
            ->map(fn ($code) => trim((string) $code))
            ->map(fn ($code) => preg_replace('/^SRVE-\d+\s*-\s*/i', '', $code) ?: '')
            ->map(fn ($code) => mb_strtoupper($code))
            ->filter(fn ($code) => $this->isKardexPackageCode($code))
            ->implode(', ');
    }

    private function isQrPaymentRow(array $row): bool
    {
        return FinancialSale::isQr($row);
    }

    private function hasQrOrderCodePrefix(string $codigoOrden): bool
    {
        $codigoOrden = strtoupper(trim($codigoOrden));

        return str_starts_with($codigoOrden, 'VQ-')
            || str_starts_with($codigoOrden, 'VQC-');
    }

    private function labelCanalEmision(string $canalEmision): string
    {
        return match (strtolower(trim($canalEmision))) {
            'qr' => 'QR',
            'oficial' => 'Envio oficial',
            default => 'Factura electronica',
        };
    }

    private function resolvePdfSectionKey(object|array $row): string
    {
        if ($this->isQrPaymentRow($row)) {
            $estadoPago = strtolower(trim((string) data_get($row, 'estado_pago', 'pendiente')));
            $estadoEmision = strtoupper(trim((string) data_get($row, 'estado_emision', 'NO_APLICA')));

            if (in_array($estadoPago, ['cancelado', 'fallido'], true)) {
                return 'qr_cancelado';
            }

            if ($estadoPago !== 'pagado') {
                return 'qr_pendiente';
            }

            if ($estadoEmision === 'FACTURADA') {
                return 'qr_facturado';
            }

            return 'qr_pagado_pendiente_factura';
        }

        return $this->resolveNonQrPdfSectionKey($row);
    }

    private function resolveNonQrPdfSectionKey(object|array $row): string
    {
        $codigoOrden = strtoupper(trim((string) data_get($row, 'codigo_orden', data_get($row, 'codigoOrden', ''))));
        $razonSocial = strtoupper(trim((string) data_get($row, 'razon_social', data_get($row, 'razonSocial', data_get($row, 'cliente.razonSocial', '')))));
        $estadoSufe = strtoupper(trim((string) data_get($row, 'estado_sufe', data_get($row, 'estadoSufe', data_get($row, 'respuesta_emision.estadoSufe', '')))));
        $canalEmision = strtolower(trim((string) data_get($row, 'canal_emision', 'factura_electronica')));
        $esOficial = (bool) data_get($row, 'es_oficial', false)
            || str_starts_with($codigoOrden, 'OFI-')
            || $razonSocial === 'ENVIO OFICIAL'
            || $estadoSufe === 'REGISTRADA_OFICIAL'
            || $canalEmision === 'oficial';

        return $esOficial ? 'oficial' : 'factura_electronica';
    }

    public function reporteVentas(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $rows=iterator_to_array($this->financialReportRows($filters), false);
        $report=FinancialReport::build($rows,0);
        $states=[];
        foreach ($rows as $row) {
            $f=$row['financiero']; $state=$f['estadoFiscal'];
            $states[$state] ??= ['estado'=>$state,'cantidad'=>0,'total'=>0.0,'ventasIncluidasEnTotalVendido'=>0,'totalVendido'=>0.0];
            $states[$state]['cantidad']++;
            $states[$state]['total']=(FinancialSale::cents($states[$state]['total'])+$f['importeCentavos'])/100;
            if ($f['incluidaEnTotalVendido']) {
                $states[$state]['ventasIncluidasEnTotalVendido']++;
                $states[$state]['totalVendido']=(FinancialSale::cents($states[$state]['totalVendido'])+$f['importeCentavos'])/100;
            }
        }
        usort($rows,fn($a,$b)=>strcmp($b['fecha']??'', $a['fecha']??''));
        return response()->json(['filters'=>$filters,'resumen'=>$report['resumen'] + [
            'ventasIncluidasEnTotalVendido'=>$report['resumen']['facturadas'], 'totalAnulado'=>$report['resumen']['totalFacturasAnuladas'],
            'totalImporteRegistros'=>$report['resumen']['totalRegistros'], 'ticketPromedio'=>$report['resumen']['facturadas'] ? round($report['resumen']['totalVendido']/$report['resumen']['facturadas'],2) : 0],
            'porEstado'=>array_values($states),'porSucursal'=>$report['sucursales'],
            'ventas'=>array_slice($rows,0,(int)($filters['limite']??100)), 'version'=>$report['version']]);
    }

    public function reporteSucursalesTotales(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $report = $this->financialReportSnapshot($filters, 0);
        return response()->json(['filters'=>$filters, 'totales'=>$report['sucursales'], 'resumen'=>$report['resumen'], 'version'=>$report['version']]);
    }

    private function aggregateBranchSalesPayloads(iterable $sales, array $totalsByBranch = []): array
    {
        foreach (FinancialReport::build($sales, 0)['sucursales'] as $branch) {
            $key = $this->branchReportSaleKey($branch);
            $totalsByBranch[$key] ??= $this->emptyBranchReportSaleTotals($branch);
            foreach ($totalsByBranch[$key] as $field => $value) {
                if (in_array($field, ['codigoSucursal', 'puntoVenta'], true)) continue;
                $totalsByBranch[$key][$field] = str_starts_with($field, 'total')
                    ? (FinancialSale::cents($value) + FinancialSale::cents($branch[$field] ?? 0)) / 100.0
                    : $value + ($branch[$field] ?? 0);
            }
        }
        return $totalsByBranch;
    }

    private function emptyBranchReportSaleTotals(array $sale): array
    {
        return [
            'codigoSucursal' => (int) ($sale['sucursal']['codigoSucursal'] ?? $sale['codigoSucursal'] ?? 0),
            'puntoVenta' => (int) ($sale['sucursal']['puntoVenta'] ?? $sale['puntoVenta'] ?? $sale['sucursal']['id'] ?? 0),
            'totalVendido' => 0.0,
            'totalQrFacturado' => 0.0,
            'totalQrPagadoPendienteFactura' => 0.0,
            'totalTarjetaFacturada' => 0.0,
            'totalTarjetaPorDetalle' => 0.0,
            'totalTarjetaCancelado' => 0.0,
            'totalTarjetaPendiente' => 0.0,
            'totalTarjetaPagadoPendienteFactura' => 0.0,
            'diferenciaCabeceraDetalleTarjeta' => 0.0,
            'totalEfectivoFacturado' => 0.0,
            'totalEcaFacturado' => 0.0,
            'totalContratosNoSumados' => 0.0,
            'facturadas' => 0,
            'qrFacturadas' => 0,
            'tarjetaFacturadas' => 0,
            'tarjetaCancelado' => 0,
            'tarjetaPendiente' => 0,
            'tarjetaPagadoPendienteFactura' => 0,
            'ecaFacturadas' => 0,
            'electronicasFacturadas' => 0,
            'contratosNoSumados' => 0,
        ];
    }

    private function branchReportSaleKey(array $sale): string
    {
        $codigoSucursal = (int) ($sale['sucursal']['codigoSucursal'] ?? $sale['codigoSucursal'] ?? 0);
        $puntoVenta = (int) ($sale['sucursal']['puntoVenta'] ?? $sale['puntoVenta'] ?? $sale['sucursal']['id'] ?? 0);

        return str_pad((string) max(0, $codigoSucursal), 3, '0', STR_PAD_LEFT).'-'.max(0, $puntoVenta);
    }

    private function isBranchReportAnnulledSale(array $sale): bool
    {
        return in_array(FinancialSale::fiscalState($sale), FinancialSale::ANNULLED, true);
    }

    private function isBranchReportQrSale(array $sale): bool
    {
        return FinancialSale::isQr($sale);
    }

    private function hasBranchReportInvoiceEvidence(array $sale): bool
    {
        $estadoSufe = strtoupper(trim((string) (($sale['estadoSufe'] ?? null) ?: ($sale['estado_sufe'] ?? ''))));
        if (in_array($estadoSufe, self::REPORT_REVENUE_FISCAL_STATES, true)) {
            return true;
        }

        $estadoEmision = strtoupper(trim((string) ($sale['estado_emision'] ?? '')));
        $statusKey = strtoupper(trim((string) data_get($sale, 'status.key', '')));
        $statusLabel = strtoupper(trim((string) data_get($sale, 'status.label', '')));
        $cuf = trim((string) (
            ($sale['cuf'] ?? null)
            ?: data_get($sale, 'status.cuf')
            ?: data_get($sale, 'seguimiento.cuf')
            ?: data_get($sale, 'respuesta_emision.factura.cuf')
            ?: data_get($sale, 'respuesta_emision.cuf')
            ?: ''
        ));
        $pdfUrl = trim((string) (
            data_get($sale, 'seguimiento.urlPdf')
            ?: data_get($sale, 'respuesta_emision.factura.pdfUrl')
            ?: data_get($sale, 'respuesta_emision.pdfUrl')
            ?: ''
        ));
        $numeroFactura = trim((string) (
            ($sale['numeroFactura'] ?? null)
            ?: data_get($sale, 'respuesta_emision.factura.nroFactura')
            ?: ''
        ));

        return $estadoEmision === 'FACTURADA'
            || $statusKey === 'FACTURADA'
            || str_contains($statusLabel, 'FACTURADA')
            || $cuf !== ''
            || $pdfUrl !== ''
            || $numeroFactura !== '';
    }

    private function countsAsBranchReportCash(array $sale, ?bool $isAnnulled = null, ?bool $isQr = null): bool
    {
        $isAnnulled ??= $this->isBranchReportAnnulledSale($sale);
        $isQr ??= $this->isBranchReportQrSale($sale);
        if ($isAnnulled || $isQr || $this->isBranchReportExcludedSale($sale)) {
            return false;
        }

        $estado = strtolower(trim((string) ($sale['estado'] ?? '')));
        $estadoEmision = strtoupper(trim((string) ($sale['estado_emision'] ?? '')));
        $statusKey = strtoupper(trim((string) data_get($sale, 'status.key', '')));
        $statusLabel = strtoupper(trim((string) data_get($sale, 'status.label', '')));
        $estadoPago = strtolower(trim((string) ($sale['estado_pago'] ?? '')));
        $estadoSufe = strtoupper(trim((string) (($sale['estadoSufe'] ?? null) ?: ($sale['estado_sufe'] ?? ''))));

        if (in_array($estadoSufe, self::REPORT_REVENUE_FISCAL_STATES, true)) {
            return true;
        }

        return $estadoPago === 'pagado'
            || in_array($statusKey, ['FACTURADA', 'EMITIDO'], true)
            || str_contains($statusLabel, 'FACTURADA')
            || str_contains($statusLabel, 'EMITIDO')
            || $estadoEmision === 'FACTURADA'
            || $estado === 'emitido';
    }

    private function isBranchReportExcludedSale(array $sale): bool
    {
        $estadoSufe = strtoupper(trim((string) (($sale['estadoSufe'] ?? null) ?: ($sale['estado_sufe'] ?? ''))));

        return $estadoSufe === 'REGISTRADA_OFICIAL'
            || $this->isBranchReportContractSale($sale)
            || $this->isBranchReportEcaSale($sale);
    }

    private function isBranchReportContractSale(array $sale): bool
    {
        $canalOperativo = strtolower(trim((string) ($sale['canal_operativo'] ?? $sale['canalOperativo'] ?? '')));
        $esCuentaPorCobrar = $this->isJavaScriptTruthy($sale['es_cuenta_por_cobrar'] ?? $sale['esCuentaPorCobrar'] ?? false);
        $empresaNombre = trim((string) ($sale['empresa_nombre'] ?? $sale['empresaNombre'] ?? ''));
        $empresaSigla = trim((string) ($sale['empresa_sigla'] ?? $sale['empresaSigla'] ?? ''));

        if ($canalOperativo === 'contrato' || $esCuentaPorCobrar || $empresaNombre !== '' || $empresaSigla !== '') {
            return true;
        }

        foreach ((array) ($sale['detalle'] ?? []) as $item) {
            foreach ($this->branchReportItemLabels($item) as $label) {
                if (
                    str_contains($label, 'servicio contratos')
                    || str_contains($label, 'servicio contrato')
                    || $label === 'contratos'
                    || $label === 'contrato'
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isBranchReportEcaSale(array $sale): bool
    {
        foreach ((array) ($sale['detalle'] ?? []) as $item) {
            foreach ($this->branchReportItemLabels($item) as $label) {
                if (str_contains($label, 'servicio eca') || preg_match('/(^|[^a-z0-9])eca([^a-z0-9]|$)/', $label) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function branchReportItemLabels($item): array
    {
        $labels = [];
        foreach (['titulo', 'nombre_servicio', 'servicio', 'descripcion', 'detalle', 'nombre'] as $field) {
            $value = data_get($item, $field);
            if ($this->isJavaScriptTruthy($value)) {
                $labels[] = mb_strtolower(trim((string) $value));
            }
        }

        return $labels;
    }

    private function isJavaScriptTruthy($value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }
        if (is_string($value)) {
            return $value !== '';
        }
        if (is_numeric($value)) {
            return (float) $value !== 0.0;
        }

        return true;
    }

    public function reporteSucursales(Request $request)
    {
        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        $report = $this->financialReportSnapshot($filters);
        $branches = array_map(function ($row) use ($report) {
            $key = $row['codigoSucursal'].'-'.$row['puntoVenta'];
            $users = array_filter($report['porUsuarios'], fn($u) => FinancialReport::branchKey($u) === $key);
            return $row + ['id'=>$key, 'sucursalNombre'=>$row['nombre'], 'departamento'=>$row['nombre'],
                'kardexDisponible'=>true, 'cantidadVentas'=>$row['facturadas'], 'cajerosUnicos'=>count($users),
                'conCufOtroEstado'=>$row['facturasAnuladas'], 'pendientes'=>$row['qrPendiente'], 'cartRechazadoDescartado'=>0];
        }, $report['sucursales']);
        return response()->json(['filters'=>$filters, 'resumen'=>$report['resumen'], 'sucursales'=>$branches,
            'detalle'=>[], 'meta'=>$report['meta'], 'version'=>$report['version']]);
    }

    public function reporteAnulaciones(Request $request)
    {
        $request->validate([
            'fechaInicio' => ['nullable', 'date'],
            'fechaFin' => ['nullable', 'date', 'after_or_equal:fechaInicio'],
            'tipo' => ['nullable', 'in:all,factura,qr'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $fechaInicio = $request->query('fechaInicio');
        $fechaFin = $request->query('fechaFin');
        $tipo = strtolower(trim((string) $request->query('tipo', 'all')));
        $queryText = mb_strtolower(trim((string) $request->query('q', '')));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('perPage', 25)));
        $grammar = DB::connection()->getQueryGrammar();

        $dateExpression = static function (string $table, array $columns) use ($grammar): string {
            $qualified = array_map(
                fn ($column) => $grammar->wrap($table.'.'.$column),
                $columns
            );

            return 'COALESCE('.implode(', ', $qualified).')';
        };
        $applyDateFilters = static function ($query, string $expression) use ($fechaInicio, $fechaFin): void {
            if ($fechaInicio) {
                $query->whereDate(DB::raw($expression), '>=', $fechaInicio);
            }
            if ($fechaFin) {
                $query->whereDate(DB::raw($expression), '<=', $fechaFin);
            }
        };
        $applyTextSearch = static function ($query, string $table, array $columns, array $numericColumns = []) use ($queryText, $grammar): void {
            if ($queryText === '' || ($columns === [] && $numericColumns === [])) {
                return;
            }

            $query->where(function ($search) use ($table, $columns, $numericColumns, $queryText, $grammar) {
                foreach ($columns as $column) {
                    $wrapped = $grammar->wrap($table.'.'.$column);
                    $search->orWhereRaw("LOWER(COALESCE({$wrapped}, '')) LIKE ?", ['%'.$queryText.'%']);
                }
                if (ctype_digit($queryText)) {
                    foreach ($numericColumns as $column) {
                        $search->orWhere($table.'.'.$column, (int) $queryText);
                    }
                }
            });
        };
        $existingColumns = static fn (string $table, array $columns): array => array_values(array_filter(
            $columns,
            fn ($column) => Schema::hasColumn($table, $column)
        ));

        $invoiceRows = collect();
        if (Schema::hasTable('ventas')) {
            $hasInvoiceAnnulledAt = Schema::hasColumn('ventas', 'anulada_at');
            $hasInvoiceFiscalState = Schema::hasColumn('ventas', 'estado_sufe');
            $invoiceQuery = DB::table('ventas');
            if ($hasInvoiceAnnulledAt || $hasInvoiceFiscalState) {
                $invoiceQuery->where(function ($annulled) use ($hasInvoiceAnnulledAt, $hasInvoiceFiscalState) {
                    if ($hasInvoiceAnnulledAt) {
                        $annulled->whereNotNull('anulada_at');
                    }
                    if ($hasInvoiceFiscalState) {
                        $method = $hasInvoiceAnnulledAt ? 'orWhereRaw' : 'whereRaw';
                        $annulled->{$method}("upper(coalesce(estado_sufe, '')) in ('ANULADA', 'ANULADO')");
                    }
                });

                $invoiceDateColumns = $existingColumns('ventas', array_filter([
                    $hasInvoiceAnnulledAt ? 'anulada_at' : null,
                    'updated_at',
                    'created_at',
                ]));
                $invoiceDateSql = $dateExpression('ventas', $invoiceDateColumns);
                $applyDateFilters($invoiceQuery, $invoiceDateSql);

                $invoiceSearchColumns = $existingColumns('ventas', [
                    'codigoOrden', 'codigoSeguimiento', 'numero_factura', 'cuf', 'razonSocial',
                    'origen_usuario_nombre', 'origen_usuario_alias', 'origen_usuario_email',
                    'origen_sucursal_nombre', 'origen_sucursal_codigo', 'departamento', 'municipio', 'anulacion_motivo',
                ]);
                $applyTextSearch($invoiceQuery, 'ventas', $invoiceSearchColumns, $existingColumns('ventas', ['codigoSucursal', 'puntoVenta']));
                $invoiceRows = $invoiceQuery
                    ->orderByRaw($invoiceDateSql.' DESC')
                    ->get($existingColumns('ventas', [
                        'id', 'codigoOrden', 'codigoSeguimiento', 'numero_factura', 'cuf', 'total',
                        'created_at', 'updated_at', 'estado_sufe', 'codigoSucursal', 'puntoVenta',
                        'municipio', 'departamento', 'razonSocial', 'origen_usuario_nombre',
                        'origen_usuario_alias', 'origen_usuario_email', 'anulada_at',
                        'anulada_por_nombre', 'anulada_por_email', 'anulacion_motivo', 'anulacion_tipo',
                        'motivo', 'origen_sucursal_codigo', 'origen_sucursal_nombre',
                    ]));
            }
        }

        $qrRows = collect();
        if (Schema::hasTable('facturacion_carts')) {
            $hasQrCancelledAt = Schema::hasColumn('facturacion_carts', 'qr_cancelado_at');
            $hasPaymentState = Schema::hasColumn('facturacion_carts', 'estado_pago');
            $qrQuery = DB::table('facturacion_carts');
            if ($hasQrCancelledAt || $hasPaymentState) {
                $qrQuery->where(function ($cancelled) use ($hasQrCancelledAt, $hasPaymentState) {
                    if ($hasQrCancelledAt) {
                        $cancelled->whereNotNull('qr_cancelado_at');
                    }
                    if ($hasPaymentState) {
                        $method = $hasQrCancelledAt ? 'orWhereRaw' : 'whereRaw';
                        $cancelled->{$method}("lower(coalesce(estado_pago, '')) = 'cancelado'");
                    }
                });
            } else {
                $qrQuery->whereRaw('1 = 0');
            }

            $qrIdentificationColumns = $existingColumns('facturacion_carts', [
                'metodo_pago', 'canal_emision', 'codigo_orden', 'qr_transaction_id',
            ]);
            if ($qrIdentificationColumns !== []) {
                $qrQuery->where(function ($isQr) use ($qrIdentificationColumns) {
                    foreach ($qrIdentificationColumns as $column) {
                        if ($column === 'codigo_orden') {
                            $isQr->orWhereRaw("upper(coalesce(codigo_orden, '')) like 'VQ-%' or upper(coalesce(codigo_orden, '')) like 'VQC-%'");
                        } elseif ($column === 'qr_transaction_id') {
                            $isQr->orWhereNotNull($column);
                        } else {
                            $isQr->orWhereRaw('lower(coalesce('.$column.", '')) = 'qr'");
                        }
                    }
                });
            } else {
                $qrQuery->whereRaw('1 = 0');
            }

            $qrDateColumns = $existingColumns('facturacion_carts', array_filter([
                $hasQrCancelledAt ? 'qr_cancelado_at' : null,
                'updated_at',
                'created_at',
            ]));
            $qrDateSql = $dateExpression('facturacion_carts', $qrDateColumns);
            $applyDateFilters($qrQuery, $qrDateSql);

            $qrSearchColumns = $existingColumns('facturacion_carts', [
                'codigo_orden', 'codigo_seguimiento', 'qr_transaction_id', 'razon_social',
                'origen_usuario_nombre', 'origen_usuario_alias', 'origen_usuario_email',
                'origen_sucursal_nombre', 'origen_sucursal_codigo', 'origen_sucursal_id',
                'qr_cancelacion_motivo', 'qr_cancelacion_mensaje',
            ]);
            $applyTextSearch($qrQuery, 'facturacion_carts', $qrSearchColumns);
            $qrRows = $qrQuery
                ->orderByRaw($qrDateSql.' DESC')
                ->get($existingColumns('facturacion_carts', [
                    'id', 'codigo_orden', 'codigo_seguimiento', 'qr_transaction_id', 'total',
                    'created_at', 'updated_at', 'estado_pago', 'origen_sucursal_codigo',
                    'origen_sucursal_nombre', 'origen_sucursal_id', 'origen_usuario_nombre',
                    'origen_usuario_alias', 'origen_usuario_email', 'qr_cancelado_at',
                    'qr_cancelado_por_nombre', 'qr_cancelado_por_email', 'qr_cancelacion_motivo',
                    'qr_cancelacion_origen', 'qr_cancelacion_transaction_id', 'qr_cancelacion_mensaje',
                    'departamento', 'municipio',
                ]));
        }

        $regionalRows = $invoiceRows->concat($qrRows);
        $regionalMap = $this->kardexRegionalMap($regionalRows)->mapWithKeys(function ($regional, $code) {
            $normalized = is_numeric($code)
                ? str_pad((string) max(0, (int) $code), 3, '0', STR_PAD_LEFT)
                : trim((string) $code);

            return [$normalized => $regional];
        });
        $resolveLocation = function ($row, string $codeColumn, string $nameColumn, string $pointColumn, string $departmentColumn) use ($regionalMap): array {
            $codigoSucursal = trim((string) (
                data_get($row, 'origen_sucursal_codigo')
                ?: data_get($row, $codeColumn, '')
            ));
            $normalizedCode = is_numeric($codigoSucursal)
                ? str_pad((string) max(0, (int) $codigoSucursal), 3, '0', STR_PAD_LEFT)
                : $codigoSucursal;
            $branch = $regionalMap->get($normalizedCode);
            $sucursal = trim((string) (
                data_get($row, $nameColumn)
                ?: data_get($branch, 'nombre')
                ?: ($codigoSucursal !== '' ? 'Sucursal '.$codigoSucursal : 'Sucursal sin dato')
            ));
            $regional = trim((string) (
                data_get($branch, 'departamento')
                ?: data_get($row, $departmentColumn)
                ?: data_get($branch, 'municipio')
                ?: data_get($branch, 'nombre')
                ?: 'Sin regional'
            ));
            $puntoVenta = trim((string) (data_get($row, $pointColumn) ?? ''));
            if ($puntoVenta === '' && is_numeric(data_get($row, 'origen_sucursal_id'))) {
                $puntoVenta = (string) data_get($row, 'origen_sucursal_id');
            }

            return [
                'regional' => mb_strtoupper($regional),
                'sucursal' => mb_strtoupper($sucursal),
                'caja' => $puntoVenta !== '' ? 'Punto de venta '.$puntoVenta : 'Punto de venta sin dato',
            ];
        };

        $invoiceItems = $invoiceRows->map(function ($venta) use ($resolveLocation) {
            $location = $resolveLocation($venta, 'codigoSucursal', 'origen_sucursal_nombre', 'puntoVenta', 'departamento');
            $cashier = trim((string) ($venta->origen_usuario_nombre ?? $venta->origen_usuario_alias ?? $venta->origen_usuario_email ?? ''));
            $cancelledBy = trim((string) ($venta->anulada_por_nombre ?? $venta->anulada_por_email ?? ''));
            $status = strtoupper(trim((string) ($venta->estado_sufe ?? 'ANULADA')));
            $cancelReason = trim((string) ($venta->anulacion_motivo ?? $venta->motivo ?? $venta->anulacion_tipo ?? ''));

            return array_merge([
                'id' => 'factura-'.(int) $venta->id,
                'tipo' => 'factura',
                'tipoLabel' => 'Factura anulada',
                'fecha' => $venta->anulada_at ?? $venta->updated_at ?? $venta->created_at,
                'estado' => $status !== '' ? $status : 'ANULADA',
                'codigoOrden' => trim((string) ($venta->codigoOrden ?? '')),
                'numeroFactura' => trim((string) ($venta->numero_factura ?? '')),
                'cuf' => trim((string) ($venta->cuf ?? '')),
                'transactionId' => '',
                'cajero' => $cashier !== '' ? $cashier : 'Sin usuario registrado',
                'anuladoPor' => $cancelledBy !== '' ? $cancelledBy : 'No registrado',
                'monto' => (float) ($venta->total ?? 0),
                'motivo' => $cancelReason,
            ], $location);
        });

        $qrItems = $qrRows->map(function ($cart) use ($resolveLocation) {
            $location = $resolveLocation($cart, 'origen_sucursal_codigo', 'origen_sucursal_nombre', 'puntoVenta', 'departamento');
            $cashier = trim((string) ($cart->origen_usuario_nombre ?? $cart->origen_usuario_alias ?? $cart->origen_usuario_email ?? ''));
            $cancelledBy = trim((string) ($cart->qr_cancelado_por_nombre ?? $cart->qr_cancelado_por_email ?? ''));
            $status = strtoupper(trim((string) ($cart->estado_pago ?? 'CANCELADO')));
            $cancelReason = trim((string) ($cart->qr_cancelacion_motivo ?? $cart->qr_cancelacion_mensaje ?? ''));

            return array_merge([
                'id' => 'qr-'.(int) $cart->id,
                'tipo' => 'qr',
                'tipoLabel' => 'QR anulado',
                'fecha' => $cart->qr_cancelado_at ?? $cart->updated_at ?? $cart->created_at,
                'estado' => $status !== '' ? $status : 'CANCELADO',
                'codigoOrden' => trim((string) ($cart->codigo_orden ?? '')),
                'numeroFactura' => '',
                'cuf' => '',
                'transactionId' => trim((string) ($cart->qr_cancelacion_transaction_id ?? $cart->qr_transaction_id ?? '')),
                'cajero' => $cashier !== '' ? $cashier : 'Sin usuario registrado',
                'anuladoPor' => $cancelledBy !== '' ? $cancelledBy : 'No registrado',
                'monto' => (float) ($cart->total ?? 0),
                'motivo' => $cancelReason,
            ], $location);
        });

        $allItems = $invoiceItems->concat($qrItems)->sortByDesc(function ($item) {
            try {
                return $item['fecha'] ? Carbon::parse($item['fecha'])->timestamp : 0;
            } catch (\Throwable) {
                return 0;
            }
        })->values();
        $filteredItems = $allItems->when($tipo === 'factura', fn ($items) => $items->where('tipo', 'factura'))
            ->when($tipo === 'qr', fn ($items) => $items->where('tipo', 'qr'))
            ->values();
        $summary = [
            'total' => $filteredItems->count(),
            'facturas' => $filteredItems->where('tipo', 'factura')->count(),
            'qrs' => $filteredItems->where('tipo', 'qr')->count(),
        ];
        $total = $filteredItems->count();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);

        return response()->json([
            'rows' => $filteredItems->slice(($page - 1) * $perPage, $perPage)->values(),
            'summary' => $summary,
            'pagination' => [
                'page' => $page,
                'perPage' => $perPage,
                'total' => $total,
                'totalPages' => $totalPages,
            ],
            'filters' => [
                'fechaInicio' => $fechaInicio,
                'fechaFin' => $fechaFin,
                'tipo' => $tipo !== '' ? $tipo : 'all',
                'q' => $queryText,
            ],
        ]);
    }

    public function reporteSucursalesUsuarios(Request $request)
    {
        $request->validate(['codigoSucursal'=>['required','integer','min:0'], 'puntoVenta'=>['required','integer','min:0']]);
        return $this->kardexUsuarios($request);
    }

    public function reporteSucursalesIncidencias(Request $request)
    {
        $startedAt = $this->reportStartedAt();
        Log::info('ventas.reporteSucursalesIncidencias.start', $this->reportLogContext($request));

        $request->validate([
            'codigoSucursal' => ['required', 'integer', 'min:0'],
            'puntoVenta' => ['required', 'integer', 'min:0'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $filters = $this->requestIdentityFilters($request);
        $filters['codigoSucursal'] = (int) $request->query('codigoSucursal');
        $filters['puntoVenta'] = (int) $request->query('puntoVenta');
        $filters['q'] = trim((string) $request->query('q', '')) ?: null;

        Log::info('ventas.reporteSucursalesIncidencias.filters', $this->reportLogContext($request, [
            'filters' => $filters,
            'codigoSucursal_is_zero' => $filters['codigoSucursal'] === 0,
            'puntoVenta_is_zero' => $filters['puntoVenta'] === 0,
        ]));

        $ventaIncidencias = $this->applyNonContractVentaFilters($this->buildVentaReportQuery($filters))
            ->when(Schema::hasTable('facturacion_carts'), function ($query) {
                $query->whereNotExists(function ($reviewedDiscarded) {
                    $reviewedDiscarded->select(DB::raw('1'))
                        ->from('facturacion_carts as fc_review')
                        ->whereRaw('cast(fc_review.id as varchar) = cast(ventas.origen_venta_id as varchar)')
                        ->whereRaw("lower(coalesce(fc_review.estado, '')) = 'descartado'")
                        ->whereRaw("upper(coalesce(fc_review.estado_emision, 'NO_APLICA')) = 'RECHAZADA'")
                        ->whereNotNull('fc_review.incidencia_revisada_at');
                });
            })
            ->where(function ($scope) {
                $scope->whereRaw("upper(coalesce(estado_sufe, '')) = 'OBSERVADA'")
                    ->orWhereRaw("upper(coalesce(estado_sufe, '')) in ('RECEPCIONADA', 'CONTINGENCIA_CREADA')")
                    ->orWhere(function ($inner) {
                        $inner->whereRaw("coalesce(cuf, '') <> ''")
                            ->whereRaw("upper(coalesce(estado_sufe, '')) not in ('PROCESADA', 'REGISTRADA_OFICIAL', 'OBSERVADA', 'RECEPCIONADA', 'CONTINGENCIA_CREADA')");
                    });
            })
            ->where(function ($scope) {
                $scope->whereRaw("upper(coalesce(estado_sufe, '')) <> 'CONTINGENCIA_CREADA'")
                    ->orWhereRaw("trim(coalesce(cast(numero_factura as varchar), '')) in ('', '-', '0')")
                    ->orWhereRaw("trim(coalesce(cuf, '')) = ''");
            })
            ->latest('created_at')
            ->get([
                'id',
                'codigoOrden',
                'codigoSeguimiento',
                'razonSocial',
                'total',
                'created_at',
                'estado_sufe',
                'origen_usuario_nombre',
                'origen_usuario_alias',
                'origen_usuario_email',
            ])
            ->map(function ($venta) {
                $estado = strtoupper(trim((string) ($venta->estado_sufe ?? '')));
                $type = match ($estado) {
                    'OBSERVADA' => 'observada',
                    'RECEPCIONADA', 'CONTINGENCIA_CREADA' => 'pendiente',
                    'ANULADA', 'ANULADO' => 'factura_anulada',
                    default => 'otro_estado',
                };

                return [
                    'key' => 'venta-'.$venta->id,
                    'type' => $type,
                    'title' => match ($type) {
                        'observada' => 'Factura observada',
                        'pendiente' => 'Factura pendiente',
                        'factura_anulada' => 'Factura anulada',
                        default => 'Factura con otro estado',
                    },
                    'status' => $estado !== '' ? $estado : 'SIN_ESTADO',
                    'code' => trim((string) ($venta->codigoOrden ?? '')) ?: ('#'.$venta->id),
                    'tracking' => trim((string) ($venta->codigoSeguimiento ?? '')),
                    'customer' => trim((string) ($venta->razonSocial ?? '')) ?: 'Sin cliente',
                    'amount' => (float) ($venta->total ?? 0),
                    'createdAt' => $venta->created_at,
                    'user' => trim((string) ($venta->origen_usuario_nombre ?? $venta->origen_usuario_alias ?? $venta->origen_usuario_email ?? '')) ?: 'Sin usuario',
                    'message' => match ($type) {
                        'observada' => 'La factura fue observada y requiere revisiÃƒÆ’Ã‚Â³n.',
                        'pendiente' => 'La factura sigue pendiente de procesamiento o confirmaciÃƒÆ’Ã‚Â³n.',
                        'factura_anulada' => 'La factura fue anulada y no debe contarse como venta vÃƒÆ’Ã‚Â¡lida.',
                        default => 'La factura tiene un estado fiscal distinto al esperado y requiere revisiÃƒÆ’Ã‚Â³n.',
                    },
                ];
            });

        $qrIncidencias = collect();
        $cartRejectedIncidencias = collect();
        if (Schema::hasTable('facturacion_carts')) {
            $cartHasLinkedVentaExpr = $this->cartHasLinkedVentaExpr('facturacion_carts');
            $cartHasActiveLinkedVentaExpr = $this->cartHasDocumentedLinkedVentaExpr('facturacion_carts');
            $cartFacturaEmitidaExpr = "(
                ({$cartHasLinkedVentaExpr} and {$cartHasActiveLinkedVentaExpr})
                or (not {$cartHasLinkedVentaExpr} and upper(coalesce(estado_emision, 'NO_APLICA')) = 'FACTURADA')
            )";
            $qrIncidencias = $this->applyNonContractFacturacionCartFilters($this->buildFacturacionCartReportQuery($filters))
                ->where(function ($scope) {
                    $scope->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                        ->orWhereRaw("lower(coalesce(canal_emision, '')) = 'qr'")
                        ->orWhereRaw("upper(coalesce(codigo_orden, '')) like 'VQ-%'")
                        ->orWhereRaw("upper(coalesce(codigo_orden, '')) like 'VQC-%'");
                })
                ->where(function ($scope) use ($cartFacturaEmitidaExpr) {
                    $scope->where(function ($paidNoFactura) use ($cartFacturaEmitidaExpr) {
                        $paidNoFactura->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pagado'")
                            ->whereRaw("not {$cartFacturaEmitidaExpr}");
                    })->orWhere(function ($cancelled) {
                        $cancelled->whereRaw("lower(coalesce(estado_pago, 'pendiente')) in ('cancelado', 'fallido')");
                    })->orWhere(function ($pending) {
                        $pending->whereRaw("lower(coalesce(estado_pago, 'pendiente')) not in ('pagado', 'cancelado', 'fallido')");
                    })->orWhereRaw("upper(coalesce(mensaje_emision, '')) like '%QR_MISSING_SHIPMENT_DATA%'")
                      ->orWhereRaw("upper(coalesce(mensaje_emision, '')) like '%QR_AMOUNT_MISMATCH%'");
                })
                ->latest('created_at')
                ->get([
                    'id',
                    'codigo_orden',
                    'codigo_seguimiento',
                    'razon_social',
                    'total',
                    'created_at',
                    'estado_pago',
                    'estado_emision',
                    'mensaje_emision',
                    'incidencia_revisada_at',
                    'incidencia_revisada_por',
                    'incidencia_revision_nota',
                    'origen_usuario_nombre',
                    'origen_usuario_alias',
                    'origen_usuario_email',
                ])
                ->map(function ($cart) {
                    $estadoPago = strtolower(trim((string) ($cart->estado_pago ?? 'pendiente')));
                    $estadoEmision = strtoupper(trim((string) ($cart->estado_emision ?? 'NO_APLICA')));
                    $mensajeEmision = strtoupper((string) ($cart->mensaje_emision ?? ''));
                    $type = str_contains($mensajeEmision, 'QR_AMOUNT_MISMATCH')
                        ? 'qr_monto_inconsistente'
                        : (str_contains($mensajeEmision, 'QR_MISSING_SHIPMENT_DATA')
                            ? 'qr_pago_sin_datos_envio'
                            : 'qr_pendiente');

                    if ($type === 'qr_pendiente' && $estadoPago === 'pagado' && $estadoEmision !== 'FACTURADA') {
                        $type = 'qr_pagado_sin_factura';
                    } elseif ($type === 'qr_pendiente' && in_array($estadoPago, ['cancelado', 'fallido'], true)) {
                        $type = 'qr_anulado';
                    }

                    return [
                        'key' => 'cart-'.$cart->id,
                        'type' => $type,
                        'title' => match ($type) {
                            'qr_pagado_sin_factura' => 'QR pagado sin factura',
                            'qr_monto_inconsistente' => 'QR con monto discrepante',
                            'qr_pago_sin_datos_envio' => 'QR pagado sin datos de envío',
                            'qr_anulado' => 'QR anulado',
                            default => 'QR pendiente',
                        },
                        'status' => strtoupper($estadoPago !== '' ? $estadoPago : 'PENDIENTE'),
                        'code' => trim((string) ($cart->codigo_orden ?? '')) ?: ('QR-'.$cart->id),
                        'tracking' => trim((string) ($cart->codigo_seguimiento ?? '')),
                        'customer' => trim((string) ($cart->razon_social ?? '')) ?: 'Sin cliente',
                        'amount' => (float) ($cart->total ?? 0),
                        'createdAt' => $cart->created_at,
                        'user' => trim((string) ($cart->origen_usuario_nombre ?? $cart->origen_usuario_alias ?? $cart->origen_usuario_email ?? '')) ?: 'Sin usuario',
                        'reviewedAt' => $cart->incidencia_revisada_at,
                        'reviewedBy' => $cart->incidencia_revisada_por,
                        'reviewNote' => $cart->incidencia_revision_nota,
                        'message' => match ($type) {
                            'qr_monto_inconsistente' => trim((string) ($cart->mensaje_emision ?? 'El monto informado por Qhantuy difiere del solicitado; requiere revisión manual.')),
                            'qr_pago_sin_datos_envio' => trim((string) ($cart->mensaje_emision ?? 'El pago fue confirmado, pero faltan datos para registrar el envío.')),
                            'qr_pagado_sin_factura' => 'El cobro QR fue confirmado, pero la factura aÃƒÆ’Ã‚Âºn no fue emitida.',
                            'qr_anulado' => 'El intento de cobro QR fue cancelado o fallÃƒÆ’Ã‚Â³.',
                            default => 'El cobro QR sigue pendiente de pago.',
                        },
                    ];
                });

            $cartRejectedIncidencias = $this->applyNonContractFacturacionCartFilters($this->buildFacturacionCartReportQuery($filters))
                ->whereRaw("lower(coalesce(estado, '')) = 'descartado'")
                ->whereRaw("upper(coalesce(estado_emision, 'NO_APLICA')) = 'RECHAZADA'")
                ->whereNull('incidencia_revisada_at')
                ->latest('created_at')
                ->get([
                    'id',
                    'codigo_orden',
                    'codigo_seguimiento',
                    'razon_social',
                    'total',
                    'created_at',
                    'estado',
                    'estado_emision',
                    'incidencia_revisada_at',
                    'incidencia_revisada_por',
                    'incidencia_revision_nota',
                    'origen_usuario_nombre',
                    'origen_usuario_alias',
                    'origen_usuario_email',
                ])
                ->map(function ($cart) {
                    return [
                        'key' => 'cart-rejected-'.$cart->id,
                        'type' => 'factura_descartada',
                        'title' => 'Factura rechazada descartada',
                        'status' => 'DESCARTADA',
                        'code' => trim((string) ($cart->codigo_orden ?? '')) ?: ('FC-'.$cart->id),
                        'tracking' => trim((string) ($cart->codigo_seguimiento ?? '')),
                        'customer' => trim((string) ($cart->razon_social ?? '')) ?: 'Sin cliente',
                        'amount' => (float) ($cart->total ?? 0),
                        'createdAt' => $cart->created_at,
                        'user' => trim((string) ($cart->origen_usuario_nombre ?? $cart->origen_usuario_alias ?? $cart->origen_usuario_email ?? '')) ?: 'Sin usuario',
                        'reviewedAt' => $cart->incidencia_revisada_at,
                        'reviewedBy' => $cart->incidencia_revisada_por,
                        'reviewNote' => $cart->incidencia_revision_nota,
                        'message' => 'La factura fue rechazada y la venta se descarto localmente; requiere revision manual.',
                    ];
                });
        }

        $incidencias = $ventaIncidencias
            ->concat($qrIncidencias)
            ->concat($cartRejectedIncidencias)
            ->sortByDesc(fn ($item) => (string) ($item['createdAt'] ?? ''))
            ->values();

        Log::info('ventas.reporteSucursalesIncidencias.ready', $this->reportLogContext($request, [
            'elapsed_ms' => $this->reportElapsedMs($startedAt),
            'incidencias_count' => $incidencias->count(),
            'first_incidencia' => $incidencias->first(),
        ]));

        return response()->json([
            'filters' => $filters,
            'sucursal' => [
                'codigoSucursal' => (int) $filters['codigoSucursal'],
                'puntoVenta' => (int) $filters['puntoVenta'],
            ],
            'resumen' => [
                'incidencias' => $incidencias->count(),
            ],
            'incidencias' => $incidencias->values(),
        ]);
    }

    private function buildFacturacionCartReportQuery(array $filters)
    {
        $query = DB::table('facturacion_carts')
            ->where(function ($builder) {
                $builder->whereRaw("lower(coalesce(estado, '')) <> 'borrador'")
                    ->orWhere(function ($qr) {
                        $qr->whereRaw("lower(coalesce(estado, '')) = 'borrador'")
                            ->whereRaw("lower(coalesce(metodo_pago, '')) = 'qr'")
                            ->whereRaw("lower(coalesce(estado_pago, 'pendiente')) = 'pagado'")
                            ->whereNotNull('qr_transaction_id')
                            ->whereRaw("upper(coalesce(estado_emision, 'NO_APLICA')) in ('PENDIENTE','ERROR','RECHAZADA','NO_APLICA')");
                    })
                    ->orWhere(function ($uncertain) {
                        $uncertain->whereRaw("lower(coalesce(estado, '')) = 'borrador'")
                            ->whereRaw("upper(coalesce(estado_emision, '')) = 'EMISION_INCIERTA'");
                    });
            });

        $hasStartDate = ! empty($filters['fechaInicio']);
        $hasEndDate = ! empty($filters['fechaFin']);
        if ($hasStartDate || $hasEndDate) {
            $start = $hasStartDate ? Carbon::parse($filters['fechaInicio'])->startOfDay() : null;
            $endExclusive = $hasEndDate ? Carbon::parse($filters['fechaFin'])->addDay()->startOfDay() : null;
            $applyBounds = static function ($scope, string $column) use ($start, $endExclusive): void {
                if ($start) {
                    $scope->where($column, '>=', $start);
                }
                if ($endExclusive) {
                    $scope->where($column, '<', $endExclusive);
                }
            };

            if (Schema::hasColumn('facturacion_carts', 'emitido_en')) {
                // Preserve COALESCE(emitido_en, created_at) semantics while
                // keeping each timestamp predicate usable by a normal index.
                $query->where(function ($dateScope) use ($applyBounds): void {
                    $dateScope->where(function ($issued) use ($applyBounds): void {
                        $applyBounds($issued, 'emitido_en');
                    })->orWhere(function ($created) use ($applyBounds): void {
                        $created->whereNull('emitido_en');
                        $applyBounds($created, 'created_at');
                    });
                });
            } else {
                $applyBounds($query, 'created_at');
            }
        }

        foreach (['origen_usuario_id', 'origen_sucursal_id'] as $field) {
            $fieldExists = $field === 'origen_sucursal_id'
                ? $this->hasCartOrigenSucursalIdColumn()
                : Schema::hasColumn('facturacion_carts', $field);
            if (! empty($filters[$field]) && $fieldExists) {
                $query->where($field, (string) $filters[$field]);
            }
        }

        if (! empty($filters['origen_usuario_email']) && $this->hasCartOrigenUsuarioEmailColumn()) {
            $query->whereRaw('lower(coalesce(origen_usuario_email, ?)) = ?', ['', strtolower((string) $filters['origen_usuario_email'])]);
        }

        if (! empty($filters['origen_usuario_alias']) && $this->hasCartOrigenUsuarioAliasColumn()) {
            $query->whereRaw('lower(coalesce(origen_usuario_alias, ?)) = ?', ['', strtolower((string) $filters['origen_usuario_alias'])]);
        }

        if (! empty($filters['origen_usuario_carnet']) && $this->hasCartOrigenUsuarioCarnetColumn()) {
            $query->whereRaw("upper(replace(coalesce(origen_usuario_carnet, ''), ' ', '')) = ?", [(string) $filters['origen_usuario_carnet']]);
        }

        $this->applyKardexIdentitySetFilter($query, $filters, 'facturacion_carts');

        if (array_key_exists('codigoSucursal', $filters) && $filters['codigoSucursal'] !== null && $this->hasCartOrigenSucursalCodigoColumn()) {
            $query->where('origen_sucursal_codigo', (string) $filters['codigoSucursal']);
        }

        if (array_key_exists('puntoVenta', $filters) && $filters['puntoVenta'] !== null && $this->hasCartOrigenSucursalIdColumn()) {
            $query->where('origen_sucursal_id', (string) $filters['puntoVenta']);
        }

        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function ($search) use ($term) {
                $search->where('codigo_orden', 'like', $term)
                    ->orWhere('codigo_seguimiento', 'like', $term)
                    ->orWhere('codigo_seguimiento_fiscal', 'like', $term)
                    ->orWhere('qr_transaction_id', 'like', $term)
                    ->orWhere('razon_social', 'like', $term)
                    ->orWhere('numero_documento', 'like', $term)
                    ->orWhere('mensaje_emision', 'like', $term)
                    ->orWhere('origen_usuario_id', 'like', $term)
                    ->orWhere('origen_usuario_nombre', 'like', $term)
                    ->orWhere('origen_sucursal_nombre', 'like', $term);

                if ($this->hasCartOrigenUsuarioEmailColumn()) {
                    $search->orWhere('origen_usuario_email', 'like', $term);
                }
                if ($this->hasCartOrigenUsuarioAliasColumn()) {
                    $search->orWhere('origen_usuario_alias', 'like', $term);
                }
                if ($this->hasCartOrigenUsuarioCarnetColumn()) {
                    $search->orWhere('origen_usuario_carnet', 'like', $term);
                }
            });
        }

        return $query;
    }

    private function cartHasLinkedVentaExpr(string $cartAlias = 'facturacion_carts'): string
    {
        return "exists (
            select 1
            from ventas as venta_qr
            where cast(venta_qr.origen_venta_id as varchar) = cast({$cartAlias}.id as varchar)
                and venta_qr.origen_venta_tipo in ('facturacion_cart', 'facturacion_cart_remote')
                and venta_qr.estado = 1
        )";
    }

    private function cartHasDocumentedLinkedVentaExpr(string $cartAlias = 'facturacion_carts'): string
    {
        return "exists (
            select 1
            from ventas as venta_qr
            where cast(venta_qr.origen_venta_id as varchar) = cast({$cartAlias}.id as varchar)
                and venta_qr.origen_venta_tipo in ('facturacion_cart', 'facturacion_cart_remote')
                and venta_qr.estado = 1
                and (
                    upper(coalesce(venta_qr.estado_sufe, '')) in ('PROCESADA', 'REGISTRADA_OFICIAL', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA')
                    or (
                        upper(coalesce(venta_qr.estado_sufe, '')) = 'CONTINGENCIA_CREADA'
                        and trim(coalesce(cast(venta_qr.numero_factura as varchar), '')) not in ('', '-', '0')
                        and trim(coalesce(venta_qr.cuf, '')) <> ''
                    )
                )
        )";
    }

    private function facturacionCartFiscalBackfillMap($cartRows): array
    {
        $cartIds = collect($cartRows)
            ->pluck('id')
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        if ($cartIds === []) {
            return [];
        }

        $columns = [
            'id',
            'origen_venta_id',
            'estado_sufe',
            'codigoSeguimiento',
            'numero_factura',
            'cuf',
            'url_pdf',
            'url_xml',
        ];
        foreach ([
            'anulada_at',
            'anulada_por_user_id',
            'anulada_por_nombre',
            'anulada_por_email',
            'anulacion_motivo',
            'anulacion_tipo',
        ] as $column) {
            if (Schema::hasColumn('ventas', $column)) {
                $columns[] = $column;
            }
        }

        return Venta::query()
            ->whereIn(DB::raw('cast(origen_venta_id as varchar)'), $cartIds)
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->orderByDesc('id')
            ->get($columns)
            ->groupBy(fn ($venta) => trim((string) ($venta->origen_venta_id ?? '')))
            ->map(fn ($rows) => $rows->first())
            ->toArray();
    }

    private function facturacionCartNotificationBackfillMap(array $seguimientos): array
    {
        return $this->latestNotificationsMapFromSeguimientos($seguimientos);
    }

    private function facturacionCartStatusPayload(object $cart, ?object $linkedVenta = null): array
    {
        $canal = strtolower(trim((string) ($cart->canal_emision ?? '')));
        $estado = strtolower(trim((string) ($cart->estado ?? '')));
        $estadoPago = strtolower(trim((string) ($cart->estado_pago ?? 'pendiente')));
        $estadoEmision = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        $canConsult = $this->canConsultFacturacionCart($cart);
        $respuestaEmision = json_decode((string) ($cart->respuesta_emision ?? ''), true);
        if (! is_array($respuestaEmision)) {
            $respuestaEmision = [];
        }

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
            && ! $isLinkedVentaAnnulled
            && ! $isLinkedVentaAnnulmentPending;
        $hasLinkedFiscalBilling = ! $isLinkedVentaAnnulled
            && ! $isLinkedVentaAnnulmentPending
            && ($estadoEmision === 'FACTURADA'
                || $linkedVentaStatus === 'PROCESADA'
                || ! blank($linkedVenta->cuf ?? null));

        if (in_array($estadoEmision, ['EMITIENDO', 'EMISION_INCIERTA'], true)) {
            return $this->makeStatusPayload('cart', $estadoEmision, [
                'can_emit' => false,
                'can_consult' => $estadoEmision === 'EMITIENDO' && $canConsult,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        if ($estadoEmision === 'PENDIENTE' && $canal !== 'qr') {
            return $this->makeStatusPayload('cart', 'PENDIENTE', [
                'can_emit' => false,
                'can_consult' => $canConsult,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        if ($estado === 'descartado') {
            return $this->makeStatusPayload('cart', 'DESCARTADA', [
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
                    'FACTURADA' => $this->makeStatusPayload('cart', 'FACTURADA', [
                        'can_annul' => $canAnnul,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    'PENDIENTE' => $this->makeStatusPayload('cart', 'PENDIENTE', [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    'RECHAZADA' => $this->makeStatusPayload('cart', 'RECHAZADA', [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    'ERROR' => $this->makeStatusPayload('cart', 'ERROR', [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                    default => $this->makeStatusPayload('cart', $estadoEmision, [
                        'can_consult' => true,
                        'cuf' => $cuf !== '' ? $cuf : null,
                    ]),
                };
            }
            if ($isLinkedVentaAnnulmentPending || $estadoEmision === 'ANULACION_SOLICITADA') {
                return $this->makeStatusPayload('cart', 'ANULACION_SOLICITADA', [
                    'can_consult' => true,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($isLinkedVentaAnnulled || $estadoEmision === 'ANULADA') {
                return $this->makeStatusPayload('cart', 'QR_PAGADO', [
                    'can_emit' => true,
                    'can_emit_same_data' => true,
                    'emit_payload' => [
                        'canal_emision' => 'factura_electronica',
                        'codigo_orden_mode' => 'new',
                        'reuse_cart_billing_data' => true,
                        'preserve_paid_qr_payment' => true,
                    ],
                    'cuf' => null,
                ]);
            }
            if ($isLinkedVentaAnnulmentObserved || $estadoEmision === 'ANULACION_OBSERVADA') {
                return $this->makeStatusPayload('cart', 'ANULACION_OBSERVADA', [
                    'can_consult' => true,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($hasLinkedFiscalBilling && ($estadoPago === 'pagado' || $estado === 'emitido')) {
                return $this->makeStatusPayload('cart', 'FACTURADA', [
                    'can_annul' => $canAnnul,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if (($estadoPago === 'pagado' || $estado === 'emitido') && $canal !== 'qr' && in_array($estadoEmision, ['PENDIENTE', 'RECHAZADA', 'ERROR'], true)) {
                return $this->makeStatusPayload('cart', $estadoEmision, [
                    'can_consult' => $canConsult,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }
            if ($estadoPago === 'pagado' || $estado === 'emitido') {
                return $this->makeStatusPayload('cart', 'QR_PAGADO', [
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
                return $this->makeStatusPayload('cart', 'QR_ANULADO', [
                    'can_consult' => $canConsult,
                    'cuf' => $cuf !== '' ? $cuf : null,
                ]);
            }

            return $this->makeStatusPayload('cart', 'QR_PENDIENTE', [
                'can_cancel' => true,
                'can_consult' => $canConsult,
                'cuf' => $cuf !== '' ? $cuf : null,
            ]);
        }

        return match ($estadoEmision) {
            'FACTURADA' => $this->makeStatusPayload('cart', 'FACTURADA', ['can_annul' => $canAnnul, 'cuf' => $cuf !== '' ? $cuf : null]),
            'PENDIENTE' => $this->makeStatusPayload('cart', 'PENDIENTE', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            'RECHAZADA' => $this->makeStatusPayload('cart', 'RECHAZADA', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            'ERROR' => $this->makeStatusPayload('cart', 'ERROR', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            'NO_APLICA' => $this->makeStatusPayload('cart', 'NO_APLICA', ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
            default => $this->makeStatusPayload('cart', strtoupper($estado !== '' ? $estado : 'SIN_ESTADO'), ['can_consult' => $canConsult, 'cuf' => $cuf !== '' ? $cuf : null]),
        };
    }

    private function canConsultFacturacionCart(object $cart): bool
    {
        $estadoEmision = strtoupper(trim((string) ($cart->estado_emision ?? '')));
        $estadoPago = strtolower(trim((string) ($cart->estado_pago ?? 'pendiente')));
        $codigoSeguimiento = trim((string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')));
        $transactionId = trim((string) ($cart->qr_transaction_id ?? ''));

        if ($codigoSeguimiento !== '' && in_array($estadoEmision, ['PENDIENTE', 'ERROR', 'RECHAZADA', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true)) {
            return true;
        }

        return $transactionId !== ''
            && in_array($estadoPago, ['pendiente', 'pagado', 'cancelado'], true)
            && in_array($estadoEmision, ['', 'NO_APLICA', 'PENDIENTE', 'ERROR', 'RECHAZADA', 'ANULACION_SOLICITADA', 'ANULACION_OBSERVADA'], true);
    }

    private function facturacionCartNumeroFactura(?string $respuestaEmision): ?string
    {
        return $this->extractNumeroFacturaFromDetalle($respuestaEmision);
    }

    private function sanitizeQrFiscalResponseForDisplay(array $response, ?object $linkedVenta, object $cart): array
    {
        $linkedVentaStatus = strtoupper(trim((string) ($linkedVenta->estado_sufe ?? '')));
        $isLinkedVentaAnnulled = in_array($linkedVentaStatus, ['ANULADA', 'ANULADO'], true);
        $isPaidQrWithoutFiscalInvoice = strtolower(trim((string) ($cart->metodo_pago ?? ''))) === 'qr'
            && strtolower(trim((string) ($cart->estado_pago ?? 'pendiente'))) === 'pagado'
            && trim((string) ($cart->qr_transaction_id ?? '')) !== ''
            && in_array(strtoupper(trim((string) ($cart->estado_emision ?? 'NO_APLICA'))), ['NO_APLICA', 'ANULADA'], true);

        if (! $isLinkedVentaAnnulled && ! $isPaidQrWithoutFiscalInvoice) {
            return $response;
        }

        unset($response['cuf'], $response['pdfUrl'], $response['xmlUrl'], $response['codigoSeguimiento']);

        if (isset($response['factura']) && is_array($response['factura'])) {
            unset(
                $response['factura']['cuf'],
                $response['factura']['nroFactura'],
                $response['factura']['numeroFactura'],
                $response['factura']['pdfUrl'],
                $response['factura']['xmlUrl']
            );

            if ($response['factura'] === []) {
                unset($response['factura']);
            }
        }

        $response['facturada'] = false;
        $response['estado'] = 'NO_APLICA';

        return $response;
    }

    private function facturacionCartItemsMapFromRows($cartRows): array
    {
        $cartIds = collect($cartRows)
            ->pluck('id')
            ->map(fn ($value) => (int) $value)
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values()
            ->all();

        if ($cartIds === [] || ! $this->hasFacturacionCartItemsTable()) {
            return [];
        }

        return DB::table('facturacion_cart_items')
            ->whereIn('cart_id', $cartIds)
            ->orderBy('id')
            ->get()
            ->groupBy('cart_id')
            ->map(function ($items) {
                return collect($items)->map(function ($item) {
                    $cantidad = (float) ($item->cantidad ?? 1);
                    $base = (float) ($item->monto_base ?? 0);
                    $extras = (float) ($item->monto_extras ?? 0);
                    $totalLinea = (float) ($item->total_linea ?? round(($base + $extras) * max(1, $cantidad), 2));
                    $resumen = json_decode((string) ($item->resumen_origen ?? ''), true);
                    if (! is_array($resumen)) {
                        $resumen = [];
                    }
                    $descripcionServicio = trim((string) ($resumen['descripcion_servicio'] ?? ''));
                    $titulo = trim((string) ($item->titulo ?? ''));
                    $nombreServicio = trim((string) ($item->nombre_servicio ?? ''));
                    $descripcion = $descripcionServicio !== ''
                        ? $descripcionServicio
                        : ($titulo !== '' ? $titulo : ($nombreServicio !== '' ? $nombreServicio : 'Sin detalle'));

                    return [
                        'codigo' => (string) (($item->codigo ?? '') !== '' ? $item->codigo : ('ITEM-'.$item->id)),
                        'descripcion' => $descripcion,
                        'cantidad' => $cantidad,
                        'precio' => $base,
                        'monto_base' => $base,
                        'monto_extras' => $extras,
                        'total_linea' => $totalLinea,
                        'titulo' => $descripcion,
                        'nombre_servicio' => $nombreServicio !== '' ? $nombreServicio : $descripcion,
                        'subtitulo' => $item->nombre_destinatario,
                        'origen_tipo' => (string) ($item->origen_tipo ?? ''),
                        'resumen_origen' => $resumen,
                    ];
                })->values()->all();
            })
            ->toArray();
    }

    private function mapFacturacionCartToVentaPayload(
        object $cart,
        array $preloadedItems = [],
        object|array|null $linkedVenta = null,
        ?Notificacione $notification = null,
        bool $persistLinkedVentaBackfill = false
    ): array {
        $respuestaEmision = json_decode((string) ($cart->respuesta_emision ?? ''), true);
        if (! is_array($respuestaEmision)) {
            $respuestaEmision = [];
        }
        if (is_array($linkedVenta)) {
            $linkedVenta = (object) $linkedVenta;
        }
        $detalleNotificacion = $notification ? json_decode((string) $notification->detalle, true) : [];
        if (! is_array($detalleNotificacion)) {
            $detalleNotificacion = [];
        }
        $resolvedCuf = $this->serviceReportCufFromFiscalMetadata($respuestaEmision)
            ?: $this->serviceReportCufFromFiscalMetadata($detalleNotificacion)
            ?: trim((string) ($linkedVenta->cuf ?? ''));

        $items = collect($preloadedItems);

        $status = $this->facturacionCartStatusPayload($cart, $linkedVenta);
        $respuestaEmision = $this->sanitizeQrFiscalResponseForDisplay($respuestaEmision, $linkedVenta, $cart);
        $resolvedTipoDocumento = $cart->tipo_documento ?? ($linkedVenta->tipoDocumentoIdentidad ?? null);
        $resolvedNumeroDocumento = $cart->numero_documento ?? ($linkedVenta->documentoIdentidad ?? null);
        $resolvedRazonSocial = $cart->razon_social ?? ($linkedVenta->razonSocial ?? null);
        $fecha = $cart->emitido_en ?: $cart->created_at;
        $linkedVentaStatus = strtoupper(trim((string) ($linkedVenta->estado_sufe ?? '')));
        $allowLinkedFiscalFallback = ! in_array($linkedVentaStatus, ['ANULADA', 'ANULADO'], true);
        $isLinkedVentaAnnulled = ! $allowLinkedFiscalFallback;
        $annulledFacturaNumero = trim((string) ($linkedVenta->numero_factura ?? ''));
        $annulledFacturaCuf = trim((string) ($linkedVenta->cuf ?? ''));
        $annulledFacturaCodigoSeguimiento = trim((string) ($linkedVenta->codigoSeguimiento ?? ''));
        $numeroFactura = $this->facturacionCartNumeroFactura((string) ($cart->respuesta_emision ?? ''))
            ?: ($detalleNotificacion['nroFactura'] ?? null)
            ?: ($allowLinkedFiscalFallback ? ($linkedVenta->numero_factura ?? null) : null);
        $codigoSeguimiento = (string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? ''));
        if ($codigoSeguimiento === '' && $allowLinkedFiscalFallback) {
            $codigoSeguimiento = (string) ($linkedVenta->codigoSeguimiento ?? '');
        }
        if ($allowLinkedFiscalFallback && ! data_get($respuestaEmision, 'factura.cuf') && ! data_get($respuestaEmision, 'cuf') && ! blank($linkedVenta->cuf ?? null)) {
            data_set($respuestaEmision, 'factura.cuf', $linkedVenta->cuf);
        }
        if ($allowLinkedFiscalFallback && ! data_get($respuestaEmision, 'factura.nroFactura') && ! blank($linkedVenta->numero_factura ?? null)) {
            data_set($respuestaEmision, 'factura.nroFactura', $linkedVenta->numero_factura);
        }
        if (! data_get($respuestaEmision, 'factura.pdfUrl') && ! empty($detalleNotificacion['urlPdf'])) {
            data_set($respuestaEmision, 'factura.pdfUrl', $this->normalizeNotificationAssetUrl((string) $detalleNotificacion['urlPdf']));
        }
        if (! data_get($respuestaEmision, 'factura.xmlUrl') && ! empty($detalleNotificacion['urlXml'])) {
            data_set($respuestaEmision, 'factura.xmlUrl', $this->normalizeNotificationAssetUrl((string) $detalleNotificacion['urlXml']));
        }

        $linkedVentaId = (int) ($linkedVenta->id ?? 0);
        if ($linkedVentaId > 0) {
            $ventaUpdates = [];
            $backfillNumeroFactura = trim((string) ($numeroFactura ?? ''));
            $backfillCuf = trim((string) (
                data_get($respuestaEmision, 'factura.cuf')
                ?: data_get($respuestaEmision, 'cuf')
                ?: ''
            ));
            $backfillPdfUrl = trim((string) (
                data_get($respuestaEmision, 'factura.pdfUrl')
                ?: data_get($respuestaEmision, 'pdfUrl')
                ?: ''
            ));
            $backfillXmlUrl = trim((string) (
                data_get($respuestaEmision, 'factura.xmlUrl')
                ?: data_get($respuestaEmision, 'xmlUrl')
                ?: ''
            ));

            if ($allowLinkedFiscalFallback && $backfillNumeroFactura !== '' && blank($linkedVenta->numero_factura ?? null)) {
                $ventaUpdates['numero_factura'] = $backfillNumeroFactura;
            }
            if ($allowLinkedFiscalFallback && $backfillCuf !== '' && blank($linkedVenta->cuf ?? null)) {
                $ventaUpdates['cuf'] = $backfillCuf;
            }
            if ($allowLinkedFiscalFallback && $backfillPdfUrl !== '' && blank($linkedVenta->url_pdf ?? null)) {
                $ventaUpdates['url_pdf'] = $backfillPdfUrl;
            }
            if ($allowLinkedFiscalFallback && $backfillXmlUrl !== '' && blank($linkedVenta->url_xml ?? null)) {
                $ventaUpdates['url_xml'] = $backfillXmlUrl;
            }

            if ($persistLinkedVentaBackfill && $ventaUpdates !== []) {
                $ventaUpdates['updated_at'] = now();
                DB::table('ventas')->where('id', $linkedVentaId)->update($ventaUpdates);
            }
        }

        $historialQr = [];
        if ($isLinkedVentaAnnulled && $linkedVentaId > 0) {
            $historialQr[] = [
                'id' => $linkedVentaId,
                'codigoOrden' => $linkedVenta->codigoOrden ?? null,
                'codigoSeguimiento' => $annulledFacturaCodigoSeguimiento !== '' ? $annulledFacturaCodigoSeguimiento : null,
                'numeroFactura' => $annulledFacturaNumero !== '' ? $annulledFacturaNumero : null,
                'cuf' => $annulledFacturaCuf !== '' ? $annulledFacturaCuf : null,
                'fecha' => ! blank($linkedVenta->created_at ?? null) ? Carbon::parse($linkedVenta->created_at)->format('Y-m-d H:i:s') : null,
                'total' => isset($linkedVenta->total) ? (float) $linkedVenta->total : (float) ($cart->total ?? 0),
                'qr_transaction_id' => $cart->qr_transaction_id ?? null,
                'estadoSufe' => $linkedVentaStatus !== '' ? $linkedVentaStatus : null,
                'timelineRole' => 'original_anulada',
                'anulacion' => [
                    'anuladaAt' => $linkedVenta->anulada_at ?? null,
                    'anuladaPorUserId' => $linkedVenta->anulada_por_user_id ?? null,
                    'anuladaPorNombre' => $linkedVenta->anulada_por_nombre ?? null,
                    'anuladaPorEmail' => $linkedVenta->anulada_por_email ?? null,
                    'motivo' => $linkedVenta->anulacion_motivo ?? null,
                    'tipo' => $linkedVenta->anulacion_tipo ?? null,
                    'autorizadaPorUserId' => $linkedVenta->anulacion_autorizada_por_user_id ?? null,
                    'autorizadaPorEmail' => $linkedVenta->anulacion_autorizada_por_email ?? null,
                    'numeroFactura' => $annulledFacturaNumero !== '' ? $annulledFacturaNumero : null,
                    'codigoOrden' => $linkedVenta->codigoOrden ?? null,
                    'cuf' => $annulledFacturaCuf !== '' ? $annulledFacturaCuf : null,
                    'codigoSeguimiento' => $annulledFacturaCodigoSeguimiento !== '' ? $annulledFacturaCodigoSeguimiento : null,
                    'estadoSufe' => $linkedVentaStatus !== '' ? $linkedVentaStatus : null,
                ],
            ];
        }

        return [
            'id' => 'cart-'.(int) $cart->id,
            'cartId' => (int) $cart->id,
            'fecha' => $fecha ? date('Y-m-d H:i:s', strtotime((string) $fecha)) : null,
            'codigoOrden' => $this->normalizeFacturacionCartCodigoOrden($cart),
            'codigoSeguimiento' => $codigoSeguimiento,
            'numeroFactura' => $numeroFactura,
            'origenVentaId' => (int) $cart->id,
            'origenVentaTipo' => 'facturacion_cart',
            'cuf' => $resolvedCuf !== '' ? $resolvedCuf : null,
            'cufd' => $this->serviceReportCufdFromFiscalMetadata($respuestaEmision)
                ?: $this->serviceReportCufdFromFiscalMetadata($detalleNotificacion),
            'canal_emision' => (string) ($cart->canal_emision ?? ''),
            'metodo_pago' => (string) ($cart->metodo_pago ?? ''),
            'qhantuy_payment_method' => strtoupper((string) ($cart->qhantuy_payment_method ?? 'QRSIMPLE')),
            'estado_pago' => (string) ($cart->estado_pago ?? ''),
            'estado_emision' => (string) ($cart->estado_emision ?? ''),
            'mensaje_emision' => (string) ($cart->mensaje_emision ?? ''),
            'incidencia_revisada_at' => $cart->incidencia_revisada_at,
            'incidencia_revisada_por' => $cart->incidencia_revisada_por,
            'incidencia_revision_nota' => $cart->incidencia_revision_nota,
            'anulacion' => [
                'anuladaAt' => $cart->anulada_at ?? null,
                'anuladaPorUserId' => $cart->anulada_por_user_id ?? null,
                'anuladaPorNombre' => $cart->anulada_por_nombre ?? null,
                'anuladaPorEmail' => $cart->anulada_por_email ?? null,
                'motivo' => $cart->anulacion_motivo ?? null,
                'tipo' => $cart->anulacion_tipo ?? null,
                'autorizadaPorUserId' => $cart->anulacion_autorizada_por_user_id ?? null,
                'autorizadaPorEmail' => $cart->anulacion_autorizada_por_email ?? null,
                'numeroFactura' => $isLinkedVentaAnnulled
                    ? ($annulledFacturaNumero !== '' ? $annulledFacturaNumero : null)
                    : ($numeroFactura ?: null),
                'codigoOrden' => $isLinkedVentaAnnulled
                    ? ($linkedVenta->codigoOrden ?? null)
                    : $this->normalizeFacturacionCartCodigoOrden($cart),
                'cuf' => $isLinkedVentaAnnulled
                    ? ($annulledFacturaCuf !== '' ? $annulledFacturaCuf : null)
                    : (data_get($respuestaEmision, 'factura.cuf') ?: data_get($respuestaEmision, 'cuf') ?: ($linkedVenta->cuf ?? null)),
                'codigoSeguimiento' => $isLinkedVentaAnnulled
                    ? ($annulledFacturaCodigoSeguimiento !== '' ? $annulledFacturaCodigoSeguimiento : null)
                    : ($linkedVenta->codigoSeguimiento ?? null),
                'estadoSufe' => $linkedVentaStatus !== '' ? $linkedVentaStatus : null,
            ],
            'historial_qr' => $historialQr,
            'qrCancelacion' => [
                'canceladaAt' => $cart->qr_cancelado_at ?? null,
                'canceladaPorUserId' => $cart->qr_cancelado_por_user_id ?? null,
                'canceladaPorNombre' => $cart->qr_cancelado_por_nombre ?? null,
                'canceladaPorEmail' => $cart->qr_cancelado_por_email ?? null,
                'motivo' => $cart->qr_cancelacion_motivo ?? null,
                'origen' => $cart->qr_cancelacion_origen ?? null,
                'transactionId' => $cart->qr_cancelacion_transaction_id ?? $cart->qr_transaction_id ?? null,
                'mensaje' => $cart->qr_cancelacion_mensaje ?? $cart->mensaje_emision ?? null,
                'codigoOrden' => $this->normalizeFacturacionCartCodigoOrden($cart),
                'estadoPago' => $cart->estado_pago ?? null,
            ],
            'modalidad_facturacion' => (string) ($cart->modalidad_facturacion ?? ''),
            'canal_operativo' => (string) ($cart->canal_operativo ?? 'normal'),
            'es_cuenta_por_cobrar' => (bool) ($cart->es_cuenta_por_cobrar ?? false),
            'empresa_nombre' => (string) ($cart->empresa_nombre ?? ''),
            'empresa_sigla' => (string) ($cart->empresa_sigla ?? ''),
            'empresaCodigoCliente' => (string) ($cart->empresa_codigo_cliente ?? ''),
            'qr_transaction_id' => $cart->qr_transaction_id,
            'respuesta_emision' => $respuestaEmision,
            'tipo_documento' => $resolvedTipoDocumento,
            'numero_documento' => $resolvedNumeroDocumento,
            'razon_social' => $resolvedRazonSocial,
            'cliente' => [
                'razonSocial' => $resolvedRazonSocial,
                'documentoIdentidad' => $resolvedNumeroDocumento,
                'codigoCliente' => $linkedVenta->codigoCliente ?? null,
            ],
            'usuario' => [
                'id' => $cart->origen_usuario_id,
                'nombre' => $cart->origen_usuario_nombre,
                'email' => $this->hasCartOrigenUsuarioEmailColumn() ? $cart->origen_usuario_email : null,
                'alias' => $this->hasCartOrigenUsuarioAliasColumn() ? $cart->origen_usuario_alias : null,
                'carnet' => $this->hasCartOrigenUsuarioCarnetColumn() ? $cart->origen_usuario_carnet : null,
            ],
            'sucursal' => [
                'id' => $cart->origen_sucursal_id,
                'nombre' => $cart->origen_sucursal_nombre,
                'codigoSucursal' => is_numeric($cart->origen_sucursal_codigo) ? (int) $cart->origen_sucursal_codigo : $cart->origen_sucursal_codigo,
                'puntoVenta' => is_numeric($cart->origen_sucursal_id) ? (int) $cart->origen_sucursal_id : $cart->origen_sucursal_id,
                'departamento' => null,
            ],
            'detalle' => $items->all(),
            'itemsCount' => (int) ($cart->cantidad_items ?? $items->count()),
            'cantidad' => max(1, (int) ($cart->cantidad_items ?? $items->count() ?: 1)),
            'total' => (float) ($cart->total ?? 0),
            'status' => $status,
        ];
    }

    // =========================
    //  Listado
    // =========================
    public function index(Request $request)
    {
        $startedAt = $this->reportStartedAt();
        Log::info('ventas.index.start', $this->reportLogContext($request));

        $filters = $this->resolveIdentityFilters($request, $this->validateVentaReportFilters($request));
        Log::info('ventas.index.filters', $this->reportLogContext($request, [
            'filters' => $filters,
            'codigoSucursal_is_zero' => isset($filters['codigoSucursal']) && (int) $filters['codigoSucursal'] === 0,
            'puntoVenta_is_zero' => isset($filters['puntoVenta']) && (int) $filters['puntoVenta'] === 0,
        ]));
        $cartRows = collect();

        if (Schema::hasTable('facturacion_carts')) {
            $cartRows = $this->buildFacturacionCartReportQuery($filters)
                ->orderByDesc('emitido_en')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();
        }
        Log::info('ventas.index.carts.ready', $this->reportLogContext($request, [
            'elapsed_ms' => $this->reportElapsedMs($startedAt),
            'cart_rows_count' => $cartRows->count(),
        ]));

        // Resolve optional columns once per request. Checking the schema from
        // the per-sale mapper creates thousands of metadata queries on the
        // unfiltered branch kardex and can exceed the frontend timeout.
        $hasVentaCanalOperativo = Schema::hasColumn('ventas', 'canal_operativo');
        $hasVentaCuentaPorCobrar = Schema::hasColumn('ventas', 'es_cuenta_por_cobrar');
        $hasVentaEmpresaNombre = Schema::hasColumn('ventas', 'empresa_nombre');
        $hasVentaEmpresaSigla = Schema::hasColumn('ventas', 'empresa_sigla');
        $hasVentaContratoPdfColumns = $this->hasVentaContratoPdfColumns();
        $hasVentaContratoPdfSubidoAt = $hasVentaContratoPdfColumns && Schema::hasColumn('ventas', 'contrato_pdf_subido_at');
        $hasVentaContratoPdfSubidoPorUserId = $hasVentaContratoPdfColumns && Schema::hasColumn('ventas', 'contrato_pdf_subido_por_user_id');
        $hasVentaContratoPdfSubidoPorNombre = $hasVentaContratoPdfColumns && Schema::hasColumn('ventas', 'contrato_pdf_subido_por_nombre');
        $hasVentaContratoPdfSubidoPorEmail = $hasVentaContratoPdfColumns && Schema::hasColumn('ventas', 'contrato_pdf_subido_por_email');

        $ventasQuery = $this->applyVentaFilters(Venta::query(), $filters);

        $ventas = $ventasQuery
            ->latest('created_at')
            ->get(array_values(array_filter([
                'id',
                'created_at',
                'codigoOrden',
                'codigoSeguimiento',
                'origen_venta_id',
                'origen_venta_tipo',
                'origen_usuario_id',
                'origen_usuario_nombre',
                $this->hasOrigenUsuarioEmailColumn() ? 'origen_usuario_email' : null,
                $this->hasOrigenUsuarioAliasColumn() ? 'origen_usuario_alias' : null,
                $this->hasOrigenUsuarioCarnetColumn() ? 'origen_usuario_carnet' : null,
                'origen_sucursal_id',
                'origen_sucursal_nombre',
                'codigoSucursal',
                'puntoVenta',
                'numero_factura',
                'razonSocial',
                'documentoIdentidad',
                'codigoCliente',
                'total',
                'metodoPago',
                'estado_sufe',
                'tipo_emision_sufe',
                'cuf',
                'url_pdf',
                'url_xml',
                'observacion_sufe',
                'fecha_notificacion_sufe',
                'departamento',
                $hasVentaCanalOperativo ? 'canal_operativo' : null,
                $hasVentaCuentaPorCobrar ? 'es_cuenta_por_cobrar' : null,
                $hasVentaEmpresaNombre ? 'empresa_nombre' : null,
                $hasVentaEmpresaSigla ? 'empresa_sigla' : null,
                $hasVentaContratoPdfColumns ? 'contrato_pdf_path' : null,
                $hasVentaContratoPdfColumns ? 'contrato_pdf_nombre' : null,
                $hasVentaContratoPdfColumns ? 'contrato_pdf_mime' : null,
                $hasVentaContratoPdfColumns ? 'contrato_pdf_size' : null,
                $hasVentaContratoPdfSubidoAt ? 'contrato_pdf_subido_at' : null,
                $hasVentaContratoPdfSubidoPorUserId ? 'contrato_pdf_subido_por_user_id' : null,
                $hasVentaContratoPdfSubidoPorNombre ? 'contrato_pdf_subido_por_nombre' : null,
                $hasVentaContratoPdfSubidoPorEmail ? 'contrato_pdf_subido_por_email' : null,
            ])));
        Log::info('ventas.index.ventas.ready', $this->reportLogContext($request, [
            'elapsed_ms' => $this->reportElapsedMs($startedAt),
            'ventas_count' => $ventas->count(),
        ]));

        $detalleMaps = $this->detalleMapsFromRows($ventas);
        $itemsCountMaps = $this->itemsCountMapsFromRows($ventas);
        $seguimientos = $ventas->pluck('codigoSeguimiento')->all();
        $notificationsMap = $this->latestNotificationsMapFromSeguimientos($seguimientos);
        $emissionNotificationsMap = $this->latestNotificationsMapFromSeguimientos($seguimientos, 'EMISION');
        $bridgeCartMetaMap = $this->bridgeCartMetaMapFromVentasRows($ventas, true);

        $list = $ventas->map(function (Venta $venta) use (
            $detalleMaps,
            $itemsCountMaps,
            $notificationsMap,
            $emissionNotificationsMap,
            $bridgeCartMetaMap,
            $hasVentaCanalOperativo,
            $hasVentaCuentaPorCobrar,
            $hasVentaEmpresaNombre,
            $hasVentaEmpresaSigla,
            $hasVentaContratoPdfColumns
        ) {
            $ventaId = (int) $venta->id;
            $cartId = (int) ($venta->origen_venta_id ?? 0);
            $bridgeCart = $bridgeCartMetaMap[$cartId] ?? null;
            $codigoSeguimiento = trim((string) ($venta->codigoSeguimiento ?? ''));
            $notification = $codigoSeguimiento !== '' ? ($notificationsMap[$codigoSeguimiento] ?? null) : null;
            $emissionNotification = $codigoSeguimiento !== '' ? ($emissionNotificationsMap[$codigoSeguimiento] ?? null) : null;
            $status = $this->protocolStatusFromVentaNotification($venta, $notification, $emissionNotification);
            $detalleNotificacion = $notification ? json_decode((string) $notification->detalle, true) : [];
            $detalle = $detalleMaps['detalle'][$ventaId] ?? [];

            if ($detalle === [] && $cartId > 0) {
                $detalle = $detalleMaps['cart'][$cartId] ?? [];
            }

            $itemsCount = (int) ($itemsCountMaps['detalle'][$ventaId] ?? 0);
            if ($itemsCount === 0 && $cartId > 0) {
                $itemsCount = (int) ($itemsCountMaps['cart'][$cartId] ?? 0);
            }

            $numeroFactura = trim((string) ($venta->numero_factura ?? ''));
            $isManualDelivery = strtoupper(trim((string) ($venta->origen_venta_tipo ?? ''))) === 'ENTREGA_MANUAL';
            $paymentData = [
                'codigoOrden' => $venta->codigoOrden,
                'metodoPago' => $venta->metodoPago,
                'origenVentaTipo' => $venta->origen_venta_tipo,
                'metodo_pago' => $bridgeCart->metodo_pago ?? '',
                'qhantuy_payment_method' => $bridgeCart->qhantuy_payment_method ?? '',
                'canal_emision' => $bridgeCart->canal_emision ?? '',
                'qr_transaction_id' => $bridgeCart->qr_transaction_id ?? null,
            ];
            $medioPago = FinancialSale::classify($paymentData)['medioPago'];

            return [
                'id' => $venta->id,
                'fecha' => optional($venta->created_at)->format('Y-m-d H:i:s'),
                'codigoOrden' => $venta->codigoOrden,
                'codigoSeguimiento' => $venta->codigoSeguimiento,
                'origenVentaId' => $venta->origen_venta_id,
                'origenVentaTipo' => $venta->origen_venta_tipo,
                'numeroFactura' => $numeroFactura !== '' ? $numeroFactura : null,
                'numero_factura' => $numeroFactura !== '' ? $numeroFactura : null,
                'metodoPago' => $isManualDelivery ? null : (int) ($venta->metodoPago ?? 0),
                'metodo_pago' => strtolower(trim((string) ($bridgeCart->metodo_pago ?? ''))),
                'qhantuy_payment_method' => $isManualDelivery ? null : strtoupper(trim((string) ($bridgeCart->qhantuy_payment_method ?? 'QRSIMPLE'))),
                'canal_emision' => strtolower(trim((string) ($bridgeCart->canal_emision ?? ''))),
                'estado_pago' => strtolower(trim((string) ($bridgeCart->estado_pago ?? ''))),
                'qr_transaction_id' => $bridgeCart->qr_transaction_id ?? null,
                'medioPago' => $medioPago,
                'cliente' => [
                    'razonSocial' => $venta->razonSocial,
                    'documentoIdentidad' => $venta->documentoIdentidad,
                    'codigoCliente' => $venta->codigoCliente,
                ],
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
                    'codigoSucursal' => (int) $venta->codigoSucursal,
                    'puntoVenta' => (int) $venta->puntoVenta,
                    'departamento' => $venta->departamento,
                ],
                'detalle' => $detalle,
                'itemsCount' => $itemsCount,
                'cantidad' => max(1, $itemsCount ?: count($detalle)),
                'total' => (float) $venta->total,
                'estadoSufe' => $venta->estado_sufe,
                'canal_operativo' => $hasVentaCanalOperativo ? (string) ($venta->canal_operativo ?? 'normal') : 'normal',
                'es_cuenta_por_cobrar' => $hasVentaCuentaPorCobrar ? (bool) ($venta->es_cuenta_por_cobrar ?? false) : false,
                'empresa_nombre' => $hasVentaEmpresaNombre ? (string) ($venta->empresa_nombre ?? '') : '',
                'empresa_sigla' => $hasVentaEmpresaSigla ? (string) ($venta->empresa_sigla ?? '') : '',
                'cuf' => $venta->cuf,
                'contratoPdf' => $hasVentaContratoPdfColumns ? $this->contratoPdfPayloadForVenta($venta) : null,
                'status' => $status,
                'seguimiento' => [
                    'codigoSeguimiento' => $venta->codigoSeguimiento,
                    'estadoSufe' => $venta->estado_sufe,
                    'tipoEmision' => $status['tipoEmision'] ?? $venta->tipo_emision_sufe,
                    'cuf' => $status['cuf'] ?? $venta->cuf,
                    'urlPdf' => $venta->url_pdf,
                    'urlXml' => $venta->url_xml,
                    'observacion' => $venta->observacion_sufe,
                    'fechaNotificacion' => $venta->fecha_notificacion_sufe,
                    'notificacionEstado' => $notification?->estado,
                    'notificacionMensaje' => $notification?->mensaje,
                    'detalle' => is_array($detalleNotificacion) ? $detalleNotificacion : [],
                ],
                'anulacion' => $this->anulacionPayloadForVenta($venta),
            ];
        })->values();
        Log::info('ventas.index.show-map.ready', $this->reportLogContext($request, [
            'elapsed_ms' => $this->reportElapsedMs($startedAt),
            'mapped_ventas_count' => $list->count(),
        ]));

        $cartItemsMap = $this->facturacionCartItemsMapFromRows($cartRows);
        $cartFiscalBackfillMap = $this->facturacionCartFiscalBackfillMap($cartRows);
        $cartNotificationBackfillMap = $this->facturacionCartNotificationBackfillMap(
            $cartRows->map(fn ($cart) => (string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? '')))
                ->filter()
                ->values()
                ->all()
        );
        $cartPayloads = $cartRows
            ->map(fn ($cart) => $this->mapFacturacionCartToVentaPayload(
                $cart,
                $cartItemsMap[(int) $cart->id] ?? [],
                $cartFiscalBackfillMap[(int) $cart->id] ?? null,
                $cartNotificationBackfillMap[(string) (($cart->codigo_seguimiento_fiscal ?? null) ?: ($cart->codigo_seguimiento ?? ''))] ?? null
            ))
            ->values();

        $linkedCartIds = Venta::query()->where('estado', 1)
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->whereIn('origen_venta_id', $cartRows->pluck('id')->map(fn($id)=>(string)$id)->all())
            ->pluck('origen_venta_id')->map(fn($id)=>(string)$id)->flip()->all();
        $cartPayloads = $cartPayloads->reject(fn($row) => isset($linkedCartIds[(string)($row['cartId'] ?? '')]));

        $merged = $list
            ->concat($cartPayloads)
            ->sortByDesc(function ($row) {
                return strtotime((string) ($row['fecha'] ?? '1970-01-01 00:00:00')) ?: 0;
            })
            ->values();
        Log::info('ventas.index.ready', $this->reportLogContext($request, [
            'elapsed_ms' => $this->reportElapsedMs($startedAt),
            'merged_count' => $merged->count(),
        ]));

        return response()->json($merged->map(function ($row) {
            $row['financiero'] = FinancialSale::classify($row);
            return $row;
        }));
    }

    public function operables(Request $request)
    {
        $scope = $request->query('scope', 'actionable');
        $filters = $this->requestIdentityFilters($request);

        $ventas = $this->applyVentaFilters(Venta::query(), $filters)
            ->with(['detalleVentas'])
            ->latest('id')
            ->get()
            ->map(fn ($venta) => $this->operationRow($venta));

        if ($scope === 'all') {
            return response()->json($ventas->values());
        }

        return response()->json(
            $ventas->filter(function ($venta) {
                return in_array($venta['status']['key'], ['PENDIENTE', 'OBSERVADO'], true);
            })->values()
        );
    }

    // =========================
    //  Mostrar
    // =========================
    public function show(Request $request, Venta $venta)
    {
        $filters = $this->requestIdentityFilters($request);
        $venta = $this->applyVentaFilters(
            Venta::query()->whereKey($venta->id),
            $filters
        )->firstOrFail();

        $venta->load('detalleVentas');
        $status = $this->protocolStatusForVenta($venta);
        $notification = $this->latestNotificationForVenta($venta);
        $detalleNotificacion = $notification ? json_decode((string) $notification->detalle, true) : [];

        $detalle = $venta->detalleVentas->map(function ($detalleVenta) {
            $cantidad = (float) $detalleVenta->cantidad;
            $base = (float) $detalleVenta->precio;

            return [
                'codigo' => $detalleVenta->codigo,
                'descripcion' => $detalleVenta->descripcion,
                'cantidad' => $cantidad,
                'precio' => $base,
                'monto_base' => $base,
                'monto_extras' => 0.0,
                'total_linea' => round($cantidad * $base, 2),
                'titulo' => $detalleVenta->descripcion,
                'subtitulo' => null,
            ];
        })->values()->all();

        if (in_array((string) ($venta->origen_venta_tipo ?? ''), ['facturacion_cart', 'facturacion_cart_remote'], true)) {
            $cartId = (int) ($venta->origen_venta_id ?? 0);
            if ($cartId > 0 && Schema::hasTable('facturacion_cart_items')) {
                $tarifaTrazaPorItem = Schema::hasTable('facturacion_tarifa_trazas')
                    ? DB::table('facturacion_tarifa_trazas')->where('venta_id', $venta->id)->get()->keyBy('cart_item_id')
                    : collect();
                $detalleCart = DB::table('facturacion_cart_items')
                    ->where('cart_id', $cartId)
                    ->orderBy('id')
                    ->get()
                    ->map(function ($item) use ($tarifaTrazaPorItem) {
                        $cantidad = (float) ($item->cantidad ?? 1);
                        $base = (float) ($item->monto_base ?? 0);
                        $extras = (float) ($item->monto_extras ?? 0);
                        $totalLinea = (float) ($item->total_linea ?? round(($base + $extras) * max(1, $cantidad), 2));
                        $titulo = trim((string) ($item->titulo ?? ''));
                        $servicio = trim((string) ($item->nombre_servicio ?? ''));
                        $destinatario = trim((string) ($item->nombre_destinatario ?? ''));
                        $resumen = json_decode((string) ($item->resumen_origen ?? ''), true);
                        if (! is_array($resumen)) {
                            $resumen = [];
                        }
                        $descripcionServicio = trim((string) ($resumen['descripcion_servicio'] ?? ''));
                        $descripcion = $descripcionServicio !== ''
                            ? $descripcionServicio
                            : ($titulo !== '' ? $titulo : ($servicio !== '' ? $servicio : 'Sin detalle'));
                        $origenTipo = (string) ($item->origen_tipo ?? '');
                        $origenNormalizado = strtolower(preg_replace('/[^a-z0-9]/i', '', $origenTipo) ?? '');
                        $esPaqueteEms = str_contains($origenNormalizado, 'paqueteems');
                        $esConceptoManual = str_contains($origenNormalizado, 'conceptofacturacion');
                        $trazaGuardada = $tarifaTrazaPorItem->get((int) $item->id);
                        $snapshotGuardado = $trazaGuardada
                            ? json_decode((string) ($trazaGuardada->tarifario_snapshot ?? ''), true)
                            : null;
                        $snapshotActual = is_array($snapshotGuardado)
                            ? $snapshotGuardado
                            : (is_array($resumen['tarifario_snapshot'] ?? null) ? $resumen['tarifario_snapshot'] : null);
                        $versionId = (int) ($trazaGuardada->tarifario_version_id ?? $resumen['tarifario_version_id'] ?? data_get($snapshotActual, 'version_id') ?? 0);
                        $tipoCorrespondencia = strtoupper((string) ($resumen['tipo_correspondencia'] ?? ''));
                        $fueraDeAlcance = str_contains($tipoCorrespondencia, 'OFICIAL') || str_contains($tipoCorrespondencia, 'CERTIFIC');
                        $estadoTarifa = $esPaqueteEms
                            ? (string) ($trazaGuardada->estado_trazabilidad ?? ($fueraDeAlcance ? 'NO_APLICA' : ($versionId > 0 && $snapshotActual !== null ? 'VERSIONADA' : 'LEGACY_SIN_VERSION')))
                            : 'NO_APLICA';
                        $manualSnapshotGuardado = $trazaGuardada
                            ? json_decode((string) ($trazaGuardada->manual_version_snapshot ?? ''), true)
                            : null;
                        $manualSnapshotActual = is_array($manualSnapshotGuardado)
                            ? $manualSnapshotGuardado
                            : (is_array($resumen['tarifario_manual_referencia'] ?? null) ? $resumen['tarifario_manual_referencia'] : null);
                        $manualVersionId = (int) ($trazaGuardada->manual_version_id ?? data_get($manualSnapshotActual, 'version_id') ?? 0);
                        $manualVersionCode = trim((string) ($trazaGuardada->manual_version_codigo ?? data_get($manualSnapshotActual, 'version_codigo', '')));
                        $estadoVersionManual = $esConceptoManual
                            ? (string) ($trazaGuardada->estado_trazabilidad ?? ($manualVersionId > 0 && $manualVersionCode !== '' ? 'VERSION_REFERENCIA_MANUAL' : 'LEGACY_SIN_VERSION'))
                            : 'NO_APLICA';

                        return $this->enrichCartItemPayload([
                            'cart_item_id' => (int) $item->id,
                            'codigo' => (string) ($item->codigo ?: ('ITEM-'.$item->id)),
                            // El modal debe mostrar el mismo detalle fiscal que kardex/factura
                            // cuando el carrito ya trae una descripcion de servicio consolidada.
                            'descripcion' => $descripcion,
                            'cantidad' => $cantidad,
                            'precio' => $base,
                            'monto_base' => $base,
                            'monto_extras' => $extras,
                            'total_linea' => $totalLinea,
                            'titulo' => $descripcion,
                            'nombre_servicio' => $servicio !== '' ? $servicio : $descripcion,
                            'subtitulo' => $destinatario,
                            'origen_tipo' => (string) ($item->origen_tipo ?? ''),
                            'resumen_origen' => $resumen,
                            'trazabilidad_tarifaria' => [
                                'estado' => $estadoTarifa,
                                'version_id' => $versionId > 0 ? $versionId : null,
                                'version_codigo' => $trazaGuardada->version_codigo ?? data_get($snapshotActual, 'version_codigo'),
                                'source_tarifario_id' => $trazaGuardada->source_tarifario_id ?? ($resumen['tarifario_id'] ?? data_get($snapshotActual, 'source_tarifario_id')),
                                'snapshot' => $snapshotActual,
                                'importe_facturado' => (float) ($trazaGuardada->importe_facturado ?? $totalLinea),
                                'moneda' => (string) ($trazaGuardada->moneda ?? 'BOB'),
                            ],
                            'trazabilidad_version_manual' => [
                                'estado' => $estadoVersionManual,
                                'version_id' => $manualVersionId > 0 ? $manualVersionId : null,
                                'version_codigo' => $manualVersionCode !== '' ? $manualVersionCode : null,
                                'version_nombre' => $trazaGuardada->manual_version_nombre ?? data_get($manualSnapshotActual, 'version_nombre'),
                                'snapshot' => $manualSnapshotActual,
                                'importe_facturado' => (float) ($trazaGuardada->importe_facturado ?? $totalLinea),
                                'moneda' => (string) ($trazaGuardada->moneda ?? 'BOB'),
                            ],
                        ], (string) ($item->origen_tipo ?? ''), (int) ($item->origen_id ?? 0));
                    })
                    ->values()
                    ->all();

                if (! empty($detalleCart)) {
                    $detalle = $detalleCart;
                }
            }
        }

        $data = $venta->toArray();
        $data['fecha'] = $venta->created_at->format('Y-m-d');
        $data['cliente'] = [
            'razonSocial' => $venta->razonSocial,
            'documentoIdentidad' => $venta->documentoIdentidad,
            'codigoCliente' => $venta->codigoCliente,
        ];
        $data['usuario'] = [
            'id' => $venta->origen_usuario_id,
            'nombre' => $venta->origen_usuario_nombre,
            'email' => $venta->origen_usuario_email,
            'alias' => $venta->origen_usuario_alias,
        ];
        $data['sucursal'] = [
            'id' => $venta->origen_sucursal_id,
            'nombre' => $venta->origen_sucursal_nombre,
            'codigoSucursal' => (int) $venta->codigoSucursal,
            'puntoVenta' => (int) $venta->puntoVenta,
            'departamento' => $venta->departamento,
        ];
        $data['detalle'] = $detalle;
        $data['trazabilidad_tarifaria'] = collect($detalle)
            ->filter(fn ($item) => str_contains(strtolower(preg_replace('/[^a-z0-9]/i', '', (string) ($item['origen_tipo'] ?? '')) ?? ''), 'paqueteems'))
            ->map(fn ($item) => [
                'cart_item_id' => $item['cart_item_id'] ?? null,
                'codigo_paquete' => $item['codigo'] ?? null,
                'estado' => data_get($item, 'trazabilidad_tarifaria.estado', 'LEGACY_SIN_VERSION'),
                'version_id' => data_get($item, 'trazabilidad_tarifaria.version_id'),
                'version_codigo' => data_get($item, 'trazabilidad_tarifaria.version_codigo'),
                'source_tarifario_id' => data_get($item, 'trazabilidad_tarifaria.source_tarifario_id'),
                'snapshot' => data_get($item, 'trazabilidad_tarifaria.snapshot'),
                'importe_facturado' => data_get($item, 'trazabilidad_tarifaria.importe_facturado'),
                'moneda' => data_get($item, 'trazabilidad_tarifaria.moneda', 'BOB'),
            ])
            ->values()
            ->all();
        $data['trazabilidad_versiones_manuales'] = collect($detalle)
            ->filter(fn ($item) => str_contains(strtolower(preg_replace('/[^a-z0-9]/i', '', (string) ($item['origen_tipo'] ?? '')) ?? ''), 'conceptofacturacion'))
            ->map(fn ($item) => [
                'cart_item_id' => $item['cart_item_id'] ?? null,
                'codigo' => $item['codigo'] ?? null,
                'estado' => data_get($item, 'trazabilidad_version_manual.estado', 'LEGACY_SIN_VERSION'),
                'version_id' => data_get($item, 'trazabilidad_version_manual.version_id'),
                'version_codigo' => data_get($item, 'trazabilidad_version_manual.version_codigo'),
                'version_nombre' => data_get($item, 'trazabilidad_version_manual.version_nombre'),
                'snapshot' => data_get($item, 'trazabilidad_version_manual.snapshot'),
                'importe_facturado' => data_get($item, 'trazabilidad_version_manual.importe_facturado'),
                'moneda' => data_get($item, 'trazabilidad_version_manual.moneda', 'BOB'),
            ])
            ->values()
            ->all();
        $data['status'] = $status;
        $data['contratoPdf'] = $this->contratoPdfPayloadForVenta($venta);
        $data['seguimiento'] = [
            'codigoSeguimiento' => $venta->codigoSeguimiento,
            'estadoSufe' => $venta->estado_sufe,
            'tipoEmision' => $venta->tipo_emision_sufe,
            'cuf' => $venta->cuf,
            'urlPdf' => $venta->url_pdf,
            'urlXml' => $venta->url_xml,
            'observacion' => $venta->observacion_sufe,
            'fechaNotificacion' => $venta->fecha_notificacion_sufe,
            'notificacionEstado' => $notification?->estado,
            'notificacionMensaje' => $notification?->mensaje,
            'detalle' => $detalleNotificacion,
        ];
        $data['anulacion'] = $this->anulacionPayloadForVenta($venta);

        return response()->json($data);
    }

    public function trazabilidadTarifas(Request $request)
    {
        if (! Schema::hasTable('facturacion_cart_items') || ! Schema::hasTable('facturacion_carts')) {
            return response()->json(['ok' => false, 'message' => 'La base aún no tiene habilitado el detalle de carritos.'], 503);
        }

        $filters = $this->resolveIdentityFilters($request, $request->validate([
            'fechaInicio' => ['nullable', 'date_format:Y-m-d'],
            'fechaFin' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:120'],
            'estado_trazabilidad' => ['nullable', 'in:VERSIONADA,VERSION_SIN_DETALLE,LEGACY_SIN_VERSION,NO_APLICA'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:200'],
            'pagina' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'origen_usuario_id' => ['nullable', 'string', 'max:100'],
            'origen_usuario_email' => ['nullable', 'string', 'max:120'],
            'origen_usuario_alias' => ['nullable', 'string', 'max:80'],
            'origen_usuario_carnet' => ['nullable', 'string', 'max:40'],
            'origen_sucursal_id' => ['nullable', 'string', 'max:100'],
            'codigoSucursal' => ['nullable', 'integer', 'min:0'],
            'puntoVenta' => ['nullable', 'integer', 'min:0'],
        ]));
        $saleIds = DB::table('ventas')->select('ventas.id')
            ->whereIn('origen_venta_tipo', ['facturacion_cart', 'facturacion_cart_remote'])
            ->whereNotNull('origen_venta_id');
        foreach (['origen_usuario_id', 'origen_sucursal_id'] as $field) {
            if (! empty($filters[$field])) {
                $saleIds->where($field, (string) $filters[$field]);
            }
        }
        if (! empty($filters['origen_usuario_email']) && $this->hasOrigenUsuarioEmailColumn()) {
            $saleIds->whereRaw('lower(coalesce(origen_usuario_email, ?)) = ?', ['', strtolower((string) $filters['origen_usuario_email'])]);
        }
        if (! empty($filters['origen_usuario_alias']) && $this->hasOrigenUsuarioAliasColumn()) {
            $saleIds->whereRaw('lower(coalesce(origen_usuario_alias, ?)) = ?', ['', strtolower((string) $filters['origen_usuario_alias'])]);
        }
        if (! empty($filters['origen_usuario_carnet']) && $this->hasOrigenUsuarioCarnetColumn()) {
            $saleIds->whereRaw("upper(replace(coalesce(origen_usuario_carnet, ''), ' ', '')) = ?", [(string) $filters['origen_usuario_carnet']]);
        }
        foreach (['codigoSucursal', 'puntoVenta'] as $field) {
            if (array_key_exists($field, $filters) && $filters[$field] !== null) {
                $saleIds->where($field, (int) $filters[$field]);
            }
        }

        $query = DB::table('ventas as v')
            ->join('facturacion_carts as c', function ($join) {
                $join->whereRaw('cast(c.id as varchar) = cast(v.origen_venta_id as varchar)');
            })
            ->join('facturacion_cart_items as i', 'i.cart_id', '=', 'c.id')
            ->when(Schema::hasTable('facturacion_tarifa_trazas'), function ($query) {
                $query->leftJoin('facturacion_tarifa_trazas as t', function ($join) {
                    $join->on('t.venta_id', '=', 'v.id')->on('t.cart_item_id', '=', 'i.id');
                });
            })
            ->whereIn('v.id', $saleIds)
            ->whereRaw('lower(i.origen_tipo) like ?', ['%paqueteems%']);

        if (! empty($filters['fechaInicio'])) {
            $query->whereDate('c.emitido_en', '>=', $filters['fechaInicio']);
        }
        if (! empty($filters['fechaFin'])) {
            $query->whereDate('c.emitido_en', '<=', $filters['fechaFin']);
        }
        if (! empty($filters['q'])) {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(function ($scope) use ($term) {
                $scope->where('i.codigo', 'like', $term)
                    ->orWhere('v.codigoOrden', 'like', $term)
                    ->orWhere('v.numero_factura', 'like', $term)
                    ->orWhere('v.codigoSeguimiento', 'like', $term);
            });
        }
        if (! empty($filters['estado_trazabilidad']) && Schema::hasTable('facturacion_tarifa_trazas')) {
            if ($filters['estado_trazabilidad'] === 'LEGACY_SIN_VERSION') {
                $query->where(function ($scope) {
                    $scope->whereNull('t.estado_trazabilidad')->orWhere('t.estado_trazabilidad', 'LEGACY_SIN_VERSION');
                });
            } else {
                $query->where('t.estado_trazabilidad', $filters['estado_trazabilidad']);
            }
        }

        $total = (clone $query)->count();
        $perPage = (int) ($filters['limite'] ?? 50);
        $page = (int) ($filters['pagina'] ?? 1);
        $rows = $query
            ->orderByDesc('c.emitido_en')
            ->orderByDesc('v.id')
            ->orderBy('i.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get([
                'v.id as venta_id',
                'v.codigoOrden',
                'v.codigoSeguimiento',
                'v.numero_factura',
                'v.estado_sufe',
                'v.total as total_factura',
                'c.id as cart_id',
                'c.emitido_en',
                'i.id as cart_item_id',
                'i.origen_tipo',
                'i.origen_id',
                'i.codigo as codigo_paquete',
                'i.monto_base',
                'i.monto_extras',
                'i.total_linea',
                'i.resumen_origen',
                ... (Schema::hasTable('facturacion_tarifa_trazas') ? [
                    't.estado_trazabilidad',
                    't.tarifario_version_id',
                    't.source_tarifario_id',
                    't.version_codigo',
                    't.tarifario_snapshot',
                    't.importe_facturado',
                    't.moneda',
                ] : []),
            ])
            ->map(function ($row) {
                $resumen = json_decode((string) ($row->resumen_origen ?? ''), true);
                $resumen = is_array($resumen) ? $resumen : [];
                $snapshot = json_decode((string) ($row->tarifario_snapshot ?? ''), true);
                if (! is_array($snapshot)) {
                    $snapshot = is_array($resumen['tarifario_snapshot'] ?? null) ? $resumen['tarifario_snapshot'] : null;
                }
                $versionId = (int) ($row->tarifario_version_id ?? $resumen['tarifario_version_id'] ?? data_get($snapshot, 'version_id') ?? 0);
                $tipoCorrespondencia = strtoupper((string) ($resumen['tipo_correspondencia'] ?? ''));
                $fueraDeAlcance = str_contains($tipoCorrespondencia, 'OFICIAL') || str_contains($tipoCorrespondencia, 'CERTIFIC');
                $state = (string) ($row->estado_trazabilidad ?? ($fueraDeAlcance ? 'NO_APLICA' : ($versionId > 0 && $snapshot !== null ? 'VERSIONADA' : 'LEGACY_SIN_VERSION')));

                return [
                    'venta_id' => (int) $row->venta_id,
                    'cart_id' => (int) $row->cart_id,
                    'cart_item_id' => (int) $row->cart_item_id,
                    'codigo_orden' => $row->codigoOrden,
                    'codigo_seguimiento' => $row->codigoSeguimiento,
                    'numero_factura' => $row->numero_factura,
                    'estado_fiscal' => $row->estado_sufe,
                    'fecha_emision' => $row->emitido_en,
                    'codigo_paquete' => $row->codigo_paquete,
                    'importe_facturado' => (float) ($row->importe_facturado ?? $row->total_linea ?? $row->monto_base ?? 0),
                    'moneda' => (string) ($row->moneda ?? 'BOB'),
                    'estado_trazabilidad' => $state,
                    'tarifario_version_id' => $versionId > 0 ? $versionId : null,
                    'version_codigo' => $row->version_codigo ?? data_get($snapshot, 'version_codigo'),
                    'source_tarifario_id' => $row->source_tarifario_id ?? ($resumen['tarifario_id'] ?? data_get($snapshot, 'source_tarifario_id')),
                    'tarifario_snapshot' => $snapshot,
                ];
            })
            ->values();

        return response()->json([
            'ok' => true,
            'data' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function uploadContratoPdf(Request $request, Venta $venta)
    {
        if (! $this->hasVentaContratoPdfColumns()) {
            return response()->json([
                'ok' => false,
                'message' => 'La base de datos aun no tiene habilitada la carga de documentos de contrato.',
            ], 409);
        }

        $filters = $this->requestIdentityFilters($request);
        $venta = $this->applyVentaFilters(
            Venta::query()->whereKey($venta->id),
            $filters
        )->firstOrFail();

        if (! $this->isContractVenta($venta)) {
            return response()->json([
                'ok' => false,
                'message' => 'Solo las ventas de contrato permiten adjuntar un documento.',
            ], 422);
        }

        $validated = $request->validate([
            'archivo' => ['required', 'file', 'max:20480', 'mimes:pdf,doc,docx'],
        ]);

        $file = $validated['archivo'];
        $extension = $this->serviceDocumentExtension($file);
        $folderRelative = 'uploads/ventas/contratos/'.now()->format('Y/m');
        $folder = public_path($folderRelative);
        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }

        $originalName = $file->getClientOriginalName();
        $originalMime = $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream';
        $originalSize = (int) ($file->getSize() ?: 0);
        $filename = 'contrato-'.$venta->id.'-'.now()->format('Ymd-His').'-'.Str::random(8).'.'.$extension;
        $file->move($folder, $filename);

        $storedPath = $folder.DIRECTORY_SEPARATOR.$filename;
        $storedSize = is_file($storedPath) ? (int) filesize($storedPath) : $originalSize;

        $previousPath = trim((string) ($venta->contrato_pdf_path ?? ''));
        if ($previousPath !== '') {
            $previousFullPath = public_path($previousPath);
            if (is_file($previousFullPath)) {
                @unlink($previousFullPath);
            }
        }

        $currentUser = Auth::guard('api')->user() ?? $request->user();

        $venta->forceFill([
            'contrato_pdf_path' => $folderRelative.'/'.$filename,
            'contrato_pdf_nombre' => $originalName,
            'contrato_pdf_mime' => $originalMime,
            'contrato_pdf_size' => $storedSize,
            'contrato_pdf_subido_at' => now(),
            'contrato_pdf_subido_por_user_id' => $currentUser->id ?? null,
            'contrato_pdf_subido_por_nombre' => trim((string) data_get($currentUser, 'nombre', data_get($currentUser, 'name', data_get($currentUser, 'email', '')))) ?: null,
            'contrato_pdf_subido_por_email' => trim((string) ($currentUser->email ?? '')) ?: null,
        ])->save();

        $venta->refresh();

        return response()->json([
            'ok' => true,
            'message' => 'Documento de contrato cargado correctamente.',
            'contratoPdf' => $this->contratoPdfPayloadForVenta($venta),
        ]);
    }

    public function guardarNotaFactura(Request $request, Venta $venta, ?string $nota = null)
    {
        abort_unless(Schema::hasColumn('ventas', 'notas_cobranza'), 409, 'Aplica la migración para administrar notas de cobranza.');

        $filters = $this->requestIdentityFilters($request);
        $venta = $this->applyVentaFilters(
            Venta::query()->whereKey($venta->id),
            $filters
        )->firstOrFail();
        $this->asegurarVentaEditableParaNota($venta);

        $validated = $request->validate([
            'archivoNotas' => ['sometimes', 'array', 'min:1', 'max:10'],
            'archivoNotas.*' => ['file', 'max:20480', 'mimes:pdf,doc,docx'],
            'archivoNota' => ['sometimes', 'file', 'max:20480', 'mimes:pdf,doc,docx'],
            'numeroNota' => ['required', 'string', 'max:80'],
            'importeNota' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'fechaNota' => ['required', 'date_format:Y-m-d'],
            'multaImporte' => ['nullable', 'numeric', 'min:0'],
            'empresaCodigoCliente' => ['nullable', 'string', 'max:60'],
        ]);

        $noteFiles = array_values($validated['archivoNotas'] ?? []);
        if (! empty($validated['archivoNota'])) {
            $noteFiles[] = $validated['archivoNota'];
        }
        $currentUser = Auth::guard('api')->user() ?? $request->user();
        $newPaths = [];
        $newDocuments = [];
        $now = now();
        $noteFolderRelative = 'uploads/ventas/documentos-contrato/nota/'.$now->format('Y/m');
        $noteStorage = $noteFiles ? Storage::disk('public') : null;

        try {
            foreach ($noteFiles as $noteFile) {
                $noteExtension = $this->serviceDocumentExtension($noteFile);
                $noteFilename = 'nota-'.$venta->id.'-'.$now->format('Ymd-His').'-'.Str::random(8).'.'.$noteExtension;
                $originalName = $noteFile->getClientOriginalName();
                $originalMime = $noteFile->getMimeType() ?: $noteFile->getClientMimeType() ?: 'application/octet-stream';
                $originalSize = (int) ($noteFile->getSize() ?: 0);
                $noteStoredPath = $noteFolderRelative.'/'.$noteFilename;
                $newPaths[] = $noteStoredPath;
                if ($noteStorage->putFileAs($noteFolderRelative, $noteFile, $noteFilename) === false) {
                    Log::error('ventas.notaFactura.archivo_no_guardado', ['venta_id' => $venta->id]);
                    abort(500, 'No se pudo guardar el documento de respaldo de la nota.');
                }

                $newDocuments[] = [
                    'path' => 'storage/'.$noteStoredPath,
                    'nombre' => $originalName,
                    'mime' => $originalMime,
                    'size' => $originalSize,
                    'subidoAt' => $now->toDateTimeString(),
                ];
            }
        } catch (\Throwable $exception) {
            $noteStorage?->delete($newPaths);
            throw $exception;
        }

        $notaGuardada = [
            'numero' => trim($validated['numeroNota']),
            'importe' => round((float) $validated['importeNota'], 2),
            'fecha' => $validated['fechaNota'],
            'multaImporte' => isset($validated['multaImporte']) ? round((float) $validated['multaImporte'], 2) : null,
            'subidoAt' => $now->toDateTimeString(),
            'subidoPorUserId' => $currentUser->id ?? null,
            'subidoPorNombre' => trim((string) data_get($currentUser, 'nombre', data_get($currentUser, 'name', data_get($currentUser, 'email', '')))) ?: null,
            'subidoPorEmail' => trim((string) ($currentUser->email ?? '')) ?: null,
        ];
        $saleFields = [];
        if (array_key_exists('empresaCodigoCliente', $validated) && Schema::hasColumn('ventas', 'empresa_codigo_cliente')) {
            $saleFields['empresa_codigo_cliente'] = trim((string) $validated['empresaCodigoCliente']) !== ''
                ? trim((string) $validated['empresaCodigoCliente'])
                : null;
        }

        try {
            [$venta, $notaId, $notasActivas] = DB::transaction(function () use ($venta, $filters, $nota, $newDocuments, $notaGuardada, $saleFields, $currentUser): array {
                $lockedVenta = $this->applyVentaFilters(
                    Venta::query()->whereKey($venta->id)->lockForUpdate(),
                    $filters
                )->firstOrFail();
                $this->asegurarVentaEditableParaNota($lockedVenta);
                $notas = $this->notasCobranzaGuardadas($lockedVenta);
                $notaId = $nota === 'principal' ? ($this->notasCobranzaActivas($notas)[0]['id'] ?? null) : $nota;
                $indice = $notaId === null ? count($notas) : $this->indiceNotaCobranzaActiva($notas, $notaId);
                $documentos = array_merge($notas[$indice]['documentos'] ?? [], $newDocuments);
                if (! $documentos) {
                    throw ValidationException::withMessages(['archivoNotas' => 'Adjunta al menos un documento de respaldo para la nota.']);
                }

                $notaId ??= (string) Str::uuid();
                $notas[$indice] = $notaGuardada + ['id' => $notaId, 'documentos' => $documentos];
                $notasActivas = $this->notasCobranzaActivas($notas);
                if (($this->importeMultasContrato($lockedVenta, $notasActivas) ?? 0.0) > round((float) $lockedVenta->total, 2)) {
                    throw ValidationException::withMessages(['multaImporte' => 'La suma de las multas no puede superar el total de la factura.']);
                }
                $camposCobro = $this->camposCobroAlCambiarNotas($lockedVenta, $notasActivas, $currentUser);
                $lockedVenta->forceFill($saleFields + $camposCobro + ['notas_cobranza' => $notas])->save();

                return [$lockedVenta, $notaId, $notasActivas];
            });
        } catch (\Throwable $exception) {
            $noteStorage?->delete($newPaths);
            throw $exception;
        }

        $notasFactura = $this->notasCobranzaPayload($venta, $notasActivas);
        $notaFactura = collect($notasFactura)->firstWhere('id', $notaId);
        $calculo = $this->calcularImportesCobroContrato($venta, $notasActivas);
        $diferenciaNota = round($notaFactura['importe'] - $calculo['totalConRetencion'], 2);

        return response()->json([
            'ok' => true,
            'message' => 'Nota guardada.',
            'documentoContrato' => $notaFactura,
            'notaFactura' => $notaFactura,
            'notasFactura' => $notasFactura,
            'multaFactura' => $this->multaFacturaPayloadForVenta($venta, $notasActivas),
            'calculoCobro' => $calculo + [
                'diferenciaNota' => $diferenciaNota,
                'coincideNota' => abs($diferenciaNota) <= 0.01,
            ],
            'empresaCodigoCliente' => $venta->empresa_codigo_cliente ?? null,
        ]);
    }

    public function eliminarNotaFactura(Request $request, Venta $venta, string $nota)
    {
        abort_unless(Schema::hasColumn('ventas', 'notas_cobranza'), 409, 'Aplica la migración para administrar notas de cobranza.');

        $filters = $this->requestIdentityFilters($request);
        $user = Auth::guard('api')->user() ?? $request->user();

        DB::transaction(function () use ($venta, $filters, $nota, $user): void {
            $lockedVenta = $this->applyVentaFilters(
                Venta::query()->whereKey($venta->id)->lockForUpdate(),
                $filters
            )->firstOrFail();
            $this->asegurarVentaEditableParaNota($lockedVenta);

            $notas = $this->notasCobranzaGuardadas($lockedVenta);
            $indice = $this->indiceNotaCobranzaActiva($notas, $nota);
            $notas[$indice]['eliminadaAt'] = now()->toDateTimeString();
            $notas[$indice]['eliminadaPorUserId'] = $user->id ?? null;
            $camposCobro = $this->camposCobroAlCambiarNotas($lockedVenta, $this->notasCobranzaActivas($notas), $user);
            $lockedVenta->forceFill($camposCobro + ['notas_cobranza' => $notas])->save();
        });

        return response()->json(['ok' => true, 'message' => 'Nota eliminada.']);
    }

    private function asegurarVentaEditableParaNota(Venta $venta): void
    {
        abort_unless($this->isServicioContratoOEcaVenta($venta), 422, 'Solo las facturas de servicios contrato o ECA permiten registrar notas.');
        abort_if(strtoupper(trim((string) $venta->contrato_cobro_estado)) === 'COBRADO', 409, 'Las notas de una factura cobrada quedan cerradas.');
    }

    public function verDocumentoNotaFactura(Request $request, Venta $venta, string $nota, string $documento)
    {
        $venta = $this->applyVentaFilters(
            Venta::query()->whereKey($venta->id),
            $this->requestIdentityFilters($request)
        )->firstOrFail();
        abort_unless($this->isServicioContratoOEcaVenta($venta), 404);

        $notas = $this->notasCobranzaGuardadas($venta);
        $indice = $this->indiceNotaCobranzaActiva($notas, $nota);
        $adjunto = $notas[$indice]['documentos'][(int) $documento] ?? null;
        abort_unless($adjunto, 404, 'No se encontró el documento de la nota.');

        $relativa = str_replace('\\', '/', (string) $adjunto['path']);
        if (str_starts_with($relativa, 'storage/')) {
            $disk = Storage::disk('public');
            $base = realpath($disk->path(''));
            $ruta = realpath($disk->path(substr($relativa, strlen('storage/'))));
        } else {
            $base = realpath(public_path('uploads'));
            $ruta = realpath(public_path($relativa));
        }
        abort_unless($base && $ruta && str_starts_with($ruta, rtrim($base, '/\\').DIRECTORY_SEPARATOR)
            && is_file($ruta) && is_readable($ruta), 404, 'El documento de la nota no está disponible.');

        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, ['pdf', 'doc', 'docx'], true), 404);
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($request->boolean('descargar')) {
            $nombre = basename(str_replace('\\', '/', (string) ($adjunto['nombre'] ?? '')));
            return response()->download($ruta, $nombre ?: 'documento.'.$extension, $headers);
        }
        if ($extension === 'pdf') {
            return response()->file($ruta, $headers + ['Content-Type' => 'application/pdf']);
        }

        return app(VistaPreviaWord::class)->pdf($ruta);
    }

    private function indiceNotaCobranzaActiva(array $notas, string $notaId): int
    {
        foreach ($notas as $indice => $nota) {
            if ($nota['id'] === $notaId && empty($nota['eliminadaAt'])) {
                return $indice;
            }
        }

        abort(404, 'La nota ya no está disponible para esta factura.');
    }

    private function pagosContratoParaVenta(Venta $venta): array
    {
        if (is_array($venta->contrato_pagos)) {
            return $venta->contrato_pagos;
        }

        if ($venta->contrato_cobro_estado !== 'COBRADO' || ! isset($venta->contrato_pago_importe)) {
            return [];
        }

        return [[
            'numeroPago' => $venta->contrato_pago_numero,
            'fechaPago' => $venta->contrato_pago_fecha,
            'importePagado' => (float) $venta->contrato_pago_importe,
            'registradoAt' => $venta->contrato_cobrado_at,
            'registradoPorUserId' => $venta->contrato_cobrado_por_user_id,
        ]];
    }

    private function importePagadoContrato(array $pagos): float
    {
        return round(array_sum(array_column($pagos, 'importePagado')), 2);
    }

    private function contratoCobroPayload(Venta $venta): array
    {
        $estado = (string) ($venta->contrato_cobro_estado ?? 'PENDIENTE');
        $pagos = $this->pagosContratoParaVenta($venta);
        $total = isset($venta->contrato_cobro_total) ? (float) $venta->contrato_cobro_total : null;
        $importePagado = $pagos ? $this->importePagadoContrato($pagos) : null;

        return [
            'estado' => $estado,
            'retencionPorcentaje' => isset($venta->contrato_cobro_retencion_porcentaje) ? (float) $venta->contrato_cobro_retencion_porcentaje : null,
            'retencionImporte' => isset($venta->contrato_cobro_retencion_importe) ? (float) $venta->contrato_cobro_retencion_importe : null,
            'multaImporte' => isset($venta->contrato_cobro_multa_importe) ? (float) $venta->contrato_cobro_multa_importe : null,
            'total' => $total,
            'importeNota' => isset($venta->contrato_cobro_importe_nota) ? (float) $venta->contrato_cobro_importe_nota : null,
            'importePagado' => $importePagado,
            'saldoPendiente' => $estado === 'COBRADO' ? 0.0 : ($total === null ? null : round($total - ($importePagado ?? 0.0), 2)),
            'fechaPago' => $pagos ? $venta->contrato_pago_fecha : null,
            'numeroPago' => $pagos ? $venta->contrato_pago_numero : null,
            'pagos' => $pagos,
            'numeroDocumento' => $estado === 'COBRADO' ? ($venta->contrato_cobro_documento_numero ?? null) : null,
            'fechaDocumento' => $estado === 'COBRADO' ? ($venta->contrato_cobro_documento_fecha ?? null) : null,
            'cobradoAt' => $venta->contrato_cobrado_at ?? null,
            'cobradoPorNombre' => $venta->contrato_cobrado_por_nombre ?? null,
            'cobradoPorEmail' => $venta->contrato_cobrado_por_email ?? null,
        ];
    }

    private function camposCobroAlCambiarNotas(Venta $venta, array $notas, ?Authenticatable $user): array
    {
        $pagos = $this->pagosContratoParaVenta($venta);
        if (! $pagos) {
            return [];
        }

        $calculo = $this->calcularImportesCobroContrato($venta, $notas);
        if ($calculo['totalConRetencion'] < $this->importePagadoContrato($pagos)) {
            throw ValidationException::withMessages([
                'multaImporte' => 'El total a cobrar quedaría por debajo de los pagos ya registrados.',
            ]);
        }

        return $this->camposCobroContrato($calculo, $notas, $pagos, $user);
    }

    private function camposCobroContrato(array $calculo, array $notas, array $pagos, ?Authenticatable $user): array
    {
        $ultimoPago = $pagos[array_key_last($pagos)];
        $importePagado = $this->importePagadoContrato($pagos);
        $cobrado = $importePagado === $calculo['totalConRetencion'];
        $campos = [
            'contrato_cobro_estado' => $cobrado ? 'COBRADO' : 'PAGO_PARCIAL',
            'contrato_cobro_retencion_porcentaje' => $calculo['retencionPorcentaje'],
            'contrato_cobro_retencion_importe' => $calculo['importeRetencion'],
            'contrato_cobro_multa_importe' => $calculo['importeMulta'],
            'contrato_cobro_total' => $calculo['totalConRetencion'],
            'contrato_cobro_importe_nota' => round(array_sum(array_column($notas, 'importe')), 2),
            'contrato_pago_importe' => $importePagado,
            'contrato_pago_fecha' => $ultimoPago['fechaPago'],
            'contrato_pago_numero' => $ultimoPago['numeroPago'],
            'contrato_pagos' => $pagos,
        ];
        if ($cobrado) {
            $campos += [
                'contrato_cobrado_at' => now(),
                'contrato_cobrado_por_user_id' => $user?->getAuthIdentifier(),
                'contrato_cobrado_por_nombre' => trim((string) data_get($user, 'nombre', data_get($user, 'name', data_get($user, 'email', '')))) ?: null,
                'contrato_cobrado_por_email' => trim((string) ($user->email ?? '')) ?: null,
            ];
        }

        return $campos;
    }

    public function guardarDocumentoCobroServiciosContrato(Request $request, Venta $venta)
    {
        abort_unless(Schema::hasColumns('ventas', ['contrato_cobro_documento_numero', 'contrato_cobro_documento_fecha']),
            409, 'Aplica la migración de documentos de cobro para continuar.');

        $documento = $request->validate([
            'numeroDocumento' => ['required', 'string', 'max:80'],
            'fechaDocumento' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $filters = $this->requestIdentityFilters($request);

        $venta = DB::transaction(function () use ($venta, $filters, $documento): Venta {
            $lockedVenta = $this->applyVentaFilters(
                Venta::query()->whereKey($venta->id)->lockForUpdate(),
                $filters
            )->firstOrFail();
            abort_unless($this->isServicioContratoOEcaVenta($lockedVenta), 422, 'Solo las facturas de Servicios contrato o ECA admiten documentos de cobro.');
            abort_unless($lockedVenta->contrato_cobro_estado === 'COBRADO', 409, 'Registra el documento después de completar el cobro de la factura.');

            $lockedVenta->forceFill([
                'contrato_cobro_documento_numero' => $documento['numeroDocumento'],
                'contrato_cobro_documento_fecha' => $documento['fechaDocumento'] ?? null,
            ])->save();

            return $lockedVenta;
        });

        return response()->json([
            'ok' => true,
            'message' => 'Documento de cobro guardado.',
            'cobro' => $this->contratoCobroPayload($venta),
        ]);
    }

    public function cobrarConformeServiciosContrato(Request $request, Venta $venta)
    {
        $requiredColumns = [
            'contrato_pagos',
            'contrato_cobro_estado',
            'contrato_cobro_retencion_porcentaje',
            'contrato_cobro_retencion_importe',
            'contrato_cobro_multa_importe',
            'contrato_cobro_total',
            'contrato_cobro_importe_nota',
            'contrato_pago_importe',
            'contrato_pago_fecha',
            'contrato_pago_numero',
            'contrato_cobrado_at',
            'contrato_cobrado_por_user_id',
            'contrato_cobrado_por_nombre',
            'contrato_cobrado_por_email',
        ];
        if (! Schema::hasTable('servicios_contrato_clientes') || ! Schema::hasColumns('ventas', $requiredColumns)) {
            return response()->json([
                'ok' => false,
                'message' => 'El registro de cobros de contrato aún no está habilitado en SAFE.',
            ], 409);
        }

        $pagoValidado = $request->validate([
            'importePagado' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'fechaPago' => ['required', 'date_format:Y-m-d'],
            'numeroPago' => ['required', 'string', 'max:80'],
        ]);
        $filters = $this->requestIdentityFilters($request);
        $user = Auth::guard('api')->user() ?? $request->user();
        $ventaId = $venta->id;

        return DB::transaction(function () use ($ventaId, $filters, $user, $pagoValidado) {
            $venta = $this->applyVentaFilters(
                Venta::query()->whereKey($ventaId)->lockForUpdate(),
                $filters
            )->firstOrFail();

            if (! $this->isServicioContratoOEcaVenta($venta)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Solo las facturas de servicios contrato o ECA permiten registrar este cobro.',
                ], 422);
            }

            $pagos = $this->pagosContratoParaVenta($venta);
            $numeroPago = trim($pagoValidado['numeroPago']);
            $importeAbono = round((float) $pagoValidado['importePagado'], 2);
            $pagoAnterior = collect($pagos)->first(static fn (array $pago) =>
                mb_strtolower((string) $pago['numeroPago']) === mb_strtolower($numeroPago)
            );
            if ($pagoAnterior) {
                abort_unless($pagoAnterior['fechaPago'] === $pagoValidado['fechaPago']
                    && (float) $pagoAnterior['importePagado'] === $importeAbono, 409, 'Ese número de pago ya está registrado con otro importe o fecha.');

                return response()->json([
                    'ok' => true,
                    'message' => 'Ese pago ya estaba registrado.',
                    'cobro' => $this->contratoCobroPayload($venta),
                ]);
            }

            if (strtoupper(trim((string) $venta->contrato_cobro_estado)) === 'COBRADO') {
                return response()->json([
                    'ok' => false,
                    'message' => 'Esta factura ya está marcada como cobrada.',
                ], 409);
            }

            $notas = $this->notasCobranzaActivas($this->notasCobranzaGuardadas($venta));
            $tieneNotaCompleta = collect($notas)->contains(static fn (array $nota) =>
                ! empty($nota['documentos']) && trim((string) $nota['numero']) !== ''
                && ! empty($nota['fecha']) && $nota['importe'] !== null
            );
            if (! $tieneNotaCompleta) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Guarda la nota de cobranza con su documento, número, fecha e importe.',
                ], 422);
            }

            $calculo = $this->calcularImportesCobroContrato($venta, $notas);
            $saldo = round($calculo['totalConRetencion'] - $this->importePagadoContrato($pagos), 2);
            if ($saldo < 0.0) {
                throw ValidationException::withMessages(['importePagado' => 'El total a cobrar es inferior a los pagos ya registrados.']);
            }
            if ($importeAbono > $saldo) {
                throw ValidationException::withMessages([
                    'importePagado' => 'El pago supera el saldo pendiente de Bs '.number_format($saldo, 2, ',', '.').'.',
                ]);
            }
            if ($saldo > 0.0 && $importeAbono === 0.0) {
                throw ValidationException::withMessages(['importePagado' => 'Ingresa un importe mayor a cero.']);
            }

            $pagos[] = [
                'importePagado' => $importeAbono,
                'fechaPago' => $pagoValidado['fechaPago'],
                'numeroPago' => $numeroPago,
                'registradoAt' => now()->toDateTimeString(),
                'registradoPorUserId' => $user?->getAuthIdentifier(),
            ];
            $venta->forceFill($this->camposCobroContrato($calculo, $notas, $pagos, $user))->save();
            $cobro = $this->contratoCobroPayload($venta);

            return response()->json([
                'ok' => true,
                'message' => $cobro['estado'] === 'COBRADO' ? 'Pago registrado. La factura quedó cobrada.' : 'Pago parcial registrado.',
                'cobro' => $cobro + $calculo,
            ]);
        });
    }

    private function calcularImportesCobroContrato(Venta $venta, array $notas): array
    {
        $totalFactura = round((float) ($venta->total ?? 0), 2);
        $importeMulta = $this->importeMultasContrato($venta, $notas) ?? 0.0;
        $totalSinRetencion = round($totalFactura - $importeMulta, 2);
        $retencionPorcentaje = $venta->contrato_pagos && $venta->contrato_cobro_retencion_porcentaje !== null
            ? (float) $venta->contrato_cobro_retencion_porcentaje
            : $this->retencionServiciosContratoPorcentaje($venta->razonSocial ?? '');
        $importeRetencion = $venta->contrato_pagos && $venta->contrato_cobro_retencion_importe !== null
            ? (float) $venta->contrato_cobro_retencion_importe
            : round(max(0.0, $totalFactura) * $retencionPorcentaje / 100, 2);

        return [
            'totalFactura' => $totalFactura,
            'importeMulta' => $importeMulta,
            'totalSinRetencion' => $totalSinRetencion,
            'retencionPorcentaje' => $retencionPorcentaje,
            'importeRetencion' => $importeRetencion,
            'totalConRetencion' => round($totalSinRetencion - $importeRetencion, 2),
        ];
    }

    private function serviceDocumentExtension($file): string
    {
        $allowedExtensions = ['pdf', 'doc', 'docx'];
        $detectedExtension = strtolower((string) $file->guessExtension());
        $originalExtension = strtolower((string) $file->getClientOriginalExtension());
        $extension = in_array($detectedExtension, $allowedExtensions, true)
            ? $detectedExtension
            : $originalExtension;

        if (! in_array($extension, $allowedExtensions, true)) {
            throw ValidationException::withMessages([
                'archivo' => 'El documento debe ser PDF, DOC o DOCX.',
            ]);
        }

        return $extension;
    }

    // =========================
    //  HTTP: emitir
    // =========================
    public function emitirFactura(array $data): array
    {
        $url = $this->ageticBaseUrl().'/facturacion/emision/individual';

        $requestData = [
            'codigoOrden' => $data['codigoOrden'],
            'codigoSucursal' => $data['codigoSucursal'],
            'puntoVenta' => $data['puntoVenta'],
            'documentoSector' => $data['documentoSector'],
            'municipio' => $data['municipio'],
            'departamento' => $data['departamento'],
            'telefono' => $data['telefono'],
            'razonSocial' => $data['razonSocial'],
            'documentoIdentidad' => $data['documentoIdentidad'],
            'tipoDocumentoIdentidad' => $data['tipoDocumentoIdentidad'],
            'correo' => $data['correo'],
            'codigoCliente' => $data['codigoCliente'],
            'metodoPago' => $data['metodoPago'],
            'montoTotal' => $data['montoTotal'],
            'formatoFactura' => $data['formatoFactura'],
            'detalle' => $data['detalle'],
        ];

        if (($data['formatoFactura'] ?? null) === 'rollo') {
            $requestData['anchoFactura'] = 90;
        }
        if (! empty($data['complemento'])) {
            $requestData['complemento'] = $data['complemento'];
        }

        Log::info('AGETIC emitirFactura request', $requestData);

        try {
            $resp = $this->ageticClient()->post($url, $requestData);
            $resp->throw();

            $json = $resp->json();
            Log::info('AGETIC emitirFactura response', $json ?? []);

            return [
                'ok' => true,
                'status' => $resp->status(),
                'body' => $json,
                'error' => null,
            ];
        } catch (RequestException $e) {
            $resp = $e->response;

            return [
                'ok' => false,
                'status' => optional($resp)->status() ?? 0,
                'body' => optional($resp)->json(),
                'error' => $e->getMessage(),
            ];
        } catch (ConnectionException $e) {
            Log::error('AGETIC emitirFactura connection error', ['msg' => $e->getMessage()]);

            return [
                'ok' => false,
                'status' => 0,
                'body' => null,
                'error' => $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            Log::error('AGETIC emitirFactura unexpected error', ['msg' => $e->getMessage()]);

            return [
                'ok' => false,
                'status' => 0,
                'body' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function emitirFacturaIndividual(Request $request)
    {
        try {
            $validated = $this->sufeValidator->validateIndividualPayload($request->all());

            Log::info('AGETIC emitirFacturaIndividual direct request', $validated);

            $result = $this->emitirFactura($validated);

            if (! ($result['ok'] ?? false)) {
                $body = $result['body'] ?? null;

                if (is_array($body)) {
                    try {
                        $this->sufeValidator->validateRejectedResponse($body);
                    } catch (ValidationException $validationException) {
                        Log::warning('La respuesta de rechazo de emisiÃƒÆ’Ã‚Â³n individual no cumple el protocolo', [
                            'errores' => $validationException->errors(),
                            'body' => $body,
                        ]);
                    }
                }

                return response()->json($body ?? [
                    'message' => 'No se pudo emitir la factura individual.',
                    'details' => $result['error'] ?? null,
                ], ($result['status'] ?? 400) ?: 400);
            }

            $payload = $result['body'] ?? [];
            $this->sufeValidator->validateAcceptedIndividualResponse($payload);

            return response()->json($payload, $result['status'] ?? 202);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'La solicitud de emisiÃƒÆ’Ã‚Â³n individual no cumple la validaciÃƒÆ’Ã‚Â³n del protocolo SEFE.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('AGETIC emitirFacturaIndividual unexpected error', ['msg' => $e->getMessage()]);

            return response()->json([
                'message' => 'Error inesperado al emitir factura individual.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    public function emitirDocumentoAjuste(Request $request, string $cufFactura)
    {
        try {
            $validated = $this->sufeValidator->validateDocumentoAjustePayload($request->all());

            $url = $this->ageticBaseUrl().'/documentoAjuste/'.$cufFactura;
            Log::info('AGETIC emitirDocumentoAjuste request', [
                'cufFactura' => $cufFactura,
                'payload' => $validated,
            ]);

            $response = $this->ageticClient()->post($url, $validated);
            $payload = $response->json();

            Log::info('AGETIC emitirDocumentoAjuste response', $payload ?? []);

            if ($response->successful()) {
                $this->sufeValidator->validateAcceptedIndividualResponse($payload ?? []);
            } elseif (is_array($payload)) {
                try {
                    $this->sufeValidator->validateRejectedResponse($payload);
                } catch (ValidationException $validationException) {
                    Log::warning('La respuesta de rechazo de documento de ajuste no cumple el protocolo', [
                        'errores' => $validationException->errors(),
                        'body' => $payload,
                    ]);
                }
            }

            return response()->json($payload, $response->status());
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'La solicitud de documento de ajuste no cumple la validaciÃƒÆ’Ã‚Â³n del protocolo SEFE.',
                'errors' => $e->errors(),
            ], 422);
        } catch (RequestException $e) {
            return response()->json($e->response?->json() ?? [
                'message' => 'Error al emitir el documento de ajuste.',
                'details' => $e->getMessage(),
            ], $e->response?->status() ?? 502);
        } catch (ConnectionException $e) {
            return response()->json([
                'message' => 'No se pudo conectar con el servicio SEFE para documento de ajuste.',
                'details' => $e->getMessage(),
            ], 504);
        } catch (\Throwable $e) {
            Log::error('AGETIC emitirDocumentoAjuste unexpected error', ['msg' => $e->getMessage()]);

            return response()->json([
                'message' => 'Error inesperado al emitir documento de ajuste.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    public function emitirFacturasMasivas(Request $request)
    {
        try {
            $validated = $this->sufeValidator->validateMassivePayload($request->all());

            $url = $this->ageticBaseUrl().'/facturacion/emision/masiva';
            Log::info('AGETIC emitirFacturasMasivas request', $validated);

            $response = $this->ageticClient()->post($url, $validated);
            $payload = $response->json();

            Log::info('AGETIC emitirFacturasMasivas response', $payload ?? []);

            if ($response->successful()) {
                $this->sufeValidator->validateAcceptedMassiveResponse($payload ?? []);
            }

            return response()->json($payload, $response->status());
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'La solicitud de emisiÃƒÆ’Ã‚Â³n masiva no cumple la validaciÃƒÆ’Ã‚Â³n del protocolo SEFE.',
                'errors' => $e->errors(),
            ], 422);
        } catch (RequestException $e) {
            return response()->json($e->response?->json() ?? [
                'message' => 'Error al emitir facturas masivas.',
                'details' => $e->getMessage(),
            ], $e->response?->status() ?? 502);
        } catch (ConnectionException $e) {
            return response()->json([
                'message' => 'No se pudo conectar con el servicio SEFE para emisiÃƒÆ’Ã‚Â³n masiva.',
                'details' => $e->getMessage(),
            ], 504);
        } catch (\Throwable $e) {
            Log::error('AGETIC emitirFacturasMasivas unexpected error', ['msg' => $e->getMessage()]);

            return response()->json([
                'message' => 'Error inesperado al emitir facturas masivas.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    public function emitirVentasSeleccionadas(Request $request)
    {
        $validated = $request->validate([
            'venta_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'venta_ids.*' => ['required', 'integer', 'min:1'],
            'modo' => ['nullable', 'string', 'in:auto,individual,masiva'],
        ]);

        $modo = $validated['modo'] ?? 'auto';
        $ventas = $this->ventasFromIds($validated['venta_ids']);

        foreach ($ventas as $venta) {
            if (! $this->canOperateVenta($venta)) {
                throw ValidationException::withMessages([
                    'venta_ids' => ["La venta {$venta->id} no estÃƒÆ’Ã‚Â¡ disponible para reenvÃƒÆ’Ã‚Â­o automÃƒÆ’Ã‚Â¡tico."],
                ]);
            }
        }

        if ($modo === 'individual' || ($modo === 'auto' && $ventas->count() === 1)) {
            $results = [];

            foreach ($ventas as $venta) {
                $payload = $this->individualPayloadFromVenta($venta, $this->codigoOrdenFromId($venta->id).'-R'.now()->format('His'));
                $this->sufeValidator->validateIndividualPayload($payload);
                $result = $this->emitirFactura($payload);

                if (! ($result['ok'] ?? false)) {
                    return response()->json([
                        'message' => 'No se pudo emitir una de las ventas seleccionadas.',
                        'venta_id' => $venta->id,
                        'details' => $result['body'] ?? $result['error'] ?? null,
                    ], ($result['status'] ?? 400) ?: 400);
                }

                $body = $result['body'] ?? [];
                $this->sufeValidator->validateAcceptedIndividualResponse($body);

                $venta->codigoSeguimiento = data_get($body, 'datos.codigoSeguimiento');
                $venta->save();

                $results[] = [
                    'venta_id' => $venta->id,
                    'codigoSeguimiento' => $venta->codigoSeguimiento,
                ];
            }

            return response()->json([
                'message' => 'Ventas emitidas individualmente correctamente.',
                'modo' => 'individual',
                'detalle' => $results,
            ]);
        }

        $this->assertSameOperationalContext($ventas);

        $payload = [
            'codigoSucursal' => (int) $ventas->first()->codigoSucursal,
            'puntoVenta' => (int) $ventas->first()->puntoVenta,
            'documentoSector' => (int) $ventas->first()->documentoSector,
            'facturas' => $ventas->map(function ($venta) {
                return $this->massiveItemFromVenta($venta, $this->codigoOrdenFromId($venta->id).'-M'.now()->format('His'));
            })->values()->all(),
        ];

        $this->sufeValidator->validateMassivePayload($payload);

        $url = $this->ageticBaseUrl().'/facturacion/emision/masiva';
        $response = $this->ageticClient()->post($url, $payload);
        $body = $response->json();

        if (! $response->successful()) {
            return response()->json([
                'message' => 'No se pudo emitir el lote masivo.',
                'details' => $body,
            ], $response->status());
        }

        $this->sufeValidator->validateAcceptedMassiveResponse($body ?? []);

        foreach (data_get($body, 'datos.detalle', []) as $accepted) {
            $position = (int) $accepted['posicion'];
            if ($ventas->has($position)) {
                $venta = $ventas[$position];
                $venta->codigoSeguimiento = $accepted['codigoSeguimiento'];
                $venta->save();
            }
        }

        return response()->json([
            'message' => 'Ventas enviadas en emisiÃƒÆ’Ã‚Â³n masiva correctamente.',
            'modo' => 'masiva',
            'response' => $body,
        ]);
    }

    public function emitirContingenciaCafc(Request $request)
    {
        try {
            $validated = $this->sufeValidator->validateContingenciaCafcPayload($request->all());

            $url = $this->ageticBaseUrl().'/facturacion/contingencia';
            Log::info('AGETIC emitirContingenciaCafc request', $validated);

            $response = $this->ageticClient()->post($url, $validated);
            $payload = $response->json();

            Log::info('AGETIC emitirContingenciaCafc response', $payload ?? []);

            if ($response->successful()) {
                $this->sufeValidator->validateAcceptedMassiveResponse($payload ?? []);
            }

            return response()->json($payload, $response->status());
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'La solicitud de contingencia CAFC no cumple la validaciÃƒÆ’Ã‚Â³n del protocolo SEFE.',
                'errors' => $e->errors(),
            ], 422);
        } catch (RequestException $e) {
            return response()->json($e->response?->json() ?? [
                'message' => 'Error al procesar la contingencia CAFC.',
                'details' => $e->getMessage(),
            ], $e->response?->status() ?? 502);
        } catch (ConnectionException $e) {
            return response()->json([
                'message' => 'No se pudo conectar con el servicio SEFE para contingencia CAFC.',
                'details' => $e->getMessage(),
            ], 504);
        } catch (\Throwable $e) {
            Log::error('AGETIC emitirContingenciaCafc unexpected error', ['msg' => $e->getMessage()]);

            return response()->json([
                'message' => 'Error inesperado al procesar contingencia CAFC.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    public function emitirContingenciaCafcSeleccionadas(Request $request)
    {
        $validated = $request->validate([
            'venta_ids' => ['required', 'array', 'min:1', 'max:500'],
            'venta_ids.*' => ['required', 'integer', 'min:1'],
            'cafc' => ['required', 'string'],
            'fechaInicio' => ['required', 'date_format:Y-m-d H:i:s'],
            'fechaFin' => ['required', 'date_format:Y-m-d H:i:s'],
            'nro_facturas' => ['required', 'array'],
        ]);

        $ventas = $this->ventasFromIds($validated['venta_ids']);
        $this->assertSameOperationalContext($ventas);

        foreach ($ventas as $venta) {
            if (! $this->canOperateVenta($venta)) {
                throw ValidationException::withMessages([
                    'venta_ids' => ["La venta {$venta->id} no estÃƒÆ’Ã‚Â¡ disponible para contingencia CAFC."],
                ]);
            }
            if (! isset($validated['nro_facturas'][$venta->id]) || (int) $validated['nro_facturas'][$venta->id] <= 0) {
                throw ValidationException::withMessages([
                    'nro_facturas' => ["Debe proporcionar un nroFactura manual vÃƒÆ’Ã‚Â¡lido para la venta {$venta->id}."],
                ]);
            }
        }

        $payload = [
            'cafc' => $validated['cafc'],
            'fechaInicio' => $validated['fechaInicio'],
            'fechaFin' => $validated['fechaFin'],
            'documentoSector' => (int) $ventas->first()->documentoSector,
            'puntoVenta' => (int) $ventas->first()->puntoVenta,
            'codigoSucursal' => (int) $ventas->first()->codigoSucursal,
            'facturas' => $ventas->map(function ($venta) use ($validated) {
                $manualNumber = (int) $validated['nro_facturas'][$venta->id];

                return $this->cafcItemFromVenta($venta, $manualNumber, $this->codigoOrdenFromId($venta->id).'-C'.now()->format('His'));
            })->values()->all(),
        ];

        $this->sufeValidator->validateContingenciaCafcPayload($payload);

        $url = $this->ageticBaseUrl().'/facturacion/contingencia';
        $response = $this->ageticClient()->post($url, $payload);
        $body = $response->json();

        if (! $response->successful()) {
            return response()->json([
                'message' => 'No se pudo procesar la contingencia CAFC para las ventas seleccionadas.',
                'details' => $body,
            ], $response->status());
        }

        $this->sufeValidator->validateAcceptedMassiveResponse($body ?? []);

        foreach (data_get($body, 'datos.detalle', []) as $accepted) {
            $nroFactura = (int) ($accepted['nroFactura'] ?? 0);
            $venta = $ventas->first(function ($candidate) use ($validated, $nroFactura) {
                return (int) ($validated['nro_facturas'][$candidate->id] ?? 0) === $nroFactura;
            });

            if ($venta) {
                $venta->codigoSeguimiento = $accepted['codigoSeguimiento'];
                $venta->save();
            }
        }

        return response()->json([
            'message' => 'Contingencia CAFC enviada correctamente.',
            'response' => $body,
        ]);
    }

    // =========================
    //  PDF desde Notificacione
    // =========================
    public function getPdfUrl($codigoSeguimiento)
    {
        $notificacion = Notificacione::where('codigo_seguimiento', $codigoSeguimiento)->first();

        if ($notificacion) {
            $detalle = json_decode($notificacion->detalle, true);
            $urlPdf = $detalle['urlPdf'] ?? null;
            $cuf = $detalle['cuf'] ?? null;

            if ($urlPdf) {
                return response()->json([
                    'pdf_url' => $urlPdf,
                    'cuf' => $cuf,
                ], 200, [
                    'Content-Disposition' => 'inline; filename="factura.pdf"',
                ]);
            } elseif ($cuf) {
                return response()->json([
                    'cuf' => $cuf,
                    'message' => 'PDF URL not yet available',
                ], 200);
            } else {
                return response()->json(['error' => 'No PDF URL and no CUF found'], 404);
            }
        } else {
            return response()->json(['error' => 'Notification not found'], 404);
        }
    }

    // =========================
    //  Consultar emisiÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â³n
    // =========================
    public function consultarVenta(Request $request, $codigoSeguimiento)
    {
        $filters = $this->requestIdentityFilters($request);
        $ventaVisible = $this->applyVentaFilters(
            Venta::query()->where('codigoSeguimiento', $codigoSeguimiento),
            $filters
        )->exists();

        if (! $ventaVisible) {
            return response()->json([
                'error' => 'Venta no encontrada',
            ], 404);
        }

        $tipo = request()->query('tipo');
        $url = $this->ageticBaseUrl()."/consulta/{$codigoSeguimiento}";

        if (in_array($tipo, ['CO', 'CUF'], true)) {
            $url .= '?tipo='.$tipo;
        }
        Log::info("CÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â³digo de Seguimiento: {$codigoSeguimiento}");
        Log::info("URL de Consulta: {$url}");

        try {
            $response = $this->ageticClient()->get($url);

            if ($response->successful()) {
                $payload = $response->json();
                $this->sufeValidator->validateConsultaFacturaResponse($payload);
                $this->syncVentaFromConsulta($codigoSeguimiento, $payload);

                Log::info('Respuesta de la API:', $payload);

                return response()->json($payload, 200);
            } else {
                Log::error('Error al consultar venta: '.$response->body());

                return response()->json([
                    'error' => 'Error al consultar la venta',
                    'details' => $response->body(),
                ], $response->status());
            }
        } catch (\Throwable $e) {
            Log::error('ExcepciÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â³n al consultar venta: '.$e->getMessage());

            return response()->json([
                'error' => 'Error al consultar la venta',
                'exception' => $e->getMessage(),
            ], 500);
        }
    }

    public function homologarProductos(Request $request)
    {
        $validated = $request->validate([
            'pagina' => ['nullable', 'integer', 'min:1'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $url = $this->ageticBaseUrl().'/validacion/productos';

        try {
            $response = $this->ageticClient()->get($url, array_filter([
                'pagina' => $validated['pagina'] ?? null,
                'limite' => $validated['limite'] ?? null,
            ], fn ($value) => $value !== null));

            return response()->json($response->json(), $response->status());
        } catch (\Throwable $e) {
            Log::error('AGETIC homologarProductos error', ['msg' => $e->getMessage()]);

            return response()->json([
                'message' => 'Error al consultar homologaciÃƒÆ’Ã‚Â³n de productos.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    public function listarParametricas(Request $request, string $tipoParametro)
    {
        $allowed = [
            'tipoDocumentoIdentidad',
            'tipoDocumentoSector',
            'tipoEmision',
            'tipoFactura',
            'tipoHabitacion',
            'tipoMetodoPago',
            'tipoMoneda',
            'tipoPuntoVenta',
            'unidadMedida',
        ];

        if (! in_array($tipoParametro, $allowed, true)) {
            throw ValidationException::withMessages([
                'tipoParametro' => ['El tipoParametro solicitado no estÃƒÆ’Ã‚Â¡ soportado por el protocolo SEFE.'],
            ]);
        }

        $validated = $request->validate([
            'pagina' => ['nullable', 'integer', 'min:1'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $url = $this->ageticBaseUrl().'/validacion/parametricas/'.$tipoParametro;

        try {
            $response = $this->ageticClient()->get($url, array_filter([
                'pagina' => $validated['pagina'] ?? null,
                'limite' => $validated['limite'] ?? null,
            ], fn ($value) => $value !== null));

            return response()->json($response->json(), $response->status());
        } catch (\Throwable $e) {
            Log::error('AGETIC listarParametricas error', [
                'tipoParametro' => $tipoParametro,
                'msg' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Error al consultar las paramÃƒÆ’Ã‚Â©tricas.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    public function consultarPaquete($codigoSeguimientoPaquete)
    {
        $url = $this->ageticBaseUrl()."/consulta/paquete/{$codigoSeguimientoPaquete}";
        Log::info("CÃƒÆ’Ã‚Â³digo de Seguimiento Paquete: {$codigoSeguimientoPaquete}");
        Log::info("URL de Consulta Paquete: {$url}");

        try {
            $response = $this->ageticClient()->get($url);

            if ($response->successful()) {
                $payload = $response->json();
                $this->sufeValidator->validateConsultaPaqueteResponse($payload);

                Log::info('Respuesta de la API de paquete:', $payload);

                return response()->json($payload, 200);
            }

            Log::error('Error al consultar paquete: '.$response->body());

            return response()->json([
                'error' => 'Error al consultar el paquete',
                'details' => $response->body(),
            ], $response->status());
        } catch (\Throwable $e) {
            Log::error('ExcepciÃƒÆ’Ã‚Â³n al consultar paquete: '.$e->getMessage());

            return response()->json([
                'error' => 'Error al consultar el paquete',
                'exception' => $e->getMessage(),
            ], 500);
        }
    }

    public function consultarVentasSeleccionadas(Request $request)
    {
        $validated = $request->validate([
            'venta_ids' => ['required', 'array', 'min:1', 'max:100'],
            'venta_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $ventas = $this->ventasFromIds($validated['venta_ids']);
        $results = [];

        foreach ($ventas as $venta) {
            if (blank($venta->codigoSeguimiento) || Str::startsWith($venta->codigoSeguimiento, 'pendiente-')) {
                $results[] = [
                    'venta_id' => $venta->id,
                    'codigoSeguimiento' => $venta->codigoSeguimiento,
                    'status' => 'SIN_ENVIO',
                    'response' => null,
                ];

                continue;
            }

            $url = $this->ageticBaseUrl()."/consulta/{$venta->codigoSeguimiento}";
            $response = $this->ageticClient()->get($url);
            $body = $response->json();

            if ($response->successful() && is_array($body)) {
                $this->sufeValidator->validateConsultaFacturaResponse($body);
            }

            $results[] = [
                'venta_id' => $venta->id,
                'codigoSeguimiento' => $venta->codigoSeguimiento,
                'status' => $response->successful() ? 'CONSULTADO' : 'ERROR',
                'response' => $body,
            ];
        }

        return response()->json([
            'message' => 'Consulta de ventas completada.',
            'detalle' => $results,
        ]);
    }

    public function anulacionGuardStatus(Request $request)
    {
        $user = Auth::guard('api')->user() ?? $request->user();
        $guard = $this->buildAnulacionGuardStatus($user);
        Log::info('VentaController anulacionGuardStatus', [
            'user_id' => $user->id ?? null,
            'user_email' => $user->email ?? null,
            'guard' => $guard,
        ]);

        return response()->json([
            'ok' => true,
            'guard' => $guard,
        ]);
    }

    public function autorizarAnulacion(Request $request)
    {
        $currentUser = Auth::guard('api')->user() ?? $request->user();
        Log::info('VentaController autorizarAnulacion start', [
            'current_user_id' => $currentUser->id ?? null,
            'current_user_email' => $currentUser->email ?? null,
            'payload' => $request->except(['supervisor_password']),
        ]);
        if (! $currentUser) {
            return response()->json([
                'message' => 'No se pudo identificar al usuario autenticado.',
            ], 401);
        }

        $validated = $request->validate([
            'supervisor_email' => ['required', 'email', 'max:120'],
            'supervisor_password' => ['required', 'string', 'max:255'],
            'duracion_minutos' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        $supervisor = \App\Models\Usuario::query()
            ->whereRaw('lower(email) = ?', [strtolower((string) $validated['supervisor_email'])])
            ->where('estado', 1)
            ->first();
        Log::info('VentaController autorizarAnulacion supervisor lookup', [
            'current_user_id' => $currentUser->id ?? null,
            'supervisor_found' => (bool) $supervisor,
            'supervisor_id' => $supervisor->id ?? null,
            'supervisor_email' => $supervisor->email ?? null,
            'supervisor_roles' => $supervisor && method_exists($supervisor, 'roleSlugs') ? $supervisor->roleSlugs() : [],
            'supervisor_permissions' => $supervisor && method_exists($supervisor, 'permissions') ? $supervisor->permissions() : [],
        ]);

        if (! $supervisor || ! Hash::check((string) $validated['supervisor_password'], (string) $supervisor->password)) {
            Log::warning('VentaController autorizarAnulacion invalid supervisor credentials', [
                'current_user_id' => $currentUser->id ?? null,
                'supervisor_email' => $validated['supervisor_email'] ?? null,
                'supervisor_found' => (bool) $supervisor,
            ]);

            return response()->json([
                'message' => 'Credenciales de supervisor invÃƒÆ’Ã‚Â¡lidas.',
                'code' => 'ANULACION_SUPERVISOR_INVALIDO',
            ], 422);
        }

        if (! $this->isAnulacionSupervisor($supervisor)) {
            Log::warning('VentaController autorizarAnulacion supervisor without permission', [
                'current_user_id' => $currentUser->id ?? null,
                'supervisor_id' => $supervisor->id ?? null,
                'supervisor_email' => $supervisor->email ?? null,
                'supervisor_roles' => method_exists($supervisor, 'roleSlugs') ? $supervisor->roleSlugs() : [],
                'supervisor_permissions' => method_exists($supervisor, 'permissions') ? $supervisor->permissions() : [],
            ]);

            return response()->json([
                'message' => 'El usuario supervisor no tiene permisos para autorizar anulaciones.',
                'code' => 'ANULACION_SUPERVISOR_SIN_PERMISO',
            ], 403);
        }

        $duracion = (int) ($validated['duracion_minutos'] ?? 15);
        $expiresAt = now()->addMinutes($duracion);

        Cache::put($this->anulacionUserUnlockCacheKey((int) $currentUser->id), [
            'authorized_by_user_id' => (int) $supervisor->id,
            'authorized_by_email' => (string) $supervisor->email,
            'authorized_for_user_id' => (int) $currentUser->id,
            'expires_at' => $expiresAt->toIso8601String(),
            'created_at' => now()->toIso8601String(),
        ], $expiresAt);
        Log::info('VentaController autorizarAnulacion success', [
            'current_user_id' => $currentUser->id ?? null,
            'current_user_email' => $currentUser->email ?? null,
            'supervisor_id' => $supervisor->id ?? null,
            'supervisor_email' => $supervisor->email ?? null,
            'expires_at' => $expiresAt->toIso8601String(),
            'guard' => $this->buildAnulacionGuardStatus($currentUser),
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Autorizacion temporal de anulacion concedida.',
            'guard' => $this->buildAnulacionGuardStatus($currentUser),
        ]);
    }

    public function revocarAutorizacionAnulacion(Request $request)
    {
        $user = Auth::guard('api')->user() ?? $request->user();
        if (! $user) {
            return response()->json([
                'message' => 'No se pudo identificar al usuario autenticado.',
            ], 401);
        }

        Cache::forget($this->anulacionUserUnlockCacheKey((int) $user->id));

        return response()->json([
            'ok' => true,
            'message' => 'Autorizacion temporal revocada.',
            'guard' => $this->buildAnulacionGuardStatus($user),
        ]);
    }

    public function toggleAnulacionGuard(Request $request)
    {
        $user = Auth::guard('api')->user() ?? $request->user();
        if (! $user) {
            return response()->json([
                'message' => 'No se pudo identificar al usuario autenticado.',
            ], 401);
        }

        if (! $this->isAnulacionSupervisor($user)) {
            return response()->json([
                'message' => 'Solo un rol superior puede habilitar o deshabilitar anulaciones globales.',
                'code' => 'ANULACION_TOGGLE_SIN_PERMISO',
            ], 403);
        }

        $validated = $request->validate([
            'habilitado' => ['required', 'boolean'],
            'duracion_minutos' => ['nullable', 'integer', 'min:1', 'max:480'],
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);

        if (! (bool) $validated['habilitado']) {
            Cache::forget($this->anulacionGlobalToggleCacheKey());

            return response()->json([
                'ok' => true,
                'message' => 'Anulacion global deshabilitada.',
                'guard' => $this->buildAnulacionGuardStatus($user),
            ]);
        }

        $duracion = (int) ($validated['duracion_minutos'] ?? 30);
        $expiresAt = now()->addMinutes($duracion);

        Cache::put($this->anulacionGlobalToggleCacheKey(), [
            'enabled' => true,
            'enabled_by_user_id' => (int) $user->id,
            'enabled_by_email' => (string) ($user->email ?? ''),
            'motivo' => trim((string) ($validated['motivo'] ?? '')),
            'expires_at' => $expiresAt->toIso8601String(),
            'created_at' => now()->toIso8601String(),
        ], $expiresAt);

        return response()->json([
            'ok' => true,
            'message' => 'Anulacion global habilitada temporalmente.',
            'guard' => $this->buildAnulacionGuardStatus($user),
        ]);
    }

    // =========================
    //  Anular factura
    // =========================
    public function anularFactura(Request $request, $cuf)
    {
        $currentUser = Auth::guard('api')->user() ?? $request->user();
        $guard = $this->buildAnulacionGuardStatus($currentUser);
        Log::info('VentaController anularFactura start', [
            'cuf' => (string) $cuf,
            'user_id' => $currentUser->id ?? null,
            'user_email' => $currentUser->email ?? null,
            'guard' => $guard,
            'payload_raw' => $request->all(),
        ]);

        if (($guard['allowed'] ?? false) !== true) {
            Log::warning('VentaController anularFactura blocked by guard', [
                'cuf' => (string) $cuf,
                'user_id' => $currentUser->id ?? null,
                'guard' => $guard,
            ]);
            Log::warning('ANULACION_FLOW_RESULT', [
                'layer' => 'VentaController',
                'cuf' => (string) $cuf,
                'user_id' => $currentUser->id ?? null,
                'user_email' => $currentUser->email ?? null,
                'guard_allowed' => (bool) ($guard['allowed'] ?? false),
                'guard_allowed_by' => (string) ($guard['allowed_by'] ?? 'NONE'),
                'guard_is_supervisor' => (bool) ($guard['is_supervisor'] ?? false),
                'status_code' => 423,
                'ok' => false,
                'estado' => 'RECHAZADA',
                'estado_puente' => 'ANULACION_REQUIERE_AUTORIZACION',
                'razon' => 'Anulacion bloqueada. Requiere autorizacion de rol superior o habilitacion global de administrador.',
            ]);

            return response()->json([
                'message' => 'Anulacion bloqueada. Requiere autorizacion de rol superior o habilitacion global de administrador.',
                'code' => 'ANULACION_REQUIERE_AUTORIZACION',
                'guard' => $guard,
            ], 423);
        }

        $requestData = $this->sufeValidator->validateAnulacionPayload($request->all());
        $respaldoData = $this->storeAnulacionRespaldo($request, (string) $cuf);
        $auditData = array_merge(
            $this->buildAnulacionAuditData($currentUser, $guard, $requestData),
            $respaldoData
        );
        Log::info('VentaController anularFactura delegating to FacturaVentaApiController', [
            'cuf' => (string) $cuf,
            'payload' => $requestData,
            'has_respaldo' => ! empty($respaldoData),
            'respaldo_nombre' => $respaldoData['anulacion_respaldo_nombre'] ?? null,
            'guard' => $guard,
        ]);

        try {
            $delegatedResponse = app(FacturaVentaApiController::class)->anular($request, (string) $cuf);
            $statusCode = method_exists($delegatedResponse, 'getStatusCode') ? $delegatedResponse->getStatusCode() : 200;
            $body = method_exists($delegatedResponse, 'getData')
                ? $delegatedResponse->getData(true)
                : [];

            if ($statusCode < 400 && (bool) data_get($body, 'ok', true) === true) {
                $venta = Venta::query()
                    ->where('cuf', (string) $cuf)
                    ->orderByDesc('id')
                    ->first();

                $this->persistAnulacionAuditForVenta(
                    $venta,
                    $auditData,
                    (string) data_get($body, 'mensaje', ($requestData['motivo'] ?? 'Factura anulada.'))
                );

                $body['audit'] = [
                    'cuf' => (string) $cuf,
                    'motivo' => $requestData['motivo'] ?? null,
                    'tipoAnulacion' => $requestData['tipoAnulacion'] ?? null,
                    'anuladaPor' => $auditData['anulada_por_nombre'] ?? $auditData['anulada_por_email'] ?? null,
                    'anuladaAt' => ($auditData['anulada_at'] ?? null)?->toIso8601String(),
                    'autorizadaPor' => $auditData['anulacion_autorizada_por_email'] ?? null,
                    'respaldoNombre' => $auditData['anulacion_respaldo_nombre'] ?? null,
                    'respaldoMime' => $auditData['anulacion_respaldo_mime'] ?? null,
                    'respaldoSize' => $auditData['anulacion_respaldo_size'] ?? null,
                    'respaldoUrl' => $this->anulacionRespaldoUrl($auditData['anulacion_respaldo_path'] ?? null),
                    'numeroFactura' => $venta->numero_factura ?? null,
                    'codigoOrden' => $venta->codigoOrden ?? null,
                    'estadoFinal' => $venta->estado_sufe ?? null,
                ];

                Log::info('VentaController anularFactura success with audit', [
                    'cuf' => (string) $cuf,
                    'status_code' => $statusCode,
                    'venta_id' => $venta->id ?? null,
                    'estado_final' => $venta->estado_sufe ?? null,
                    'audit' => $body['audit'],
                ]);
            } else {
                Log::warning('VentaController anularFactura non-success response', [
                    'cuf' => (string) $cuf,
                    'status_code' => $statusCode,
                    'body' => $body,
                ]);
            }

            Log::info('ANULACION_FLOW_RESULT', [
                'layer' => 'VentaController',
                'cuf' => (string) $cuf,
                'user_id' => $currentUser->id ?? null,
                'user_email' => $currentUser->email ?? null,
                'guard_allowed' => (bool) ($guard['allowed'] ?? false),
                'guard_allowed_by' => (string) ($guard['allowed_by'] ?? 'NONE'),
                'guard_is_supervisor' => (bool) ($guard['is_supervisor'] ?? false),
                'status_code' => $statusCode,
                'ok' => (bool) data_get($body, 'ok', false),
                'estado' => data_get($body, 'estado'),
                'estado_puente' => data_get($body, 'estadoPuente'),
                'razon' => data_get($body, 'razon', data_get($body, 'message')),
                'mensaje' => data_get($body, 'mensaje', data_get($body, 'message')),
            ]);

            return response()->json($body, $statusCode);
        } catch (\Throwable $delegationError) {
            Log::error('VentaController delegated anulacion failed', [
                'cuf' => (string) $cuf,
                'user_id' => $currentUser->id ?? null,
                'message' => $delegationError->getMessage(),
                'trace' => $delegationError->getTraceAsString(),
            ]);
            Log::error('ANULACION_FLOW_RESULT', [
                'layer' => 'VentaController',
                'cuf' => (string) $cuf,
                'user_id' => $currentUser->id ?? null,
                'user_email' => $currentUser->email ?? null,
                'guard_allowed' => (bool) ($guard['allowed'] ?? false),
                'guard_allowed_by' => (string) ($guard['allowed_by'] ?? 'NONE'),
                'guard_is_supervisor' => (bool) ($guard['is_supervisor'] ?? false),
                'status_code' => 500,
                'ok' => false,
                'estado' => 'ERROR',
                'estado_puente' => 'EXCEPCION_DELEGACION',
                'razon' => $delegationError->getMessage(),
            ]);
            throw $delegationError;
        }
    }

    private function buildAnulacionGuardStatus($user): array
    {
        $isSupervisor = $this->isAnulacionSupervisor($user);
        $hasAnnulPermission = $user && method_exists($user, 'hasPermission')
            ? $user->hasPermission('ventas.void')
            : false;
        $global = $this->globalAnulacionToggleData();
        $globalEnabled = is_array($global) && ($global['enabled'] ?? false) === true;

        $unlock = null;
        $unlockEnabled = false;
        if ($user && isset($user->id)) {
            $unlock = Cache::get($this->anulacionUserUnlockCacheKey((int) $user->id));
            $unlockEnabled = is_array($unlock);
        }

        return [
            'requires_authorization' => true,
            'allowed' => $isSupervisor || $hasAnnulPermission || $globalEnabled || $unlockEnabled,
            'allowed_by' => $isSupervisor
                ? 'ROL_SUPERIOR'
                : ($hasAnnulPermission
                    ? 'PERMISO_VENTAS_VOID'
                    : ($globalEnabled ? 'GLOBAL_SWITCH' : ($unlockEnabled ? 'SUPERVISOR_UNLOCK' : 'NONE'))),
            'is_supervisor' => $isSupervisor,
            'has_annul_permission' => $hasAnnulPermission,
            'global_enabled' => $globalEnabled,
            'global' => $globalEnabled ? $global : null,
            'user_unlock_enabled' => $unlockEnabled,
            'user_unlock' => $unlockEnabled ? $unlock : null,
        ];
    }

    private function globalAnulacionToggleData(): ?array
    {
        $data = Cache::get($this->anulacionGlobalToggleCacheKey());

        return is_array($data) ? $data : null;
    }

    private function anulacionGlobalToggleCacheKey(): string
    {
        return 'ventas:anulacion:global-toggle';
    }

    private function anulacionUserUnlockCacheKey(int $userId): string
    {
        return "ventas:anulacion:user-unlock:{$userId}";
    }

    private function isAnulacionSupervisor($user): bool
    {
        if (! $user) {
            Log::info('VentaController isAnulacionSupervisor evaluated', [
                'user_id' => null,
                'user_email' => null,
                'roles' => [],
                'permissions' => [],
                'has_higher_role' => false,
                'has_higher_permission' => false,
                'result' => false,
            ]);

            return false;
        }

        $roles = method_exists($user, 'roleSlugs') ? $user->roleSlugs() : [];
        $permissions = method_exists($user, 'permissions') ? $user->permissions() : [];
        $hasHigherRole = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('administrador') || $user->hasRole('supervisor'));
        $hasHigherPermission = method_exists($user, 'hasPermission') && (
            $user->hasPermission('rbac.manage')
            || $user->hasPermission('usuarios.manage')
            || $user->hasPermission('ventas.manage')
        );
        $result = $hasHigherRole || $hasHigherPermission;

        Log::info('VentaController isAnulacionSupervisor evaluated', [
            'user_id' => $user->id ?? null,
            'user_email' => $user->email ?? null,
            'roles' => $roles,
            'permissions' => $permissions,
            'has_higher_role' => $hasHigherRole,
            'has_higher_permission' => $hasHigherPermission,
            'result' => $result,
        ]);

        return $result;
    }
}
