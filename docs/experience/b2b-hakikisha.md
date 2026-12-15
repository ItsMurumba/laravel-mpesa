# B2B Hakikisha

Look up the registered name and tariff of a paybill or till. Use it to confirm who you are about to pay before calling [`b2bPayment()`](/payments/paybill). Daraja also calls this API Query Organization Info.

**Endpoint:** `POST /sfcverify/v1/query/info`

```php
use Itsmurumba\Mpesa\Mpesa;

$mpesa = new Mpesa();

$paybill = json_decode($mpesa->queryOrganizationInfo('666677'));
$till = json_decode($mpesa->queryOrganizationInfo('123456', '2'));

if (isset($paybill->OrganizationName)) {
    // Show the name and ask the user to confirm
}
```

| Parameter | Required | Description |
|-----------|----------|-------------|
| `shortcode` | Yes | The paybill or till to look up |
| `identifierType` | No | `'4'` for a paybill (default), `'2'` for a till |

## Response

The result comes back straight away, with no callback:

```json
{
    "ConversationID": "410c-48e1-b4ab-57d897c8c7a0141968",
    "ResponseCode": "4000",
    "ResponseMessage": "Success",
    "DetailedMessage": "Request received successfully",
    "OrganizationShortCode": "666677",
    "OrganizationName": "Daraja",
    "ChargeProfileID": "20013"
}
```

`OrganizationName` is only returned when the lookup succeeds, so check for it rather than for a specific `ResponseCode`. Daraja's docs list `0` as success, but their example shows `4000`.
