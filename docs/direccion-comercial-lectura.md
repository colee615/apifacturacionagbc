# API de lectura de Dirección Comercial

## Rutas

Ambas rutas exigen Authorization: Bearer con DIRECCION_COMERCIAL_API_TOKEN. Si no se define, se utiliza FACTURACION_BRIDGE_TOKEN. Una variable definida y vacía deniega el acceso. Utilizar HTTPS y restringir el acceso de red al consumidor autorizado.

- POST /api/direccion-comercial/consultar recibe JSON con codigos, hasta 500 guías. Devuelve resultados por código con estado verificada, sin_factura, pendiente o ambigua.
- GET /api/direccion-comercial/codigos?desde=AAAA-MM-DD&hasta=AAAA-MM-DD&cursor=0 devuelve códigos de facturas emitidas en el rango y el cursor siguiente. Se pagina por venta. Repetir hasta que siguiente sea null. El rango máximo es de 367 días.

Las consultas no llaman a la ruta antigua que sincroniza ventas. En PostgreSQL se ejecutan en transacciones de solo lectura. La API utiliza ventas, detalle_ventas, facturacion_carts y pagos QR registrados. Los pagos contractuales se consideran solo cuando hay evidencia compatible con el total. La identificación fiscal, fecha y neto requieren respaldo verificable. Los casos sin evidencia quedan nulos. Las guías repetidas o con varias facturas candidatas se marcan ambiguas.

## Evidencia fiscal histórica

Parte del histórico solo conserva el total y no el detalle fiscal. Un comando opcional consulta el servicio SEFE configurado en AGETIC_BASE_URL y AGETIC_TOKEN, verifica número, CUF, moneda e importe y guarda exclusivamente los campos necesarios en caché de archivos. No sincroniza ni modifica las ventas. Comprobar que el entorno fiscal sea el correcto y contar con autorización para las consultas externas.

    php artisan direccion-comercial:completar-fiscal --limite=20

Para ejecutarlo periódicamente, habilitar DIRECCION_COMERCIAL_FISCAL_PROGRAMAR=true y el planificador Laravel del servidor. El intervalo es de cinco minutos, con hasta 20 ventas por ejecución. DIRECCION_COMERCIAL_FISCAL_PAUSA_MS controla la pausa entre consultas externas. El cursor se conserva en archivos. Las respuestas verificadas se conservan 90 días. Un fallo deja el cursor en la venta pendiente. El proceso no garantiza recuperar facturas inexistentes o sin identidad fiscal.

DIRECCION_COMERCIAL_IVA_INCLUIDO_HASTA solo se configura si el responsable tributario confirma la fecha final del formato anterior. Sin esa fecha no se infiere el neto antiguo. En formato explícito se valida el neto y el IVA contra el total. Para varios envíos se exige una conciliación exacta de líneas. Las reglas de formatos se contrastaron con la documentación del Servicio de Impuestos Nacionales en https://siatanexo.impuestos.gob.bo/index.php/documentos-fiscales-digitales/validaciones-documentos-sector/validaciones.

## Despliegue

No se necesitan migraciones para estas rutas. Configurar el token, proteger storage y reconstruir la caché de configuración del servidor. La programación fiscal está desactivada por defecto. La aplicación no usa el limitador de la base de datos para estas rutas. Si se necesita protección adicional frente a tráfico excesivo, configurarla en el proxy del servidor.
