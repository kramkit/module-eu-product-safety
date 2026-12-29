<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block\Adminhtml;

use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Monitor\Reports;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;

class Monitor extends Template
{
    public function __construct(
        Context $context,
        private readonly Reports $reports,
        private readonly Scope $scope,
        private readonly Coverage $coverage,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** Load a single store and one page of saved results. No live catalog scan on GET. */
    public function results(): array
    {
        $request = $this->getRequest();
        $stores = [];
        foreach ($this->scope->stores() as $store) {
            $stores[(int)$store->getId()] = $store->getName() . ' · ' . $store->getCode();
        }
        $id = (int)$request->getParam('store_id');
        $id = isset($stores[$id]) ? $id : (int)array_key_first($stores);
        $history = $this->reports->recent($id);
        $active = $this->reports->latest($id, true);
        $selected = (int)$request->getParam('run_id');
        $run = $active ?? $this->reports->latest($id) ?? ($history[0] ?? null);
        $notice = null;
        if ($selected > 0) {
            try {
                $run = $this->reports->get($id, $selected);
            } catch (LocalizedException $e) {
                $notice = $e->getMessage();
                $run = null;
            }
        }
        $labels = [
            'open' => __('Needs review'), 'new' => __('New'), 'changed' => __('Changed'),
            'fixed' => __('Fixed'), 'excluded' => __('Excluded'), 'deferred' => __('Newly excluded'),
            'left' => __('Left scope'), 'restored' => __('Clear after exclusion'),
            'unchanged' => __('Unchanged'), 'initial' => __('First observation'), 'all' => __('All saved rows'),
        ];
        $reasons = $run['summary']['reasons'] ?? [];
        arsort($reasons);
        $filter = $request->getParam('filter');
        $issue = $request->getParam('issue');
        $sku = $request->getParam('sku');
        $filters = [
            'filter' => is_string($filter) && isset($labels[$filter]) ? $filter : 'open',
            'issue' => is_string($issue) && isset($reasons[$issue]) ? $issue : '',
            'sku' => is_string($sku) ? mb_substr($sku, 0, 64) : '',
        ];
        $cursor = max(0, (int)$request->getParam('cursor'));
        $rows = $run && $run['phase'] === 'done'
            ? $this->reports->rows((int)$run['run_id'], $filters, $cursor, 51) : [];
        $next = count($rows) > 50 ? (int)$rows[49]['product_id'] : 0;
        $rows = array_slice($rows, 0, 50);
        $interval = $this->scope->interval($id);
        $canRun = $this->_authorization->isAllowed('KramKit_EuProductSafety::audits');
        $canExport = $this->_authorization->isAllowed('KramKit_EuProductSafety::export');
        $enabled = $id && $this->scope->store($id)->getIsActive();
        return compact(
            'stores', 'id', 'history', 'active', 'run', 'notice', 'labels', 'reasons', 'filters', 'rows',
            'cursor', 'next', 'interval', 'canRun', 'canExport', 'enabled'
        );
    }

    /** Resolve the status of a checkpoint for both the current view and its history. */
    public function phase(string $phase): string
    {
        return (string)match ($phase) {
            'done' => __('Complete'),
            'scan' => __('Scanning products'),
            'diff' => __('Checking departures'),
            'stale' => __('Settings changed'),
            'stopped' => __('Stopped'),
            default => __('Unavailable'),
        };
    }

    /** Display the same explanations used by the live queue. */
    public function explain(?string $codes): string
    {
        return $codes ? implode(' · ', array_map([$this->coverage, 'message'], explode(',', $codes))) : '—';
    }

    /** Expose delivery progress without the recipient, transport details or authorization record. */
    public function digest(array $run): string
    {
        return (string)match ($run['digest_status'] ?? null) {
            'pending' => $run['digest_reason'] === 'preparation_failed'
                ? __('Email preparation failed. Retry scheduled after %1 UTC.', $run['digest_due_at'])
                : __('Comparison email queued.'),
            'dispatching' => __('Comparison email handoff in progress.'),
            'sent' => __('Magento accepted the comparison email at %1 UTC.', $run['digest_updated_at']),
            'failed' => __('Email preparation stopped after %1 attempts. Check mail settings.', $run['digest_attempts']),
            'uncertain' => __('Email handoff unconfirmed. Check mail logs before sending another summary.'),
            'cancelled' => $run['digest_reason'] === 'store_inactive'
                ? __('Email cancelled because the store is inactive.')
                : __('Email cancelled because the delivery settings changed.'),
            default => '',
        };
    }
}
