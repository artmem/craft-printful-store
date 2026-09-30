<?php

namespace artmem\printfulstore\services;

use artmem\printfulstore\db\Table;
use artmem\printfulstore\enums\OrderStatus;
use artmem\printfulstore\exceptions\ApiException;
use artmem\printfulstore\models\Order;
use artmem\printfulstore\PrintfulStore;
use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use yii\base\Component;

/**
 * Stores orders and forwards paid orders to Printful.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Orders extends Component
{
    // Const Properties
    // =========================================================================

    /**
     * Unambiguous characters for customer-facing order references.
     */
    private const REFERENCE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    // Public Methods
    // =========================================================================

    /**
     * @param int $id
     * @return Order|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getOrderById(int $id): ?Order
    {
        return $this->_one(['id' => $id]);
    }

    /**
     * @param string $payPalOrderId
     * @return Order|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getOrderByPayPalId(string $payPalOrderId): ?Order
    {
        return $this->_one(['paypalOrderId' => $payPalOrderId]);
    }

    /**
     * @param string $reference
     * @return Order|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getOrderByReference(string $reference): ?Order
    {
        return $this->_one(['reference' => $reference]);
    }

    /**
     * Returns orders, newest first. Unpaid checkouts are left out unless asked for.
     *
     * @param OrderStatus|null $status
     * @param int $limit
     * @param int $offset
     * @return Order[]
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getOrders(?OrderStatus $status = null, int $limit = 50, int $offset = 0): array
    {
        $query = $this->_query()
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->offset($offset);

        if ($status) {
            $query->where(['status' => $status->value]);
        } else {
            $query->where(['not', ['status' => OrderStatus::Pending->value]]);
        }

        return array_map(fn(array $row) => $this->_createOrder($row), $query->all());
    }

    /**
     * Counts orders that need attention (failed or held for review).
     *
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getAttentionCount(): int
    {
        return (int)$this->_query()
            ->where(['status' => [OrderStatus::Failed->value, OrderStatus::Review->value]])
            ->count();
    }

    /**
     * Returns a new, unused order reference.
     *
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function generateReference(): string
    {
        do {
            $reference = '';
            for ($i = 0; $i < 8; $i++) {
                $reference .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
        } while ($this->_query()->where(['reference' => $reference])->exists());

        return $reference;
    }

    /**
     * Inserts or updates an order.
     *
     * @param Order $order
     * @throws \yii\db\Exception
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function saveOrder(Order $order): void
    {
        $now = new DateTime();
        $order->dateUpdated = $now;

        $data = [
            'reference' => $order->reference,
            'status' => $order->status->value,
            'paypalOrderId' => $order->paypalOrderId,
            'paypalCaptureId' => $order->paypalCaptureId,
            'printfulOrderId' => $order->printfulOrderId,
            'printfulError' => $order->printfulError,
            'customerEmail' => $order->customerEmail,
            'customerName' => $order->customerName,
            'currency' => $order->currency,
            // Arrays, not encoded strings — Yii encodes values for JSON columns
            'lineItems' => $order->lineItems,
            'recipient' => $order->recipient,
            'shippingMethod' => $order->shippingMethod,
            'shippingName' => $order->shippingName,
            'subtotal' => $order->subtotal,
            'shipping' => $order->shipping,
            'total' => $order->total,
            'datePaid' => Db::prepareDateForDb($order->datePaid),
            'dateSubmitted' => Db::prepareDateForDb($order->dateSubmitted),
            'dateUpdated' => Db::prepareDateForDb($now),
        ];

        if ($order->id) {
            Db::update(Table::ORDERS, $data, ['id' => $order->id]);
            return;
        }

        $order->dateCreated = $now;
        $order->uid = StringHelper::UUID();
        $data['dateCreated'] = Db::prepareDateForDb($now);
        $data['uid'] = $order->uid;

        Db::insert(Table::ORDERS, $data);
        $order->id = (int)Craft::$app->getDb()->getLastInsertID();
    }

    /**
     * Sends a paid order to Printful. On failure the order is marked Failed with
     * the error, and can be retried from the CP.
     *
     * If Printful already has an order with this reference (e.g. a previous
     * attempt succeeded but the response was lost), that order is linked instead
     * of creating a duplicate.
     *
     * @param Order $order
     * @return bool Whether Printful accepted the order
     * @throws \yii\db\Exception
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function submitToPrintful(Order $order): bool
    {
        if (!$order->status->canSubmit()) {
            return $order->status === OrderStatus::Submitted;
        }

        $plugin = PrintfulStore::getInstance();
        $printful = $plugin->getPrintful();

        try {
            $result = $printful->getOrderByExternalId($order->reference)
                ?? $printful->createOrder($this->_printfulPayload($order), $plugin->getSettings()->getConfirmOrders());
        } catch (ApiException $e) {
            $order->status = OrderStatus::Failed;
            $order->printfulError = $e->getMessage();
            $this->saveOrder($order);
            Craft::error("Order {$order->reference} was paid but Printful rejected it: {$e->getMessage()}", __METHOD__);
            return false;
        }

        $order->status = OrderStatus::Submitted;
        $order->printfulOrderId = isset($result['id']) ? (string)$result['id'] : null;
        $order->printfulError = null;
        $order->dateSubmitted = new DateTime();
        $this->saveOrder($order);

        return true;
    }

    // Private Methods
    // =========================================================================

    /**
     * @param Order $order
     * @return array<string, mixed>
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _printfulPayload(Order $order): array
    {
        $items = array_map(fn(array $line) => [
            'sync_variant_id' => (int)$line['variantId'],
            'quantity' => (int)$line['quantity'],
            'retail_price' => $line['price'],
            'name' => $line['title'],
        ], $order->lineItems);

        return [
            'external_id' => $order->reference,
            'shipping' => $order->shippingMethod,
            'recipient' => $order->recipient,
            'items' => $items,
            'retail_costs' => [
                'currency' => $order->currency,
                'subtotal' => $order->subtotal,
                'shipping' => $order->shipping,
                'total' => $order->total,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $condition
     * @return Order|null
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _one(array $condition): ?Order
    {
        $row = $this->_query()->where($condition)->one();
        return $row ? $this->_createOrder($row) : null;
    }

    /**
     * @return Query
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _query(): Query
    {
        return (new Query())->from(Table::ORDERS);
    }

    /**
     * @param array<string, mixed> $row
     * @return Order
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    private function _createOrder(array $row): Order
    {
        $order = new Order();
        $order->id = (int)$row['id'];
        $order->reference = $row['reference'];
        $order->status = OrderStatus::tryFrom($row['status']) ?? OrderStatus::Review;
        $order->paypalOrderId = $row['paypalOrderId'];
        $order->paypalCaptureId = $row['paypalCaptureId'];
        $order->printfulOrderId = $row['printfulOrderId'];
        $order->printfulError = $row['printfulError'];
        $order->customerEmail = $row['customerEmail'];
        $order->customerName = $row['customerName'];
        $order->currency = $row['currency'];
        $order->lineItems = Json::decode($row['lineItems']) ?? [];
        $order->recipient = Json::decode($row['recipient']) ?? [];
        $order->shippingMethod = $row['shippingMethod'];
        $order->shippingName = $row['shippingName'];
        $order->subtotal = (string)$row['subtotal'];
        $order->shipping = (string)$row['shipping'];
        $order->total = (string)$row['total'];
        $order->datePaid = DateTimeHelper::toDateTime($row['datePaid']) ?: null;
        $order->dateSubmitted = DateTimeHelper::toDateTime($row['dateSubmitted']) ?: null;
        $order->dateCreated = DateTimeHelper::toDateTime($row['dateCreated']) ?: null;
        $order->dateUpdated = DateTimeHelper::toDateTime($row['dateUpdated']) ?: null;
        $order->uid = $row['uid'];

        return $order;
    }
}
