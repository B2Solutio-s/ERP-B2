<?php

namespace App\Mail;

use App\Services\ImagenInvitacionIntercambio;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class InvitacionIntercambioRegalos extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $nombre, public string $enlace)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: '¡Se acerca nuestro intercambio de regalos! · B2');
    }

    public function content(): Content
    {
        $nombres = trim(Str::after($this->nombre, ','));
        $primero = preg_split('/\s+/u', $nombres)[0] ?? '';
        $primerNombre = $primero !== '' ? Str::title(Str::lower($primero)) : 'compañero';

        return new Content(
            view: 'emails.invitacion-intercambio-regalos-html',
            text: 'emails.invitacion-intercambio-regalos',
            with: [
                'primerNombre' => $primerNombre,
                'imagenInvitacion' => app(ImagenInvitacionIntercambio::class)->generar($primerNombre),
            ],
        );
    }
}
