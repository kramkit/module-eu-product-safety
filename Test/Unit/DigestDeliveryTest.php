<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Digest\Delivery;
use KramKit\EuProductSafety\Model\Digest\Mailer;
use KramKit\EuProductSafety\Model\Digest\Records;
use KramKit\EuProductSafety\Model\Digest\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DigestDeliveryTest extends TestCase
{
    private const STORE = 3;

    private const REPORT = [
        'run_id' => 5,
        'summary' => '{"checked":4,"open":1}',
        'digest_status' => 'pending',
        'digest_authorization' => 'authorized',
        'digest_attempts' => 0,
    ];

    public function testOnlyConfirmedClaimAllowsOneTransportHandoff(): void
    {
        $records = $this->createMock(Records::class);
        $mailer = $this->createMock(Mailer::class);
        $transport = $this->createStub(TransportInterface::class);
        $reserved = array_replace(self::REPORT, ['digest_attempts' => 1]);
        $claimed = array_replace($reserved, ['digest_status' => 'dispatching']);
        $records->expects(self::once())->method('reserve')->with(self::STORE, self::REPORT)->willReturn(true);
        $mailer->expects(self::once())->method('prepare')
            ->with(self::STORE, 'audit@example.test', ['checked' => 4, 'open' => 1])->willReturn($transport);
        $records->expects(self::once())->method('claim')->with(self::STORE, $reserved)->willReturn(true);
        $mailer->expects(self::once())->method('handoff')->with(self::STORE, $transport);
        $records->expects(self::once())->method('finish')->with(self::STORE, $claimed, 'sent');

        $this->delivery($records, $mailer)->process(self::STORE, true);
    }

    public function testLostClaimPreventsHandoff(): void
    {
        $records = $this->createMock(Records::class);
        $mailer = $this->createMock(Mailer::class);
        $records->expects(self::once())->method('reserve')->willReturn(true);
        $records->expects(self::once())->method('claim')->willReturn(false);
        $records->expects(self::never())->method('finish');
        $mailer->expects(self::once())->method('prepare')->willReturn($this->createStub(TransportInterface::class));
        $mailer->expects(self::never())->method('handoff');

        $this->delivery($records, $mailer)->process(self::STORE, true);
    }

    public function testChangedRecipientCancelsBeforePreparation(): void
    {
        $records = $this->createMock(Records::class);
        $mailer = $this->createMock(Mailer::class);
        $records->expects(self::never())->method('reserve');
        $records->expects(self::once())->method('finish')
            ->with(self::STORE, self::REPORT, 'cancelled', 'authorization_changed');
        $mailer->expects(self::never())->method('prepare');

        $this->delivery($records, $mailer, self::REPORT, 'changed')->process(self::STORE, true);
    }

    public function testPreparationMayRetryUntilThirdAttempt(): void
    {
        $first = $this->createMock(Records::class);
        $last = $this->createMock(Records::class);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::exactly(2))->method('prepare')->willThrowException(new \RuntimeException());
        $mailer->expects(self::never())->method('handoff');
        $first->expects(self::once())->method('reserve')->willReturn(true);
        $first->expects(self::once())->method('retry')
            ->with(self::STORE, array_replace(self::REPORT, ['digest_attempts' => 1]));
        $first->expects(self::never())->method('claim');
        $first->expects(self::never())->method('finish');
        $last->expects(self::once())->method('reserve')->willReturn(true);
        $last->expects(self::never())->method('retry');
        $last->expects(self::once())->method('finish')
            ->with(self::STORE, array_replace(self::REPORT, ['digest_attempts' => 3]), 'failed', 'preparation_failed');

        $this->delivery($first, $mailer)->process(self::STORE, true);
        $this->delivery($last, $mailer, array_replace(self::REPORT, ['digest_attempts' => 2]))
            ->process(self::STORE, true);
    }

    public function testTransportExceptionIsUncertainAndNotRetried(): void
    {
        $records = $this->createMock(Records::class);
        $mailer = $this->createMock(Mailer::class);
        $records->expects(self::once())->method('reserve')->willReturn(true);
        $records->expects(self::once())->method('claim')->willReturn(true);
        $records->expects(self::never())->method('retry');
        $records->expects(self::once())->method('finish')->with(
            self::STORE,
            array_replace(self::REPORT, ['digest_attempts' => 1, 'digest_status' => 'dispatching']),
            'uncertain',
            'handoff_failed'
        );
        $mailer->expects(self::once())->method('prepare')->willReturn($this->createStub(TransportInterface::class));
        $mailer->expects(self::once())->method('handoff')->willThrowException(new \RuntimeException());

        $this->delivery($records, $mailer)->process(self::STORE, true);
    }

    public function testExpiredHandoffDoesNotAttemptAnotherSend(): void
    {
        $records = $this->createMock(Records::class);
        $mailer = $this->createMock(Mailer::class);
        $interrupted = array_replace(self::REPORT, ['digest_status' => 'dispatching', 'digest_attempts' => 1]);
        $records->expects(self::never())->method('reserve');
        $records->expects(self::once())->method('finish')
            ->with(self::STORE, $interrupted, 'uncertain', 'handoff_interrupted');
        $mailer->expects(self::never())->method('prepare');
        $mailer->expects(self::never())->method('handoff');

        $this->delivery($records, $mailer, $interrupted)->process(self::STORE, true);
    }

    public function testTemplateVariablesContainAggregateIntegersOnly(): void
    {
        $mailer = new Mailer(
            $this->createStub(TransportBuilderFactory::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(StoreManagerInterface::class)
        );
        $variables = $mailer->variables([
            'checked' => 10, 'open' => 3, 'fixed' => 1, 'new' => 'SKU-123', 'changed' => -1,
            'reasons' => ['private_reason' => 2], 'sku' => 'SKU-123', 'customer_email' => 'person@example.test',
        ]);
        self::assertSame([
            'checked' => 10, 'clear' => 0, 'open' => 3, 'excluded' => 0, 'new' => 0, 'changed' => 0,
            'fixed' => 1, 'deferred' => 0, 'restored' => 0, 'left' => 0, 'unchanged' => 0,
        ], $variables);
    }

    #[DataProvider('addresses')]
    public function testRecipientMustBeSingleMailbox(string $address, bool $expected): void
    {
        self::assertSame($expected, Settings::valid($address));
    }

    public static function addresses(): array
    {
        return [
            ['audit@example.test', true],
            ['audit+alerts@example.test', true],
            ['', false],
            ['Audit <audit@example.test>', false],
            ['audit@example.test,staff@example.test', false],
            ["audit@example.test\r\nBcc: staff@example.test", false],
            ['person with spaces@example.test', false],
        ];
    }

    private function delivery(
        Records $records,
        Mailer $mailer,
        array $run = self::REPORT,
        string $fingerprint = 'authorized'
    ): Delivery {
        $records->method('due')->willReturn([$run]);
        $settings = $this->createStub(Settings::class);
        $settings->method('authorization')->willReturn([
            'recipient' => 'audit@example.test',
            'fingerprint' => $fingerprint,
        ]);
        return new Delivery($records, $settings, $mailer, new Json());
    }
}
