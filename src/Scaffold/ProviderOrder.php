<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Scaffold;

use PHPForge\Scaffold\Exception\Message;

use function array_filter;
use function array_values;
use function in_array;

/**
 * Orders providers so each one is applied after the providers its manifest `extends`, keeping the
 * `allowed-packages` order wherever no `extends` constrains it.
 *
 * `extends` grants nothing: a provider it names must be allowed and installed on its own, or the provider that names
 * it is rejected.
 */
final class ProviderOrder
{
    /**
     * Resolves the order in which the providers are applied and the providers whose `extends` cannot be honored.
     *
     * @param list<string> $names Providers with a loaded manifest, in `allowed-packages` order.
     * @param array<string, list<string>> $extends Providers each provider layers on, keyed by provider name.
     *
     * @return array{order: list<string>, rejected: array<string, string>} Accepted providers with every extended
     * provider before the one that extends it, and the reason each other provider is rejected, keyed by its name: it
     * extends a provider that is not in `$names`, was rejected itself, or closes a cycle.
     */
    public static function resolve(array $names, array $extends): array
    {
        $accepted = $names;
        $rejected = [];

        // Each pass rejects at most one provider, so the passes are bounded by the number of providers.
        foreach ($names as $_) {
            $problem = self::firstProblem($accepted, $extends);

            if ($problem === null) {
                break;
            }

            $rejected[$problem['name']] = $problem['reason'];

            $accepted = array_values(
                array_filter($accepted, static fn(string $name): bool => $name !== $problem['name']),
            );
        }

        $order = [];

        foreach ($accepted as $name) {
            self::place($name, $extends, $order);
        }

        return ['order' => $order, 'rejected' => $rejected];
    }

    /**
     * Returns every provider reached by following `extends` from `$name`.
     *
     * @param string $name Provider whose `extends` are followed.
     * @param list<string> $names Providers still accepted; they bound how far `extends` is followed.
     * @param array<string, list<string>> $extends Providers each provider layers on, keyed by provider name.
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
     * @param array<string, list<string>> $extends Providers each provider layers on, keyed by provider name.
     *
     * @return array{name: string, reason: string}|null Provider to reject and why, or `null` when every `extends` can
     * be honored.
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

    /**
     * Appends `$name` to `$order` after the providers it extends.
     *
     * @param string $name Provider to place.
     * @param array<string, list<string>> $extends Providers each provider layers on, keyed by provider name; free of
     * cycles among the providers being placed, which {@see self::firstProblem()} rejects first.
     * @param list<string> $order Providers placed so far, extended in place.
     */
    private static function place(string $name, array $extends, array &$order): void
    {
        if (in_array($name, $order, true)) {
            return;
        }

        foreach ($extends[$name] ?? [] as $base) {
            self::place($base, $extends, $order);
        }

        $order[] = $name;
    }
}
