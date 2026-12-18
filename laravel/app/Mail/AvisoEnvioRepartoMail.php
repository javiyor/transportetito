<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AvisoEnvioRepartoMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $remitenteNombre,
        public string $franjaEntrega,
    ) {}

    public function build(): self
    {
        return $this
            ->subject("Pedido de: {$this->remitenteNombre} en camino")
            ->view('emails.repartos.aviso-envio');
    }
}
