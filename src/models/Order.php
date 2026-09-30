<?php

namespace artmem\printfulstore\models;

use artmem\printfulstore\enums\OrderStatus;
use craft\base\Model;
use craft\helpers\UrlHelper;
use DateTime;

/**
 * A store order: the line items, address, and totals agreed at checkout,
 * plus the state of its PayPal payment and Printful fulfillment.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class Order extends Model
{
    // Public Properties
    // =========================================================================

    /**
     * @var int|null
     */
    public ?int $id = null;

    /**
     * @var string Short public order reference shown to the customer
     */
    public string $reference = '';

    /**
     * @var OrderStatus
     */
    public OrderStatus $status = OrderStatus::Pending;

    /**
     * @var string
     */
    public string $paypalOrderId = '';

    /**
     * @var string|null
     */
    public ?string $paypalCaptureId = null;

    /**
     * @var string|null
     */
    public ?string $printfulOrderId = null;

    /**
     * @var string|null Last error from Printful, shown in the CP
     */
    public ?string $printfulError = null;

    /**
     * @var string|null
     */
    public ?string $customerEmail = null;

    /**
     * @var string|null
     */
    public ?string $customerName = null;

    /**
     * @var string
     */
    public string $currency = 'USD';

    /**
     * @var array<int, array<string, mixed>> Line items as priced at checkout
     */
    public array $lineItems = [];

    /**
     * @var array<string, string> Printful-format recipient
     */
    public array $recipient = [];

    /**
     * @var string Printful shipping method ID, e.g. STANDARD
     */
    public string $shippingMethod = '';

    /**
     * @var string|null
     */
    public ?string $shippingName = null;

    /**
     * @var string
     */
    public string $subtotal = '0.00';

    /**
     * @var string
     */
    public string $shipping = '0.00';

    /**
     * @var string
     */
    public string $total = '0.00';

    /**
     * @var DateTime|null
     */
    public ?DateTime $datePaid = null;

    /**
     * @var DateTime|null
     */
    public ?DateTime $dateSubmitted = null;

    /**
     * @var DateTime|null
     */
    public ?DateTime $dateCreated = null;

    /**
     * @var DateTime|null
     */
    public ?DateTime $dateUpdated = null;

    /**
     * @var string|null
     */
    public ?string $uid = null;

    // Public Methods
    // =========================================================================

    /**
     * @return int
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getItemCount(): int
    {
        return (int)array_sum(array_column($this->lineItems, 'quantity'));
    }

    /**
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function getCpEditUrl(): string
    {
        return UrlHelper::cpUrl("printful-store/orders/{$this->id}");
    }
}
