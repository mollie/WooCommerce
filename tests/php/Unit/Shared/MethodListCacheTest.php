<?php

declare(strict_types=1);

namespace Mollie\WooCommerceTests\Unit\Shared;

use Mollie\Api\Endpoints\MethodEndpoint;
use Mollie\Api\Exceptions\ApiException;
use Mollie\WooCommerce\Settings\Settings;
use Mollie\WooCommerce\Shared\Data;
use Mollie\WooCommerce\Shared\SharedDataDictionary;
use Mollie\WooCommerceTests\Functional\HelperMocks;
use Mollie\WooCommerceTests\TestCase;

use function Brain\Monkey\Functions\when;

/**
 * @covers \Mollie\WooCommerce\Shared\Data::getApiPaymentMethods
 * @covers \Mollie\WooCommerce\Shared\Data::getAllAvailablePaymentMethods
 */
class MethodListCacheTest extends TestCase
{
    private HelperMocks $helperMocks;

    /** @var array<string, array{0: mixed, 1: int}> in-memory transients: value and expiry (0 = none) */
    private array $transients = [];

    /** @var array<string, mixed> in-memory options */
    private array $options = [];

    /** fake clock that only the transient store reads, so a test can let time pass */
    private int $now = 1700000000;

    private const FILTERS = [
        'amount' => ['value' => '10.00', 'currency' => 'EUR'],
        'locale' => 'en_US',
        'billingCountry' => 'NL',
    ];

    public function __construct($name = null, array $data = [], $dataName = '')
    {
        parent::__construct($name, $data, $dataName);
        $this->helperMocks = new HelperMocks();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400] as $name => $seconds) {
            if (!defined($name)) {
                define($name, $seconds);
            }
        }
        $this->transients = [];
        $this->options = [];
        when('get_transient')->alias(function (string $id) {
            if (!isset($this->transients[$id])) {
                return false;
            }
            [$value, $expiresAt] = $this->transients[$id];
            return ($expiresAt === 0 || $expiresAt > $this->now) ? $value : false;
        });
        when('set_transient')->alias(function (string $id, $value, int $ttl = 0) {
            $this->transients[$id] = [$value, $ttl > 0 ? $this->now + $ttl : 0];
            return true;
        });
        when('delete_transient')->alias(function (string $id) {
            unset($this->transients[$id]);
            return true;
        });
        when('get_option')->alias(function (string $name, $default = false) {
            return $this->options[$name] ?? $default;
        });
        when('update_option')->alias(function (string $name, $value) {
            $this->options[$name] = $value;
            return true;
        });
    }

    /**
     * @test
     * @scenario One timed-out method lookup must not hide the methods once Mollie answers again.
     * Given the checkout asked Mollie for the active methods and the call timed out (cURL 28),
     * When the next checkout asks for the same amount, currency, locale and country
     *      after the 30-second retry interval and Mollie now answers with its methods,
     * Then the methods Mollie accepts are offered again.
     *
     * @group REQ-TBD-096
     */
    public function it_offers_the_methods_again_when_mollie_answers_after_a_failed_lookup(): void
    {
        // Given
        $endpoint = $this->createMock(MethodEndpoint::class);
        $endpoint->expects(self::exactly(2))
            ->method('allActive')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new ApiException('cURL error 28: Operation timed out', 0)),
                [(object) ['id' => 'ideal'], (object) ['id' => 'creditcard']]
            );
        $client = new \stdClass();
        $client->methods = $endpoint;

        $data = $this->dataWithApiClient($client);
        $filters = ['amount' => ['value' => '10.00', 'currency' => 'EUR'], 'locale' => 'en_US', 'billingCountry' => 'NL'];

        // When
        $whileMollieTimesOut = $data->getApiPaymentMethods(true, $filters);
        $this->now += 31;
        $afterMollieIsBack = $data->getApiPaymentMethods(true, $filters);

        // Then
        self::assertSame([], $whileMollieTimesOut);
        self::assertSame(
            ['ideal', 'creditcard'],
            array_column($afterMollieIsBack, 'id'),
            'After one failed lookup, the next checkout gets no methods although Mollie answers again'
        );
    }

    /**
     * @test
     * @scenario During an outage, the available-method list is not asked from Mollie on every request.
     * Given no method list was ever stored and the available-method lookup used for gateway
     *       registration timed out (cURL 28),
     * When the available-method list is asked again 10 seconds later, within the 30-second retry interval,
     * Then Mollie is not called again and no method is returned.
     *
     * @group REQ-TBD-056
     */
    public function it_does_not_ask_mollie_again_when_the_available_method_lookup_just_failed(): void
    {
        // Given
        $endpoint = $this->createMock(MethodEndpoint::class);
        $endpoint->expects(self::once())
            ->method('allAvailable')
            ->willThrowException(new ApiException('cURL error 28: Operation timed out', 0));
        $client = new \stdClass();
        $client->methods = $endpoint;

        $data = $this->dataWithApiClient($client);

        // When
        $whileMollieTimesOut = $data->getAllAvailablePaymentMethods(true);
        $this->now += 10;
        $tenSecondsLater = $data->getAllAvailablePaymentMethods(true);

        // Then
        self::assertSame([], $whileMollieTimesOut);
        self::assertSame([], $tenSecondsLater);
    }

    /**
     * @test
     * @scenario A temporary failure after the one-hour copy expired offers the last successful methods.
     * Given Mollie answered the checkout lookup with its methods and the one-hour copy has expired,
     * When the next lookup fails with a transport error, a 429 or a 5xx,
     * Then the last successful methods are offered,
     *      and a lookup ten seconds later is answered without asking Mollie.
     *
     * @dataProvider temporaryFailureCodes
     * @group REQ-TBD-096
     * @group REQ-TBD-056
     * @group REQ-TBD-055
     */
    public function it_offers_the_last_successful_methods_when_mollie_fails_temporarily(int $errorCode): void
    {
        // Given
        $endpoint = $this->createMock(MethodEndpoint::class);
        $endpoint->expects(self::exactly(2))
            ->method('allActive')
            ->willReturnOnConsecutiveCalls(
                $this->mollieMethods('ideal', 'creditcard'),
                self::throwException(new ApiException('Mollie failed', $errorCode))
            );
        $data = $this->dataWithApiClient($this->clientWith($endpoint));
        $data->getApiPaymentMethods(true, self::FILTERS);
        $this->now += HOUR_IN_SECONDS + 1;

        // When
        $whileMollieFails = $data->getApiPaymentMethods(true, self::FILTERS);
        $this->now += 10;
        $tenSecondsLater = $data->getApiPaymentMethods(true, self::FILTERS);

        // Then
        self::assertSame(['ideal', 'creditcard'], array_column($whileMollieFails, 'id'));
        self::assertSame(['ideal', 'creditcard'], array_column($tenSecondsLater, 'id'));
    }

    public function temporaryFailureCodes(): array
    {
        return [
            'transport error' => [0],
            'too many requests' => [429],
            'service unavailable' => [503],
        ];
    }

    /**
     * @test
     * @scenario After an API-key change the methods of the previous key are never offered from the backup.
     * Given Mollie answered the checkout lookup, the one-hour copy expired and a timeout offered the backup,
     * When the API key changes (a forced refresh) and the next checkout lookup times out after the retry interval,
     * Then no method is offered,
     *      and every option the cache wrote is in the list the uninstall purge removes.
     *
     * @group REQ-TBD-056
     * @group REQ-TBD-073
     */
    public function it_offers_no_backup_methods_after_the_api_key_changes(): void
    {
        // Given
        $endpoint = $this->createMock(MethodEndpoint::class);
        $endpoint->expects(self::exactly(3))
            ->method('allActive')
            ->willReturnOnConsecutiveCalls(
                $this->mollieMethods('ideal', 'creditcard'),
                self::throwException(new ApiException('cURL error 28: Operation timed out', 0)),
                self::throwException(new ApiException('cURL error 28: Operation timed out', 0))
            );
        $endpoint->method('allAvailable')->willReturn($this->mollieMethods('ideal'));
        $data = $this->dataWithApiClient($this->clientWith($endpoint));
        $data->getApiPaymentMethods(true, self::FILTERS);
        $this->now += HOUR_IN_SECONDS + 1;
        $backupBeforeTheKeyChange = $data->getApiPaymentMethods(true, self::FILTERS);

        // When
        $data->getAllAvailablePaymentMethods(false);
        $this->now += 31;
        $afterTheKeyChange = $data->getApiPaymentMethods(true, self::FILTERS);

        // Then
        self::assertSame(['ideal', 'creditcard'], array_column($backupBeforeTheKeyChange, 'id'));
        self::assertSame([], $afterTheKeyChange);
        self::assertNotEmpty($this->options);
        foreach (array_keys($this->options) as $optionName) {
            self::assertContains($optionName, SharedDataDictionary::MOLLIE_OPTIONS_NAMES);
        }
    }

    /**
     * @test
     * @scenario The available-method list offers the last successful methods during a temporary failure.
     * Given Mollie answered the available-method lookup and the one-hour copy has expired,
     * When the next lookup times out,
     * Then the last successful methods are returned,
     *      and a lookup ten seconds later is answered without asking Mollie.
     *
     * @group REQ-TBD-056
     */
    public function it_offers_the_last_successful_available_methods_when_mollie_fails_temporarily(): void
    {
        // Given
        $endpoint = $this->createMock(MethodEndpoint::class);
        $endpoint->expects(self::exactly(2))
            ->method('allAvailable')
            ->willReturnOnConsecutiveCalls(
                $this->mollieMethods('ideal', 'creditcard'),
                self::throwException(new ApiException('cURL error 28: Operation timed out', 0))
            );
        $data = $this->dataWithApiClient($this->clientWith($endpoint));
        $data->getAllAvailablePaymentMethods(true);
        $this->now += HOUR_IN_SECONDS + 1;

        // When
        $whileMollieFails = $data->getAllAvailablePaymentMethods(true);
        $this->now += 10;
        $tenSecondsLater = $data->getAllAvailablePaymentMethods(true);

        // Then
        self::assertSame(['ideal', 'creditcard'], array_column($whileMollieFails, 'id'));
        self::assertSame(['ideal', 'creditcard'], array_column($tenSecondsLater, 'id'));
    }

    private function mollieMethods(string ...$ids): array
    {
        return array_map(static function (string $id) {
            return (object) ['id' => $id, 'status' => 'activated'];
        }, $ids);
    }

    private function clientWith(MethodEndpoint $endpoint): \stdClass
    {
        $client = new \stdClass();
        $client->methods = $endpoint;
        return $client;
    }

    private function dataWithApiClient($client): Data
    {
        $settings = $this->createConfiguredMock(Settings::class, [
            'isTestModeEnabled' => true,
            'getApiKey' => 'test_SOME_API_KEY',
            'getPaymentLocale' => 'en_US',
        ]);

        return new Data(
            $this->helperMocks->apiHelper($client),
            $this->helperMocks->loggerMock(),
            $this->helperMocks->pluginId(),
            $settings,
            $this->helperMocks->pluginPath()
        );
    }
}
