<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use InvalidArgumentException;
use KramKit\EuProductSafety\Model\Library\Input;
use KramKit\EuProductSafety\Model\Library\References;
use KramKit\EuProductSafety\Model\ProfileInput;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LibraryInputTest extends TestCase
{
    #[DataProvider('unsafeUrls')]
    public function testDocumentDestinationRejectsUnsafeOrTemporaryUrls(string $url): void
    {
        self::assertFalse(Input::isDocumentUrl($url));
    }

    public static function unsafeUrls(): array
    {
        return [
            ['http://docs.example.com/guide.pdf'],
            ['https://user:secret@docs.example.com/guide.pdf'],
            ['https://docs.example.com/guide.pdf?signature=example'],
            ['https://docs.example.com/guide.pdf#page=2'],
            ['https://docs.example.com:8443/guide.pdf'],
            ['https://docs.example.com./guide.pdf'],
            ['https://docs.example.com/guide%0a.pdf'],
            ["https://docs.example.com/guide\r\n.pdf"],
            ['https://docs.example.com\\other.example.com/guide.pdf'],
            ['https://127.0.0.1/guide.pdf'],
            ['https://0x7f000001/guide.pdf'],
            ['https://[::1]/guide.pdf'],
            ['https://docs.local/guide.pdf'],
            ['https://docs.internal/guide.pdf'],
            ['https://docs.home.arpa/guide.pdf'],
            ['//docs.example.com/guide.pdf'],
        ];
    }

    public function testNormalizesAContactWithInternationalText(): void
    {
        $scope = $this->createStub(Scope::class);
        $scope->method('countries')->willReturn([['value' => 'ES', 'label' => 'Spain']]);
        $input = new Input($scope, new ProfileInput());
        $contact = $input->version('responsible', [
            'label' => ' Iberia contact ',
            'name' => 'Verificación Atlántica',
            'country' => ' es ',
            'address' => "41 Calle de la Luz\r\nValència",
            'email' => 'safety@españa.example',
            'source' => 'Verified correspondence 82',
        ]);
        self::assertSame('available', $contact['status']);
        self::assertSame('ES', $contact['payload']['country']);
        self::assertSame("41 Calle de la Luz\nValència", $contact['payload']['address']);
        self::assertSame('safety@españa.example', $contact['payload']['email']);
    }

    public function testPinsDocumentToStoreLocaleAndExplicitReview(): void
    {
        $scope = $this->createMock(Scope::class);
        $scope->expects(self::once())->method('store')->with(7)->willReturn($this->createStub(StoreInterface::class));
        $scope->expects(self::once())->method('locale')->with(7)->willReturn('de_DE');
        $input = new Input($scope, new ProfileInput());
        self::assertSame([
            'label' => 'Care instructions',
            'payload' => ['url' => 'https://docs.example.com:443/files/Care%20Guide-v1.pdf', 'source' => 'Memo 82'],
            'store_id' => 7,
            'locale' => 'de_DE',
            'policy' => 'public',
            'status' => 'pending',
        ], $input->version('document', [
            'label' => 'Care instructions',
            'url' => 'https://docs.example.com:443/files/Care%20Guide-v1.pdf',
            'source' => 'Memo 82',
            'store_id' => '7',
            'locale' => 'en_US',
            'policy' => 'public',
            'status' => 'approved',
        ]));
    }

    public function testResponsibleContactRequiresAnEuCountry(): void
    {
        $scope = $this->createStub(Scope::class);
        $scope->method('countries')->willReturn([['value' => 'NO', 'label' => 'Norway']]);
        $input = new Input($scope, new ProfileInput());
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose an EU member state');
        $input->version('responsible', [
            'label' => 'Nordic contact',
            'name' => 'Nordic Safety',
            'country' => 'NO',
            'address' => '11 Example Street, Oslo',
            'email' => 'safety@example.com',
            'source' => 'Case 82',
        ]);
    }

    public function testReferenceValuesRemainCanonicalStrings(): void
    {
        self::assertSame('42', References::contactId('42 '));
        self::assertSame(['1', '4', '4294967295'], References::documentIds('1, 4,4294967295'));
        self::assertSame([], References::documentIds(''));
    }

    #[DataProvider('invalidReferenceLists')]
    public function testRejectsAmbiguousReferences(string $refs): void
    {
        $this->expectException(InvalidArgumentException::class);
        References::documentIds($refs);
    }

    public static function invalidReferenceLists(): array
    {
        return [
            ['01'],
            ['1,1'],
            ['1,'],
            ['1,0'],
            ['4294967296'],
            ['1,2,3,4,5,6,7,8,9,10,11'],
        ];
    }
}
