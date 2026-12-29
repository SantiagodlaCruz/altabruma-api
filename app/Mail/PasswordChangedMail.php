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

class PasswordChangedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Tu contraseña ha sido actualizada · ALTABRUMA',
        );
    }

    public function content(): Content
    {
        $safeEmail = e($this->user->email);
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $loginUrl = "{$frontendUrl}/login";

        $html = AltabrumaEmailLayout::render(
            eyebrow: 'Aviso de Seguridad',
            title: 'Tu contraseña ha sido actualizada',
            bodyHtml: <<<HTML
                <p style="margin:0 0 14px 0;">
                  Te confirmamos que la contraseña de tu cuenta (<strong style="color:#f4f0ed;">{$safeEmail}</strong>) fue actualizada correctamente.
                </p>
                <p style="margin:0;">
                  Por tu seguridad, cerramos todas tus sesiones activas. Ya puedes iniciar sesión nuevamente con tu nueva contraseña.
                </p>
            HTML,
            ctaLabel: 'Iniciar sesión',
            ctaUrl: $loginUrl,
            footerNote: 'Si tú no realizaste este cambio, comunícate de inmediato con nosotros.',
        );

        return new Content(
            htmlString: $html,
        );
    }
}
