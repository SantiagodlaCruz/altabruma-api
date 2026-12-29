<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\TestBrevoMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendTestMailCommand extends Command
{
    protected $signature = 'mail:test
        {email : Correo destino donde recibirás la prueba}
        {--mailer= : Mailer opcional (ej. brevo, smtp, log)}';

    protected $description = 'Envía un correo de prueba con identidad ALTABRUMA para validar la configuración de Brevo API.';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Correo electrónico inválido: {$email}");

            return self::FAILURE;
        }

        $mailerName = $this->option('mailer') ?: (string) config('mail.default');
        $fromAddress = (string) config('mail.from.address');
        $fromName = (string) config('mail.from.name');

        $this->info("Enviando correo de prueba a {$email}...");
        $this->line("  Mailer: {$mailerName}");
        $this->line("  Remitente: {$fromName} <{$fromAddress}>");

        try {
            Mail::mailer($mailerName)->to($email)->send(new TestBrevoMail($mailerName));
        } catch (Throwable $e) {
            $this->error('Falló el envío de correo: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info('Correo enviado correctamente. Revisa tu bandeja de entrada (y carpeta de spam si es tu primera prueba).');

        return self::SUCCESS;
    }
}
