<?php

declare(strict_types=1);

use App\Filament\Pages\Controls;
use App\Filament\Pages\PaymentGateways;
use App\Filament\Widgets\SettlementsTable;
use App\Models\Bank;
use App\Models\BankGatewayCode;
use App\Models\Pharmacy;
use App\Models\Settlement;
use App\Models\SettlementAccount;
use App\Models\User;
use App\Payments\Enums\Gateway;
use App\Payments\Enums\GatewayRole;
use App\Payments\Exceptions\GatewayException;
use App\Payments\GatewayManager;
use App\Payments\GatewaySettings;
use App\Settlement\Enums\AccountStatus;
use App\Settlement\Enums\SettlementStatus;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

function maAdmin(): User
{
    return User::factory()->create(['is_super_admin' => true, 'pharmacy_id' => null, 'role' => null]);
}

function maLogin(): array
{
    return ['*/api/v1/auth/login' => Http::response([
        'requestSuccessful' => true, 'responseMessage' => 'success', 'responseCode' => '0',
        'responseBody' => ['accessToken' => 'tok', 'expiresIn' => 3600],
    ])];
}

function maOk(array $body): array
{
    return ['requestSuccessful' => true, 'responseMessage' => 'success', 'responseCode' => '0', 'responseBody' => $body];
}

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel('admin');
});

it('shows Monnify with its webhook URL on the Payment Gateways page', function () {
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)
        ->assertSuccessful()
        ->assertSee('Monnify')
        ->assertSee('/api/v1/webhooks/monnify');
});

it('lists missing Monnify credentials and warns when only the wallet is missing', function () {
    config(['services.monnify.secret_key' => '', 'services.monnify.contract_code' => '']);
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)->assertSee('MONNIFY_SECRET_KEY')->assertSee('MONNIFY_CONTRACT_CODE');

    config(['services.monnify.secret_key' => 'k', 'services.monnify.contract_code' => 'c', 'services.monnify.wallet_account_number' => '']);

    Livewire::test(PaymentGateways::class)->assertSee('MONNIFY_WALLET_ACCOUNT_NUMBER');
});

it('allows Monnify for collections without a wallet but not for payouts', function () {
    config(['services.monnify.wallet_account_number' => '']);
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)
        ->assertViewHas('cards', function (array $cards): bool {
            $monnify = collect($cards)->firstWhere('key', 'monnify');

            return $monnify['ready'] === ['collections' => true, 'payouts' => false];
        })
        ->callAction('switchGateway', ['reason' => 'collections only'], ['role' => 'collections', 'gateway' => 'monnify'])
        ->callAction('switchGateway', ['reason' => 'payouts too'], ['role' => 'payouts', 'gateway' => 'monnify']);

    expect(app(GatewaySettings::class)->active(GatewayRole::Collections))->toBe(Gateway::Monnify)
        ->and(app(GatewaySettings::class)->active(GatewayRole::Payouts))->toBe(Gateway::Paystack);
});

it('switches payouts to Monnify once the wallet is configured and records it', function () {
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)
        ->callAction('switchGateway', ['reason' => 'Lower payout fees'], ['role' => 'payouts', 'gateway' => 'monnify'])
        ->assertNotified();

    expect(app(GatewaySettings::class)->active(GatewayRole::Payouts))->toBe(Gateway::Monnify)
        ->and(app(GatewayManager::class)->payouts()->gateway())->toBe(Gateway::Monnify);

    Livewire::test(PaymentGateways::class)->assertSee('Lower payout fees');
});

it('fails loudly when Monnify is the payout gateway but its wallet disappears', function () {
    app(GatewaySettings::class)->switchTo(GatewayRole::Payouts, Gateway::Monnify, null, 'test', true);
    config(['services.monnify.wallet_account_number' => '']);

    expect(fn () => app(GatewayManager::class)->payouts())->toThrow(GatewayException::class);
    expect(app(GatewayManager::class)->collections()->gateway())->toBe(Gateway::Paystack);
});

it('tests the Monnify connection with the wallet balance when payouts are ready', function () {
    Http::fake(maLogin() + ['*/api/v2/disbursements/wallet-balance*' => Http::response(maOk(['availableBalance' => 4200.5]))]);
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)->call('testConnection', 'monnify')->assertSee('Connected in')->assertSee('4,200.50');
});

it('tests the Monnify connection without a wallet by calling an authenticated endpoint', function () {
    config(['services.monnify.wallet_account_number' => '']);
    Http::fake(maLogin() + ['*/api/v1/banks' => Http::response(maOk([['name' => 'GTBank', 'code' => '058']]))]);
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)->call('testConnection', 'monnify')->assertSee('Connected in')->assertDontSee('Balance:');
});

it('reports bad Monnify credentials on the connection test without throwing', function () {
    Http::fake(['*/api/v1/auth/login' => Http::response(['requestSuccessful' => false, 'responseMessage' => 'Unauthorized', 'responseCode' => '99'], 401)]);
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)->call('testConnection', 'monnify')->assertSuccessful()->assertSee('rejected the API credentials');
});

it('syncs Monnify bank codes by name and keeps unmatched banks on their default code', function () {
    Bank::query()->create(['name' => 'Guaranty Trust Bank', 'code' => '058', 'is_active' => true]);
    Bank::query()->create(['name' => 'Moniepoint MFB', 'code' => '999999', 'is_active' => true]);
    Bank::query()->create(['name' => 'Unknown Thrift Society', 'code' => '777', 'is_active' => true]);

    Http::fake(maLogin() + ['*/api/v1/banks' => Http::response(maOk([
        ['name' => 'Guaranty Trust Bank', 'code' => '058'],
        ['name' => 'Moniepoint Microfinance Bank', 'code' => '50515'],
    ]))]);
    $this->actingAs(maAdmin());

    Livewire::test(PaymentGateways::class)->callAction('syncBankCodes', [], ['gateway' => 'monnify'])->assertNotified('Bank codes synced');

    $codes = BankGatewayCode::query()->where('gateway', 'monnify')->pluck('code', 'bank_id');

    expect($codes)->toHaveCount(2)
        ->and($codes[Bank::query()->where('name', 'Moniepoint MFB')->value('id')])->toBe('50515');
});

it('shows Monnify, its mode and wallet balance on the Controls page', function () {
    app(GatewaySettings::class)->switchTo(GatewayRole::Payouts, Gateway::Monnify, null, 'test', true);
    Http::fake(maLogin() + ['*/api/v2/disbursements/wallet-balance*' => Http::response(maOk(['availableBalance' => 800]))]);
    $this->actingAs(maAdmin());

    Livewire::test(Controls::class)->assertSee('Monnify TEST mode')->assertSee('Monnify payout balance')->assertSee('800.00');
});

it('reports Monnify on the console gateway endpoint and lists settlements filterable by it', function () {
    app(GatewaySettings::class)->switchTo(GatewayRole::Payouts, Gateway::Monnify, null, 'test', true);
    Http::fake(maLogin() + ['*/api/v2/disbursements/wallet-balance*' => Http::response(maOk(['availableBalance' => 10]))]);
    Sanctum::actingAs(maAdmin(), ['*']);

    $this->getJson('/api/v1/admin/settlement/gateway')
        ->assertOk()
        ->assertJsonPath('data.gateway', 'monnify')
        ->assertJsonPath('data.gateway_label', 'Monnify')
        ->assertJsonPath('data.balance_kobo', 1000);

    $pharmacy = Pharmacy::factory()->create();
    $bank = Bank::query()->create(['name' => 'Guaranty Trust Bank', 'code' => '058', 'is_active' => true]);
    $account = new SettlementAccount();
    $account->forceFill(['pharmacy_id' => $pharmacy->id, 'bank_id' => $bank->id, 'bank_name' => 'GTB', 'account_number' => '0123456789', 'account_name' => 'X', 'status' => AccountStatus::Approved])->save();

    foreach (['monnify' => 'STL-MON-1', 'nomba' => 'STL-NOM-1'] as $gateway => $reference) {
        $settlement = new Settlement();
        $settlement->forceFill([
            'pharmacy_id' => $pharmacy->id, 'settlement_account_id' => $account->id, 'reference' => $reference, 'amount' => 10,
            'status' => SettlementStatus::Settled, 'gross_kobo' => 1000, 'fee_kobo' => 0, 'adjustment_kobo' => 0, 'net_kobo' => 1000,
            'attempts' => 1, 'gateway' => $gateway,
        ])->save();
    }

    $this->actingAs(maAdmin());

    Livewire::test(SettlementsTable::class)
        ->filterTable('gateway', 'monnify')
        ->assertSee('STL-MON-1')
        ->assertDontSee('STL-NOM-1');
});

it('serves the Monnify webhook route', function () {
    $this->postJson('/api/v1/webhooks/monnify', [])->assertStatus(401);
});
