<?php

declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use InvalidArgumentException;
use KramKit\EuProductSafety\Model\ProfileInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProfileInputTest extends TestCase
{
    private const COUNTRIES = ['DE', 'FR', 'GB', 'GR', 'NO', 'US'];

    public function testNormalizesAnIncompleteDraftWithoutDiscardingUnicode(): void
    {
        $input = new ProfileInput();
        $profile = $input->normalize([
            'label' => "\u{00A0} Été \u{00A0}",
            'manufacturer_country' => ' de ',
            'manufacturer_address' => "12 Rue des Fleurs\r\nParis",
            'warning_mode' => ' REQUIRED ',
            'source' => 0,
            'other' => ['ignored'],
        ]);

        self::assertSame('Été', $profile['label']);
        self::assertSame('DE', $profile['manufacturer_country']);
        self::assertSame("12 Rue des Fleurs\nParis", $profile['manufacturer_address']);
        self::assertSame('required', $profile['warning_mode']);
        self::assertSame('0', $profile['source']);
        self::assertSame('', $profile['items']);
        self::assertArrayNotHasKey('other', $profile);
        self::assertCount(21, $profile);
    }

    #[DataProvider('invalidDrafts')]
    public function testRejectsInvalidDraftInput(array $draft, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new ProfileInput())->normalize($draft);
    }

    public static function invalidDrafts(): array
    {
        return [
            'array' => [['label' => []], 'Enter a text value'],
            'null' => [['product_type' => null], 'Enter a text value'],
            'invalid UTF-8' => [['manufacturer_name' => "\xC3\x28"], 'Enter valid UTF-8'],
            'NUL in name' => [['manufacturer_name' => "Maker\0"], 'Remove control characters'],
            'line break in email' => [['manufacturer_email' => "maker@example.com\n"], 'Remove control characters'],
            'Unicode control' => [['warnings' => "Text\u{202E}"], 'Remove control characters'],
            'oversized name' => [['label' => str_repeat('é', 256)], 'Use no more than 255 characters'],
            'invalid warning mode' => [['warning_mode' => 'optional'], 'Choose a valid warning mode'],
        ];
    }

    public function testAcceptsEuManufacturerWithoutAResponsiblePerson(): void
    {
        $input = new ProfileInput();
        $profile = $input->normalize(array_replace($this->draft(), [
            'manufacturer_country' => 'GR',
            'manufacturer_email' => 'safety@españa.example',
        ]));

        self::assertSame([], $input->issues($profile, self::COUNTRIES));
    }

    public function testRequiresAnEuResponsiblePersonForANonEuManufacturer(): void
    {
        $input = new ProfileInput();
        $draft = array_replace($this->draft(), ['manufacturer_country' => 'NO']);
        $profile = $input->normalize($draft);

        self::assertCount(4, $input->issues($profile, self::COUNTRIES));

        $draft += [
            'responsible_name' => 'Safety Services',
            'responsible_address' => '15 Example Street',
            'responsible_country' => 'GB',
            'responsible_email' => 'representative@example.com',
        ];
        $profile = $input->normalize($draft);
        self::assertSame(
            ['Choose an EU member state for the responsible person.'],
            $input->issues($profile, self::COUNTRIES)
        );

        $draft['responsible_country'] = 'FR';
        self::assertSame([], $input->issues($input->normalize($draft), self::COUNTRIES));
    }

    public function testBlocksAnIncompleteOptionalResponsiblePersonAndInvalidAddresses(): void
    {
        $input = new ProfileInput();
        $profile = $input->normalize(array_replace($this->draft(), [
            'manufacturer_country' => 'XX',
            'manufacturer_email' => 'invalid@',
            'responsible_email' => 'also invalid',
        ]));
        $issues = $input->issues($profile, self::COUNTRIES);

        self::assertCount(6, $issues);
        self::assertContains('Choose a valid manufacturer country.', $issues);
        self::assertContains('Enter a valid manufacturer email address.', $issues);
        self::assertContains('Enter a valid EU responsible person email address.', $issues);
        self::assertContains('Choose the EU responsible person country.', $issues);
    }

    public function testReportsMissingPrivateEvidenceContradictoryWarningsAndCsvErrors(): void
    {
        $input = new ProfileInput();
        $profile = $input->normalize(array_replace($this->draft(), [
            'label' => '',
            'product_type' => '',
            'source' => '',
            'warning_mode' => 'none',
            'items' => "A-1,0001\nA-2",
        ]));
        $issues = $input->issues($profile, self::COUNTRIES);

        self::assertCount(6, $issues);
        self::assertContains('Enter a profile label.', $issues);
        self::assertContains('Enter a product type.', $issues);
        self::assertContains('Enter an evidence reference.', $issues);
        self::assertContains('Explain why warnings and safety information are unnecessary.', $issues);
        self::assertContains('Clear the warning text when warnings are unnecessary.', $issues);
        self::assertContains('Enter exactly two CSV columns, SKU and identifier, on line 2.', $issues);
    }

    public function testWarningModesRequireConsistentEvidence(): void
    {
        $input = new ProfileInput();
        $draft = array_replace($this->draft(), [
            'warnings' => '',
            'rationale' => 'Risk assessment report TS-886.',
        ]);

        self::assertSame(
            [
                'Enter the required warnings and safety information.',
                'Clear the reason warnings are unnecessary when warnings are required.',
            ],
            $input->issues($input->normalize($draft), self::COUNTRIES)
        );

        $draft['warning_mode'] = 'none';
        self::assertSame([], $input->issues($input->normalize($draft), self::COUNTRIES));
        self::assertSame(
            ['Choose a valid warning mode.'],
            $input->issues(['warning_mode' => 'other'], self::COUNTRIES)
        );
    }

    public function testParsesQuotedValuesAndPreservesLeadingZerosAndSharedIdentifiers(): void
    {
        $text = " 001 , \"0007\" \r\n \"A,02\" , \"Model \"\"7\"\"\" \r\nB-03,0007\r\n \t\r\n";

        self::assertSame(
            [
                ['sku' => '001', 'identifier' => '0007'],
                ['sku' => 'A,02', 'identifier' => 'Model "7"'],
                ['sku' => 'B-03', 'identifier' => '0007'],
            ],
            (new ProfileInput())->items($text)
        );
    }

    #[DataProvider('invalidRows')]
    public function testRejectsMalformedProductRows(string $text, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new ProfileInput())->items($text);
    }

    public static function invalidRows(): array
    {
        return [
            'empty' => ['', 'Enter at least one product row'],
            'header' => ["SKU,Identifier\nA-12,007", 'Remove the header row'],
            'extra column' => ['A-12,B-12,C-12', 'Enter exactly two CSV columns'],
            'missing column' => ['A-12', 'Enter exactly two CSV columns'],
            'unterminated quote' => ['A-12,"B-12', 'Enter exactly two CSV columns'],
            'text after quote' => ['"A-12"extra,B-12', 'Enter exactly two CSV columns'],
            'quote in bare field' => ['A"12,B-12', 'Enter exactly two CSV columns'],
            'multiline field' => ["A-12,\"model\nlabel\"", 'Enter exactly two CSV columns'],
            'blank line' => ["A-12,B-12\n \nA-13,B-13", 'line 2'],
            'blank value' => ['A-12,"  "', 'Enter both a SKU and an identifier'],
            'duplicate' => ["ÉTÉ-12,B-12\nété-12,B-13", 'Remove the duplicate SKU on line 2'],
            'oversized SKU' => [str_repeat('A', 65) . ',B', 'Use no more than 64 characters'],
        ];
    }

    public function testEnforcesTheProductRowLimit(): void
    {
        $input = new ProfileInput();
        $lines = array_map(static fn(int $index): string => 'SKU-' . $index . ',ID', range(1, 250));
        self::assertCount(250, $input->items(implode("\n", $lines)));

        $lines[] = 'SKU-251,ID';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Enter no more than 250 product rows.');
        $input->items(implode("\n", $lines));
    }

    private function draft(): array
    {
        return [
            'label' => 'Kitchen tools',
            'product_type' => 'Kitchen spatula',
            'manufacturer_name' => 'Kitchen Tools Maker',
            'manufacturer_address' => '24 Example Lane',
            'manufacturer_country' => 'DE',
            'manufacturer_email' => 'safety@example.com',
            'warning_mode' => 'required',
            'warnings' => 'Keep away from open flames.',
            'source' => 'Assessment TS-886',
            'items' => 'SPAT-1,0012',
        ];
    }
}
