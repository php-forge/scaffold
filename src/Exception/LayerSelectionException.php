<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Exception;

use RuntimeException;

/**
 * Represents a selection of layers the provider cannot honour, such as a layer it no longer declares, and names the
 * selected layer whose removal repairs it, or the layers one of which takes its place when it is the only layer of a
 * provider that ships its files only through layers.
 */
final class LayerSelectionException extends RuntimeException
{
    /**
     * Creates the exception.
     *
     * @param string $message Error message.
     * @param string $layer Selected layer whose removal from the selection repairs it.
     * @param list<string> $replacements Layers one of which repairs the selection in place of `$layer`, in declaration
     * order, when dropping `$layer` would leave no layer of a provider that ships its files only through layers; empty
     * otherwise.
     * @param array<string, list<string>> $groups Groups the selection lacks and its layers require, each with the
     * layers that complete it, in declaration order; empty when the selection lacks none, or a group offers no such
     * layer.
     */
    public function __construct(
        string $message,
        public readonly string $layer,
        public readonly array $replacements = [],
        public readonly array $groups = [],
    ) {
        parent::__construct($message);
    }
}
