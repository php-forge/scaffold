<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use PHPForge\Scaffold\Exception\Message;

use function array_diff;
use function array_filter;
use function array_values;
use function in_array;

/**
 * Orders providers so each one is applied after the providers its manifest `extends`.
 */
final class ProviderOrder
{
    /**
     * Resolves the order in which the providers are applied and rejects those whose `extends` cannot be honored.
     *
     * @param list<string> $names Providers with a loaded manifest, in `allowed-packages` order.
     * @param array<string, list<string>> $extends Providers each provider extends, by provider name.
     *
     * @return array{order: list<string>, rejected: array<string, string>} Accepted providers in order, and reasons.
     */
    public static function resolve(array $names, array $extends): array
    {
        $accepted = $names;
        $rejected = [];

        // Each pass rejects at most one provider, so the passes are bounded by the number of providers.
        foreach ($names as $_) {
            $problem = self::firstProblem($accepted, $extends);

            if ($problem !== null) {
                $rejected[$problem['name']] = $problem['reason'];

                $accepted = array_values(
                    array_filter($accepted, static fn(string $name): bool => $name !== $problem['name']),
                );
            }
        }

        $order = [];

        // Each pass places the first provider, in allowed order, whose extended providers are all placed.
        foreach ($accepted as $_) {
            foreach ($accepted as $name) {
                if (!in_array($name, $order, true) && array_diff($extends[$name] ?? [], $order) === []) {
                    $order[] = $name;

                    break;
                }
            }
        }

        return ['order' => $order, 'rejected' => $rejected];
    }

    /**
     * Returns every provider reached by following `extends` from `$name`.
     *
     * @param string $name Provider whose `extends` are followed.
     * @param list<string> $names Providers still accepted; they bound how far `extends` is followed.
     * @param array<string, list<string>> $extends Providers each provider extends, by provider name.
     *
     * @return list<string> Providers extended by `$name`, directly or through other providers.
     */
    private static function extended(string $name, array $names, array $extends): array
    {
        $reached = $extends[$name] ?? [];

        // A chain is at most as long as the list of providers, so that many passes reach all of it.
        foreach ($names as $_) {
            foreach ($reached as $base) {
                foreach ($extends[$base] ?? [] as $next) {
                    if (!in_array($next, $reached, true)) {
                        $reached[] = $next;
                    }
                }
            }
        }

        return $reached;
    }

    /**
     * Returns the first provider whose `extends` cannot be honored among `$names`.
     *
     * @param list<string> $names Providers still accepted, in `allowed-packages` order.
     * @param array<string, list<string>> $extends Providers each provider extends, by provider name.
     *
     * @return array{name: string, reason: string}|null Provider to reject and why, `null` when none is.
     */
    private static function firstProblem(array $names, array $extends): array|null
    {
        foreach ($names as $name) {
            foreach ($extends[$name] ?? [] as $base) {
                if (!in_array($base, $names, true)) {
                    return ['name' => $name, 'reason' => Message::MANIFEST_EXTENDS_UNAVAILABLE->getMessage($base)];
                }
            }
        }

        foreach ($names as $name) {
            if (in_array($name, self::extended($name, $names, $extends), true)) {
                return ['name' => $name, 'reason' => Message::MANIFEST_EXTENDS_CYCLE->getMessage($name)];
            }
        }

        return null;
    }
}
