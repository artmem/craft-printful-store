<?php

namespace artmem\printfulstore\services;

use artmem\printfulstore\exceptions\ApiException;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\helpers\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;

/**
 * Thin client for the Printful API (v1).
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Printful extends Component
{
    // Const Properties
    // =========================================================================

    private const BASE_URL = 'https://api.printful.com/';

    /**
     * Printful caps list endpoints at 100 items per page.
     */
    private const PAGE_SIZE = 100;

    /**
     * @var int Seconds to cache catalog product lookups
     */
    private const CATALOG_CACHE_DURATION = 86400;

    /**
     * Webhook event types the plugin handles.
     */
    public const WEBHOOK_TYPES = ['product_synced', 'product_updated', 'product_deleted'];

    // Private Properties
    // =========================================================================

    /**
     * @var Client|null
     */
    private ?Client $_client = null;

    // Public Methods
    // =========================================================================

    /**
     * Returns every sync product in the store, following pagination.
     *
     * @return array<int, array<string, mixed>>
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getAllProducts(): array
    {
        $products = [];
        $offset = 0;

        do {
            $data = $this->_request('GET', 'store/products', [
                'query' => ['offset' => $offset, 'limit' => self::PAGE_SIZE],
            ]);

            $page = $data['result'] ?? [];
            array_push($products, ...$page);

            $total = (int)($data['paging']['total'] ?? count($products));
            $offset += self::PAGE_SIZE;
        } while ($page !== [] && $offset < $total);

        return $products;
    }

    /**
     * Returns a sync product with its variants, or null if it no longer exists.
     *
     * @param int $id Printful sync product ID
     * @return array<string, mixed>|null
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getProduct(int $id): ?array
    {
        try {
            $data = $this->_request('GET', "store/products/{$id}");
        } catch (ApiException $e) {
            if ($e->statusCode === 404) {
                return null;
            }
            throw $e;
        }

        return $data['result'] ?? null;
    }

    /**
     * Returns a catalog product (the blank the design is printed on) and its
     * catalog variants, cached for a day. Catalog data rarely changes, and one
     * catalog product is shared by many sync products.
     *
     * @param int $id Printful catalog product ID
     * @return array{product: array<string, mixed>, variants: array<int, array<string, mixed>>}|null
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getCatalogProduct(int $id): ?array
    {
        $cacheKey = "printful-store:catalog-product:v2:{$id}";
        $cached = Craft::$app->getCache()->get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $data = $this->_request('GET', "products/{$id}");
        } catch (ApiException $e) {
            if ($e->statusCode === 404) {
                return null;
            }
            throw $e;
        }

        $product = $data['result']['product'] ?? null;

        if (!is_array($product)) {
            return null;
        }

        $catalog = [
            'product' => $product,
            'variants' => is_array($data['result']['variants'] ?? null) ? $data['result']['variants'] : [],
        ];

        Craft::$app->getCache()->set($cacheKey, $catalog, self::CATALOG_CACHE_DURATION);

        return $catalog;
    }

    /**
     * Returns shipping rates for a recipient and catalog variants.
     *
     * @param array<string, string> $recipient
     * @param array<int, array{variant_id: int, quantity: int}> $items Catalog variant IDs
     * @param string $currency
     * @return array<int, array<string, mixed>>
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getShippingRates(array $recipient, array $items, string $currency): array
    {
        $data = $this->_request('POST', 'shipping/rates', [
            'json' => [
                'recipient' => $recipient,
                'items' => $items,
                'currency' => $currency,
                'locale' => 'en_US',
            ],
        ]);

        return $data['result'] ?? [];
    }

    /**
     * Estimates an order's costs without creating it. Printful validates the
     * recipient here (e.g. that state and ZIP agree), which the shipping rates
     * endpoint does not, so this catches bad addresses before payment.
     *
     * @param array<string, string> $recipient
     * @param array<int, array{variant_id: int, quantity: int}> $items Catalog variant IDs
     * @return array<string, mixed>
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function estimateCosts(array $recipient, array $items): array
    {
        $data = $this->_request('POST', 'orders/estimate-costs', [
            'json' => [
                'recipient' => $recipient,
                'items' => $items,
            ],
        ]);

        return $data['result'] ?? [];
    }

    /**
     * Creates an order. Items must reference sync variants (`sync_variant_id`)
     * so Printful uses the store's print files.
     *
     * @param array<string, mixed> $order
     * @param bool $confirm Whether to submit for fulfillment, or leave as a draft
     * @return array<string, mixed>
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function createOrder(array $order, bool $confirm): array
    {
        $data = $this->_request('POST', 'orders', [
            'query' => ['confirm' => $confirm ? 'true' : 'false'],
            'json' => $order,
        ]);

        return $data['result'] ?? [];
    }

    /**
     * Returns an order by its external ID, or null if Printful has no such order.
     *
     * @param string $externalId
     * @return array<string, mixed>|null
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getOrderByExternalId(string $externalId): ?array
    {
        try {
            $data = $this->_request('GET', 'orders/@' . rawurlencode($externalId));
        } catch (ApiException $e) {
            if ($e->statusCode === 404) {
                return null;
            }
            throw $e;
        }

        return $data['result'] ?? null;
    }

    /**
     * Points the store's webhook at the given URL.
     *
     * @param string $url
     * @return array<string, mixed>
     * @throws ApiException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function setWebhook(string $url): array
    {
        $data = $this->_request('POST', 'webhooks', [
            'json' => ['url' => $url, 'types' => self::WEBHOOK_TYPES],
        ]);

        return $data['result'] ?? [];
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
        try {
            $response = $this->_client()->request($method, $uri, $options);
            return Json::decode((string)$response->getBody()) ?? [];
        } catch (BadResponseException $e) {
            $body = Json::decodeIfJson((string)$e->getResponse()->getBody());
            $detail = is_array($body) ? ($body['error']['message'] ?? $body['result'] ?? '') : '';
            $status = $e->getResponse()->getStatusCode();
            Craft::error("Printful {$method} {$uri} failed ({$status}): " . (is_string($detail) ? $detail : Json::encode($detail)), __METHOD__);
            throw new ApiException(is_string($detail) && $detail !== '' ? $detail : "Printful returned HTTP {$status}.", $status, $e);
        } catch (GuzzleException $e) {
            Craft::error("Printful {$method} {$uri} failed: " . $e->getMessage(), __METHOD__);
            throw new ApiException('Could not reach Printful.', null, $e);
        }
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

        $settings = PrintfulStore::getInstance()->getSettings();
        $headers = [
            'Authorization' => 'Bearer ' . $settings->getPrintfulApiKey(),
            'Accept' => 'application/json',
        ];

        if ($storeId = $settings->getPrintfulStoreId()) {
            $headers['X-PF-Store-Id'] = $storeId;
        }

        $this->_client = Craft::createGuzzleClient([
            'base_uri' => self::BASE_URL,
            'headers' => $headers,
            'timeout' => 20,
        ]);

        return $this->_client;
    }
}
