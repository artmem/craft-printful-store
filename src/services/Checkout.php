<?php

namespace artmem\printfulstore\services;

use artmem\printfulstore\enums\OrderStatus;
use artmem\printfulstore\exceptions\ApiException;
use artmem\printfulstore\exceptions\CheckoutException;
use artmem\printfulstore\helpers\Money;
use artmem\printfulstore\models\Order;
use artmem\printfulstore\PrintfulStore;
use Craft;
use DateTime;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Checkout flow: quote shipping → create PayPal order → capture → send to Printful.
 *
 * Nothing the browser sends is trusted for money. Shipping rates are quoted
 * and kept server-side; the browser only picks a rate ID. The order is priced
 * and saved when the PayPal order is created, and the captured amount is
 * checked against it before anything goes to Printful.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Checkout extends Component
{
    // Const Properties
    // =========================================================================

    private const SESSION_QUOTE = 'printful-store.quote';
    private const SESSION_ORDERS = 'printful-store.orders';
    private const SESSION_LAST_ORDER = 'printful-store.lastOrder';

    /**
     * Countries where Printful requires a state/province code.
     */
    private const STATE_REQUIRED = ['US', 'CA', 'AU'];

    // Public Methods
    // =========================================================================

    /**
     * Quotes shipping for the current cart and stores the quote in the session.
     *
     * @param array<string, mixed> $address Raw address fields from the checkout form
     * @return array<int, array<string, mixed>> Rates, cheapest first
     * @throws CheckoutException
     * @throws ApiException
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function quoteShipping(array $address): array
    {
        $plugin = PrintfulStore::getInstance();
        $cart = $plugin->getCart();
        $lines = $cart->getLineItems();

        if ($lines === []) {
            throw new CheckoutException(Craft::t('printful-store', 'Your cart is empty.'));
        }

        $recipient = $this->normalizeRecipient($address);
        $currency = $plugin->getSettings()->currency;
        $items = array_values(array_map(fn(array $line) => [
            'variant_id' => $line['catalogVariantId'],
            'quantity' => $line['quantity'],
        ], $lines));

        $this->_validateRecipient($recipient, $items);

        $rates = [];

        foreach ($plugin->getPrintful()->getShippingRates($recipient, $items, $currency) as $rate) {
            if (empty($rate['id']) || !isset($rate['rate'])) {
                continue;
            }

            $rates[$rate['id']] = [
                'id' => (string)$rate['id'],
                'name' => $this->_rateName((string)($rate['name'] ?? $rate['id'])),
                'rate' => Money::normalize($rate['rate']),
                'currency' => (string)($rate['currency'] ?? $currency),
                'minDeliveryDays' => $rate['minDeliveryDays'] ?? null,
                'maxDeliveryDays' => $rate['maxDeliveryDays'] ?? null,
            ];
        }

        uasort($rates, fn(array $a, array $b) => Money::toCents($a['rate']) <=> Money::toCents($b['rate']));

        Craft::$app->getSession()->set(self::SESSION_QUOTE, [
            'recipient' => $recipient,
            'rates' => $rates,
            'cartHash' => $cart->getHash(),
        ]);

        return array_values($rates);
    }

    /**
     * Prices and saves a pending order, and creates the matching PayPal order.
     *
     * @param string $rateId Printful shipping method ID chosen by the shopper
     * @return string PayPal order ID
     * @throws CheckoutException
     * @throws ApiException
     * @throws InvalidConfigException
     * @throws \yii\db\Exception
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function createPayPalOrder(string $rateId): string
    {
        $plugin = PrintfulStore::getInstance();
        $cart = $plugin->getCart();
        $session = Craft::$app->getSession();
        $quote = $session->get(self::SESSION_QUOTE);
        $lines = $cart->getLineItems();

        if ($lines === []) {
            throw new CheckoutException(Craft::t('printful-store', 'Your cart is empty.'));
        }

        if (!is_array($quote) || ($quote['cartHash'] ?? null) !== $cart->getHash()) {
            throw new CheckoutException(Craft::t('printful-store', 'Your cart changed. Please recalculate shipping.'));
        }

        $rate = $quote['rates'][$rateId] ?? null;
        $currency = $plugin->getSettings()->currency;

        if (!$rate || $rate['currency'] !== $currency) {
            throw new CheckoutException(Craft::t('printful-store', 'Please choose a shipping option.'));
        }

        $subtotalCents = 0;
        $lineItems = [];

        foreach ($lines as $line) {
            $subtotalCents += Money::toCents($line['price']) * $line['quantity'];
            $lineItems[] = array_intersect_key($line, array_flip([
                'entryId', 'variantId', 'catalogVariantId', 'title', 'variantName', 'sku', 'price', 'quantity', 'lineTotal', 'thumbnail',
            ]));
        }

        $shippingCents = Money::toCents($rate['rate']);
        $orders = $plugin->getOrders();

        $order = new Order();
        $order->reference = $orders->generateReference();
        $order->status = OrderStatus::Pending;
        $order->currency = $currency;
        $order->lineItems = $lineItems;
        $order->recipient = $quote['recipient'];
        $order->customerEmail = $quote['recipient']['email'] ?? null;
        $order->customerName = $quote['recipient']['name'] ?? null;
        $order->shippingMethod = $rate['id'];
        $order->shippingName = $rate['name'];
        $order->subtotal = Money::fromCents($subtotalCents);
        $order->shipping = Money::fromCents($shippingCents);
        $order->total = Money::fromCents($subtotalCents + $shippingCents);

        $order->paypalOrderId = $plugin->getPayPal()->createOrder($order);
        $orders->saveOrder($order);

        $owned = $session->get(self::SESSION_ORDERS, []);
        $owned[] = $order->paypalOrderId;
        $session->set(self::SESSION_ORDERS, array_slice(array_unique($owned), -10));

        return $order->paypalOrderId;
    }

    /**
     * Captures payment for an approved PayPal order and sends it to Printful.
     *
     * Safe to call twice: an order that's already been captured is returned as-is.
     *
     * @param string $payPalOrderId
     * @return Order
     * @throws CheckoutException
     * @throws ApiException
     * @throws \yii\db\Exception
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function capturePayPalOrder(string $payPalOrderId): Order
    {
        $session = Craft::$app->getSession();
        $plugin = PrintfulStore::getInstance();
        $orders = $plugin->getOrders();

        if (!in_array($payPalOrderId, $session->get(self::SESSION_ORDERS, []), true)) {
            throw new CheckoutException(Craft::t('printful-store', 'We couldn’t find that order. Please try again.'));
        }

        $mutex = Craft::$app->getMutex();
        $lockName = "printful-store:capture:{$payPalOrderId}";

        if (!$mutex->acquire($lockName, 15)) {
            throw new CheckoutException(Craft::t('printful-store', 'Your payment is already being processed.'));
        }

        try {
            $order = $orders->getOrderByPayPalId($payPalOrderId);

            if (!$order) {
                throw new CheckoutException(Craft::t('printful-store', 'We couldn’t find that order. Please try again.'));
            }

            if ($order->status !== OrderStatus::Pending) {
                $this->_finish($order);
                return $order;
            }

            try {
                $capture = $plugin->getPayPal()->captureOrder($payPalOrderId);
            } catch (ApiException $e) {
                // The buyer closed or cancelled the popup without approving.
                // The storefront calls capture after onCancel too, because the
                // PayPal SDK sometimes reports an approved payment as cancelled.
                if ($e->issue === 'ORDER_NOT_APPROVED') {
                    throw new CheckoutException(Craft::t('printful-store', 'Payment was cancelled. You have not been charged.'));
                }
                throw $e;
            }

            if ($capture['status'] !== 'COMPLETED') {
                Craft::warning("PayPal order {$payPalOrderId} capture returned status {$capture['status']}", __METHOD__);
                throw new CheckoutException(Craft::t('printful-store', 'Your payment wasn’t completed. Please try again.'));
            }

            $order->paypalCaptureId = $capture['captureId'];
            // The checkout email is where Printful sends tracking — keep it
            $order->customerEmail = $order->customerEmail ?: $capture['email'];
            $order->customerName = $order->customerName ?? $capture['name'];
            $order->datePaid = new DateTime();

            if ($capture['amount'] !== $order->total || $capture['currency'] !== $order->currency) {
                $order->status = OrderStatus::Review;
                $order->printfulError = "PayPal captured {$capture['amount']} {$capture['currency']}, but the order total is {$order->total} {$order->currency}. Not sent to Printful.";
                $orders->saveOrder($order);
                Craft::error("Order {$order->reference}: {$order->printfulError}", __METHOD__);
                $this->_finish($order);
                return $order;
            }

            $order->status = OrderStatus::Paid;
            $orders->saveOrder($order);
            $orders->submitToPrintful($order);
            $this->_finish($order);

            return $order;
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Returns the order most recently completed in this session.
     *
     * @return Order|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getLastOrder(): ?Order
    {
        $reference = Craft::$app->getSession()->get(self::SESSION_LAST_ORDER);
        return is_string($reference) ? PrintfulStore::getInstance()->getOrders()->getOrderByReference($reference) : null;
    }

    /**
     * Validates checkout address fields and converts them to a Printful recipient.
     *
     * @param array<string, mixed> $address
     * @return array<string, string>
     * @throws CheckoutException naming the first missing or invalid field
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function normalizeRecipient(array $address): array
    {
        $value = fn(string $key, int $max = 255) => mb_substr(trim((string)($address[$key] ?? '')), 0, $max);

        $recipient = [
            'name' => $value('name'),
            'email' => $value('email'),
            'phone' => $value('phone', 32),
            'address1' => $value('address1'),
            'address2' => $value('address2'),
            'city' => $value('city'),
            'state_code' => strtoupper($value('state_code', 8)),
            'country_code' => strtoupper($value('country_code', 2)) ?: 'US',
            'zip' => $value('zip', 16),
        ];

        $required = [
            'name' => Craft::t('printful-store', 'Name'),
            'email' => Craft::t('printful-store', 'Email'),
            'address1' => Craft::t('printful-store', 'Address'),
            'city' => Craft::t('printful-store', 'City'),
            'zip' => Craft::t('printful-store', 'Postal code'),
        ];

        if (in_array($recipient['country_code'], self::STATE_REQUIRED, true)) {
            $required['state_code'] = Craft::t('printful-store', 'State');
        }

        foreach ($required as $key => $label) {
            if ($recipient[$key] === '') {
                throw new CheckoutException(Craft::t('printful-store', '{field} is required.', ['field' => $label]), $key);
            }
        }

        if (!filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
            throw new CheckoutException(Craft::t('printful-store', 'Please enter a valid email address.'), 'email');
        }

        if (!preg_match('/^[A-Z]{2}$/', $recipient['country_code'])) {
            throw new CheckoutException(Craft::t('printful-store', 'Please choose a country.'));
        }

        return array_filter($recipient, fn(string $field) => $field !== '');
    }

    // Private Methods
    // =========================================================================

    /**
     * Clears the cart and quote, and remembers the order for the confirmation page.
     *
     * @param Order $order
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _finish(Order $order): void
    {
        $session = Craft::$app->getSession();
        PrintfulStore::getInstance()->getCart()->clear();
        $session->remove(self::SESSION_QUOTE);
        $session->set(self::SESSION_LAST_ORDER, $order->reference);
    }

    /**
     * Removes Printful's "(Estimated delivery: …)" suffix from a rate name;
     * delivery days are returned separately as `minDeliveryDays`/`maxDeliveryDays`.
     *
     * @param string $name
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _rateName(string $name): string
    {
        return trim((string)preg_replace('/\s*\(\s*estimated delivery[^)]*\)\s*/iu', ' ', $name));
    }

    /**
     * Asks Printful to estimate the order, which validates the address the way
     * order creation will. Recipient problems become shopper-facing errors tied
     * to a field, so they're fixed before payment rather than after.
     *
     * @param array<string, string> $recipient
     * @param array<int, array{variant_id: int, quantity: int}> $items
     * @throws CheckoutException if Printful rejects the recipient
     * @throws ApiException for any other Printful error
     * @throws InvalidConfigException
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _validateRecipient(array $recipient, array $items): void
    {
        try {
            PrintfulStore::getInstance()->getPrintful()->estimateCosts($recipient, $items);
        } catch (ApiException $e) {
            if ($e->statusCode !== 400 || !str_starts_with($e->getMessage(), 'Recipient:')) {
                throw $e;
            }

            $message = $this->_recipientMessage($e->getMessage());
            throw new CheckoutException($message, $this->_recipientField($message), $e);
        }
    }

    /**
     * Turns "Recipient: X. Recipient: X." into "X."
     *
     * @param string $message
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _recipientMessage(string $message): string
    {
        $parts = array_filter(array_map('trim', explode('Recipient:', $message)));

        return (string)(array_values(array_unique($parts))[0] ?? $message);
    }

    /**
     * Guesses which address field a Printful recipient error is about.
     *
     * @param string $message
     * @return string|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _recipientField(string $message): ?string
    {
        $message = strtolower($message);

        return match (true) {
            str_contains($message, 'zip'), str_contains($message, 'postal') => 'zip',
            str_contains($message, 'state'), str_contains($message, 'province') => 'state_code',
            str_contains($message, 'city') => 'city',
            str_contains($message, 'country') => 'country_code',
            str_contains($message, 'address') => 'address1',
            str_contains($message, 'email') => 'email',
            str_contains($message, 'name') => 'name',
            default => null,
        };
    }
}
