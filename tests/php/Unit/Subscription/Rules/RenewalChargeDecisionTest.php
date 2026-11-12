<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Subscription\Rules;

use Mollie\WooCommerce\Subscription\Rules\RenewalChargeDecision;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Subscription\Rules\RenewalChargeDecision
 */
class RenewalChargeDecisionTest extends TestCase
{
    /**
     * Scenario: a renewal is charged only when nothing at Mollie took or may take its money
     *   Given what Mollie says about the payment linked on the renewal order, whether that read
     *     failed, whether an earlier charge attempt is still open, and what a search of the
     *     customer's payments at Mollie found for the renewal order
     *   When decide() is asked
     *   Then it answers charge, skip_in_flight, skip_unverified or adopt as the table says
     *
     * @dataProvider decideCases
     * @covers \Mollie\WooCommerce\Subscription\Rules\RenewalChargeDecision::decide
     * @group REQ-457
     */
    public function testDecideReturnsTheVerdictOfTheTable(
        ?string $linkedStatus,
        bool $linkedReadFailed,
        bool $attemptOpen,
        ?string $foundStatus,
        bool $searchFailed,
        string $expected
    ): void {

        $verdict = RenewalChargeDecision::decide(
            $linkedStatus,
            $linkedReadFailed,
            $attemptOpen,
            $foundStatus,
            $searchFailed
        );

        self::assertSame($expected, $verdict);
    }

    /**
     * Columns: linked status (null = none linked), linked read failed, attempt open,
     * found status (null = none found), search failed, verdict.
     *
     * @return array<string, array{0: ?string, 1: bool, 2: bool, 3: ?string, 4: bool, 5: string}>
     */
    public function decideCases(): array
    {
        return [
            'nothing linked, no attempt: first charge' => [null, false, false, null, false, RenewalChargeDecision::CHARGE],
            'linked open' => ['open', false, false, null, false, RenewalChargeDecision::SKIP_IN_FLIGHT],
            'linked pending' => ['pending', false, false, null, false, RenewalChargeDecision::SKIP_IN_FLIGHT],
            'linked authorized' => ['authorized', false, false, null, false, RenewalChargeDecision::SKIP_IN_FLIGHT],
            'linked paid' => ['paid', false, false, null, false, RenewalChargeDecision::SKIP_IN_FLIGHT],
            'linked failed: charge again' => ['failed', false, false, null, false, RenewalChargeDecision::CHARGE],
            'linked canceled: charge again' => ['canceled', false, false, null, false, RenewalChargeDecision::CHARGE],
            'linked expired: charge again' => ['expired', false, false, null, false, RenewalChargeDecision::CHARGE],
            'linked payment unreadable: fail closed' => [null, true, false, null, false, RenewalChargeDecision::SKIP_UNVERIFIED],
            'linked unreadable outranks an open attempt' => [null, true, true, null, false, RenewalChargeDecision::SKIP_UNVERIFIED],
            'linked paid outranks an open attempt' => ['paid', false, true, null, false, RenewalChargeDecision::SKIP_IN_FLIGHT],
            'open attempt, payment found at Mollie: adopt' => [null, false, true, 'paid', false, RenewalChargeDecision::ADOPT],
            'open attempt, open payment found: adopt' => [null, false, true, 'open', false, RenewalChargeDecision::ADOPT],
            'open attempt, failed payment found: adopt, it is the attempt' => [null, false, true, 'failed', false, RenewalChargeDecision::ADOPT],
            'open attempt, Mollie has none: charge' => [null, false, true, null, false, RenewalChargeDecision::CHARGE],
            'open attempt, search unreadable: fail closed' => [null, false, true, null, true, RenewalChargeDecision::SKIP_UNVERIFIED],
            'open attempt after a failed linked payment, Mollie has none: charge' => ['failed', false, true, null, false, RenewalChargeDecision::CHARGE],
            'open attempt after a failed linked payment, search unreadable' => ['failed', false, true, null, true, RenewalChargeDecision::SKIP_UNVERIFIED],
            'no attempt open: the search is not consulted' => [null, false, false, null, true, RenewalChargeDecision::CHARGE],
        ];
    }

    /**
     * Scenario: Mollie is searched for a renewal payment only when an attempt of ours is unanswered
     *   Given whether a charge attempt is open and whether the linked payment could not be read
     *   When needsSearch() is asked
     *   Then it answers yes only for an open attempt with a readable (or no) linked payment
     *
     * @dataProvider needsSearchCases
     * @covers \Mollie\WooCommerce\Subscription\Rules\RenewalChargeDecision::needsSearch
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     */
    public function testNeedsSearchReturnsTheAnswerOfTheTable(bool $attemptOpen, bool $linkedReadFailed, bool $expected): void
    {
        self::assertSame($expected, RenewalChargeDecision::needsSearch($attemptOpen, $linkedReadFailed));
    }

    /**
     * Columns: attempt open, linked read failed, search needed.
     *
     * @return array<string, array{0: bool, 1: bool, 2: bool}>
     */
    public function needsSearchCases(): array
    {
        return [
            'no attempt open' => [false, false, false],
            'no attempt open, linked unreadable' => [false, true, false],
            'attempt open' => [true, false, true],
            'attempt open, linked unreadable: the charge stops anyway' => [true, true, false],
        ];
    }
}
