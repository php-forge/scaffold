<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Exception;

use RuntimeException;

/**
 * Represents a layer selection a provider cannot honour, with what repairs it.
 */
final class LayerSelectionException extends RuntimeException
{
    /**
     * Creates the exception.
     *
     * @param string $message Error message.
     * @param string $layer Selected layer whose removal repairs the selection.
     * @param list<string> $replacements Layers one of which replaces `$layer` when it is the provider's only layer.
     * @param array<string, list<string>> $groups Groups the selection lacks, each with the layers that complete it.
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
