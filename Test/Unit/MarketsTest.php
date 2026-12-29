<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Markets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarketsTest extends TestCase
{
    public function testEachDestinationRequiresAllItsDeclaredLanguages(): void
    {
        $markets = new Markets();
        $policy = "BE = fr+nl\r\n\r\nDE=de\nLU=fr+de+ltz";

        self::assertSame(
            ['BE' => ['fr', 'nl'], 'DE' => ['de'], 'LU' => ['fr', 'de', 'ltz']],
            $markets->requirements($policy)
        );
        self::assertSame(
            ['language_missing_BE_nl', 'language_missing_LU_ltz'],
            $markets->gaps($policy, 'fr, de, en')
        );
        self::assertSame([], $markets->gaps($policy, 'ltz, nl, fr, de'));
        self::assertSame(['language_missing_DE_de'], $markets->gaps('DE=de', ''));
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidDestinationPolicyCannotPassAudit(string $policy): void
    {
        self::assertSame(['invalid_destination_policy'], (new Markets())->gaps($policy, 'de, fr, nl'));
    }

    public static function invalidPolicies(): array
    {
        return [
            'duplicate destination' => ["BE=fr+nl\nBE=fr"],
            'non-EU destination' => ['CH=de+fr'],
            'malformed delimiter' => ['BE=fr,nl'],
        ];
    }

    public function testMalformedLanguageDeclarationCannotPassAudit(): void
    {
        self::assertSame(['invalid_languages'], (new Markets())->gaps('BE=fr+nl', 'fr_FR, nl'));
    }

    public function testFingerprintTracksOnlyOriginalWarningContentAndExactIdentity(): void
    {
        $markets = new Markets();
        $content = [
            'sku' => 'LAMP-01', 'locale' => 'fr_BE', 'source_store' => 0, 'image' => '/lamp.jpg',
            'panel' => [
                'identifier' => '00018', 'warnings' => "Garder au sec.\nUsage intérieur uniquement.",
                'pictogram' => 'dry', 'manufacturer_name' => 'Müller',
            ],
        ];
        $fingerprint = $markets->fingerprint($content, 'LAMP-01', 'fr_BE');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $fingerprint);

        $updated = $content;
        $updated['image'] = '/new-lamp.jpg';
        $updated['panel']['manufacturer_name'] = 'Durand';
        self::assertSame($fingerprint, $markets->fingerprint($updated, 'LAMP-01', 'fr_BE'));

        $changes = ['identifier' => '00019', 'warnings' => 'Garder au sec.', 'pictogram' => 'warning'];
        foreach ($changes as $key => $value) {
            $updated = $content;
            $updated['panel'][$key] = $value;
            self::assertNotSame($fingerprint, $markets->fingerprint($updated, 'LAMP-01', 'fr_BE'), $key);
        }

        self::assertSame('', $markets->fingerprint($content, 'LAMP-01', 'fr_FR'));
        self::assertSame('', $markets->fingerprint($content, 'lamp-01', 'fr_BE'));
        self::assertSame('', $markets->fingerprint(['source_store' => 3] + $content, 'LAMP-01', 'fr_BE'));
        $content['panel']['warnings'] = '';
        self::assertSame('', $markets->fingerprint($content, 'LAMP-01', 'fr_BE'));
        self::assertSame('', $markets->fingerprint(null, 'LAMP-01', 'fr_BE'));
    }
}
