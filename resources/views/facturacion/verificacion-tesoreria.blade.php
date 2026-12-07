<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Verificación de reporte · SAFE</title>
  <style>
    :root { color-scheme: light; --navy:#17345f; --teal:#087f83; --muted:#65758b; --line:#dce5ef; --surface:#f4f7fb; }
    * { box-sizing:border-box; }
    body { margin:0; background:var(--surface); color:#20334d; font:14px/1.5 Arial, sans-serif; }
    header { background:#fff; border-bottom:1px solid var(--line); padding:22px max(24px,calc((100vw - 1180px)/2)); }
    header strong { color:var(--navy); font-size:18px; }
    main { max-width:1180px; margin:28px auto; padding:0 18px 40px; }
    .card { background:#fff; border:1px solid var(--line); border-radius:16px; padding:22px; box-shadow:0 12px 30px rgba(28,53,88,.06); margin-bottom:18px; }
    h1,h2 { color:var(--navy); margin:0; } h1 { font-size:25px; } h2 { font-size:16px; }
    .sub { color:var(--muted); margin:5px 0 0; }
    .status { display:inline-flex; align-items:center; border-radius:999px; padding:7px 11px; font-weight:700; background:{{ $integridadValida ? '#e6f7ee' : '#feeeee' }}; color:{{ $integridadValida ? '#087443' : '#a32222' }}; }
    .top { display:flex; justify-content:space-between; align-items:flex-start; gap:18px; }
    .meta { margin-top:18px; display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; }
    .meta div,.metric { border:1px solid var(--line); border-radius:12px; background:#f8fafc; padding:12px; }
    .meta span,.metric span { display:block; color:var(--muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; }
    .meta strong,.metric strong { display:block; margin-top:5px; color:var(--navy); }
    .metrics { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; margin-top:16px; }
    .metric strong { font-size:19px; }
    .hash { overflow-wrap:anywhere; font:11px/1.6 Consolas,monospace; color:#52647d; }
    .table-wrap { overflow:auto; margin-top:14px; }
    table { border-collapse:collapse; min-width:1050px; width:100%; font-size:12px; }
    th { text-align:left; padding:10px 9px; color:#536782; background:#f4f7fb; border-bottom:1px solid var(--line); }
    td { padding:10px 9px; border-bottom:1px solid #e9eef4; vertical-align:top; }
    .money { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .pill { display:inline-block; padding:3px 8px; border-radius:999px; background:#edf2f8; color:#435671; font-size:11px; font-weight:bold; white-space:nowrap; }
    .pill-paid { background:#e6f7ee; color:#087443; } .pill-late { background:#fff1e8; color:#a54708; }
    .footnote { color:var(--muted); font-size:12px; }
    a { color:var(--teal); font-weight:700; text-decoration:none; }
    @media(max-width:700px) { .meta,.metrics { grid-template-columns:repeat(2,minmax(0,1fr)); } .top { display:block; } .status { margin-top:14px; } }
    @media print { body { background:#fff; } header { padding:12px 0; } main { max-width:none; margin:12px 0; padding:0; } .card { box-shadow:none; break-inside:avoid; padding:14px; } .table-wrap { overflow:visible; } table { min-width:0; font-size:9px; } th,td { padding:5px 4px; } a { display:none; } }
  </style>
</head>
<body>
  <header><strong>SAFE · Correos de Bolivia</strong></header>
  <main>
    @php
      $periodoDesde = data_get($snapshot, 'periodo.desde');
      $periodoHasta = data_get($snapshot, 'periodo.hasta');
      $periodoTexto = ($periodoDesde ? Illuminate\Support\Carbon::parse($periodoDesde)->format('d/m/Y') : 'Inicio de historial')
        .' al '.($periodoHasta ? Illuminate\Support\Carbon::parse($periodoHasta)->format('d/m/Y') : 'sin límite');
    @endphp
    <section class="card">
      <div class="top">
        <div>
          <h1>Verificación de reporte de Tesorería</h1>
          <p class="sub">Corte {{ $codigo }} · Período {{ $periodoTexto }}</p>
        </div>
        <span class="status">{{ $integridadValida ? 'Corte íntegro en SAFE' : 'No se pudo validar el corte' }}</span>
      </div>
      <div class="meta">
        <div><span>Generado por</span><strong>{{ $snapshot['generadoPor'] ?? 'Usuario SAFE' }}</strong></div>
        <div><span>Fecha de emisión</span><strong>{{ Illuminate\Support\Carbon::parse($snapshot['generadoAt'] ?? now())->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</strong></div>
        <div><span>Filtros aplicados</span><strong>{{ $snapshot['filtros']['tipoServicio'] ?? 'TODOS' }} · {{ $snapshot['filtros']['estadoCobro'] ?? 'TODOS' }}{{ !empty($snapshot['filtros']['buscar']) ? ' · '.($snapshot['filtros']['buscar']) : '' }}</strong></div>
      </div>
      <p class="footnote" style="margin:14px 0 4px">Huella SHA-256 del corte guardado en SAFE</p>
      <div class="hash">{{ $snapshotHash }}</div>
    </section>

    @if($integridadValida)
      @php($resumen = $snapshot['resumen'] ?? [])
      <section class="card">
        <h2>Resumen confirmado</h2>
        <div class="metrics">
          <div class="metric"><span>Facturas / clientes</span><strong>{{ number_format((int)($resumen['facturas'] ?? 0), 0, ',', '.') }} / {{ number_format((int)($resumen['clientes'] ?? 0), 0, ',', '.') }}</strong></div>
          <div class="metric"><span>Total facturado</span><strong>Bs {{ number_format((float)($resumen['totalFacturado'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Multas descontadas</span><strong>Bs {{ number_format((float)($resumen['totalMultas'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Retención calculada</span><strong>Bs {{ number_format((float)($resumen['retencionCalculada'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Garantía acumulada · cobradas</span><strong>Bs {{ number_format((float)($resumen['garantiaAcumulada'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Neto a cobrar</span><strong>Bs {{ number_format((float)($resumen['netoACobrar'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Total pagado</span><strong>Bs {{ number_format((float)($resumen['totalPagado'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Saldo pendiente</span><strong>Bs {{ number_format((float)($resumen['saldoPendiente'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Saldo vencido · {{ (int)($resumen['cantidadVencidas'] ?? 0) }} facturas</span><strong>Bs {{ number_format((float)($resumen['saldoVencido'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Facturas sin nota · {{ (int)($resumen['facturasSinNota'] ?? 0) }}</span><strong>Saldo pendiente Bs {{ number_format((float)($resumen['saldoSinNota'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Facturas para revisar · {{ (int)($resumen['facturasParaRevisar'] ?? 0) }}</span><strong>Bs {{ number_format((float)($resumen['saldoParaRevisar'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Facturas con notas que difieren</span><strong>{{ number_format((int)($resumen['facturasConNotasDiferentes'] ?? 0), 0, ',', '.') }}</strong></div>
          <div class="metric"><span>Neto guardado distinto al cálculo · {{ number_format((int)($resumen['facturasConCalculoDiferente'] ?? 0), 0, ',', '.') }} facturas</span><strong>Diferencia absoluta Bs {{ number_format((float)($resumen['diferenciaNetoGuardado'] ?? 0), 2, ',', '.') }}</strong></div>
          <div class="metric"><span>Facturas con nota sin importe</span><strong>{{ number_format((int)($resumen['facturasConNotaSinImporte'] ?? 0), 0, ',', '.') }}</strong></div>
          <div class="metric"><span>Facturas con nota sin respaldo · {{ (int)($resumen['facturasSinRespaldo'] ?? 0) }}</span><strong>Saldo pendiente Bs {{ number_format((float)($resumen['saldoSinRespaldo'] ?? 0), 2, ',', '.') }}</strong></div>
        </div>
      </section>

      <section class="card">
        <h2>Antigüedad de la cartera</h2>
        <p class="sub">Se usa la fecha límite más antigua de las notas de cada factura para clasificar su saldo pendiente. Los pagos se registran a nivel de factura y no se asignan automáticamente a una nota específica. La cartera sin nota o vencimiento queda separada.</p>
        <div class="table-wrap">
          <table style="min-width:560px;max-width:850px">
            <thead><tr><th>Tramo</th><th>Facturas</th><th class="money">Saldo pendiente (Bs)</th></tr></thead>
            <tbody>
              @foreach(($resumen['tramosAntiguedad'] ?? []) as $tramo)
                <tr><td>{{ $tramo['etiqueta'] ?? '—' }}</td><td>{{ number_format((int)($tramo['facturas'] ?? 0), 0, ',', '.') }}</td><td class="money"><strong>{{ number_format((float)($tramo['saldo'] ?? 0), 2, ',', '.') }}</strong></td></tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </section>

      <section class="card">
        <h2>Resumen por cliente</h2>
        <p class="sub">Ordenado por saldo vencido. Cada empresa muestra su total y debajo el desglose por NIT y unidad; no sumes ambos niveles entre sí.</p>
        <div class="table-wrap">
          <table style="min-width:1600px">
            <thead><tr><th>Cliente / subcuenta</th><th>Facturas</th><th class="money">Facturado</th><th class="money">Multas</th><th class="money">Retención calc. / garantía cobrada</th><th class="money">Pagado</th><th class="money">Saldo</th><th class="money">Vencido</th><th class="money">Por vencer</th><th class="money">1–30 d</th><th class="money">31–60 d</th><th class="money">61–90 d</th><th class="money">&gt;90 d</th><th class="money">Sin fecha</th><th class="money">Sin nota · n/Bs</th><th class="money">Sin respaldo · n/Bs</th><th class="money">Notas difieren · n</th><th class="money">Cobro inconsistente · n</th><th class="money">Neto difiere · n/Bs (abs.)</th></tr></thead>
            <tbody>
              @forelse(($snapshot['clientes'] ?? []) as $cliente)
                <tr style="background:#edf3fa"><td><strong>{{ $cliente['razonSocial'] ?? 'Sin razón social' }}</strong><br><span class="footnote">{{ count($cliente['subgrupos'] ?? []) }} subcuenta(s)</span></td><td><strong>{{ number_format((int)($cliente['facturas'] ?? 0), 0, ',', '.') }}</strong></td><td class="money">{{ number_format((float)($cliente['totalFacturado'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['totalMultas'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['retencionCalculada'] ?? 0), 2, ',', '.') }} / {{ number_format((float)($cliente['garantiaAcumulada'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['totalPagado'] ?? 0), 2, ',', '.') }}</td><td class="money"><strong>{{ number_format((float)($cliente['saldoPendiente'] ?? 0), 2, ',', '.') }}</strong></td><td class="money">{{ number_format((float)($cliente['saldoVencido'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['porVencerSaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['vencido1a30Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['vencido31a60Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['vencido61a90Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['vencidoMas90Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($cliente['sinFechaSaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((int)($cliente['sinNota'] ?? 0), 0, ',', '.') }} / {{ number_format((float)($cliente['sinNotaSaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((int)($cliente['facturasSinRespaldo'] ?? 0), 0, ',', '.') }} / {{ number_format((float)($cliente['saldoSinRespaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((int)($cliente['facturasConNotasDiferentes'] ?? 0), 0, ',', '.') }}</td><td class="money">{{ number_format((int)($cliente['inconsistenciasCobro'] ?? 0), 0, ',', '.') }}</td><td class="money">{{ number_format((int)($cliente['facturasConCalculoDiferente'] ?? 0), 0, ',', '.') }} / {{ number_format((float)($cliente['diferenciaNetoGuardado'] ?? 0), 2, ',', '.') }}</td></tr>
                @foreach(($cliente['subgrupos'] ?? []) as $subgrupo)
                  <tr><td>↳ NIT {{ $subgrupo['nit'] ?? 'Sin NIT' }}<br><span class="footnote">{{ $subgrupo['unidadCliente'] ?? 'Sin unidad asignada' }}</span></td><td>{{ number_format((int)($subgrupo['facturas'] ?? 0), 0, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['totalFacturado'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['totalMultas'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['retencionCalculada'] ?? 0), 2, ',', '.') }} / {{ number_format((float)($subgrupo['garantiaAcumulada'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['totalPagado'] ?? 0), 2, ',', '.') }}</td><td class="money"><strong>{{ number_format((float)($subgrupo['saldoPendiente'] ?? 0), 2, ',', '.') }}</strong></td><td class="money">{{ number_format((float)($subgrupo['saldoVencido'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['porVencerSaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['vencido1a30Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['vencido31a60Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['vencido61a90Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['vencidoMas90Saldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((float)($subgrupo['sinFechaSaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((int)($subgrupo['sinNota'] ?? 0), 0, ',', '.') }} / {{ number_format((float)($subgrupo['sinNotaSaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((int)($subgrupo['facturasSinRespaldo'] ?? 0), 0, ',', '.') }} / {{ number_format((float)($subgrupo['saldoSinRespaldo'] ?? 0), 2, ',', '.') }}</td><td class="money">{{ number_format((int)($subgrupo['facturasConNotasDiferentes'] ?? 0), 0, ',', '.') }}</td><td class="money">{{ number_format((int)($subgrupo['inconsistenciasCobro'] ?? 0), 0, ',', '.') }}</td><td class="money">{{ number_format((int)($subgrupo['facturasConCalculoDiferente'] ?? 0), 0, ',', '.') }} / {{ number_format((float)($subgrupo['diferenciaNetoGuardado'] ?? 0), 2, ',', '.') }}</td></tr>
                @endforeach
              @empty
                <tr><td colspan="19" style="text-align:center;padding:24px">No hay clientes en el corte.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </section>

      <section class="card">
        <h2>Detalle de facturas y cobranzas</h2>
        <p class="sub">El importe conciliado de notas es la suma de todas las notas activas de la factura y se compara con el total facturado. El detalle conserva cada número, fecha, vencimiento, respaldo, pago e imputación.</p>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Fecha</th><th>Factura</th><th>Cliente / NIT</th><th>Servicio</th><th>Total factura</th><th>Multa</th><th>Retención</th><th>Neto calculado / registrado</th><th>Pagado</th><th>Saldo</th><th>Vence</th><th>Estado</th><th>Notas / pagos</th></tr></thead>
            <tbody>
              @forelse(($snapshot['facturas'] ?? []) as $factura)
                <tr>
                  <td>{{ !empty($factura['fechaFactura']) ? Illuminate\Support\Carbon::parse($factura['fechaFactura'])->format('d/m/Y') : '—' }}</td>
                  <td><strong>{{ $factura['numeroFactura'] ?? '—' }}</strong>@if(!empty($factura['cuf']))<br><span class="footnote">CUF {{ $factura['cuf'] }}</span>@endif</td>
                  <td>{{ $factura['razonSocial'] ?? '—' }}<br><span class="footnote">NIT {{ $factura['nit'] ?? '—' }}</span></td>
                  <td>{{ implode(' / ', $factura['tiposServicio'] ?? []) }}</td>
                  <td class="money">{{ number_format((float)($factura['totalFactura'] ?? 0), 2, ',', '.') }}</td>
                  <td class="money">{{ number_format((float)($factura['multa'] ?? 0), 2, ',', '.') }}</td>
                  <td class="money">{{ number_format((float)($factura['retencionPorcentaje'] ?? 0), 2, ',', '.') }}% · {{ number_format((float)($factura['retencion'] ?? 0), 2, ',', '.') }}</td>
                  <td class="money">Calc. {{ number_format((float)($factura['netoCalculado'] ?? 0), 2, ',', '.') }}<br>Guardado {{ number_format((float)($factura['netoACobrar'] ?? 0), 2, ',', '.') }} @if(!empty($factura['calculoDifiere']))<br><span class="footnote">REVISAR DIFERENCIA</span>@endif</td>
                  <td class="money">{{ number_format((float)($factura['pagado'] ?? 0), 2, ',', '.') }}</td>
                  <td class="money"><strong>{{ number_format((float)($factura['saldoPendiente'] ?? 0), 2, ',', '.') }}</strong></td>
                  <td>{{ !empty($factura['fechaVencimiento']) ? Illuminate\Support\Carbon::parse($factura['fechaVencimiento'])->format('d/m/Y') : '—' }}</td>
                  <td><span class="pill {{ ($factura['estadoReporte'] ?? '') === 'COBRADO' ? 'pill-paid' : ((($factura['estadoReporte'] ?? '') === 'VENCIDO') ? 'pill-late' : '') }}">{{ ($factura['estadoReporte'] ?? 'PENDIENTE') === 'VENCIDO' ? 'VENCIDO' : ($factura['estadoCobro'] ?? 'PENDIENTE') }}</span>@if(($factura['estadoReporte'] ?? '') === 'VENCIDO' && ($factura['estadoCobro'] ?? '') === 'INCONSISTENTE')<br><span class="footnote">Cobro: INCONSISTENTE</span>@endif<br><span class="footnote">Fiscal: {{ $factura['estadoFiscal'] ?? '—' }}</span></td>
                  <td>
                    @foreach(($factura['notas'] ?? []) as $nota)
                      <div>Nota {{ $nota['numero'] ?? '—' }} · {{ !empty($nota['fecha']) ? Illuminate\Support\Carbon::parse($nota['fecha'])->format('d/m/Y') : '—' }} · vence {{ !empty($nota['fechaLimitePago']) ? Illuminate\Support\Carbon::parse($nota['fechaLimitePago'])->format('d/m/Y') : '—' }} · @if(is_null($nota['importe'] ?? null)) sin importe @else {{ number_format((float)$nota['importe'], 2, ',', '.') }} Bs @endif @if(!empty($nota['documentos']))<br><span class="footnote">Respaldo: {{ implode(', ', $nota['documentos']) }}</span>@else<br><span class="footnote">SIN RESPALDO</span>@endif</div>
                    @endforeach
                    @if(!empty($factura['notas']))
                      <div><strong>Total de notas:</strong> @if(is_null($factura['diferenciaNotasFactura'] ?? null)) sin todos los importes para comparar @else Bs {{ number_format((float)($factura['importeNotasTotal'] ?? 0), 2, ',', '.') }} · @if(!empty($factura['notasCoincidenFactura'])) coincide con la factura @else diferencia Bs {{ number_format(abs((float)$factura['diferenciaNotasFactura']), 2, ',', '.') }} frente a la factura @endif @endif</div>
                    @endif
                    @if((float)($factura['multa'] ?? 0) > 0)
                      <div>Multa @if(!empty($factura['multaDetalle']['numero'])) N.º {{ $factura['multaDetalle']['numero'] }} @endif · Bs {{ number_format((float)$factura['multa'], 2, ',', '.') }} @if(!empty($factura['multaDetalle']['fecha'])) · {{ Illuminate\Support\Carbon::parse($factura['multaDetalle']['fecha'])->format('d/m/Y') }} @endif @if(!empty($factura['multaDetalle']['documento']))<br><span class="footnote">Respaldo: {{ $factura['multaDetalle']['documento'] }}</span>@endif</div>
                    @endif
                    @foreach(($factura['observaciones'] ?? []) as $observacion)
                      <div class="footnote">
                        @if($observacion === 'SIN_NOTA') ALERTA: factura sin nota de cobranza
                        @elseif($observacion === 'SIN_RESPALDO_DOCUMENTAL') ALERTA: nota sin respaldo documental
                        @elseif($observacion === 'NOTA_SIN_IMPORTE') ALERTA: nota sin importe declarado
                        @elseif($observacion === 'NOTA_DIFIERE_DE_FACTURA') ALERTA: importe acumulado de notas no coincide con el importe de la factura
                        @elseif($observacion === 'CALCULO_DIFIERE') ALERTA: neto guardado no coincide con factura menos multa y retención
                        @elseif($observacion === 'INCONSISTENCIA_DE_COBRO') ALERTA: el estado del cobro no coincide con los pagos
                        @endif
                      </div>
                    @endforeach
                    @foreach(($factura['pagos'] ?? []) as $pago)
                      <div>Pago {{ $pago['numero'] ?? '—' }} · {{ !empty($pago['fecha']) ? Illuminate\Support\Carbon::parse($pago['fecha'])->format('d/m/Y') : '—' }} · {{ number_format((float)($pago['importe'] ?? 0), 2, ',', '.') }} Bs @if(!empty($pago['registradoAt']))· registrado {{ $pago['registradoAt'] }}@endif @if(!empty($pago['registradoPorNombre']))· por {{ $pago['registradoPorNombre'] }}@endif @if(!empty($pago['registradoPorUserId']))· usuario ID {{ $pago['registradoPorUserId'] }}@endif</div>
                    @endforeach
                    @if(!empty($factura['numeroDocumentoCobro']))<div>Imputación {{ $factura['numeroDocumentoCobro'] }} · {{ !empty($factura['fechaDocumentoCobro']) ? Illuminate\Support\Carbon::parse($factura['fechaDocumentoCobro'])->format('d/m/Y') : '—' }}</div>@endif
                    @if(empty($factura['notas']) && empty($factura['pagos']) && empty($factura['numeroDocumentoCobro']))<span class="footnote">Sin nota ni pago</span>@endif
                  </td>
                </tr>
              @empty
                <tr><td colspan="13" style="text-align:center;padding:24px">El corte no contiene facturas para los filtros seleccionados.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <p class="footnote">Este detalle reproduce el corte inmutable registrado en SAFE al emitir el reporte. Los documentos originales permanecen disponibles en el sistema con los permisos correspondientes.</p>
      </section>
    @endif
    <p><a href="{{ url('/cajero/ventas/servicios-contrato') }}">Abrir Servicios contrato y ECA en SAFE</a></p>
  </main>
</body>
</html>
