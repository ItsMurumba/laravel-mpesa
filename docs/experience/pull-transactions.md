# Pull Transactions

List the C2B payments made to your paybill or till in the last 48 hours. Use it to recover payments whose callbacks never reached you, for example after downtime.

## Before You Start

- Your short code must be live and already integrated with [C2B](/payments/c2b).
- Set `lipaNaMpesaShortcode` to the paybill or till that receives the payments.
- Register the short code once before querying it.

## Register the Short Code

**Endpoint:** `POST /pulltransactions/v1/register`

```php
use Itsmurumba\Mpesa\Mpesa;

$mpesa = new Mpesa();

$response = $mpesa->pullTransactionsRegister(
    nominatedNumber: '254722000000',
    callbackUrl: 'https://your-domain.com/mpesa/pull'
);
```

| Parameter | Required | Description |
|-----------|----------|-------------|
| `nominatedNumber` | Yes | The Safaricom number used to register the short code. It is in the short code's KYC details on the M-Pesa portal. |
| `callbackUrl` | No | Defaults to `callBackURL` (`MPESA_CALLBACK_URL`) |

```json
{
    "ResponseRefID": "feb5e3f2-fbc-4745-844c-ee37b546f627",
    "ResponseStatus": "1000",
    "ShortCode": "600000",
    "ResponseDescription": "Shortcode Registered Successfully"
}
```

`1000` means the short code was registered, and `1001` means it already was.

## Query Transactions

**Endpoint:** `POST /pulltransactions/v1/query`

```php
$response = $mpesa->pullTransactionsQuery(
    startDate: now('Africa/Nairobi')->subHours(6),
    endDate: now('Africa/Nairobi')
);
```

| Parameter | Required | Description |
|-----------|----------|-------------|
| `startDate` | Yes | A `Y-m-d H:i:s` string or a Carbon date, within the last 48 hours |
| `endDate` | Yes | A `Y-m-d H:i:s` string or a Carbon date |
| `offset` | No | Row to start from. Defaults to `0`; use `100` to skip the first 100 transactions. |

Dates are sent as given, without a timezone. Daraja doesn't document which one it expects; the example assumes Nairobi time.

### Response

```json
{
    "ResponseRefID": "26178-42530161-2",
    "ResponseCode": "1000",
    "ResponseMessage": "Success",
    "Response": [
        [
            {
                "transactionId": "yzlyrEsRG1",
                "trxDate": "2020-08-05T10:13:00Z",
                "msisdn": 722000000,
                "sender": "UAT2",
                "transactiontype": "c2b-pay-bill-debit",
                "billreference": "37207636392",
                "amount": "168.00",
                "organizationname": "Daraja Pull API Test"
            }
        ]
    ]
}
```

The transactions are in a nested array, so read them from `Response[0]`:

```php
$transactions = json_decode($response, true)['Response'][0] ?? [];
```

### Response Codes

| Code | Meaning |
|------|---------|
| `1000` | Transactions found |
| `1001` | No transactions in that period |
| `400.001` | Invalid short code |
| `401.001` | Invalid access token |
| `500` | Failed to retrieve transactions, or the short code has none |

### Transaction Fields

| Field | Description |
|-------|-------------|
| `transactionId` | M-Pesa transaction ID. Match it against the payments you already have. |
| `trxDate` | When the transaction completed |
| `msisdn` | Number that paid |
| `transactiontype` | For example `c2b-pay-bill-debit` |
| `billreference` | Account number entered by the customer (paybills only) |
| `amount` | Amount paid |
| `organizationname` | Your organization's name |

A query returns payments you've already recorded as well as missed ones, so skip any `transactionId` you already have.
