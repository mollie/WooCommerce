<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Payment;

use Mockery;
use Mollie\WooCommerce\Payment\ProcessRecordStore;
use Mollie\WooCommerce\Payment\Rules\Values\ProcessRecord;
use Mollie\WooCommerceTests\TestCase;
use WC_Order;

/**
 * @covers \Mollie\WooCommerce\Payment\ProcessRecordStore
 */
class ProcessRecordStoreTest extends TestCase
{
    /**
     * Scenario: a stored record that cannot be read is told apart from no record
     *   Given what an order stores as its process record
     *   When the store is asked whether the record is unreadable
     *   Then only a stored value that is not a record this code can read is unreadable
     *
     * @dataProvider storedRecords
     * @covers \Mollie\WooCommerce\Payment\ProcessRecordStore::unreadable
     *
     * @param mixed $stored
     */
    public function testUnreadableReturnsTheAnswerOfTheTable($stored, bool $unreadable): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_meta')->with(ProcessRecordStore::META_KEY)->andReturn($stored);

        self::assertSame($unreadable, (new ProcessRecordStore())->unreadable($order));
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public function storedRecords(): array
    {
        return [
            'nothing stored' => ['', false],
            'a record of this version' => [ProcessRecord::empty()->toArray(), false],
            'a record of an older version' => [['version' => ProcessRecord::VERSION - 1], false],
            'a record of a newer version' => [['version' => ProcessRecord::VERSION + 1], true],
            'a version that is not a number' => [['version' => 'one'], true],
            'not a list' => ['broken', true],
        ];
    }
}
