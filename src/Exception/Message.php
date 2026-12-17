<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Exception;

use PHPForge\Scaffold\MessageTemplate;

/**
 * Represents the message templates of the exceptions thrown by the scaffold plugin.
 */
enum Message: string
{
    use MessageTemplate;

    /**
     * Error when the stored base of a merged file, or a directory it left empty, cannot be removed.
     */
    case BASE_REMOVE_FAILED = 'Could not remove "%s".';

    /**
     * Error when the path of a stored base passes through a symbolic link, where it is neither read nor written.
     */
    case BASE_THROUGH_LINK = 'Stored base "%s" passes through a symbolic link.';

    /**
     * Error when the project manifest is not valid JSON.
     */
    case CONFIG_MANIFEST_INVALID_JSON = 'Project manifest "%s" is not valid JSON: %s.';

    /**
     * Error when the project manifest does not exist.
     */
    case CONFIG_MANIFEST_NOT_FOUND = 'Project manifest "%s" not found.';

    /**
     * Error when the project manifest does not decode to a JSON object.
     */
    case CONFIG_MANIFEST_NOT_OBJECT = 'Project manifest "%s" does not contain a JSON object.';

    /**
     * Error when the project manifest cannot be read.
     */
    case CONFIG_MANIFEST_UNREADABLE = 'Could not read project manifest "%s".';

    /**
     * Error when a key of `extra.scaffold` in the project manifest does not hold what it must.
     */
    case CONFIG_SCAFFOLD_INVALID = '%s in composer.json must be %s.';

    /**
     * Error when a native filesystem call fails, followed by the PHP warning it raised.
     */
    case FILESYSTEM_FAILED = '%s Reason: %s.';

    /**
     * Error when the lock file holds Git conflict markers and is not valid JSON.
     */
    case LOCK_CONFLICT_MARKERS = 'Lock file "%s" contains Git conflict markers and is not valid JSON (%s). Resolve the '
        . 'merge conflict and run the command again.';

    /**
     * Error when the lock file contents cannot be encoded as JSON.
     */
    case LOCK_ENCODE_FAILED = 'Could not encode lock file "%s": %s.';

    /**
     * Error when a file cannot be hashed.
     */
    case LOCK_HASH_FAILED = 'Could not hash file "%s".';

    /**
     * Error when a key of the lock file does not hold what scaffold writes there.
     */
    case LOCK_INVALID = 'Lock file "%s" is not valid: %s must be %s.';

    /**
     * Error when the lock file is not valid JSON.
     */
    case LOCK_INVALID_JSON = 'Lock file "%s" is not valid JSON: %s.';

    /**
     * Error when the lock file does not decode to a JSON object.
     */
    case LOCK_NOT_OBJECT = 'Lock file "%s" does not contain a valid JSON object.';

    /**
     * Error when the lock file cannot be read.
     */
    case LOCK_UNREADABLE = 'Could not read lock file "%s".';

    /**
     * Error when the lock file cannot be written.
     */
    case LOCK_UNWRITABLE = 'Could not write lock file "%s".';

    /**
     * Error when the manifest `composer` key is not an object.
     */
    case MANIFEST_COMPOSER_NOT_OBJECT = 'Manifest "composer" must be an object of composer.json sections when present.';

    /**
     * Error when a requirement of the manifest `composer` key has no version constraint.
     */
    case MANIFEST_COMPOSER_REQUIREMENT_INVALID = 'Manifest "composer" section "%s" must give "%s" a version '
        . 'constraint as a non-empty string.';

    /**
     * Error when the manifest `composer` key contributes `extra.scaffold`.
     */
    case MANIFEST_COMPOSER_SCAFFOLD_FORBIDDEN = 'Manifest "composer" must not contribute "extra.scaffold": only the '
        . 'project decides which providers are allowed.';

    /**
     * Error when a section of the manifest `composer` key is not an object.
     */
    case MANIFEST_COMPOSER_SECTION_NOT_OBJECT = 'Manifest "composer" section "%s" must be an object.';

    /**
     * Error when the manifest `composer` key names a section a provider cannot contribute.
     */
    case MANIFEST_COMPOSER_SECTION_UNKNOWN = 'Manifest "composer" contains unknown section "%s". Allowed sections: %s.';

    /**
     * Error when the manifest `copy` list is empty.
     */
    case MANIFEST_COPY_EMPTY = 'Manifest "copy" must declare at least one path.';

    /**
     * Error when a manifest `copy` entry is neither a string nor a `from`/`to` object.
     */
    case MANIFEST_COPY_ENTRY_INVALID = 'Manifest "copy" entries must be either a string or an object with "from" and '
        . '"to" keys.';

    /**
     * Error when a manifest `copy` entry does not exist under the provider root.
     */
    case MANIFEST_COPY_ENTRY_NOT_FOUND = 'Scaffold copy entry "%s" does not exist under provider root "%s".';

    /**
     * Error when the manifest lacks the `copy` key or it is not an array.
     */
    case MANIFEST_COPY_MISSING = 'Manifest is missing required key "copy" or it is not an array; a provider that ships '
        . 'its files only through "layers" may leave "copy" out.';

    /**
     * Error when the manifest `copy` value is an associative object instead of a list.
     */
    case MANIFEST_COPY_NOT_LIST = 'Manifest "copy" must be a sequential list of entries, not an associative object.';

    /**
     * Error when a manifest path entry is absolute.
     */
    case MANIFEST_ENTRY_ABSOLUTE = 'Manifest "%s" entry "%s" must be a relative path.';

    /**
     * Error when a manifest path entry is not a non-empty string.
     */
    case MANIFEST_ENTRY_EMPTY = 'Manifest "%s" entries must be non-empty strings.';

    /**
     * Error when a manifest path entry contains traversal segments.
     */
    case MANIFEST_ENTRY_TRAVERSAL = 'Manifest "%s" entry "%s" must not contain path traversal segments.';

    /**
     * Error when the manifest `exclude` value is not an array.
     */
    case MANIFEST_EXCLUDE_NOT_ARRAY = 'Manifest "exclude" must be an array when present.';

    /**
     * Error when the providers form a cycle through their manifest `extends` lists.
     */
    case MANIFEST_EXTENDS_CYCLE = 'Manifest "extends" forms a cycle through "%s".';

    /**
     * Error when the manifest `extends` value is not a list.
     */
    case MANIFEST_EXTENDS_NOT_LIST = 'Manifest "extends" must be a list of provider names when present.';

    /**
     * Error when the manifest `extends` names a provider without a usable manifest.
     */
    case MANIFEST_EXTENDS_UNAVAILABLE = 'Manifest "extends" names "%s", which has no usable manifest: it must be '
        . 'allowed, installed and load without errors.';

    /**
     * Error when a group of the manifest `groups` key is not an object.
     */
    case MANIFEST_GROUP_INVALID = 'Manifest group "%s" must be an object.';

    /**
     * Error when a group of the manifest `groups` key declares a key a group does not accept.
     */
    case MANIFEST_GROUP_KEY_UNKNOWN = 'Manifest group "%s" contains unknown key "%s". Allowed keys: multiple, summary.';

    /**
     * Error when the `multiple` of a group is not a boolean.
     */
    case MANIFEST_GROUP_MULTIPLE_INVALID = 'Manifest group "%s" has a "multiple" that is not true or false.';

    /**
     * Error when the `summary` of a group is not a non-empty string.
     */
    case MANIFEST_GROUP_SUMMARY_INVALID = 'Manifest group "%s" has a "summary" that is not a non-empty string.';

    /**
     * Error when the manifest `groups` key names a group that no layer declares.
     */
    case MANIFEST_GROUP_UNDECLARED = 'Manifest "groups" names the group "%s", which no layer declares.';

    /**
     * Error when the manifest `groups` key is not an object of groups.
     */
    case MANIFEST_GROUPS_NOT_OBJECT = 'Manifest "groups" must be an object that maps a group name to its settings.';

    /**
     * Error when the manifest declares an unknown key.
     */
    case MANIFEST_KEY_UNKNOWN = 'Manifest contains unknown key "%s". Allowed keys: %s.';

    /**
     * Error when two selected layers ship the same destination and do not both add to it.
     */
    case MANIFEST_LAYER_COLLISION = 'The layers "%s" and "%s" both ship "%s"; two layers ship one file only when both '
        . 'add to it in the "append" or "prepend" mode.';

    /**
     * Error when two selected layers contribute different values at one key of the root `composer.json`.
     */
    case MANIFEST_LAYER_COMPOSER_CONFLICT = 'The layers "%s" and "%s" contribute different values to "%s" of '
        . 'composer.json.';

    /**
     * Error when the `group` of a layer is not a non-empty string.
     */
    case MANIFEST_LAYER_GROUP_INVALID = 'Manifest layer "%s" has a "group" that is not a non-empty string.';

    /**
     * Error when the project selects two layers of one group.
     */
    case MANIFEST_LAYER_GROUP_MANY = 'The project selects the layers "%s" and "%s" of the group "%s"; select at most '
        . 'one layer of a group.';

    /**
     * Error when a selected layer requires a group of which the project selects no layer.
     */
    case MANIFEST_LAYER_GROUP_MISSING = 'The layer "%s" requires a layer of the group "%s"; select one of: %s.';

    /**
     * Error when a layer requires a group that no layer of the provider declares.
     */
    case MANIFEST_LAYER_GROUP_UNKNOWN = 'Manifest layer "%s" requires the group "%s", which no layer declares.';

    /**
     * Error when a layer of a manifest is not an object.
     */
    case MANIFEST_LAYER_INVALID = 'Manifest layer "%s" must be an object.';

    /**
     * Error when a layer of a manifest declares a key a layer does not accept.
     */
    case MANIFEST_LAYER_KEY_UNKNOWN = 'Manifest layer "%s" contains unknown key "%s". Allowed keys: %s.';

    /**
     * Error when two selected layers give one pattern of `modes` or `merge` different values.
     */
    case MANIFEST_LAYER_MAP_CONFLICT = 'The layers "%s" and "%s" declare different values for the pattern "%s" of '
        . '"%s".';

    /**
     * Error when the project selects a layer of a provider that declares none.
     */
    case MANIFEST_LAYER_NONE = 'The project selects the layer "%s" of a provider that declares no layers.';

    /**
     * Error when the `recommended` of a layer is not a boolean.
     */
    case MANIFEST_LAYER_RECOMMENDED_INVALID = 'Manifest layer "%s" has a "recommended" that is not true or false.';

    /**
     * Error when a provider recommends more than one of its layers.
     */
    case MANIFEST_LAYER_RECOMMENDED_MANY = 'Manifest "layers" recommends more than one layer (%s); a provider '
        . 'recommends at most one.';

    /**
     * Error when a provider recommends more than one layer of a group.
     */
    case MANIFEST_LAYER_RECOMMENDED_MANY_GROUP = 'Manifest "layers" recommends more than one layer of the group "%s" '
        . '(%s); a group recommends at most one.';

    /**
     * Error when a provider ships files only through its layers and the project selects none.
     */
    case MANIFEST_LAYER_REQUIRED = 'The provider ships its files through layers; select one of: %s.';

    /**
     * Error when selected layers require one package in `require` and in `require-dev`.
     */
    case MANIFEST_LAYER_REQUIREMENT_CONFLICT = 'The layers "%s" and "%s" require "%s" in "require" and in "require-dev" '
        . 'of composer.json; a package is required in one section.';

    /**
     * Error when the `requires-groups` of a layer is not a list of non-empty strings.
     */
    case MANIFEST_LAYER_REQUIRES_INVALID = 'Manifest layer "%s" has a "requires-groups" that is not a list of group '
        . 'names.';

    /**
     * Error when a layer requires the group it belongs to.
     */
    case MANIFEST_LAYER_REQUIRES_OWN_GROUP = 'Manifest layer "%s" requires its own group "%s"; a layer can only require '
        . 'another group.';

    /**
     * Error when the `summary` of a layer is not a string.
     */
    case MANIFEST_LAYER_SUMMARY_INVALID = 'Manifest layer "%s" has a "summary" that is not a string.';

    /**
     * Error when the `requires-tools` of a layer is not a list of non-empty strings.
     */
    case MANIFEST_LAYER_TOOLS_INVALID = 'Manifest layer "%s" has a "requires-tools" that is not a list of executable '
        . 'names.';

    /**
     * Error when the project selects two layers that declare no group.
     */
    case MANIFEST_LAYER_UNGROUPED_MANY = 'The project selects the layers "%s" and "%s", which declare no group; select '
        . 'at most one layer without a group.';

    /**
     * Error when the project selects a layer the provider does not declare.
     */
    case MANIFEST_LAYER_UNKNOWN = 'The provider has no layer "%s". Available layers: %s.';

    /**
     * Error when the manifest `layers` key is not an object of layers.
     */
    case MANIFEST_LAYERS_NOT_OBJECT = 'Manifest "layers" must be an object that maps a layer name to its manifest.';

    /**
     * Error when the manifest `modes` or `merge` key is not an object.
     */
    case MANIFEST_MAP_NOT_OBJECT = 'Manifest "%s" must be an object when present.';

    /**
     * Error when a manifest `modes` or `merge` value is not one of the allowed values.
     */
    case MANIFEST_MAP_VALUE_INVALID = 'Manifest "%s" value for pattern "%s" has invalid %s "%s". Allowed: %s.';

    /**
     * Error when a manifest `modes` or `merge` value is not a string.
     */
    case MANIFEST_MAP_VALUE_NOT_STRING = 'Manifest "%s" value for pattern "%s" must be a string.';

    /**
     * Error when a provider file does not exist.
     */
    case MANIFEST_PROVIDER_FILE_NOT_FOUND = 'Provider "%s": %s not found at "%s".';

    /**
     * Error when a provider file does not decode to a JSON object.
     */
    case MANIFEST_PROVIDER_FILE_NOT_OBJECT = 'Provider "%s": %s "%s" must decode to an object.';

    /**
     * Error when a provider file cannot be read.
     */
    case MANIFEST_PROVIDER_FILE_UNREADABLE = 'Provider "%s": could not read %s "%s".';

    /**
     * Error when the provider `manifest` reference is not a non-empty string.
     */
    case MANIFEST_REFERENCE_EMPTY = 'Provider "%s": "manifest" must be a non-empty string.';

    /**
     * Error when the provider `manifest` reference points outside the provider root.
     */
    case MANIFEST_REFERENCE_NOT_RELATIVE = 'Provider "%s": "manifest" must be a relative path inside the provider '
        . 'root.';

    /**
     * Error when the manifest `remove` value is not a list.
     */
    case MANIFEST_REMOVE_NOT_LIST = 'Manifest "remove" must be a list of destination paths or patterns when present.';

    /**
     * Error when a destination merged with the `json` strategy is not valid JSON.
     */
    case MERGE_JSON_CONSUMER_INVALID = 'The file is not valid JSON, so it cannot be merged: %s.';

    /**
     * Error when a JSON document that has to be written again holds a number PHP cannot represent.
     */
    case MERGE_JSON_NUMBER_UNSUPPORTED = 'The JSON document holds a number outside the range PHP can represent, so it '
        . 'cannot be merged without changing it.';

    /**
     * Error when a provider stub merged with the `json` strategy is not valid JSON.
     */
    case MERGE_JSON_PROVIDER_INVALID = 'The provider stub is not valid JSON, so it cannot be merged: %s.';

    /**
     * Error when a source file cannot be copied to its destination.
     */
    case MODE_COPY_FAILED = 'Could not copy "%s" to "%s".';

    /**
     * Error when the destination file cannot be read.
     */
    case MODE_DESTINATION_UNREADABLE = 'Could not read destination file "%s".';

    /**
     * Error when the source file cannot be read.
     */
    case MODE_SOURCE_UNREADABLE = 'Could not read source file "%s".';

    /**
     * Error when the destination file cannot be written.
     */
    case MODE_WRITE_FAILED = 'Could not write to "%s".';

    /**
     * Error when a package is not in the scaffold allowlist.
     */
    case PACKAGE_NOT_ALLOWED = 'Package "%s" is not authorized to scaffold files. Add it to '
        . 'extra.scaffold.allowed-packages.';

    /**
     * Error when a path is absolute.
     */
    case PATH_ABSOLUTE = 'Absolute path is not allowed in %s: "%s".';

    /**
     * Error when a directory cannot be created.
     */
    case PATH_DIRECTORY_CREATE_FAILED = 'Could not create directory "%s".';

    /**
     * Error when the project root does not exist or is not accessible.
     */
    case PATH_PROJECT_ROOT_INACCESSIBLE = 'Project root does not exist or is not accessible: "%s".';

    /**
     * Error when the provider root does not exist or is not accessible.
     */
    case PATH_PROVIDER_ROOT_INACCESSIBLE = 'Provider root does not exist or is not accessible: "%s".';

    /**
     * Error when a destination addresses the scaffold lock file.
     */
    case PATH_RESERVED = 'Destination "%s" is reserved for the scaffold lock file.';

    /**
     * Error when a destination addresses the root manifest of the project, which a provider only contributes to.
     */
    case PATH_RESERVED_MANIFEST = 'Destination "%s" is the root manifest of the project; a provider contributes to it '
        . 'through the "composer" key of its manifest.';

    /**
     * Error when a path escapes its root through a symlink.
     */
    case PATH_SYMLINK_ESCAPE = '%s path escapes the root via symlink: "%s".';

    /**
     * Error when a symlink in a path cannot be resolved.
     */
    case PATH_SYMLINK_UNRESOLVABLE = '%s path is a symlink that cannot be resolved: "%s".';

    /**
     * Error when a resolved provider has no install path.
     */
    case PROVIDER_INSTALL_PATH_MISSING = 'Provider "%s" has no install path.';

    /**
     * Error when a PCRE function fails.
     */
    case REGEX_FAILED = 'Regular expression failed: %s.';

    /**
     * Error when a `composer.json` change fails and another file it rewrote cannot be restored.
     */
    case ROOT_FILES_NOT_RESTORED = '%s %s Project manifest "%s" was written back as it was; restore the other files '
        . 'the change rewrote from version control before running the command again.';

    /**
     * Error when a `composer.json` change fails and the file cannot be restored.
     */
    case ROOT_MANIFEST_NOT_RESTORED = '%s %s The project manifest keeps the change, which the lock does not match; '
        . 'restore it from version control before running the command again.';

    /**
     * Error when a `composer.json` change fails and the file is restored.
     */
    case ROOT_MANIFEST_RESTORED = '%s Project manifest "%s" was written back as it was, so nothing changed; run the '
        . 'command again once that is fixed.';

    /**
     * Error when the root `composer.json` cannot be written.
     */
    case ROOT_MANIFEST_UNWRITABLE = 'Could not write project manifest "%s".';

    /**
     * Error when the scaffold workflow aborts on an unexpected failure.
     */
    case SCAFFOLD_ABORTED = '[scaffold] Scaffolding aborted: %s';

    /**
     * Error when one or more files fail while scaffolding.
     */
    case SCAFFOLD_FILES_FAILED = '[scaffold] %d %s while scaffolding; see the messages above.';

    /**
     * Fragment that names a single failed file.
     */
    case SCAFFOLD_FRAGMENT_FAILED_FILE = 'file failed';

    /**
     * Fragment that names several failed files.
     */
    case SCAFFOLD_FRAGMENT_FAILED_FILES = 'files failed';

    /**
     * Error when a provider manifest cannot be loaded.
     */
    case SCAFFOLD_MANIFEST_LOAD_FAILED = '[scaffold] Failed to load manifest for "%s": %s';

    /**
     * Error when the current project file cannot be read.
     */
    case SERVICE_CURRENT_FILE_UNREADABLE = 'Could not read current file "%s".';

    /**
     * Error when the status report cannot be encoded as JSON.
     */
    case SERVICE_STATUS_ENCODE_FAILED = 'Could not encode the status report: %s.';

    /**
     * Error when a provider stub does not exist.
     */
    case SERVICE_STUB_NOT_FOUND = 'Stub not found: "%s".';

    /**
     * Error when a provider stub cannot be read.
     */
    case SERVICE_STUB_UNREADABLE = 'Could not read stub "%s".';
}
