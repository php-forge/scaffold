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
     * @param string $value Argument value to quote.
     * @param string $expected Expected shell form of the value.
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
     * @param Message $case Message case under test.
     * @param list<int|string> $arguments Template arguments of the case.
     * @param string $expected Expected rendered text.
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

    public function repairNamesTheLayersThatCanTakeThePlaceOfTheOnlyOne(): void
    {
        Assert::same(
            Message::repair(new LayerSelectionException('Unknown.', 'gone', ['front end', 'nginx']), 'p/a'),
            '[scaffold] Run "vendor/bin/scaffold add p/a --layer=<name> --yes" with one of \'front end\', nginx to take '
            . 'the place of the layer "gone" in the selection of "p/a".',
            'Each layer must be one argument of the command.',
        );
    }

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
