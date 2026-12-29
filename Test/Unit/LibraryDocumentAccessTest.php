<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Controller\Document\View;
use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LibraryDocumentAccessTest extends TestCase
{
    #[DataProvider('documentStates')]
    public function testFreshDocumentAuthorizationIsNeverCacheable(bool $enabled, ?string $target): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->expects(self::once())->method('getParam')->with('id')->willReturn('15');
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('isActive')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $scope = $this->createStub(Scope::class);
        $scope->method('enabled')->willReturn($enabled);
        $scope->method('locale')->willReturn('fr_FR');
        $library = $this->createMock(Library::class);
        $access = $library->expects($enabled ? self::once() : self::never())->method('publicDestination');
        if ($enabled) {
            $access->with('15', 2, 'fr_FR')->willReturn($target);
        }

        $raw = $this->createMock(RawFactory::class);
        $redirect = $this->createMock(RedirectFactory::class);
        if ($target !== null) {
            $result = $this->createMock(Redirect::class);
            $raw->expects(self::never())->method('create');
            $redirect->expects(self::once())->method('create')->willReturn($result);
            $result->expects(self::once())->method('setHttpResponseCode')->with(302)->willReturnSelf();
            $result->expects(self::once())->method('setUrl')->with($target)->willReturnSelf();
        } else {
            $result = $this->createMock(Raw::class);
            $redirect->expects(self::never())->method('create');
            $raw->expects(self::once())->method('create')->willReturn($result);
            $result->expects(self::once())->method('setHttpResponseCode')->with(404)->willReturnSelf();
            $result->expects(self::once())->method('setContents')->with('')->willReturnSelf();
        }
        $result->expects(self::exactly(2))->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use ($result) {
                self::assertArrayHasKey($name, ['Cache-Control' => true, 'Referrer-Policy' => true]);
                self::assertSame($name === 'Cache-Control' ? 'private, no-store' : 'no-referrer', $value);
                self::assertTrue($replace);
                return $result;
            }
        );

        self::assertSame($result, (new View($request, $raw, $redirect, $stores, $scope, $library))->execute());
    }

    public static function documentStates(): array
    {
        return [
            'authorized' => [true, 'https://docs.example.com/guide-v2.pdf'],
            'revoked or outside scope' => [true, null],
            'disabled storefront' => [false, null],
        ];
    }
}
