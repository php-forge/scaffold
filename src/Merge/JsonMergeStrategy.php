<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Merge;

use JsonException;
use PHPForge\Scaffold\Exception\Message;
use RuntimeException;
use stdClass;

use function array_key_exists;
use function array_map;
use function get_object_vars;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function str_repeat;
use function strlen;
use function trim;

/**
 * Merges JSON documents: objects merge by key, lists take the provider items they lack, and for any other value the
 * consumer wins. A file that already holds everything is returned byte for byte; a file that gains something is
 * written again with the indentation and line endings of the consumer.
 */
final class JsonMergeStrategy implements MergeStrategy
{
    /**
     * Indentation of one level in the output of `json_encode()`.
     */
    private const string ENCODED_INDENT = '    ';

    /**
     * Flags that keep slashes, Unicode characters and `1.0` as the consumer wrote them.
     */
    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Adds the provider keys and list items missing from the consumer.
     *
     * @param string $provider Provider JSON document.
     * @param string $consumer Consumer JSON document; an empty or blank string stands for an absent file.
     *
     * @throws RuntimeException when the provider or the consumer is not valid JSON.
     *
     * @return MergeResult The provider document for an absent consumer; otherwise the merged document, or the consumer
     * unchanged when it lacks nothing.
     */
    public function merge(string $provider, string $consumer): MergeResult
    {
        if (trim($consumer) === '') {
            return new MergeResult($provider, $provider !== $consumer);
        }

        $ours = self::decode($consumer, Message::MERGE_JSON_CONSUMER_INVALID);
        $merged = self::combine($ours, self::decode($provider, Message::MERGE_JSON_PROVIDER_INVALID));

        if (json_encode($merged, self::FLAGS) === json_encode($ours, self::FLAGS)) {
            return new MergeResult($consumer, false);
        }

        return new MergeResult(self::format($merged, $consumer), true);
    }

    /**
     * Returns `$ours` with what it lacks from `$theirs`.
     *
     * @param mixed $ours Decoded consumer value.
     * @param mixed $theirs Decoded provider value.
     *
     * @return mixed Two objects merged by key, two lists with the provider items the consumer lacks appended, or
     * `$ours` for any other pair.
     */
    private static function combine(mixed $ours, mixed $theirs): mixed
    {
        if ($ours instanceof stdClass && $theirs instanceof stdClass) {
            $merged = get_object_vars($ours);

            foreach (get_object_vars($theirs) as $key => $value) {
                $merged[$key] = array_key_exists($key, $merged) ? self::combine($merged[$key], $value) : $value;
            }

            return (object) $merged;
        }

        if (is_array($ours) && is_array($theirs)) {
            $present = array_map(static fn(mixed $item): string|false => json_encode($item, self::FLAGS), $ours);

            foreach ($theirs as $item) {
                $encoded = json_encode($item, self::FLAGS);

                if (!in_array($encoded, $present, true)) {
                    $ours[] = $item;
                    $present[] = $encoded;
                }
            }
        }

        return $ours;
    }

    /**
     * Decodes a JSON document, keeping objects apart from lists.
     *
     * @param string $json JSON document.
     * @param Message $message Error that names which side is invalid.
     *
     * @throws RuntimeException when the document is not valid JSON.
     *
     * @return mixed Decoded value, with objects as `stdClass`.
     */
    private static function decode(string $json, Message $message): mixed
    {
        try {
            return json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException($message->getMessage($e->getMessage()), 0, $e);
        }
    }

    /**
     * Encodes the merged value with the indentation unit, the line endings and the final line ending of the consumer.
     *
     * @param mixed $merged Merged value.
     * @param string $consumer Consumer document the format is taken from.
     *
     * @return string Formatted JSON document.
     */
    private static function format(mixed $merged, string $consumer): string
    {
        $indent = preg_match('/^([ \t]+)\S/m', $consumer, $match) === 1 ? $match[1] : self::ENCODED_INDENT;

        $lines = [];

        foreach (Lines::split((string) json_encode($merged, self::FLAGS | JSON_PRETTY_PRINT)) as $line) {
            $text = ltrim($line, ' ');

            // Encoded strings hold no raw line break, so the leading spaces of a line are only its indentation.
            $lines[] = str_repeat(
                $indent,
                intdiv(
                    strlen($line) - strlen($text),
                    strlen(self::ENCODED_INDENT)
                )
            ) . $text;
        }

        $eol = Lines::detectEol($consumer);

        return implode($eol, $lines) . (Lines::endsWithEol($consumer) ? $eol : '');
    }
}
