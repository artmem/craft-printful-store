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
}
