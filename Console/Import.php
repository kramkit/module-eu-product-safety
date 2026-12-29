<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Console;

use KramKit\EuProductSafety\Model\Import\Import as ImportService;
use KramKit\EuProductSafety\Model\Import\Jobs;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\StoreRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Import extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly StoreRepositoryInterface $stores,
        private readonly ImportService $import,
        private readonly Jobs $jobs,
        private readonly Json $json
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:safety:import')
            ->setDescription('Create, preview and stage resumable product safety draft imports.')
            ->addArgument('operation', InputArgument::REQUIRED, 'create, preview, stage, retry, status or issues')
            ->addArgument('job', InputArgument::OPTIONAL, 'Import job ID')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Active admin user ID for write operations')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Target store view code for a new job')
            ->addOption('csv', null, InputOption::VALUE_REQUIRED, 'Input CSV path for a new job')
            ->addOption('sku-column', null, InputOption::VALUE_REQUIRED, 'SKU column header', 'sku')
            ->addOption('identifier-column', null, InputOption::VALUE_REQUIRED, 'Identifier column header', 'identifier')
            ->addOption('template', null, InputOption::VALUE_REQUIRED, 'Template profile ID for a new job')
            ->addOption('catalog-attribute', null, InputOption::VALUE_REQUIRED, 'Public ID text attribute instead of CSV')
            ->addOption('sku-prefix', null, InputOption::VALUE_REQUIRED, 'Exact catalog SKU prefix')
            ->addOption('preserve-published', null, InputOption::VALUE_NONE, 'Keep published assignments out of drafts')
            ->addOption('rules', null, InputOption::VALUE_REQUIRED, 'Rule JSON file path for a new job')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Repeat preview or staging steps until the phase ends');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $this->state->emulateAreaCode(Area::AREA_ADMINHTML, fn (): int => $this->runOperation($input, $output));
        } catch (LocalizedException $error) {
            $output->writeln($this->json->serialize(['error' => $error->getMessage()]), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
    }

    private function runOperation(InputInterface $input, OutputInterface $output): int
    {
        $operation = $input->getArgument('operation');
        if (!in_array($operation, ['create', 'preview', 'stage', 'retry', 'status', 'issues'], true)) {
            throw new LocalizedException(__('Choose create, preview, stage, retry, status or issues.'));
        }
        if ($operation === 'create') {
            if ($input->getArgument('job') !== null) {
                throw new LocalizedException(__('Omit the job ID when creating an import.'));
            }
            $id = $this->createJob($input);
        } else {
            $id = $this->positiveId($input->getArgument('job'), 'job');
        }
        if ($operation === 'issues') {
            $this->jobs->job($id);
            $stream = fopen('php://temp', 'w+b');
            try {
                $this->jobs->writeIssues($id, $stream);
                rewind($stream);
                $output->write(stream_get_contents($stream), false, OutputInterface::OUTPUT_RAW);
            } finally {
                fclose($stream);
            }
            return self::SUCCESS;
        }
        if (in_array($operation, ['preview', 'stage'], true)) {
            $actor = $this->positiveId($input->getOption('actor'), 'actor');
            $stage = $operation === 'stage';
            $active = $stage ? ['verifying', 'staging'] : ['preview'];
            do {
                $job = $this->import->process($id, $actor, $stage);
            } while ($input->getOption('all') && in_array($job['status'], $active, true));
        } elseif ($operation === 'retry') {
            $job = $this->import->retry($id, $this->positiveId($input->getOption('actor'), 'actor'));
        } else {
            $job = $this->jobs->job($id) + $this->jobs->totals($id);
        }
        unset($job['fingerprint']);
        $output->writeln($this->json->serialize($job), OutputInterface::OUTPUT_RAW);
        return $job['status'] === 'blocked' ? self::FAILURE : self::SUCCESS;
    }

    private function createJob(InputInterface $input): int
    {
        $attribute = (string)$input->getOption('catalog-attribute');
        $prefix = (string)$input->getOption('sku-prefix');
        if (!$input->getOption('store') || ((bool)$input->getOption('csv') === ($attribute !== ''))
            || ($attribute === '' && $prefix !== '')
        ) {
            throw new LocalizedException(__('Supply a store and either a CSV path or a public ID attribute.'));
        }
        $actor = $this->positiveId($input->getOption('actor'), 'actor');
        $template = $input->getOption('template');
        $rulePath = $input->getOption('rules');
        if ($template !== null && $rulePath !== null) {
            throw new LocalizedException(__('Choose either a template or an assignment rule file.'));
        }
        $rules = '';
        if ($rulePath !== null) {
            if (str_contains($rulePath, '://') || !is_file($rulePath) || !is_readable($rulePath)) {
                throw new LocalizedException(__('Choose a readable local JSON rule file.'));
            }
            $rules = file_get_contents($rulePath, false, null, 0, 65537);
            if ($rules === false || $rules === '') {
                throw new LocalizedException(__('The JSON rule file is empty or unavailable.'));
            }
        }
        $store = $this->stores->get((string)$input->getOption('store'));
        return $this->import->create(
            $actor,
            (int)$store->getId(),
            (string)$input->getOption('csv'),
            (string)$input->getOption('sku-column'),
            (string)$input->getOption('identifier-column'),
            $template === null ? 0 : $this->positiveId($template, 'template'),
            $rules,
            (bool)$input->getOption('preserve-published'),
            $attribute,
            $prefix
        );
    }

    private function positiveId(mixed $value, string $name): int
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value) || (int)$value > 4294967295) {
            throw new LocalizedException(__('Supply a valid numeric value for %1.', $name));
        }
        return (int)$value;
    }
}
