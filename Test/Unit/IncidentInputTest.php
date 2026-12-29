<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Incident\Input;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class IncidentInputTest extends TestCase
{
    public function testScopeRetainsExactSkuAndInternationalLotCode(): void
    {
        $input = new Input();
        self::assertSame([
            ['sku' => 'DEMO-A', 'lots' => ['LOT-001', 'LOT-É06']],
            ['sku' => '0007', 'lots' => []],
        ], $input->products("DEMO-A | LOT-001, LOT-É06\n0007"));
        self::assertSame(['en-IE', 'fr-FR', 'de'], $input->locales('en-IE, fr-FR, de, en-IE'));
        self::assertSame('2024-03-01', $input->nextDay($input->date('2024-02-29')));
    }

    public function testAmbiguousDuplicateSkuIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Input())->products("DEMO-A | LOT-001\nDEMO-A | LOT-002");
    }

    public function testNormalizationRejectsNonexistentCalendarDate(): void
    {
        $this->expectException(LocalizedException::class);
        (new Input())->date('2025-02-29');
    }

    public function testQuantityNormalizesWithoutFloatingPoint(): void
    {
        $input = new Input();
        self::assertSame(123045, $input->quantity('12.3045'));
        self::assertSame('0.1000', $input->decimal($input->quantity('0.1')));
        self::assertSame('99999999.9999', $input->decimal($input->quantity('99999999.9999')));
    }

    public function testScientificNotationIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Input())->quantity('1e3');
    }

    public function testNoticePreservesUnicodeAndPermitsDocumentedSingleRemedyException(): void
    {
        $input = new Input();
        $draft = $input->notice($this->notice(['exception_reason' => 'The repair procedure cannot make this product safe.']));
        $input->reviewNotice('en-IE', $draft);
        self::assertSame('Café Demo Lamp', $draft['product_name']);
        self::assertSame(['refund'], $draft['remedies']);
    }

    public function testNoticeCannotBeApprovedWithoutEnoughRemediesOrAnException(): void
    {
        $input = new Input();
        $this->expectException(LocalizedException::class);
        $input->reviewNotice('en-IE', $input->notice($this->notice()));
    }

    public function testNoticeRejectsMinimizingLanguageInEnglishHazard(): void
    {
        $input = new Input();
        $this->expectException(LocalizedException::class);
        $input->reviewNotice('en-IE', $input->notice($this->notice([
            'hazard' => 'This precautionary recall concerns a burn hazard.',
            'remedies' => ['refund', 'replacement'],
        ])));
    }

    public function testNoticeIgnoresExtraFieldsAndRejectsNestedRemedyInput(): void
    {
        $input = new Input();
        self::assertArrayNotHasKey('email', $input->notice(['email' => 'private@example.invalid']));
        $this->expectException(LocalizedException::class);
        $input->notice(['remedies' => [['refund']]]);
    }

    private function notice(array $overrides = []): array
    {
        return $overrides + [
            'headline' => 'Product safety recall', 'product_name' => 'Café Demo Lamp', 'brand' => 'Fixture',
            'identification' => 'Lot 01 marked on the base label', 'hazard' => 'The lamp can overheat and cause burns.',
            'instructions' => 'Immediately stop using the lamp.', 'remedy_details' => 'Contact the team for a refund.',
            'contact' => 'https://example.invalid/recall-support', 'remedies' => ['refund'],
        ];
    }
}
