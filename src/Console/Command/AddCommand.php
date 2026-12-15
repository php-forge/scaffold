<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Console\Command;

use PHPForge\Scaffold\Config\ProjectContext;
use PHPForge\Scaffold\Console\SymfonyOutputWriter;
use PHPForge\Scaffold\Services\AddService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};

/**
 * Adds an installed provider to the project: lists it in `extra.scaffold.allowed-packages`, merges what it contributes
 * to the root `composer.json`, and scaffolds its files.
 */
#[AsCommand(
    name: 'add',
    description: 'Adds an installed provider: lists it in allowed-packages, merges its composer.json contributions and syncs.',
)]
final class AddCommand extends AbstractScaffoldCommand
{
    /**
     * Declares the `package` argument and the `--layer` and `--yes` options.
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                'package',
                InputArgument::REQUIRED,
                'Composer package name of an installed provider.',
            )
            ->addOption(
                'layer',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Layer of the provider to take, for a provider that ships layers; repeat it to take one of each group.',
                [],
            )
            ->addOption(
                'yes',
                null,
                InputOption::VALUE_NONE,
                'Write composer.json and sync; without it the command only shows the plan.',
            );
    }

    /**
     * Adds the given provider, or shows the plan without `--yes`.
     *
     * @param InputInterface $input Input with the `package` argument and the `--layer` and `--yes` options.
     * @param SymfonyOutputWriter $out Output sink that receives the plan, the sync report and the error messages.
     * @param string $projectRoot Absolute path of the project root.
     *
     * @return int Exit code of {@see AddService::run()}.
     */
    protected function handle(InputInterface $input, SymfonyOutputWriter $out, string $projectRoot): int
    {
        /** @var string $package */
        $package = $input->getArgument('package');

        /** @var list<string> $layers */
        $layers = $input->getOption('layer');

        return (new AddService())->run(
            ProjectContext::create($projectRoot),
            $out,
            $package,
            (bool) $input->getOption('yes'),
            $out->isDecorated(),
            $layers,
        );
    }
}
