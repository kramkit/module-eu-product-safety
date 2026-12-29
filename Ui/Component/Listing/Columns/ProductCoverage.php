<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Ui\Component\Listing\Columns;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

class ProductCoverage extends Column
{
    private const RESOURCE = 'KramKit_EuProductSafety::view';

    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param AuthorizationInterface $access
     * @param Scope $scope
     * @param Catalog $catalog
     * @param Coverage $coverage
     * @param array $components
     * @param array $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly AuthorizationInterface $access,
        private readonly Scope $scope,
        private readonly Catalog $catalog,
        private readonly Coverage $coverage,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritdoc
     */
    public function prepare(): void
    {
        if (!$this->access->isAllowed(self::RESOURCE)) {
            $this->setData('config', ['componentDisabled' => true] + $this->getConfiguration());
        }
        parent::prepare();
    }

    /**
     * @inheritdoc
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (empty($dataSource['data']['items']) || !$this->access->isAllowed(self::RESOURCE)) {
            return $dataSource;
        }

        $selected = $this->getContext()->getFilterParam('store_id');
        $storeId = is_int($selected) || is_string($selected)
            ? filter_var($selected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $column = $this->getName();
        $default = __('Select a store view');
        $rows = [];
        if ($storeId !== false) {
            try {
                $store = $this->scope->store($storeId);
            } catch (NoSuchEntityException) {
                $store = null;
            }
            if ($store) {
                $default = __('Inactive store view');
                if ($store->getIsActive()) {
                    $default = __('Outside this website');
                    $rows = $this->coverageRows($storeId, $dataSource['data']['items']);
                }
            }
        }

        foreach ($dataSource['data']['items'] as &$item) {
            $row = $rows[(int)$item['entity_id']] ?? null;
            $item[$column] = (string)($row ? $this->label($row) : $default);
        }
        return $dataSource;
    }

    /**
     * Resolve the visible grid page with the website constraints used by the coverage queue.
     *
     * @param int $storeId
     * @param array $items
     * @return array
     */
    private function coverageRows(int $storeId, array $items): array
    {
        $keys = [];
        foreach ($items as $item) {
            $keys[(int)$item['entity_id']] = ['sku' => (string)$item['sku']];
        }
        $products = $this->catalog->resolve($storeId, $keys);
        $products = array_filter(
            $products,
            static fn (array $product, int $id): bool => $product['id'] === $id,
            ARRAY_FILTER_USE_BOTH
        );
        return $products ? $this->coverage->page($storeId, $products) : [];
    }

    /**
     * Translate the summary rendered by Magento's text column.
     *
     * @param array $row
     * @return Phrase
     */
    private function label(array $row): Phrase
    {
        return match (true) {
            $row['excluded'] => __('Excluded from review'),
            in_array('panel_disabled', $row['issues'], true) => __('Display is off'),
            !$row['profile'] => __('No published profile'),
            (bool)$row['issues'] => __('Needs review (%1)', count($row['issues'])),
            default => __('No findings'),
        };
    }
}
