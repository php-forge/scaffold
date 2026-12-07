<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\ThreeWay;

use PHPForge\Scaffold\Scaffold\ThreeWay\{Git, ThreeWayMerger};
use PHPForge\Scaffold\Tests\Support\TempDirectoryTrait;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function array_map;
use function file_put_contents;
use function glob;
use function implode;
use function range;
use function str_repeat;
use function substr_count;
use function sys_get_temp_dir;

/**
 * Unit tests for {@see ThreeWayMerger} merging a provider update into an edited file with `git merge-file`.
 */
#[Test]
#[Covers(ThreeWayMerger::class)]
final class ThreeWayMergerTest
{
    use TempDirectoryTrait;

    public function changesInDifferentLinesAreBothKept(): void
    {
        $before = glob(sys_get_temp_dir() . '/scaffold-base-*');

        file_put_contents("{$this->tempDir}/current", "name: shop\ndebug: off\ncache: file\nmail: smtp\n");
        file_put_contents("{$this->tempDir}/stub", "name: app\ndebug: off\ncache: file\nmail: smtp\nqueue: sync\n");

        Assert::same(
            (new ThreeWayMerger(new Git()))->merge(
                'config.yml',
                "{$this->tempDir}/current",
                "name: app\ndebug: off\ncache: file\nmail: smtp\n",
                "{$this->tempDir}/stub",
            ),
            ['content' => "name: shop\ndebug: off\ncache: file\nmail: smtp\nqueue: sync\n", 'conflicts' => 0],
            'Edit of the project and addition of the provider must both be in the result.',
        );
        Assert::same(
            glob(sys_get_temp_dir() . '/scaffold-base-*'),
            $before,
            'Temporary copy of the base must be removed.',
        );
    }

    public function changesInTheSameLineLeaveLabelledConflictMarkers(): void
    {
        file_put_contents("{$this->tempDir}/current", "name: shop\n");
        file_put_contents("{$this->tempDir}/stub", "name: starter\n");

        Assert::same(
            (new ThreeWayMerger(new Git()))
                ->merge('config.yml', "{$this->tempDir}/current", "name: app\n", "{$this->tempDir}/stub"),
            [
                'content' => "<<<<<<< config.yml (project)\nname: shop\n=======\nname: starter\n>>>>>>> config.yml (provider)\n",
                'conflicts' => 1,
            ],
            'Overlap must be counted and marked with the labels of both sides.',
        );
    }

    public function everyConflictIsCountedUpToTheLimitOfGit(): void
    {
        // unchanged lines between the changes keep git from joining neighbouring conflicts into one.
        $lines = static fn(string $value): string => implode(
            '',
            array_map(
                static fn(int $index): string => "key{$index}: {$value}\n" . str_repeat("kept{$index}\n", 5),
                range(1, 127),
            ),
        );

        file_put_contents("{$this->tempDir}/current", $lines('project'));
        file_put_contents("{$this->tempDir}/stub", $lines('provider'));

        $merged = (new ThreeWayMerger(new Git()))
            ->merge('a.yml', "{$this->tempDir}/current", $lines('base'), "{$this->tempDir}/stub");

        Assert::same(
            [$merged['conflicts'] ?? null, substr_count($merged['content'] ?? '', '<<<<<<< a.yml (project)')],
            [127, 127],
            'The highest count git reports must be a result, not an error.',
        );
    }

    public function gitThatIsMissingOrRefusesTheFilesYieldsNull(): void
    {
        file_put_contents("{$this->tempDir}/current", "a\0b\n");
        file_put_contents("{$this->tempDir}/stub", "a\0c\n");

        Assert::same(
            [
                (new ThreeWayMerger(new Git()))
                    ->merge('logo.png', "{$this->tempDir}/current", "a\0a\n", "{$this->tempDir}/stub"),
                (new ThreeWayMerger(new Git("{$this->tempDir}/no-such-git")))
                    ->merge('a.txt', "{$this->tempDir}/current", "a\n", "{$this->tempDir}/stub"),
            ],
            [
                null,
                null,
            ],
            "Binary files, or no git, must yield 'null'.",
        );
    }
}
