<?php

namespace artmem\printfulstore\exceptions;

use yii\base\UserException;

/**
 * A checkout problem whose message is safe to show to the shopper
 * (empty cart, missing address field, stale shipping rates, etc).
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class CheckoutException extends UserException
{
    // Public Properties
    // =========================================================================

    /**
     * @var string|null The recipient field the error belongs to (e.g. `state_code`),
     * so storefronts can show it beside that field
     */
    public ?string $field = null;

    // Public Methods
    // =========================================================================

    /**
     * @param string $message
     * @param string|null $field
     * @param \Throwable|null $previous
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function __construct(string $message = '', ?string $field = null, ?\Throwable $previous = null)
    {
        $this->field = $field;
        parent::__construct($message, 0, $previous);
    }
}
