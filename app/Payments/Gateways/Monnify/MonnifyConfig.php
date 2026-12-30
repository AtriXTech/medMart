<?php

declare(strict_types=1);

namespace App\Payments\Gateways\Monnify;

use App\Payments\Enums\GatewayRole;

final class MonnifyConfig
{
    public function apiKey(): string
    {
        return $this->string('api_key');
    }

    public function secretKey(): string
    {
        return $this->string('secret_key');
    }

    public function contractCode(): string
    {
        return $this->string('contract_code');
    }

    public function walletAccountNumber(): string
    {
        return $this->string('wallet_account_number');
    }

    public function paymentDescription(): string
    {
        $description = $this->string('payment_description');

        return $description !== '' ? $description : (string) config('app.name', 'MedMart');
    }

    public function isSandbox(): bool
    {
        return strtolower($this->string('environment')) !== 'production';
    }

    public function baseUrl(): string
    {
        $override = $this->string('base_url');

        if ($override !== '') {
            return rtrim($override, '/');
        }

        return $this->isSandbox() ? 'https://sandbox.monnify.com' : 'https://api.monnify.com';
    }

    public function timeout(): int
    {
        return max(1, (int) config('services.monnify.timeout', 20));
    }

    public function connectTimeout(): int
    {
        return max(1, (int) config('services.monnify.connect_timeout', 5));
    }

    public function allowedWebhookIps(): array
    {
        $raw = $this->string('webhook_allowed_ips');

        return $raw === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public function missing(): array
    {
        $required = [
            'MONNIFY_API_KEY' => $this->apiKey(),
            'MONNIFY_SECRET_KEY' => $this->secretKey(),
            'MONNIFY_CONTRACT_CODE' => $this->contractCode(),
        ];

        return array_keys(array_filter($required, static fn (string $value): bool => $value === ''));
    }

    public function isConfigured(): bool
    {
        return $this->missing() === [];
    }

    public function isConfiguredFor(GatewayRole $role): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        return $role !== GatewayRole::Payouts || $this->walletAccountNumber() !== '';
    }

    private function string(string $key): string
    {
        $value = config('services.monnify.' . $key);

        return is_string($value) ? trim($value) : '';
    }
}
