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
            'open attempt, paid payment found at Mollie: adopt' => [null, false, true, 'paid', false, RenewalChargeDecision::ADOPT],
            'open attempt, open payment found: adopt' => [null, false, true, 'open', false, RenewalChargeDecision::ADOPT],
            'open attempt, pending payment found: adopt' => [null, false, true, 'pending', false, RenewalChargeDecision::ADOPT],
            'open attempt, authorized payment found: adopt' => [null, false, true, 'authorized', false, RenewalChargeDecision::ADOPT],
            'open attempt, only a failed payment found: it took nothing, charge' => [null, false, true, 'failed', false, RenewalChargeDecision::CHARGE],
            'open attempt, only a canceled payment found: charge' => [null, false, true, 'canceled', false, RenewalChargeDecision::CHARGE],
            'open attempt, only an expired payment found: charge' => [null, false, true, 'expired', false, RenewalChargeDecision::CHARGE],
            'open attempt after a failed linked payment, the search finds only that one: charge' => ['failed', false, true, 'failed', false, RenewalChargeDecision::CHARGE],
            'open attempt after a failed linked payment, the lost charge is found: adopt' => ['failed', false, true, 'open', false, RenewalChargeDecision::ADOPT],
            'open attempt, Mollie has none: charge' => [null, false, true, null, false, RenewalChargeDecision::CHARGE],
            'open attempt, search unreadable: fail closed' => [null, false, true, null, true, RenewalChargeDecision::SKIP_UNVERIFIED],
            'open attempt after a failed linked payment, Mollie has none: charge' => ['failed', false, true, null, false, RenewalChargeDecision::CHARGE],
            'open attempt after a failed linked payment, search unreadable' => ['failed', false, true, null, true, RenewalChargeDecision::SKIP_UNVERIFIED],
            'no attempt open: the search is not consulted' => [null, false, false, null, true, RenewalChargeDecision::CHARGE],
        ];
    }

    /**
     * Scenario: of the payments Mollie holds for a renewal order, the one that may take the money speaks for it
     *   Given the Mollie status of each payment found for the renewal order, newest first
     *   When decisivePosition() is asked
     *   Then it answers the newest one that took or may take the money, the newest when none did, or null when none was found
     *
     * @dataProvider decisivePositionCases
     * @covers \Mollie\WooCommerce\Subscription\Rules\RenewalChargeDecision::decisivePosition
     * @group REQ-NEW-RENEWAL-UNKNOWN-OUTCOME
     *
     * @param list<string> $foundStatuses
     */
    public function testDecisivePositionReturnsThePositionOfTheTable(array $foundStatuses, ?int $expected): void
    {
        self::assertSame($expected, RenewalChargeDecision::decisivePosition($foundStatuses));
    }

    /**
     * Columns: statuses of the payments found (newest first), position.
     *
     * @return array<string, array{0: list<string>, 1: ?int}>
     */
    public function decisivePositionCases(): array
    {
        return [
            'none found' => [[], null],
            'one, being collected' => [['open'], 0],
            'one, failed' => [['failed'], 0],
            'a paid one behind a failed one' => [['failed', 'paid'], 1],
            'a pending one behind an expired and a canceled one' => [['expired', 'canceled', 'pending'], 2],
            'an authorized one in front of a failed one' => [['authorized', 'failed'], 0],
            'two that may take the money: the newest' => [['open', 'paid'], 0],
            'all failed: the newest' => [['failed', 'canceled', 'expired'], 0],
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
