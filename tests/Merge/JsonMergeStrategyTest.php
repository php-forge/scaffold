<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Merge;

use PHPForge\Scaffold\Exception\Message;
use PHPForge\Scaffold\Merge\{JsonMergeStrategy, MergeResult};
use PHPForge\Scaffold\Tests\Provider\JsonMergeStrategyProvider;
use PHPForge\Scaffold\Tests\Support\PhpMessageHelper;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Unit tests for {@see JsonMergeStrategy} key-based merging of JSON documents.
 *
 * {@see JsonMergeStrategyProvider} for test case data providers.
 */
#[Test]
#[Covers(JsonMergeStrategy::class)]
#[Covers(MergeResult::class)]
final class JsonMergeStrategyTest
{
    /**
     * Ensures the merge yields the expected bytes and flag, and that a second merge changes nothing.
     */
    #[DataProvider(JsonMergeStrategyProvider::class . '::cases')]
    public function mergeYieldsExpectedContent(string $provider, string $consumer, string $expected): void
    {
        $strategy = new JsonMergeStrategy();

        $result = $strategy->merge($provider, $consumer);
        $second = $strategy->merge($provider, $result->content);

        Assert::same(
            [$result->content, $result->changed, $second->content, $second->changed],
            [$expected, $expected !== $consumer, $expected, false],
            'Merged bytes and flag must match, and a second merge must change nothing.',
        );
    }

    /**
     * Ensures removing takes out the keys and list items only the provider ships where the consumer holds its values,
     * and an object left empty by that.
     *
     * @param list<string> $kept Documents whose entries stay.
     */
    #[DataProvider(JsonMergeStrategyProvider::class . '::removeCases')]
    public function removeTakesOutTheEntriesOnlyTheProviderShips(
        string $provider,
        string $consumer,
        array $kept,
        string $expected,
    ): void {
        Assert::same(
            (new JsonMergeStrategy())->remove($provider, $consumer, $kept),
            $expected,
            'The remaining document must match.',
        );
    }

    /**
     * Ensures a document that is not valid JSON is rejected with the side it comes from.
     */
    #[DataProvider(JsonMergeStrategyProvider::class . '::invalidDocuments')]
    public function throwRuntimeExceptionWhenADocumentIsNotValidJson(
        string $provider,
        string $consumer,
        Message $message,
    ): void {
        Expect::exception(RuntimeException::class)
            ->withMessage(
                $message->getMessage(
                    PhpMessageHelper::jsonError(
                        $message === Message::MERGE_JSON_PROVIDER_INVALID ? $provider : $consumer,
                    ),
                ),
            )
            ->withCode(0);

        (new JsonMergeStrategy())->merge($provider, $consumer);
    }

    /**
     * Ensures a merge that has to write the file again is rejected when a number would not survive it.
     */
    #[DataProvider(JsonMergeStrategyProvider::class . '::unsupportedNumbers')]
    public function throwRuntimeExceptionWhenANumberWouldChange(string $provider, string $consumer): void
    {
        Expect::exception(RuntimeException::class)
            ->withMessage(Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage());

        (new JsonMergeStrategy())->merge($provider, $consumer);
    }

}
