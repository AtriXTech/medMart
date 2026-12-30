<?php

declare(strict_types=1);

use App\Payments\Data\PayoutDestination;
use App\Payments\Data\TransferRequest;
use App\Payments\Enums\ChargeState;
use App\Payments\Enums\GatewayRole;
use App\Payments\Enums\TransferState;
use App\Payments\Exceptions\GatewayException;
use App\Payments\Gateways\Monnify\MonnifyGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function mnOk(array $body): array
{
    return ['requestSuccessful' => true, 'responseMessage' => 'success', 'responseCode' => '0', 'responseBody' => $body];
}

function mnFail(string $message, string $code = '99'): array
{
    return ['requestSuccessful' => false, 'responseMessage' => $message, 'responseCode' => $code];
}

function mnLogin(): array
{
    return ['*/api/v1/auth/login' => Http::response(mnOk(['accessToken' => 'tok-1', 'expiresIn' => 3600]))];
}

function mnFake(array $routes = []): void
{
    Http::fake(mnLogin() + $routes);
}

function mnGateway(): MonnifyGateway
{
    return app(MonnifyGateway::class);
}

function mnTransferRequest(): TransferRequest
{
    return new TransferRequest('STL-MN-1', 350000, 'Payout', new PayoutDestination('0123456789', 'JOHN DOE', '058'));
}

function mnPaidBody(array $override = []): array
{
    return mnOk(array_merge([
        'transactionReference' => 'MNFY|20|2026|000001',
        'paymentReference' => 'MEDMART-1-abc',
        'amountPaid' => 2500,
        'totalPayable' => 2500,
        'settlementAmount' => 2460.5,
        'paymentStatus' => 'PAID',
        'currency' => 'NGN',
    ], $override));
}

beforeEach(fn () => Cache::flush());

it('is configured from the environment and reports sandbox mode', function () {
    expect(mnGateway()->isConfigured())->toBeTrue()
        ->and(mnGateway()->isConfiguredFor(GatewayRole::Collections))->toBeTrue()
        ->and(mnGateway()->isConfiguredFor(GatewayRole::Payouts))->toBeTrue()
        ->and(mnGateway()->isTestMode())->toBeTrue()
        ->and(mnGateway()->configurationWarnings())->toBe([]);
});

it('reports missing credentials and treats a missing wallet as payouts-only', function () {
    config(['services.monnify.wallet_account_number' => '']);

    expect(mnGateway()->isConfiguredFor(GatewayRole::Collections))->toBeTrue()
        ->and(mnGateway()->isConfiguredFor(GatewayRole::Payouts))->toBeFalse()
        ->and(mnGateway()->configurationWarnings()[0])->toContain('MONNIFY_WALLET_ACCOUNT_NUMBER');

    config(['services.monnify.secret_key' => '']);

    expect(mnGateway()->isConfigured())->toBeFalse()
        ->and(mnGateway()->missingConfiguration())->toBe(['MONNIFY_SECRET_KEY']);
});

it('logs in with basic auth, then reuses the cached token', function () {
    mnFake(['*/api/v2/disbursements/wallet-balance*' => Http::response(mnOk(['availableBalance' => 10]))]);

    mnGateway()->balanceKobo();
    mnGateway()->balanceKobo();

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v1/auth/login')
        && $r->hasHeader('Authorization', 'Basic ' . base64_encode('MK_TEST_KEY:91MUDL9N6U3BQRXBQ2PJ9M0PW4J22M1Y')));
});

it('logs in again once when Monnify answers 401', function () {
    Http::fake([
        '*/api/v1/auth/login' => Http::sequence()
            ->push(mnOk(['accessToken' => 'old', 'expiresIn' => 3600]))
            ->push(mnOk(['accessToken' => 'new', 'expiresIn' => 3600])),
        '*/api/v2/disbursements/wallet-balance*' => Http::sequence()
            ->push(['error' => 'expired'], 401)
            ->push(mnOk(['availableBalance' => 5])),
    ]);

    expect(mnGateway()->balanceKobo())->toBe(500);
});

it('creates a checkout with the amount in naira, the contract code and the customer name', function () {
    mnFake(['*/api/v1/merchant/transactions/init-transaction' => Http::response(mnOk([
        'transactionReference' => 'MNFY|20|2026|000001',
        'paymentReference' => 'MEDMART-1-abc',
        'checkoutUrl' => 'https://sandbox.sdk.monnify.com/checkout/MNFY|20|2026|000001',
    ]))]);

    $session = mnGateway()->initializeCharge('MEDMART-1-abc', 150050, 'ada@example.com', ['order_id' => 7, 'customer_name' => 'Ada Obi'], 'https://app.test/cb');

    expect($session->authorizationUrl)->toContain('checkout')
        ->and($session->reference)->toBe('MEDMART-1-abc')
        ->and($session->gatewayReference)->toBe('MNFY|20|2026|000001')
        ->and($session->referenceIsTransactionId)->toBeTrue();

    Http::assertSent(function (Request $r) {
        return str_ends_with($r->url(), '/init-transaction')
            && $r['amount'] === 1500.5
            && $r['customerName'] === 'Ada Obi'
            && $r['customerEmail'] === 'ada@example.com'
            && $r['paymentReference'] === 'MEDMART-1-abc'
            && $r['contractCode'] === 'CONTRACT-1'
            && $r['currencyCode'] === 'NGN'
            && $r['redirectUrl'] === 'https://app.test/cb'
            && $r['metaData'] === ['order_id' => '7']
            && $r->hasHeader('Authorization', 'Bearer tok-1');
    });
});

it('derives a customer name from the email when none is supplied', function () {
    mnFake(['*/init-transaction' => Http::response(mnOk(['transactionReference' => 'MNFY|1', 'paymentReference' => 'R1', 'checkoutUrl' => 'https://x/y']))]);

    mnGateway()->initializeCharge('R1', 100000, 'ada.obi@example.com');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/init-transaction') && $r['customerName'] === 'Ada Obi');
});

it('refuses a checkout whose returned payment reference was altered', function () {
    mnFake(['*/init-transaction' => Http::response(mnOk(['transactionReference' => 'MNFY|1', 'paymentReference' => 'SOMETHING-ELSE', 'checkoutUrl' => 'https://x/y']))]);

    expect(fn () => mnGateway()->initializeCharge('R1', 100000, 'a@b.co'))->toThrow(GatewayException::class);
});

it('verifies a paid transaction by payment reference and derives the fee from the settlement amount', function () {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody())]);

    $charge = mnGateway()->verifyCharge('MEDMART-1-abc');

    expect($charge->state)->toBe(ChargeState::Success)
        ->and($charge->amountKobo)->toBe(250000)
        ->and($charge->feeKobo)->toBe(3950)
        ->and($charge->gatewayReference)->toBe('MNFY|20|2026|000001')
        ->and($charge->currency)->toBe('NGN');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'paymentReference=MEDMART-1-abc'));
});

it('maps every documented payment status', function (string $status, ChargeState $expected) {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody(['paymentStatus' => $status]))]);

    expect(mnGateway()->verifyCharge('MEDMART-1-abc')->state)->toBe($expected);
})->with([
    ['PAID', ChargeState::Success],
    ['OVERPAID', ChargeState::Success],
    ['PENDING', ChargeState::Pending],
    ['PARTIALLY_PAID', ChargeState::Failed],
    ['FAILED', ChargeState::Failed],
    ['CANCELLED', ChargeState::Failed],
    ['REVERSED', ChargeState::Failed],
    ['EXPIRED', ChargeState::Failed],
    ['ABANDONED', ChargeState::Failed],
]);

it('fulfils an overpaid transaction only for the amount that was due', function () {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody(['paymentStatus' => 'OVERPAID', 'amountPaid' => 3000, 'totalPayable' => 2500]))]);

    expect(mnGateway()->verifyCharge('MEDMART-1-abc')->amountKobo)->toBe(250000);
});

it('does not trust a result that belongs to a different payment reference', function () {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody(['paymentReference' => 'OTHER']))]);

    expect(mnGateway()->verifyCharge('MEDMART-1-abc')->state)->toBe(ChargeState::Failed);
});

it('treats an unknown payment reference as pending rather than failed', function () {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnFail('Could not find transaction', '99'), 404)]);

    expect(mnGateway()->verifyCharge('MEDMART-9-zzz')->state)->toBe(ChargeState::Pending);
});

it('refunds the full amount using the Monnify transaction reference', function () {
    mnFake([
        '*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody()),
        '*/api/v1/refunds/initiate-refund' => Http::response(mnOk(['refundReference' => 'RF-MEDMART-1-abc', 'refundStatus' => 'IN_PROGRESS'])),
    ]);

    mnGateway()->refundCharge('MEDMART-1-abc', null, 'Customer requested');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/initiate-refund')
        && $r['transactionReference'] === 'MNFY|20|2026|000001'
        && $r['refundReference'] === 'RF-MEDMART-1-abc'
        && $r['refundAmount'] === 2500.0
        && $r['refundReason'] === 'Customer requested'
        && mb_strlen($r['customerNote']) <= 16);
});

it('refuses to refund amounts below the Monnify minimum', function () {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody(['amountPaid' => 50, 'totalPayable' => 50]))]);

    expect(fn () => mnGateway()->refundCharge('MEDMART-1-abc', 'MNFY|1', 'x'))->toThrow(GatewayException::class);
});

it('refuses to refund a payment that is not paid', function () {
    mnFake(['*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody(['paymentStatus' => 'PENDING']))]);

    expect(fn () => mnGateway()->refundCharge('MEDMART-1-abc', 'MNFY|1', 'x'))->toThrow(GatewayException::class);
});

it('reports an already refunded transaction as such', function () {
    mnFake([
        '*/api/v2/merchant/transactions/query*' => Http::response(mnPaidBody()),
        '*/initiate-refund' => Http::response(mnFail('Duplicate refund reference', 'R4'), 400),
    ]);

    try {
        mnGateway()->refundCharge('MEDMART-1-abc', null, 'x');
        $this->fail('Expected an exception');
    } catch (GatewayException $exception) {
        expect($exception->isAlreadyRefunded())->toBeTrue();
    }
});

it('validates a bank account and adopts the registered name when it still matches', function () {
    mnFake(['*/api/v1/disbursements/account/validate*' => Http::response(mnOk(['accountNumber' => '0123456789', 'accountName' => 'DOE JOHN A', 'bankCode' => '058']))]);

    $prepared = mnGateway()->prepareDestination(new PayoutDestination('0123456789', 'JOHN A DOE', '058'));

    expect($prepared->accountName)->toBe('DOE JOHN A');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'accountNumber=0123456789') && str_contains($r->url(), 'bankCode=058'));
});

it('refuses a destination whose registered name no longer matches', function () {
    mnFake(['*/api/v1/disbursements/account/validate*' => Http::response(mnOk(['accountNumber' => '0123456789', 'accountName' => 'COMPLETELY DIFFERENT PERSON']))]);

    expect(fn () => mnGateway()->prepareDestination(new PayoutDestination('0123456789', 'JOHN A DOE', '058')))->toThrow(GatewayException::class);
});

it('reads the wallet balance in kobo and needs the wallet number', function () {
    mnFake(['*/api/v2/disbursements/wallet-balance*' => Http::response(mnOk(['availableBalance' => 1234.56]))]);

    expect(mnGateway()->balanceKobo())->toBe(123456);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'accountNumber=9876543210'));

    config(['services.monnify.wallet_account_number' => '']);

    expect(fn () => mnGateway()->balanceKobo())->toThrow(GatewayException::class);
});

it('submits a transfer with the wallet as source and reports success', function () {
    mnFake(['*/api/v2/disbursements/single' => Http::response(mnOk(['amount' => 3500, 'reference' => 'STL-MN-1', 'status' => 'SUCCESS', 'dateCreated' => '2026-11-20']))]);

    $result = mnGateway()->initiateTransfer(mnTransferRequest());

    expect($result->state)->toBe(TransferState::Success)
        ->and($result->amountKobo)->toBe(350000);

    Http::assertSent(function (Request $r) {
        return str_ends_with($r->url(), '/api/v2/disbursements/single')
            && $r['amount'] === 3500.0
            && $r['reference'] === 'STL-MN-1'
            && $r['destinationBankCode'] === '058'
            && $r['destinationAccountNumber'] === '0123456789'
            && $r['destinationAccountName'] === 'JOHN DOE'
            && $r['sourceAccountNumber'] === '9876543210'
            && $r['currency'] === 'NGN'
            && $r['async'] === false;
    });
});

it('maps every documented transfer status', function (string $status, TransferState $expected) {
    mnFake(['*/api/v2/disbursements/single' => Http::response(mnOk(['amount' => 3500, 'reference' => 'STL-MN-1', 'status' => $status]))]);

    expect(mnGateway()->initiateTransfer(mnTransferRequest())->state)->toBe($expected);
})->with([
    ['SUCCESS', TransferState::Success],
    ['PENDING', TransferState::Pending],
    ['IN_PROGRESS', TransferState::Pending],
    ['AWAITING_PROCESSING', TransferState::Pending],
    ['FAILED', TransferState::Failed],
    ['REVERSED', TransferState::Reversed],
    ['PENDING_AUTHORIZATION', TransferState::ActionRequired],
    ['OTP_EMAIL_DISPATCH_FAILED', TransferState::ActionRequired],
]);

it('treats a failed transfer caused by a low wallet as insufficient balance, not a final failure', function () {
    mnFake(['*/api/v2/disbursements/single' => Http::response(mnOk(['amount' => 3500, 'reference' => 'STL-MN-1', 'status' => 'FAILED', 'comment' => 'You do not have sufficient balance']))]);

    expect(fn () => mnGateway()->initiateTransfer(mnTransferRequest()))
        ->toThrow(fn (GatewayException $e) => $e->isInsufficientBalance());
});

it('classifies transfer errors conservatively', function (int $http, array $body, string $kind) {
    mnFake(['*/api/v2/disbursements/single' => Http::response($body, $http)]);

    try {
        mnGateway()->initiateTransfer(mnTransferRequest());
        $this->fail('Expected an exception');
    } catch (GatewayException $exception) {
        expect(match ($kind) {
            'insufficient' => $exception->isInsufficientBalance(),
            'duplicate' => $exception->isDuplicateReference(),
            'definitive' => ! $exception->isAmbiguous() && ! $exception->isInsufficientBalance() && ! $exception->isDuplicateReference(),
            default => $exception->isAmbiguous(),
        })->toBeTrue();
    }
})->with([
    'insufficient wallet balance' => [400, [...mnFail('Insufficient wallet balance', 'D04')], 'insufficient'],
    'duplicate reference' => [400, [...mnFail('Duplicate transaction reference', 'D05')], 'duplicate'],
    'invalid destination account' => [400, [...mnFail('Invalid account', 'D03')], 'definitive'],
    'transaction could not be processed' => [400, [...mnFail('Could not be processed', 'D01')], 'definitive'],
    'unexpected error means requery' => [400, [...mnFail('Unexpected error', '99')], 'ambiguous'],
    'unauthorised ip' => [400, [...mnFail('Unauthorized access', 'D06')], 'ambiguous'],
    'unknown client error' => [400, [...mnFail('Something new', 'X1')], 'ambiguous'],
    'server error' => [500, [...mnFail('boom', '99')], 'ambiguous'],
]);

it('maps requery results for transfers by status', function (string $status, TransferState $expected) {
    mnFake(['*/api/v2/disbursements/single/summary*' => Http::response(mnOk([
        'amount' => 3500,
        'reference' => 'STL-MN-1',
        'status' => $status,
        'transactionReference' => 'MFDS|20|001',
        'totalFee' => 20,
    ]))]);

    $result = mnGateway()->verifyTransfer('STL-MN-1');

    expect($result->state)->toBe($expected)
        ->and($result->gatewayReference)->toBe('MFDS|20|001')
        ->and($result->amountKobo)->toBe(350000);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'reference=STL-MN-1'));
})->with([
    ['SUCCESS', TransferState::Success],
    ['FAILED', TransferState::Failed],
    ['REVERSED', TransferState::Reversed],
    ['PENDING', TransferState::Pending],
    ['IN_PROGRESS', TransferState::Pending],
]);

it('returns null for an unknown transfer reference', function () {
    mnFake(['*/api/v2/disbursements/single/summary*' => Http::response(mnFail('Transaction does not exist', 'D02'), 400)]);

    expect(mnGateway()->verifyTransfer('UNKNOWN'))->toBeNull();
});

it('rejects a requery response for a different transfer reference', function () {
    mnFake(['*/api/v2/disbursements/single/summary*' => Http::response(mnOk(['amount' => 1, 'reference' => 'OTHER', 'status' => 'SUCCESS']))]);

    expect(fn () => mnGateway()->verifyTransfer('STL-MN-1'))->toThrow(GatewayException::class);
});

it('lists banks and parses payout webhooks into a requery request', function () {
    mnFake(['*/api/v1/banks' => Http::response(mnOk([['name' => 'GTBank', 'code' => '058'], ['name' => 'Moniepoint', 'code' => '50515']]))]);

    expect(mnGateway()->listBanks())->toBe([['code' => '058', 'name' => 'GTBank'], ['code' => '50515', 'name' => 'Moniepoint']]);

    $parsed = mnGateway()->parseTransferWebhook('FAILED_DISBURSEMENT', ['reference' => 'STL-MN-1', 'status' => 'FAILED']);

    expect($parsed->reference)->toBe('STL-MN-1')
        ->and($parsed->result)->toBeNull()
        ->and(mnGateway()->parseTransferWebhook('SUCCESSFUL_TRANSACTION', ['reference' => 'x']))->toBeNull();
});
