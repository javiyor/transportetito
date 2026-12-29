<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Reporte de movimientos bancarios</title>
    <style>
        @page { margin: 12mm; }
        body { color: #111827; font-family: Arial, sans-serif; font-size: 10px; }
        h1 { font-size: 18px; margin: 4px 0; }
        h2 { font-size: 13px; margin: 14px 0 5px; }
        p { margin: 3px 0; }
        table { border-collapse: collapse; margin: 5px 0 10px; width: 100%; }
        th, td { border: 1px solid #cbd5e1; padding: 4px 5px; }
        th { background: #f1f5f9; font-size: 8px; text-align: left; text-transform: uppercase; }
        .right { text-align: right; white-space: nowrap; }
        .month { page-break-inside: avoid; }
        .summary td { font-weight: bold; }
    </style>
</head>
<body>
    @include('partials.print-header')
    <h1>Movimientos bancarios</h1>
    <p><strong>Empresa:</strong> {{ $empresa->razon_social }}</p>
    <p><strong>Generado:</strong> {{ $fechaGeneracion->format('d/m/Y H:i') }}</p>
    <p><strong>Filtros:</strong>
        Banco: {{ $filtros['banco'] ?: 'Todos' }} ·
        Tipo: {{ $filtros['tipo'] ?: 'Todos' }} ·
        Desde: {{ $filtros['desde'] ?: 'Inicio' }} ·
        Hasta: {{ $filtros['hasta'] ?: 'Hoy' }}
    </p>

    @forelse($porMes as $periodo)
        @php
            $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
            $mesNumero = (int) substr($periodo['mes'], 5, 2);
            $mesEtiqueta = $periodo['mes'] === 'sin-fecha' ? 'Sin fecha' : ucfirst($meses[$mesNumero]).' '.substr($periodo['mes'], 0, 4);
        @endphp
        <section class="month">
            <h2>{{ $mesEtiqueta }}</h2>
            <table>
                <thead>
                    <tr><th>Fecha</th><th>Banco</th><th>Tipo</th><th>Concepto</th><th>Moneda</th><th class="right">Importe</th></tr>
                </thead>
                <tbody>
                    @foreach($periodo['items'] as $movimiento)
                        <tr>
                            <td>{{ $movimiento->fecha?->format('d/m/Y') ?: '-' }}</td>
                            <td>{{ $movimiento->banco?->nombre ?: '-' }}</td>
                            <td>{{ match($movimiento->tipo) { 'ingreso' => 'Ingreso', 'egreso' => 'Egreso', 'gasto_bancario' => 'Gasto bancario', default => $movimiento->tipo } }}</td>
                            <td>{{ $movimiento->concepto }}</td>
                            <td>{{ $movimiento->moneda }}</td>
                            <td class="right">{{ number_format((float) $movimiento->importe, 2, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <table class="summary">
                <thead><tr><th colspan="4">Totales del mes</th></tr><tr><th>Moneda</th><th class="right">Ingresos</th><th class="right">Egresos</th><th class="right">Neto</th></tr></thead>
                <tbody>
                    @foreach($periodo['totales'] as $total)
                        <tr>
                            <td>{{ $total['moneda'] }}</td>
                            <td class="right">{{ number_format($total['ingresos'], 2, ',', '.') }}</td>
                            <td class="right">{{ number_format($total['egresos'], 2, ',', '.') }}</td>
                            <td class="right">{{ number_format($total['neto'], 2, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @empty
        <p>No hay movimientos bancarios para los filtros seleccionados.</p>
    @endforelse

    @if($totales->isNotEmpty())
        <h2>Total del período</h2>
        <table class="summary">
            <thead><tr><th>Moneda</th><th class="right">Ingresos</th><th class="right">Egresos</th><th class="right">Neto</th></tr></thead>
            <tbody>
                @foreach($totales as $total)
                    <tr>
                        <td>{{ $total['moneda'] }}</td>
                        <td class="right">{{ number_format($total['ingresos'], 2, ',', '.') }}</td>
                        <td class="right">{{ number_format($total['egresos'], 2, ',', '.') }}</td>
                        <td class="right">{{ number_format($total['neto'], 2, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
