<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Import\Rules;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ImportRulesTest extends TestCase
{
    private const PRODUCT = [
        'sku' => 'SKU-001',
        'parents' => ['PARENT-01'],
        'attributes' => ['manufacturer' => ['2'], 'brand_code' => ['3', '7']],
        'categories' => ['50'],
    ];

    public function testHighestPriorityWinsAndAnEqualPriorityIsAConflict(): void
    {
        $rules = new Rules();
        $parsed = $rules->parse(
            '['
            . '{"type":"store","value":"default","priority":0,"profile_id":1,"source":"General product file"},'
            . '{"type":"category","value":"50","priority":5,"profile_id":2,"source":"Category worksheet"},'
            . '{"type":"parent","value":"PARENT-01","priority":15,"profile_id":3,"source":"Family worksheet"},'
            . '{"type":"manufacturer","value":"2","priority":20,"profile_id":4,"source":"Manufacturer statement"},'
            . '{"type":"brand","attribute":"brand_code","value":"7","priority":20,"profile_id":5,"source":"Brand worksheet"},'
            . '{"type":"sku","value":"SKU-001","priority":30,"profile_id":6,"source":"Model fact sheet"}'
            . ']',
            0,
            'default'
        );
        self::assertSame([5], $rules->match($parsed, self::PRODUCT, 'default'));
        array_pop($parsed);
        self::assertSame([3, 4], $rules->match($parsed, self::PRODUCT, 'default'));
        $parsed = array_slice($parsed, 0, 3);
        self::assertSame([2], $rules->match($parsed, self::PRODUCT, 'default'));
        array_pop($parsed);
        self::assertSame([1], $rules->match($parsed, self::PRODUCT, 'default'));
    }

    public function testDefaultTemplateIsScopedAndPreservesSource(): void
    {
        $rules = new Rules();
        $parsed = $rules->parse('', 42, 'default');
        self::assertSame([0], $rules->match($parsed, self::PRODUCT, 'default'));
        self::assertSame([], $rules->match($parsed, self::PRODUCT, 'other'));
        self::assertSame('Saved template profile #42', $parsed[0]['source']);
    }

    public function testRejectsRuleForAnotherStore(): void
    {
        $this->expectException(LocalizedException::class);
        (new Rules())->parse(
            '[{"type":"store","value":"other","priority":5,"profile_id":2,"source":"Category worksheet"}]',
            0,
            'default'
        );
    }

    public function testRejectsUnrecognizedRuleFields(): void
    {
        $this->expectException(LocalizedException::class);
        (new Rules())->parse(
            '[{"type":"sku","value":"SKU-001","priority":5,"profile_id":2,"source":"Sheet","store":"other"}]',
            0,
            'default'
        );
    }
}
