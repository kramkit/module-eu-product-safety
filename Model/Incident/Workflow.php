<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Incident;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;

class Workflow
{
    public function __construct(
        private readonly Records $records,
        private readonly Input $input,
        private readonly Impact $impact,
        private readonly ProductRepositoryInterface $products,
        private readonly StoreManagerInterface $stores,
        private readonly Json $json
    ) {
    }

    public function apply(string $action, int $id, int $expected, int $actor, array $fields): int
    {
        $this->input->id($actor);
        $db = $this->records->db();
        $db->beginTransaction();
        try {
            if ($action === 'create' && $id === 0 && $expected === 0) {
                $data = $this->scope($fields);
                $id = $this->records->create($data + [
                    'mode' => $this->input->choice($fields['mode'] ?? null, ['drill', 'incident']),
                ]);
                $this->records->record($id, 1, $actor, $action, $this->scopeDigest($data));
            } else {
                $head = $this->records->head($id, true);
                if ((int)$head['revision'] !== $expected) {
                    throw new LocalizedException(__('Case changed. Review the latest revision before continuing.'));
                }
                $this->change($head, $action, $actor, $fields);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return $id;
    }

    private function change(array $head, string $action, int $actor, array $fields): void
    {
        $id = (int)$head['case_id'];
        $closed = $head['status'] === 'closed';
        if ($closed !== in_array($action, ['reopen', 'purge'], true)) {
            throw new LocalizedException(__('Check whether this decision requires an open or closed case.'));
        }
        if ($action === 'purge') {
            $this->input->confirm($fields['confirm'] ?? null);
            $this->records->delete($id);
            return;
        }
        $revision = (int)$head['revision'] + 1;
        $detail = match ($action) {
            'scope' => $this->saveScope($id, $fields),
            'evidence' => $this->addEvidence($id, $fields),
            'assess' => $this->assess($head, $fields),
            'clear_assessment' => $this->clearAssessment($id, $fields),
            'remedy' => $this->trackRemedy($id, $fields),
            'notice' => $this->saveNotice($head, $actor, $fields),
            'approve' => $this->approveNotice($head, $revision, $fields),
            'revoke' => $this->revokeNotice($head, $fields),
            'close' => $this->close($head, $fields),
            'reopen' => $this->reopen($id, $fields),
            default => throw new LocalizedException(__('Choose a valid case action.')),
        };
        $this->records->update($id, ['revision' => $revision]);
        $this->records->record($id, $revision, $actor, $action, $detail);
    }

    private function scope(array $fields): array
    {
        $storeId = $this->input->id($fields['store_id'] ?? null);
        $from = $this->input->date($fields['from_date'] ?? null);
        $to = $this->input->date($fields['to_date'] ?? null);
        if ($from > $to || !$this->stores->getStore($storeId)->getId()) {
            throw new LocalizedException(__('Select a store view and a valid UTC order date range.'));
        }
        $scope = $this->input->products($fields['products'] ?? null);
        $ids = [];
        foreach ($scope as &$product) {
            try {
                $catalogProduct = $this->products->get($product['sku'], false, 0);
            } catch (NoSuchEntityException $error) {
                throw new LocalizedException(__('A SKU in the case scope could not be found.'));
            }
            $productId = (int)$catalogProduct->getId();
            if ($catalogProduct->getSku() !== $product['sku'] || isset($ids[$productId])) {
                throw new LocalizedException(__('Enter each catalog SKU once, using the exact capitalization.'));
            }
            $ids[$productId] = true;
            $product['product_id'] = $productId;
        }
        return [
            'title' => $this->input->text($fields['title'] ?? null, 120),
            'store_id' => $storeId,
            'from_date' => $from,
            'to_date' => $to,
            'scope' => $this->json->serialize([
                'products' => $scope,
                'locales' => $this->input->locales($fields['locales'] ?? null),
            ]),
        ];
    }

    private function scopeDigest(array $data): string
    {
        return sprintf(
            'Store %d | %s to %s | SHA-256 %s',
            $data['store_id'],
            $data['from_date'],
            $data['to_date'],
            hash('sha256', $data['scope'])
        );
    }

    private function saveScope(int $id, array $fields): string
    {
        if ($this->records->assessments($id) || $this->records->notices($id)) {
            throw new LocalizedException(__('Case scope is fixed once an assessment or notice exists.'));
        }
        $data = $this->scope($fields);
        $this->records->update($id, $data);
        return $this->scopeDigest($data);
    }

    private function addEvidence(int $id, array $fields): string
    {
        $kind = $this->input->choice($fields['kind'] ?? null, Input::EVIDENCE_KINDS);
        $reference = $this->input->reference($fields['reference'] ?? null);
        foreach ($this->records->evidence($id) as $row) {
            if ($row['kind'] === $kind && mb_strtolower($row['reference']) === mb_strtolower($reference)) {
                throw new LocalizedException(__('This case already has that evidence reference.'));
            }
        }
        return sprintf('Evidence %d | %s', $this->records->addEvidence($id, $kind, $reference), $kind);
    }

    private function evidenceId(int $id, mixed $value, array $kinds): int
    {
        $evidence = $this->input->id($value);
        $data = $this->records->evidence($id);
        if (!isset($data[$evidence]) || !in_array($data[$evidence]['kind'], $kinds, true)) {
            throw new LocalizedException(__('Choose evidence of the required type from this case.'));
        }
        return $evidence;
    }

    private function assess(array $head, array $fields): string
    {
        $id = (int)$head['case_id'];
        $itemId = $this->input->id($fields['item_id'] ?? null);
        $result = $this->impact->inspect($head);
        $item = $result['rows'][$itemId] ?? null;
        if (!$item || !$item['sales']) {
            throw new LocalizedException(__('The item must be present in the current order preview.'));
        }
        $previous = $item['assessment'];
        if ($previous && $previous['remedy'] !== 'none') {
            throw new LocalizedException(__('Resolve the remedy record before changing the item assessment.'));
        }
        $sales = $item['sales'];
        $kind = $item['lots'] ? ['traceability'] : ['traceability', 'safety_assessment'];
        $evidence = $this->evidenceId($id, $fields['evidence_id'] ?? null, $kind);
        $decision = $this->input->choice($fields['decision'] ?? null, ['affected', 'excluded']);
        $lots = [];
        $quantity = 0;
        if ($decision === 'affected') {
            $lots = $this->input->lots($fields['lots'] ?? '', (bool)$item['lots']);
            $quantity = $this->input->quantity($fields['affected_qty'] ?? null);
            if (array_diff($lots, $item['lots']) || $quantity <= 0 || $quantity > $this->input->quantity($sales['qty_ordered'])) {
                throw new LocalizedException(__('Use lot codes in scope and an affected quantity within the ordered quantity.'));
            }
        }
        $assessment = [
            'order_id' => (int)$sales['order_id'],
            'product_id' => (int)$sales['product_id'],
            'sku' => (string)$sales['sku'],
            'evidence_id' => $evidence,
            'decision' => $decision,
            'affected_qty' => $this->input->decimal($quantity),
            'lots' => $this->json->serialize($lots),
        ];
        $this->records->saveAssessment($id, $itemId, $assessment);
        return sprintf(
            'Item %d | %s | Qty %s | Evidence %d | SHA-256 %s',
            $itemId,
            $decision,
            $assessment['affected_qty'],
            $evidence,
            hash('sha256', $assessment['lots'])
        );
    }

    private function clearAssessment(int $id, array $fields): string
    {
        $this->input->confirm($fields['confirm'] ?? null);
        $itemId = $this->input->id($fields['item_id'] ?? null);
        $item = $this->records->assessments($id)[$itemId] ?? null;
        if (!$item || $item['remedy'] !== 'none') {
            throw new LocalizedException(__('Choose a reviewed item with no open remedy record.'));
        }
        $this->records->clearAssessment($id, $itemId);
        return sprintf('Item %d | Previous evidence %d', $itemId, $item['evidence_id']);
    }

    private function trackRemedy(int $id, array $fields): string
    {
        $itemId = $this->input->id($fields['item_id'] ?? null);
        $item = $this->records->assessments($id)[$itemId] ?? null;
        if (!$item || $item['decision'] !== 'affected') {
            throw new LocalizedException(__('Track a remedy against a confirmed affected item.'));
        }
        $state = $this->input->choice($fields['remedy'] ?? null, [...Input::REMEDY_STATES, 'none']);
        $type = $state === 'none' ? 'none' : $this->input->choice($fields['remedy_type'] ?? null, Input::REMEDIES);
        $evidence = $this->evidenceId($id, $fields['remedy_evidence_id'] ?? null, ['remedy']);
        $this->input->confirm($fields['confirm'] ?? null);
        $this->records->saveRemedy($id, $itemId, [
            'remedy' => $state,
            'remedy_type' => $type,
            'remedy_evidence_id' => $evidence,
        ]);
        return sprintf(
            'Item %d | %s/%s to %s/%s | Evidence %d',
            $itemId,
            $item['remedy_type'],
            $item['remedy'],
            $type,
            $state,
            $evidence
        );
    }

    private function locale(array $head, array $fields): string
    {
        return $this->input->choice($fields['locale'] ?? null, $head['scope']['locales']);
    }

    private function saveNotice(array $head, int $actor, array $fields): string
    {
        $id = (int)$head['case_id'];
        $locale = $this->locale($head, $fields);
        $previous = $this->records->notices($id)[$locale] ?? null;
        if ($previous && $previous['approval_revision']) {
            throw new LocalizedException(__('Revoke the current approval before saving a revised notice.'));
        }
        $evidence = $this->evidenceId($id, $fields['image_evidence_id'] ?? null, ['product_image']);
        $notice = $this->json->serialize($this->input->notice($fields));
        $this->records->saveNotice($id, $locale, [
            'author_id' => $actor,
            'approval_revision' => null,
            'image_evidence_id' => $evidence,
            'content' => $notice,
        ]);
        return sprintf('%s | Image evidence %d | SHA-256 %s', $locale, $evidence, hash('sha256', $notice));
    }

    private function approveNotice(array $head, int $revision, array $fields): string
    {
        $id = (int)$head['case_id'];
        $locale = $this->locale($head, $fields);
        $this->input->confirm($fields['confirm'] ?? null);
        $notice = $this->records->notices($id)[$locale] ?? null;
        if (!$notice || $notice['approval_revision']) {
            throw new LocalizedException(__('Save a notice draft before approving its localized text.'));
        }
        $this->input->reviewNotice($locale, $notice['content']);
        $this->evidenceId($id, $notice['image_evidence_id'], ['product_image']);
        $this->records->setApproval($id, $locale, $revision);
        return sprintf(
            '%s | Image evidence %d | SHA-256 %s',
            $locale,
            $notice['image_evidence_id'],
            hash('sha256', $this->json->serialize($notice['content']))
        );
    }

    private function revokeNotice(array $head, array $fields): string
    {
        $id = (int)$head['case_id'];
        $locale = $this->locale($head, $fields);
        $this->input->confirm($fields['confirm'] ?? null);
        $notice = $this->records->notices($id)[$locale] ?? null;
        if (!$notice || !$notice['approval_revision']) {
            throw new LocalizedException(__('Choose an approved notice to return to draft.'));
        }
        $this->records->setApproval($id, $locale, null);
        return sprintf('%s | Previous approval revision %d', $locale, $notice['approval_revision']);
    }

    private function close(array $head, array $fields): string
    {
        $this->input->confirm($fields['confirm'] ?? null);
        $id = (int)$head['case_id'];
        $impact = $this->impact->inspect($head);
        if ($impact['overflow'] || $impact['summary']['unreviewed'] || $impact['summary']['open_remedies']) {
            throw new LocalizedException(__('Review the order preview and resolve the affected item remedies before closing.'));
        }
        $notices = $this->records->notices($id);
        foreach ($head['scope']['locales'] as $locale) {
            if (empty($notices[$locale]['approval_revision'])) {
                throw new LocalizedException(__('Approve each required notice locale before closing.'));
            }
        }
        $this->records->update($id, ['status' => 'closed']);
        return sprintf('Affected orders %d | Affected items %d', $impact['summary']['affected_orders'], $impact['summary']['affected']);
    }

    private function reopen(int $id, array $fields): string
    {
        $this->input->confirm($fields['confirm'] ?? null);
        $this->records->update($id, ['status' => 'open']);
        return '';
    }
}
