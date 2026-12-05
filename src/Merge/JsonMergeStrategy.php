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
use function ksort;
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
     * @throws RuntimeException when the provider or the consumer is not valid JSON, a float is beyond the native
     * range, or a document that has to be written again holds an integer beyond it.
     *
     * @return MergeResult The provider document for an absent consumer; otherwise the merged document, or the consumer
     * unchanged when it lacks nothing.
     */
    public function merge(string $provider, string $consumer): MergeResult
    {
        // Decoded first, so a stub that is not valid JSON never reaches a file, not even an absent one.
        $theirs = self::decode($provider, Message::MERGE_JSON_PROVIDER_INVALID);

        if (trim($consumer) === '') {
            return new MergeResult($provider, $provider !== $consumer);
        }

        $ours = self::decode($consumer, Message::MERGE_JSON_CONSUMER_INVALID);
        $merged = self::combine($ours, $theirs);

        $before = json_encode($ours, self::FLAGS);
        $after = json_encode($merged, self::FLAGS);

        // A float beyond the native range decodes as infinite and cannot be encoded, so nothing can be compared.
        if ($before === false || $after === false) {
            throw new RuntimeException(
                Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage(),
            );
        }

        if ($after === $before) {
            return new MergeResult($consumer, false);
        }

        // The file is written again from decoded values, so every integer has to survive the round trip.
        if (!self::isLossless($consumer) || !self::isLossless($provider)) {
            throw new RuntimeException(
                Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage(),
            );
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
            $present = array_map(self::signature(...), $ours);

            foreach ($theirs as $item) {
                $encoded = self::signature($item);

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
            throw new RuntimeException(
                $message->getMessage($e->getMessage()),
                0,
                $e,
            );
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

    /**
     * Returns whether decoding `$json` and encoding it again keeps every integer: one beyond the native range becomes
     * a float.
     *
     * @param string $json Valid JSON document.
     *
     * @return bool `true` when every integer survives the round trip, `false` otherwise.
     */
    private static function isLossless(string $json): bool
    {
        return json_encode(json_decode($json), self::FLAGS)
            === json_encode(json_decode($json, flags: JSON_BIGINT_AS_STRING), self::FLAGS);
    }

    /**
     * Returns a string that is the same for two values that are equal as JSON: same type and value, objects compared
     * whatever the order of their keys, lists in their order.
     *
     * @param mixed $value Decoded value.
     *
     * @return false|string Encoded value with the keys of every object sorted, or `false` when it cannot be encoded.
     */
    private static function signature(mixed $value): string|false
    {
        return json_encode(self::sorted($value), self::FLAGS);
    }

    /**
     * Returns `$value` with the keys of every object in it sorted.
     *
     * @param mixed $value Decoded value.
     *
     * @return mixed Lists in their order with sorted items, objects as key-sorted arrays, any other value unchanged.
     */
    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = array_map(self::sorted(...), get_object_vars($value));

            ksort($properties, SORT_STRING);

            // Kept apart from a list with the same items, which encodes without keys.
            return ['object' => $properties];
        }

        return is_array($value) ? array_map(self::sorted(...), $value) : $value;
    }
}
