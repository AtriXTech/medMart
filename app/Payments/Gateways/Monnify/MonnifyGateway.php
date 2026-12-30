<?php

declare(strict_types=1);

namespace App\Payments\Gateways\Monnify;

use App\Payments\Contracts\PaymentGateway;
use App\Payments\Data\CheckoutSession;
use App\Payments\Data\PayoutDestination;
use App\Payments\Data\ResolvedAccount;
use App\Payments\Data\TransferRequest;
use App\Payments\Data\TransferResult;
use App\Payments\Data\TransferWebhook;
use App\Payments\Data\VerifiedCharge;
use App\Payments\Enums\ChargeState;
use App\Payments\Enums\Gateway;
use App\Payments\Enums\GatewayRole;
use App\Payments\Enums\TransferState;
use App\Payments\Exceptions\GatewayException;
use App\Settlement\Support\Money;
use App\Settlement\Support\NameMatcher;
use Illuminate\Support\Facades\Log;

final class MonnifyGateway implements PaymentGateway
{
    private const DEFINITIVE_REJECTIONS = ['D01', 'D03'];

    private const TRANSFER_EVENTS = ['SUCCESSFUL_DISBURSEMENT', 'FAILED_DISBURSEMENT', 'REVERSED_DISBURSEMENT'];

    private const MINIMUM_REFUND_KOBO = 10000;

    public function __construct(
        private readonly MonnifyClient $client,
        private readonly MonnifyConfig $config,
    ) {
    }

    public function gateway(): Gateway
    {
        return Gateway::Monnify;
    }

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    public function isConfiguredFor(GatewayRole $role): bool
    {
        return $this->config->isConfiguredFor($role);
    }

    public function missingConfiguration(): array
    {
        return $this->config->missing();
    }

    public function configurationWarnings(): array
    {
        $warnings = [];

        if ($this->isConfigured() && $this->config->walletAccountNumber() === '') {
            $warnings[] = 'MONNIFY_WALLET_ACCOUNT_NUMBER is not set, so Monnify cannot be used for pharmacy payouts yet.';
        }

        return $warnings;
    }

    public function isTestMode(): bool
    {
        return $this->config->isSandbox();
    }

    public function customerCallbackUrl(): ?string
    {
        return $this->nullable(config('services.monnify.customer_callback_url'));
    }

    public function staffCallbackUrl(): ?string
    {
        return $this->nullable(config('services.monnify.callback_url'));
    }

    public function initializeCharge(string $reference, int $amountKobo, string $email, array $metadata = [], ?string $callbackUrl = null): CheckoutSession
    {
        $customerName = trim((string) ($metadata['customer_name'] ?? ''));
        unset($metadata['customer_name']);

        $payload = [
            'amount' => (float) Money::toNaira($amountKobo),
            'customerName' => $customerName !== '' ? $customerName : $this->nameFromEmail($email),
            'customerEmail' => $email,
            'paymentReference' => $reference,
            'paymentDescription' => $this->config->paymentDescription(),
            'currencyCode' => $this->currency(),
            'contractCode' => $this->config->contractCode(),
        ];

        $redirect = $callbackUrl ?? $this->staffCallbackUrl();

        if ($redirect !== null) {
            $payload['redirectUrl'] = $redirect;
        } else {
            Log::warning('Monnify redirect URL is not configured; the customer will stay on the Monnify page after paying.', ['reference' => $reference]);
        }

        if ($metadata !== []) {
            $payload['metaData'] = $this->stringMap($metadata);
        }

        try {
            $body = $this->client->post('/api/v1/merchant/transactions/init-transaction', $payload);
        } catch (GatewayException $exception) {
            if ($exception->isNotFound()) {
                throw GatewayException::rejected($exception->getMessage(), $exception->httpStatus);
            }

            throw $exception;
        }

        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];
        $link = (string) ($data['checkoutUrl'] ?? '');

        if ($link === '') {
            throw GatewayException::rejected('Monnify did not return a checkout link.');
        }

        if (isset($data['paymentReference']) && (string) $data['paymentReference'] !== $reference) {
            throw GatewayException::rejected('Monnify returned a different payment reference.');
        }

        return new CheckoutSession(
            $link,
            $reference,
            isset($data['transactionReference']) ? (string) $data['transactionReference'] : null,
            true,
        );
    }

    public function verifyCharge(string $reference): VerifiedCharge
    {
        try {
            $body = $this->client->get('/api/v2/merchant/transactions/query', ['paymentReference' => $reference]);
        } catch (GatewayException $exception) {
            if ($exception->isNotFound()) {
                return new VerifiedCharge(ChargeState::Pending, $reference, null, 0, $this->currency(), null, 'NOT_FOUND', []);
            }

            throw $exception;
        }

        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];
        $status = strtoupper(trim((string) ($data['paymentStatus'] ?? '')));
        $returnedReference = (string) ($data['paymentReference'] ?? $reference);

        $paid = $this->kobo($data['amountPaid'] ?? null);
        $payable = $this->kobo($data['totalPayable'] ?? null);

        $state = match (true) {
            $returnedReference !== $reference => ChargeState::Failed,
            $status === 'PAID', $status === 'OVERPAID' => ChargeState::Success,
            $status === '', $status === 'PENDING' => ChargeState::Pending,
            default => ChargeState::Failed,
        };

        $amount = $paid;

        if ($status === 'OVERPAID' && $payable > 0) {
            Log::warning('Monnify payment was overpaid; the excess must be refunded manually.', [
                'reference' => $reference,
                'paid_kobo' => $paid,
                'payable_kobo' => $payable,
            ]);

            $amount = $payable;
        }

        $settlement = $data['settlementAmount'] ?? null;
        $fee = is_numeric($settlement) && $paid > 0 ? max(0, $paid - $this->kobo($settlement)) : null;

        return new VerifiedCharge(
            $state,
            $returnedReference,
            isset($data['transactionReference']) ? (string) $data['transactionReference'] : null,
            $amount,
            strtoupper((string) ($data['currency'] ?? $this->currency())),
            $fee,
            $status === '' ? null : $status,
            $data,
        );
    }

    public function refundCharge(string $reference, ?string $gatewayReference, string $note): void
    {
        $charge = $this->verifyCharge($reference);

        if (! $charge->isSuccessful()) {
            throw GatewayException::rejected('The Monnify payment is not in a refundable state.');
        }

        $transactionReference = $gatewayReference !== null && $gatewayReference !== '' ? $gatewayReference : $charge->gatewayReference;

        if ($transactionReference === null || $transactionReference === '') {
            throw GatewayException::rejected('The Monnify transaction for this payment could not be found.');
        }

        if ($charge->amountKobo < self::MINIMUM_REFUND_KOBO) {
            throw GatewayException::rejected('Monnify only refunds payments of ₦100 or more.');
        }

        try {
            $body = $this->client->post('/api/v1/refunds/initiate-refund', [
                'transactionReference' => $transactionReference,
                'refundReference' => 'RF-' . $reference,
                'refundAmount' => (float) Money::toNaira($charge->amountKobo),
                'refundReason' => mb_substr($note !== '' ? $note : 'Refund', 0, 64),
                'customerNote' => mb_substr((string) config('app.name', 'Refund'), 0, 16),
            ]);
        } catch (GatewayException $exception) {
            if ($exception->isDuplicateReference()) {
                throw GatewayException::alreadyRefunded($exception->getMessage(), $exception->httpStatus);
            }

            throw $exception;
        }

        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];

        if (strtoupper((string) ($data['refundStatus'] ?? '')) === 'FAILED') {
            throw GatewayException::rejected('Monnify could not process the refund.');
        }
    }

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount
    {
        $body = $this->client->get('/api/v1/disbursements/account/validate', [
            'accountNumber' => $accountNumber,
            'bankCode' => $bankCode,
        ]);

        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];
        $name = trim((string) ($data['accountName'] ?? ''));

        if ($name === '') {
            throw GatewayException::rejected('The account could not be resolved.');
        }

        return new ResolvedAccount($name, (string) ($data['accountNumber'] ?? $accountNumber));
    }

    public function prepareDestination(PayoutDestination $destination): PayoutDestination
    {
        $resolved = $this->resolveAccount($destination->accountNumber, $destination->bankCode);

        $threshold = (int) config('settlement.payout.name_match_threshold', 50);

        if (NameMatcher::score($destination->accountName, $resolved->accountName) < $threshold) {
            throw GatewayException::rejected('The bank account name no longer matches the approved settlement account.');
        }

        return $destination->withAccountName($resolved->accountName);
    }

    public function balanceKobo(): int
    {
        $wallet = $this->walletAccountNumber();

        $body = $this->client->get('/api/v2/disbursements/wallet-balance', ['accountNumber' => $wallet]);
        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];

        return $this->kobo($data['availableBalance'] ?? null);
    }

    public function initiateTransfer(TransferRequest $request): TransferResult
    {
        $payload = [
            'amount' => (float) Money::toNaira($request->amountKobo),
            'reference' => $request->reference,
            'narration' => mb_substr($request->narration, 0, 64),
            'destinationBankCode' => $request->destination->bankCode,
            'destinationAccountNumber' => $request->destination->accountNumber,
            'destinationAccountName' => $request->destination->accountName,
            'currency' => $this->currency(),
            'sourceAccountNumber' => $this->walletAccountNumber(),
            'async' => false,
        ];

        try {
            $body = $this->client->post('/api/v2/disbursements/single', $payload);
        } catch (GatewayException $exception) {
            if ($exception->kind->value === 'rejected' && ! in_array((string) $exception->reason, self::DEFINITIVE_REJECTIONS, true)) {
                throw GatewayException::ambiguous($exception->getMessage(), $exception->httpStatus, $exception, $exception->reason);
            }

            throw $exception;
        }

        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];
        $result = $this->transferResult($data);

        if ($result->state === TransferState::Failed && preg_match('/sufficient|balance/i', (string) ($data['comment'] ?? $data['message'] ?? ''))) {
            throw GatewayException::insufficientBalance('Monnify wallet balance is insufficient for this transfer.');
        }

        return $result;
    }

    public function verifyTransfer(string $reference): ?TransferResult
    {
        try {
            $body = $this->client->get('/api/v2/disbursements/single/summary', ['reference' => $reference]);
        } catch (GatewayException $exception) {
            if ($exception->isNotFound()) {
                return null;
            }

            throw $exception;
        }

        $data = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];

        if ($data === []) {
            return null;
        }

        if (isset($data['reference']) && (string) $data['reference'] !== $reference) {
            throw GatewayException::ambiguous('Monnify returned a different transfer for this reference.');
        }

        return $this->transferResult($data);
    }

    public function listBanks(): array
    {
        $body = $this->client->get('/api/v1/banks');
        $rows = is_array($body['responseBody'] ?? null) ? $body['responseBody'] : [];
        $banks = [];

        foreach ($rows as $row) {
            if (is_array($row) && ! empty($row['code']) && ! empty($row['name'])) {
                $banks[] = ['code' => (string) $row['code'], 'name' => (string) $row['name']];
            }
        }

        return $banks;
    }

    public function parseTransferWebhook(string $event, array $payload): ?TransferWebhook
    {
        if (! in_array($event, self::TRANSFER_EVENTS, true)) {
            return null;
        }

        $reference = trim((string) ($payload['reference'] ?? ''));

        return $reference === '' ? null : new TransferWebhook($reference, null);
    }

    private function transferResult(array $data): TransferResult
    {
        $status = strtoupper(trim((string) ($data['status'] ?? '')));

        $state = match ($status) {
            'SUCCESS', 'COMPLETED' => TransferState::Success,
            'FAILED', 'EXPIRED' => TransferState::Failed,
            'REVERSED' => TransferState::Reversed,
            'PENDING_AUTHORIZATION', 'OTP_EMAIL_DISPATCH_FAILED' => TransferState::ActionRequired,
            default => TransferState::Pending,
        };

        $message = trim((string) ($data['transactionDescription'] ?? $data['comment'] ?? ''));

        return new TransferResult(
            $state,
            isset($data['transactionReference']) ? (string) $data['transactionReference'] : null,
            isset($data['amount']) && is_numeric($data['amount']) ? $this->kobo($data['amount']) : null,
            isset($data['currency']) ? strtoupper((string) $data['currency']) : null,
            $message !== '' ? $message : ($status !== '' ? 'Monnify status: ' . $status : null),
            $data,
        );
    }

    private function walletAccountNumber(): string
    {
        $wallet = $this->config->walletAccountNumber();

        if ($wallet === '') {
            throw GatewayException::misconfigured('Monnify wallet');
        }

        return $wallet;
    }

    private function kobo(mixed $naira): int
    {
        return is_numeric($naira) ? Money::toKobo($naira) : 0;
    }

    private function stringMap(array $values): array
    {
        $map = [];

        foreach ($values as $key => $value) {
            $map[(string) $key] = is_scalar($value) ? (string) $value : (string) json_encode($value);
        }

        return $map;
    }

    private function nameFromEmail(string $email): string
    {
        $local = (string) strstr($email, '@', true);
        $name = trim(ucwords(str_replace(['.', '_', '-', '+'], ' ', $local !== '' ? $local : $email)));

        return $name !== '' ? $name : 'Customer';
    }

    private function currency(): string
    {
        return strtoupper((string) config('settlement.currency', 'NGN'));
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
