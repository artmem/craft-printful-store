<?php

namespace artmem\printfulstore\services;

use artmem\printfulstore\exceptions\ApiException;
use artmem\printfulstore\helpers\Money;
use artmem\printfulstore\models\Order;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\helpers\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;

/**
 * Client for the PayPal Orders API v2.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class PayPal extends Component
{
    // Const Properties
    // =========================================================================

    private const LIVE_BASE = 'https://api-m.paypal.com/';
    private const SANDBOX_BASE = 'https://api-m.sandbox.paypal.com/';

    // Private Properties
    // =========================================================================

    /**
     * @var string|null
     */
    private ?string $_accessToken = null;

    /**
     * @var Client|null
     */
    private ?Client $_client = null;

    // Public Methods
    // =========================================================================

    /**
     * Creates a PayPal order for an unsaved store order and returns its PayPal ID.
     *
     * @param Order $order
     * @return string
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function createOrder(Order $order): string
    {
        $currency = $order->currency;
        $items = [];

        foreach ($order->lineItems as $line) {
            $name = $line['title'] . ($line['variantName'] !== '' ? " ({$line['variantName']})" : '');
            $items[] = [
                'name' => mb_substr($name, 0, 127),
                'sku' => mb_substr((string)$line['sku'], 0, 127),
                'quantity' => (string)$line['quantity'],
                'unit_amount' => ['currency_code' => $currency, 'value' => $line['price']],
            ];
        }

        $recipient = $order->recipient;
        $address = array_filter([
            'address_line_1' => $recipient['address1'] ?? '',
            'address_line_2' => $recipient['address2'] ?? '',
            'admin_area_2' => $recipient['city'] ?? '',
            'admin_area_1' => $recipient['state_code'] ?? '',
            'postal_code' => $recipient['zip'] ?? '',
            'country_code' => $recipient['country_code'] ?? '',
        ], fn($value) => $value !== '');

        $data = $this->_request('POST', 'v2/checkout/orders', [
            'json' => [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => $order->reference,
                    'custom_id' => $order->reference,
                    'amount' => [
                        'currency_code' => $currency,
                        'value' => $order->total,
                        'breakdown' => [
                            'item_total' => ['currency_code' => $currency, 'value' => $order->subtotal],
                            'shipping' => ['currency_code' => $currency, 'value' => $order->shipping],
                        ],
                    ],
                    'items' => $items,
                    'shipping' => [
                        'name' => ['full_name' => $recipient['name'] ?? ''],
                        'address' => $address,
                    ],
                ]],
                // Lock the shipping address to the one rates were quoted for —
                // otherwise the buyer could change it inside PayPal and Printful
                // would ship to an address the shipping price wasn't based on.
                'payment_source' => [
                    'paypal' => [
                        'experience_context' => [
                            'shipping_preference' => 'SET_PROVIDED_ADDRESS',
                            'user_action' => 'PAY_NOW',
                        ],
                    ],
                ],
            ],
        ]);

        if (empty($data['id'])) {
            throw new ApiException('PayPal did not return an order ID.');
        }

        return $data['id'];
    }

    /**
     * Captures an approved PayPal order and returns the capture details.
     *
     * @param string $payPalOrderId
     * @return array{status: string, captureId: ?string, amount: ?string, currency: ?string, email: ?string, name: ?string}
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function captureOrder(string $payPalOrderId): array
    {
        $data = $this->_request('POST', 'v2/checkout/orders/' . rawurlencode($payPalOrderId) . '/capture', [
            'body' => '{}',
        ]);

        $capture = $data['purchase_units'][0]['payments']['captures'][0] ?? [];
        $payer = $data['payer'] ?? [];
        $name = trim(($payer['name']['given_name'] ?? '') . ' ' . ($payer['name']['surname'] ?? ''));

        return [
            'status' => (string)($data['status'] ?? ''),
            'captureId' => $capture['id'] ?? null,
            'amount' => isset($capture['amount']['value']) ? Money::normalize($capture['amount']['value']) : null,
            'currency' => $capture['amount']['currency_code'] ?? null,
            'email' => $payer['email_address'] ?? null,
            'name' => $name !== '' ? $name : null,
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * @param string $method
     * @param string $uri
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _request(string $method, string $uri, array $options = []): array
    {
        $options['headers'] = array_merge($options['headers'] ?? [], [
            'Authorization' => 'Bearer ' . $this->_getAccessToken(),
            'Content-Type' => 'application/json',
        ]);

        try {
            $response = $this->_client()->request($method, $uri, $options);
            return Json::decode((string)$response->getBody()) ?? [];
        } catch (BadResponseException $e) {
            $status = $e->getResponse()->getStatusCode();
            $body = (string)$e->getResponse()->getBody();
            $decoded = Json::decodeIfJson($body);
            $issue = is_array($decoded) ? ($decoded['details'][0]['issue'] ?? $decoded['name'] ?? '') : '';
            Craft::error("PayPal {$method} {$uri} failed ({$status}): {$body}", __METHOD__);
            throw new ApiException(
                $issue !== '' ? "PayPal error: {$issue}" : "PayPal returned HTTP {$status}.",
                $status,
                $e,
                $issue !== '' ? $issue : null,
            );
        } catch (GuzzleException $e) {
            Craft::error("PayPal {$method} {$uri} failed: " . $e->getMessage(), __METHOD__);
            throw new ApiException('Could not reach PayPal.', null, $e);
        }
    }

    /**
     * @return string
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _getAccessToken(): string
    {
        if ($this->_accessToken !== null) {
            return $this->_accessToken;
        }

        $settings = PrintfulStore::getInstance()->getSettings();

        try {
            $response = $this->_client()->post('v1/oauth2/token', [
                'auth' => [$settings->getPayPalClientId(), $settings->getPayPalSecret()],
                'form_params' => ['grant_type' => 'client_credentials'],
            ]);
        } catch (GuzzleException $e) {
            Craft::error('PayPal authentication failed: ' . $e->getMessage(), __METHOD__);
            throw new ApiException('Could not authenticate with PayPal. Check the client ID and secret.', null, $e);
        }

        $token = Json::decode((string)$response->getBody())['access_token'] ?? null;

        if (!is_string($token) || $token === '') {
            throw new ApiException('PayPal did not return an access token.');
        }

        return $this->_accessToken = $token;
    }

    /**
     * @return Client
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _client(): Client
    {
        if ($this->_client !== null) {
            return $this->_client;
        }

        $sandbox = PrintfulStore::getInstance()->getSettings()->getPayPalSandbox();

        return $this->_client = Craft::createGuzzleClient([
            'base_uri' => $sandbox ? self::SANDBOX_BASE : self::LIVE_BASE,
            'timeout' => 30,
        ]);
    }
}
