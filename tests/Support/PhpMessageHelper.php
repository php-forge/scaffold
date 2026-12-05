<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Support;

use JsonException;
use LogicException;

use function json_decode;

use const JSON_THROW_ON_ERROR;
use const PHP_VERSION_ID;

/**
 * Builds the text of the diagnostics the running PHP version raises, so expectations hold across PHP versions.
 */
final class PhpMessageHelper
{
    /**
     * Returns the message `json_decode()` reports for an invalid document on the running PHP version.
     *
     * @param string $json Invalid JSON document.
     *
     * @throws LogicException when the document is valid JSON.
     *
     * @return string Decoder message, for example, `Syntax error` or `Syntax error near location 1:2`.
     */
    public static function jsonError(string $json): string
    {
        try {
            json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $e->getMessage();
        }

        throw new LogicException(
            'The document is valid JSON; no decoder message exists for it.',
        );
    }

    /**
     * Returns the warning a filesystem function raises on the running PHP version.
     *
     * @param string $function Name of the native function that raises the warning.
     * @param string $argument Argument list PHP versions before 8.6 print between the parentheses.
     * @param string $reason Reason PHP reports after the function name.
     *
     * @return string Warning text, without a trailing period.
     */
    public static function warning(string $function, string $argument, string $reason): string
    {
        return self::warningPrefix($function, $argument) . $reason;
    }

    /**
     * Returns the prefix of a filesystem function warning, up to and including the separator before its reason.
     *
     * @param string $function Name of the native function that raises the warning.
     * @param string $argument Argument list PHP versions before 8.6 print between the parentheses.
     *
     * @return string Prefix, for example, `copy(/path): ` before PHP 8.6 and `copy(): ` from PHP 8.6.
     */
    public static function warningPrefix(string $function, string $argument): string
    {
        return PHP_VERSION_ID >= 80600
            ? "{$function}(): "
            : "{$function}({$argument}): ";
    }
}
