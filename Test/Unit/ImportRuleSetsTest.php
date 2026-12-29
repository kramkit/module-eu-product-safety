<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Import\Batch;
use KramKit\EuProductSafety\Model\Import\CatalogFacts;
use KramKit\EuProductSafety\Model\Import\CatalogInput;
use KramKit\EuProductSafety\Model\Import\Csv;
use KramKit\EuProductSafety\Model\Import\Import;
use KramKit\EuProductSafety\Model\Import\Jobs;
use KramKit\EuProductSafety\Model\Import\RuleDefinition;
use KramKit\EuProductSafety\Model\Import\Rules;
use KramKit\EuProductSafety\Model\Import\RuleSets;
use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Scope;
use KramKit\EuProductSafety\Model\Workflow;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\TestCase;

class ImportRuleSetsTest extends TestCase
{
    private const RULE = [
        'type' => 'store',
        'value' => 'default',
        'profile_id' => 42,
        'priority' => 0,
        'source' => 'Saved template profile #42',
    ];

    private const DEFINITION = [
        'store_code' => 'default',
        'locale' => 'de_DE',
        'columns' => ['sku' => 'article', 'identifier' => 'modèle'],
        'catalog_attribute' => '',
        'sku_prefix' => '',
        'preserve' => true,
        'rules' => [self::RULE],
    ];

    public function testReviewedDefinitionExcludesPinsAndRuntimeDataAndComparesOrderedRules(): void
    {
        $preview = self::DEFINITION;
        $preview['catalog_attribute'] = 'public_model';
        $preview['sku_prefix'] = 'RAIL-';
        $preview['columns']['identifier'] = 'public_model';
        $preview['rules'][] = [
            'type' => 'group',
            'mode' => 'any',
            'conditions' => [
                ['type' => 'category', 'value' => '27'],
                ['type' => 'attribute', 'attribute' => 'brand', 'value' => '006'],
            ],
            'profile_id' => 78,
            'priority' => 100,
            'source' => 'Édition limitée',
        ];
        $settings = $preview + ['trace' => true, 'rule_set' => ['set_id' => 3, 'revision' => 1]];
        $settings['rules'][0]['revision'] = 8;
        $settings['rules'][1]['revision'] = 19;
        $definition = RuleDefinition::fromJob(['settings' => $settings]);
        // Key order of the source array is irrelevant; rule positions and values are preserved.
        self::assertEquals($preview, $definition);

        $edited = $definition;
        $edited['sku_prefix'] = 'WALL-';
        $edited['rules'][1]['conditions'][1]['value'] = '008';
        $changes = RuleDefinition::changes($definition, $edited);
        self::assertSame(['sku_prefix', 2], array_column($changes, 'field'));
        self::assertSame('006', $changes[1]['before']['conditions'][1]['value']);
        self::assertSame('008', $changes[1]['after']['conditions'][1]['value']);
        self::assertSame([], RuleDefinition::changes($definition, $definition));
    }

    public function testLaunchRepinsTemplatesAndCreatesDistinctJobsForIdenticalInput(): void
    {
        $rules = $this->createMock(RuleSets::class);
        $rules->method('get')->with(15)->willReturn(['store_id' => 1, 'name' => 'Rail assignments']);
        $rules->method('revision')->willReturnCallback(
            static function (int $setId, int $revision): array {
                self::assertSame(15, $setId);
                self::assertContains($revision, [1, 2]);
                return ['definition' => self::DEFINITION];
            }
        );

        $recorded = [];
        $jobs = $this->createMock(Jobs::class);
        $jobs->method('activeActor')->with(7)->willReturn(true);
        $jobs->expects(self::exactly(4))->method('create')->willReturnCallback(
            static function (string $fingerprint, int $store, int $actor, array $settings) use (&$recorded): int {
                self::assertSame(1, $store);
                self::assertSame(7, $actor);
                self::assertSame(8, $settings['rules'][0]['revision']);
                $recorded[] = ['fingerprint' => $fingerprint, 'settings' => $settings];
                return count($recorded);
            }
        );

        $csv = $this->createMock(Csv::class);
        $csv->method('read')->with('/fixture.csv', 'article', 'modèle')->willReturn(['digest' => 'csv', 'rows' => []]);
        $records = $this->createMock(Records::class);
        $records->method('profile')->with(42)->willReturn(['revision' => 8, 'store_id' => 1]);
        $records->method('revision')->with(42, 8)->willReturn(['snapshot' => ['locale' => 'de_DE']]);
        $import = new Import(
            $csv,
            $jobs,
            new Rules(),
            $this->createStub(CatalogFacts::class),
            $this->createStub(Batch::class),
            $this->scope(),
            $records,
            $this->createStub(Workflow::class),
            new Json(),
            $this->createStub(CatalogInput::class),
            $rules
        );

        self::assertSame(1, $import->launchRuleSet(7, 15, 1, '/fixture.csv'));
        self::assertSame(2, $import->launchRuleSet(7, 15, 2, '/fixture.csv'));
        self::assertSame(3, $import->launchRuleSet(7, 15, 2, '/fixture.csv'));
        self::assertSame(4, $import->create(7, 1, '/fixture.csv', 'article', 'modèle', 42, '', true));

        self::assertSame(4, count(array_unique(array_column($recorded, 'fingerprint'))));
        self::assertSame(1, $recorded[0]['settings']['rule_set']['revision']);
        self::assertSame(2, $recorded[1]['settings']['rule_set']['revision']);
        self::assertSame(2, $recorded[2]['settings']['rule_set']['revision']);
        self::assertArrayNotHasKey('rule_set', $recorded[3]['settings']);
        $legacySettings = [
            'columns' => self::DEFINITION['columns'],
            'rules' => [self::RULE + ['revision' => 8]],
            'store_code' => 'default',
            'locale' => 'de_DE',
            'preserve' => true,
        ];
        self::assertSame(hash('sha256', (new Json())->serialize([1, 1, $legacySettings, 'csv'])), $recorded[3]['fingerprint']);
    }

    public function testNewSetSavesValidatedDefinitionAndAuditFields(): void
    {
        $db = $this->createMock(Mysql::class);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');
        $db->method('lastInsertId')->with('kramkit_safety_import_rule_set')->willReturn('12');
        $inserted = [];
        $db->expects(self::exactly(2))->method('insert')->willReturnCallback(
            static function (string $table, array $data) use (&$inserted): int {
                $inserted[$table] = $data;
                return 1;
            }
        );

        $settings = self::DEFINITION;
        $settings['rules'][0]['revision'] = 15;
        $rules = $this->repository($db);
        $rules->expects(self::once())->method('reviewedJob')->with(8, true)
            ->willReturn(['store_id' => 1, 'settings' => $settings]);
        self::assertSame(['rule_set' => 12, 'revision' => 1], $rules->save(7, 8, 0, 0, 'Édition', 'Reviewed CSV.'));
        self::assertSame([
            'store_id' => 1,
            'name' => 'Édition',
            'owner_id' => 7,
            'head_revision' => 1,
        ], $inserted['kramkit_safety_import_rule_set']);
        $revision = $inserted['kramkit_safety_import_rule_revision'];
        self::assertSame(12, $revision['set_id']);
        self::assertSame(1, $revision['revision']);
        self::assertSame(7, $revision['author_id']);
        self::assertSame(8, $revision['source_job_id']);
        self::assertSame('Reviewed CSV.', $revision['comment']);
        self::assertNull($revision['restored_from']);
        self::assertEquals(self::DEFINITION, (new Json())->unserialize($revision['definition']));
    }

    public function testRuleSetsCannotBeChangedByAnUnauthorizedActor(): void
    {
        $jobs = $this->createMock(Jobs::class);
        $jobs->expects(self::once())->method('activeActor')->with(7)->willReturn(false);
        $jobs->expects(self::never())->method('db');
        $rules = new RuleSets($this->createStub(ResourceConnection::class), $jobs, $this->scope(), new Json());
        $this->expectException(LocalizedException::class);
        $rules->save(7, 8, 0, 0, 'Rail assignments', 'Reviewed CSV.');
    }

    public function testStaleSaveAndWrongStoreCannotAppendARevision(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(2))->method('beginTransaction');
        $db->expects(self::exactly(2))->method('rollBack');
        $db->expects(self::never())->method('insert');
        $db->expects(self::never())->method('update');

        $rules = $this->repository($db);
        $rules->expects(self::exactly(2))->method('reviewedJob')->with(8, true)
            ->willReturn(['store_id' => 1, 'settings' => self::DEFINITION]);
        $rules->expects(self::exactly(2))->method('get')->with(12, true)->willReturnOnConsecutiveCalls(
            ['head_revision' => 3, 'store_id' => 1],
            ['head_revision' => 3, 'store_id' => 2]
        );

        foreach ([2 => 'Another revision was saved', 3 => 'same store view'] as $expected => $phrase) {
            try {
                $rules->save(7, 8, 12, $expected, '', 'Replace the fallback.');
                self::fail('Expected saving to be rejected.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString($phrase, $error->getMessage());
            }
        }
    }

    public function testRestoreStoresSourceDefinitionAsANewRevision(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('rollBack');
        $db->expects(self::once())->method('insert')->with('kramkit_safety_import_rule_revision', [
            'set_id' => 12,
            'revision' => 4,
            'author_id' => 7,
            'comment' => 'Restore the original assortment.',
            'definition' => (new Json())->serialize(self::DEFINITION),
            'source_job_id' => null,
            'restored_from' => 1,
        ]);
        $db->expects(self::once())->method('update')->with(
            'kramkit_safety_import_rule_set',
            ['head_revision' => 4],
            ['set_id = ?' => 12]
        );
        $rules = $this->repository($db);
        $rules->expects(self::once())->method('get')->with(12, true)->willReturn(['head_revision' => 3, 'store_id' => 1]);
        $rules->expects(self::once())->method('revision')->with(12, 1)->willReturn(['definition' => self::DEFINITION]);
        self::assertSame(4, $rules->restore(7, 12, 1, 3, 'Restore the original assortment.'));
    }

    private function repository(AdapterInterface $db): RuleSets
    {
        $jobs = $this->createMock(Jobs::class);
        $jobs->expects(self::atLeastOnce())->method('activeActor')->with(7)->willReturn(true);
        $jobs->method('db')->willReturn($db);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        return $this->getMockBuilder(RuleSets::class)
            ->setConstructorArgs([$resource, $jobs, $this->scope(), new Json()])
            ->onlyMethods(['get', 'revision', 'reviewedJob'])
            ->getMock();
    }

    private function scope(): Scope
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $store->method('getIsActive')->willReturn(true);
        $store->method('getCode')->willReturn('default');
        $scope = $this->createStub(Scope::class);
        $scope->method('store')->willReturn($store);
        $scope->method('locale')->willReturn('de_DE');
        return $scope;
    }

    public function testOutcomeCountsUseExactSkusAndKeepRevisionChangesSeparateFromRemovedSkus(): void
    {
        $before = ['Blue' => 'v1', '01' => 'kept:one', 'X' => 'v1', '1' => 'v3'];
        $after = ['blue' => 'v1', '01' => 'kept:one', 'X' => 'v2', '1' => 'v4'];
        self::assertSame([
            'added' => 1, 'removed' => 1, 'changed' => 2, 'same' => 1, 'examples' => ['X', '1'],
        ], RuleDefinition::outcomes($before, $after));
        self::assertCount(5, RuleDefinition::outcomes(array_fill(0, 10, 'a'), array_fill(0, 10, 'b'))['examples']);
    }
}
