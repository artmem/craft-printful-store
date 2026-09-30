<?php

namespace artmem\printfulstore\services;

use artmem\printfulstore\exceptions\CheckoutException;
use artmem\printfulstore\helpers\Money;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\elements\Entry;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Session cart.
 *
 * The session stores only entry ID, sync variant ID, and quantity. Titles and
 * prices are read from the product entries each request, so a stale session
 * can never set its own price.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Cart extends Component
{
    // Const Properties
    // =========================================================================

    public const MAX_QUANTITY = 25;

    private const SESSION_KEY = 'printful-store.cart';

    // Private Properties
    // =========================================================================

    /**
     * @var array<string, array<string, mixed>>|null Memoized line items
     */
    private ?array $_lineItems = null;

    // Public Methods
    // =========================================================================

    /**
     * Adds a variant to the cart, or increases its quantity.
     *
     * @param int $entryId
     * @param int $variantId Printful sync variant ID
     * @param int $quantity
     * @throws CheckoutException
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function add(int $entryId, int $variantId, int $quantity = 1): void
    {
        $this->_assertQuantity($quantity);

        $entry = $this->_productQuery()->id($entryId)->one();
        $variant = $entry ? PrintfulStore::getInstance()->getProducts()->getVariant($entry, $variantId) : null;

        if (!$variant) {
            throw new CheckoutException(Craft::t('printful-store', 'That product is no longer available.'));
        }

        if (empty($variant['in_stock'])) {
            throw new CheckoutException(Craft::t('printful-store', 'That option is out of stock.'));
        }

        $items = $this->_getStored();
        $key = "{$entryId}:{$variantId}";
        $current = $items[$key]['quantity'] ?? 0;

        $items[$key] = [
            'entryId' => $entryId,
            'variantId' => $variantId,
            'quantity' => min($current + $quantity, self::MAX_QUANTITY),
        ];

        $this->_store($items);
    }

    /**
     * Sets a line's quantity. Zero removes it.
     *
     * @param string $key
     * @param int $quantity
     * @throws CheckoutException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function update(string $key, int $quantity): void
    {
        $items = $this->_getStored();

        if (!isset($items[$key])) {
            throw new CheckoutException(Craft::t('printful-store', 'That item isn’t in your cart.'));
        }

        if ($quantity <= 0) {
            $this->remove($key);
            return;
        }

        $this->_assertQuantity($quantity);
        $items[$key]['quantity'] = $quantity;
        $this->_store($items);
    }

    /**
     * @param string $key
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function remove(string $key): void
    {
        $items = $this->_getStored();
        unset($items[$key]);
        $this->_store($items);
    }

    /**
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function clear(): void
    {
        Craft::$app->getSession()->remove(self::SESSION_KEY);
        $this->_lineItems = null;
    }

    /**
     * Returns the cart's line items, priced from the product entries.
     * Items whose product or variant is gone or out of stock are skipped.
     *
     * @return array<string, array<string, mixed>> Keyed by "entryId:variantId"
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getLineItems(): array
    {
        if ($this->_lineItems !== null) {
            return $this->_lineItems;
        }

        $stored = $this->_getStored();

        if ($stored === []) {
            return $this->_lineItems = [];
        }

        $products = PrintfulStore::getInstance()->getProducts();
        $thumbnailHandle = PrintfulStore::getInstance()->getSettings()->thumbnailFieldHandle;
        $entries = $this->_productQuery()
            ->id(array_unique(array_column($stored, 'entryId')))
            ->indexBy('id')
            ->all();

        $lines = [];

        foreach ($stored as $key => $item) {
            $entry = $entries[$item['entryId']] ?? null;
            $variant = $entry ? $products->getVariant($entry, (int)$item['variantId']) : null;

            if (!$entry || !$variant || empty($variant['in_stock'])) {
                continue;
            }

            $price = Money::normalize($variant['price'] ?? 0);
            $thumbnail = $variant['thumbnail'] ?? $variant['preview'] ?? null;

            if (!$thumbnail && $thumbnailHandle !== '' && $entry->getFieldLayout()?->getFieldByHandle($thumbnailHandle)) {
                $thumbnail = (string)$entry->getFieldValue($thumbnailHandle);
            }

            // A small resized copy for cart, checkout and order lines.
            $thumbnail = $thumbnail ? PrintfulStore::getInstance()->getMockups()->url($thumbnail, 160) : null;

            $lines[$key] = [
                'key' => $key,
                'entryId' => $entry->id,
                'variantId' => (int)$variant['id'],
                'catalogVariantId' => (int)($variant['variant_id'] ?? 0),
                'title' => (string)$entry->title,
                'variantName' => $this->_variantLabel($variant),
                'sku' => (string)($variant['sku'] ?? ''),
                'price' => $price,
                'quantity' => (int)$item['quantity'],
                'lineTotal' => Money::fromCents(Money::toCents($price) * (int)$item['quantity']),
                'thumbnail' => $thumbnail,
                'url' => $entry->getUrl(),
            ];
        }

        return $this->_lineItems = $lines;
    }

    /**
     * @return int
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getItemCount(): int
    {
        return (int)array_sum(array_column($this->getLineItems(), 'quantity'));
    }

    /**
     * @return string
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getSubtotal(): string
    {
        $cents = 0;

        foreach ($this->getLineItems() as $line) {
            $cents += Money::toCents($line['price']) * $line['quantity'];
        }

        return Money::fromCents($cents);
    }

    /**
     * Fingerprint of what's being bought and at what price. Shipping quotes
     * are tied to it, so changing the cart invalidates them.
     *
     * @return string
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getHash(): string
    {
        $parts = array_map(
            fn(array $line) => "{$line['variantId']}x{$line['quantity']}@{$line['price']}",
            $this->getLineItems(),
        );
        sort($parts);

        return sha1(implode('|', $parts));
    }

    /**
     * Cart data for JSON responses and templates.
     *
     * @return array{items: array<string, array<string, mixed>>, itemCount: int, subtotal: string, currency: string}
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function toArray(): array
    {
        return [
            'items' => $this->getLineItems(),
            'itemCount' => $this->getItemCount(),
            'subtotal' => $this->getSubtotal(),
            'currency' => PrintfulStore::getInstance()->getSettings()->currency,
        ];
    }

    // Private Methods
    // =========================================================================

    /**
     * Query limited to live entries in the product section, so arbitrary
     * entry IDs can't be added to the cart.
     *
     * @return \craft\elements\db\EntryQuery
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _productQuery(): \craft\elements\db\EntryQuery
    {
        return Entry::find()->sectionId(PrintfulStore::getInstance()->getProducts()->getSection()->id);
    }

    /**
     * Returns the option part of a Printful variant name
     * ("Classic Tee / Black / S" → "Black / S").
     *
     * Built from the name rather than the `options` map because MySQL's JSON
     * columns don't preserve object key order.
     *
     * @param array<string, mixed> $variant
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _variantLabel(array $variant): string
    {
        $parts = array_map('trim', explode('/', (string)($variant['name'] ?? '')));

        // "Mug" has no options: return '' rather than repeating the product name.
        return count($parts) > 1 ? implode(' / ', array_slice($parts, 1)) : '';
    }

    /**
     * @param int $quantity
     * @throws CheckoutException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _assertQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new CheckoutException(Craft::t('printful-store', 'Quantity must be between 1 and {max}.', [
                'max' => self::MAX_QUANTITY,
            ]));
        }
    }

    /**
     * @return array<string, array{entryId: int, variantId: int, quantity: int}>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _getStored(): array
    {
        $items = Craft::$app->getSession()->get(self::SESSION_KEY, []);
        return is_array($items) ? $items : [];
    }

    /**
     * @param array<string, array{entryId: int, variantId: int, quantity: int}> $items
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _store(array $items): void
    {
        Craft::$app->getSession()->set(self::SESSION_KEY, $items);
        $this->_lineItems = null;
    }
}
