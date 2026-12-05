<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Services;

/**
 * Represents what inspecting one scaffold file produced, so the command that loops over the files only counts.
 */
enum EntryOutcome
{
    /**
     * Applying the provider would create or change the destination.
     */
    case Changed;

    /**
     * The file could not be inspected and the failure was reported on stderr.
     */
    case Failed;

    /**
     * The file is left out of the command: it is ejected, or no allowed provider ships it.
     */
    case Skipped;

    /**
     * Applying the provider would leave the destination as it is.
     */
    case Unchanged;
}
