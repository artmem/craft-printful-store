<?php

namespace artmem\printfulstore\enums;

use Craft;

/**
 * Lifecycle of a store order.
 *
 * Pending → Paid → Submitted is the happy path. Failed means payment was taken
 * but Printful rejected the order (retryable from the CP). Review means the
 * captured amount didn't match the order and it was not sent to Printful.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Submitted = 'submitted';
    case Failed = 'failed';
    case Review = 'review';

    /**
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => Craft::t('printful-store', 'Awaiting payment'),
            self::Paid => Craft::t('printful-store', 'Paid'),
            self::Submitted => Craft::t('printful-store', 'Sent to Printful'),
            self::Failed => Craft::t('printful-store', 'Printful failed'),
            self::Review => Craft::t('printful-store', 'Needs review'),
        };
    }

    /**
     * Craft CP status colour for the status indicator.
     *
     * @return string
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'grey',
            self::Paid => 'orange',
            self::Submitted => 'green',
            self::Failed, self::Review => 'red',
        };
    }

    /**
     * Whether the order can be (re)sent to Printful from the CP.
     *
     * @return bool
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function canSubmit(): bool
    {
        return $this === self::Paid || $this === self::Failed;
    }
}
