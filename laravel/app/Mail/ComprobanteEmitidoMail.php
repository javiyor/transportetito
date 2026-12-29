<?php

namespace App\Mail;

use App\Models\Comprobante;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\View;

class ComprobanteEmitidoMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Comprobante $comprobante,
        public string $url,
        public ?string $qrDataUri = null,
    ) {
    }

    public function build(): self
    {
        $this->comprobante->load([
            'empresa:id,razon_social,direccion,cuit,condicion_iva,numero_inscripcion_ingresos_brutos,fecha_inicio_actividades,telefono,email,whatsapp,sitio_web,arca_pv_default,instagram_url,facebook_url',
            'deposito:id,nombre',
            'entregaCuenta.tercero:id,cuit,razon_social,domicilio_fiscal,condicion_iva,condicion_iva_id',
            'facturarCuenta.tercero:id,cuit,razon_social,domicilio_fiscal,condicion_iva,condicion_iva_id',
            'facturarCuenta.tercero.condicionIva:id,codigo_afip,nombre',
            'entregaCuenta.localidadRel:id,nombre',
            'facturarCuenta.localidadRel:id,nombre',
            'pedidos' => fn ($query) => $query->orderBy('pedidos.id'),
            'pedidos.remitente:id,razon_social,cuit,domicilio_fiscal',
            'pedidos.destinatario:id,razon_social,cuit,domicilio_fiscal',
            'pedidos.remitenteCuenta.localidadRel:id,nombre',
            'pedidos.destinatarioCuenta.localidadRel:id,nombre',
            'comprobanteOrigen:id,tipo,arca_tipo_cbte,arca_numero,arca_cae,fecha_emision,moneda,total',
        ]);

        $tipo = match (true) {
            (string) $this->comprobante->tipo === 'guia_envio' => 'Guía no fiscal',
            str_starts_with((string) $this->comprobante->tipo, 'nota_credito') => 'Nota de crédito',
            str_starts_with((string) $this->comprobante->tipo, 'nota_debito') => 'Nota de débito',
            default => 'Factura',
        };
        $numero = $this->comprobante->arca_numero
            ? str_pad((string) ($this->comprobante->arca_punto_venta ?? 0), 4, '0', STR_PAD_LEFT).'-'.str_pad((string) $this->comprobante->arca_numero, 8, '0', STR_PAD_LEFT)
            : (string) ($this->comprobante->numero_interno ? '#'.$this->comprobante->numero_interno : '#'.$this->comprobante->id);

        $printHtml = View::make('comprobantes.print', [
            'comprobante' => $this->comprobante,
            'qrDataUri' => $this->qrDataUri,
            'autoPrint' => false,
            'flashSuccess' => null,
            'flashError' => null,
            'flashWarning' => null,
            'pdfMode' => true,
        ])->render();
        $pdf = Pdf::loadHTML($printHtml)
            ->setPaper('a4', 'portrait')
            ->setOption('defaultMediaType', 'print')
            ->output();

        return $this
            ->subject($tipo.' emitida '.$numero)
            ->view('emails.comprobantes.emitido', [
                'numeroComprobante' => $numero,
                'tipoComprobante' => $tipo,
            ])
            ->attachData($pdf, 'comprobante-'.$this->comprobante->id.'.pdf', [
                'mime' => 'application/pdf',
            ]);
    }
}
