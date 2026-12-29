<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Exclusions;
use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Markets;
use KramKit\EuProductSafety\Model\Offer;
use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Review;
use KramKit\EuProductSafety\Model\Scope;
use PHPUnit\Framework\TestCase;

class CoverageTest extends TestCase
{
    public function testCurrentCoverageBatchesProductsDocumentsAndSourceWarnings(): void
    {
        $offer = new Offer();
        $products = [
            11 => self::identity(11, 'configurable'),
            21 => self::identity(21, 'bundle'),
            31 => ['enabled' => false] + self::identity(31),
        ];
        $children = [
            12 => ['visible' => false, 'linked' => true] + self::identity(12),
            13 => ['visible' => false, 'linked' => true] + self::identity(13),
            14 => ['visible' => false, 'linked' => true] + self::identity(14),
        ];
        $batchIds = [11, 21, 31, 12, 13, 14];

        $scope = $this->createMock(Scope::class);
        $scope->expects(self::once())->method('enabled')->with(5)->willReturn(true);
        $scope->expects(self::once())->method('locale')->with(5)->willReturn('fr_BE');
        $scope->expects(self::once())->method('policy')->with(5)->willReturn('BE=fr+nl');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('children')->with(5, [11, 21])->willReturn([11 => $children]);
        $records = $this->createMock(Records::class);
        $records->expects(self::once())->method('offers')->with(5, $batchIds)->willReturn([
            11 => self::offerRow($offer, $products[11], [
                'languages' => 'fr', 'document_refs' => '8', 'source_store' => 3,
            ]),
            21 => self::offerRow($offer, $products[21], ['source_store' => 3]),
            12 => self::offerRow($offer, $children[12], ['document_refs' => '8', 'source_store' => 3]),
            14 => self::offerRow($offer, $children[14]),
        ]);
        $library = $this->createMock(Library::class);
        $library->expects(self::once())->method('checkSets')->with(['8'], 5, 'fr_BE')
            ->willReturn(['8' => true]);
        $review = $this->createMock(Review::class);
        $review->expects(self::once())->method('sources')
            ->with(3, [11 => $products[11], 21 => $products[21], 12 => $children[12]])
            ->willReturn([11 => 'updated-source-11', 21 => 'reviewed-source-21', 12 => 'reviewed-source-12']);

        $exclusions = $this->createMock(Exclusions::class);
        $exclusions->expects(self::once())->method('today')->willReturn('2026-12-29');
        $exclusions->expects(self::once())->method('rows')->with(5, $batchIds)->willReturn([
            13 => ['sku' => 'LAMP-13', 'until_date' => '2026-12-29'],
            31 => ['sku' => 'LAMP-31', 'until_date' => '2026-12-28'],
        ]);

        $result = (new Coverage($scope, $catalog, $records, $offer, new Markets(), $review, $library, $exclusions))
            ->page(5, $products);

        self::assertSame([11, 21, 31], array_keys($result));
        self::assertSame(
            ['language_missing_BE_nl', 'review_documents', 'translation_outdated', 'review_components'],
            $result[11]['issues']
        );
        self::assertSame(['LAMP-12'], $result[11]['components']);
        self::assertSame(7, $result[11]['profile']);
        self::assertSame(4, $result[11]['revision']);
        self::assertSame(['no_available_components'], $result[21]['issues']);
        self::assertSame([], $result[21]['components']);
        self::assertSame(
            ['disabled_or_hidden', 'unpublished', 'review_exclusion'],
            $result[31]['issues']
        );
        self::assertFalse($result[31]['excluded']);
        self::assertNull($result[31]['profile']);
        self::assertNull($result[31]['revision']);
    }

    private static function identity(int $id, string $type = 'simple'): array
    {
        return [
            'id' => $id, 'sku' => 'LAMP-' . $id, 'type' => $type, 'name' => 'Lamp ' . $id,
            'image' => '/lamp.jpg', 'identifier' => '00' . $id, 'enabled' => true, 'visible' => true,
        ];
    }

    private static function offerRow(Offer $offer, array $identity, array $fields = []): array
    {
        return [
            'profile_id' => '7', 'revision' => '4',
            'content' => $offer->project([
                'locale' => 'fr_BE',
                'fields' => $fields + ['warnings' => 'Garder au sec.', 'languages' => 'fr, nl'],
                'sources' => [$identity['id'] => 'reviewed-source-' . $identity['id']],
            ], $identity),
        ];
    }
}
