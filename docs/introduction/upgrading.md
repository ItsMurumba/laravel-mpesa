# Upgrading to 2.0

2.0 sends every request through Laravel's HTTP client and fetches the access token on the first API call. Most apps only need to bump the version and check how they handle errors.

```bash
composer require itsmurumba/laravel-mpesa:^2.0
```

## Requirements

- PHP 8.2 or later (Laravel 13 needs PHP 8.3 or later)
- Laravel 11, 12 or 13

On an older version, stay on 1.x (`^1.0`).

## Daraja errors are returned, not thrown

In 1.x, a 4xx or 5xx response from Daraja threw a Guzzle `ClientException` or `ServerException`. In 2.0 the error body is returned as a string, the same way a success is. Check the response instead of catching Guzzle exceptions:

```php
$response = json_decode(Mpesa::expressPayment($amount, $phone, $reference, $description));

if (! is_object($response)) {
    // Empty or non-JSON body, e.g. a gateway error: the payment's status is unknown
} elseif (isset($response->errorCode)) {
    // Daraja rejected the request: $response->errorMessage
} elseif (($response->ResponseCode ?? null) !== '0') {
    // Accepted by the API but not processed: $response->ResponseDescription
}
```

## Access token failures throw `MpesaException`

The constructor no longer calls Safaricom. The token is fetched on the first API call, and if it can't be obtained (wrong consumer key or secret, a non-2xx response, or no connection), that call throws `Itsmurumba\Mpesa\Exceptions\MpesaException` and nothing is sent. In 1.x the request went out with an empty bearer token.

```php
use Itsmurumba\Mpesa\Exceptions\MpesaException;

try {
    $response = Mpesa::expressPayment($amount, $phone, $reference, $description);
} catch (MpesaException $e) {
    // Credentials are wrong or Daraja is unreachable
}
```

Credential errors now show up on the first API call, not when the `Mpesa` instance is created.

## B2C and B2B requests

- `b2cPayment()` now calls `/mpesa/b2c/v3/paymentrequest` (1.x used `v1`) and sends an `OriginatorConversationID`. Pass your own as the last argument to make retries safe. See [B2C](/disbursements/b2c#avoiding-double-payments).
- `b2bPayment()` sends the operator username as `Initiator`, the field Daraja documents, instead of `InitiatorName`.

## Reversals, C2B and transaction status

- `reversals()` sends `RecieverIdentifierType`, as Daraja spells it. Pass `'11'` as the receiver type and your shortcode as the receiver party.
- `c2bRegisterURLs()` registers on `/mpesa/c2b/v2/registerurl`. Callbacks then contain a masked phone number instead of v1's SHA-256 hash. If your code compares hashed numbers, change it before registering again.
- `transactionStatus()` sends `Occasion` instead of `Occassion`, and can look up a transaction by `originalConversationId`. See [Transaction Status](/experience/transaction-status).

Other method calls don't need to change. Update any `Http::fake()` URLs or assertions that use the old path or field name, and any subclass that overrides `b2cPayment()` or `transactionStatus()` so it accepts the new optional argument.

## Testing with `Http::fake()`

Because requests go through Laravel's HTTP client, you can fake Safaricom in your tests:

```php
Http::fake([
    '*/oauth/v1/generate*' => Http::response(['access_token' => 'token', 'expires_in' => '3599']),
    '*/mpesa/stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0']),
]);
```

## Subclasses

If you extend `Mpesa`, note that the protected `$client` property and the private `setRequestOptions()` method are gone, and `$expiresIn` is now a Unix timestamp.

## New in 2.0

- Buy Goods tills for M-Pesa Express: `lipaNaMpesaTransactionType` and `lipaNaMpesaTillNumber`. See [M-Pesa Express](/payments/mpesa-express).
- A pre-encrypted `securityCredential` can be used in place of encrypting `initiatorPassword`. See [Authorization](/security/authorization).
- Multiple M-Pesa profiles, from config or the database (secrets can be stored encrypted), and per-call overrides through `Mpesa::for()`. A profile name that isn't defined throws `MpesaException` rather than falling back to the default credentials (this includes `MPESA_DEFAULT_PROFILE`), unless the call passes its own overrides. See [Multi-tenant / Profiles](/introduction/multi-tenant).
- [Pull Transactions](/experience/pull-transactions): `pullTransactionsRegister()` and `pullTransactionsQuery()` recover C2B payments whose callbacks you missed.
- [Business to Pochi](/disbursements/b2pochi): `b2pochiPayment()` pays a Pochi La Biashara wallet.
- [B2B Hakikisha](/experience/b2b-hakikisha): `queryOrganizationInfo()` looks up the name of a paybill or till.
- [Lipa na Bonga](/payments/lipa-na-bonga): `lipaNaBongaCalculate()` and `lipaNaBongaPayment()` accept Bonga points.
- Laravel 13 support.
