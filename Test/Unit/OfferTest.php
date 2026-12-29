<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Offer;
use PHPUnit\Framework\TestCase;

class OfferTest extends TestCase
{
    private const PRODUCT = [
        'id' => 21, 'sku' => 'S-01', 'identifier' => '0012', 'name' => 'Art print',
        'image' => '/a/b/print.jpg', 'enabled' => true, 'visible' => true, 'type' => 'simple',
    ];

    public function testOnlyApprovedPublicFieldsReachThePanel(): void
    {
        $model = new Offer();
        $offer = $model->project([
            'locale' => 'en_US',
            'fields' => [
                'manufacturer_name' => 'Müller',
                'product_type' => 'Print',
                'source' => 'Private note',
                'rationale' => 'Private reason',
                'label' => 'Supplier code',
                'items' => 'OTHER,002',
                'new_internal_field' => 'Private',
            ],
        ], self::PRODUCT);
        self::assertSame([
            'identifier' => '0012', 'manufacturer_name' => 'Müller', 'product_type' => 'Print',
        ], $model->panel(self::PRODUCT, $offer, 'en_US'));
        self::assertStringNotContainsString('Private', json_encode($offer));
        self::assertSame([], $model->audit(self::PRODUCT, $offer, 'en_US', true));
    }

    public function testIdentityAndLocaleDriftSuppressOutput(): void
    {
        $model = new Offer();
        $offer = $model->project(['locale' => 'en_US', 'fields' => []], self::PRODUCT);
        self::assertSame([], $model->panel(self::PRODUCT, $offer, 'en_GB'));
        $changed = ['sku' => 's-01'] + self::PRODUCT;
        self::assertSame([], $model->panel($changed, $offer, 'en_US'));
        self::assertSame([], $model->panel(['type' => 'configurable'] + self::PRODUCT, $offer, 'en_US'));
        self::assertSame(['panel_disabled', 'sku_changed', 'locale_changed'], $model->audit(
            $changed,
            $offer,
            'en_GB',
            false
        ));
    }

    public function testImageLossKeepsWarningsAndRequiresReview(): void
    {
        $model = new Offer();
        $offer = $model->project(['locale' => 'en_US', 'fields' => ['warnings' => 'Keep dry.']], self::PRODUCT);
        $changed = ['image' => 'no_selection'] + self::PRODUCT;
        self::assertSame('Keep dry.', $model->panel($changed, $offer, 'en_US')['warnings']);
        self::assertSame(
            ['missing_base_image', 'review_catalog_change'],
            $model->audit($changed, $offer, 'en_US', true)
        );
    }

    public function testUnsupportedOffersAndMissingAssignmentsAreCounted(): void
    {
        $model = new Offer();
        self::assertSame(['sku_not_on_website'], $model->productIssues(['id' => 0]));
        $product = ['name' => '', 'type' => 'downloadable', 'visible' => false, 'image' => ''] + self::PRODUCT;
        self::assertSame(
            ['unsupported_product_type', 'disabled_or_hidden', 'missing_name', 'missing_base_image', 'unpublished'],
            $model->audit($product, null, 'en_US', true)
        );
    }
}
