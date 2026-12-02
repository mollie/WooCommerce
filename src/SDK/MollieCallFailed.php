<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\SDK;

use RuntimeException;
use Throwable;

/**
 * Fixed message, no previous exception: the SDK's message contains Mollie's response body.
 * Only refusal() keeps it, for the failure note of a refused write, as that note always carried it.
 */
final class MollieCallFailed extends RuntimeException
{
    public const VALIDATION = 'validation';
    public const RATE_LIMIT = 'rate_limit';
    public const OUTAGE = 'outage';
    public const NOT_FOUND = 'not_found';
    public const INCOMPLETE = 'incomplete';

    private function __construct(private string $kind, private string $refusal = '', private ?string $field = null)
    {
        parent::__construct('The Mollie call failed: ' . $kind . '.');
    }

    /**
     * A 4xx is a refusal (Mollie did not act), except 408 and 409 (Mollie may still act on it) and 429;
     * those, no answer and 5xx leave the outcome unknown.
     */
    public static function fromWrite(Throwable $error): self
    {
        $code = (int) $error->getCode();
        if ($code >= 400 && $code < 500 && !in_array($code, [408, 409, 429], true)) {
            return new self(self::VALIDATION, $error->getMessage());
        }

        return self::fromThrowable($error);
    }

    public static function fromThrowable(Throwable $error): self
    {
        $code = (int) $error->getCode();
        // Only the parameter's name, never its value or Mollie's text.
        $field = $code === 422 && method_exists($error, 'getField') ? $error->getField() : null;

        return new self(
            match ($code) {
                422 => self::VALIDATION,
                429 => self::RATE_LIMIT,
                default => self::OUTAGE,
            },
            '',
            is_string($field) && $field !== '' ? $field : null
        );
    }

    /**
     * A read tells Mollie not holding the resource apart from an outage.
     */
    public static function fromRead(Throwable $error): self
    {
        return (int) $error->getCode() === 404 ? new self(self::NOT_FOUND) : self::fromThrowable($error);
    }

    /**
     * Mollie answered, but holds more than was read: what was asked is not known.
     */
    public static function incomplete(): self
    {
        return new self(self::INCOMPLETE);
    }

    /**
     * @return 'validation'|'rate_limit'|'outage'|'not_found'|'incomplete'
     */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * The body parameter Mollie named when it refused the request; null for anything else.
     */
    public function field(): ?string
    {
        return $this->field;
    }

    /**
     * Mollie's own words for a refused write; empty for anything else. For an order note only.
     */
    public function refusal(): string
    {
        return $this->refusal;
    }
}
