# Configuration reference

The consumer configuration lives under `extra.scaffold` in the root `composer.json` of the project. Only the root
package is read: the `extra.scaffold` block of a provider describes what it ships (see
[Creating Providers](providers.md)), and its own `allowed-packages` has no effect on the projects that install it.

`extra.scaffold` is checked when it is read. A value that is not of the kind its key holds stops the Composer run and
every command but `eject` and `providers` before anything is written, with one error that names the key:
`extra.scaffold.ignore in composer.json must be a list of non-empty paths or glob patterns.` Correct it in
`composer.json`; no command rewrites it. Keys that scaffold does not know are ignored.

## allowed-packages

An ordered list of the Composer packages allowed to write files into the project. Packages that are not listed are never
read, even when they ship a manifest.

```json
{
    "extra": {
        "scaffold": {
            "allowed-packages": ["php-forge/baseline", "php-forge/coding-standard"]
        }
    }
}
```

- **Order matters.** When two providers ship the same destination, the provider listed later wins, and the run prints
  one line per pair of providers:
  `[scaffold] "<later>" overrides 2 files of "<earlier>" (last provider in allowed-packages wins).` A file counts once,
  for the provider that ends up shipping it and the one it took it from; an override that a later provider, a `remove`
  or `ignore` undoes is not counted. The `Provider` column of `vendor/bin/scaffold status` names the provider of each
  file.
- A listed package that is not installed produces a warning that names the fix:
  `[scaffold] Provider "<name>" is allowed but not installed; check extra.scaffold.allowed-packages or require it.`
- The value is a list of non-empty package names; anything else is an error.
- A package listed more than once counts once, at its first position.
- Without `extra.scaffold`, or with an empty or missing list, Composer runs print
  `[scaffold] No extra.scaffold configuration found. Skipping scaffold.` or
  `[scaffold] No allowed-packages configured. Skipping scaffold.` and write nothing.

## auto

Optional, defaults to `true`. Controls whether the plugin scaffolds on Composer events.

```json
{
    "extra": {
        "scaffold": {
            "auto": false,
            "allowed-packages": ["php-forge/baseline", "php-forge/coding-standard"]
        }
    }
}
```

With `auto: false`, Composer runs print
`[scaffold] Auto-scaffold disabled via "extra.scaffold.auto"; run "vendor/bin/scaffold sync" manually.` and write
nothing. The console commands keep working, and `sync` applies the providers on demand, creating `scaffold-lock.json`
when it does not exist yet:

```bash
vendor/bin/scaffold status                      # every provider file is listed as pending
vendor/bin/scaffold sync --dry-run --exit-code  # review what applying the providers would change
vendor/bin/scaffold sync                        # apply them, as composer install would
```

Use it when every change to the shared files must be reviewed before it lands. Only an explicit `false` disables the
Composer hooks; any other value, including a missing key or `null`, keeps them enabled, so a typo never disables
scaffolding silently.

## ignore

A list of destination paths or glob patterns the project takes from no provider:

```json
{
    "extra": {
        "scaffold": {
            "allowed-packages": ["php-forge/baseline"],
            "ignore": [".styleci.yml", ".github/linters/**"]
        }
    }
}
```

- The patterns match destination paths in the project, whichever provider ships them.
- An ignored file is never written. One that a provider already wrote becomes an orphan, unless you ejected it: every
  run lists it, and `vendor/bin/scaffold prune --force` deletes it when it still holds only what the provider wrote. A
  file you edited, merged with your own lines or adopted stays on disk and only leaves the lock; see
  [`prune`](console.md#prune).
- It is an orphan even while the manifest of its provider cannot be loaded.
- Use `eject` instead to keep a file that a provider wrote and stop its updates; `ignore` is for files the project does
  not want at all.
- `reapply` skips an ignored file as orphaned, also with `--force` and when the manifest of its provider cannot be
  loaded.
- The value is a list of non-empty paths or patterns; anything else is an error.

## layer

A provider can ship variants, called layers, that a project chooses between (see
[Creating Providers](providers.md#layers-several-variants-in-one-provider)). `layer` maps a provider to the layer the
project takes of it, or to the list of layers it takes when the provider puts its layers in
[groups](providers.md#groups-one-layer-of-each):

```json
{
    "extra": {
        "scaffold": {
            "allowed-packages": ["acme/starter", "acme/starter-frontend", "acme/starter-runtime"],
            "layer": {
                "acme/starter-frontend": "bootstrap",
                "acme/starter-runtime": ["nginx", "vscode", "xdebug"]
            }
        }
    }
}
```

- A project takes at most one layer of each group of a provider, unless the provider declares that the group
  [takes several](providers.md#a-group-that-takes-several-layers); layers without a group form one group. The value is a
  layer name, or a non-empty list of layer names. Anything else, an empty string or an empty list included, is an error
  that names the provider:
  `extra.scaffold.layer.acme/starter-runtime in composer.json must be a layer name or a non-empty list of layer names.`
  A name listed twice counts once.
- The layers are applied in the order the provider declares them, whatever the order of the list.
- The provider must also be in `allowed-packages`: `layer` chooses what an allowed provider ships, it allows nothing.
- A name the provider does not declare, a selection for a provider without layers, no selection for a provider that
  ships files only through its layers, two layers of one group that takes one layer, or a layer whose required group has
  no selected layer stops the run with a message that names the layers. When one selected layer is the cause, as after a
  provider update that removes or regroups a layer, the next line names the command that takes it out:
  `[scaffold] Run "vendor/bin/scaffold remove acme/starter-runtime --layer=tailwind --yes" to take the layer "tailwind" out of the selection of "acme/starter-runtime".`
  When that layer is the only one the project takes of a provider that ships its files only through layers, `remove`
  would refuse to drop it, so the line names the `add` that puts another in its place, with the layers that can be taken
  on their own:
  `[scaffold] Run "vendor/bin/scaffold add acme/starter-runtime --layer=<name> --yes" with one of nginx, frankenphp to take the place of the layer "tailwind" in the selection of "acme/starter-runtime".`
  When the selection lacks a layer of groups its layers require, the line names the `add` that keeps them and takes one
  layer of each such group, with the layers each group offers:
  `[scaffold] Run "vendor/bin/scaffold add acme/starter-runtime --layer=<runtime> --layer=<debug> --yes" with a layer of each group the selection of "acme/starter-runtime" requires: runtime (nginx, frankenphp), debug (xdebug).`
  A name the shell would split or expand is single quoted in the command, as in `--layer='front end'`, and so is a file
  name in every command a message names.
- Changing the selection changes the files: what only an old layer shipped becomes an orphan, to review with `prune`.
- `vendor/bin/scaffold add <package> --layer=<name>` writes one layer as its name and several as a list, in place of the
  layer the project takes in the same group; `remove <package> --layer=<name>` takes one out (see
  [Console commands](console.md#add)).

## Full example

```json
{
    "require-dev": {
        "php-forge/baseline": "^0.2",
        "php-forge/coding-standard": "^0.3",
        "php-forge/scaffold": "^0.7"
    },
    "config": {
        "allow-plugins": {
            "php-forge/scaffold": true
        }
    },
    "extra": {
        "scaffold": {
            "allowed-packages": ["php-forge/baseline", "php-forge/coding-standard"]
        }
    }
}
```

## scaffold-lock.json

Every run that applies files writes `scaffold-lock.json` at the project root. It records which provider owns each file,
how it was written, and the hashes that scaffold compares against on the next run; `add` adds what it wrote into the
root `composer.json`. Commit it: `status`, `diff`, `prune`, `remove` and the user-modified detection of every clone and
CI job read it. A write that would leave it recording nothing, such as `prune` after the last provider is removed,
deletes it instead.

Excerpt from a project that installed `php-forge/baseline` and `php-forge/coding-standard` with an existing `ecs.php`:

```json
{
    "providers": {
        "php-forge/baseline": {
            "version": "0.2.0",
            "path": "vendor/php-forge/baseline"
        },
        "php-forge/coding-standard": {
            "version": "0.3.4",
            "path": "vendor/php-forge/coding-standard"
        }
    },
    "files": {
        ".gitignore": {
            "hash": "sha256:4d07dd19f50ed675620f5a2f2d3abc9d2d3df9fe4ffbf70efc7a7efabfdbdc7c",
            "provider": "php-forge/baseline",
            "source": "metadata/.gitignore",
            "mode": "append",
            "stub-hash": "sha256:7d7753b2cc6184d74fb22f78c6b351b6c9c9dc04bcabe5481a0ed64b06858597"
        },
        ".styleci.yml": {
            "hash": "sha256:825f8c744ffbd2bc2369712e7192b8694129a8ecbc3fd91dc9300fccecf827bd",
            "provider": "php-forge/baseline",
            "source": "metadata/.styleci.yml",
            "mode": "replace",
            "stub-hash": "sha256:825f8c744ffbd2bc2369712e7192b8694129a8ecbc3fd91dc9300fccecf827bd"
        },
        "ecs.php": {
            "hash": "sha256:50b842500050094116202088109abfac734d2fd9341eb14b25dd870fc63936f3",
            "provider": "php-forge/coding-standard",
            "source": "src/config/ecs.php",
            "mode": "preserve",
            "stub-hash": "sha256:7c054b397506c1a4d4ab2d1197e9536b44f114e2721a0e9f8c46f362efcc7bae",
            "adopted": true
        }
    }
}
```

`providers.<name>`:

| Key       | Meaning                                                                                                   |
| --------- | --------------------------------------------------------------------------------------------------------- |
| `version` | Pretty version of the provider at the last run, as Composer reports it.                                   |
| `path`    | Install path of the provider, relative to the project root, or absolute when it lies outside the project. |

`files.<destination>`:

| Key         | Meaning                                                                                                                 |
| ----------- | ----------------------------------------------------------------------------------------------------------------------- |
| `hash`      | `sha256:<hex>` of the destination as scaffold last left it (see [Hash tracking](modes.md#hash-tracking)).               |
| `provider`  | Package that owns the destination.                                                                                      |
| `source`    | Path of the stub inside the provider.                                                                                   |
| `mode`      | `replace`, `preserve`, `append` or `prepend`.                                                                           |
| `stub-hash` | `sha256:<hex>` of the stub at the last apply. Entries written by `0.2.x` lack it until a run applies them again.        |
| `merge`     | Merge strategy (`ini`, `json`, `list` or `text`) selected by the manifest `merge` map; absent when the name decides it. |
| `ejected`   | `true` after `vendor/bin/scaffold eject <file> --yes`: no run writes the file until `reapply <file> --force`.           |
| `adopted`   | `true` for a `preserve` file that existed before scaffold tracked it.                                                   |

`composer` records what [`add`](console.md#add) wrote into the root `composer.json`, so [`remove`](console.md#remove)
can take it back. It is present once an `add` wrote a contribution, and goes when the last recorded entry does. Excerpt,
with its short lists on one line, after `add acme/runtime --yes` in a project whose `post-install-cmd` already held a
script of its own:

```json
{
    "composer": {
        "created": [["scripts", "post-update-cmd"]],
        "entries": [
            {
                "path": ["scripts", "post-install-cmd"],
                "item": "@php docker/host-user.php",
                "providers": ["acme/runtime"]
            },
            {
                "path": ["scripts", "post-update-cmd"],
                "item": "@php docker/host-user.php",
                "providers": ["acme/runtime"]
            },
            {
                "path": ["require", "acme/server"],
                "value": "^1.0",
                "providers": ["acme/runtime"]
            }
        ]
    }
}
```

| Key                   | Meaning                                                                                                       |
| --------------------- | ------------------------------------------------------------------------------------------------------------- |
| `created`             | Paths of the sections and lists `add` created; `remove` takes away the ones it leaves empty.                  |
| `entries[].path`      | Keys from the top of `composer.json` to the value, or to the list that holds the item.                        |
| `entries[].item`      | Item `add` appended to that list.                                                                             |
| `entries[].value`     | Value `add` wrote at a key the project lacked. A list or an object is recorded as its items and its keys.     |
| `entries[].providers` | Providers that contribute the entry; `remove` takes it back with the last one, unless the project changed it. |

A project that takes several layers of one provider records what each layer writes under the package and the layer
joined by `#`, such as `acme/starter-runtime#vscode`, and what the provider itself contributes under the package name;
one layer is recorded under the package name. A change of the selection records the entries again as one `add` of the
new selection would. Removing the provider takes back the entries of both kinds.

The file is written atomically with `providers` and `files` sorted by key and a trailing newline, so diffs stay small.
Keys that scaffold does not know are kept. A lock without `composer`, as `0.5.1` and earlier write it, is read as a
project whose contributions are not recorded. A lock with Git conflict markers is rejected with a message that names
them; resolve the conflict and run Composer again.

The keys scaffold knows are checked once, when the lock is read: a destination or a `source` that is absolute or holds
`..`, `.` or empty segments, a missing `hash`, `provider`, `source` or `mode`, an unknown `mode` or `merge`, a provider
without a string `version` and `path`, or a `composer` record that is not the one `add` writes is one error that names
the file and the key, such as
`Lock file "/app/scaffold-lock.json" is not valid: files."a.txt".mode must be append, prepend, preserve or replace.` The
command stops there and writes nothing.

## Composer events

| Composer event            | Behavior                                                                                                                      |
| ------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| `post-install-cmd`        | Applies every allowed and installed provider: every mode on every destination, ejected files skipped.                         |
| `post-update-cmd`         | Same as `post-install-cmd`.                                                                                                   |
| `post-create-project-cmd` | Same, unless `post-install-cmd` or `post-update-cmd` already ran in the same Composer process, so a template is applied once. |

There is no partial run: `append` and `prepend` files are re-evaluated on every event, so new provider entries reach
existing projects on the next `composer install` or `composer update`.

The plugin subscribes to these events as a Composer plugin, not as a script:

- `composer install --no-scripts` still scaffolds.
- `composer install --no-plugins` does not load the plugin
  (`The "php-forge/scaffold" plugin was not loaded as plugins are disabled.`); run `vendor/bin/scaffold sync`
  afterwards, or a later plain `composer install` catches up.
- With the plugin in `require-dev`, a fresh `composer install --no-dev`, such as a production build, does not install it
  and writes no scaffold file.

## Output and failure policy

A Composer run that writes a file or needs attention ends with one summary line on stdout, such as
`[scaffold] 2 files written, 7 unchanged, 1 conflict, 1 orphan, 1 warning.`; a run that changes nothing prints nothing.
Warnings and errors go to stderr, prefixed with `[scaffold]`.

The run fails (Composer exits with `1`) when:

- `scaffold-lock.json` cannot be read or is not valid: invalid JSON, Git conflict markers, or a key that does not hold
  what scaffold writes there. Nothing is applied.
- The manifest of an allowed and installed provider is invalid: unknown key, invalid mode or merge strategy, unsafe
  path, missing `copy` path. The message names the provider; nothing is applied.
- A file cannot be applied (unsafe path, unreadable stub, write failure). The other files are applied and recorded
  first, then the run fails with `[scaffold] 1 file failed while scaffolding; see the messages above.`

Warnings keep the run successful:

- An allowed provider that is not installed, or that produced no file mapping.
- A `replace` file that overwrote an untracked file with different content.
- A user-modified `replace` file that was skipped, with the `conflict` line when its stub changed (see
  [File Modes](modes.md#provider-updates-after-a-version-bump)).
- Orphaned files that no allowed provider ships anymore, listed with the `vendor/bin/scaffold prune` hint. Composer runs
  never delete them.
- Two selected layers of a provider that give one key of `composer.json` different values, with the
  `vendor/bin/scaffold remove <package> --layer=<name> --yes` that takes one of them out, or no command when no single
  layer can go: each one's group is required, or the layers that would stay still clash (see
  [status](console.md#status)). Their files still apply.

## Next steps

- 📖 [Readme](../README.md)
- 📦 [Creating Providers](providers.md)
- 🔀 [File Modes](modes.md)
- 🖥️ [Console Commands](console.md)
