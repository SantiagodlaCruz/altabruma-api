<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Support\AltabrumaEmailLayout;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TestBrevoMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $mailerName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Prueba de correo · ALTABRUMA',
        );
    }

    public function content(): Content
    {
        $safeMailer = e($this->mailerName);
        $timestamp = e(now()->format('d/m/Y H:i:s'));

        $html = AltabrumaEmailLayout::render(
            eyebrow: 'Verificación de Envío',
            title: 'Tu correo de ALTABRUMA funciona correctamente.',
            bodyHtml: <<<HTML
                <p style="margin:0 0 14px 0;">
                  Este es un mensaje de prueba enviado desde la API de <strong>ALTABRUMA</strong> para confirmar la integración de correo transaccional.
                </p>
                <p style="margin:0;font-size:13px;color:#9b8f80;">
                  Mailer activo: <strong style="color:#e6e1df;">{$safeMailer}</strong><br>
                  Fecha y hora: <strong style="color:#e6e1df;">{$timestamp}</strong>
                </p>
            HTML,
            ctaLabel: 'Ir a la tienda',
            ctaUrl: (string) env('FRONTEND_URL', 'https://altabrumacafe.com'),
            footerNote: 'Si recibiste este correo, ya puedes enviar confirmaciones de pedidos, guías y recuperación de contraseña.',
        );

        return new Content(
            htmlString: $html,
        );
    }
}
