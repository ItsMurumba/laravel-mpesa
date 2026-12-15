# Lipa na Bonga

Let customers pay your paybill or till with Bonga points. The customer approves the payment with a PIN prompt on their phone, and you receive the money in M-Pesa.

Set `lipaNaMpesaShortcode` to the paybill or till that receives the payment.

## Get the Conversion Rate

**Endpoint:** `POST /lipa/na/bonga/v2/api/v2/calculator/amount`

```php
use Itsmurumba\Mpesa\Mpesa;

$mpesa = new Mpesa();

$quote = json_decode($mpesa->lipaNaBongaCalculate(100));
```

```json
{
    "header": {
        "requestRefId": "55b2b8bd-0be4-4430-b0dc-792efccdc690",
        "responseCode": 200,
        "responseMessage": "Success",
        "customerMessage": "Request executed successfully.",
        "timestamp": "2025-02-24T12:29:05.484864516"
    },
    "body": {
        "amount": "8",
        "points": "40",
        "rate": "0.2"
    }
}
```

`rate` is the value of one point in KES, so 40 points are worth KES 8. This is Daraja's own example response and doesn't correspond to the request above.

## Request a Payment

**Endpoint:** `POST /lipa/na/bonga/v2/api/v1/merchant-redemptions/initiate`

```php
$response = json_decode($mpesa->lipaNaBongaPayment(
    amount: 50,
    phoneNumber: '254722000000',
    accountNumber: 'INV-001',
    callbackUrl: 'https://your-domain.com/mpesa/bonga'
));
```

| Parameter | Required | Description |
|-----------|----------|-------------|
| `amount` | Yes | Amount in KES, not points |
| `phoneNumber` | Yes | Customer's number, as `2547XXXXXXXX` |
| `accountNumber` | Yes | Account reference for the payment |
| `callbackUrl` | No | Defaults to `callBackURL` (`MPESA_CALLBACK_URL`) |

A `responseCode` of `200` in the response `header` means the request was accepted, not that the customer has paid. Wait for the callback.

## Callback

```json
{
    "MerchantRequestID": "1133344577",
    "CheckoutRequestID": "ws_CO_13042026131325500742856607",
    "ResultCode": "0",
    "ResultDesc": "The service request is processed successfully.",
    "CallbackMetadata": [
        { "Name": "Amount", "Value": "100" },
        { "Name": "MpesaReceiptNumber", "Value": "UDD060N8CI" },
        { "Name": "PhoneNumber", "Value": "254742***607" }
    ]
}
```

This isn't the same format as the [M-Pesa Express](/payments/mpesa-express) callback: there is no `Body.stkCallback` wrapper. `CallbackMetadata` is missing when the payment fails.

| ResultCode | Meaning |
|------------|---------|
| `0` | Paid |
| `2001` | Wrong PIN |
| `1031` | The customer didn't enter their PIN in time |
| `1037` | The customer's phone couldn't show the prompt |

Daraja also sends the result to the URLs you registered for [C2B](/payments/c2b). If you handle both, use the M-Pesa receipt number to avoid recording a payment twice.
