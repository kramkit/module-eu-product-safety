<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Console;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\StoreRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Audit extends Command
{
    /**
     * @param State $state
     * @param StoreRepositoryInterface $stores
     * @param Catalog $catalog
     * @param Scope $scope
     * @param Coverage $coverage
     * @param Json $json
     */
    public function __construct(
        private readonly State $state,
        private readonly StoreRepositoryInterface $stores,
        private readonly Catalog $catalog,
        private readonly Scope $scope,
        private readonly Coverage $coverage,
        private readonly Json $json
    ) {
        parent::__construct();
    }

    /**
     * Declare the read-only store audit and its output filters.
     */
    protected function configure(): void
    {
        $this->setName('kramkit:safety:audit')
            ->setDescription('Check published safety data for enabled, visible products. Outputs JSON lines.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Check one exact SKU')
            ->addOption('issues-only', null, InputOption::VALUE_NONE, 'Omit rows with no issues');
    }

    /**
     * Use the catalog administration area even when the command runs outside HTTP.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->state->emulateAreaCode(Area::AREA_ADMINHTML, function () use ($input, $output) {
            return $this->audit($input, $output);
        });
    }

    /**
     * Stream one JSON record per product and a final count for monitoring.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    private function audit(InputInterface $input, OutputInterface $output): int
    {
        try {
            $store = $this->stores->get((string)$input->getArgument('store'));
        } catch (NoSuchEntityException) {
            $store = null;
        }
        if (!$store || !$store->getId() || !$store->getIsActive()) {
            $output->writeln('{"error":"unknown_or_inactive_store"}');
            return self::INVALID;
        }
        $storeId = (int)$store->getId();
        $enabled = $this->scope->enabled($storeId);
        $locale = $this->scope->locale($storeId);
        $count = $issues = $excluded = 0;
        foreach ($this->catalog->pages($storeId, $input->getOption('sku')) as $products) {
            foreach ($this->coverage->page($storeId, $products) as $row) {
                $product = $row['product'];
                $codes = $row['issues'];
                ++$count;
                if ($row['excluded']) {
                    ++$excluded;
                    if ($input->getOption('issues-only')) {
                        continue;
                    }
                } elseif ($codes) {
                    ++$issues;
                } elseif ($input->getOption('issues-only')) {
                    continue;
                }
                $output->writeln($this->json->serialize([
                    'store' => $store->getCode(),
                    'sku' => $product['sku'],
                    'profile' => $row['profile'],
                    'excluded' => $row['excluded'],
                    'components' => $row['components'],
                    'revision' => $row['revision'],
                    'issues' => $codes,
                ]), OutputInterface::OUTPUT_RAW);
            }
        }
        $output->writeln($this->json->serialize([
            'store' => $store->getCode(),
            'locale' => $locale,
            'panel_enabled' => $enabled,
            'checked' => $count,
            'needs_review' => $issues,
            'excluded' => $excluded,
        ]), OutputInterface::OUTPUT_RAW);
        if (!$count) {
            return self::INVALID;
        }
        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
