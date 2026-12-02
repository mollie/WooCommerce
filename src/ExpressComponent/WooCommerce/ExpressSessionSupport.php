<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\WooCommerce;

/** The account Mollie refused a beta parameter for; kept a day, so joining the beta needs no release. */
class ExpressSessionSupport
{
    public const TRANSIENT = 'mollie_express_sessions_unsupported';

    private const LIFETIME_SECONDS = DAY_IN_SECONDS;

    public function markUnsupported(string $account): void
    {
        set_transient(self::TRANSIENT, $account, self::LIFETIME_SECONDS);
    }

    public function isUnsupported(string $account): bool
    {
        return get_transient(self::TRANSIENT) === $account;
    }
}
