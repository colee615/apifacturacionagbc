<?php

return [
    'token' => env('DIRECCION_COMERCIAL_API_TOKEN', env('FACTURACION_BRIDGE_TOKEN')),
    // Solo habilitar para el formato SIAT con IVA incluido hasta esta fecha.
    'iva_incluido_hasta' => env('DIRECCION_COMERCIAL_IVA_INCLUIDO_HASTA'),
    'fiscal_schedule' => (bool) env('DIRECCION_COMERCIAL_FISCAL_PROGRAMAR', false),
    'fiscal_delay_ms' => (int) env('DIRECCION_COMERCIAL_FISCAL_PAUSA_MS', 2000),
];
