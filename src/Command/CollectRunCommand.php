<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Command;

use Fullmetrix\SyliusPlugin\Service\CollectRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'fullmetrix:collect:run', description: 'Send the store data requested by Fullmetrix.')]
final class CollectRunCommand extends Command
{
    public function __construct(private readonly CollectRunner $runner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Ask Fullmetrix now, even before the next planned time.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $outcome = $this->runner->run('cli', CollectRunner::CLI_BUDGET_MS, true === $input->getOption('force'));
        } catch (\Throwable $e) {
            $outcome = 'error ' . (new \ReflectionClass($e))->getShortName();
        }
        $output->writeln($outcome, OutputInterface::VERBOSITY_VERBOSE);

        return Command::SUCCESS;
    }
}
