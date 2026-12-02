<?php

declare(strict_types=1);

namespace Mollie\WooCommerce\ExpressComponent\WooCommerce;

/**
 * The Mollie account whose sessions were refused for a beta parameter. For a day: an account
 * that joins the beta, or a Mollie that drops the restriction, gets Express back without a release.
 */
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
