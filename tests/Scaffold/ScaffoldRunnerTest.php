<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold;

use PHPForge\Scaffold\Config\{ProjectConfig, ProviderPackage};
use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Exception\{Message as ExceptionMessage, ScaffoldException};
use PHPForge\Scaffold\Manifest\{ManifestExpander, ManifestLoader, ManifestSchema};
use PHPForge\Scaffold\Scaffold\{FileApplier, ScaffoldRunner, ScaffoldSummary};
use PHPForge\Scaffold\Scaffold\Lock\{Hasher, LockFile};
use PHPForge\Scaffold\Security\PathValidator;
use PHPForge\Scaffold\Tests\Provider\ScaffoldRunnerProvider;
use PHPForge\Scaffold\Tests\Support\{
    BufferedOutputWriter,
    FileAssert,
    InspectionProject,
    PhpMessageHelper,
    TempDirectoryTrait,
};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Test;

use function array_column;
use function array_key_exists;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function implode;
use function is_file;
use function ksort;
use function ltrim;
use function realpath;
use function str_replace;
use function strlen;
use function substr;

/**
 * Unit tests for {@see ScaffoldRunner} applying provider files without Composer's IO and package classes.
 *
 * {@see ScaffoldRunnerProvider} for test case data providers.
 */
#[Test]
#[Covers(ScaffoldRunner::class)]
final class ScaffoldRunnerTest
{
    use TempDirectoryTrait;

    public function adoptedReplaceFileWithChangedStubIsSkippedAsConflict(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "provider\n"])
            ->file('a.txt', "mine\n")
            ->track('a.txt', 'p/a', 'replace', ['adopted' => true])
            ->stub('p/a', 'a.txt', "provider v2\n");

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "mine\n",
            'Adopted file must stay.',
        );
        Assert::same(
            self::counters($summary),
            ['written' => 0, 'unchanged' => 0, 'warnings' => 1, 'errors' => 0, 'conflict' => 1, 'outdated' => 0],
            'Skip must count one warning and one conflict when the recorded stub changed.',
        );
    }

    public function adoptedReplaceFileWithoutStubHashIsSkippedWithoutConflict(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "provider\n"])
            ->file('a.txt', "mine\n")
            ->track('a.txt', 'p/a', 'replace', ['stub-hash' => null]);

        $lock = new LockFile($this->tempDir);

        $data = $lock->read();

        $data['files']['a.txt']['adopted'] = true;

        $lock->write($data);

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "mine\n",
            'Adopted file must stay.',
        );
        Assert::same(
            self::counters($summary),
            ['written' => 0, 'unchanged' => 0, 'warnings' => 1, 'errors' => 0, 'conflict' => 0, 'outdated' => 0],
            "Skip must count one warning and no conflict without a recorded 'stub-hash'.",
        );
    }

    public function appendDestinationHoldingTheBlockIsNotAdopted(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "block\n"], ['a.txt' => 'append'])
            ->file('a.txt', "mine\nblock\n");

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        Assert::same(
            [
                array_key_exists(
                    'adopted',
                    (new LockFile($this->tempDir))->read()['files']['a.txt'] ?? []
                ),
                $summary->unchanged,
            ],
            [false, 1],
            "Entry must be recorded without 'adopted' and count as 'unchanged'.",
        );
    }

    public function appliesProvidersReadFromComposerJsonAndFromExtra(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "a\n"])
            ->provider('p/b', ['b.txt' => "b\n"]);

        $out = new BufferedOutputWriter();

        $summary = $this->runner(['p/a', 'p/b'], $out)
            ->run(
                new ProjectConfig(['p/a', 'p/b']),
                [
                    'p/a' => new ProviderPackage(
                        'p/a',
                        '1.0.0',
                        "{$this->tempDir}/vendor/p/a",
                    ),
                    'p/b' => new ProviderPackage(
                        'p/b',
                        '2.0.0',
                        "{$this->tempDir}/vendor/p/b",
                        ['scaffold' => ['copy' => [['from' => 'stubs/b.txt', 'to' => 'b.txt']]]],
                    ),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "a\n",
            "Provider read from 'composer.json' must apply.",
        );
        FileAssert::contentSame(
            "{$this->tempDir}/b.txt",
            "b\n",
            "Provider read from 'extra' must apply.",
        );
        Assert::same(
            $summary->written,
            2,
            "Both files must count as 'written'.",
        );
        Assert::same(
            $project->lock()->read()['providers'],
            [
                'p/a' => ['version' => '1.0.0', 'path' => 'vendor/p/a'],
                'p/b' => ['version' => '2.0.0', 'path' => 'vendor/p/b'],
            ],
            'Providers must be recorded with relative paths.',
        );
        Assert::same(
            $out->stderrBuffer,
            '',
            'No warning expected.',
        );
    }

    /**
     * Ensures a base and a layer that both ship a file in a merge mode both contribute to it: lines of a list file,
     * keys of a JSON document and blocks of a prepended file. The layer is the recorded owner, no override is
     * reported, and a second run changes nothing.
     */
    public function baseAndLayerBothContributeToMergedFiles(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider(
                'p/base',
                [
                    '.gitignore' => "vendor\n",
                    'package.json' => <<<JSON
                    {
                      "private": true,
                      "scripts": {"build": "base"}
                    }

                    JSON,
                    'head.txt' => "# base\n",
                ],
                ['.gitignore' => 'append', 'package.json' => 'append', 'head.txt' => 'prepend'],
            )
            ->provider(
                'p/layer',
                [
                    '.gitignore' => "node_modules\n",
                    'package.json' => <<<JSON
                    {
                      "scripts": {"build": "layer", "dev": "vite"}
                    }

                    JSON,
                    'head.txt' => "# layer\n",
                ],
            )
            ->file('.gitignore', ".env\n")
            ->file('package.json', "{\n  \"name\": \"mine\"\n}\n")
            ->file('head.txt', "body\n");

        $packages = [
            'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
            'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
        ];

        $out = new BufferedOutputWriter();

        $first = $this->runner(['p/base', 'p/layer'], $out)
            ->run(new ProjectConfig(['p/base', 'p/layer']), $packages, $this->tempDir);

        $lock = $project->lock()->read()['files'];

        $second = $this->runner(['p/base', 'p/layer'], $out)
            ->run(new ProjectConfig(['p/base', 'p/layer']), $packages, $this->tempDir);

        // A stacked file records the hash of what its stubs alone leave in a file.
        $stubHash = static fn(string $composed): string => 'sha256:' . hash('sha256', $composed);

        Assert::same(
            [
                file_get_contents("{$this->tempDir}/.gitignore"),
                file_get_contents("{$this->tempDir}/package.json"),
                file_get_contents("{$this->tempDir}/head.txt"),
                array_column($lock, 'provider'),
                array_column($lock, 'stub-hash'),
                $out->stdoutBuffer,
                [$first->written, $second->written, $second->unchanged],
                $project->lock()->read()['files'] === $lock,
            ],
            [
                ".env\n\nvendor\n\nnode_modules\n",
                <<<JSON
                {
                  "name": "mine",
                  "private": true,
                  "scripts": {
                    "build": "base",
                    "dev": "vite"
                  }
                }

                JSON,
                "# layer\n# base\nbody\n",
                ['p/layer', 'p/layer', 'p/layer'],
                [
                    $stubHash("vendor\n\nnode_modules\n"),
                    $stubHash("# layer\n# base\n"),
                    $stubHash(
                        <<<JSON
                        {
                          "private": true,
                          "scripts": {
                            "build": "base",
                            "dev": "vite"
                          }
                        }

                        JSON,
                    ),
                ],
                '',
                [3, 0, 3],
                true,
            ],
            'Both providers must contribute to each file, owned by the layer, and the second run must change nothing.',
        );
    }

    public function ejectedFileIsCountedAndTheNextFileStillApplies(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "provider\n", 'b.txt' => "b\n"])
            ->file('a.txt', "mine\n")
            ->track('a.txt', 'p/a', 'replace', ['ejected' => true]);

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "mine\n",
            'Ejected file must stay.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/b.txt",
            "b\n",
            'Next file must apply.',
        );
        Assert::same(
            self::counters($summary),
            ['written' => 1, 'unchanged' => 1, 'warnings' => 0, 'errors' => 0, 'conflict' => 0, 'outdated' => 0],
            "Ejected file must count as 'unchanged' and the next one as 'written'.",
        );
    }

    public function forceOverwritesUserModifiedReplaceFile(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "provider\n"])
            ->file('a.txt', "provider\n")
            ->track('a.txt', 'p/a');

        file_put_contents(
            "{$this->tempDir}/a.txt",
            "mine\n",
        );

        $providers = [
            'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
        ];

        $out = new BufferedOutputWriter();

        $this->runner(['p/a'], $out)
            ->run(
                new ProjectConfig(['p/a']),
                $providers,
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "mine\n",
            'Without force the edit must stay.',
        );
        Assert::true(
            str_contains($out->stderrBuffer, Message::SCAFFOLD_USER_MODIFIED_SKIPPED->getMessage('a.txt')),
            'Skipped user-modified file must be warned.',
        );

        $forced = new BufferedOutputWriter();

        $summary = $this->runner(['p/a'], $forced)
            ->run(
                new ProjectConfig(['p/a']),
                $providers,
                $this->tempDir,
                true,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "provider\n",
            'Force must overwrite the edit.',
        );
        Assert::same(
            [$forced->stderrBuffer, $summary->written, $project->lock()->read()['files']['a.txt']['hash'] ?? null],
            ['', 1, Hasher::hash("{$this->tempDir}/a.txt")],
            "Forced overwrite must be silent, count as 'written' and record the new hash.",
        );
    }

    public function forceRewritesAdoptedReplaceFileAndClearsTheFlag(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "provider\n"])
            ->file('a.txt', "mine\n")
            ->track('a.txt', 'p/a', 'replace', ['adopted' => 'yes']);

        $data = $project->lock()->read();

        $data['files']['a.txt']['adopted'] = true;

        $project->lock()->write($data);

        $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
                true,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "provider\n",
            'Adopted file must be replaced.',
        );
        Assert::false(
            array_key_exists(
                'adopted',
                (new LockFile($this->tempDir))->read()['files']['a.txt'] ?? [],
            ),
            "Flag 'adopted' must be cleared.",
        );
    }

    /**
     * Ensures a destination removed by a later provider is not written on a fresh project and becomes an orphan on an
     * installed one, where it stays on disk until it is pruned.
     */
    #[DataSet([false], 'fresh project')]
    #[DataSet([true], 'installed project')]
    public function laterProviderTakesAwayADestinationOfAnEarlierOne(bool $installed): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/base', ['about.txt' => "about\n", 'home.txt' => "home\n"])
            ->provider('p/layer', ['layer.txt' => "layer\n"], remove: ['about.txt']);

        if ($installed) {
            $project->file('about.txt', "about\n")->track('about.txt', 'p/base');
        }

        $summary = $this->runner(['p/base', 'p/layer'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/base', 'p/layer']),
                [
                    'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                    'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
                ],
                $this->tempDir,
            );

        Assert::same(
            [
                is_file("{$this->tempDir}/about.txt"),
                is_file("{$this->tempDir}/home.txt"),
                is_file("{$this->tempDir}/layer.txt"),
                $summary->written,
                $summary->orphan,
            ],
            [$installed, true, true, 2, $installed ? 1 : 0],
            'Only the other files may be written; a file already installed must stay and count as an orphan.',
        );
    }

    /**
     * Ensures a provider added after the first install takes an untouched file of the earlier provider and leaves an
     * edited one to its recorded owner as a conflict.
     *
     * @param string $content Content of the file when the later provider is added.
     * @param string $expected Content of the file afterwards.
     * @param string $owner Provider the lock must name afterwards.
     * @param int $written Expected count of written files.
     * @param int $conflict Expected count of conflicts, each reported with one warning.
     */
    #[DataSet(["base\n", "layer\n", 'p/b', 1, 0], 'untouched file')]
    #[DataSet(["mine\n", "mine\n", 'p/a', 0, 1], 'edited file')]
    public function laterProviderTakesOverAnInstalledReplaceFile(
        string $content,
        string $expected,
        string $owner,
        int $written,
        int $conflict,
    ): void {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "base\n"])
            ->file('a.txt', "base\n")
            ->track('a.txt', 'p/a')
            ->file('a.txt', $content)
            ->provider('p/b', ['a.txt' => "layer\n"]);

        $summary = $this->runner(['p/a', 'p/b'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a', 'p/b']),
                [
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                    'p/b' => new ProviderPackage('p/b', '1.0.0', "{$this->tempDir}/vendor/p/b"),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            $expected,
            'Only an untouched file may take the stub of the later provider.',
        );
        Assert::same(
            [$project->lock()->read()['files']['a.txt']['provider'] ?? null, self::counters($summary)],
            [
                $owner,
                [
                    'written' => $written,
                    'unchanged' => 0,
                    'warnings' => $conflict,
                    'errors' => 0,
                    'conflict' => $conflict,
                    'outdated' => 0,
                ],
            ],
            'The lock owner and the counters must follow the outcome.',
        );
    }

    /**
     * Ensures a provider is applied after the provider it extends although the allowed list names it first, and a
     * provider that is not installed keeps its place.
     */
    public function layerListedBeforeItsBaseIsAppliedAfterIt(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/layer', ['a.txt' => "layer\n"], extends: ['p/base'])
            ->provider('p/base', ['a.txt' => "base\n"]);

        $out = new BufferedOutputWriter();

        $this->runner(['p/layer', 'p/missing', 'p/base'], $out)
            ->run(
                new ProjectConfig(['p/layer', 'p/missing', 'p/base']),
                [
                    'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
                    'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "layer\n",
            'The layer must win the shared destination.',
        );
        Assert::same(
            [
                $project->lock()->read()['files']['a.txt']['provider'] ?? null,
                $out->stdoutBuffer,
                $out->stderrBuffer,
            ],
            [
                'p/layer',
                Message::SCAFFOLD_OVERRIDE->getMessage('p/layer', 1, 'file', 'p/base') . PHP_EOL,
                Message::SCAFFOLD_PROVIDER_NOT_INSTALLED->getMessage('p/missing') . PHP_EOL,
            ],
            'The lock and the override notice must name the layer over its base.',
        );
    }

    /**
     * Ensures a provider repeated in the allowed list is applied once, so a repeated base cannot overwrite its layer.
     */
    public function layerStillWinsWhenItsBaseIsListedTwice(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/layer', ['a.txt' => "layer\n"], extends: ['p/base'])
            ->provider('p/base', ['a.txt' => "base\n"]);

        $this->runner(['p/layer', 'p/base'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/layer', 'p/base', 'p/base']),
                [
                    'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
                    'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "layer\n",
            'The layer must win the shared destination.',
        );
        Assert::same(
            $project->lock()->read()['files']['a.txt']['provider'] ?? null,
            'p/layer',
            'The lock must name the layer.',
        );
    }

    /**
     * Ensures a lock written with redundant segments still protects its files: a user-modified file and an ejected
     * one keep their content, and their entries are read under the canonical path.
     */
    public function lockRecordedWithRedundantSegmentsStillProtectsItsFiles(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['./a.txt' => "v1\n", './b.txt' => "v1\n"])
            ->file('a.txt', "v1\n")
            ->file('b.txt', "mine\n")
            ->track('./a.txt', 'p/a')
            ->track('./b.txt', 'p/a', extra: ['ejected' => true])
            ->file('a.txt', "mine\n")
            ->stub('p/a', 'a.txt', "v2\n")
            ->stub('p/a', 'b.txt', "v2\n");

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        $files = $project->lock()->read()['files'];

        ksort($files);

        Assert::same(
            [
                file_get_contents("{$this->tempDir}/a.txt"),
                file_get_contents("{$this->tempDir}/b.txt"),
                array_keys($files),
                $files['b.txt']['ejected'] ?? null,
                $summary->written,
            ],
            ["mine\n", "mine\n", ['a.txt', 'b.txt'], true, 0],
            'Neither file may be overwritten, and both entries must be read under the canonical path.',
        );
    }

    /**
     * Ensures the failure of a base manifest is reported, not the layer that extends it.
     */
    public function manifestFailureOfABaseIsReportedInsteadOfItsLayer(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/layer', ['a.txt' => "layer\n"], extends: ['p/base'])
            ->provider('p/base', ['a.txt' => "base\n"])
            ->file('vendor/p/base/composer.json', '{broken');

        $out = new BufferedOutputWriter();
        $message = null;

        try {
            $this->runner(['p/layer', 'p/base'], $out)
                ->run(
                    new ProjectConfig(['p/layer', 'p/base']),
                    [
                        'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
                        'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                    ],
                    $this->tempDir,
                );
        } catch (ScaffoldException $e) {
            $message = $e->getMessage();
        }

        Assert::same(
            [$message, $out->stderrBuffer],
            [
                ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/base',
                    PhpMessageHelper::jsonError('{broken'),
                ),
                ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
                    'p/base',
                    PhpMessageHelper::jsonError('{broken'),
                ) . PHP_EOL,
            ],
            'Only the manifest that failed to load must be reported.',
        );
    }

    public function metapackageAloneLeavesNoLockFile(): void
    {
        $this->runner(['p/meta'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/meta']),
                ['p/meta' => new ProviderPackage('p/meta', '1.0.0', null, [])],
                $this->tempDir,
            );

        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/scaffold-lock.json",
            'Nothing must be recorded.',
        );
    }

    public function metapackageWithoutInstallPathIsSkippedWithWarning(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "a\n"]);

        $out = new BufferedOutputWriter();

        $summary = $this->runner(['p/meta', 'p/a'], $out)
            ->run(
                new ProjectConfig(['p/meta', 'p/a']),
                [
                    'p/meta' => new ProviderPackage('p/meta', '1.0.0', null, []),
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "a\n",
            'Next provider must still apply.',
        );
        Assert::same(
            [$out->stderrBuffer, $summary->warnings, $summary->written],
            [Message::SCAFFOLD_PROVIDER_INSTALL_PATH_MISSING->getMessage('p/meta') . PHP_EOL, 1, 1],
            "Metapackage must be reported as one warning and the next file counted as 'written'.",
        );
    }

    public function orphanCountAccumulatesAcrossRunsSharingTheSummary(): void
    {
        (new InspectionProject($this->tempDir))
            ->file('old.txt', "old\n")->track('old.txt', 'p/gone');

        $runner = $this->runner(
            ['p/gone'],
            new BufferedOutputWriter(),
        );

        $runner->run(new ProjectConfig(['p/gone']), [], $this->tempDir);

        $summary = $runner->run(new ProjectConfig(['p/gone']), [], $this->tempDir);

        Assert::same(
            $summary->orphan,
            2,
            'Counters of a shared summary must add up.',
        );
    }

    public function orphansAreListedWithLimitAndRemainder(): void
    {
        $project = (new InspectionProject($this->tempDir))->provider('p/a', ['a.txt' => "a\n"]);

        foreach (
            [
                'old1',
                'old10',
                'old11',
                'old12',
                'old2',
                'old3',
                'old4',
                'old5',
                'old6',
                'old7',
                'old8',
                'old9',
            ] as $name) {
            $project->file("{$name}.txt", "old\n")->track("{$name}.txt", 'p/a');
        }

        $out = new BufferedOutputWriter();

        $summary = $this->runner(['p/a'], $out)
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        Assert::same(
            $out->stderrBuffer,
            implode(
                PHP_EOL,
                [
                    Message::SCAFFOLD_ORPHAN_HEADER->getMessage(12, Message::FRAGMENT_FILES->getMessage()),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old1.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old10.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old11.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old12.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old2.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old3.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old4.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old5.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old6.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old7.txt', 'p/a'),
                    Message::SCAFFOLD_ORPHAN_MORE->getMessage(2),
                    '',
                ],
            ),
            'Header, the first ten orphans and the remainder line expected.',
        );
        Assert::same(
            $summary->orphan,
            12,
            'Summary must count every orphan.',
        );
        FileAssert::fileExists(
            "{$this->tempDir}/old12.txt",
            'Orphans must never be deleted.',
        );
        Assert::true(
            array_key_exists('old12.txt', $project->lock()->read()['files']),
            'Orphan lock entries must stay.',
        );
    }

    public function orphansAreReportedWhenNoProviderShipsAnything(): void
    {
        (new InspectionProject($this->tempDir))
            ->file('old.txt', "old\n")->track('old.txt', 'p/gone');

        $out = new BufferedOutputWriter();

        $summary = $this->runner(['p/gone'], $out)
            ->run(
                new ProjectConfig(['p/gone']),
                [],
                $this->tempDir,
            );

        Assert::same(
            [$out->stderrBuffer, $summary->orphan],
            [
                Message::SCAFFOLD_PROVIDER_NOT_INSTALLED->getMessage('p/gone') . PHP_EOL
                . Message::SCAFFOLD_ORPHAN_HEADER->getMessage(1, Message::FRAGMENT_FILE->getMessage()) . PHP_EOL
                . Message::SCAFFOLD_ORPHAN_ENTRY->getMessage('old.txt', 'p/gone') . PHP_EOL,
                1,
            ],
            'Orphan must be reported and counted without mappings.',
        );
    }

    /**
     * Ensures a provider listed twice keeps the override it made in its first turn and the mode it inherited there.
     */
    public function overrideAndInheritedModeSurviveAProviderListedTwice(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['x.txt' => "a\n"], ['x.txt' => 'preserve'])
            ->provider('p/b', ['x.txt' => "b\n"]);

        $out = new BufferedOutputWriter();

        $this->runner(['p/a', 'p/b'], $out)
            ->run(
                new ProjectConfig(['p/a', 'p/b', 'p/b']),
                [
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                    'p/b' => new ProviderPackage('p/b', '1.0.0', "{$this->tempDir}/vendor/p/b"),
                ],
                $this->tempDir,
            );

        Assert::same(
            [$out->stdoutBuffer, $project->lock()->read()['files']['x.txt']['mode'] ?? null],
            [Message::SCAFFOLD_OVERRIDE->getMessage('p/b', 1, 'file', 'p/a') . PHP_EOL, 'preserve'],
            'The override must be reported once and the file must keep the inherited mode.',
        );
    }

    /**
     * Ensures an override whose destination a later provider removes is forgotten, although the overriding provider is
     * listed again and ships the destination into the empty place.
     */
    public function overrideOfARemovedDestinationIsNotReportedWhenItIsShippedAgain(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['x.txt' => "a\n"], ['x.txt' => 'replace'])
            ->provider('p/b', ['x.txt' => "b\n"], ['x.txt' => 'replace'])
            ->provider('p/remove', ['r.txt' => "r\n"], remove: ['x.txt']);

        $out = new BufferedOutputWriter();

        $this->runner(['p/a', 'p/b', 'p/remove'], $out)
            ->run(
                new ProjectConfig(['p/a', 'p/b', 'p/remove', 'p/b']),
                [
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                    'p/b' => new ProviderPackage('p/b', '1.0.0', "{$this->tempDir}/vendor/p/b"),
                    'p/remove' => new ProviderPackage('p/remove', '1.0.0', "{$this->tempDir}/vendor/p/remove"),
                ],
                $this->tempDir,
            );

        Assert::same(
            [$out->stdoutBuffer, file_get_contents("{$this->tempDir}/x.txt")],
            ['', "b\n"],
            'The file must be shipped by the repeated provider without an override notice.',
        );
    }

    /**
     * Ensures a destination that providers repeated in `allowed-packages` override in each of their turns is counted
     * once, for the pair that decides it last.
     */
    public function overrideOfRepeatedProvidersCountsEachFileOnce(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "a\n"], ['a.txt' => 'replace'])
            ->provider('p/b', ['a.txt' => "b\n"], ['a.txt' => 'replace']);

        $out = new BufferedOutputWriter();

        $this->runner(['p/a', 'p/b'], $out)
            ->run(
                new ProjectConfig(['p/a', 'p/b', 'p/a', 'p/b']),
                [
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                    'p/b' => new ProviderPackage('p/b', '1.0.0', "{$this->tempDir}/vendor/p/b"),
                ],
                $this->tempDir,
            );

        Assert::same(
            $out->stdoutBuffer,
            Message::SCAFFOLD_OVERRIDE->getMessage('p/b', 1, 'file', 'p/a') . PHP_EOL,
            'The single shared file must be counted once.',
        );
    }

    /**
     * Ensures overrides are reported once per pair of providers with the number of files, counting only the ones
     * that still decide who writes the file after later providers, `remove` and `ignore`.
     */
    public function overridesAreReportedOncePerProviderPair(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider(
                'p/base',
                ['a.txt' => "a\n", 'b.txt' => "b\n", 'c.txt' => "c\n", 'd.txt' => "d\n", 'e.txt' => "e\n"],
            )
            ->provider('p/layer', ['a.txt' => "a\n", 'b.txt' => "b\n", 'c.txt' => "c\n", 'd.txt' => "d\n"])
            ->provider('p/top', ['c.txt' => "c\n", 'e.txt' => "e\n", 'f.txt' => "f\n"], remove: ['d.txt']);

        $out = new BufferedOutputWriter();

        $this->runner(['p/base', 'p/layer', 'p/top'], $out)
            ->run(
                new ProjectConfig(['p/base', 'p/layer', 'p/top'], ignore: ['e.txt']),
                [
                    'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                    'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
                    'p/top' => new ProviderPackage('p/top', '1.0.0', "{$this->tempDir}/vendor/p/top"),
                ],
                $this->tempDir,
            );

        Assert::same(
            $out->stdoutBuffer,
            Message::SCAFFOLD_OVERRIDE->getMessage('p/layer', 2, 'files', 'p/base') . PHP_EOL
            . Message::SCAFFOLD_OVERRIDE->getMessage('p/top', 1, 'file', 'p/layer') . PHP_EOL,
            'Each pair must be reported once, without the overrides that were undone.',
        );
    }

    /**
     * Ensures a destination the project ignores is written by no provider, and one already installed becomes an
     * orphan that stays on disk.
     */
    public function projectIgnoresADestinationOfEveryProvider(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "a\n", 'docs/a.md' => "a\n", 'old.txt' => "old\n"])
            ->provider('p/b', ['docs/b.md' => "b\n"])
            ->file('old.txt', "old\n")
            ->track('old.txt', 'p/a');

        $config = new ProjectConfig(['p/a', 'p/b'], ignore: ['docs/*.md', 'old.txt']);

        $summary = $this->runner(['p/a', 'p/b'], new BufferedOutputWriter())
            ->run(
                $config,
                [
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                    'p/b' => new ProviderPackage('p/b', '1.0.0', "{$this->tempDir}/vendor/p/b"),
                ],
                $this->tempDir,
            );

        Assert::same(
            [
                is_file("{$this->tempDir}/a.txt"),
                is_file("{$this->tempDir}/docs/a.md"),
                is_file("{$this->tempDir}/docs/b.md"),
                is_file("{$this->tempDir}/old.txt"),
                array_keys($project->lock()->read()['files']),
                $summary->written,
                $summary->orphan,
            ],
            [true, false, false, true, ['a.txt', 'old.txt'], 1, 1],
            'Only the file that is not ignored may be written; the installed one must stay as an orphan.',
        );
    }

    /**
     * Ensures a destination spelled with redundant segments is the same destination as its canonical spelling: the
     * project ignores it, and the lock records the canonical path.
     */
    public function projectIgnoresADestinationSpelledWithRedundantSegments(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['./a.txt' => "provider\n", 'docs//./b.md' => "b\n"])
            ->file('a.txt', "mine\n");

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a'], ignore: ['a.txt']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        Assert::same(
            [
                file_get_contents("{$this->tempDir}/a.txt"),
                array_keys($project->lock()->read()['files']),
                $summary->written,
            ],
            ["mine\n", ['docs/b.md'], 1],
            'The ignored file must keep its content and the other one must be recorded under its canonical path.',
        );
    }

    /**
     * Ensures a provider that overrides a seed-once file without naming a mode inherits `preserve`: the file the user
     * edited is left alone without a warning, and a missing one is seeded from the overriding provider.
     */
    #[DataSet(["mine\n", "mine\n"], 'existing file')]
    #[DataSet([null, "layer\n"], 'missing file')]
    public function providerOverridingAPreserveFileWithoutAModeInheritsIt(string|null $content, string $expected): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/base', ['params.php' => "base\n"], ['params.php' => 'preserve'])
            ->provider('p/layer', ['params.php' => "layer\n"]);

        if ($content !== null) {
            $project->file('params.php', "base\n")->track('params.php', 'p/base', 'preserve')->file('params.php', $content);
        }

        $out = new BufferedOutputWriter();

        $this->runner(['p/base', 'p/layer'], $out)
            ->run(
                new ProjectConfig(['p/base', 'p/layer']),
                [
                    'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                    'p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer"),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/params.php",
            $expected,
            'An existing file must stay and a missing one must come from the overriding provider.',
        );
        Assert::same(
            [$project->lock()->read()['files']['params.php']['mode'] ?? null, $out->stderrBuffer],
            ['preserve', ''],
            "The lock must record 'preserve' and nothing may be warned.",
        );
    }

    /**
     * Ensures a provider whose files are all excluded still takes away the destinations it removes.
     */
    public function providerThatShipsNothingStillTakesAwayWhatItRemoves(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/base', ['about.txt' => "about\n", 'home.txt' => "home\n"])
            ->stub('p/layer', 'only.txt', "x\n");

        $out = new BufferedOutputWriter();

        $this->runner(['p/base', 'p/layer'], $out)
            ->run(
                new ProjectConfig(['p/base', 'p/layer']),
                [
                    'p/base' => new ProviderPackage('p/base', '1.0.0', "{$this->tempDir}/vendor/p/base"),
                    'p/layer' => new ProviderPackage(
                        'p/layer',
                        '1.0.0',
                        "{$this->tempDir}/vendor/p/layer",
                        ['scaffold' => ['copy' => ['stubs'], 'exclude' => ['**'], 'remove' => ['about.txt']]],
                    ),
                ],
                $this->tempDir,
            );

        Assert::same(
            [is_file("{$this->tempDir}/about.txt"), is_file("{$this->tempDir}/home.txt"), $out->stderrBuffer],
            [false, true, Message::SCAFFOLD_PROVIDER_MAPPINGS_EMPTY->getMessage('p/layer') . PHP_EOL],
            'The removed file must not be written although the provider ships nothing.',
        );
    }

    public function providerWithoutMappingsIsWarnedAndTheNextProviderStillApplies(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "a\n"]);

        $out = new BufferedOutputWriter();

        $summary = $this->runner(['p/empty', 'p/a'], $out)
            ->run(
                new ProjectConfig(['p/empty', 'p/a']),
                [
                    'p/empty' => new ProviderPackage('p/empty', '1.0.0', "{$this->tempDir}/vendor/p/empty", []),
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                ],
                $this->tempDir,
            );

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "a\n",
            'Next provider must apply.',
        );
        Assert::same(
            [$out->stderrBuffer, self::counters($summary)],
            [
                Message::SCAFFOLD_PROVIDER_MAPPINGS_EMPTY->getMessage('p/empty') . PHP_EOL,
                ['written' => 1, 'unchanged' => 0, 'warnings' => 1, 'errors' => 0, 'conflict' => 0, 'outdated' => 0],
            ],
            "Empty provider must be warned once and the next file must count as 'written'.",
        );
    }

    #[DataProvider(ScaffoldRunnerProvider::class . '::providerPaths')]
    public function recordsProviderPathRelativeToProjectRoot(
        string $installPath,
        string $projectRoot,
        string $expected,
    ): void {
        $installPath = $this->expand($installPath);

        (new InspectionProject($installPath))
            ->file('stubs/a.txt', "a\n");

        $out = new BufferedOutputWriter();

        // The applier allows no provider, so no file is written outside the temporary directory.
        (new ScaffoldRunner(
            new ManifestLoader(new ManifestSchema(), new ManifestExpander()),
            new FileApplier(new ProjectConfig([]), new PathValidator(), $out),
            new LockFile($this->tempDir),
            $out,
            new ScaffoldSummary(),
        ))->run(
            new ProjectConfig(['p/a']),
            [
                'p/a' => new ProviderPackage(
                    'p/a',
                    '1.0.0',
                    $installPath,
                    ['scaffold' => ['copy' => [['from' => 'stubs/a.txt', 'to' => 'a.txt']]]],
                ),
            ],
            $this->expand($projectRoot),
        );

        Assert::same(
            (new LockFile($this->tempDir))->read()['providers'],
            ['p/a' => ['version' => '1.0.0', 'path' => $this->expand($expected)]],
            'Recorded provider path must match.',
        );
    }

    /**
     * Ensures a provider removed from the allowed list hands an untouched shared file back to the remaining provider,
     * keeps an edited one as a conflict and leaves the files only it shipped as orphans.
     *
     * @param string $content Content of the shared file when the provider is removed.
     * @param string $expected Content of the shared file afterwards.
     * @param string $owner Provider the lock must name for the shared file afterwards.
     * @param int $conflict Expected conflict count.
     */
    #[DataSet(["layer\n", "base\n", 'p/a', 0], 'untouched file')]
    #[DataSet(["mine\n", "mine\n", 'p/b', 1], 'edited file')]
    public function removedProviderHandsSharedFilesBackAndLeavesItsOwnAsOrphans(
        string $content,
        string $expected,
        string $owner,
        int $conflict,
    ): void {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "base\n"])
            ->provider('p/b', ['a.txt' => "layer\n", 'only-b.txt' => "b\n"])
            ->file('a.txt', "layer\n")
            ->track('a.txt', 'p/b')
            ->file('only-b.txt', "b\n")
            ->track('only-b.txt', 'p/b')
            ->file('a.txt', $content);

        $summary = $this->runner(['p/a'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a']),
                ['p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a")],
                $this->tempDir,
            );

        $files = $project->lock()->read()['files'];

        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            $expected,
            'Only an untouched shared file may take the stub of the remaining provider.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/only-b.txt",
            "b\n",
            'A file only the removed provider shipped must stay on disk.',
        );
        Assert::same(
            [
                $files['a.txt']['provider'] ?? null,
                $files['only-b.txt']['provider'] ?? null,
                $summary->conflict,
                $summary->orphan,
            ],
            [$owner, 'p/b', $conflict, 1],
            'The shared file must follow the outcome and the orphan must keep its entry and be counted.',
        );
    }

    /**
     * Ensures a name repeated in the allowed list is applied again when no provider declares `extends`, as before the
     * key existed.
     */
    public function repeatedProviderIsAppliedAgainWithoutExtends(): void
    {
        $project = (new InspectionProject($this->tempDir))
            ->provider('p/a', ['a.txt' => "a\n"])
            ->provider('p/b', ['a.txt' => "b\n"]);

        $this->runner(['p/a', 'p/b'], new BufferedOutputWriter())
            ->run(
                new ProjectConfig(['p/a', 'p/b', 'p/a']),
                [
                    'p/a' => new ProviderPackage('p/a', '1.0.0', "{$this->tempDir}/vendor/p/a"),
                    'p/b' => new ProviderPackage('p/b', '1.0.0', "{$this->tempDir}/vendor/p/b"),
                ],
                $this->tempDir,
            );

        Assert::same(
            $project->lock()->read()['files']['a.txt']['provider'] ?? null,
            'p/a',
            'The provider listed last must still win.',
        );
    }

    /**
     * Ensures a provider that extends one that is not allowed aborts the run before any file is written.
     */
    public function throwScaffoldExceptionWhenAProviderExtendsAnUnavailableOne(): void
    {
        (new InspectionProject($this->tempDir))
            ->provider('p/layer', ['a.txt' => "layer\n"], extends: ['p/base'])
            ->provider('p/base', ['a.txt' => "base\n"]);

        $out = new BufferedOutputWriter();
        $summary = new ScaffoldSummary();

        $runner = new ScaffoldRunner(
            new ManifestLoader(new ManifestSchema(), new ManifestExpander()),
            new FileApplier(new ProjectConfig(['p/layer']), new PathValidator(), $out),
            new LockFile($this->tempDir),
            $out,
            $summary,
        );

        $expected = ExceptionMessage::SCAFFOLD_MANIFEST_LOAD_FAILED->getMessage(
            'p/layer',
            ExceptionMessage::MANIFEST_EXTENDS_UNAVAILABLE->getMessage('p/base'),
        );

        $message = null;

        try {
            $runner->run(
                new ProjectConfig(['p/layer']),
                ['p/layer' => new ProviderPackage('p/layer', '1.0.0', "{$this->tempDir}/vendor/p/layer")],
                $this->tempDir,
            );
        } catch (ScaffoldException $e) {
            $message = $e->getMessage();
        }

        Assert::same(
            [$message, $out->stderrBuffer, $summary->errors],
            [$expected, $expected . PHP_EOL, 1],
            'The run must abort with the reason on stderr and count one error.',
        );
        FileAssert::fileDoesNotExist(
            "{$this->tempDir}/a.txt",
            'No file may be written.',
        );
    }

    /**
     * Returns the counters of `$summary` that a run updates, except the orphan count.
     *
     * @return array{written: int, unchanged: int, warnings: int, errors: int, conflict: int, outdated: int}
     */
    private static function counters(ScaffoldSummary $summary): array
    {
        return [
            'written' => $summary->written,
            'unchanged' => $summary->unchanged,
            'warnings' => $summary->warnings,
            'errors' => $summary->errors,
            'conflict' => $summary->conflict,
            'outdated' => $summary->outdated,
        ];
    }

    /**
     * Replaces the `{tmp}` placeholder with the temporary directory, `{real}` with its canonical path in forward
     * slashes as the lock records it, `{root}` with the filesystem root that holds it (a drive root on Windows) and
     * `{rel}` with `{real}` relative to `{root}`.
     *
     * @param string $path Path with placeholders.
     *
     * @return string Path with the placeholders replaced.
     */
    private function expand(string $path): string
    {
        $real = (string) realpath($this->tempDir);
        $root = $real;

        while (dirname($root) !== $root) {
            $root = dirname($root);
        }

        $normalized = str_replace('\\', '/', $real);

        return str_replace(
            ['{tmp}', '{real}', '{root}', '{rel}'],
            [$this->tempDir, $normalized, $root, ltrim(substr($normalized, strlen($root)), '/')],
            $path,
        );
    }

    /**
     * Builds a runner for the project in the temporary directory.
     *
     * @param list<string> $allowed Providers allowed to write files.
     * @param BufferedOutputWriter $out Output sink of the messages.
     *
     * @return ScaffoldRunner Runner configured for the test.
     */
    private function runner(array $allowed, BufferedOutputWriter $out): ScaffoldRunner
    {
        return new ScaffoldRunner(
            new ManifestLoader(new ManifestSchema(), new ManifestExpander()),
            new FileApplier(new ProjectConfig($allowed), new PathValidator(), $out),
            new LockFile($this->tempDir),
            $out,
            new ScaffoldSummary(),
        );
    }
}
