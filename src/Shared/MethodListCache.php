<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\Shared;

use Mollie\WooCommerce\Shared\Rules\MethodLookupFailure;

/**
 * The stored copies of Mollie's method lists.
 *
 * A success is kept for an hour (the normal copy) and for a day as a backup. After a failed
 * lookup the list to offer is kept for RETRY_AFTER_FAILURE seconds, then Mollie is asked again.
 * A forced refresh raises a generation number that is part of every backup name, so no backup
 * written before it (for example under a previous API key) is served again.
 */
final class MethodListCache
{
    public const GENERATION_OPTION = 'mollie-wc-method-list-generation';
    private const RETRY_AFTER_FAILURE = 30;

    /**
     * @return array|false the stored list, or false when nothing fresh is stored
     */
    public function read(string $transientId)
    {
        $methods = get_transient($transientId);

        return is_array($methods) ? $methods : false;
    }

    public function rememberSuccess(string $transientId, array $methods): void
    {
        set_transient($transientId, $methods, HOUR_IN_SECONDS);
        set_transient($this->backupId($transientId), $methods, DAY_IN_SECONDS);
    }

    /**
     * @return array the list to offer until Mollie is asked again
     */
    public function rememberFailure(string $transientId, int $errorCode): array
    {
        $backup = get_transient($this->backupId($transientId));
        $verdict = MethodLookupFailure::decide($errorCode, is_array($backup));
        $methods = $verdict === MethodLookupFailure::SERVE_LAST_GOOD && is_array($backup) ? $backup : [];
        set_transient($transientId, $methods, self::RETRY_AFTER_FAILURE);

        return $methods;
    }

    public function forget(string $transientId): void
    {
        delete_transient($transientId);
        update_option(self::GENERATION_OPTION, $this->generation() + 1, false);
    }

    private function backupId(string $transientId): string
    {
        return $transientId . '-lg' . $this->generation();
    }

    private function generation(): int
    {
        return (int) get_option(self::GENERATION_OPTION, 0);
    }
}
