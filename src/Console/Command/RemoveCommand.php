<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Console\Command;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\SymfonyOutputWriter;
use PHPForge\Scaffold\Services\RemoveService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};

/**
 * Removes a provider from the project: takes it out of `extra.scaffold.allowed-packages` and syncs, so its files change
 * owner or become orphans.
 */
#[AsCommand(
    name: 'remove',
    description: 'Removes a provider from allowed-packages and syncs; its files change owner or become orphans.',
)]
final class RemoveCommand extends AbstractScaffoldCommand
{
    /**
     * Declares the `package` argument and the `--yes` option.
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                'package',
                InputArgument::REQUIRED,
                'Composer package name of an allowed provider.',
            )
            ->addOption(
                'yes',
                null,
                InputOption::VALUE_NONE,
                'Write composer.json and sync; without it the command only shows the plan.',
            );
    }

    /**
     * Removes the given provider, or shows the plan without `--yes`.
     *
     * @param InputInterface $input Input with the `package` argument and the `--yes` option.
     * @param SymfonyOutputWriter $out Output sink that receives the plan, the sync report and the error messages.
     * @param string $projectRoot Absolute path of the project root.
     *
     * @return int Exit code of {@see RemoveService::run()}.
     */
    protected function handle(InputInterface $input, SymfonyOutputWriter $out, string $projectRoot): int
    {
        /** @var string $package */
        $package = $input->getArgument('package');

        return (new RemoveService())->run(
            ProjectContext::create($projectRoot),
            $out,
            $package,
            (bool) $input->getOption('yes'),
            $out->isDecorated(),
        );
    }
}
