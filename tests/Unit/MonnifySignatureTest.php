<?php

declare(strict_types=1);

use App\Payments\Gateways\Monnify\MonnifySignature;

function monnifySampleBody(): string
{
    return '{"eventData":{"product":{"reference":"111222333","type":"OFFLINE_PAYMENT_AGENT"},"transactionReference":"MNFY|76|20211117154810|000001","paymentReference":"0.01462001097368737","paidOn":"17/11/2021 3:48:10 PM","paymentDescription":"Mockaroo Jesse","metaData":{},"destinationAccountInformation":{},"paymentSourceInformation":{},"amountPaid":78000,"totalPayable":78000,"offlineProductInformation":{"code":"41470","type":"DYNAMIC"},"cardDetails":{},"paymentMethod":"CASH","currency":"NGN","settlementAmount":77600,"paymentStatus":"PAID","customer":{"name":"Mockaroo Jesse","email":"111222333@ZZAMZ4WT4Y3E.monnify"}},"eventType":"SUCCESSFUL_TRANSACTION"}';
}

const MONNIFY_SAMPLE_SECRET = '91MUDL9N6U3BQRXBQ2PJ9M0PW4J22M1Y';
const MONNIFY_SAMPLE_HASH = 'f04fb635e04d71648bd3cc7999003da6861483342c856d05ddfa9b2dafacb873b0de1d0f8f67405d0010b4348b721c49fa171d317972618debba6b638aedcd3c';

it('reproduces the validation hash published in the Monnify documentation', function () {
    expect(MonnifySignature::compute(monnifySampleBody(), MONNIFY_SAMPLE_SECRET))->toBe(MONNIFY_SAMPLE_HASH);
});

it('accepts the published hash and rejects any other secret, body or empty value', function () {
    expect(MonnifySignature::matches(monnifySampleBody(), MONNIFY_SAMPLE_SECRET, MONNIFY_SAMPLE_HASH))->toBeTrue()
        ->and(MonnifySignature::matches(monnifySampleBody(), MONNIFY_SAMPLE_SECRET, strtoupper(MONNIFY_SAMPLE_HASH)))->toBeTrue()
        ->and(MonnifySignature::matches(monnifySampleBody(), 'another-secret', MONNIFY_SAMPLE_HASH))->toBeFalse()
        ->and(MonnifySignature::matches(monnifySampleBody() . ' ', MONNIFY_SAMPLE_SECRET, MONNIFY_SAMPLE_HASH))->toBeFalse()
        ->and(MonnifySignature::matches(monnifySampleBody(), MONNIFY_SAMPLE_SECRET, ''))->toBeFalse()
        ->and(MonnifySignature::matches(monnifySampleBody(), '', MONNIFY_SAMPLE_HASH))->toBeFalse()
        ->and(MonnifySignature::matches('', MONNIFY_SAMPLE_SECRET, MONNIFY_SAMPLE_HASH))->toBeFalse();
});
