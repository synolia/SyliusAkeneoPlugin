<?php

declare(strict_types=1);

namespace Synolia\SyliusAkeneoPlugin\Command;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Synolia\SyliusAkeneoPlugin\Exceptions\Command\CommandLockedException;
use Synolia\SyliusAkeneoPlugin\Factory\PayloadFactoryInterface;
use Synolia\SyliusAkeneoPlugin\Factory\ProductPipelineFactory;
use Synolia\SyliusAkeneoPlugin\Payload\Product\ProductPayload;

#[AsCommand(
    name: 'akeneo:import:products',
    description: 'Import Products from Akeneo PIM.',
)]
final class ImportProductsCommand extends AbstractImportCommand
{
    use LockableTrait;

    public function __construct(
        protected LoggerInterface $akeneoLogger,
        protected PayloadFactoryInterface $payloadFactory,
        private ProductPipelineFactory $pipelineFactory,
    ) {
        parent::__construct($akeneoLogger, $payloadFactory, $pipelineFactory);
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addOption(
            'disable-removed-variants',
            null,
            InputOption::VALUE_NONE,
            'Disable the product variants of product models which no longer exist in Akeneo',
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->preExecute();
            $payload = $this->payloadFactory->createFromCommand(ProductPayload::class, $input, $output);

            if ($payload instanceof ProductPayload) {
                $payload->setDisableRemovedVariants((bool) $input->getOption('disable-removed-variants'));
            }

            $this->pipeline->process($payload);

            $this->postExecute();
        } catch (CommandLockedException $commandLockedException) {
            $this->akeneoLogger->info($commandLockedException->getMessage());

            return Command::SUCCESS;
        }

        return Command::SUCCESS;
    }
}
