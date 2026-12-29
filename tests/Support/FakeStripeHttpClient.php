<?php

declare(strict_types=1);

namespace Tests\Support;

use Stripe\HttpClient\ClientInterface;

/**
 * Fake del transporte HTTP del SDK de stripe-php (misma interfaz que usa el propio
 * SDK en sus tests) para ejercitar las rutas "live" de StripeGatewayService sin red real.
 */
class FakeStripeHttpClient implements ClientInterface
{
    /** @var array<int, array{method: string, url: string, params: array<string, mixed>, headers: array<int, string>}> */
    public array $requests = [];

    /**
     * @param array<string, array{code?: int, body: array<string, mixed>}> $responses Clave "METODO fragmento-de-url"
     */
    public function __construct(private readonly array $responses)
    {
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = [
            'method' => strtoupper((string) $method),
            'url' => (string) $absUrl,
            'params' => $params,
            'headers' => $headers,
        ];

        foreach ($this->responses as $pattern => $response) {
            [$wantMethod, $fragment] = explode(' ', $pattern, 2);

            if (strtoupper($wantMethod) === strtoupper((string) $method) && str_contains((string) $absUrl, $fragment)) {
                return [json_encode($response['body']), $response['code'] ?? 200, []];
            }
        }

        return [
            json_encode(['error' => ['message' => "Sin respuesta falsa configurada para {$method} {$absUrl}"]]),
            404,
            [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastRequestMatching(string $method, string $urlFragment): ?array
    {
        $matches = array_values(array_filter(
            $this->requests,
            fn (array $r): bool => $r['method'] === strtoupper($method) && str_contains($r['url'], $urlFragment)
        ));

        return $matches === [] ? null : end($matches);
    }

    public function headerValue(array $request, string $headerName): ?string
    {
        foreach ($request['headers'] as $header) {
            if (str_starts_with(strtolower((string) $header), strtolower($headerName) . ':')) {
                return trim(substr((string) $header, strlen($headerName) + 1));
            }
        }

        return null;
    }
}
