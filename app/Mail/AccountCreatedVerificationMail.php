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

class AccountCreatedVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly ?string $verificationUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->verificationUrl
                ? 'Bienvenido a ALTABRUMA · Confirma tu cuenta'
                : 'Tu cuenta ALTABRUMA está lista',
        );
    }

    public function content(): Content
    {
        $firstName = e(explode(' ', trim($this->user->name))[0] ?: 'Miembro');
        $safeEmail = e($this->user->email);
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

        if ($this->verificationUrl) {
            $safeUrl = e($this->verificationUrl);
            $html = AltabrumaEmailLayout::render(
                eyebrow: 'Cuenta Creada',
                title: "Bienvenido a ALTABRUMA, {$firstName}.",
                bodyHtml: <<<HTML
                    <p style="margin:0 0 14px 0;">
                      Tu cuenta ha sido creada exitosamente con el correo <strong style="color:#f4f0ed;">{$safeEmail}</strong>.
                    </p>
                    <p style="margin:0 0 14px 0;">
                      Para confirmar tu correo electrónico y asegurar el acceso a tus pedidos, direcciones y suscripciones de café de estricta altura, haz clic en el siguiente botón:
                    </p>
                    <p style="margin:18px 0 0 0;font-size:12px;line-height:1.5;color:#9b8f80;">
                      Este enlace tiene una vigencia de <strong style="color:#e6e1df;">24 horas</strong>.<br>
                      Si el botón no funciona, copia y pega este enlace en tu navegador:<br>
                      <a href="{$safeUrl}" style="color:#D0AC54;word-break:break-all;">{$safeUrl}</a>
                    </p>
                HTML,
                ctaLabel: 'Confirmar mi correo electrónico',
                ctaUrl: $this->verificationUrl,
                footerNote: 'Si no creaste esta cuenta en ALTABRUMA, puedes ignorar este correo.',
            );
        } else {
            $accountUrl = "{$frontendUrl}/mi-cuenta?tab=pedidos";
            $html = AltabrumaEmailLayout::render(
                eyebrow: 'Cuenta Confirmada',
                title: "Bienvenido a ALTABRUMA, {$firstName}.",
                bodyHtml: <<<HTML
                    <p style="margin:0 0 14px 0;">
                      Tu cuenta asociada a <strong style="color:#f4f0ed;">{$safeEmail}</strong> está lista y tu pedido ha sido vinculado correctamente.
                    </p>
                    <p style="margin:0;">
                      Desde tu portal de miembro puedes consultar el estado de tus envíos, guardar direcciones y administrar tus suscripciones de café.
                    </p>
                HTML,
                ctaLabel: 'Ir a Mi Cuenta',
                ctaUrl: $accountUrl,
                footerNote: 'Gracias por elegir café de estricta altura.',
            );
        }

        return new Content(
            htmlString: $html,
        );
    }
}
