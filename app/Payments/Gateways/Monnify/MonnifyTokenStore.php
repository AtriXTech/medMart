<?php

declare(strict_types=1);

namespace App\Payments\Gateways\Monnify;

use App\Payments\Exceptions\GatewayException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

final class MonnifyTokenStore
{
    private const REFRESH_SKEW_SECONDS = 300;

    private const DEFAULT_LIFETIME_SECONDS = 3600;

    public function __construct(private readonly MonnifyConfig $config)
    {
    }

    public function accessToken(): string
    {
        $record = $this->read();

        if ($this->isUsable($record)) {
            return (string) $record['access_token'];
        }

        try {
            return Cache::lock($this->key() . ':lock', 20)->block(10, function (): string {
                $current = $this->read();

                return $this->isUsable($current) ? (string) $current['access_token'] : $this->login();
            });
        } catch (LockTimeoutException) {
            return $this->login();
        }
    }

    public function forget(): void
    {
        Cache::forget($this->key());
    }

    private function login(): string
    {
        if ($this->config->apiKey() === '' || $this->config->secretKey() === '') {
            throw GatewayException::misconfigured('Monnify');
        }

        try {
            $response = Http::baseUrl($this->config->baseUrl())
                ->withBasicAuth($this->config->apiKey(), $this->config->secretKey())
                ->acceptJson()
                ->asJson()
                ->timeout($this->config->timeout())
                ->connectTimeout($this->config->connectTimeout())
                ->post('/api/v1/auth/login');
        } catch (ConnectionException $exception) {
            throw GatewayException::ambiguous('Unable to reach Monnify.', null, $exception);
        }

        if ($response->status() >= 500 || $response->status() === 429) {
            throw GatewayException::ambiguous('Monnify authentication is temporarily unavailable.', $response->status());
        }

        $body = $response->json();
        $data = is_array($body) ? ($body['responseBody'] ?? null) : null;

        if (! $response->successful() || ! is_array($data) || empty($data['accessToken'])) {
            throw GatewayException::ambiguous('Monnify rejected the API credentials.', $response->status(), null, 'authentication');
        }

        $lifetime = (int) ($data['expiresIn'] ?? self::DEFAULT_LIFETIME_SECONDS);
        $lifetime = $lifetime > 0 ? $lifetime : self::DEFAULT_LIFETIME_SECONDS;

        $record = ['access_token' => (string) $data['accessToken'], 'expires_at' => time() + $lifetime];

        Cache::put($this->key(), Crypt::encryptString((string) json_encode($record)), $lifetime);

        return $record['access_token'];
    }

    private function read(): ?array
    {
        $payload = Cache::get($this->key());

        if (! is_string($payload) || $payload === '') {
            return null;
        }

        try {
            $record = json_decode(Crypt::decryptString($payload), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($record) ? $record : null;
    }

    private function isUsable(?array $record): bool
    {
        return $record !== null
            && ! empty($record['access_token'])
            && (int) ($record['expires_at'] ?? 0) - self::REFRESH_SKEW_SECONDS > time();
    }

    private function key(): string
    {
        return 'payments:monnify:token:' . sha1($this->config->baseUrl() . '|' . $this->config->apiKey());
    }
}
