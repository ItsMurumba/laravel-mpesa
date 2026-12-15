<?php

use Itsmurumba\Mpesa\MpesaManager;

function businessMpesa()
{
    return (new MpesaManager())->for('tenant-x', [
        'initiatorUsername' => 'tenant-operator',
        'securityCredential' => 'pre-encrypted-credential',
    ]);
}

it('sends the b2b operator as Initiator', function () {
    businessMpesa()->b2bPayment('BusinessPayBill', 100, '600000', 'ACC-1', 'Supplies');

    $request = darajaRequests()[0];
    expect($request->url())->toBe('https://example.test/mpesa/b2b/v1/paymentrequest');
    expect($request->data())
        ->toHaveKey('Initiator', 'tenant-operator')
        ->not->toHaveKey('InitiatorName');
});

it('sends b2c payments to v3 with the given originator conversation ID', function () {
    businessMpesa()->b2cPayment('BusinessPayment', 100, '254700000000', 'Refund', '', 'payout-42');

    $request = darajaRequests()[0];
    expect($request->url())->toBe('https://example.test/mpesa/b2c/v3/paymentrequest');
    expect($request->data())->toHaveKey('OriginatorConversationID', 'payout-42');
});

it('generates a different originator conversation ID for each b2c payment when none is given', function () {
    $mpesa = businessMpesa();
    $mpesa->b2cPayment('BusinessPayment', 100, '254700000000', 'Refund');
    $mpesa->b2cPayment('BusinessPayment', 100, '254700000000', 'Refund');

    [$first, $second] = array_map(fn ($request) => $request->data()['OriginatorConversationID'] ?? null, darajaRequests());
    expect($first)->not->toBeEmpty()->not->toBe($second);
});
