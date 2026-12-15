<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Console;

use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Exception\LayerSelectionException;
use PHPForge\Scaffold\Tests\Provider\ConsoleMessageProvider;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Unit tests for {@see Message} template rendering against hand-written literals for every case.
 *
 * {@see ConsoleMessageProvider} for test case data providers.
 */
#[Test]
#[Covers(Message::class)]
final class MessageTest
{
    /**
     * Ensures each value is written as one shell argument: as it is when the shell would not split or expand it, single
     * quoted otherwise.
     */
    #[DataProvider(ConsoleMessageProvider::class . '::shellArguments')]
    public function argumentsAreEachOneShellArgument(string $value, string $expected): void
    {
        Assert::same(
            Message::arguments($value, 'x/b'),
            "{$expected} x/b",
            'Each value must be one shell argument.',
        );
    }

    /**
     * Ensures each case renders its pinned literal; the provider yields one row per declared case.
     *
     * @param list<int|string> $arguments
     */
    #[DataProvider(ConsoleMessageProvider::class . '::cases')]
    public function rendersThePinnedLiteral(Message $case, array $arguments, string $expected): void
    {
        Assert::same(
            $case->getMessage(...$arguments),
            $expected,
            'Rendered message must match the pinned literal.',
        );
    }

    /**
     * Ensures the hint for a selection that lacks groups names one placeholder per group and quotes each layer it offers.
     */
    public function repairNamesTheGroupsTheSelectionLacks(): void
    {
        Assert::same(
            Message::repair(
                new LayerSelectionException('Missing.', 'vscode', groups: ['runtime' => ['front end', 'nginx'], 'debug' => ['xdebug']]),
                'p/a',
            ),
            '[scaffold] Run "vendor/bin/scaffold add p/a --layer=<runtime> --layer=<debug> --yes" with a layer of each '
            . 'group the selection of "p/a" requires: runtime (\'front end\', nginx), debug (xdebug).',
            'Each group must have its placeholder and each layer must be one argument.',
        );
    }

    /**
     * Ensures the hint for the only layer of a provider that ships its files only through layers names each layer
     * that can take its place as one shell argument.
     */
    public function repairNamesTheLayersThatCanTakeThePlaceOfTheOnlyOne(): void
    {
        Assert::same(
            Message::repair(new LayerSelectionException('Unknown.', 'gone', ['front end', 'nginx']), 'p/a'),
            '[scaffold] Run "vendor/bin/scaffold add p/a --layer=<name> --yes" with one of \'front end\', nginx to take '
            . 'the place of the layer "gone" in the selection of "p/a".',
            'Each layer must be one argument of the command.',
        );
    }

    /**
     * Ensures the repair hint names the layer as it is in its text and as one shell argument in its command.
     */
    public function repairQuotesTheLayerOfTheCommand(): void
    {
        Assert::same(
            Message::repair(new LayerSelectionException('Unknown.', 'front end'), 'p/a'),
            '[scaffold] Run "vendor/bin/scaffold remove p/a --layer=\'front end\' --yes" to take the layer "front end" '
            . 'out of the selection of "p/a".',
            'The command must take the layer as one argument.',
        );
    }
}
