<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Incident;

class Impact
{
    public const MAX_ITEMS = 3000;

    public function __construct(
        private readonly Records $records,
        private readonly Input $input
    ) {
    }

    public function inspect(array $head): array
    {
        $assessments = $this->records->assessments((int)$head['case_id']);
        $sales = $this->records->salesRows($head, $this->input->nextDay($head['to_date']), self::MAX_ITEMS + 1);
        if (count($sales) > self::MAX_ITEMS) {
            return ['overflow' => true, 'rows' => [], 'summary' => []];
        }
        return $this->summarize($head['scope']['products'], $sales, $assessments);
    }

    /**
     * Count current candidates and retained assessments independently of multi-line orders.
     */
    public function summarize(array $products, array $sales, array $assessments): array
    {
        $products = array_column($products, null, 'product_id');
        $rows = [];
        $orders = [];
        $summary = [
            'candidates' => count($sales),
            'candidate_orders' => 0,
            'unreviewed' => 0,
            'affected' => 0,
            'excluded' => 0,
            'affected_orders' => 0,
            'detached' => 0,
            'open_remedies' => 0,
        ];
        $candidateOrders = array_unique(array_map('intval', array_column($sales, 'order_id')));
        foreach ($sales + $assessments as $id => $row) {
            $assessment = $assessments[$id] ?? null;
            $isCurrent = isset($sales[$id]);
            $rows[$id] = [
                'sales' => $isCurrent ? $row : null,
                'assessment' => $assessment,
                'lots' => $products[$row['product_id']]['lots'] ?? [],
            ];
            if (!$isCurrent) {
                $summary['detached']++;
            }
            if (!$assessment) {
                $summary['unreviewed']++;
                continue;
            }
            if ($assessment['decision'] === 'affected') {
                $summary['affected']++;
                $orders[(int)$assessment['order_id']] = true;
                if (!in_array($assessment['remedy'], ['completed', 'withdrawn'], true)) {
                    $summary['open_remedies']++;
                }
            } else {
                $summary['excluded']++;
            }
        }
        ksort($rows, SORT_NUMERIC);
        $summary['candidate_orders'] = count($candidateOrders);
        $summary['affected_orders'] = count($orders);
        return ['overflow' => false, 'rows' => $rows, 'summary' => $summary];
    }
}
