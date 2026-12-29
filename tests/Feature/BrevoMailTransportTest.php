<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\TestBrevoMail;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class BrevoMailTransportTest extends TestCase
{
    public function test_brevo_mailer_sends_transactional_email_payload_over_https(): void
    {
        config()->set('services.brevo.key', 'xkeysib-test-key-123');
        config()->set('services.brevo.endpoint', 'https://api.brevo.com/v3/smtp/email');
        config()->set('mail.from.address', 'hola@altabrumacafe.com');
        config()->set('mail.from.name', 'ALTABRUMA');

        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response([
                'messageId' => '<20261228@altabruma.brevo>',
            ], 201),
        ]);

        Mail::mailer('brevo')->to('cliente@example.com')->send(new TestBrevoMail('brevo'));

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.brevo.com/v3/smtp/email'
                && $request->hasHeader('api-key', 'xkeysib-test-key-123')
                && ($data['sender']['email'] ?? null) === 'hola@altabrumacafe.com'
                && ($data['sender']['name'] ?? null) === 'ALTABRUMA'
                && ($data['to'][0]['email'] ?? null) === 'cliente@example.com'
                && str_contains((string) ($data['subject'] ?? ''), 'ALTABRUMA')
                && str_contains((string) ($data['htmlContent'] ?? ''), 'ALTABRUMA');
        });
    }

    public function test_brevo_mailer_encodes_attachments_as_base64(): void
    {
        config()->set('services.brevo.key', 'xkeysib-test-key-attach');
        config()->set('mail.from.address', 'hola@altabrumacafe.com');
        config()->set('mail.from.name', 'ALTABRUMA');

        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<att@brevo>'], 201),
        ]);

        Mail::mailer('brevo')->raw('Factura adjunta', function ($message): void {
            $message->to('cliente@example.com')
                ->subject('Tu CFDI')
                ->attachData('XML-CONTENT', 'factura.xml', ['mime' => 'application/xml']);
        });

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return isset($data['attachment'][0])
                && $data['attachment'][0]['name'] === 'factura.xml'
                && $data['attachment'][0]['content'] === base64_encode('XML-CONTENT');
        });
    }

    public function test_brevo_mailer_throws_clear_exception_when_api_key_is_missing(): void
    {
        config()->set('services.brevo.key', '');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('BREVO_API_KEY');

        Mail::mailer('brevo')->to('cliente@example.com')->send(new TestBrevoMail('brevo'));
    }

    public function test_brevo_mailer_throws_transport_exception_on_http_error(): void
    {
        config()->set('services.brevo.key', 'xkeysib-invalid');

        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response([
                'code' => 'unauthorized',
                'message' => 'Key not found',
            ], 401),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('HTTP 401');

        Mail::mailer('brevo')->to('cliente@example.com')->send(new TestBrevoMail('brevo'));
    }

    public function test_mail_test_command_succeeds_with_fake_brevo(): void
    {
        config()->set('services.brevo.key', 'xkeysib-test-cmd');
        config()->set('mail.default', 'brevo');

        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<cmd@brevo>'], 201),
        ]);

        $this->artisan('mail:test', ['email' => 'santiagoaaron.delacruz@gmail.com'])
            ->assertExitCode(0);
    }
}
