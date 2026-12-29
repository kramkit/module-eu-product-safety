<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use KramKit\EuProductSafety\Model\ProfileInput;
use Magento\Framework\Exception\LocalizedException;

class Csv
{
    public const MAX_BYTES = 16 * 1024 * 1024;
    private const MAX_ROWS = 10000;
    private const MAX_LINE_BYTES = 65536;
    private const MAX_COLUMNS = 100;

    public function __construct(private readonly ProfileInput $input)
    {
    }

    public function read(string $path, string $skuHeader, string $identifierHeader): array
    {
        if ($skuHeader === '' || $identifierHeader === '' || $skuHeader === $identifierHeader
            || str_contains($path, '://') || !is_file($path) || !is_readable($path)
        ) {
            throw new LocalizedException(__('Choose a readable CSV and two different column headers.'));
        }
        $file = fopen($path, 'rb');
        if (!$file) {
            throw new LocalizedException(__('The CSV could not be opened.'));
        }
        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            $header = $this->line($file, $hash, $bytes);
            $header = $this->columns(preg_replace('/^\xEF\xBB\xBF/', '', $header ?? ''));
            if (!$header || in_array('', $header, true) || count(array_unique($header)) !== count($header)) {
                throw new LocalizedException(__('Use a valid CSV header with unique, nonempty column names.'));
            }
            $skuColumn = array_search($skuHeader, $header, true);
            $identifierColumn = array_search($identifierHeader, $header, true);
            if ($skuColumn === false || $identifierColumn === false) {
                throw new LocalizedException(__('Both selected column headers must appear exactly in the CSV.'));
            }

            $rows = [];
            while (($line = $this->line($file, $hash, $bytes)) !== null) {
                if (count($rows) === self::MAX_ROWS) {
                    throw new LocalizedException(__('Import up to %1 data rows per job.', self::MAX_ROWS));
                }
                $fields = $this->columns($line);
                $sku = $identifier = '';
                $issue = null;
                if (count($fields) !== count($header)) {
                    $issue = 'invalid_csv_record';
                } else {
                    try {
                        [$item] = $this->input->items(self::pair($fields[$skuColumn], $fields[$identifierColumn]));
                        $sku = $item['sku'];
                        $identifier = $item['identifier'];
                    } catch (\InvalidArgumentException) {
                        $issue = 'invalid_sku_or_identifier';
                    }
                }
                $rows[] = [
                    'row_number' => count($rows) + 2,
                    'sku' => $sku,
                    'identifier' => $identifier,
                    'sku_key' => $issue ? null : hash('sha256', mb_convert_case($sku, MB_CASE_FOLD, 'UTF-8')),
                    'issue' => $issue,
                ];
            }
            if (!$rows) {
                throw new LocalizedException(__('The CSV must include at least one data row.'));
            }
            return ['digest' => hash_final($hash), 'rows' => $rows];
        } finally {
            fclose($file);
        }
    }

    private function line(mixed $file, \HashContext $hash, int &$bytes): ?string
    {
        $line = fgets($file, self::MAX_LINE_BYTES + 2);
        if ($line === false) {
            if (!feof($file)) {
                throw new LocalizedException(__('The CSV could not be read to the end.'));
            }
            return null;
        }
        $bytes += strlen($line);
        if ($bytes > self::MAX_BYTES || strlen($line) > self::MAX_LINE_BYTES) {
            throw new LocalizedException(__('Use a CSV up to 16 MiB with individual lines up to 64 KiB.'));
        }
        hash_update($hash, $line);
        return str_ends_with($line, "\r\n") ? substr($line, 0, -2) : rtrim($line, "\n");
    }

    private function columns(string $line): array
    {
        if (!mb_check_encoding($line, 'UTF-8') || preg_match('/[\p{Cc}]/u', $line) === 1) {
            return [];
        }
        $fields = [];
        $offset = 0;
        do {
            if (count($fields) >= self::MAX_COLUMNS
                || preg_match('/\G(?:"((?:[^"]++|"")*+)"|([^",]*+))(,|\z)/', $line, $parts, PREG_UNMATCHED_AS_NULL, $offset)
                    !== 1
            ) {
                return [];
            }
            $fields[] = $parts[1] !== null ? str_replace('""', '"', $parts[1]) : $parts[2];
            $offset += strlen($parts[0]);
        } while ($parts[3] === ',');
        return $fields;
    }

    public static function pair(string $sku, string $identifier): string
    {
        return '"' . str_replace('"', '""', $sku) . '","' . str_replace('"', '""', $identifier) . '"';
    }

    public static function spreadsheetCell(string $value): string
    {
        return preg_match('/^\s*[=+@-]/u', $value) === 1 ? "'" . $value : $value;
    }

    /** Mark every occurrence, even when the second occurrence is on the last page. */
    public function markDuplicates(array &$rows): void
    {
        $seen = [];
        foreach ($rows as $index => $row) {
            $key = $row['sku_key'];
            if ($key === null || $row['issue'] !== null) {
                continue;
            }
            if (isset($seen[$key])) {
                $rows[$seen[$key]]['issue'] = 'duplicate_sku';
                $rows[$index]['issue'] = 'duplicate_sku';
            } else {
                $seen[$key] = $index;
            }
        }
    }
}
