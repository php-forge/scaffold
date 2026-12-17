<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use PHPForge\Scaffold\Exception\Message;

/**
 * Data provider for {@see Message} test cases.
 */
final class MessageProvider
{
    /**
     * @phpstan-return array<string, array{Message, list<int|string>, string}>
     */
    public static function cases(): array
    {
        return [
            'BASE_REMOVE_FAILED' => [
                Message::BASE_REMOVE_FAILED,
                ['/project/.scaffold/base/a.txt'],
                'Could not remove "/project/.scaffold/base/a.txt".',
            ],
            'BASE_THROUGH_LINK' => [
                Message::BASE_THROUGH_LINK,
                ['.scaffold/base/a.txt'],
                'Stored base ".scaffold/base/a.txt" passes through a symbolic link.',
            ],
            'CONFIG_MANIFEST_INVALID_JSON' => [
                Message::CONFIG_MANIFEST_INVALID_JSON,
                ['/project/composer.json', 'Syntax error'],
                'Project manifest "/project/composer.json" is not valid JSON: Syntax error.',
            ],
            'CONFIG_MANIFEST_NOT_FOUND' => [
                Message::CONFIG_MANIFEST_NOT_FOUND,
                ['/project/composer.json'],
                'Project manifest "/project/composer.json" not found.',
            ],
            'CONFIG_MANIFEST_NOT_OBJECT' => [
                Message::CONFIG_MANIFEST_NOT_OBJECT,
                ['/project/composer.json'],
                'Project manifest "/project/composer.json" does not contain a JSON object.',
            ],
            'CONFIG_MANIFEST_UNREADABLE' => [
                Message::CONFIG_MANIFEST_UNREADABLE,
                ['/project/composer.json'],
                'Could not read project manifest "/project/composer.json".',
            ],
            'CONFIG_SCAFFOLD_INVALID' => [
                Message::CONFIG_SCAFFOLD_INVALID,
                [
                    'extra.scaffold.ignore',
                    'a list of non-empty paths or glob patterns',
                ],
                'extra.scaffold.ignore in composer.json must be a list of non-empty paths or glob patterns.',
            ],
            'FILESYSTEM_FAILED' => [
                Message::FILESYSTEM_FAILED,
                ['Could not read "/project/a.txt".', 'file_get_contents(/project/a.txt): Failed to open stream'],
                'Could not read "/project/a.txt". Reason: file_get_contents(/project/a.txt): Failed to open stream.',
            ],
            'LOCK_CONFLICT_MARKERS' => [
                Message::LOCK_CONFLICT_MARKERS,
                ['/project/scaffold-lock.json', 'Syntax error'],
                'Lock file "/project/scaffold-lock.json" contains Git conflict markers and is not valid JSON '
                . '(Syntax error). Resolve the merge conflict and run the command again.',
            ],
            'LOCK_ENCODE_FAILED' => [
                Message::LOCK_ENCODE_FAILED,
                ['/project/scaffold-lock.json', 'Malformed UTF-8 characters, possibly incorrectly encoded'],
                'Could not encode lock file "/project/scaffold-lock.json": Malformed UTF-8 characters, possibly '
                . 'incorrectly encoded.',
            ],
            'LOCK_HASH_FAILED' => [
                Message::LOCK_HASH_FAILED,
                ['/project/a.txt'],
                'Could not hash file "/project/a.txt".',
            ],
            'LOCK_INVALID' => [
                Message::LOCK_INVALID,
                [
                    '/project/scaffold-lock.json',
                    'files."a.txt".mode',
                    'append, prepend, preserve or replace',
                ],
                'Lock file "/project/scaffold-lock.json" is not valid: files."a.txt".mode must be append, prepend, preserve '
                . 'or replace.',
            ],
            'LOCK_INVALID_JSON' => [
                Message::LOCK_INVALID_JSON,
                ['/project/scaffold-lock.json', 'Syntax error'],
                'Lock file "/project/scaffold-lock.json" is not valid JSON: Syntax error.',
            ],
            'LOCK_NOT_OBJECT' => [
                Message::LOCK_NOT_OBJECT,
                ['/project/scaffold-lock.json'],
                'Lock file "/project/scaffold-lock.json" does not contain a valid JSON object.',
            ],
            'LOCK_UNREADABLE' => [
                Message::LOCK_UNREADABLE,
                ['/project/scaffold-lock.json'],
                'Could not read lock file "/project/scaffold-lock.json".',
            ],
            'LOCK_UNWRITABLE' => [
                Message::LOCK_UNWRITABLE,
                ['/project/scaffold-lock.json'],
                'Could not write lock file "/project/scaffold-lock.json".',
            ],
            'MANIFEST_LAYER_COLLISION' => [
                Message::MANIFEST_LAYER_COLLISION,
                [
                    'nginx',
                    'vscode',
                    'compose.yaml',
                ],
                'The layers "nginx" and "vscode" both ship "compose.yaml"; two layers ship one file only when both add '
                . 'to it in the "append" or "prepend" mode.',
            ],
            'MANIFEST_LAYER_COMPOSER_CONFLICT' => [
                Message::MANIFEST_LAYER_COMPOSER_CONFLICT,
                [
                    'nginx',
                    'vscode',
                    'scripts.serve',
                ],
                'The layers "nginx" and "vscode" contribute different values to "scripts.serve" of composer.json.',
            ],
            'MANIFEST_LAYER_GROUP_INVALID' => [
                Message::MANIFEST_LAYER_GROUP_INVALID,
                ['nginx'],
                'Manifest layer "nginx" has a "group" that is not a non-empty string.',
            ],
            'MANIFEST_LAYER_GROUP_MANY' => [
                Message::MANIFEST_LAYER_GROUP_MANY,
                [
                    'nginx',
                    'apache',
                    'runtime',
                ],
                'The project selects the layers "nginx" and "apache" of the group "runtime"; select at most one layer '
                . 'of a group.',
            ],
            'MANIFEST_LAYER_GROUP_MISSING' => [
                Message::MANIFEST_LAYER_GROUP_MISSING,
                [
                    'vscode',
                    'runtime',
                    'nginx, apache',
                ],
                'The layer "vscode" requires a layer of the group "runtime"; select one of: nginx, apache.',
            ],
            'MANIFEST_LAYER_GROUP_UNKNOWN' => [
                Message::MANIFEST_LAYER_GROUP_UNKNOWN,
                [
                    'vscode',
                    'runtime',
                ],
                'Manifest layer "vscode" requires the group "runtime", which no layer declares.',
            ],
            'MANIFEST_LAYER_INVALID' => [
                Message::MANIFEST_LAYER_INVALID,
                ['bootstrap'],
                'Manifest layer "bootstrap" must be an object.',
            ],
            'MANIFEST_LAYER_KEY_UNKNOWN' => [
                Message::MANIFEST_LAYER_KEY_UNKNOWN,
                [
                    'vscode',
                    'mode',
                    'composer, copy, group',
                ],
                'Manifest layer "vscode" contains unknown key "mode". Allowed keys: composer, copy, group.',
            ],
            'MANIFEST_LAYER_MAP_CONFLICT' => [
                Message::MANIFEST_LAYER_MAP_CONFLICT,
                [
                    'nginx',
                    'vscode',
                    '.gitignore',
                    'modes',
                ],
                'The layers "nginx" and "vscode" declare different values for the pattern ".gitignore" of "modes".',
            ],
            'MANIFEST_LAYER_NONE' => [
                Message::MANIFEST_LAYER_NONE,
                ['bootstrap'],
                'The project selects the layer "bootstrap" of a provider that declares no layers.',
            ],
            'MANIFEST_LAYER_REQUIRED' => [
                Message::MANIFEST_LAYER_REQUIRED,
                ['apache, nginx'],
                'The provider ships its files through layers; select one of: apache, nginx.',
            ],
            'MANIFEST_LAYER_REQUIREMENT_CONFLICT' => [
                Message::MANIFEST_LAYER_REQUIREMENT_CONFLICT,
                [
                    'nginx',
                    'xdebug',
                    'x/tool',
                ],
                'The layers "nginx" and "xdebug" require "x/tool" in "require" and in "require-dev" of composer.json; '
                . 'a package is required in one section.',
            ],
            'MANIFEST_LAYER_RECOMMENDED_INVALID' => [
                Message::MANIFEST_LAYER_RECOMMENDED_INVALID,
                ['bootstrap'],
                'Manifest layer "bootstrap" has a "recommended" that is not true or false.',
            ],
            'MANIFEST_LAYER_RECOMMENDED_MANY' => [
                Message::MANIFEST_LAYER_RECOMMENDED_MANY,
                ['bootstrap, plain'],
                'Manifest "layers" recommends more than one layer (bootstrap, plain); a provider recommends at most '
                . 'one.',
            ],
            'MANIFEST_LAYER_RECOMMENDED_MANY_GROUP' => [
                Message::MANIFEST_LAYER_RECOMMENDED_MANY_GROUP,
                [
                    'runtime',
                    'nginx, apache',
                ],
                'Manifest "layers" recommends more than one layer of the group "runtime" (nginx, apache); a group '
                . 'recommends at most one.',
            ],
            'MANIFEST_LAYER_REQUIRES_INVALID' => [
                Message::MANIFEST_LAYER_REQUIRES_INVALID,
                ['vscode'],
                'Manifest layer "vscode" has a "requires-groups" that is not a list of group names.',
            ],
            'MANIFEST_LAYER_REQUIRES_OWN_GROUP' => [
                Message::MANIFEST_LAYER_REQUIRES_OWN_GROUP,
                [
                    'vscode',
                    'ide',
                ],
                'Manifest layer "vscode" requires its own group "ide"; a layer can only require another group.',
            ],
            'MANIFEST_LAYER_SUMMARY_INVALID' => [
                Message::MANIFEST_LAYER_SUMMARY_INVALID,
                ['bootstrap'],
                'Manifest layer "bootstrap" has a "summary" that is not a string.',
            ],
            'MANIFEST_LAYER_TOOLS_INVALID' => [
                Message::MANIFEST_LAYER_TOOLS_INVALID,
                ['bootstrap'],
                'Manifest layer "bootstrap" has a "requires-tools" that is not a list of executable names.',
            ],
            'MANIFEST_LAYER_UNGROUPED_MANY' => [
                Message::MANIFEST_LAYER_UNGROUPED_MANY,
                [
                    'bootstrap',
                    'plain',
                ],
                'The project selects the layers "bootstrap" and "plain", which declare no group; select at most one '
                . 'layer without a group.',
            ],
            'MANIFEST_LAYER_UNKNOWN' => [
                Message::MANIFEST_LAYER_UNKNOWN,
                [
                    'tailwind',
                    'apache, nginx',
                ],
                'The provider has no layer "tailwind". Available layers: apache, nginx.',
            ],
            'MANIFEST_LAYERS_NOT_OBJECT' => [
                Message::MANIFEST_LAYERS_NOT_OBJECT,
                [],
                'Manifest "layers" must be an object that maps a layer name to its manifest.',
            ],
            'MANIFEST_COPY_EMPTY' => [
                Message::MANIFEST_COPY_EMPTY,
                [],
                'Manifest "copy" must declare at least one path.',
            ],
            'MANIFEST_COPY_ENTRY_INVALID' => [
                Message::MANIFEST_COPY_ENTRY_INVALID,
                [],
                'Manifest "copy" entries must be either a string or an object with "from" and "to" keys.',
            ],
            'MANIFEST_COPY_ENTRY_NOT_FOUND' => [
                Message::MANIFEST_COPY_ENTRY_NOT_FOUND,
                ['missing-dir', '/vendor/p/a'],
                'Scaffold copy entry "missing-dir" does not exist under provider root "/vendor/p/a".',
            ],
            'MANIFEST_COPY_MISSING' => [
                Message::MANIFEST_COPY_MISSING,
                [],
                'Manifest is missing required key "copy" or it is not an array; a provider that ships its files only '
                . 'through "layers" may leave "copy" out.',
            ],
            'MANIFEST_COPY_NOT_LIST' => [
                Message::MANIFEST_COPY_NOT_LIST,
                [],
                'Manifest "copy" must be a sequential list of entries, not an associative object.',
            ],
            'MANIFEST_ENTRY_ABSOLUTE' => [
                Message::MANIFEST_ENTRY_ABSOLUTE,
                [
                    'copy',
                    '/etc',
                ],
                'Manifest "copy" entry "/etc" must be a relative path.',
            ],
            'MANIFEST_ENTRY_EMPTY' => [
                Message::MANIFEST_ENTRY_EMPTY,
                ['exclude'],
                'Manifest "exclude" entries must be non-empty strings.',
            ],
            'MANIFEST_ENTRY_TRAVERSAL' => [
                Message::MANIFEST_ENTRY_TRAVERSAL,
                [
                    'modes',
                    '../escape',
                ],
                'Manifest "modes" entry "../escape" must not contain path traversal segments.',
            ],
            'MANIFEST_EXCLUDE_NOT_ARRAY' => [
                Message::MANIFEST_EXCLUDE_NOT_ARRAY,
                [],
                'Manifest "exclude" must be an array when present.',
            ],
            'MANIFEST_EXTENDS_CYCLE' => [
                Message::MANIFEST_EXTENDS_CYCLE,
                ['p/layer'],
                'Manifest "extends" forms a cycle through "p/layer".',
            ],
            'MANIFEST_EXTENDS_NOT_LIST' => [
                Message::MANIFEST_EXTENDS_NOT_LIST,
                [],
                'Manifest "extends" must be a list of provider names when present.',
            ],
            'MANIFEST_EXTENDS_UNAVAILABLE' => [
                Message::MANIFEST_EXTENDS_UNAVAILABLE,
                ['p/base'],
                'Manifest "extends" names "p/base", which has no usable manifest: it must be allowed, installed and load '
                . 'without errors.',
            ],
            'MANIFEST_COMPOSER_NOT_OBJECT' => [
                Message::MANIFEST_COMPOSER_NOT_OBJECT,
                [],
                'Manifest "composer" must be an object of composer.json sections when present.',
            ],
            'MANIFEST_COMPOSER_REQUIREMENT_INVALID' => [
                Message::MANIFEST_COMPOSER_REQUIREMENT_INVALID,
                [
                    'require',
                    'a/b',
                ],
                'Manifest "composer" section "require" must give "a/b" a version constraint as a non-empty string.',
            ],
            'MANIFEST_COMPOSER_SCAFFOLD_FORBIDDEN' => [
                Message::MANIFEST_COMPOSER_SCAFFOLD_FORBIDDEN,
                [],
                'Manifest "composer" must not contribute "extra.scaffold": only the project decides which providers '
                . 'are allowed.',
            ],
            'MANIFEST_COMPOSER_SECTION_NOT_OBJECT' => [
                Message::MANIFEST_COMPOSER_SECTION_NOT_OBJECT,
                ['scripts'],
                'Manifest "composer" section "scripts" must be an object.',
            ],
            'MANIFEST_COMPOSER_SECTION_UNKNOWN' => [
                Message::MANIFEST_COMPOSER_SECTION_UNKNOWN,
                [
                    'require',
                    'autoload, config',
                ],
                'Manifest "composer" contains unknown section "require". Allowed sections: autoload, config.',
            ],
            'MANIFEST_GROUP_INVALID' => [
                Message::MANIFEST_GROUP_INVALID,
                ['extensions'],
                'Manifest group "extensions" must be an object.',
            ],
            'MANIFEST_GROUP_KEY_UNKNOWN' => [
                Message::MANIFEST_GROUP_KEY_UNKNOWN,
                [
                    'extensions',
                    'many',
                ],
                'Manifest group "extensions" contains unknown key "many". Allowed keys: multiple, summary.',
            ],
            'MANIFEST_GROUP_MULTIPLE_INVALID' => [
                Message::MANIFEST_GROUP_MULTIPLE_INVALID,
                ['extensions'],
                'Manifest group "extensions" has a "multiple" that is not true or false.',
            ],
            'MANIFEST_GROUP_SUMMARY_INVALID' => [
                Message::MANIFEST_GROUP_SUMMARY_INVALID,
                ['extensions'],
                'Manifest group "extensions" has a "summary" that is not a non-empty string.',
            ],
            'MANIFEST_GROUP_UNDECLARED' => [
                Message::MANIFEST_GROUP_UNDECLARED,
                ['extensions'],
                'Manifest "groups" names the group "extensions", which no layer declares.',
            ],
            'MANIFEST_GROUPS_NOT_OBJECT' => [
                Message::MANIFEST_GROUPS_NOT_OBJECT,
                [],
                'Manifest "groups" must be an object that maps a group name to its settings.',
            ],
            'MANIFEST_KEY_UNKNOWN' => [
                Message::MANIFEST_KEY_UNKNOWN,
                [
                    'mode',
                    'composer, copy, exclude, extends, groups, layers, merge, modes, remove',
                ],
                'Manifest contains unknown key "mode". Allowed keys: composer, copy, exclude, extends, groups, layers, merge, '
                . 'modes, remove.',
            ],
            'MANIFEST_MAP_NOT_OBJECT' => [
                Message::MANIFEST_MAP_NOT_OBJECT,
                ['merge'],
                'Manifest "merge" must be an object when present.',
            ],
            'MANIFEST_MAP_VALUE_INVALID' => [
                Message::MANIFEST_MAP_VALUE_INVALID,
                [
                    'modes',
                    'config/*.php',
                    'mode',
                    'copy',
                    'append, prepend, preserve, replace',
                ],
                'Manifest "modes" value for pattern "config/*.php" has invalid mode "copy". Allowed: append, prepend, '
                . 'preserve, replace.',
            ],
            'MANIFEST_MAP_VALUE_NOT_STRING' => [
                Message::MANIFEST_MAP_VALUE_NOT_STRING,
                [
                    'merge',
                    '.gitignore',
                ],
                'Manifest "merge" value for pattern ".gitignore" must be a string.',
            ],
            'MANIFEST_PROVIDER_FILE_NOT_FOUND' => [
                Message::MANIFEST_PROVIDER_FILE_NOT_FOUND,
                [
                    'p/a',
                    'composer.json',
                    '/vendor/p/a/composer.json',
                ],
                'Provider "p/a": composer.json not found at "/vendor/p/a/composer.json".',
            ],
            'MANIFEST_PROVIDER_FILE_NOT_OBJECT' => [
                Message::MANIFEST_PROVIDER_FILE_NOT_OBJECT,
                [
                    'p/a',
                    'manifest file',
                    '/vendor/p/a/scaffold.json',
                ],
                'Provider "p/a": manifest file "/vendor/p/a/scaffold.json" must decode to an object.',
            ],
            'MANIFEST_PROVIDER_FILE_UNREADABLE' => [
                Message::MANIFEST_PROVIDER_FILE_UNREADABLE,
                [
                    'p/a',
                    'manifest file',
                    '/vendor/p/a/scaffold.json',
                ],
                'Provider "p/a": could not read manifest file "/vendor/p/a/scaffold.json".',
            ],
            'MANIFEST_REMOVE_NOT_LIST' => [
                Message::MANIFEST_REMOVE_NOT_LIST,
                [],
                'Manifest "remove" must be a list of destination paths or patterns when present.',
            ],
            'MANIFEST_REFERENCE_EMPTY' => [
                Message::MANIFEST_REFERENCE_EMPTY,
                ['p/a'],
                'Provider "p/a": "manifest" must be a non-empty string.',
            ],
            'MANIFEST_REFERENCE_NOT_RELATIVE' => [
                Message::MANIFEST_REFERENCE_NOT_RELATIVE,
                ['p/a'],
                'Provider "p/a": "manifest" must be a relative path inside the provider root.',
            ],
            'MODE_COPY_FAILED' => [
                Message::MODE_COPY_FAILED,
                [
                    '/vendor/p/a/stubs/a.txt',
                    '/project/a.txt',
                ],
                'Could not copy "/vendor/p/a/stubs/a.txt" to "/project/a.txt".',
            ],
            'MERGE_JSON_CONSUMER_INVALID' => [
                Message::MERGE_JSON_CONSUMER_INVALID,
                ['Syntax error'],
                'The file is not valid JSON, so it cannot be merged: Syntax error.',
            ],
            'MERGE_JSON_NUMBER_UNSUPPORTED' => [
                Message::MERGE_JSON_NUMBER_UNSUPPORTED,
                [],
                'The JSON document holds a number outside the range PHP can represent, so it cannot be merged without '
                . 'changing it.',
            ],
            'MERGE_JSON_PROVIDER_INVALID' => [
                Message::MERGE_JSON_PROVIDER_INVALID,
                ['Syntax error'],
                'The provider stub is not valid JSON, so it cannot be merged: Syntax error.',
            ],
            'MODE_DESTINATION_UNREADABLE' => [
                Message::MODE_DESTINATION_UNREADABLE,
                ['/project/a.txt'],
                'Could not read destination file "/project/a.txt".',
            ],
            'MODE_SOURCE_UNREADABLE' => [
                Message::MODE_SOURCE_UNREADABLE,
                ['/vendor/p/a/stubs/a.txt'],
                'Could not read source file "/vendor/p/a/stubs/a.txt".',
            ],
            'MODE_WRITE_FAILED' => [
                Message::MODE_WRITE_FAILED,
                ['/project/a.txt'],
                'Could not write to "/project/a.txt".',
            ],
            'PACKAGE_NOT_ALLOWED' => [
                Message::PACKAGE_NOT_ALLOWED,
                ['p/a'],
                'Package "p/a" is not authorized to scaffold files. Add it to extra.scaffold.allowed-packages.',
            ],
            'PATH_ABSOLUTE' => [
                Message::PATH_ABSOLUTE,
                [
                    'destination',
                    'C:example.txt',
                ],
                'Absolute path is not allowed in destination: "C:example.txt".',
            ],
            'PATH_DIRECTORY_CREATE_FAILED' => [
                Message::PATH_DIRECTORY_CREATE_FAILED,
                ['/project/config'],
                'Could not create directory "/project/config".',
            ],
            'PATH_PROJECT_ROOT_INACCESSIBLE' => [
                Message::PATH_PROJECT_ROOT_INACCESSIBLE,
                ['/missing'],
                'Project root does not exist or is not accessible: "/missing".',
            ],
            'PATH_PROVIDER_ROOT_INACCESSIBLE' => [
                Message::PATH_PROVIDER_ROOT_INACCESSIBLE,
                ['/missing'],
                'Provider root does not exist or is not accessible: "/missing".',
            ],
            'PATH_RESERVED' => [
                Message::PATH_RESERVED,
                ['scaffold-lock.json'],
                'Destination "scaffold-lock.json" is reserved for the scaffold lock file.',
            ],
            'PATH_RESERVED_MANIFEST' => [
                Message::PATH_RESERVED_MANIFEST,
                ['composer.json'],
                'Destination "composer.json" is the root manifest of the project; a provider contributes to it through '
                . 'the "composer" key of its manifest.',
            ],
            'PATH_SYMLINK_ESCAPE' => [
                Message::PATH_SYMLINK_ESCAPE,
                [
                    'Destination',
                    'link',
                ],
                'Destination path escapes the root via symlink: "link".',
            ],
            'PATH_SYMLINK_UNRESOLVABLE' => [
                Message::PATH_SYMLINK_UNRESOLVABLE,
                [
                    'Source',
                    'link.txt',
                ],
                'Source path is a symlink that cannot be resolved: "link.txt".',
            ],
            'PROVIDER_INSTALL_PATH_MISSING' => [
                Message::PROVIDER_INSTALL_PATH_MISSING,
                ['php-forge/meta'],
                'Provider "php-forge/meta" has no install path.',
            ],
            'REGEX_FAILED' => [
                Message::REGEX_FAILED,
                ['Backtrack limit exhausted'],
                'Regular expression failed: Backtrack limit exhausted.',
            ],
            'ROOT_FILES_NOT_RESTORED' => [
                Message::ROOT_FILES_NOT_RESTORED,
                [
                    'Could not write lock file "/project/scaffold-lock.json".',
                    'Could not write to "/project/.gitignore".',
                    '/project/composer.json',
                ],
                'Could not write lock file "/project/scaffold-lock.json". Could not write to "/project/.gitignore". '
                . 'Project manifest "/project/composer.json" was written back as it was; restore the other files the '
                . 'change rewrote from version control before running the command again.',
            ],
            'ROOT_MANIFEST_NOT_RESTORED' => [
                Message::ROOT_MANIFEST_NOT_RESTORED,
                [
                    'Could not write lock file "/project/scaffold-lock.json".',
                    'Could not write project manifest "/project/composer.json".',
                ],
                'Could not write lock file "/project/scaffold-lock.json". Could not write project manifest '
                . '"/project/composer.json". The project manifest keeps the change, which the lock does not match; '
                . 'restore it from version control before running the command again.',
            ],
            'ROOT_MANIFEST_RESTORED' => [
                Message::ROOT_MANIFEST_RESTORED,
                [
                    'Could not write lock file "/project/scaffold-lock.json".',
                    '/project/composer.json',
                ],
                'Could not write lock file "/project/scaffold-lock.json". Project manifest "/project/composer.json" was '
                . 'written back as it was, so nothing changed; run the command again once that is fixed.',
            ],
            'ROOT_MANIFEST_UNWRITABLE' => [
                Message::ROOT_MANIFEST_UNWRITABLE,
                ['/project/composer.json'],
                'Could not write project manifest "/project/composer.json".',
            ],
            'SCAFFOLD_ABORTED' => [
                Message::SCAFFOLD_ABORTED,
                ['Could not read lock file "/project/scaffold-lock.json".'],
                '[scaffold] Scaffolding aborted: Could not read lock file "/project/scaffold-lock.json".',
            ],
            'SCAFFOLD_FILES_FAILED' => [
                Message::SCAFFOLD_FILES_FAILED,
                [
                    2,
                    'files failed',
                ],
                '[scaffold] 2 files failed while scaffolding; see the messages above.',
            ],
            'SCAFFOLD_FRAGMENT_FAILED_FILE' => [
                Message::SCAFFOLD_FRAGMENT_FAILED_FILE,
                [],
                'file failed',
            ],
            'SCAFFOLD_FRAGMENT_FAILED_FILES' => [
                Message::SCAFFOLD_FRAGMENT_FAILED_FILES,
                [],
                'files failed',
            ],
            'SCAFFOLD_MANIFEST_LOAD_FAILED' => [
                Message::SCAFFOLD_MANIFEST_LOAD_FAILED,
                [
                    'p/a',
                    'Manifest "copy" must declare at least one path.',
                ],
                '[scaffold] Failed to load manifest for "p/a": Manifest "copy" must declare at least one path.',
            ],
            'SERVICE_CURRENT_FILE_UNREADABLE' => [
                Message::SERVICE_CURRENT_FILE_UNREADABLE,
                ['/project/a.txt'],
                'Could not read current file "/project/a.txt".',
            ],
            'SERVICE_STATUS_ENCODE_FAILED' => [
                Message::SERVICE_STATUS_ENCODE_FAILED,
                ['Malformed UTF-8 characters, possibly incorrectly encoded'],
                'Could not encode the status report: Malformed UTF-8 characters, possibly incorrectly encoded.',
            ],
            'SERVICE_STUB_NOT_FOUND' => [
                Message::SERVICE_STUB_NOT_FOUND,
                ['/vendor/p/a/stubs/a.txt'],
                'Stub not found: "/vendor/p/a/stubs/a.txt".',
            ],
            'SERVICE_STUB_UNREADABLE' => [
                Message::SERVICE_STUB_UNREADABLE,
                ['/vendor/p/a/stubs/a.txt'],
                'Could not read stub "/vendor/p/a/stubs/a.txt".',
            ],
        ];
    }
}
