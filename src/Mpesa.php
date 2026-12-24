<?php

namespace Itsmurumba\Mpesa;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Illuminate\Http\Client\ConnectionException;
use Itsmurumba\Mpesa\Exceptions\IsNullException;
use Itsmurumba\Mpesa\Exceptions\MpesaException;

class Mpesa
{
    /**
     * Resolved configuration for this Mpesa instance (profile + overrides applied).
     */
    protected $config = [];

    /**
     * The selected profile name (if any).
     */
    protected $profile;

    /**
     * Consumer Key from the app on developer.safaricom.co.ke
     */
    protected $consumerKey;

    /**
     * Consumer Secret from the app on developer.safaricom.co.ke
     */
    protected $consumerSecret;

    /**
     * Mpesa API base URL
     */
    protected $baseUrl;

    /**
     * Response from requests made to Mpesa
     */
    protected $response;

    /**
     * Mpesa Paybill Number
     */
    protected $payBillNumber;

    /**
     * CallBackURL
     */
    protected $callBackURL;

    /**
     * Access token from Mpesa for authentication in subsequent requests
     */
    protected $accessToken;

    /**
     * Unix timestamp after which the access token is treated as expired.
     *
     * @var int|null
     */
    protected $expiresIn;

    /**
     * Lipa na Mpesa Shortcode
     */
    protected $lipaNaMpesaShortcode;

    /**
     * Lipa na Mpesa Passkey
     */
    protected $lipaNaMpesaPasskey;

    /**
     * C2B Confirmation URL
     */
    protected $confirmationURL;

    /**
     * C2B Validation URL
     */
    protected $validationURL;

    /**
     *  B2C Initiator Username
     */
    protected $initiatorUsername;

    /**
     * B2C Initiator Password
     */
    protected $initiatorPassword;

    /**
     * Get the active environment
     */
    protected $environment;

    /**
     * This is the URL to be specified in your request that will be used
     * by API Proxy to send notification incase the payment
     * request is timed out while awaiting processing in the queue.
     */
    protected $queueTimeOutURL;

    /**
     * This is the URL to be specified in your request that will be used
     * by M-Pesa to send notification upon processing of the payment request.
     */
    protected $resultURL;

    /**
     * Lipa na Mpesa callback URL for STK Push notifications.
     */
    protected $lipaNaMpesaCallbackURL;

    /**
     * Create an Mpesa client for a specific profile.
     *
     * @param  string|null  $profile
     * @param  array  $overrides
     */
    public function __construct($profile = null, array $overrides = [])
    {
        $this->profile = $profile;
        $this->config = $this->resolveConfig($profile, $overrides);

        $this->setConsumerKey();
        $this->setConsumerSecret();
        $this->setBaseUrl();
        $this->setPayBillNumber();
        $this->setLipaNaMpesaShortcode();
        $this->setCallBackURL();
        $this->setLipaNaMpesaCallbackURL();
        $this->setLipaNaMpesaPasskey();
        $this->setConfirmationURL();
        $this->setValidationURL();
        $this->setInitiatorUsername();
        $this->setInitiatorPassword();
        $this->setEnvironment();
        $this->setQueueTimeOutURL();
        $this->setResultURL();
    }

    /**
     * Resolve config for a given profile (supports database + config-based profiles).
     *
     * Resolution order: root config as defaults, then the database profile (if enabled and
     * found) or else the config profile, then overrides. Empty database fields keep the root
     * value. A layer that changes the initiator without its own `securityCredential` drops
     * the inherited one, so the new initiator's password is encrypted instead. Likewise, a layer
     * that changes the STK shortcode or switches to paybill drops an inherited till number.
     *
     * @param  string|null  $profile  Profile name, or null for default.
     * @param  array  $overrides  Optional key-value overrides applied last.
     * @return array
     *
     * @throws MpesaException When a profile other than `default` is not found and no overrides are given.
     */
    protected function resolveConfig($profile = null, array $overrides = [])
    {
        $root = (array) Config::get('mpesa', []);

        $resolved = $root;
        unset($resolved['profiles'], $resolved['default_profile'], $resolved['use_database']);

        $useDatabase = filter_var($root['use_database'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $profileName = $profile ?: (($root['default_profile'] ?? null) ?: 'default');

        $layer = $useDatabase ? $this->resolveFromDatabase($profileName) : null;

        if (! $layer && isset($root['profiles'][$profileName]) && is_array($root['profiles'][$profileName])) {
            $layer = $root['profiles'][$profileName];
        }

        if (! $layer && empty($overrides) && $profileName !== 'default') {
            throw new MpesaException("M-Pesa profile [{$profileName}] was not found.");
        }

        foreach ([$layer ?: [], $overrides] as $values) {
            $resolved = $this->mergeLayer($resolved, $values);
        }

        return $resolved;
    }

    /**
     * Merge one layer of config over another.
     *
     * @param  array  $resolved
     * @param  array  $values
     * @return array
     */
    private function mergeLayer(array $resolved, array $values)
    {
        $changesInitiator = array_key_exists('initiatorUsername', $values) || array_key_exists('initiatorPassword', $values);

        if ($changesInitiator && ! array_key_exists('securityCredential', $values)) {
            $resolved['securityCredential'] = null;
        }

        $changesShortcode = array_key_exists('lipaNaMpesaShortcode', $values)
            && (string) $values['lipaNaMpesaShortcode'] !== (string) ($resolved['lipaNaMpesaShortcode'] ?? '');
        $usesPaybill = ($values['lipaNaMpesaTransactionType'] ?? null) === 'CustomerPayBillOnline';

        // An inherited till would be sent as PartyB and receive this merchant's money.
        if ($changesShortcode || $usesPaybill) {
            $resolved['lipaNaMpesaTillNumber'] = null;
        }

        return array_merge($resolved, $values);
    }

    /**
     * Resolve profile configuration from database.
     *
     * Returns a config-style array (camelCase keys) with empty fields left out, or null if the
     * table is missing, the profile is not found, or the profile is inactive. Secrets stored
     * with `Crypt::encryptString()` are decrypted.
     *
     * @param  string  $profileName
     * @return array|null
     */
    protected function resolveFromDatabase($profileName)
    {
        if (! DB::getSchemaBuilder()->hasTable('mpesa_profiles')) {
            return null;
        }

        $profile = DB::table('mpesa_profiles')
            ->where('name', $profileName)
            ->where('is_active', true)
            ->first();

        if (! $profile) {
            return null;
        }

        return array_filter([
            'consumerKey' => $profile->consumer_key,
            'consumerSecret' => $this->maybeDecrypt($profile->consumer_secret),
            'baseUrl' => $profile->base_url,
            'paybillNumber' => $profile->paybill_number,
            'lipaNaMpesaShortcode' => $profile->lipa_na_mpesa_shortcode,
            'lipaNaMpesaPasskey' => $this->maybeDecrypt($profile->lipa_na_mpesa_passkey),
            'lipaNaMpesaCallbackURL' => $profile->lipa_na_mpesa_callback_url,
            'lipaNaMpesaTransactionType' => $profile->lipa_na_mpesa_transaction_type,
            'lipaNaMpesaTillNumber' => $profile->lipa_na_mpesa_till_number,
            'callBackURL' => $profile->callback_url,
            'confirmationURL' => $profile->confirmation_url,
            'validationURL' => $profile->validation_url,
            'initiatorUsername' => $profile->initiator_username,
            'initiatorPassword' => $this->maybeDecrypt($profile->initiator_password),
            'securityCredential' => $this->maybeDecrypt($profile->security_credential),
            'environment' => $profile->environment,
            'queueTimeOutURL' => $profile->queue_timeout_url,
            'resultURL' => $profile->result_url,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Try to decrypt a value if it looks like it was encrypted by Laravel.
     * If decryption fails, return the original value.
     */
    protected function maybeDecrypt($value)
    {
        if ($value === null || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return $value;
        }
    }

    /**
     * Get the consumer key from mpesa config file.
     */
    public function setConsumerKey()
    {
        $this->consumerKey = $this->configValue('consumerKey');
    }

    /**
     * Get the consumer secret from mpesa config file.
     */
    public function setConsumerSecret()
    {
        $this->consumerSecret = $this->configValue('consumerSecret');
    }

    /**
     * Get the Base URL from Mpesa config file
     */
    public function setBaseUrl()
    {
        $this->baseUrl = $this->configValue('baseUrl');
    }

    /**
     * Get the Paybill Number from Mpesa config file
     */
    public function setPaybillNumber()
    {
        $this->payBillNumber = $this->configValue('paybillNumber');
    }

    /**
     * Get the CallBackURL from Mpesa config file
     */
    public function setCallBackURL()
    {
        $this->callBackURL = $this->configValue('callBackURL');
    }

    /**
     * Get Lipa Na Mpesa Paybill or buygoods from Mpesa config file
     *
     * @return void
     */
    public function setLipaNaMpesaShortcode()
    {
        $this->lipaNaMpesaShortcode = $this->configValue('lipaNaMpesaShortcode');
    }

    /**
     * Get the Lipa Na Mpesa Callback URL from Mpesa config file
     *
     * @return void
     */
    public function setLipaNaMpesaCallbackURL()
    {
        $this->lipaNaMpesaCallbackURL = $this->configValue('lipaNaMpesaCallbackURL');
    }

    /**
     * Get the Lipa Na Mpesa Passkey from Mpesa config file
     *
     * @return void
     */
    public function setLipaNaMpesaPasskey()
    {
        $this->lipaNaMpesaPasskey = $this->configValue('lipaNaMpesaPasskey');
    }

    /**
     * Get  C2B Confirmation URL from Mpesa config file
     * This is the URL that receives the confirmation request from API upon payment completion.
     *
     * @return void
     */
    public function setConfirmationURL()
    {
        $this->confirmationURL = $this->configValue('confirmationURL');
    }

    /**
     * Get validation URL from Mpesa config file
     * This is the URL that receives the validation request from API upon payment submission.
     * The validation URL is only called if the external validation on the registered shortcode is enabled.
     * (By default External Validation is dissabled)
     *
     * @return void
     */
    public function setValidationURL()
    {
        $this->validationURL = $this->configValue('validationURL');
    }

    /**
     * Get the username of the Mpesa B2C account API operator from Mpesa config file
     *
     * @return void
     */
    private function setInitiatorUsername()
    {
        $this->initiatorUsername = $this->configValue('initiatorUsername');
    }

    /**
     * Get the Password of the Mpesa B2C account API operator from Mpesa config file
     *
     * @return void
     */
    private function setInitiatorPassword()
    {
        $this->initiatorPassword = $this->configValue('initiatorPassword');
    }

    /**
     * Get the set environment from Mpesa config file
     *
     * @return void
     */
    public function setEnvironment()
    {
        $this->environment = $this->configValue('environment');
    }

    /**
     * Get the QueueTimeOutURL from Mpesa config file
     *
     * @return void
     */
    public function setQueueTimeOutURL()
    {
        $this->queueTimeOutURL = $this->configValue('queueTimeOutURL');
    }

    /**
     * Get the ResultURL from Mpesa config file
     *
     * @return void
     */
    public function setResultURL()
    {
        $this->resultURL = $this->configValue('resultURL');
    }

    protected function configValue($key, $default = null)
    {
        if (array_key_exists($key, $this->config)) {
            return $this->config[$key];
        }

        return $default;
    }

    /**
     * Send a request to Daraja through Laravel's Http client, so it can be faked in tests.
     *
     * @param  string  $relativeUrl  Path relative to the base URL.
     * @param  string|null  $method  HTTP method.
     * @param  array  $data  JSON body.
     * @return string The raw response body (Daraja's JSON, including error responses).
     *
     * @throws IsNullException When no method is given.
     * @throws MpesaException When no access token can be obtained.
     */
    private function setHttpResponse($relativeUrl, $method, $data)
    {
        if (is_null($method)) {
            throw new IsNullException('Empty method not allowed');
        }

        return Http::withToken($this->accessToken())
            ->asJson()
            ->send(strtoupper($method), $this->baseUrl . $relativeUrl, ['json' => $data])
            ->body();
    }

    /**
     * Get a valid access token, fetching a new one only when none is held or it is about to expire.
     *
     * @return string
     *
     * @throws MpesaException
     */
    private function accessToken()
    {
        if ($this->accessToken && $this->expiresIn > time()) {
            return $this->accessToken;
        }

        return $this->getAccessToken();
    }

    /**
     * Fetch a new access token from Daraja's OAuth endpoint.
     *
     * The token is held until 60 seconds before Daraja's `expires_in`.
     *
     * @return string
     *
     * @throws MpesaException When the request fails or the response has no token.
     */
    private function getAccessToken()
    {
        try {
            /** @var \Illuminate\Http\Client\Response $response */
            $response = Http::withHeaders([
                'Authorization' => 'Basic ' . base64_encode($this->consumerKey . ':' . $this->consumerSecret),
            ])->get($this->baseUrl . '/oauth/v1/generate?grant_type=client_credentials');
        } catch (ConnectionException $e) {
            throw new MpesaException('Could not obtain an M-Pesa access token: ' . $e->getMessage(), 0, $e);
        }

        $data = $response->object();

        if (! $response->successful() || ! $data || empty($data->access_token) || empty($data->expires_in)) {
            throw new MpesaException('Could not obtain an M-Pesa access token (HTTP ' . $response->status() . ').');
        }

        $this->accessToken = (string) $data->access_token;
        $this->expiresIn = time() + (int) $data->expires_in - 60;

        return $this->accessToken;
    }

    /**
     * Security credential for the following API calls. Uses the pre-encrypted `securityCredential`
     * config value when set (e.g. one generated on the Daraja portal), otherwise encrypts the
     * initiator password with Safaricom's public certificate:
     * B2C
     * B2B
     * Transaction Status Query API
     * Reversal API
     *
     * @return string
     */
    private function setSecurityCredentials()
    {
        if ($securityCredential = $this->configValue('securityCredential')) {
            return $securityCredential;
        }

        if ($this->environment == 'production') {
            $publicKey = File::get(__DIR__ . '/certificates/production.cer');
        } else {
            $publicKey = File::get(__DIR__ . '/certificates/sandbox.cer');
        }

        openssl_public_encrypt($this->initiatorPassword, $encryptedData, $publicKey, OPENSSL_PKCS1_PADDING);

        $securityCredential = base64_encode($encryptedData);

        return $securityCredential;
    }

    /**
     * Mpesa Express: Initiates online payment on behalf of a customer.
     *
     * Paybill by default. For a Buy Goods till set `lipaNaMpesaTransactionType` to
     * `CustomerBuyGoodsOnline` (Daraja's values: `CustomerPayBillOnline` for paybills,
     * `CustomerBuyGoodsOnline` for tills). `BusinessShortCode` and the password always use
     * `lipaNaMpesaShortcode` and `lipaNaMpesaPasskey`. `PartyB`, who receives the money, is
     * the same shortcode unless `lipaNaMpesaTillNumber` is set, for a till whose passkey was
     * issued to another shortcode. Daraja limits `AccountReference` to 12 characters and
     * `TransactionDesc` to 13.
     *
     * @throws MpesaException When the transaction type isn't one Daraja accepts.
     *
     * @param [type] $amount
     * @param [type] $phoneNumber
     * @param  string  $accountReference
     * @param  string  $transactionDescription
     * @return string
     */
    public function expressPayment($amount, $phoneNumber, $accountReference = 'CompanyXLTD', $transactionDescription = 'Payment of X')
    {
        $transactionType = $this->configValue('lipaNaMpesaTransactionType') ?: 'CustomerPayBillOnline';

        if (! in_array($transactionType, ['CustomerPayBillOnline', 'CustomerBuyGoodsOnline'], true)) {
            throw new MpesaException("Unsupported M-Pesa Express transaction type [{$transactionType}]: use CustomerPayBillOnline or CustomerBuyGoodsOnline.");
        }

        $timestamp = date('YmdHis');

        $arrayData = [
            'BusinessShortCode' => $this->lipaNaMpesaShortcode,
            'Password' => base64_encode($this->lipaNaMpesaShortcode . $this->lipaNaMpesaPasskey . $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => $transactionType,
            'Amount' => $amount,
            'PartyA' => $phoneNumber,
            'PartyB' => $this->configValue('lipaNaMpesaTillNumber') ?: $this->lipaNaMpesaShortcode,
            'PhoneNumber' => $phoneNumber,
            'CallBackURL' => $this->lipaNaMpesaCallbackURL,
            'AccountReference' => $accountReference,
            'TransactionDesc' => $transactionDescription,
        ];

        $response = $this->setHttpResponse('/mpesa/stkpush/v1/processrequest', 'POST', $arrayData);

        return $response;
    }

    /**
     * M-Pesa Express Query:
     * Check the status of a Lipa Na M-Pesa Online Payment.
     *
     * @param [type] $checkoutRequestId
     * @return string
     */
    public function expressPaymentQuery($checkoutRequestId)
    {
        $timestamp = date('YmdHis');

        $arrayData = [
            'BusinessShortCode' => $this->lipaNaMpesaShortcode,
            'Password' => base64_encode($this->lipaNaMpesaShortcode . $this->lipaNaMpesaPasskey . $timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ];

        $response = $this->setHttpResponse('/mpesa/stkpushquery/v1/query', 'POST', $arrayData);

        return $response;
    }

    /**
     * Customer To Business Register URL:
     * Register validation and confirmation URLs on M-Pesa
     *
     * @return string
     */
    public function c2bRegisterURLs()
    {
        $arrayData = [
            'ShortCode' => $this->lipaNaMpesaShortcode,
            'ResponseType' => 'Completed',
            'ConfirmationURL' => $this->confirmationURL,
            'ValidationURL' => $this->validationURL,
        ];

        $response = $this->setHttpResponse('/mpesa/c2b/v2/registerurl', 'POST', $arrayData);

        return $response;
    }

    /**
     * Customer To Business Simulate:
     * Make payment requests from Client to Business (C2B)
     *
     * @param [type] $amount
     * @param [type] $phoneNumber
     * @param [type] $billRefNumber
     * @return string
     */
    public function c2bPayment($commandId, $amount, $phoneNumber, $billRefNumber)
    {
        $arrayData = [
            'ShortCode' => $this->lipaNaMpesaShortcode,
            'CommandID' => $commandId,
            'amount' => $amount,
            'MSISDN' => $phoneNumber,
            'BillRefNumber' => $billRefNumber,
        ];

        $response = $this->setHttpResponse('/mpesa/c2b/v1/simulate', 'POST', $arrayData);

        return $response;
    }

    /**
     * Business To Customer (B2C):
     * Transact between an M-Pesa short code to a phone number registered on M-Pesa
     *
     * @param [type] $commandId
     * @param [type] $amount
     * @param [type] $phoneNumber
     * @param [type] $remarks
     * @param  string  $occassion
     * @param  string|null  $originatorConversationId Your unique ID for this payment, which guards against paying twice.
     *                                                Store it before sending and reuse it when retrying. A UUID is generated when omitted.
     * @return string
     */
    public function b2cPayment($commandId, $amount, $phoneNumber, $remarks, $occassion = '', $originatorConversationId = null)
    {
        return $this->payCustomer('/mpesa/b2c/v3/paymentrequest', $commandId, $amount, $phoneNumber, $remarks, $occassion, $originatorConversationId);
    }

    /**
     * Business To Pochi (B2Pochi):
     * Pay from an M-Pesa B2C short code to a customer's Pochi La Biashara wallet.
     *
     * The response only acknowledges the request. The outcome is sent to `resultURL`.
     *
     * @param  int|string  $amount
     * @param  string  $phoneNumber  Number that owns the Pochi, as 2547XXXXXXXX.
     * @param  string  $remarks  2 to 100 characters.
     * @param  string  $occassion  Up to 100 characters.
     * @param  string|null  $originatorConversationId  Your unique ID for this payment, as in b2cPayment().
     * @return string
     */
    public function b2pochiPayment($amount, $phoneNumber, $remarks, $occassion = '', $originatorConversationId = null)
    {
        return $this->payCustomer('/mpesa/b2pochi/v1/paymentrequest', 'BusinessPayToPochi', $amount, $phoneNumber, $remarks, $occassion, $originatorConversationId);
    }

    /**
     * Send a business to customer payment. B2C and B2Pochi take the same payload.
     *
     * @return string
     */
    private function payCustomer($url, $commandId, $amount, $phoneNumber, $remarks, $occassion, $originatorConversationId)
    {
        return $this->setHttpResponse($url, 'POST', [
            'OriginatorConversationID' => $originatorConversationId ?? (string) Str::uuid(),
            'InitiatorName' => $this->initiatorUsername,
            'SecurityCredential' => $this->setSecurityCredentials(),
            'CommandID' => $commandId,
            'Amount' => $amount,
            'PartyA' => $this->lipaNaMpesaShortcode,
            'PartyB' => $phoneNumber,
            'Remarks' => $remarks,
            'QueueTimeOutURL' => $this->queueTimeOutURL,
            'ResultURL' => $this->resultURL,
            'Occassion' => $occassion,
        ]);
    }

    /**
     * Pull Transactions: register the short code. Needed once, before pullTransactionsQuery().
     *
     * @param  string  $nominatedNumber  Safaricom number in the short code's KYC details on the M-Pesa portal.
     * @param  string|null  $callbackUrl  Defaults to the `callBackURL` config value.
     * @return string
     */
    public function pullTransactionsRegister($nominatedNumber, $callbackUrl = null)
    {
        return $this->setHttpResponse('/pulltransactions/v1/register', 'POST', [
            'ShortCode' => $this->lipaNaMpesaShortcode,
            'RequestType' => 'Pull',
            'NominatedNumber' => $nominatedNumber,
            'CallBackURL' => $callbackUrl ?? $this->callBackURL,
        ]);
    }

    /**
     * Pull Transactions: list C2B transactions from the last 48 hours, including any whose callbacks were missed.
     *
     * @param  string|\Carbon\CarbonInterface  $startDate  Y-m-d H:i:s
     * @param  string|\Carbon\CarbonInterface  $endDate  Y-m-d H:i:s
     * @param  int  $offset  Row to start from, e.g. 100 to skip the first 100 transactions.
     * @return string
     */
    public function pullTransactionsQuery($startDate, $endDate, $offset = 0)
    {
        return $this->setHttpResponse('/pulltransactions/v1/query', 'POST', [
            'ShortCode' => $this->lipaNaMpesaShortcode,
            'StartDate' => (string) $startDate,
            'EndDate' => (string) $endDate,
            'OffSetValue' => (string) $offset,
        ]);
    }

    /**
     * B2B Hakikisha: look up the name and tariff of a paybill or till, e.g. to confirm who you are about to pay.
     *
     * @param  string  $shortcode
     * @param  string  $identifierType  '4' for a paybill, '2' for a till.
     * @return string
     */
    public function queryOrganizationInfo($shortcode, $identifierType = '4')
    {
        return $this->setHttpResponse('/sfcverify/v1/query/info', 'POST', [
            'IdentifierType' => $identifierType,
            'Identifier' => $shortcode,
        ]);
    }

    /**
     * Lipa na Bonga: get the Bonga points conversion for an amount.
     *
     * @param  int|string  $amount
     * @return string
     */
    public function lipaNaBongaCalculate($amount)
    {
        return $this->setHttpResponse('/lipa/na/bonga/v2/api/v2/calculator/amount', 'POST', [
            'amount' => (string) $amount,
            'shortcode' => $this->lipaNaMpesaShortcode,
        ]);
    }

    /**
     * Lipa na Bonga: ask a customer to pay with Bonga points. They approve it with a PIN prompt on their phone.
     *
     * @param  int|string  $amount  Amount in KES, not points.
     * @param  string  $phoneNumber  Customer's number, as 2547XXXXXXXX.
     * @param  string  $accountNumber  Account reference for the payment.
     * @param  string|null  $callbackUrl  Defaults to the `callBackURL` config value.
     * @return string
     */
    public function lipaNaBongaPayment($amount, $phoneNumber, $accountNumber, $callbackUrl = null)
    {
        return $this->setHttpResponse('/lipa/na/bonga/v2/api/v1/merchant-redemptions/initiate', 'POST', [
            'MerchantCode' => $this->lipaNaMpesaShortcode,
            'AccountNumber' => $accountNumber,
            'Msisdn' => $phoneNumber,
            'Amount' => (string) $amount,
            'CallBackURL' => $callbackUrl ?? $this->callBackURL,
        ]);
    }

    /**
     * Transaction Status:
     * Check the status of a transaction
     *
     * @param  string|null  $transactionId M-Pesa transaction ID. Pass null to look the transaction up by $originalConversationId.
     * @param [type] $identifierType
     * @param [type] $remarks
     * @param  string  $occassion
     * @param  string|null  $originalConversationId OriginatorConversationID of the original request, e.g. to check a payment that timed out before retrying it.
     * @return string
     */
    public function transactionStatus($transactionId, $identifierType, $remarks, $occassion = '', $originalConversationId = null)
    {
        $arrayData = array_filter([
            'TransactionID' => $transactionId,
            'OriginalConversationID' => $originalConversationId,
        ]) + [
            'Initiator' => $this->initiatorUsername,
            'SecurityCredential' => $this->setSecurityCredentials(),
            'CommandID' => 'TransactionStatusQuery',
            'PartyA' => $this->lipaNaMpesaShortcode,
            'IdentifierType' => $identifierType,
            'ResultURL' => $this->resultURL,
            'QueueTimeOutURL' => $this->queueTimeOutURL,
            'Remarks' => $remarks,
            'Occasion' => $occassion,
        ];

        $response = $this->setHttpResponse('/mpesa/transactionstatus/v1/query', 'POST', $arrayData);

        return $response;
    }

    /**
     * Account Balance:
     * Enquire the balance on an M-Pesa BuyGoods (Till Number)
     *
     * @param [type] $identifierType
     * @param [type] $remarks
     * @return string
     */
    public function accountBalance($identifierType, $remarks)
    {
        $arrayData = [
            'Initiator' => $this->initiatorUsername,
            'SecurityCredential' => $this->setSecurityCredentials(),
            'CommandID' => 'AccountBalance',
            'PartyA' => $this->lipaNaMpesaShortcode,
            'IdentifierType' => $identifierType,
            'ResultURL' => $this->resultURL,
            'QueueTimeOutURL' => $this->queueTimeOutURL,
            'Remarks' => $remarks,
        ];

        $response = $this->setHttpResponse('/mpesa/accountbalance/v1/query', 'POST', $arrayData);

        return $response;
    }

    /**
     * Reversals:
     * Reverses an M-Pesa transaction.
     *
     * @param [type] $transactionId
     * @param [type] $amount
     * @param  string  $receiverParty Your short code that received the payment.
     * @param  string  $receiverIdentifierType '11', the only value Daraja documents for reversals.
     * @param [type] $remarks
     * @param  string  $occasion
     * @return string
     */
    public function reversals($transactionId, $amount, $receiverParty, $receiverIdentifierType, $remarks, $occasion = '')
    {
        $arrayData = [
            'Initiator' => $this->initiatorUsername,
            'SecurityCredential' => $this->setSecurityCredentials(),
            'CommandID' => 'TransactionReversal',
            'TransactionID' => $transactionId,
            'Amount' => $amount,
            'ReceiverParty' => $receiverParty,
            // Daraja spells it "Reciever".
            'RecieverIdentifierType' => $receiverIdentifierType,
            'ResultURL' => $this->resultURL,
            'QueueTimeOutURL' => $this->queueTimeOutURL,
            'Remarks' => $remarks,
            'Occasion' => $occasion,
        ];

        $response = $this->setHttpResponse('/mpesa/reversal/v1/request', 'POST', $arrayData);

        return $response;
    }

    /**
     * This API enables you to pay bills directly from your business account to a pay bill number, or a paybill store.
     * You can use this API to pay on behalf of a consumer/requester.
     * The transaction moves money from your MMF/Working account to the recipient’s utility account.
     *
     * @param [type] $commandId
     * @param [type] $amount
     * @param [type] $receiverShortcode
     * @param [type] $accountReference
     * @param [type] $remarks
     * @return string
     */
    public function b2bPayment($commandId, $amount, $receiverShortcode, $accountReference, $remarks)
    {
        $arrayData = [
            'Initiator' => $this->initiatorUsername,
            'SecurityCredential' => $this->setSecurityCredentials(),
            'CommandID' => $commandId,
            'SenderIdentifierType' => '4',
            'RecieverIdentifierType' => '4',
            'Amount' => $amount,
            'PartyA' => $this->lipaNaMpesaShortcode,
            'PartyB' => $receiverShortcode,
            'AccountReference' => $accountReference,
            'Remarks' => $remarks,
            'QueueTimeOutURL' => $this->queueTimeOutURL,
            'ResultURL' => $this->resultURL,
        ];

        $response = $this->setHttpResponse('/mpesa/b2b/v1/paymentrequest', 'POST', $arrayData);

        return $response;
    }

    /**
     * Generate a dynamic QR code for M-Pesa payments
     *
     * @param  string  $merchantName The name of the merchant/business
     * @param  string  $transactionReference A unique reference for the transaction
     * @param  float  $amount The amount to be paid
     * @param  string  $transactionType Type of transaction (BG: Buy Goods, WA: Withdraw Agent, PB: Pay Bill, SM: Send Money, SB: Send Business)
     * @param  string  $creditPartyIdentifier The till number, paybill, or phone number receiving payment
     * @param  string  $size The size of the QR code in pixels (default: 300)
     * @return string JSON response containing the QR code data
     *
     * @throws InvalidArgumentException When an invalid transaction type is provided
     */
    public function generateDynamicQRCode($merchantName, $transactionReference, $amount, $transactionType, $creditPartyIdentifier, $size = '300')
    {
        $supportedTransactionTypes = ['BG', 'WA', 'PB', 'SM', 'SB'];

        if (! in_array($transactionType, $supportedTransactionTypes)) {
            throw new InvalidArgumentException('Invalid transaction type. Supported types are: ' . implode(', ', $supportedTransactionTypes));
        }

        $data = [
            'MerchantName' => $merchantName,
            'RefNo' => $transactionReference,
            'Amount' => $amount,
            'TrxCode' => $transactionType,
            'CPI' => $creditPartyIdentifier,
            'Size' => $size,
        ];

        $response = $this->setHttpResponse('/mpesa/qrcode/v1/generate', 'POST', $data);

        return $response;
    }

    /**
     * Create M-Pesa Standing Order (M-Pesa Ratiba)
     *
     * Initiates a standing order request that allows automatic recurring payments from a customer to a business.
     *
     * @param  string  $orderName Unique name for the standing order
     * @param  string  $startDate Start date in YYYYMMDD format
     * @param  string  $endDate End date in YYYYMMDD format
     * @param  string  $amount The amount to be deducted in each transaction (whole numbers only)
     * @param  string  $phoneNumber Customer's phone number in format 254XXXXXXXXX
     * @param  string  $accountReference Account identifier for PayBill transactions (max 12 chars)
     * @param  string  $transactionDesc Description of the transaction (max 13 chars)
     * @param  string  $frequency Payment frequency: 1(One-Off), 2(Daily), 3(Weekly), 4(Monthly), 5(Bi-Monthly), 6(Quarterly), 7(Half-Year), 8(Yearly)
     * @param  string  $transactionType Either "Standing Order Customer Pay Bill" or "Standing Order Customer Pay Marchant"
     * @param  string  $receiverPartyIdentifierType "4" for PayBill or "2" for Till Number
     * @return string JSON response containing the standing order creation status
     *
     * @throws InvalidArgumentException When invalid frequency or transaction type is provided
     */
    public function createRatibaStandingOrder(
        $orderName,
        $startDate,
        $endDate,
        $businessShortCode,
        $amount,
        $phoneNumber,
        $callBackURL,
        $accountReference,
        $transactionDesc,
        $frequency,
        $transactionType,
        $receiverPartyIdentifierType
    ) {
        $validFrequencies = ['1', '2', '3', '4', '5', '6', '7', '8'];
        $validReceiverPartyIdentifierType = ['2', '4'];

        if (! in_array($frequency, $validFrequencies)) {
            throw new InvalidArgumentException('Invalid frequency. Supported values are: ' . implode(', ', $validFrequencies));
        }

        if (! in_array($receiverPartyIdentifierType, $validReceiverPartyIdentifierType)) {
            throw new InvalidArgumentException('Invalid receiver Party Identifier Type. Supported values are: ' . implode(', ', $validReceiverPartyIdentifierType));
        }

        $data = [
            'StandingOrderName' => $orderName,
            'StartDate' => $startDate,
            'EndDate' => $endDate,
            'BusinessShortCode' => $businessShortCode ?? $this->lipaNaMpesaShortcode,
            'TransactionType' => $transactionType,
            'ReceiverPartyIdentifierType' => $receiverPartyIdentifierType,
            'Amount' => $amount,
            'PartyA' => $phoneNumber,
            'CallBackURL' => $callBackURL ?? $this->callBackURL,
            'AccountReference' => $accountReference,
            'TransactionDesc' => $transactionDesc,
            'Frequency' => $frequency,
        ];

        $response = $this->setHttpResponse('/standingorder/v1/createStandingOrderExternal', 'POST', $data);

        return $response;
    }

    /**
     * Opt-in to M-PESA Bill Manager for organizations.
     * This API is used to opt-in as a biller to the M-PESA Bill Manager features.
     *
     * @param  string  $shortcode The organization's shortcode (Paybill or Buygoods) used to identify the organization and receive transactions.
     * @param  string  $email The official contact email address for the organization signing up to bill manager.
     * @param  string  $officialContact The official contact phone number for the organization signing up to bill manager.
     * @param  int  $sendReminders Flag to enable or disable SMS payment reminders for invoices sent.
     * @param  string  $logo Image to be embedded in the invoices and receipts sent to the customer.
     * @param  string  $callbackURL The callback URL to be invoked by the payments API to push payments done to the paybill.
     * @return array JSON response containing the opt-in status
     */
    public function billManagerOptInTo(
        $shortcode,
        $email,
        $officialContact,
        $sendReminders,
        $logo,
        $callbackURL = null
    ) {
        $data = [
            'shortcode' => $shortcode ?? $this->lipaNaMpesaShortcode,
            'email' => $email,
            'officialContact' => $officialContact,
            'sendReminders' => $sendReminders,
            'logo' => $logo,
            'callbackurl' => $callbackURL ?? $this->lipaNaMpesaCallbackURL,
        ];

        $response = $this->setHttpResponse('/v1/billmanager-invoice/optin', 'POST', $data);

        return $response;
    }

    /**
     * Single Invoicing - Generic API for sending customized individual e-invoices.
     * This API enables you to create and send e-invoices to your customers.
     *
     * @param  string  $externalReference Unique invoice name for referencing an invoice.
     * @param  string  $billedFullName The name of the recipient to receive the invoice details.
     * @param  string  $billedPhoneNumber The phone number to receive invoice details via SMS.
     * @param  string  $billedPeriod Month and Year of the billed period.
     * @param  string  $invoiceName A descriptive invoice name for what your customer is being billed.
     * @param  string  $dueDate The date you expect the customer to have paid the invoice amount.
     * @param  string  $accountReference The account number being invoiced that uniquely identifies a customer.
     * @param  string  $amount Total Invoice amount to be paid in Kenyan Shillings.
     * @param  array  $invoiceItems Additional billable items to be included in the invoice.
     * @return array JSON response containing the invoice sending status
     */
    public function billManagerSingleInvoicing(
        $externalReference,
        $billedFullName,
        $billedPhoneNumber,
        $billedPeriod,
        $invoiceName,
        $dueDate,
        $accountReference,
        $amount,
        $invoiceItems = []
    ) {
        $data = [
            'externalReference' => $externalReference,
            'billedFullName' => $billedFullName,
            'billedPhoneNumber' => $billedPhoneNumber,
            'billedPeriod' => $billedPeriod,
            'invoiceName' => $invoiceName,
            'dueDate' => $dueDate,
            'accountReference' => $accountReference,
            'amount' => $amount,
            'invoiceItems' => $invoiceItems,
        ];

        $response = $this->setHttpResponse('/v1/billmanager-invoice/single-invoicing', 'POST', $data);

        return $response;
    }

    /**
     * Bulk Invoicing - Generic API for sending multiple e-invoices to customers.
     * This API enables you to create and send e-invoices to your customers in bulk.
     *
     * @param  array  $invoices A collection of invoices to be sent in bulk.
     * Each invoice should contain the following keys:
     *                          - externalReference: Unique invoice name for referencing an invoice.
     *                          - billedFullName: The name of the recipient to receive the invoice details.
     *                          - billedPhoneNumber: The phone number to receive invoice details via SMS.
     *                          - billedPeriod: Month and Year of the billed period.
     *                          - invoiceName: A descriptive invoice name for what your customer is being billed.
     *                          - dueDate: The date you expect the customer to have paid the invoice amount.
     *                          - accountReference: The account number being invoiced that uniquely identifies a customer.
     *                          - amount: Total Invoice amount to be paid in Kenyan Shillings.
     *                          - invoiceItems: Additional billable items to be included in the invoice.
     * @return array JSON response containing the bulk invoice sending status
     */
    public function billManagerBulkInvoicing($invoices)
    {
        $requiredFields = [
            'externalReference',
            'billedFullName',
            'billedPhoneNumber',
            'billedPeriod',
            'invoiceName',
            'dueDate',
            'accountReference',
            'amount',
        ];

        foreach ($invoices as $invoice) {
            $missingFields = array_diff($requiredFields, array_keys($invoice));
            if (! empty($missingFields)) {
                throw new InvalidArgumentException(
                    'Missing required fields: ' . implode(', ', $missingFields)
                );
            }
        }

        $data = $invoices;

        $response = $this->setHttpResponse('/v1/billmanager-invoice/bulk-invoicing', 'POST', $data);

        return $response;
    }

    /**
     * Payments and Reconciliation - Generic API for processing payments and sending e-receipts.
     * This API enables your customers to receive e-receipts for payments made to your paybill account.
     *
     * @param  string  $transactionId The M-PESA generated reference.
     * @param  numeric  $paidAmount Amount Paid In KES.
     * @param  numeric  $msisdn The customers PhoneNumber debited.
     * @param  string  $dateCreated The date the payment was done and recorded in the BillManager System.
     * @param  string  $accountReference This is the account number being invoiced that uniquely identifies a customer.
     * @param  numeric  $shortCode This is organizations shortcode (Paybill or Buygoods - A 5 to 6 digit account number) used to identify an organization and receive the transaction.
     * @return array JSON response containing the payment processing status
     */
    public function billManagerPaymentReconciliation(
        $transactionId,
        $paidAmount,
        $customerPhoneNumber,
        $dateCreated,
        $accountReference,
        $shortCode
    ) {
        $data = [
            'transactionId' => $transactionId,
            'paidAmount' => $paidAmount,
            'msisdn' => $customerPhoneNumber,
            'dateCreated' => $dateCreated,
            'accountReference' => $accountReference,
            'shortCode' => $shortCode ?? $this->lipaNaMpesaShortcode,
        ];

        $response = $this->setHttpResponse('/v1/billmanager-invoice/reconciliation', 'POST', $data);

        return $response;
    }

    /**
     * Cancel a single invoice.
     * This API allows you to recall a sent invoice. This means the invoice will cease to exist and cannot be used as a reference to a payment.
     *
     * @param  string  $externalReference The external reference number of the invoice to be canceled.
     * @return array JSON response containing the status of the invoice cancellation
     */
    public function billManagerCancelSingleInvoice($externalReference)
    {
        $data = [
            'externalReference' => $externalReference,
        ];

        $response = $this->setHttpResponse('/v1/billmanager-invoice/cancel-single-invoice', 'POST', $data);

        return $response;
    }

    /**
     * Cancel multiple invoices.
     * This API allows you to recall more than one sent invoice.
     *
     * @param  array  $externalReferences An array of external reference numbers of the invoices to be canceled.
     * @return array JSON response containing the status of the invoice cancellation
     */
    public function billManagerCancelBulkInvoices($externalReferences)
    {
        $data = [];
        foreach ($externalReferences as $externalReference) {
            $data[] = ['externalReference' => $externalReference];
        }

        $response = $this->setHttpResponse('/v1/billmanager-invoice/cancel-bulk-invoices', 'POST', $data);

        return $response;
    }

    /**
     * Update Optin details.
     * This API is used to update opt-in details.
     *
     * @param  string  $shortcode The shortcode for the bill manager.
     * @param  string  $email The official contact email address for the organization.
     * @param  string  $officialContact The official contact phone number for the organization.
     * @param  int  $sendReminders Flag to enable or disable SMS payment reminders.
     * @param  string  $logo The image to be embedded in invoices and receipts.
     * @param  string  $callbackurl The callback URL for payment notifications.
     * @return array JSON response containing the status of the opt-in details update
     */
    public function billManagerUpdateOptinDetails($shortcode, $email, $officialContact, $sendReminders, $logo, $callbackurl = null)
    {
        $data = [
            'shortcode' => $shortcode ?? $this->lipaNaMpesaShortcode,
            'email' => $email,
            'officialContact' => $officialContact,
            'sendReminders' => $sendReminders,
            'logo' => $logo,
            'callbackurl' => $callbackurl ?? $this->lipaNaMpesaCallbackURL,
        ];

        $response = $this->setHttpResponse('/v1/billmanager-invoice/change-optin-details', 'POST', $data);

        return $response;
    }

    /**
     * Tax Remittance API enables businesses to remit tax to Kenya Revenue Authority (KRA).
     * This API requires prior integration with KRA for tax declaration, payment registration number (PRN) generation,
     * and exchange of other tax-related information.
     *
     * @param  string  $amount The transaction amount to be remitted to KRA
     * @param  string  $accountReference The payment registration number (PRN) issued by KRA
     * @param  string  $remarks Any additional information to be associated with the transaction (max 100 characters)
     * @return string JSON response containing the tax remittance status
     */
    public function taxRemittance($amount, $accountReference, $remarks = 'Tax Remittance to KRA')
    {
        $arrayData = [
            'Initiator' => $this->initiatorUsername,
            'SecurityCredential' => $this->setSecurityCredentials(),
            'CommandID' => 'PayTaxToKRA',
            'SenderIdentifierType' => '4',
            'RecieverIdentifierType' => '4',
            'Amount' => $amount,
            'PartyA' => $this->lipaNaMpesaShortcode,
            'PartyB' => '572572',
            'AccountReference' => $accountReference,
            'Remarks' => $remarks,
            'QueueTimeOutURL' => $this->queueTimeOutURL,
            'ResultURL' => $this->resultURL,
        ];

        $response = $this->setHttpResponse('/mpesa/b2b/v1/remittax', 'POST', $arrayData);

        return $response;
    }

    /**
     * B2B Express Checkout (USSD Push to Till) enables merchants to initiate USSD Push to till,
     * enabling their fellow merchants to pay from their own till numbers to the vendor's paybill.
     *
     * @param  string  $primaryShortCode The debit party, the merchant's till (organization sending money) shortCode/tillNumber
     * @param  string  $receiverShortCode The credit party, the vendor (payBill Account) receiving the amount from the merchant
     * @param  string  $amount Amount to be sent to vendor
     * @param  string  $paymentRef Reference to the payment being made (appears in the text for easy reference by the merchant)
     * @param  string  $callbackUrl The endpoint from the vendor system that will be used to send back the confirmation response
     * @param  string  $partnerName The organization friendly name used by the vendor as known by the Merchant
     * @param  string  $requestRefId Random unique identifier sent by the vendor system for tracking the process
     * @return string JSON response containing the USSD push initiation status
     */
    public function b2bExpressCheckout($primaryShortCode, $receiverShortCode, $amount, $paymentRef, $callbackUrl, $partnerName, $requestRefId = null)
    {
        $arrayData = [
            'primaryShortCode' => $primaryShortCode,
            'receiverShortCode' => $receiverShortCode,
            'amount' => $amount,
            'paymentRef' => $paymentRef,
            'callbackUrl' => $callbackUrl,
            'partnerName' => $partnerName,
            'RequestRefID' => $requestRefId ?? $this->generateRequestRefId(),
        ];

        $response = $this->setHttpResponse('/v1/ussdpush/get-msisdn', 'POST', $arrayData);

        return $response;
    }

    /**
     * Generate a unique request reference ID for B2B Express Checkout
     *
     * @return string Unique identifier
     */
    private function generateRequestRefId()
    {
        return uniqid('b2b_express_', true);
    }
}
