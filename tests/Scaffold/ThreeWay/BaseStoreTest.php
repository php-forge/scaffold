<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Scaffold\ThreeWay;

use PHPForge\Scaffold\Scaffold\ThreeWay\BaseStore;
use PHPForge\Scaffold\Tests\Support\{FileAssert, TempDirectoryTrait};
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function hash;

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
}
