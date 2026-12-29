<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Monitor;

use KramKit\EuProductSafety\Model\Import\Csv;
use Magento\Framework\Exception\LocalizedException;

class Export
{
    private const FIELDS = [
        'product_id', 'sku', 'outcome', 'transition', 'issues', 'prior_sku', 'prior_issues', 'components',
        'profile_id', 'revision', 'until_date',
    ];

    public function __construct(private readonly Reports $reports)
    {
    }

    /** Emit a bounded page at a time, excluding review notes, document URLs and profile content. */
    public function chunks(int $storeId, int $runId, array $filters): \Generator
    {
        $run = $this->reports->get($storeId, $runId);
        if ($run['phase'] !== 'done') {
            throw new LocalizedException(__('Choose a completed audit to export.'));
        }
        $header = ['store_id', 'run_id', 'baseline_id', 'started_utc', 'ended_utc'];
        $base = [$storeId, $runId, $run['baseline_id'], $run['started_at'], $run['ended_at']];
        $cursor = 0;
        $chunk = $this->line(array_merge($header, self::FIELDS));
        do {
            $rows = $this->reports->rows($runId, $filters, $cursor, 500);
            foreach ($rows as $row) {
                $cursor = (int)$row['product_id'];
                $values = $base;
                foreach (self::FIELDS as $key) {
                    $values[] = $row[$key];
                }
                $chunk .= $this->line($values);
            }
            if ($chunk !== '') {
                yield $chunk;
                $chunk = '';
            }
        } while (count($rows) === 500);
        // Reject a concurrent retention purge before the Admin response is sent.
        $this->reports->get($storeId, $runId);
    }

    /** Quote every field and neutralize leading spreadsheet operators in current and prior SKUs. */
    private function line(array $fields): string
    {
        $cells = array_map(static fn ($value) => str_replace('"', '""', Csv::spreadsheetCell((string)$value)), $fields);
        return '"' . implode('","', $cells) . '"' . "\r\n";
    }
}
