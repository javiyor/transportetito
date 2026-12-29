<p>Estimado cliente,</p>

<p>Se emitió el comprobante <strong>{{ $numeroComprobante }}</strong>.</p>

<ul>
    <li>Tipo: {{ $tipoComprobante }}</li>
    <li>Fecha: {{ optional($comprobante->fecha_emision)->format('Y-m-d') }}</li>
    <li>Total: {{ $comprobante->moneda }} {{ number_format((float) $comprobante->total, 2, ',', '.') }}</li>
</ul>

<p>Puede verlo o imprimirlo aqui:</p>

<p><a href="{{ $url }}">{{ $url }}</a></p>

<p>Se adjunta el comprobante en formato PDF.</p>

<p>Por favor, <strong>NO RESPONDER a este mail</strong>.</p>

<p>Transporte Tito</p>
