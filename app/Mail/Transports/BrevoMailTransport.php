<?php

declare(strict_types=1);

namespace App\Mail\Transports;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

class BrevoMailTransport extends AbstractTransport
{
    public function __construct(
        protected ?string $apiKey,
        protected string $endpoint = 'https://api.brevo.com/v3/smtp/email',
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (blank($this->apiKey)) {
            throw new TransportException(
                'BREVO_API_KEY no está configurada. Define tu API Key v3 de Brevo en el archivo .env.'
            );
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $payload = $this->buildPayload($email);

        $response = Http::withHeaders([
            'api-key' => (string) $this->apiKey,
            'accept' => 'application/json',
            'content-type' => 'application/json',
        ])
            ->timeout(15)
            ->post($this->endpoint, $payload);

        if (! $response->successful()) {
            $body = $response->json();
            $detail = is_array($body)
                ? ($body['message'] ?? json_encode($body))
                : $response->body();

            throw new TransportException(
                sprintf('Error al enviar correo con Brevo API (HTTP %d): %s', $response->status(), $detail)
            );
        }

        $messageId = $response->json('messageId');
        if (is_string($messageId) && $messageId !== '') {
            $message->getOriginalMessage()->getHeaders()->addTextHeader('X-Brevo-Message-Id', $messageId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildPayload(Email $email): array
    {
        $fromAddresses = $email->getFrom();
        $sender = ! empty($fromAddresses)
            ? $this->formatAddress($fromAddresses[0])
            : [
                'email' => (string) config('mail.from.address', 'hola@altabrumacafe.com'),
                'name' => (string) config('mail.from.name', 'ALTABRUMA'),
            ];

        $payload = [
            'sender' => $sender,
            'to' => array_map(fn (Address $address) => $this->formatAddress($address), $email->getTo()),
            'subject' => (string) $email->getSubject(),
        ];

        $cc = $email->getCc();
        if (! empty($cc)) {
            $payload['cc'] = array_map(fn (Address $address) => $this->formatAddress($address), $cc);
        }

        $bcc = $email->getBcc();
        if (! empty($bcc)) {
            $payload['bcc'] = array_map(fn (Address $address) => $this->formatAddress($address), $bcc);
        }

        $replyTo = $email->getReplyTo();
        if (! empty($replyTo)) {
            $payload['replyTo'] = $this->formatAddress($replyTo[0]);
        }

        $htmlBody = $email->getHtmlBody();
        if (is_string($htmlBody) && $htmlBody !== '') {
            $payload['htmlContent'] = $htmlBody;
        }

        $textBody = $email->getTextBody();
        if (is_string($textBody) && $textBody !== '') {
            $payload['textContent'] = $textBody;
        }

        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $filename = $attachment->getFilename() ?: 'archivo';
            $attachments[] = [
                'name' => $filename,
                'content' => base64_encode($attachment->getBody()),
            ];
        }

        if (! empty($attachments)) {
            $payload['attachment'] = $attachments;
        }

        return $payload;
    }

    /**
     * @return array{email: string, name?: string}
     */
    protected function formatAddress(Address $address): array
    {
        $formatted = ['email' => $address->getAddress()];

        $name = trim($address->getName());
        if ($name !== '') {
            $formatted['name'] = $name;
        }

        return $formatted;
    }

    public function __toString(): string
    {
        return 'brevo';
    }
}
