<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\ThreeWay;

use PHPForge\Scaffold\Scaffold\ThreeWay\BaseStore;
use PHPForge\Scaffold\Tests\Support\{FileAssert, TempDirectoryTrait};
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Test;

use function file_put_contents;
use function hash;
use function mkdir;
use function symlink;

/**
 * Unit tests for {@see BaseStore} keeping the stub a merged file was merged with.
 */
#[Test]
#[Covers(BaseStore::class)]
final class BaseStoreTest
{
    use TempDirectoryTrait;

    public function copyIsReturnedOnlyForTheHashItHas(): void
    {
        BaseStore::write($this->tempDir, 'config/web.php', "first\n");
        BaseStore::write($this->tempDir, 'config/web.php', "second\n");

        FileAssert::contentSame(
            "{$this->tempDir}/.scaffold/base/config/web.php",
            "second\n",
            'Copy must live under the base directory and be replaced.',
        );
        Assert::same(
            [
                BaseStore::read($this->tempDir, 'config/web.php', 'sha256:' . hash('sha256', "second\n")),
                BaseStore::read($this->tempDir, 'config/web.php', 'sha256:' . hash('sha256', "first\n")),
                BaseStore::read($this->tempDir, 'config/console.php', 'sha256:' . hash('sha256', "second\n")),
            ],
            [
                "second\n",
                null,
                null,
            ],
            "Another hash or a missing copy must yield 'null'.",
        );
    }

    public function linkInsideTheProjectIsNeitherWrittenReadNorRemovedThrough(): void
    {
        file_put_contents("{$this->tempDir}/a.txt", "project\n");
        mkdir("{$this->tempDir}/.scaffold");

        if (@symlink($this->tempDir, "{$this->tempDir}/.scaffold/base") === false) {
            throw new SkipTest(
                'Symbolic links are not available.',
            );
        }

        $failures = [];

        try {
            BaseStore::write($this->tempDir, 'a.txt', "stub\n");
        } catch (RuntimeException $e) {
            $failures[] = $e->getMessage();
        }

        try {
            BaseStore::read($this->tempDir, 'a.txt', 'sha256:' . hash('sha256', "project\n"));
        } catch (RuntimeException $e) {
            $failures[] = $e->getMessage();
        }

        BaseStore::remove($this->tempDir, 'a.txt');

        Assert::same(
            $failures,
            [
                'Stored base ".scaffold/base/a.txt" passes through a symbolic link.',
                'Stored base ".scaffold/base/a.txt" passes through a symbolic link.',
            ],
            'Write and read must both be refused.',
        );
        FileAssert::contentSame(
            "{$this->tempDir}/a.txt",
            "project\n",
            'File of the project must be kept.',
        );
    }

    public function removingACopyRemovesTheDirectoriesItLeavesEmptyAndNothingElse(): void
    {
        BaseStore::write($this->tempDir, 'config/web/main.php', "main\n");
        BaseStore::write($this->tempDir, 'config/console.php', "console\n");
        BaseStore::write($this->tempDir, 'a.txt', "a\n");

        BaseStore::remove($this->tempDir, 'config/missing.php');
        BaseStore::remove($this->tempDir, 'config/web/main.php');

        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold/base/config/web",
            'Empty directory must go.',
        );
        FileAssert::fileExists(
            "{$this->tempDir}/.scaffold/base/config/console.php",
            'Sibling copy must stay.',
        );

        BaseStore::remove($this->tempDir, 'config/console.php');

        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold/base/config",
            'Emptied directory must go.',
        );
        FileAssert::fileExists(
            "{$this->tempDir}/.scaffold/base/a.txt",
            'Copy of another file must stay.',
        );

        BaseStore::remove($this->tempDir, 'a.txt');

        FileAssert::directoryDoesNotExist(
            "{$this->tempDir}/.scaffold",
            'Last copy must take the store with it.',
        );
        FileAssert::directoryExists(
            $this->tempDir,
            'Project root must stay.',
        );
    }

    public function throwRuntimeExceptionWhenTheBaseDirectoryLeavesTheProjectThroughALink(): void
    {
        $project = "{$this->tempDir}/project";
        $outside = "{$this->tempDir}/outside";

        mkdir($project);
        mkdir("{$outside}/base", 0o777, true);
        file_put_contents("{$outside}/base/a.txt", "outside\n");

        if (@symlink($outside, "{$project}/.scaffold") === false) {
            throw new SkipTest('Symbolic links are not available.');
        }

        $failures = [];

        try {
            BaseStore::write($project, 'a.txt', "stub\n");
        } catch (RuntimeException) {
            $failures[] = 'write';
        }

        try {
            BaseStore::read($project, 'a.txt', 'sha256:' . hash('sha256', "outside\n"));
        } catch (RuntimeException) {
            $failures[] = 'read';
        }

        Assert::same(
            $failures,
            [
                'write',
                'read',
            ],
            'Write and read must both be refused.',
        );
        FileAssert::contentSame(
            "{$outside}/base/a.txt",
            "outside\n",
            'File outside the project must be kept.',
        );
    }
}
