<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\ThreeWay;

use PHPForge\Scaffold\Scaffold\ThreeWay\{BaseFinder, BaseStore, Git};
use PHPForge\Scaffold\Tests\Support\{GitProject, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function file_put_contents;
use function hash;
use function mkdir;
use function unlink;

/**
 * Unit tests for {@see BaseFinder} locating the content scaffold last wrote for a destination.
 */
#[Test]
#[Covers(BaseFinder::class)]
final class BaseFinderTest
{
    use TempDirectoryTrait;

    public function committedVersionIsFoundByItsHashAmongTheVersionsOfTheFile(): void
    {
        $project = "{$this->tempDir}/packages/app";

        mkdir($project, 0o777, true);

        GitProject::init($this->tempDir);

        file_put_contents("{$project}/a.txt", "base\n");
        file_put_contents("{$project}/b.txt", "other\n");

        GitProject::commit($this->tempDir);

        unlink("{$project}/a.txt");

        GitProject::commit($this->tempDir);

        file_put_contents("{$project}/a.txt", "edited\n");

        GitProject::commit($this->tempDir);

        $finder = new BaseFinder(new Git());

        Assert::same(
            [
                $finder->find($project, 'a.txt', self::hash("base\n")),
                $finder->find($project, 'a.txt', self::hash("edited\n")),
                $finder->find($project, 'a.txt', self::hash("other\n")),
                $finder->find($project, 'a.txt', self::hash('')),
            ],
            [
                "base\n",
                "edited\n",
                null,
                null,
            ],
            'Only a version of that file with that hash must be found, from a project below the repository root.',
        );
    }

    public function stagedVersionIsFoundWhenNoCommitHoldsIt(): void
    {
        GitProject::init($this->tempDir);

        file_put_contents("{$this->tempDir}/a.txt", "first\n");

        GitProject::commit($this->tempDir);

        file_put_contents("{$this->tempDir}/a.txt", "staged\n");

        GitProject::stage($this->tempDir);

        file_put_contents("{$this->tempDir}/a.txt", "edited\n");

        $finder = new BaseFinder(new Git());

        Assert::same(
            [
                $finder->find($this->tempDir, 'a.txt', self::hash("staged\n")),
                $finder->find($this->tempDir, 'a.txt', self::hash("edited\n")),
            ],
            [
                "staged\n",
                null,
            ],
            'Version in the index must be found, and one that was never staged must not.',
        );
    }

    public function storedCopyIsUsedBeforeTheHistoryAndWithoutGit(): void
    {
        BaseStore::write($this->tempDir, 'a.txt', "stored\n");

        Assert::same(
            (new BaseFinder(new Git("{$this->tempDir}/no-such-git")))
                ->find($this->tempDir, 'a.txt', self::hash("stored\n")),
            "stored\n",
            'Stored copy must be enough.',
        );
    }

    public function withoutACopyARepositoryOrGitThereIsNoBase(): void
    {
        file_put_contents("{$this->tempDir}/a.txt", "base\n");

        Assert::same(
            [
                (new BaseFinder(new Git()))
                    ->find($this->tempDir, 'a.txt', self::hash("base\n")),
                (new BaseFinder(new Git("{$this->tempDir}/no-such-git")))
                ->find($this->tempDir, 'a.txt', self::hash("base\n")),
            ],
            [
                null,
                null,
            ],
            "A directory that is not a repository, or no git, must yield 'null'.",
        );
    }

    /**
     * Returns the hash scaffold records for `$content`.
     *
     * @param string $content Content to hash.
     *
     * @return string Prefixed SHA-256 hash.
     */
    private static function hash(string $content): string
    {
        return 'sha256:' . hash('sha256', $content);
    }
}
