<p style="margin:0 0 5px;font-family:Arial,sans-serif;font-size:11px;line-height:1.2;">Hola {{ $clienteNombre }},</p>

<p style="margin:0 0 5px;font-family:Arial,sans-serif;font-size:10px;line-height:1.2;">Te enviamos el detalle de los documentos pendientes de pago de tu cuenta corriente.</p>

<ul style="margin:3px 0 7px;padding-left:16px;font-family:Arial,sans-serif;font-size:9px;line-height:1.2;">
    <li>Empresa: {{ $empresaNombre }}</li>
    @if($clienteCuit)
        <li>CUIT: {{ $clienteCuit }}</li>
    @endif
    <li>Fecha: {{ $fechaEmision }}</li>
</ul>

@if(count($documentos))
    <table style="width:100%;border-collapse:collapse;table-layout:auto;font-family:Arial,sans-serif;font-size:9px;line-height:1.1;">
        <thead>
            <tr>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:left;">Documento</th>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:left;">Fecha</th>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;">Total</th>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;">Pendiente / crédito</th>
            </tr>
        </thead>
        <tbody>
            @foreach($documentos as $documento)
                <tr>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;">{{ $documento['tipo'] }} {{ $documento['numero'] }}</td>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;white-space:nowrap;">{{ $documento['fecha'] ? \Carbon\Carbon::parse($documento['fecha'])->format('d/m/Y') : '-' }}</td>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;white-space:nowrap;">{{ $documento['moneda'] }} {{ number_format($documento['total'], 2, ',', '.') }}</td>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;white-space:nowrap;">{{ $documento['moneda'] }} {{ number_format($documento['pendiente'], 2, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3 style="margin:8px 0 4px;font-family:Arial,sans-serif;font-size:10px;line-height:1.15;">Totales por moneda</h3>
    <table style="width:100%;border-collapse:collapse;table-layout:auto;font-family:Arial,sans-serif;font-size:9px;line-height:1.1;">
        <thead>
            <tr>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:left;">Moneda</th>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;">Documentos a pagar</th>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;">Créditos disponibles</th>
                <th style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;">Saldo neto</th>
            </tr>
        </thead>
        <tbody>
            @foreach($totales as $total)
                <tr>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;">{{ $total['moneda'] }}</td>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;white-space:nowrap;">{{ number_format($total['a_pagar'], 2, ',', '.') }}</td>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;white-space:nowrap;">{{ number_format($total['creditos'], 2, ',', '.') }}</td>
                    <td style="border:1px solid #d1d5db;padding:3px 4px;text-align:right;white-space:nowrap;font-weight:bold;">{{ number_format($total['saldo_neto'], 2, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@else
    <p>No hay documentos pendientes de pago.</p>
@endif

<p style="margin:7px 0 0;font-family:Arial,sans-serif;font-size:10px;line-height:1.2;">Por favor, <strong>NO RESPONDER a este mail</strong>.</p>
<p style="margin:7px 0 0;font-family:Arial,sans-serif;font-size:10px;line-height:1.2;">Saludos,<br>{{ $empresaNombre }}</p>
