<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Security;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Manifest\{FileMapping, FileMode};
use PHPForge\Scaffold\Security\PathValidator;
use PHPForge\Scaffold\Tests\Provider\PathValidatorProvider;
use PHPForge\Scaffold\Tests\Support\TempDirectoryTrait;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Data\{DataProvider, DataSet};
use Testo\Expect;
use Testo\Test;

use function putenv;
use function realpath;
use function str_replace;
use function symlink;

/**
 * Unit tests for {@see PathValidator} path traversal, absolute path, symlink escape and reserved destination detection.
 *
 * {@see PathValidatorProvider} for test case data providers.
 */
#[Test]
#[Covers(PathValidator::class)]
final class PathValidatorTest
{
    use TempDirectoryTrait;

    /**
     * @param string $composer Value of `COMPOSER`, where `{root}` stands for the project root, or empty to unset it.
     * @param string $destination Destination path.
     */
    #[DataProvider(PathValidatorProvider::class . '::freeDestinations')]
    public function acceptsADestinationThatIsNotTheRootManifest(string $composer, string $destination): void
    {
        $this->seed([], []);

        $this->composer($composer);

        try {
            Assert::same(
                $this->validate('destination', $destination),
                realpath("{$this->tempDir}/root"),
                'A destination that is not the root manifest must be accepted.',
            );
        } finally {
            putenv('COMPOSER');
        }
    }

    /**
     * @param 'destination'|'source' $kind Validated path kind.
     * @param string $path Path relative to the root.
     * @param list<string> $directories Directories to create besides the root, relative to the temporary directory.
     * @param array<string, string> $links Symbolic link targets keyed by link path.
     */
    #[DataProvider(PathValidatorProvider::class . '::acceptedPaths')]
    public function acceptsPathInsideRoot(string $kind, string $path, array $directories, array $links): void
    {
        $this->seed($directories, $links);

        Assert::same(
            $this->validate($kind, $path),
            realpath("{$this->tempDir}/root"),
            'Accepted path must yield the canonical root.',
        );
    }

    /**
     * @param string $path Path to canonicalise.
     * @param string $expected Expected canonical path.
     */
    #[DataProvider(PathValidatorProvider::class . '::canonicalPaths')]
    public function canonicalDropsEmptyAndDotSegments(string $path, string $expected): void
    {
        Assert::same(
            PathValidator::canonical($path),
            $expected,
            "Canonical form of '{$path}' must match.",
        );
    }

    /**
     * @param string $path Path to classify.
     * @param bool $absolute Whether the path is absolute.
     * @param bool $traversal Whether the path contains a traversal segment.
     */
    #[DataProvider(PathValidatorProvider::class . '::paths')]
    public function classifiesAbsoluteAndTraversalPaths(string $path, bool $absolute, bool $traversal): void
    {
        Assert::same(
            [PathValidator::isAbsolute($path), PathValidator::hasTraversal($path)],
            [$absolute, $traversal],
            "Absolute and traversal classification of '{$path}' must match.",
        );
    }

    /**
     * @param string $path Path to normalise.
     * @param string $expected Expected normalised path.
     */
    #[DataSet(['.\\public\\css//*.css', 'public/css/*.css'], 'backslash separators')]
    #[DataSet(['./a.txt', 'a.txt'], 'forward slashes')]
    #[DataSet(['\\server\\.\\share', '/server/./share'], 'absolute path is only converted')]
    public function normalizeTreatsBackslashesAsSeparators(string $path, string $expected): void
    {
        Assert::same(
            PathValidator::normalize($path),
            $expected,
            "Normalized form of '{$path}' must match.",
        );
    }

    /**
     * @param 'destination'|'source' $kind Validated path kind.
     * @param string $path Path relative to the root.
     * @param list<string> $directories Directories to create besides the root, relative to the temporary directory.
     * @param array<string, string> $links Symbolic link targets keyed by link path.
     * @param string $message Expected exception message.
     */
    #[DataProvider(PathValidatorProvider::class . '::rejectedPaths')]
    public function throwRuntimeExceptionForRejectedPath(
        string $kind,
        string $path,
        array $directories,
        array $links,
        string $message,
    ): void {
        $this->seed($directories, $links);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                $message,
            );

        $this->validate($kind, $path);
    }

    /**
     * @param string $composer Value of `COMPOSER`, where `{root}` stands for the project root, or empty to unset it.
     * @param string $destination Destination path.
     */
    #[DataProvider(PathValidatorProvider::class . '::rootManifests')]
    public function throwRuntimeExceptionForTheRootManifest(string $composer, string $destination): void
    {
        $this->seed([], []);

        $this->composer($composer);

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::PATH_RESERVED_MANIFEST->getMessage($destination),
            );

        try {
            $this->validate('destination', $destination);
        } finally {
            putenv('COMPOSER');
        }
    }

    /**
     * @param 'destination'|'source' $kind Validated path kind.
     * @param Message $message Expected exception message case.
     */
    #[DataSet(['destination', Message::PATH_PROJECT_ROOT_INACCESSIBLE], 'project root')]
    #[DataSet(['source', Message::PATH_PROVIDER_ROOT_INACCESSIBLE], 'provider root')]
    public function throwRuntimeExceptionWhenRootIsMissing(string $kind, Message $message): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(
                $message->getMessage("{$this->tempDir}/root"),
            );

        $this->validate($kind, 'config/params.php');
    }

    public function throwRuntimeExceptionWhenTheRootOfAStackedStubIsMissing(): void
    {
        $this->ensureTestDirectory("{$this->tempDir}/root");

        Expect::exception(RuntimeException::class)
            ->withMessage(
                Message::PATH_PROVIDER_ROOT_INACCESSIBLE->getMessage("{$this->tempDir}/missing"),
            );

        (new PathValidator())->validateStubs(
            new FileMapping(
                'list.txt',
                'list.txt',
                FileMode::Append,
                'p/layer',
                "{$this->tempDir}/root",
                stack: [
                    new FileMapping('list.txt', 'list.txt', FileMode::Append, 'p/base', "{$this->tempDir}/missing"),
                ],
            ),
        );
    }

    /**
     * Sets the `COMPOSER` environment variable, where `{root}` stands for the project root, or unsets it when empty.
     *
     * @param string $composer Value of `COMPOSER`.
     */
    private function composer(string $composer): void
    {
        putenv($composer === '' ? 'COMPOSER' : 'COMPOSER=' . str_replace('{root}', "{$this->tempDir}/root", $composer));
    }

    /**
     * Creates the root, the extra directories and the symbolic links, skipping on Windows when links are needed.
     *
     * @param list<string> $directories Directories to create besides the root, relative to the temporary directory.
     * @param array<string, string> $links Link targets keyed by link path, with `{tmp}` standing for the temp dir.
     */
    private function seed(array $directories, array $links): void
    {
        if ($links !== [] && DIRECTORY_SEPARATOR === '\\') {
            throw new SkipTest(
                'Symbolic link resolution is only verified on POSIX.',
            );
        }

        foreach (['root', ...$directories] as $directory) {
            $this->ensureTestDirectory("{$this->tempDir}/{$directory}");
        }

        foreach ($links as $link => $target) {
            symlink(str_replace('{tmp}', $this->tempDir, $target), "{$this->tempDir}/{$link}");
        }
    }

    /**
     * Validates `$path` as a destination or a source against the `root` directory.
     *
     * @param 'destination'|'source' $kind Validated path kind.
     * @param string $path Path relative to the root.
     *
     * @return string Canonical root returned by the validator.
     */
    private function validate(string $kind, string $path): string
    {
        $validator = new PathValidator();

        return $kind === 'destination'
            ? $validator->validateDestination($path, "{$this->tempDir}/root")
            : $validator->validateSource($path, "{$this->tempDir}/root");
    }
}
