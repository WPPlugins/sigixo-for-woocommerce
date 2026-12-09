<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Error from the API or from the connection to it. Carries the error catalog code and never order values.
 */
final class ApiException extends \RuntimeException
{
    /**
     * @param string      $message    Readable message (the problem title).
     * @param int         $statusCode HTTP status code; 0 if there was no response.
     * @param string|null $errorCode  Catalog code, for example `SX-AUTH-001`.
     * @param bool        $retryable  Whether repeating the operation may succeed.
     */
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly ?string $errorCode = null,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message, $statusCode);
    }

    /**
     * Creates the exception from an error response (`application/problem+json` or any other).
     *
     * @param int    $statusCode HTTP status code of the response.
     * @param string $body       Raw response body.
     */
    public static function fromResponse(int $statusCode, string $body): self
    {
        $problem = json_decode($body, true);
        $text = static fn (string $key): ?string => is_array($problem) && isset($problem[$key]) && is_scalar($problem[$key])
            ? (string) $problem[$key]
            : null;

        return new self(
            /* translators: %d: HTTP status code. */
            $text('title') ?? sprintf(__('The API responded with HTTP status %d.', 'sigixo-for-woocommerce'), $statusCode),
            $statusCode,
            $text('code'),
            $statusCode === 429 || $statusCode >= 500 || (is_array($problem) && ($problem['retryable'] ?? false) === true),
        );
    }

    /**
     * Tells whether the error shows that the API is down: no response or a 5xx. A 429 does not count: the API is healthy
     * and only asks to slow down.
     */
    public function apiDown(): bool
    {
        return $this->retryable && ($this->statusCode === 0 || $this->statusCode >= 500);
    }

    /**
     * Tells whether the error says the job no longer exists or its output expired in temporary storage (`SX-JOB-001` or
     * `SX-JOB-007`): the document can only be recovered by generating it again.
     */
    public function jobGone(): bool
    {
        return in_array($this->errorCode, ['SX-JOB-001', 'SX-JOB-007'], true);
    }

    /**
     * Describes the error for an order note: the code and the message, with no order data.
     */
    public function describe(): string
    {
        return $this->errorCode === null ? $this->getMessage() : $this->errorCode . ': ' . $this->getMessage();
    }
}
