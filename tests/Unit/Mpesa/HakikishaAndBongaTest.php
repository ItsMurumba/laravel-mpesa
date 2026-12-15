<?php

use Itsmurumba\Mpesa\MpesaManager;

function bongaMpesa()
{
    return (new MpesaManager())->for('tenant-x', [
        'lipaNaMpesaShortcode' => '600000',
        'callBackURL' => 'https://tenant.test/callback',
    ]);
}

it('looks up a paybill by default and a till when asked', function () {
    bongaMpesa()->queryOrganizationInfo('666677');
    bongaMpesa()->queryOrganizationInfo('123456', '2');

    [$paybill, $till] = darajaRequests();
    expect($paybill->method())->toBe('POST');
    expect($paybill->url())->toBe('https://example.test/sfcverify/v1/query/info');
    expect($paybill->data())->toBe(['IdentifierType' => '4', 'Identifier' => '666677']);
    expect($till->data())->toBe(['IdentifierType' => '2', 'Identifier' => '123456']);
});

it('gets the bonga points conversion', function () {
    bongaMpesa()->lipaNaBongaCalculate(100);

    $request = darajaRequests()[0];
    expect($request->url())->toBe('https://example.test/lipa/na/bonga/v2/api/v2/calculator/amount');
    expect($request->data())->toBe(['amount' => '100', 'shortcode' => '600000']);
});

it('requests a bonga payment, using the configured callback URL by default', function () {
    bongaMpesa()->lipaNaBongaPayment(50, '254722000000', 'INV-001');
    bongaMpesa()->lipaNaBongaPayment(50, '254722000000', 'INV-001', 'https://tenant.test/bonga');

    [$default, $custom] = darajaRequests();
    expect($default->url())->toBe('https://example.test/lipa/na/bonga/v2/api/v1/merchant-redemptions/initiate');
    expect($default->data())->toBe([
        'MerchantCode' => '600000',
        'AccountNumber' => 'INV-001',
        'Msisdn' => '254722000000',
        'Amount' => '50',
        'CallBackURL' => 'https://tenant.test/callback',
    ]);
    expect($custom->data()['CallBackURL'])->toBe('https://tenant.test/bonga');
});
