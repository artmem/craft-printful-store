<?php

namespace artmem\printfulstore\exceptions;

use RuntimeException;

/**
 * Thrown when the Printful or PayPal API rejects a request or can't be reached.
 *
 * The message is for logs and the CP — never show it to shoppers.
 *
 * @author Artificial Memory
 * @since 1.0.0
 */
class ApiException extends RuntimeException
{
    // Public Properties
    // =========================================================================

    /**
     * @var int|null HTTP status returned by the API, when there was a response
     */
    public ?int $statusCode = null;

    // Public Methods
    // =========================================================================

    /**
     * @param string $message
     * @param int|null $statusCode
     * @param \Throwable|null $previous
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function __construct(string $message, ?int $statusCode = null, ?\Throwable $previous = null)
    {
        $this->statusCode = $statusCode;
        parent::__construct($message, 0, $previous);
    }
}
