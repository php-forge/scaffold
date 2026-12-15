<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Exception;

use RuntimeException;

/**
 * Represents a selection of layers the provider cannot honour, such as a layer it no longer declares, and names the
 * selected layer whose removal repairs it.
 */
final class LayerSelectionException extends RuntimeException
{
    /**
     * Creates the exception.
     *
     * @param string $message Error message.
     * @param string $layer Selected layer whose removal from the selection repairs it.
     */
    public function __construct(string $message, public readonly string $layer)
    {
        parent::__construct($message);
    }
}
