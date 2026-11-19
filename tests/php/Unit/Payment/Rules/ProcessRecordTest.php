<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment\Rules;

use InvalidArgumentException;
use Mollie\WooCommerce\Payment\Rules\Values\ProcessRecord;
use Mollie\WooCommerceTests\TestCase;

/**
 * @covers \Mollie\WooCommerce\Payment\Rules\Values\ProcessRecord
 */
class ProcessRecordTest extends TestCase
{
    private const EMPTY = [
        'version' => 1,
        'processed' => [],
        'open' => [],
        'cancelledBy' => null,
        'attempts' => [],
        'inFlight' => [],
    ];

    /**
     * Scenario: a record reads back as written
     *   Given a stored version 1 record
     *   When it is built and turned back into an array
     *   Then the array is the stored one
     *
     * @dataProvider storedRecords
     */
    public function testRoundTripsThroughFromArrayAndToArray(array $stored): void
    {
        $record = ProcessRecord::fromArray($stored);

        self::assertSame($stored, $record->toArray());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public function storedRecords(): array
    {
        return [
            'empty' => [self::EMPTY],
            'processed' => [array_replace(self::EMPTY, ['processed' => ['ses_9:expired', 'tr_1:canceled', 're_4qqh']])],
            'open' => [array_replace(self::EMPTY, ['open' => [['question' => 'paid_after_merchant_cancel', 'mollieId' => 'tr_3']]])],
            'cancelled by cleanup' => [array_replace(self::EMPTY, ['cancelledBy' => 'cleanup'])],
            'cancelled by the merchant' => [array_replace(self::EMPTY, ['cancelledBy' => 'merchant'])],
            'cancelled by a webhook' => [array_replace(self::EMPTY, ['cancelledBy' => 'webhook'])],
            'a command sent twice, its second answer unknown' => [array_replace(self::EMPTY, [
                'attempts' => [['command' => 'renewal.charge', 'count' => 2]],
                'inFlight' => [['command' => 'renewal.charge', 'attempt' => 2]],
            ])],
        ];
    }

    /**
     * Scenario: an order without a record has an empty one
     *   Given no record
     *   When the empty record is asked for
     *   Then every section is empty
     */
    public function testTheEmptyRecordHoldsNothing(): void
    {
        $record = ProcessRecord::empty();

        self::assertSame(self::EMPTY, $record->toArray());
        self::assertNull($record->cancelledBy());
        self::assertSame([], $record->processed());
    }

    /**
     * Scenario: a missing or older version reads as empty
     *   Given a filled record without a version, or of version 0
     *   When it is built
     *   Then it is empty
     *
     * @dataProvider olderVersions
     */
    public function testReadsAMissingOrOlderVersionAsAnEmptyRecord(array $stored): void
    {
        $record = ProcessRecord::fromArray($stored);

        self::assertSame(self::EMPTY, $record->toArray());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public function olderVersions(): array
    {
        $filled = ['processed' => ['tr_1:canceled'], 'cancelledBy' => 'cleanup'] + self::EMPTY;
        $unversioned = $filled;
        unset($unversioned['version']);

        return [
            'no version' => [$unversioned],
            'version 0' => [['version' => 0] + $filled],
        ];
    }

    /**
     * Scenario: a newer version is refused
     *   Given a stored record of version 2
     *   When it is built
     *   Then it fails
     */
    public function testRefusesANewerVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProcessRecord::fromArray(['version' => 2] + self::EMPTY);
    }

    /**
     * Scenario: with-methods return a copy
     *   Given an empty record
     *   When a canceller and a processed entry are added
     *   Then the copy holds them and the original is still empty
     */
    public function testWithMethodsReturnACopyAndLeaveTheOriginalUntouched(): void
    {
        $original = ProcessRecord::empty();

        $changed = $original->withCancelledBy('cleanup')->withProcessed('ses_9:expired');

        self::assertSame('cleanup', $changed->cancelledBy());
        self::assertSame(['ses_9:expired'], $changed->processed());
        self::assertSame(self::EMPTY, $original->toArray());
    }

    /**
     * Scenario: an event handled twice is recorded once
     *   Given a record that already holds tr_1:canceled
     *   When it is added again
     *   Then it is held once
     */
    public function testAddsAProcessedEntryOnlyOnce(): void
    {
        $record = ProcessRecord::empty()->withProcessed('tr_1:canceled');

        $again = $record->withProcessed('tr_1:canceled');

        self::assertSame(['tr_1:canceled'], $again->processed());
    }

    /**
     * Scenario: a canceller outside the list cannot be set
     *   Given an empty record
     *   When the canceller is set to customer
     *   Then it fails
     */
    public function testRefusesACancellerOutsideTheList(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProcessRecord::empty()->withCancelledBy('customer');
    }

    /**
     * Scenario: a record answers whether a question is open, for any payment
     *   Given a record with some open questions
     *   When it is asked whether amount_mismatch is open
     *   Then it answers yes only when an entry has that question
     *
     * @dataProvider openQuestionCases
     */
    public function testHasOpenAnswersForTheQuestionWhateverThePayment(ProcessRecord $record, bool $expected): void
    {
        self::assertSame($expected, $record->hasOpen('amount_mismatch'));
    }

    /**
     * @return array<string, array{0: ProcessRecord, 1: bool}>
     */
    public function openQuestionCases(): array
    {
        return [
            'nothing open' => [ProcessRecord::empty(), false],
            'amount_mismatch open' => [ProcessRecord::empty()->withOpen('amount_mismatch', 'tr_1'), true],
            'only paid_elsewhere open' => [ProcessRecord::empty()->withOpen('paid_elsewhere', 'tr_1'), false],
            'amount_mismatch for an earlier payment' => [
                ProcessRecord::empty()->withOpen('paid_elsewhere', 'tr_2')->withOpen('amount_mismatch', 'tr_1'),
                true,
            ],
        ];
    }

    /**
     * Scenario: a command's attempts are counted and an unanswered one is remembered until closed
     *   Given an empty record
     *   When renewal.charge is sent as attempt 1, then closed
     *   Then its count stays 1 and nothing is in flight; other commands are untouched
     */
    public function testCountsAttemptsAndClosesAnAttemptInFlight(): void
    {
        $sent = ProcessRecord::empty()->withAttempts('renewal.charge', 1)->withInFlight('renewal.charge', 1);

        $closed = $sent->withoutInFlight('renewal.charge');

        self::assertSame(1, $sent->inFlight('renewal.charge'));
        self::assertNull($closed->inFlight('renewal.charge'));
        self::assertSame(1, $closed->attempts('renewal.charge'));
        self::assertSame(0, $closed->attempts('refund.create'));
        self::assertSame(2, $closed->withAttempts('renewal.charge', 2)->attempts('renewal.charge'));
    }

    /**
     * Scenario: an attempt number below 1 cannot be recorded
     *   Given an empty record
     *   When attempt 0 is put in flight
     *   Then it fails
     */
    public function testRefusesAnAttemptBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ProcessRecord::empty()->withInFlight('renewal.charge', 0);
    }
}
