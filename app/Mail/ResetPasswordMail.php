<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Support\AltabrumaEmailLayout;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $resetUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Restablece tu contraseña · ALTABRUMA',
        );
    }

    public function content(): Content
    {
        $safeName = e($this->user->name);
        $safeUrl = e($this->resetUrl);

        $html = AltabrumaEmailLayout::render(
            eyebrow: 'Seguridad de Cuenta',
            title: 'Restablece tu contraseña',
            bodyHtml: <<<HTML
                <p style="margin:0 0 14px 0;">
                  Hola <strong style="color:#f4f0ed;">{$safeName}</strong>, recibimos una solicitud para restablecer la contraseña de tu cuenta en <strong>ALTABRUMA</strong>.
                </p>
                <p style="margin:0 0 14px 0;">
                  Haz clic en el siguiente botón para elegir una nueva contraseña. Por seguridad, este enlace expirará en <strong style="color:#e6e1df;">60 minutos</strong>.
                </p>
                <p style="margin:18px 0 0 0;font-size:12px;line-height:1.5;color:#9b8f80;">
                  Si el botón no funciona, copia y pega este enlace en tu navegador:<br>
                  <a href="{$safeUrl}" style="color:#D0AC54;word-break:break-all;">{$safeUrl}</a>
                </p>
            HTML,
            ctaLabel: 'Crear nueva contraseña',
            ctaUrl: $this->resetUrl,
            footerNote: 'Si no solicitaste este cambio, ignora este correo: tu contraseña actual seguirá intacta.',
        );

        return new Content(
            htmlString: $html,
        );
    }
}
