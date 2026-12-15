<?php

use Illuminate\Support\Carbon;
use Itsmurumba\Mpesa\MpesaManager;

function pullMpesa()
{
    return (new MpesaManager())->for('tenant-x', [
        'lipaNaMpesaShortcode' => '600000',
        'callBackURL' => 'https://tenant.test/callback',
    ]);
}

it('registers the short code, using the configured callback URL by default', function () {
    pullMpesa()->pullTransactionsRegister('254722000000');
    pullMpesa()->pullTransactionsRegister('254722000000', 'https://tenant.test/pull');

    [$default, $custom] = darajaRequests();
    expect($default->method())->toBe('POST');
    expect($default->url())->toBe('https://example.test/pulltransactions/v1/register');
    expect($default->data())->toBe([
        'ShortCode' => '600000',
        'RequestType' => 'Pull',
        'NominatedNumber' => '254722000000',
        'CallBackURL' => 'https://tenant.test/callback',
    ]);
    expect($custom->data()['CallBackURL'])->toBe('https://tenant.test/pull');
});

it('queries transactions from the given offset', function () {
    pullMpesa()->pullTransactionsQuery(Carbon::parse('2026-12-01 08:36:00'), '2026-12-02 10:10:00', 100);

    $request = darajaRequests()[0];
    expect($request->method())->toBe('POST');
    expect($request->url())->toBe('https://example.test/pulltransactions/v1/query');
    expect(json_decode($request->body(), true))->toBe([
        'ShortCode' => '600000',
        'StartDate' => '2026-12-01 08:36:00',
        'EndDate' => '2026-12-02 10:10:00',
        'OffSetValue' => '100',
    ]);
});
