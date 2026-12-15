<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use LogicException;
use PHPForge\Scaffold\Console\Message;
use PHPForge\Scaffold\Tests\Console\MessageTest;

use function array_keys;
use function implode;

/**
 * Data provider for {@see MessageTest} test cases.
 */
final class ConsoleMessageProvider
{
    /**
     * Returns every console message case with its arguments and pinned literal.
     *
     * @throws LogicException when a case has no pinned literal, or a literal has no case.
     *
     * @return iterable<string, array{Message, list<int|string>, string}>
     */
    public static function cases(): iterable
    {
        $literals = self::literals();

        foreach (Message::cases() as $case) {
            yield $case->name => [
                $case,
                ...$literals[$case->name] ?? throw new LogicException("Case '{$case->name}' has no pinned literal."),
            ];

            unset($literals[$case->name]);
        }

        if ($literals !== []) {
            throw new LogicException(
                'Literals without a case: ' . implode(', ', array_keys($literals)) . '.',
            );
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shellArguments(): iterable
    {
        yield 'package name' => [
            'p/runtime',
            'p/runtime',
        ];
        yield 'space' => [
            'front end',
            "'front end'",
        ];
        yield 'single quote' => [
            "it's",
            "'it'\\''s'",
        ];
        yield 'expansion' => [
            '$HOME',
            "'\$HOME'",
        ];
        yield 'empty' => [
            '',
            "''",
        ];
        yield 'final line ending' => [
            "front\n",
            "'front\n'",
        ];
    }

    /**
     * @return array<string, array{list<int|string>, string}>
     */
    private static function literals(): array
    {
        return [
            'ADD_ALLOWED_NOT_LIST' => [
                ['p/a'],
                '[scaffold] Cannot list "p/a": extra.scaffold.allowed-packages is not a list in composer.json.',
            ],
            'ADD_EXTENDS_NOT_ALLOWED' => [
                [
                    'p/layer',
                    'p/base',
                    'p/base',
                ],
                '[scaffold] "p/layer" extends "p/base", which is not in extra.scaffold.allowed-packages; run '
                . '"vendor/bin/scaffold add p/base --yes" first.',
            ],
            'ADD_NOT_A_PROVIDER' => [
                ['p/a'],
                '[scaffold] "p/a" declares no scaffold manifest, so there is nothing to add.',
            ],
            'ADD_NOT_INSTALLED' => [
                [
                    'p/a',
                    'p/a',
                ],
                '[scaffold] "p/a" is not installed; run "composer require p/a" first.',
            ],
            'ADD_NOTHING_TO_ADD' => [
                ['p/a'],
                '[scaffold] "p/a" is already allowed and composer.json holds what it contributes.',
            ],
            'ADD_PLUGIN' => [
                [
                    'p/a',
                    'x/plugin',
                ],
                '[scaffold] "p/a" asks Composer to allow the plugin "x/plugin" (config.allow-plugins).',
            ],
            'ADD_REQUIREMENT_ELSEWHERE' => [
                [
                    'x/tool',
                    'require-dev',
                    'p/a',
                    'require',
                ],
                '[scaffold] composer.json already holds "x/tool" in "require-dev"; "p/a" asks for it in "require" and '
                . 'it is not moved.',
            ],
            'ADD_REQUIREMENTS_ADDED' => [
                ['x/new, x/dev'],
                '[scaffold] composer.json requires new packages (x/new, x/dev); run "composer update" to install them.',
            ],
            'ADD_VALUE_KEPT' => [
                [
                    'scripts.build',
                    'p/a',
                ],
                '[scaffold] composer.json keeps its own "scripts.build"; the value "p/a" contributes is not taken.',
            ],
            'COMMAND_CWD_UNRESOLVABLE' => [
                [],
                '[scaffold] Unable to determine current working directory.',
            ],
            'COMMAND_FILE_ERROR' => [
                [
                    'a.txt',
                    'Stub not found: "/vendor/p/a/stubs/a.txt".',
                ],
                '[scaffold] "a.txt": Stub not found: "/vendor/p/a/stubs/a.txt".',
            ],
            'COMMAND_FILE_NOT_TRACKED' => [
                ['a.txt'],
                '[scaffold] "a.txt" is not tracked in scaffold-lock.json.',
            ],
            'COMMAND_MANIFEST_NOT_FOUND' => [
                [
                    'composer.json',
                    '/project',
                ],
                '[scaffold] No composer.json found in "/project" or any parent directory.',
            ],
            'COMMAND_PROVIDER_NOT_ALLOWED' => [
                [
                    'a.txt',
                    'p/a',
                ],
                '[scaffold] "a.txt": provider "p/a" is not in extra.scaffold.allowed-packages; skipped.',
            ],
            'COMMAND_UNSAFE_ENTRY' => [
                [
                    '../a.txt',
                    'Destination path "../a.txt" contains a traversal segment.',
                ],
                '[scaffold] Unsafe lock entry for "../a.txt": Destination path "../a.txt" contains a traversal '
                . 'segment.',
            ],
            'COMMAND_WORKING_DIR_NOT_FOUND' => [
                ['/missing'],
                '[scaffold] Working directory "/missing" does not exist.',
            ],
            'CONTRIBUTIONS_PROVIDER_UNREADABLE' => [
                [
                    'p/a',
                    'p/b',
                    'p/a',
                    'p/b',
                ],
                '[scaffold] "p/a" cannot change while "p/b" is allowed but not installed or cannot be read, since it may '
                . 'need what "p/a" contributes; run "composer require p/b" or repair its manifest, or check '
                . 'extra.scaffold.allowed-packages, then run the command again.',
            ],
            'DIFF_CREATED_EMPTY' => [
                ['a.txt'],
                '[scaffold] a.txt: would be created empty.',
            ],
            'DIFF_EJECTED' => [
                ['a.txt'],
                '[scaffold] a.txt: ejected; scaffold does not manage it (see reapply --force).',
            ],
            'DIFF_LINE_ENDINGS_ONLY' => [
                ['a.txt'],
                '[scaffold] a.txt: differs only in line endings.',
            ],
            'DIFF_MANIFEST_NOT_LOADED' => [
                [
                    'a.txt',
                    'p/a',
                ],
                '[scaffold] "a.txt": the manifest of provider "p/a" could not be loaded; skipped.',
            ],
            'DIFF_NO_CHANGES' => [
                ['a.txt'],
                '[scaffold] a.txt: no changes.',
            ],
            'DIFF_ORPHAN' => [
                ['a.txt'],
                '[scaffold] a.txt: orphan; no allowed provider ships it anymore.',
            ],
            'DIFF_PREVIEW_HEADER' => [
                [
                    'a.txt',
                    'replace',
                    'p/a',
                    '',
                ],
                '[scaffold] a.txt (replace, p/a): changes applying the provider would make',
            ],
            'DIFF_TARGET_AMBIGUOUS' => [
                [],
                '[scaffold] Pass either a file or --all.',
            ],
            'EJECT_ALREADY_EJECTED' => [
                ['a.txt'],
                '[scaffold] "a.txt" is already ejected.',
            ],
            'EJECT_CONFIRMATION_REQUIRED' => [
                ['a.txt'],
                '[scaffold] Would eject "a.txt": it will not be managed until reapplied with --force. Run with --yes '
                . 'to confirm.',
            ],
            'EJECT_EJECTED' => [
                ['a.txt'],
                '[scaffold] Ejected "a.txt": it will not be managed until reapplied with --force. The file was not '
                . 'deleted from disk.',
            ],
            'FRAGMENT_COMMAND' => [
                ['sync'],
                'sync: ',
            ],
            'FRAGMENT_CONFLICT' => [
                [],
                'conflict',
            ],
            'FRAGMENT_CONFLICTS' => [
                [],
                'conflicts',
            ],
            'FRAGMENT_CONFLICT_FILE' => [
                [],
                'file has',
            ],
            'FRAGMENT_CONFLICT_FILES' => [
                [],
                'files have',
            ],
            'FRAGMENT_COUNT' => [
                [
                    2,
                    'synced',
                ],
                '2 synced',
            ],
            'FRAGMENT_COUNT_UNCHANGED' => [
                [8],
                '8 unchanged',
            ],
            'FRAGMENT_COUNT_WRITTEN' => [
                [
                    3,
                    'files',
                ],
                '3 files written',
            ],
            'FRAGMENT_DRY_RUN' => [
                [],
                ' --dry-run',
            ],
            'FRAGMENT_ENTRIES_LACK' => [
                [],
                'entries lack',
            ],
            'FRAGMENT_ENTRY_LACKS' => [
                [],
                'entry lacks',
            ],
            'FRAGMENT_ERROR' => [
                [],
                'error',
            ],
            'FRAGMENT_ERRORS' => [
                [],
                'errors',
            ],
            'FRAGMENT_FILE' => [
                [],
                'file',
            ],
            'FRAGMENT_FILES' => [
                [],
                'files',
            ],
            'FRAGMENT_ORPHAN' => [
                [],
                'orphan',
            ],
            'FRAGMENT_OUTDATED' => [
                [],
                'outdated',
            ],
            'FRAGMENT_PARENTHESIZED' => [
                ['modified'],
                ' (modified)',
            ],
            'FRAGMENT_PRESERVE_PREVIEW' => [
                [],
                ' (preserve: applied only with reapply --force)',
            ],
            'FRAGMENT_UNKNOWN_PROVIDER' => [
                [],
                '?',
            ],
            'FRAGMENT_USER_MODIFIED_PREVIEW' => [
                [],
                ' (user-modified: scaffold skips it; use reapply --force)',
            ],
            'FRAGMENT_WARNING' => [
                [],
                'warning',
            ],
            'FRAGMENT_WARNINGS' => [
                [],
                'warnings',
            ],
            'FRAGMENT_WOULD_BE_WRITTEN' => [
                [],
                'would be written',
            ],
            'FRAGMENT_WRITTEN' => [
                [],
                'written',
            ],
            'PROVIDERS_NONE' => [
                [],
                '[scaffold] No providers tracked in scaffold-lock.json.',
            ],
            'PRUNE_DELETED' => [
                [
                    'a.txt',
                    '',
                ],
                '[scaffold] Deleted "a.txt".',
            ],
            'PRUNE_DIRECTORY_REMOVE_FAILED' => [
                ['/project/config'],
                '[scaffold] Could not remove empty directory "/project/config".',
            ],
            'PRUNE_DRY_RUN_SUMMARY' => [
                [
                    2,
                    1,
                    0,
                    'errors',
                ],
                '[scaffold] prune --dry-run: 2 would be removed, 1 would be kept (modified), 0 errors; run with '
                . '--force to apply.',
            ],
            'PRUNE_ENTRY_DROPPED' => [
                [
                    'a.txt',
                    'missing',
                ],
                '[scaffold] Dropped the entry of "a.txt" (missing).',
            ],
            'PRUNE_FILE_DELETE_FAILED' => [
                ['/project/a.txt'],
                '[scaffold] Could not delete "/project/a.txt".',
            ],
            'PRUNE_KEPT' => [
                [
                    'a.txt',
                    'modified',
                ],
                '[scaffold] Kept "a.txt" (modified); it is yours now and no longer tracked.',
            ],
            'PRUNE_NO_ORPHANS' => [
                [],
                '[scaffold] No orphaned files.',
            ],
            'PRUNE_SUMMARY' => [
                [
                    2,
                    1,
                    0,
                    'errors',
                ],
                '[scaffold] prune: 2 removed, 1 kept (modified), 0 errors.',
            ],
            'REAPPLY_ALREADY_UP_TO_DATE' => [
                ['a.txt'],
                '[scaffold] "a.txt" is already up to date.',
            ],
            'REAPPLY_APPLIED' => [
                ['a.txt'],
                '[scaffold] Reapplied "a.txt".',
            ],
            'REAPPLY_EJECTED' => [
                ['a.txt'],
                '[scaffold] "a.txt" is ejected. Use --force to manage it again.',
            ],
            'REAPPLY_FAILED' => [
                [
                    'a.txt',
                    'Could not write "/project/a.txt".',
                ],
                '[scaffold] Could not reapply "a.txt": Could not write "/project/a.txt". Skipping.',
            ],
            'REAPPLY_MERGED' => [
                ['a.txt'],
                '[scaffold] Merged the provider update into "a.txt".',
            ],
            'REAPPLY_MERGED_WITH_CONFLICTS' => [
                [
                    'a.txt', 2,
                    'conflicts',
                ],
                '[scaffold] Merged the provider update into "a.txt" with 2 conflicts; resolve the markers in the file.',
            ],
            'REAPPLY_MERGE_FAILED' => [
                ['a.txt'],
                '[scaffold] Could not merge "a.txt": git is not available or refused the file. Skipping.',
            ],
            'REAPPLY_MERGE_NO_BASE' => [
                ['a.txt'],
                '[scaffold] "a.txt" is user-modified and the version scaffold wrote is not in ".scaffold/base" or in '
                . 'the git history. Use --force to overwrite.',
            ],
            'REAPPLY_MERGE_NOTHING' => [
                ['a.txt'],
                '[scaffold] "a.txt" is user-modified and its provider stub did not change.',
            ],
            'REAPPLY_MERGE_WOULD_CONFLICT' => [
                [
                    'a.txt',
                    2,
                    'conflicts',
                ],
                '[scaffold] Merging the provider update into "a.txt" would leave 2 conflicts to resolve.',
            ],
            'REAPPLY_MERGE_STRATEGY_UNKNOWN' => [
                [
                    'yaml',
                    '.gitignore',
                ],
                '[scaffold] Unknown merge strategy "yaml" for ".gitignore"; using the default for its name.',
            ],
            'REAPPLY_NO_MATCH' => [
                [],
                '[scaffold] No tracked files matched the given filter.',
            ],
            'REAPPLY_ORPHANED' => [
                ['a.txt'],
                '[scaffold] "a.txt" is orphaned; run "vendor/bin/scaffold prune" to review.',
            ],
            'REAPPLY_PRESERVE' => [
                ['a.txt'],
                '[scaffold] "a.txt" uses mode "preserve". Use --force to overwrite.',
            ],
            'REAPPLY_STUB_NOT_FOUND' => [
                ['/vendor/p/a/stubs/a.txt'],
                '[scaffold] Stub not found: "/vendor/p/a/stubs/a.txt". Skipping.',
            ],
            'REAPPLY_SUMMARY' => [
                [
                    '',
                    3,
                    'written',
                    7,
                    1,
                    ' (user-modified)',
                    0,
                    'errors',
                ],
                '[scaffold] reapply: 3 written, 7 unchanged, 1 skipped (user-modified), 0 errors.',
            ],
            'REAPPLY_UNSAFE_ENTRY' => [
                [
                    '../a.txt',
                    'Destination path "../a.txt" contains a traversal segment.',
                ],
                '[scaffold] Unsafe lock entry for "../a.txt": Destination path "../a.txt" contains a traversal '
                . 'segment. Skipping.',
            ],
            'REAPPLY_USER_MODIFIED' => [
                ['a.txt'],
                '[scaffold] "a.txt" is user-modified. Use --force to overwrite.',
            ],
            'REMOVE_CONTRIBUTION_LEFT' => [
                [
                    'scripts.build',
                    'p/a',
                ],
                '[scaffold] composer.json still holds "scripts.build", which "p/a" contributes; review it by hand.',
            ],
            'REMOVE_EXTENDED' => [
                [
                    'p/base',
                    'p/layer',
                    'p/layer',
                ],
                '[scaffold] "p/base" is extended by "p/layer"; run "vendor/bin/scaffold remove p/layer --yes" first.',
            ],
            'REMOVE_LAYER_EMPTY' => [
                ['p/runtime'],
                '[scaffold] The option "--layer" needs the name of a layer; leave it out to remove the provider '
                . '"p/runtime".',
            ],
            'REMOVE_LAYER_LAST' => [
                [
                    'p/runtime',
                    'nginx',
                    'p/runtime',
                ],
                '[scaffold] "p/runtime" ships its files only through layers and "nginx" is the only one the project '
                . 'takes; run "vendor/bin/scaffold remove p/runtime --yes" to remove the provider.',
            ],
            'REMOVE_LAYER_NOT_SELECTED' => [
                [
                    'apache',
                    'p/runtime',
                ],
                '[scaffold] The project takes no layer "apache" of "p/runtime".',
            ],
            'REMOVE_LAYER_REQUIRED' => [
                [
                    'vscode',
                    'runtime',
                    'p/runtime',
                    'vscode',
                ],
                '[scaffold] The layer "vscode" requires a layer of the group "runtime"; run "vendor/bin/scaffold '
                . 'remove p/runtime --layer=vscode --yes" first.',
            ],
            'REMOVE_NOT_ALLOWED' => [
                ['p/a'],
                '[scaffold] "p/a" is not in extra.scaffold.allowed-packages.',
            ],
            'REMOVE_REQUIREMENTS_RELEASED' => [
                [
                    'x/a, x/b',
                    'x/a x/b',
                ],
                '[scaffold] composer.json no longer requires x/a, x/b; run "composer update x/a x/b" so Composer '
                . 'uninstalls what nothing else requires.',
            ],
            'ROOT_CONFIRMATION_REQUIRED' => [
                [],
                '[scaffold] Nothing was written. Run with --yes to apply this change.',
            ],
            'ROOT_REQUIREMENTS_CHANGED' => [
                [
                    'x/a, x/b',
                    'x/a x/b',
                ],
                '[scaffold] composer.json requires x/a, x/b with another constraint; run "composer update x/a x/b" so '
                . 'Composer installs a version that matches it.',
            ],
            'ROOT_UPDATED' => [
                ['composer.json'],
                '[scaffold] Updated composer.json; run "composer update --lock" so composer.lock matches it.',
            ],
            'ROOT_UPDATED_WITH_REQUIREMENTS' => [
                ['composer.json'],
                '[scaffold] Updated composer.json.',
            ],
            'SCAFFOLD_ADOPTED_SKIPPED' => [
                ['a.txt'],
                '[scaffold] User-modified file skipped: "a.txt".',
            ],
            'SCAFFOLD_ALLOWED_ENTRY_IGNORED' => [
                [],
                '[scaffold] Non-string entry in allowed-packages ignored.',
            ],
            'SCAFFOLD_APPLY_FAILED' => [
                [
                    'a.txt',
                    'Could not write "/project/a.txt".',
                ],
                '[scaffold] Error applying "a.txt": Could not write "/project/a.txt".',
            ],
            'SCAFFOLD_AUTO_DISABLED' => [
                [],
                '[scaffold] Auto-scaffold disabled via "extra.scaffold.auto"; run "vendor/bin/scaffold sync" '
                . 'manually.',
            ],
            'SCAFFOLD_BASE_NOT_REMOVED' => [
                [
                    'a.txt',
                    'Could not remove "/project/.scaffold/base/a.txt".',
                ],
                '[scaffold] Could not remove the stored merge base of "a.txt": Could not remove '
                . '"/project/.scaffold/base/a.txt".',
            ],
            'SCAFFOLD_CONFIG_MISSING' => [
                [],
                '[scaffold] No extra.scaffold configuration found. Skipping scaffold.',
            ],
            'SCAFFOLD_CONFLICTS' => [
                [
                    2,
                    'files have',
                ],
                '[scaffold] 2 files have provider updates you have not taken (conflict); run "vendor/bin/scaffold '
                . 'diff --all".',
            ],
            'SCAFFOLD_NO_ALLOWED_PACKAGES' => [
                [],
                '[scaffold] No allowed-packages configured. Skipping scaffold.',
            ],
            'SCAFFOLD_ORPHAN_ENTRY' => [
                [
                    'a.txt',
                    'p/a',
                ],
                '[scaffold]   a.txt (p/a)',
            ],
            'SCAFFOLD_ORPHAN_HEADER' => [
                [
                    2,
                    'files',
                ],
                '[scaffold] 2 orphaned files no allowed provider ships anymore; run "vendor/bin/scaffold prune" to '
                . 'review.',
            ],
            'SCAFFOLD_ORPHAN_MORE' => [
                [3],
                '[scaffold]   ... and 3 more',
            ],
            'SCAFFOLD_OVERRIDE' => [
                [
                    'p/b',
                    2,
                    'files',
                    'p/a',
                ],
                '[scaffold] "p/b" overrides 2 files of "p/a" (last provider in allowed-packages wins).',
            ],
            'SCAFFOLD_PERMISSIONS_COPY_FAILED' => [
                [
                    '/vendor/p/a/stubs/bin/run',
                    '/project/bin/run',
                ],
                'Could not copy permissions from "/vendor/p/a/stubs/bin/run" to "/project/bin/run".',
            ],
            'SCAFFOLD_PREFIXED' => [
                ['User-modified file skipped: "a.txt".'],
                '[scaffold] User-modified file skipped: "a.txt".',
            ],
            'SCAFFOLD_PROVIDER_INSTALL_PATH_MISSING' => [
                ['p/a'],
                '[scaffold] Provider "p/a" has no install path (metapackage); skipping.',
            ],
            'SCAFFOLD_PROVIDER_MAPPINGS_EMPTY' => [
                ['p/a'],
                '[scaffold] Provider "p/a" produced no file mappings; check its copy[] entries and excludes.',
            ],
            'SCAFFOLD_PROVIDER_NOT_INSTALLED' => [
                ['p/a'],
                '[scaffold] Provider "p/a" is allowed but not installed; check extra.scaffold.allowed-packages or '
                . 'require it.',
            ],
            'SCAFFOLD_PROVIDER_ROOT_OUTSIDE_VENDOR' => [
                ['p/a'],
                '[scaffold] Provider root for "p/a" resolves outside vendor dir; using default path.',
            ],
            'SCAFFOLD_SELECTION_COMPLETE' => [
                [
                    'p/runtime',
                    '--layer=<runtime> --layer=<debug>',
                    'p/runtime',
                    'runtime (nginx, frankenphp), debug (xdebug)',
                ],
                '[scaffold] Run "vendor/bin/scaffold add p/runtime --layer=<runtime> --layer=<debug> --yes" with a layer '
                . 'of each group the selection of "p/runtime" requires: runtime (nginx, frankenphp), debug (xdebug).',
            ],
            'SCAFFOLD_SELECTION_REPAIR' => [
                [
                    'p/runtime',
                    'gone',
                    'gone',
                    'p/runtime',
                ],
                '[scaffold] Run "vendor/bin/scaffold remove p/runtime --layer=gone --yes" to take the layer "gone" out '
                . 'of the selection of "p/runtime".',
            ],
            'SCAFFOLD_SELECTION_REPLACE' => [
                [
                    'p/runtime',
                    'nginx, frankenphp',
                    'gone',
                    'p/runtime',
                ],
                '[scaffold] Run "vendor/bin/scaffold add p/runtime --layer=<name> --yes" with one of nginx, frankenphp to '
                . 'take the place of the layer "gone" in the selection of "p/runtime".',
            ],
            'SCAFFOLD_SUMMARY' => [
                [
                    '',
                    '3 files written, 8 unchanged, 1 conflict, 1 warning',
                ],
                '[scaffold] 3 files written, 8 unchanged, 1 conflict, 1 warning.',
            ],
            'SCAFFOLD_UNTRACKED_OVERWRITTEN' => [
                ['a.txt', 'a.txt'],
                'Overwrote untracked existing file "a.txt"; review it with git diff or run "scaffold eject a.txt '
                . '--yes" to keep your version.',
            ],
            'SCAFFOLD_USER_MODIFIED_SKIPPED' => [
                ['a.txt'],
                'User-modified file skipped: "a.txt".',
            ],
            'SCAFFOLD_VENDOR_DIR_UNRESOLVABLE' => [
                [],
                '[scaffold] Unable to resolve vendor-dir from Composer config; aborting scaffold.',
            ],
            'STATUS_FORMAT_UNKNOWN' => [
                ['xml'],
                '[scaffold] Unknown format "xml"; use "table" or "json".',
            ],
            'STATUS_NO_FILES' => [
                [],
                '[scaffold] No files tracked in scaffold-lock.json.',
            ],
            'STATUS_OWNER_CHANGE' => [
                [
                    'p/a',
                    'p/b',
                ],
                'p/a -> p/b',
            ],
            'STATUS_PROVIDER_DRIFT' => [
                [
                    'p/a',
                    '1.0.0',
                    '1.1.0',
                ],
                '[scaffold] p/a: lock 1.0.0, installed 1.1.0 (run composer install).',
            ],
            'STATUS_STUB_HASH_MISSING' => [
                [
                    2,
                    'entries lack',
                ],
                '[scaffold] 2 entries lack stub-hash; run composer install to refresh.',
            ],
            'STATUS_SUMMARY' => [
                [
                    3,
                    'files',
                    '2 synced, 1 modified',
                ],
                '[scaffold] 3 files: 2 synced, 1 modified.',
            ],
            'SYNC_ABORTED' => [
                ['Could not write lock file "/project/scaffold-lock.json".'],
                '[scaffold] Sync aborted: Could not write lock file "/project/scaffold-lock.json".',
            ],
            'SYNC_DRY_RUN_SUMMARY' => [
                [
                    2,
                    'files',
                    5,
                    1,
                    0,
                    'errors',
                ],
                '[scaffold] sync --dry-run: 2 files would change, 5 unchanged, 1 orphan, 0 errors.',
            ],
            'SYNC_NO_ALLOWED_PACKAGES' => [
                [],
                '[scaffold] No allowed-packages configured. Nothing to sync.',
            ],
        ];
    }
}
