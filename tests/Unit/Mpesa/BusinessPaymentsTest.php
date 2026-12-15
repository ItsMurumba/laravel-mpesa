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

it('sends reversals with the receiver type under the name Daraja uses', function () {
    businessMpesa()->reversals('QKA1B2C3D4', 100, '600000', '11', 'Refund');

    expect(darajaRequests()[0]->data())
        ->toHaveKey('RecieverIdentifierType', '11')
        ->not->toHaveKey('ReceiverIdentifierType');
});

it('registers c2b URLs on v2', function () {
    businessMpesa()->c2bRegisterURLs();

    expect(darajaRequests()[0]->url())->toBe('https://example.test/mpesa/c2b/v2/registerurl');
});

it('checks a transaction by its M-Pesa transaction ID', function () {
    businessMpesa()->transactionStatus('QKA1B2C3D4', '4', 'Check', 'Audit');

    expect(darajaRequests()[0]->data())
        ->toHaveKey('TransactionID', 'QKA1B2C3D4')
        ->toHaveKey('Occasion', 'Audit')
        ->not->toHaveKey('Occassion')
        ->not->toHaveKey('OriginalConversationID');
});

it('checks a transaction by its originator conversation ID', function () {
    businessMpesa()->transactionStatus(null, '4', 'Check', originalConversationId: 'payout-42');

    expect(darajaRequests()[0]->data())
        ->toHaveKey('OriginalConversationID', 'payout-42')
        ->not->toHaveKey('TransactionID');
});

it('pays a pochi with the b2c payload', function () {
    businessMpesa()->b2pochiPayment(100, '254700000000', 'Stock', 'March', 'payout-42');

    $request = darajaRequests()[0];
    expect($request->method())->toBe('POST');
    expect($request->url())->toBe('https://example.test/mpesa/b2pochi/v1/paymentrequest');
    expect($request->data())->toMatchArray([
        'OriginatorConversationID' => 'payout-42',
        'InitiatorName' => 'tenant-operator',
        'SecurityCredential' => 'pre-encrypted-credential',
        'CommandID' => 'BusinessPayToPochi',
        'Amount' => 100,
        'PartyB' => '254700000000',
        'Remarks' => 'Stock',
        'Occassion' => 'March',
    ]);
});
