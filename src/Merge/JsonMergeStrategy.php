<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Merge;

use JsonException;
use PHPForge\Scaffold\Exception\Message;
use RuntimeException;
use stdClass;

use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function get_debug_type;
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
     * Returns the value under a path of object keys in a decoded document.
     *
     * @param mixed $document Decoded JSON value, with objects as `stdClass`.
     * @param string ...$keys Object keys to follow, outermost first.
     *
     * @return mixed Value at the path, or `null` when a step is not an object or lacks the key.
     */
    public static function at(mixed $document, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $properties = $document instanceof stdClass ? get_object_vars($document) : [];

            $document = $properties[$key] ?? null;
        }

        return $document;
    }

    /**
     * Decodes a JSON document, keeping objects apart from lists.
     *
     * @param string $json JSON document.
     * @param Message $message Error that names which side is invalid.
     *
     * @throws RuntimeException when the document is not valid JSON, or holds a number beyond the native range.
     *
     * @return mixed Decoded value, with objects as `stdClass`; it can be encoded again without changing a number.
     */
    public static function decode(string $json, Message $message): mixed
    {
        try {
            $value = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException($message->getMessage($e->getMessage()), 0, $e);
        }

        $encoded = json_encode($value, self::FLAGS);
        $exact = json_encode(json_decode($json, flags: JSON_BIGINT_AS_STRING), self::FLAGS);

        // A float beyond the native range decodes as infinite and cannot be encoded; an integer beyond it decodes as
        // a float. Either would be compared, and written, as another number.
        if ($encoded === false || $encoded !== $exact) {
            throw new RuntimeException(
                Message::MERGE_JSON_NUMBER_UNSUPPORTED->getMessage(),
            );
        }

        return $value;
    }

    /**
     * Encodes the merged value with the indentation unit, the line endings and the final line ending of the consumer.
     *
     * @param mixed $merged Merged value.
     * @param string $consumer Consumer document the format is taken from.
     *
     * @return string Formatted JSON document.
     */
    public static function encodeLike(mixed $merged, string $consumer): string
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
     * Adds the provider keys and list items missing from the consumer.
     *
     * @param string $provider Provider JSON document.
     * @param string $consumer Consumer JSON document; an empty or blank string stands for an absent file.
     *
     * @throws RuntimeException when the provider or the consumer is not valid JSON, or holds a number beyond the
     * native range.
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

        if (json_encode($merged, self::FLAGS) === json_encode($ours, self::FLAGS)) {
            return new MergeResult($consumer, false);
        }

        return new MergeResult(self::encodeLike($merged, $consumer), true);
    }

    /**
     * Takes out of the consumer the keys and list items of the provider that no content in `$kept` holds, where the
     * consumer holds the value of the provider; an object left empty by that goes too.
     *
     * @param string $provider Provider document whose entries are taken out.
     * @param string $consumer Consumer document.
     * @param list<string> $kept Documents whose entries stay.
     *
     * @throws RuntimeException when a document is not valid JSON.
     *
     * @return string Consumer document without those entries, written with its own formatting; `$consumer` itself when
     * it holds none of them.
     */
    public function remove(string $provider, string $consumer, array $kept): string
    {
        $theirs = self::decode($provider, Message::MERGE_JSON_PROVIDER_INVALID);
        $ours = self::decode($consumer, Message::MERGE_JSON_CONSUMER_INVALID);

        $staying = array_map(
            static fn(string $content): mixed => self::decode($content, Message::MERGE_JSON_PROVIDER_INVALID),
            $kept,
        );

        $left = self::without($ours, $theirs, $staying);

        return json_encode($left, self::FLAGS) === json_encode($ours, self::FLAGS)
            ? $consumer
            : self::encodeLike($left, $consumer);
    }

    /**
     * Returns a string that is the same for two values that are equal as JSON: same type and value, objects compared
     * whatever the order of their keys, lists in their order.
     *
     * @param mixed $value Decoded value of a document that {@see self::decode()} accepted, so it can be encoded.
     *
     * @return string Encoded value with the keys of every object sorted.
     */
    public static function signature(mixed $value): string
    {
        return (string) json_encode(self::sorted($value), self::FLAGS);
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
     * Returns `$value` with the keys of every object in it sorted, without adding a level of nesting.
     *
     * @param mixed $value Decoded value.
     *
     * @return mixed Lists in their order with sorted items, objects with sorted keys, any other value unchanged.
     */
    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = array_map(self::sorted(...), get_object_vars($value));

            ksort($properties, SORT_STRING);

            return (object) $properties;
        }

        return is_array($value) ? array_map(self::sorted(...), $value) : $value;
    }

    /**
     * Returns `$ours` without what `$theirs` holds and none of `$kept` holds at the same keys.
     *
     * @param mixed $ours Value of the consumer.
     * @param mixed $theirs Value of the provider at the same keys.
     * @param list<mixed> $kept Values of the contents that stay, at the same keys.
     *
     * @return mixed What is left; an object keeps the keys it holds otherwise.
     */
    private static function without(mixed $ours, mixed $theirs, array $kept): mixed
    {
        if ($ours instanceof stdClass && $theirs instanceof stdClass) {
            $left = get_object_vars($ours);

            foreach (get_object_vars($theirs) as $key => $value) {
                if (!array_key_exists($key, $left)) {
                    continue;
                }

                $staying = [];

                foreach ($kept as $other) {
                    $fields = $other instanceof stdClass ? get_object_vars($other) : [];

                    if (array_key_exists($key, $fields)) {
                        $staying[] = $fields[$key];
                    }
                }

                $held = $left[$key];
                $rest = self::without($held, $value, $staying);

                $emptied = ($rest === [] || ($rest instanceof stdClass && get_object_vars($rest) === []))
                    && self::signature($rest) !== self::signature($held);
                $same = self::signature($held) === self::signature($value);
                $scalar = !is_array($held) && !$held instanceof stdClass;
                $shared = in_array(self::signature($held), array_map(self::signature(...), $staying), true);
                $foreign = !in_array(get_debug_type($held), array_map(get_debug_type(...), $staying), true);

                // Nothing that stays holds the key, and the value is the provider's or a container it emptied.
                $unowned = $staying === [] && ($emptied || $same);
                // A content that stays gives this scalar another value, or this emptied container a value of another
                // type, which the next merge writes only in place of nothing.
                $replaced = $scalar ? $same && !$shared : $emptied && $foreign;

                if ($unowned || $replaced) {
                    unset($left[$key]);
                } else {
                    $left[$key] = $rest;
                }
            }

            return (object) $left;
        }

        if (is_array($ours) && is_array($theirs)) {
            $staying = [];

            foreach ($kept as $other) {
                foreach (is_array($other) ? $other : [] as $item) {
                    $staying[] = self::signature($item);
                }
            }

            $gone = array_diff(array_map(self::signature(...), $theirs), $staying);

            return array_values(
                array_filter($ours, static fn(mixed $item): bool => !in_array(self::signature($item), $gone, true)),
            );
        }

        // Any other pair is left as the consumer holds it: whether the value goes is decided with its key.
        return $ours;
    }
}
