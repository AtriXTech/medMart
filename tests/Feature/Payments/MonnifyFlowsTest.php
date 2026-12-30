<?php

declare(strict_types=1);

use App\Enums\FulfillmentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Bank;
use App\Models\BankGatewayCode;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Pharmacy;
use App\Models\Settlement;
use App\Models\SettlementAccount;
use App\Models\SubscriptionPlan;
use App\Payments\ChargeSettler;
use App\Payments\Enums\Gateway;
use App\Payments\Enums\GatewayRole;
use App\Payments\Gateways\Monnify\MonnifySignature;
use App\Payments\GatewaySettings;
use App\Services\Billing\PharmacySubscriptionService;
use App\Services\Payments\PaymentService;
use App\Settlement\Enums\AccountStatus;
use App\Settlement\Enums\SettlementStatus;
use App\Settlement\Exceptions\InsufficientBalanceException;
use App\Settlement\Jobs\ProcessTransferEventJob;
use App\Settlement\Services\PaymentRefundService;
use App\Settlement\Services\PaymentSettlementRecorder;
use App\Settlement\Services\TransferEventProcessor;
use App\Settlement\Services\TransferService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

function mfOk(array $body): array
{
    return ['requestSuccessful' => true, 'responseMessage' => 'success', 'responseCode' => '0', 'responseBody' => $body];
}

function mfFail(string $message, string $code): array
{
    return ['requestSuccessful' => false, 'responseMessage' => $message, 'responseCode' => $code];
}

function mfLogin(): array
{
    return ['*/api/v1/auth/login' => Http::response(mfOk(['accessToken' => 'tok', 'expiresIn' => 3600]))];
}

function mfUse(GatewayRole ...$roles): void
{
    foreach ($roles ?: GatewayRole::cases() as $role) {
        app(GatewaySettings::class)->switchTo($role, Gateway::Monnify, null, 'test', true);
    }
}

function mfInitFor(string $paymentReference, string $ref = 'MNFY|20|2026|000001'): void
{
    Http::fake(mfLogin() + ['*/init-transaction' => function (Request $request) use ($ref) {
        return Http::response(mfOk([
            'transactionReference' => $ref,
            'paymentReference' => $request['paymentReference'],
            'checkoutUrl' => 'https://sandbox.sdk.monnify.com/checkout/abc',
        ]));
    }]);
}

function mfStatus(string $reference, string $status = 'PAID', float $paid = 2500, float $settlement = 2460.5): array
{
    return ['*/api/v2/merchant/transactions/query*' => Http::response(mfOk([
        'transactionReference' => 'MNFY|20|2026|000001',
        'paymentReference' => $reference,
        'amountPaid' => $paid,
        'totalPayable' => 2500,
        'settlementAmount' => $settlement,
        'paymentStatus' => $status,
        'currency' => 'NGN',
    ]))];
}

function mfOrder(float $total = 2500.00): Order
{
    $pharmacy = Pharmacy::factory()->create();
    $customer = Customer::factory()->create(['name' => 'Ada Obi']);

    $order = new Order();
    $order->forceFill([
        'pharmacy_id' => $pharmacy->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::PendingPayment,
        'subtotal' => $total,
        'total' => $total,
        'fulfillment_type' => FulfillmentType::Pickup,
        'delivery_address' => 'Test address',
    ])->saveQuietly();

    return $order->fresh();
}

function mfSettlement(string $status = 'pending', ?string $gateway = null): Settlement
{
    $pharmacy = Pharmacy::factory()->create(['name' => 'Green Cross Pharmacy']);
    $bank = Bank::query()->create(['name' => 'Guaranty Trust Bank', 'code' => '058', 'is_active' => true]);

    $account = new SettlementAccount();
    $account->forceFill([
        'pharmacy_id' => $pharmacy->id,
        'bank_id' => $bank->id,
        'bank_name' => 'Guaranty Trust Bank',
        'account_number' => '0123456789',
        'account_name' => 'GREEN CROSS PHARMACY',
        'status' => AccountStatus::Approved,
        'approved_at' => now(),
    ])->save();

    $settlement = new Settlement();
    $settlement->forceFill([
        'pharmacy_id' => $pharmacy->id,
        'settlement_account_id' => $account->id,
        'reference' => 'STL-MF-0001',
        'amount' => 3500.00,
        'status' => SettlementStatus::from($status),
        'gross_kobo' => 360000,
        'fee_kobo' => 10000,
        'adjustment_kobo' => 0,
        'net_kobo' => 350000,
        'attempts' => $status === 'processing' ? 1 : 0,
        'gateway' => $gateway,
    ])->save();

    return $settlement->fresh();
}

function mfPayoutFakes(array $overrides = []): array
{
    return mfLogin() + $overrides + [
        '*/api/v2/disbursements/wallet-balance*' => Http::response(mfOk(['availableBalance' => 100000])),
        '*/api/v1/disbursements/account/validate*' => Http::response(mfOk(['accountNumber' => '0123456789', 'accountName' => 'GREEN CROSS PHARMACY', 'bankCode' => '058'])),
    ];
}

function mfSummary(string $status, float $amount = 3500): array
{
    return ['*/api/v2/disbursements/single/summary*' => Http::response(mfOk([
        'amount' => $amount,
        'reference' => 'STL-MF-0001',
        'status' => $status,
        'transactionReference' => 'MFDS|20|001',
    ]))];
}

function mfWebhook(object $test, string $event, array $data, ?string $secret = '91MUDL9N6U3BQRXBQ2PJ9M0PW4J22M1Y', array $server = [])
{
    $body = json_encode(['eventType' => $event, 'eventData' => $data]);
    $headers = ['CONTENT_TYPE' => 'application/json'] + $server;

    if ($secret !== null) {
        $headers['HTTP_MONNIFY_SIGNATURE'] = MonnifySignature::compute($body, $secret);
    }

    return $test->call('POST', '/api/v1/webhooks/monnify', [], [], [], $headers, $body);
}

beforeEach(function () {
    Cache::flush();
    Queue::fake();
});

it('starts a customer checkout on Monnify and stores Monnify\'s transaction reference', function () {
    mfUse(GatewayRole::Collections);
    mfInitFor('x');

    $result = app(PaymentService::class)->initiate(mfOrder());
    $payment = Payment::query()->withoutGlobalScopes()->where('reference', $result['reference'])->first();

    expect($result['authorization_url'])->toContain('monnify.com')
        ->and($payment->gateway)->toBe('monnify')
        ->and($payment->gateway_reference)->toBe('MNFY|20|2026|000001')
        ->and($payment->status)->toBe(PaymentStatus::Unpaid);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/init-transaction')
        && $r['amount'] === 2500.0
        && $r['customerName'] === 'Ada Obi'
        && $r['paymentReference'] === $result['reference']);
});

it('marks the payment paid only after Monnify confirms PAID for the right amount', function () {
    mfUse(GatewayRole::Collections);
    $order = mfOrder();
    mfInitFor('x');
    $reference = app(PaymentService::class)->initiate($order)['reference'];

    Http::fake(mfLogin() + mfStatus($reference));
    $outcome = app(PaymentService::class)->verifyPayment($order, $reference);

    $payment = Payment::query()->withoutGlobalScopes()->where('reference', $reference)->first();

    expect($outcome['status'])->toBe('success')
        ->and($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->gateway_reference)->toBe('MNFY|20|2026|000001')
        ->and($order->fresh()->status)->not->toBe(OrderStatus::PendingPayment);
});

it('rejects a partial payment and an amount mismatch', function (string $status, float $paid) {
    mfUse(GatewayRole::Collections);
    $order = mfOrder();
    mfInitFor('x');
    $reference = app(PaymentService::class)->initiate($order)['reference'];

    Http::fake(mfLogin() + mfStatus($reference, $status, $paid));
    $outcome = app(PaymentService::class)->verifyPayment($order, $reference);

    expect($outcome['status'])->toBe('failed')
        ->and(Payment::query()->withoutGlobalScopes()->where('reference', $reference)->first()->status)->toBe(PaymentStatus::Failed)
        ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
})->with([
    'partially paid' => ['PARTIALLY_PAID', 1000],
    'paid but wrong amount' => ['PAID', 100],
]);

it('reports pending while the customer has not completed payment', function () {
    mfUse(GatewayRole::Collections);
    $order = mfOrder();
    mfInitFor('x');
    $reference = app(PaymentService::class)->initiate($order)['reference'];

    Http::fake(mfLogin() + mfStatus($reference, 'PENDING', 0));

    expect(app(PaymentService::class)->verifyPayment($order, $reference)['status'])->toBe('pending')
        ->and(Payment::query()->withoutGlobalScopes()->where('reference', $reference)->first()->status)->toBe(PaymentStatus::Unpaid);
});

it('verifies a customer payment from every parameter name the Monnify redirect may use', function (string $parameter) {
    mfUse(GatewayRole::Collections);
    $order = mfOrder();
    mfInitFor('x');
    $reference = app(PaymentService::class)->initiate($order)['reference'];
    $value = $parameter === 'transactionReference' ? 'MNFY|20|2026|000001' : $reference;

    Sanctum::actingAs($order->customer, ['*']);
    Http::fake(mfLogin() + mfStatus($reference));

    $this->postJson('/api/v1/customer/payments/verify', [$parameter => $value])
        ->assertOk()
        ->assertJsonPath('status', 'success');
})->with(['reference', 'paymentReference', 'transactionReference']);

it('keeps verifying a Monnify payment on Monnify after collections move to Paystack', function () {
    mfUse(GatewayRole::Collections);
    $order = mfOrder();
    mfInitFor('x');
    $reference = app(PaymentService::class)->initiate($order)['reference'];

    app(GatewaySettings::class)->switchTo(GatewayRole::Collections, Gateway::Paystack, null, 'switch back', true);
    Http::fake(mfLogin() + mfStatus($reference));

    expect(app(PaymentService::class)->verifyPayment($order, $reference)['status'])->toBe('success');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'paystack'));
});

it('runs a subscription purchase end to end on Monnify', function () {
    mfUse(GatewayRole::Collections);
    $pharmacy = Pharmacy::factory()->create();
    $plan = SubscriptionPlan::factory()->create(['price' => 5000]);

    mfInitFor('x');
    $started = app(PharmacySubscriptionService::class)->initiate($pharmacy, $plan, 2);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/init-transaction') && $r['amount'] === 10000.0 && $r['customerName'] === $pharmacy->name);

    Http::fake(mfLogin() + ['*/api/v2/merchant/transactions/query*' => Http::response(mfOk([
        'transactionReference' => 'MNFY|20|2026|000001',
        'paymentReference' => $started['reference'],
        'amountPaid' => 10000,
        'totalPayable' => 10000,
        'settlementAmount' => 9900,
        'paymentStatus' => 'PAID',
        'currency' => 'NGN',
    ]))]);

    $outcome = app(PharmacySubscriptionService::class)->verifyPayment($pharmacy, $started['reference']);

    expect($outcome['status'])->toBe('success')
        ->and($pharmacy->fresh()->subscription->status)->toBe(SubscriptionStatus::Active);
});

it('records the gateway fee derived from the Monnify settlement amount', function () {
    $order = mfOrder();
    $payment = new Payment();
    $payment->forceFill([
        'pharmacy_id' => $order->pharmacy_id,
        'order_id' => $order->id,
        'reference' => 'MEDMART-REC-MF',
        'gateway' => 'monnify',
        'status' => PaymentStatus::Paid,
        'amount' => 2500,
        'paid_at' => now(),
    ])->saveQuietly();

    Http::fake(mfLogin() + mfStatus('MEDMART-REC-MF'));

    app(PaymentSettlementRecorder::class)->record($payment->id);

    $fresh = $payment->fresh();

    expect($fresh->gateway_fee_source)->toBe('gateway')
        ->and((int) $fresh->gateway_fee_kobo)->toBe(3950)
        ->and((int) $fresh->gross_kobo)->toBe(250000);
});

it('refunds a Monnify payment from the admin refund service', function () {
    $order = mfOrder();
    $payment = new Payment();
    $payment->forceFill([
        'pharmacy_id' => $order->pharmacy_id,
        'order_id' => $order->id,
        'reference' => 'MEDMART-RF-MF',
        'gateway' => 'monnify',
        'gateway_reference' => 'MNFY|20|2026|000001',
        'status' => PaymentStatus::Paid,
        'amount' => 2500,
        'paid_at' => now(),
        'settlement_status' => 'pending',
        'gross_kobo' => 250000,
        'gateway_fee_kobo' => 3950,
        'net_kobo' => 246050,
    ])->saveQuietly();

    Http::fake(mfLogin() + mfStatus('MEDMART-RF-MF') + ['*/initiate-refund' => Http::response(mfOk(['refundStatus' => 'IN_PROGRESS']))]);

    app(PaymentRefundService::class)->refund($payment->id, 'Customer request', null);

    expect($payment->fresh()->settlement_status)->toBe('refunded');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/initiate-refund') && $r['transactionReference'] === 'MNFY|20|2026|000001');
});

it('settles a charge from its payment reference for orders', function () {
    mfUse(GatewayRole::Collections);
    $order = mfOrder();
    mfInitFor('x');
    $reference = app(PaymentService::class)->initiate($order)['reference'];

    Http::fake(mfLogin() + mfStatus($reference));

    expect(app(ChargeSettler::class)->settle($reference))->toBeTrue()
        ->and(Payment::query()->withoutGlobalScopes()->where('reference', $reference)->first()->status)->toBe(PaymentStatus::Paid);
});

it('pays out through Monnify with the wallet as source and marks the settlement settled', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();
    BankGatewayCode::query()->create(['bank_id' => Bank::query()->value('id'), 'gateway' => 'monnify', 'code' => '000058']);

    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfOk(['amount' => 3500, 'reference' => 'STL-MF-0001', 'status' => 'SUCCESS']))]));

    app(TransferService::class)->initiate($settlement->id);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::Settled)
        ->and($settlement->fresh()->gateway)->toBe('monnify');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v2/disbursements/single')
        && $r['reference'] === 'STL-MF-0001'
        && $r['destinationBankCode'] === '000058'
        && $r['sourceAccountNumber'] === '9876543210'
        && $r['amount'] === 3500.0);
});

it('keeps a pending transfer processing and completes it only from a confirmed requery', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();

    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfOk(['amount' => 3500, 'reference' => 'STL-MF-0001', 'status' => 'PENDING']))]));
    app(TransferService::class)->initiate($settlement->id);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::Processing);

    Http::fake(mfLogin() + mfSummary('SUCCESS'));
    app(TransferEventProcessor::class)->handleWebhook(Gateway::Monnify, 'SUCCESSFUL_DISBURSEMENT', ['reference' => 'STL-MF-0001']);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::Settled)
        ->and($settlement->fresh()->gateway_reference)->toBe('MFDS|20|001');
});

it('does not act on a failed-disbursement webhook unless the requery agrees', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();
    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfOk(['amount' => 3500, 'reference' => 'STL-MF-0001', 'status' => 'IN_PROGRESS']))]));
    app(TransferService::class)->initiate($settlement->id);

    Http::fake(mfLogin() + mfSummary('IN_PROGRESS'));
    app(TransferEventProcessor::class)->handleWebhook(Gateway::Monnify, 'FAILED_DISBURSEMENT', ['reference' => 'STL-MF-0001']);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::Processing);
});

it('releases the funds when Monnify confirms the transfer failed or was reversed', function (string $status, SettlementStatus $expected) {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();
    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfOk(['amount' => 3500, 'reference' => 'STL-MF-0001', 'status' => 'PENDING']))]));
    app(TransferService::class)->initiate($settlement->id);

    Http::fake(mfLogin() + mfSummary($status));
    app(TransferEventProcessor::class)->handleWebhook(Gateway::Monnify, 'FAILED_DISBURSEMENT', ['reference' => 'STL-MF-0001']);

    expect($settlement->fresh()->status)->toBe($expected);
})->with([
    ['FAILED', SettlementStatus::Failed],
    ['REVERSED', SettlementStatus::Reversed],
]);

it('holds a transfer that is waiting for two factor authorisation instead of failing it', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();

    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfOk(['amount' => 3500, 'reference' => 'STL-MF-0001', 'status' => 'PENDING_AUTHORIZATION']))]));
    app(TransferService::class)->initiate($settlement->id);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::OnHold);
});

it('returns to pending and alerts when Monnify reports an insufficient wallet', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();

    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfFail('Insufficient wallet balance', 'D04'), 400)]));

    expect(fn () => app(TransferService::class)->initiate($settlement->id))->toThrow(InsufficientBalanceException::class);
    expect($settlement->fresh()->status)->toBe(SettlementStatus::Pending);
});

it('does not submit a transfer when the wallet balance is too low', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();

    Http::fake(mfLogin() + ['*/api/v2/disbursements/wallet-balance*' => Http::response(mfOk(['availableBalance' => 10]))]);

    expect(fn () => app(TransferService::class)->initiate($settlement->id))->toThrow(InsufficientBalanceException::class);
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/disbursements/single'));
});

it('leaves a transfer processing when Monnify answers with an unexpected error', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();

    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfFail('Unexpected error', '99'), 500)]));
    app(TransferService::class)->initiate($settlement->id);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::Processing);
});

it('fails the settlement only for a definitive rejection such as an invalid account', function () {
    mfUse(GatewayRole::Payouts);
    $settlement = mfSettlement();

    Http::fake(mfPayoutFakes(['*/api/v2/disbursements/single' => Http::response(mfFail('Invalid destination account', 'D03'), 400)]));
    app(TransferService::class)->initiate($settlement->id);

    expect($settlement->fresh()->status)->toBe(SettlementStatus::Failed);
});

it('rejects webhooks that are unsigned, wrongly signed, or sent when no secret is configured', function () {
    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'X'], null)->assertStatus(401);
    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'X'], 'wrong-secret')->assertStatus(401);

    config(['services.monnify.secret_key' => '']);

    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'X'], 'anything')->assertStatus(401);
});

it('only accepts webhooks from the allow-listed addresses when configured', function () {
    config(['services.monnify.webhook_allowed_ips' => '35.242.133.146, 10.0.0.1']);
    $settler = Mockery::mock(ChargeSettler::class);
    $settler->shouldReceive('settle')->andReturnTrue();
    $this->app->instance(ChargeSettler::class, $settler);

    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'X'])->assertStatus(403);
    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'X'], server: ['REMOTE_ADDR' => '35.242.133.146'])->assertOk();
});

it('settles a charge from a successful transaction webhook', function () {
    $settler = Mockery::mock(ChargeSettler::class);
    $settler->shouldReceive('settle')->once()->with('MEDMART-1-abc')->andReturnTrue();
    $this->app->instance(ChargeSettler::class, $settler);

    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'MEDMART-1-abc', 'paymentStatus' => 'PAID'])->assertOk();
});

it('returns a retryable error when charge processing fails', function () {
    $settler = Mockery::mock(ChargeSettler::class);
    $settler->shouldReceive('settle')->andThrow(new RuntimeException('boom'));
    $this->app->instance(ChargeSettler::class, $settler);

    mfWebhook($this, 'SUCCESSFUL_TRANSACTION', ['paymentReference' => 'MEDMART-1-abc'])->assertStatus(500);
});

it('queues disbursement webhooks for confirmation and ignores unrelated events', function () {
    mfWebhook($this, 'REVERSED_DISBURSEMENT', ['reference' => 'STL-MF-0001', 'status' => 'REVERSED'])->assertOk();

    Queue::assertPushed(ProcessTransferEventJob::class, fn (ProcessTransferEventJob $job) => $job->gateway === 'monnify' && $job->event === 'REVERSED_DISBURSEMENT');

    Queue::fake();
    mfWebhook($this, 'SETTLEMENT', ['settlementReference' => 'x'])->assertOk();
    Queue::assertNothingPushed();
});

it('raises a critical alert when Monnify reports a failed refund', function () {
    Log::spy();

    mfWebhook($this, 'FAILED_REFUND', ['refundReference' => 'RF-1', 'transactionReference' => 'MNFY|1'])->assertOk();

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => $level === 'critical' && str_contains($message, 'Monnify refund failed'))->once();
});
