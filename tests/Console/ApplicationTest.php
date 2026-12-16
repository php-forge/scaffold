<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Console;

use Composer\InstalledVersions;
use PHPForge\Scaffold\Console\Application;
use PHPForge\Scaffold\Console\Command\{
    AddCommand,
    DiffCommand,
    EjectCommand,
    ProvidersCommand,
    PruneCommand,
    ReapplyCommand,
    RemoveCommand,
    StatusCommand,
    SyncCommand,
};
use PHPForge\Scaffold\Merge\JsonMergeStrategy;
use Symfony\Component\Console\Command\{Command, CompleteCommand, DumpCompletionCommand, HelpCommand, ListCommand};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function array_map;
use function dirname;
use function file_get_contents;
use function json_decode;
use function ksort;

use const JSON_THROW_ON_ERROR;

/**
 * Unit tests for {@see Application} verifying command registration, name stability, and the runtime-derived
 * version lookup via Composer metadata.
 */
#[Test]
#[Covers(Application::class)]
final class ApplicationTest
{
    public function fallbackVersionFollowsTheBranchAlias(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            flags: JSON_THROW_ON_ERROR,
        );

        Assert::same(
            Application::FALLBACK_VERSION,
            JsonMergeStrategy::at($composer, 'extra', 'branch-alias', 'dev-main'),
            "Fallback version must be the 'dev-main' branch alias of 'composer.json'.",
        );
    }

    public function nameIsStable(): void
    {
        Assert::same(
            (new Application())->getName(),
            Application::NAME,
            "Name must be 'Application::NAME'.",
        );
    }

    public function registersEveryCommand(): void
    {
        $commands = array_map(
            static fn(Command $command): string => $command::class,
            (new Application())->all(),
        );

        ksort($commands);

        Assert::same(
            $commands,
            [
                '_complete' => CompleteCommand::class,
                'add' => AddCommand::class,
                'completion' => DumpCompletionCommand::class,
                'diff' => DiffCommand::class,
                'eject' => EjectCommand::class,
                'help' => HelpCommand::class,
                'list' => ListCommand::class,
                'providers' => ProvidersCommand::class,
                'prune' => PruneCommand::class,
                'reapply' => ReapplyCommand::class,
                'remove' => RemoveCommand::class,
                'status' => StatusCommand::class,
                'sync' => SyncCommand::class,
            ],
            'Every command must be registered under its name.',
        );
    }

    public function resolveVersionFallsBackWhenPackageIsNotInstalled(): void
    {
        Assert::same(
            Application::resolveVersion('definitely/not-a-real-package-for-tests'),
            Application::FALLBACK_VERSION,
            "Unknown package must yield 'Application::FALLBACK_VERSION'.",
        );
    }

    public function versionIsTheInstalledPrettyVersion(): void
    {
        $prettyVersion = InstalledVersions::getPrettyVersion(Application::NAME);

        Assert::notNull(
            $prettyVersion,
            "Precondition: Composer must report a 'pretty_version' for 'Application::NAME'.",
        );
        Assert::same(
            (new Application())->getVersion(),
            $prettyVersion,
            "Version must be the Composer 'pretty_version'.",
        );
    }
}
