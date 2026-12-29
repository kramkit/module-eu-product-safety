<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Console;

use KramKit\EuProductSafety\Model\Monitor\Export;
use KramKit\EuProductSafety\Model\Monitor\Reports;
use KramKit\EuProductSafety\Model\Monitor\Runner;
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

class Monitor extends Command
{
    public function __construct(
        private readonly State $state,
        private readonly StoreRepositoryInterface $stores,
        private readonly Runner $runner,
        private readonly Reports $reports,
        private readonly Export $export,
        private readonly Json $json
    ) {
        parent::__construct();
    }

    /** Configure the persistent audit command separately from the read-only JSON audit. */
    protected function configure(): void
    {
        $this->setName('kramkit:safety:monitor')
            ->setDescription('Run, compare and export saved safety audits for one store view.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code')
            ->addArgument('operation', InputArgument::REQUIRED, 'start, resume, status, stop or csv')
            ->addArgument('run', InputArgument::OPTIONAL, 'Audit ID required for resume, stop and csv')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Keep processing pages until the run ends')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'Exit 3 for new or open findings')
            ->addOption('filter', null, InputOption::VALUE_REQUIRED, 'CSV result group', 'open')
            ->addOption('issue', null, InputOption::VALUE_REQUIRED, 'CSV issue code')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Exact observed SKU for CSV');
    }

    /** Return nonzero on invalid requests or any interrupted CSV stream. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $this->state->emulateAreaCode(Area::AREA_ADMINHTML, fn () => $this->process($input, $output));
        } catch (LocalizedException $e) {
            $error = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface
                ? $output->getErrorOutput() : $output;
            $error->writeln($this->json->serialize(['error' => $e->getMessage()]), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
    }

    /** Never infer the target of a destructive action from the most recent run. */
    private function process(InputInterface $input, OutputInterface $output): int
    {
        $id = (int)$this->stores->get((string)$input->getArgument('store'))->getId();
        $action = $input->getArgument('operation');
        $gate = $input->getOption('fail-on');
        if ($gate !== null && (!in_array($gate, ['new', 'open'], true)
            || ($action !== 'status' && (!in_array($action, ['start', 'resume'], true) || !$input->getOption('all'))))
        ) {
            throw new LocalizedException(__('Use --fail-on=new or --fail-on=open with status, start --all or resume --all.'));
        }
        $value = $input->getArgument('run');
        $runId = (int)$value;
        if (!$id || !in_array($action, ['start', 'resume', 'stop', 'status', 'csv'], true)
            || ($value !== null && ($action === 'start' || $runId < 1 || (string)$runId !== $value))
            || (!$runId && !in_array($action, ['start', 'status'], true))
        ) {
            throw new LocalizedException(__('Check the store, operation and audit ID.'));
        }
        if ($action === 'csv') {
            $filters = array_intersect_key($input->getOptions(), array_flip(['filter', 'sku', 'issue']));
            foreach ($this->export->chunks($id, $runId, $filters) as $chunk) {
                $output->write($chunk, false, OutputInterface::OUTPUT_RAW);
            }
            return self::SUCCESS;
        }
        if ($action === 'status') {
            $run = $runId ? $this->reports->get($id, $runId)
                : ($this->reports->latest($id, true) ?? $this->reports->latest($id));
        } elseif ($action === 'stop') {
            $run = $this->runner->stop($id, $runId);
        } else {
            if ($action === 'start') {
                $runId = (int)$this->runner->start($id, 'cli')['run_id'];
            }
            do {
                $run = $this->runner->advance($id, $runId);
            } while ($run['active_store'] && $input->getOption('all'));
        }
        if ($run) {
            unset($run['digest_authorization']);
        }
        if ($gate !== null) {
            $decision = match (true) {
                !$run || $run['phase'] !== 'done' => 'incomplete',
                $gate === 'new' && !$run['baseline_id'] => 'no_baseline',
                $run['summary'][$gate] > 0 => 'findings',
                default => 'pass',
            };
            $output->writeln($this->json->serialize([
                'run' => $run, 'fail_on' => $gate, 'decision' => $decision,
            ]), OutputInterface::OUTPUT_RAW);
            return match ($decision) {
                'pass' => self::SUCCESS,
                'findings' => 3,
                default => 4,
            };
        }
        $output->writeln($this->json->serialize(['run' => $run]), OutputInterface::OUTPUT_RAW);
        return $run && in_array($action, ['start', 'resume'], true)
            && in_array($run['phase'], ['stopped', 'stale'], true) ? self::FAILURE : self::SUCCESS;
    }
}
