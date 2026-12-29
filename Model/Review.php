<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Library\References;

class Review
{
    /**
     * @param Scope $scope
     * @param Catalog $catalog
     * @param Records $records
     * @param ProfileInput $input
     * @param Markets $markets
     * @param Library $library
     * @param Offer $offer
     */
    public function __construct(
        private readonly Scope $scope,
        private readonly Catalog $catalog,
        private readonly Records $records,
        private readonly ProfileInput $input,
        private readonly Markets $markets,
        private readonly Library $library,
        private readonly Offer $offer
    ) {
    }

    /**
     * Associate draft fields with the exact catalog rows and store locale being reviewed.
     *
     * @param int $storeId
     * @param array $raw
     */
    public function capture(int $storeId, array $raw): array
    {
        $this->scope->store($storeId);
        $fields = $this->input->normalize($raw);
        foreach (['manufacturer', 'responsible'] as $role) {
            $ref = References::contactId($fields[$role . '_ref']);
            if ($ref !== '') {
                $contact = $this->library->contact($ref, $role);
                foreach (['name', 'address', 'country', 'email'] as $key) {
                    $fields[$role . '_' . $key] = (string)($contact[$key] ?? '');
                }
            }
        }
        $fields['document_refs'] = implode(',', References::documentIds($fields['document_refs']));
        try {
            $items = $this->input->items($fields['items']);
        } catch (\InvalidArgumentException) {
            // Preserve malformed drafts so the editor can see and correct the exact input.
            $items = [];
        }
        $products = $this->catalog->resolve($storeId, $items);
        return [
            'sources' => $this->sources((int)$fields['source_store'], $products),
            'policy' => $this->scope->policy($storeId),
            'locale' => $this->scope->locale($storeId),
            'fields' => $fields,
            'products' => $products,
        ];
    }

    /**
     * Recheck saved evidence, detect conflicting claims and calculate the proposed changes.
     *
     * @param array $head
     * @param array $snapshot
     */
    public function inspect(array $head, array $snapshot): array
    {
        $storeId = (int)$head['store_id'];
        $id = (int)$head['profile_id'];
        $fields = $this->input->normalize($snapshot['fields']);
        $issues = $this->input->issues($fields, array_column($this->scope->countries(), 'value'));
        $current = $this->capture($storeId, $fields);
        if ($current['locale'] !== $snapshot['locale'] || $current['products'] !== $snapshot['products']) {
            $issues[] = (string)__('The catalog or store locale changed. Verify the products and save a new draft.');
        }
        foreach (['manufacturer', 'responsible'] as $role) {
            if ($fields[$role . '_ref'] !== '' && $current['fields'][$role . '_name'] === '') {
                $issues[] = (string)__('Select an available contact with the correct role.');
            }
        }
        if ($current['fields'] !== $fields) {
            $issues[] = (string)__('The library information changed. Check the contact and save the draft again.');
        }
        $issues = array_merge(
            $issues,
            $this->library->documentIssues($fields['document_refs'], $storeId, $current['locale'])
        );
        foreach ($this->markets->gaps($current['policy'], $fields['languages']) as $code) {
            $issues[] = (string)__('Review destination language coverage (%1).', $code);
        }
        if (($snapshot['policy'] ?? '') !== $current['policy']) {
            $issues[] = (string)__('Destination requirements changed. Review the languages and save the draft again.');
        }
        if ($fields['source_store'] !== '') {
            if ((int)$fields['source_store'] === $storeId || in_array('', $current['sources'], true)) {
                $issues[] = (string)__('Use another store with an original published warning for every selected SKU.');
            } elseif (($snapshot['sources'] ?? []) !== $current['sources']) {
                $issues[] = (string)__('Source warnings changed. Review the translation and save a new draft.');
            }
        }
        if (!$this->scope->store($storeId)->getIsActive()) {
            $issues[] = (string)__('This store view is inactive.');
        }
        $existing = $this->records->offers($storeId, array_column($current['products'], 'id'));
        $offers = [];
        foreach ($current['products'] as $product) {
            $errors = $this->offer->productIssues($product);
            foreach ($errors as $code) {
                $issues[] = (string)__('%1 — %2', $product['sku'], $this->offer->message($code));
            }
            $other = (int)($existing[$product['id']]['profile_id'] ?? 0);
            if ($other && $other !== $id) {
                $issues[] = (string)__('%1 is already published by profile #%2.', $product['sku'], $other);
            }
            if (!$errors) {
                $offers[$product['id']] = $this->offer->project($snapshot, $product);
            }
        }
        $live = (int)$head['live_revision'];
        $previous = $live ? $this->records->revision($id, $live)['snapshot']['products'] : [];
        $removed = array_filter($previous, static fn ($row) => !isset($offers[$row['id']]));
        $impact = ['added' => [], 'changed' => [], 'unchanged' => [], 'removed' => array_column($removed, 'sku')];
        foreach ($offers as $productId => $proposed) {
            $old = $existing[$productId]['content'] ?? null;
            $group = !$old ? 'added' : ($old === $proposed ? 'unchanged' : 'changed');
            $impact[$group][] = $proposed['sku'];
        }
        return ['issues' => $issues, 'offers' => $offers, 'impact' => $impact];
    }

    /**
     * Read the warning language source for a batch without substituting source text in another store.
     *
     * @param int $source
     * @param array $products
     */
    public function sources(int $source, array $products): array
    {
        if (!$source || !$products) {
            return [];
        }
        $rows = $this->records->offers($source, array_column($products, 'id'));
        $locale = $rows ? $this->scope->locale($source) : '';
        $digests = [];
        foreach ($products as $product) {
            $id = $product['id'];
            $digests[$id] = $this->markets->fingerprint($rows[$id]['content'] ?? null, $product['sku'], $locale);
        }
        return $digests;
    }
}
