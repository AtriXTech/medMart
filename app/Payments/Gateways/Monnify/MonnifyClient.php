<?php

declare(strict_types=1);

namespace App\Payments\Gateways\Monnify;

use App\Payments\Exceptions\GatewayException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class MonnifyClient
{
    public function __construct(
        private readonly MonnifyConfig $config,
        private readonly MonnifyTokenStore $tokens,
    ) {
    }

    public function get(string $uri, array $query = []): array
    {
        return $this->send('get', $uri, $query);
    }

    public function post(string $uri, array $payload = []): array
    {
        return $this->send('post', $uri, $payload);
    }

    private function send(string $method, string $uri, array $data): array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $request = $this->http($this->tokens->accessToken());

                $response = $method === 'get'
                    ? $request->retry(2, 200, static fn (mixed $exception): bool => $exception instanceof ConnectionException, false)->get($uri, $data)
                    : $request->post($uri, $data);
            } catch (ConnectionException $exception) {
                throw GatewayException::ambiguous('Unable to reach Monnify.', null, $exception);
            }

            if ($response->status() === 401 && $attempt === 0) {
                $this->tokens->forget();

                continue;
            }

            return $this->interpret($response);
        }

        throw GatewayException::ambiguous('Monnify refused the request.', 401);
    }

    private function http(string $token): PendingRequest
    {
        return Http::baseUrl($this->config->baseUrl())
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout($this->config->timeout())
            ->connectTimeout($this->config->connectTimeout());
    }

    private function interpret(Response $response): array
    {
        $status = $response->status();
        $body = $response->json();

        if ($status >= 500 || in_array($status, [401, 403, 408, 429], true) || ! is_array($body)) {
            throw GatewayException::ambiguous('Monnify is unavailable or refused the request.', $status);
        }

        if ($response->successful() && ($body['requestSuccessful'] ?? false) === true) {
            return $body;
        }

        $code = (string) ($body['responseCode'] ?? '');
        $message = trim((string) ($body['responseMessage'] ?? ''));

        if (preg_match('/already (been )?refunded|refund.*already/i', $message)) {
            throw GatewayException::alreadyRefunded($message, $status);
        }

        if ($status === 404 || $code === 'D02' || preg_match('/(could not find|does not exist|not found)/i', $message)) {
            throw GatewayException::notFound($message !== '' ? $message : 'Not found at Monnify.', $status);
        }

        if ($code === 'D04' || preg_match('/(insufficient|not enough).*(balance|fund)|sufficient balance/i', $message)) {
            throw GatewayException::insufficientBalance($message, $status);
        }

        if ($code === 'D05' || preg_match('/(duplicate|already (been )?used|already exists?)/i', $message)) {
            throw GatewayException::duplicateReference($message, $status);
        }

        if ($code === 'D06' || preg_match('/(unauthori[sz]ed|whitelist)/i', $message)) {
            throw GatewayException::ambiguous($message !== '' ? $message : 'Monnify rejected the request origin.', $status, null, 'unauthorized');
        }

        if ($code === '99') {
            throw GatewayException::ambiguous($message !== '' ? $message : 'Monnify could not process the request.', $status, null, $code);
        }

        throw GatewayException::rejected($message !== '' ? $message : 'Monnify request failed.', $status, $code !== '' ? $code : null);
    }
}
