<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

/**
 * Data provider for {@see \PHPForge\Scaffold\Services\ProviderLines} test cases.
 */
final class ProviderLinesProvider
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameJsonValues(): iterable
    {
        $inline = <<<JSON
        {
            "recommendations": ["xdebug.php-debug"]
        }

        JSON;

        yield 'list on one line' => [
            $inline,
            $inline,
        ];
        yield 'document on one line' => [
            <<<JSON
            {"recommendations": ["xdebug.php-debug"]}

            JSON,
            <<<JSON
            {"recommendations": ["xdebug.php-debug"]}

            JSON,
        ];
        yield 'keys in another order' => [
            <<<JSON
            {"a": 1, "b": [2]}

            JSON,
            <<<JSON
            {"b": [2], "a": 1}

            JSON,
        ];
    }
}
