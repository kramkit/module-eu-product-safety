<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Import\Batch;
use KramKit\EuProductSafety\Model\Import\CatalogFacts;
use KramKit\EuProductSafety\Model\Import\CatalogInput;
use KramKit\EuProductSafety\Model\Import\Csv;
use KramKit\EuProductSafety\Model\Import\Rules;
use KramKit\EuProductSafety\Model\Inventory;
use KramKit\EuProductSafety\Model\Offer;
use KramKit\EuProductSafety\Model\ProfileInput;
use KramKit\EuProductSafety\Model\Records;
use Magento\Eav\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\TestCase;

class AssignmentTest extends TestCase
{
    private const TARGET = ['priority' => 12, 'source' => 'Tools', 'profile_id' => 1];
    private const BASE = ['type' => 'store', 'value' => 'default', 'priority' => 1] + self::TARGET;
    private const CONDITIONS = [
        ['type' => 'attribute', 'attribute' => 'safety_line', 'value' => '09'],
        ['type' => 'category', 'value' => '12'],
        ['type' => 'parent', 'value' => 'KIT'],
    ];
    private const PRODUCT = [
        'id' => 15, 'sku' => 'A-15', 'name' => 'Safety gloves', 'enabled' => true, 'visible' => true,
        'image' => '/g/l/gloves.jpg', 'type' => 'simple', 'categories' => ['12'], 'parents' => ['KIT'],
        'attributes' => ['safety_line' => ['08', '09'], 'model_code' => ['0015']],
    ];

    private function group(string $mode): array
    {
        return ['type' => 'group', 'conditions' => self::CONDITIONS, 'mode' => $mode] + self::TARGET;
    }

    public function testPriorityDoesNotDiscardOverlapsAndAnyReportsOnlyMatchedConditions(): void
    {
        $engine = new Rules();
        $json = json_encode([self::BASE, $this->group('all'), $this->group('any')], JSON_THROW_ON_ERROR);
        $rules = $engine->parse($json, 0, 'default');
        self::assertSame([
            'winners' => [1, 2], 'trace' => [[0, 1], [1, 7], [2, 7]],
        ], $engine->evaluate($rules, self::PRODUCT, 'default'));
        $changed = ['attributes' => ['safety_line' => ['9']]] + self::PRODUCT;
        self::assertSame([
            'winners' => [2], 'trace' => [[0, 1], [2, 6]],
        ], $engine->evaluate($rules, $changed, 'default'));
        self::assertCount(7, Rules::conditions($rules));
    }

    public function testMalformedRulesFailClosed(): void
    {
        $engine = new Rules();
        foreach ([
            ['mode' => 'none'], ['conditions' => []], ['conditions' => array_fill(0, 11, self::BASE)],
            ['conditions' => [['type' => 'store', 'value' => 'other']]],
            ['conditions' => [['type' => 'attribute', 'value' => 'hidden']]],
            ['conditions' => [['type' => 'attribute', 'attribute' => 'not-a-field', 'value' => 'x']]],
            ['conditions' => [$this->group('any')]], ['operator' => 'custom'],
            ['conditions' => [['type' => 'sku', 'value' => "ID\n1"]]],
        ] as $fields) {
            try {
                $engine->parse(json_encode([$fields + $this->group('all')], JSON_THROW_ON_ERROR), 0, 'default');
                self::fail('Unexpected acceptance');
            } catch (LocalizedException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testDuplicateDetectionIncludesFirstMiddleAndLastAndPreservesMalformedRows(): void
    {
        $csv = new Csv(new ProfileInput());
        $rows = array_fill(0, 10000, ['issue' => null, 'sku_key' => null]);
        foreach ([0, 499, 9999] as $position) {
            $rows[$position]['sku_key'] = 'folded';
        }
        $rows[10]['issue'] = 'invalid_csv_record';
        $csv->markDuplicates($rows);
        self::assertSame('duplicate_sku', $rows[0]['issue']);
        self::assertSame('duplicate_sku', $rows[499]['issue']);
        self::assertSame('duplicate_sku', $rows[9999]['issue']);
        self::assertSame('invalid_csv_record', $rows[10]['issue']);
        self::assertNull($rows[998]['issue']);
    }

    private function check(array $product, array $owners, bool $preserve, array $rules = [self::BASE]): array
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn('default');
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('resolve')->willReturn([$product]);
        $records = $this->createStub(Records::class);
        $records->method('offers')->willReturn($owners);
        $batch = new Batch(
            $catalog,
            new Offer(),
            $records,
            $this->createStub(CatalogFacts::class),
            new Rules(),
            new Json()
        );
        return $batch->check($store, $rules, [['sku' => 'A-15', 'issue' => null, 'identifier' => '0015']], [
            'trace' => true, 'preserve' => $preserve, 'catalog_attribute' => 'model_code',
        ])[0];
    }

    public function testPreservedOwnerIsNeverSelectedForADraftAndRevisionDriftChangesSignature(): void
    {
        $owners = [15 => ['profile_id' => 42, 'revision' => 4]];
        self::assertSame('already_published: 42', $this->check(self::PRODUCT, $owners, false)['issue']);
        $row = $this->check(self::PRODUCT, $owners, true);
        self::assertNull($row['issue']);
        self::assertNull($row['rule_position']);
        self::assertSame(42, $row['preserved_profile_id']);
        $owners[15]['revision']++;
        self::assertNotSame($row['signature'], $this->check(self::PRODUCT, $owners, true)['signature']);
    }

    public function testSameWinnerWithDifferentEvidenceAndIdentifierDriftRequireReview(): void
    {
        $rules = [self::BASE, $this->group('any')];
        $a = $this->check(self::PRODUCT, [], true, $rules);
        $b = $this->check(['categories' => []] + self::PRODUCT, [], true, $rules);
        self::assertSame(1, $a['rule_position']);
        self::assertSame(1, $b['rule_position']);
        self::assertNotSame($a['signature'], $b['signature']);
        $c = $this->check(['attributes' => ['model_code' => ['15']]] + self::PRODUCT, [], true);
        self::assertSame('catalog_identifier_or_visibility_changed', $c['issue']);
        self::assertNull($c['rule_position']);
    }

    public function testCatalogSourceRejectsAnInvalidFieldBeforeReadingProducts(): void
    {
        $inventory = $this->createMock(Inventory::class);
        $inventory->expects(self::never())->method('batches');
        $source = new CatalogInput($this->createStub(Config::class), $inventory, new ProfileInput());
        $this->expectException(LocalizedException::class);
        $source->capture(1, 'invalid field', '');
    }
}
