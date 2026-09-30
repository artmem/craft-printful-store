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

    /**
     * @var string|null Machine-readable issue code from the API, e.g. PayPal's ORDER_NOT_APPROVED
     */
    public ?string $issue = null;

    // Public Methods
    // =========================================================================

    /**
     * @param string $message
     * @param int|null $statusCode
     * @param \Throwable|null $previous
     * @param string|null $issue
     *
     * @author Artificial Memory
     * @since 1.0.0
     */
    public function __construct(string $message, ?int $statusCode = null, ?\Throwable $previous = null, ?string $issue = null)
    {
        $this->statusCode = $statusCode;
        $this->issue = $issue;
        parent::__construct($message, 0, $previous);
    }
}
