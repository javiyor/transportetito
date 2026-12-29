<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Facturación por razón social</title>
    <style>
        @page { margin: 12mm; }
        body { color: #111827; font-family: Arial, sans-serif; font-size: 10px; }
        h1 { font-size: 18px; margin: 4px 0; }
        h2 { font-size: 13px; margin: 15px 0 6px; }
        p { margin: 3px 0; }
        table { border-collapse: collapse; margin: 5px 0 12px; width: 100%; }
        th, td { border: 1px solid #cbd5e1; padding: 4px 5px; }
        th { background: #f1f5f9; font-size: 8px; text-align: left; text-transform: uppercase; }
        .right { text-align: right; white-space: nowrap; }
    </style>
</head>
<body>
    @include('partials.print-header')
    <h1>Facturación por razón social</h1>
    <p><strong>Empresa emisora:</strong> {{ $empresa->razon_social }}</p>
    <p><strong>Período:</strong> {{ $filtros['desde'] ?: 'Inicio' }} al {{ $filtros['hasta'] ?: 'Hoy' }}</p>

    <h2>Totales por moneda</h2>
    <table>
        <thead><tr><th>Moneda</th><th>Facturas (#)</th><th class="right">Importe facturas</th><th>Guías (#)</th><th class="right">Importe guías</th><th class="right">Total</th></tr></thead>
        <tbody>
            @forelse($totalesPorMoneda as $total)
                <tr>
                    <td>{{ $total['moneda'] }}</td>
                    <td>{{ $total['facturas_cantidad'] }}</td>
                    <td class="right">{{ number_format($total['facturas_total'], 2, ',', '.') }}</td>
                    <td>{{ $total['guias_cantidad'] }}</td>
                    <td class="right">{{ number_format($total['guias_total'], 2, ',', '.') }}</td>
                    <td class="right"><strong>{{ number_format($total['total'], 2, ',', '.') }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="6">Sin comprobantes en el período.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Resumen por razón social</h2>
    <table>
        <thead><tr><th>Razón social</th><th>CUIT</th><th>Moneda</th><th>Facturas (#)</th><th class="right">Facturas</th><th>Guías (#)</th><th class="right">Guías</th><th class="right">Total</th></tr></thead>
        <tbody>
            @forelse($resumenPorRazonSocial as $row)
                <tr>
                    <td>{{ $row['razon_social'] }}</td><td>{{ $row['cuit'] ?: '-' }}</td><td>{{ $row['moneda'] }}</td>
                    <td>{{ $row['facturas_cantidad'] }}</td><td class="right">{{ number_format($row['facturas_total'], 2, ',', '.') }}</td>
                    <td>{{ $row['guias_cantidad'] }}</td><td class="right">{{ number_format($row['guias_total'], 2, ',', '.') }}</td>
                    <td class="right"><strong>{{ number_format($row['total'], 2, ',', '.') }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="8">Sin razones sociales para mostrar.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
