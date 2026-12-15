<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Console\Command;

use PHPForge\Scaffold\Console\Command\AddCommand;
use PHPForge\Scaffold\Tests\Support\{InspectionProject, TempDirectoryTrait};
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Lifecycle\{AfterTest, BeforeTest};
use Testo\Test;

use function chdir;
use function file_get_contents;
use function getcwd;
use function is_dir;
use function str_contains;
use function str_replace;

/**
 * Functional tests for the Symfony Console {@see AddCommand} wiring the `package` argument, the `--yes` option and the
 * output decoration to the add service.
 */
#[Test]
final class AddCommandTest
{
    use TempDirectoryTrait;

    /**
     * Working directory before the test, restored after it.
     */
    private string $originalCwd = '';

    /**
     * Ensures every `--layer` given reaches the service, so the project takes one layer of each group.
     */
    public function layerOptionTakesEveryLayerGiven(): void
    {
        self::layered(
            $this->tempDir,
            '{"extra": {"scaffold": {"allowed-packages": []}}}',
        );

        $tester = new CommandTester(new AddCommand());

        Assert::same(
            [
                $tester->execute(
                    [
                        'package' => 'p/l',
                        '--layer' => ['y', 'x'],
                        '--yes' => true,
                    ],
                ),
                str_contains(
                    str_replace(
                        [
                            '\\/',
                            ' ',
                            "\n",
                        ],
                        [
                            '/',
                            '',
                            '',
                        ],
                        (string) file_get_contents("{$this->tempDir}/composer.json"),
                    ),
                    '"layer":{"p/l":["x","y"]}',
                ),
            ],
            [0, true],
            'Both layers must be selected, in declaration order.',
        );
    }

    /**
     * Ensures a package the service rejects fails the command.
     */
    public function rejectedPackageFailsTheCommand(): void
    {
        $tester = new CommandTester(new AddCommand());

        Assert::same(
            [
                $tester->execute(
                    [
                        'package' => 'p/unknown',
                        '--yes' => true,
                    ],
                ),
                str_contains(
                    $tester->getDisplay(),
                    'p/unknown',
                ),
            ],
            [1, true],
            'The command must fail and name the package.',
        );
    }

    /**
     * Restores the working directory of the runner.
     */
    #[AfterTest]
    public function restoreWorkingDirectory(): void
    {
        if ($this->originalCwd !== '' && is_dir($this->originalCwd)) {
            chdir($this->originalCwd);
        }
    }

    /**
     * Saves the working directory, seeds a project with two installed providers and enters the project root.
     */
    #[BeforeTest(priority: -10)]
    public function setUpProject(): void
    {
        $this->originalCwd = (string) getcwd();

        (new InspectionProject($this->tempDir))
            ->composer(['p/a'])
            ->installed(['p/a' => '1.0.0', 'p/b' => '1.0.0'])
            ->provider('p/a', ['a.txt' => "a\n"])
            ->provider('p/b', ['b.txt' => "b\n"]);

        chdir($this->tempDir);
    }

    /**
     * Ensures only `--yes` writes `composer.json`; without it the plan is shown and the file is left untouched, and
     * the diff is colored only when the output is decorated.
     *
     * @param array<string, bool> $options Command options.
     */
    #[DataSet([[], false, false], 'plan')]
    #[DataSet([[], true, false], 'decorated plan')]
    #[DataSet([['--yes' => true], false, true], 'with yes')]
    public function yesOptionConfirmsTheChange(array $options, bool $decorated, bool $written): void
    {
        $tester = new CommandTester(new AddCommand());

        $exitCode = $tester->execute(['package' => 'p/b', ...$options], ['decorated' => $decorated]);

        Assert::same(
            [
                $exitCode,
                str_contains(
                    str_replace(
                        '\\/',
                        '/',
                        (string) file_get_contents("{$this->tempDir}/composer.json")
                    ),
                    'p/b',
                ),
                str_contains(
                    $tester->getDisplay(),
                    "\e[",
                ),
                str_contains(
                    $tester->getDisplay(),
                    '+',
                ),
            ],
            [0, $written, $decorated, true],
            "The manifest must change only with '--yes', and the diff must be colored only when decorated.",
        );
    }

    /**
     * Writes the root `composer.json` and an installed provider `p/l` with the layers `x` and `y` in two groups.
     */
    private static function layered(string $root, string $composer): void
    {
        (new InspectionProject($root))
            ->file('composer.json', $composer)
            ->installed(['p/l' => '1.0.0'])
            ->file(
                'vendor/p/l/composer.json',
                <<<JSON
                {
                    "name": "p/l",
                    "extra": {
                        "scaffold": {
                            "layers": {
                                "x": {"group": "one", "copy": [{"from": "x.txt", "to": "x.txt"}]},
                                "y": {"group": "two", "copy": [{"from": "y.txt", "to": "y.txt"}]}
                            }
                        }
                    }
                }
                JSON,
            )
            ->file('vendor/p/l/x.txt', "x\n")
            ->file('vendor/p/l/y.txt', "y\n");
    }
}
