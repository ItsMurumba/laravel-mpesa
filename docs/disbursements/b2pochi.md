# Business to Pochi

Pay from your B2C short code to a customer's Pochi La Biashara wallet. The request is the same as [B2C](/disbursements/b2c), except that the money goes to the business wallet instead of the personal M-Pesa account.

## Before You Start

- You need a short code that can disburse funds, and an API operator allowed to make B2C payments.
- The recipient must have a Pochi La Biashara wallet.
- Set `initiatorUsername`, `initiatorPassword` (or `securityCredential`), `lipaNaMpesaShortcode`, `resultURL` and `queueTimeOutURL`. See the [B2C configuration](/disbursements/b2c#configuration).

## Usage

**Endpoint:** `POST /mpesa/b2pochi/v1/paymentrequest`

```php
use Itsmurumba\Mpesa\Mpesa;

$mpesa = new Mpesa();

$response = json_decode($mpesa->b2pochiPayment(
    amount: 500,
    phoneNumber: '254700000000',
    remarks: 'Stock payment',
    occassion: 'March order',
    originatorConversationId: $payout->reference
));
```

| Parameter | Required | Description |
|-----------|----------|-------------|
| `amount` | Yes | Amount in KES |
| `phoneNumber` | Yes | Number that owns the Pochi, as `2547XXXXXXXX` |
| `remarks` | Yes | 2 to 100 characters |
| `occassion` | No | Up to 100 characters |
| `originatorConversationId` | No | Your unique ID for this payment |

Save your `originatorConversationId` before sending and reuse it if you retry. Daraja rejects a repeated ID with `Duplicate OriginatorConversationID.`, so the customer isn't paid twice. If you leave it out, the package generates a new UUID on every call, and a retry counts as a new payment.

## Response

```json
{
    "ConversationID": "AG_20240706_20106e9209f64bebd05b",
    "OriginatorConversationID": "600997_Test_32et3241ed8yu",
    "ResponseCode": "0",
    "ResponseDescription": "Accept the service request successfully."
}
```

`ResponseCode` `0` means Daraja accepted the request, not that the customer was paid. The outcome is sent to your `resultURL` in the same format as [B2C](/disbursements/b2c#result-callback), where `ResultCode` `0` means the payment went through.

| ResultCode | Meaning |
|------------|---------|
| `0` | Paid |
| `1` | Not enough money in the B2C account |
| `21` | The API operator isn't allowed to make B2C payments |
| `2001` | Wrong operator username or security credential |
| `2040` | The recipient isn't a registered customer |
