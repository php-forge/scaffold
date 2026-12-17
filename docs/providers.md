# Creating providers

A scaffold provider is a Composer package that declares which of its files scaffold copies into the projects that
install it and allow it in `extra.scaffold.allowed-packages`. No special package type is needed: `php-forge/baseline`
and `php-forge/coding-standard` are plain `library` packages.

## Manifest keys

| Key        | Required         | Value                                                                                                                                                                                       |
| ---------- | ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `copy`     | Yes, or `layers` | Non-empty list of entries. A string copies the path to the same place in the project; `{"from": ..., "to": ...}` maps a provider path to a project path. A directory is walked recursively. |
| `exclude`  | No               | List of glob patterns matched against provider-relative source paths found while walking a `copy` directory.                                                                                |
| `modes`    | No               | Object of destination path or glob pattern to [file mode](modes.md): `replace` (default), `preserve`, `append` or `prepend`.                                                                |
| `merge`    | No               | Object of destination path or glob pattern to [append strategy](modes.md#append): `ini`, `json`, `list` or `text`.                                                                          |
| `extends`  | No               | List of provider package names this provider layers on. See [Layering on another provider](#layering-on-another-provider).                                                                  |
| `remove`   | No               | List of destination paths or glob patterns to take away from the providers applied before this one. See [Layering on another provider](#layering-on-another-provider).                      |
| `composer` | No               | Object of root `composer.json` sections this provider contributes to when the project adds it. See [Contributing to composer.json](#contributing-to-composerjson).                          |
| `layers`   | No               | Object of layer name to a manifest of its own: variants of the provider a project chooses one of each group. See [Layers](#layers-several-variants-in-one-provider).                        |
| `groups`   | No               | Object of group name to its `multiple` and `summary`, for the groups of `layers`. See [Groups](#groups-one-layer-of-each).                                                                  |

Rules:

- Any other key is rejected, so a typo such as `mode` fails the Composer run instead of silently changing a mode:
  `Manifest contains unknown key "mode". Allowed keys: composer, copy, exclude, extends, groups, layers, merge, modes, remove.`
  The list of an inline manifest also holds the consumer keys `allowed-packages`, `auto`, `ignore`, `layer` and
  `manifest`. Inside a layer the error names the layer and the keys a layer accepts:
  `Manifest layer "vscode" contains unknown key "mode". Allowed keys: composer, copy, exclude, extends, group, merge, modes, recommended, remove, requires-groups, requires-tools, summary.`
- Every path and pattern must be relative and must not contain `..` segments; absolute paths, `\` prefixes and Windows
  drive letters are rejected. A path listed in `copy` must exist in the provider.
- Paths and patterns are read with forward slashes and without empty or `.` segments, so `./a.txt`, `.\a.txt` and
  `a.txt` name the same destination in `copy`, in the patterns of every key and in the project's `ignore`. When two
  spellings of one pattern appear in `modes` or `merge`, the first one wins.
- The `file` argument of `diff`, `eject` and `reapply` drops empty and `.` segments too, so `./a.txt` finds the entry of
  `a.txt`. A backslash there stays part of the file name. `scaffold-lock.json` holds every destination and source in
  that canonical form, and a lock that holds another one is an error.
- In `modes` and `merge`, an exact destination wins over patterns; patterns are tried in declaration order and the first
  match wins.
- `exclude` applies only to the files found while walking a `copy` directory; a file listed explicitly in `copy` is
  always copied. `exclude` matches source paths, while `modes` and `merge` match destination paths; the two differ when
  `from` and `to` differ.
- Within one provider, a later `copy` entry that produces the same destination replaces the earlier one. Across
  providers, the provider listed later in the consumer's `allowed-packages` wins.
- A provider that overrides a destination of another provider without naming a mode for it inherits the mode and the
  merge strategy the other provider declared. Name the mode in `modes` to choose another one.

## Layering on another provider

A provider that ships only what differs from another one names it in `extends`:

```json
{
    "copy": ["resources", "public"],
    "extends": ["acme/base"]
}
```

- The provider is applied after every provider it extends, wherever the project lists it in `allowed-packages`, so its
  files win the destinations both ship. Only a provider that declares `extends` moves; the other providers keep the
  order of `allowed-packages` among themselves.
- `extends` orders; it grants nothing. The project still has to require and list each extended provider. When one is not
  allowed, is not installed or fails to load, the run stops before writing any file:
  `[scaffold] Failed to load manifest for "acme/layer": Manifest "extends" names "acme/base", which has no usable manifest: it must be allowed, installed and load without errors.`
- Providers that extend each other are rejected the same way: `Manifest "extends" forms a cycle through "acme/layer".`
- `status`, `diff`, `reapply` and `prune` report such a provider like one whose manifest cannot be loaded, and so is a
  provider that extends one whose layers fail: it contributes no file and removes none.
- A provider named more than once in `allowed-packages` is applied once, at its first position.

A layer that ships a file its base declares as `append` or `prepend` adds to it instead of taking it: both stubs are
merged, the base first. See [Several providers, one file](modes.md#several-providers-one-file).

A layer can also drop files of its base with `remove`:

```json
{
    "copy": ["resources"],
    "extends": ["acme/base"],
    "remove": ["resources/views/site/about.php", "public/css/*.css"]
}
```

- `remove` matches destination paths, like `modes`, and applies to the providers applied before this one. A provider
  applied later can ship the same destination again.
- In a new project the removed files are never written. In a project that already has them they become orphans: every
  run lists them, and `vendor/bin/scaffold prune --force` deletes the ones you did not edit.
- They are orphans even while the manifest of the provider that wrote them cannot be loaded, as long as the provider
  that removes them is listed after it in `allowed-packages`.

## Layers: several variants in one provider

A provider can ship variants a project chooses between, such as one frontend among several, without a package per
variant. Declare them under `layers`; each layer is a manifest of its own:

```json
{
    "copy": ["shared"],
    "layers": {
        "bootstrap": {
            "summary": "Bootstrap 6 views, styles and scripts.",
            "recommended": true,
            "requires-tools": ["npm"],
            "copy": ["layers/bootstrap"],
            "modes": { ".gitignore": "append" }
        },
        "plain": {
            "summary": "Unstyled views.",
            "copy": ["layers/plain"]
        }
    }
}
```

The project selects **at most one layer of a provider**, by name, in its `composer.json` (see
[layer](configuration.md#layer)), unless the layers are in [groups](#groups-one-layer-of-each);
`vendor/bin/scaffold add <package> --layer=<name> --yes` writes the selection; without `--yes` it only shows the plan.
The provider is still one package: it is listed once in `allowed-packages`, and the lock records it under its package
name whatever the layer.

What the project gets is the body of the provider with the selected layer laid over it:

- `copy`, `exclude`, `extends` and `remove` of the layer follow the ones of the provider.
- An entry of `modes` or `merge` replaces the entry of the provider with the same name. A pattern is one name whatever
  its spelling, `./.gitignore` or `.gitignore`; when one body spells it twice, the first spelling counts.
- A section of `composer` merges with the section of the provider key by key: the layer adds its keys, and wins on a key
  both give. Two objects merge at each level; any other value, a list of scripts included, is the layer's.
- `summary` (a string), `requires-tools` (a list of executable names) and `recommended` (`true` or `false`) describe the
  layer to a tool that offers the choice; scaffold checks their shape and does nothing else with them. A provider
  recommends at most one layer of each group, the one a chooser offers already selected; a project still gets a layer
  only by selecting it.

Rules that are checked before anything is written:

- The shape of every layer is validated, selected or not: its keys, its entries and their types. Whether the paths in
  `copy` exist is checked only for the layer a project selects, when its files are resolved.
- A layer the provider does not declare stops the run:
  `The provider has no layer "tailwind". Available layers: bootstrap, plain.`
- A provider with no `copy` of its own ships files only through its layers; a project that lists it without selecting
  one stops with `The provider ships its files through layers; select one of: bootstrap, plain.`
- A project that selects a layer of a provider without `layers` stops too.
- A layer cannot declare `layers` or `groups`.

### Groups: one layer of each

When a project makes several independent choices of one provider, such as a runtime, an editor and a debugger, put the
layers of each choice in a group with `group`. A project takes at most one layer of each group, unless the group
[takes several](#a-group-that-takes-several-layers), and layers without `group` form one more group of their own. A
layer that only makes sense with a layer of another group names that group in `requires-groups`:

```json
{
    "modes": { ".gitignore": "append" },
    "layers": {
        "nginx": { "group": "runtime", "recommended": true, "copy": [{ "from": "layers/nginx", "to": "." }] },
        "frankenphp": { "group": "runtime", "copy": [{ "from": "layers/frankenphp", "to": "." }] },
        "vscode": {
            "group": "ide",
            "requires-groups": ["runtime"],
            "copy": [{ "from": "layers/vscode", "to": "." }]
        },
        "xdebug": {
            "group": "debug",
            "requires-groups": ["runtime"],
            "copy": [{ "from": "layers/xdebug", "to": "." }]
        }
    }
}
```

The project lists the layers it takes, `["nginx", "vscode"]`, and gets the body of the provider with each selected layer
laid over it in the order the provider declares them, whatever the order of the list:

- `copy`, `exclude`, `extends` and `remove` follow one another, and an entry of `modes` or `merge` of a layer replaces
  the entry of the provider with the same name, as it does with one layer. The `exclude`, `modes` and `merge` of the
  whole selection apply to every file the provider ships.
- A destination that two selected layers ship stacks when it is written in the `append` or `prepend` mode, as it does
  across [providers](#layering-on-another-provider): the stub of the earlier layer is merged first. Any other
  destination two layers ship stops the run:
  `The layers "nginx" and "xdebug" both ship "compose.yaml"; two layers ship one file only when both add to it in the "append" or "prepend" mode.`
- When the provider names no mode for the destination, the layers take the mode of the provider applied before it, as
  one layer does, and stack when that mode is `append` or `prepend`. Without such a provider, or on any other mode they
  inherit, the run stops with the same message. `add` and `remove` refuse, before writing anything, a change that would
  leave the layers of a provider in that state.
- Two selected layers that declare one pattern of `modes` or `merge` give it the same value; two spellings of a pattern,
  such as `./.gitignore` and `.gitignore`, are one pattern. Different values stop the run:
  `The layers "nginx" and "vscode" declare different values for the pattern ".gitignore" of "modes".`
- The `composer` sections of the selected layers are merged with the provider and with one another key by key. Two
  layers that give one key different values stop `add`:
  `The layers "nginx" and "vscode" contribute different values to "scripts.serve" of composer.json.` So do two layers
  that require one package, one in `require` and the other in `require-dev`:
  `The layers "nginx" and "vscode" require "acme/runtime" in "require" and in "require-dev" of composer.json; a package is required in one section.`
  When a release of the provider brings two layers a project already takes to that state, the files still apply, and
  `status`, `diff`, `prune`, `reapply`, `sync`, and `composer install`, `update` and `create-project` unless
  `extra.scaffold.auto` is `false`, warn and name the `remove --layer` that takes one of them out; they name no command
  when no single layer can go, because each one's group is required or the layers that would stay still clash (see
  [status](console.md#status)).
- `group` is a non-empty string, and `requires-groups` a list of other groups that some layer of the provider declares;
  a layer that names its own group is rejected:
  `Manifest layer "vscode" requires its own group "ide"; a layer can only require another group.` Like `summary`, both
  are also read by tools that offer the choice.

Rules that are checked before anything is written:

- Two layers of one group that takes one layer stop the run:
  `The project selects the layers "nginx" and "frankenphp" of the group "runtime"; select at most one layer of a group.`
- A selected layer whose required group has no selected layer stops the run:
  `The layer "vscode" requires a layer of the group "runtime"; select one of: nginx, frankenphp.`
- `recommended` marks at most one layer of each group that takes one layer.

Changing the selection with `add` or `remove --layer` leaves the project as one `add` of the new selection would: the
[`composer` contributions](#contributing-to-composerjson) and the lines in `append` and `prepend` files follow the new
selection, whatever the route. The files only the old layer shipped become orphans (see `prune`). A selection changed by
hand in `composer.json` changes only the files on the next run; take a layer with
`vendor/bin/scaffold add <package> --layer=<name> --yes`, in place of the one the project takes in its group, and drop
one with `remove <package> --layer=<name> --yes` (see [add](console.md#add) and [remove](console.md#remove)).

#### A group that takes several layers

The top-level key `groups`, next to `layers`, says which groups take several layers. A project then takes any number of
the layers of such a group, each one a choice of its own, such as the PHP extensions to add to an image:

```json
{
    "modes": { "docker/php/extensions": "append" },
    "groups": {
        "extensions": { "multiple": true, "summary": "PHP extensions to add to the image." }
    },
    "layers": {
        "nginx": { "group": "runtime", "copy": [{ "from": "layers/nginx", "to": "." }] },
        "yaml": { "group": "extensions", "requires-groups": ["runtime"], "copy": [{ "from": "layers/yaml", "to": "." }] },
        "soap": { "group": "extensions", "requires-groups": ["runtime"], "copy": [{ "from": "layers/soap", "to": "." }] }
    }
}
```

Each extension layer ships its own `docker/php/extensions` with one line, and the selected ones stack in that file in
the `append` mode, as described above.

- `groups` maps a group name to an object with two optional keys: `multiple`, `true` or `false` (the default), and
  `summary`, a non-empty string. Like the `summary` of a layer, the summary is read by tools that offer the choice;
  scaffold checks its shape and does nothing else with it. Any other key, or a value of another type, is rejected:
  `Manifest group "extensions" contains unknown key "many". Allowed keys: multiple, summary.`
- Each name is the `group` of a layer of the provider; the layers without `group` cannot be declared there:
  `Manifest "groups" names the group "extension", which no layer declares.`
- In a group whose `multiple` is `true`, a project selects any number of layers and `recommended` may mark several of
  them; `add <package> --layer=yaml --yes` takes `yaml` and keeps the other layers of the group the project takes, and a
  layer whose `requires-groups` names the group needs one or more of its layers.
- A group without an entry in `groups`, or whose `multiple` is `false`, takes one layer, as described above.

## Contributing to composer.json

A provider can declare what a project needs in its root `composer.json` to use it: a package to require, a plugin to
allow, a script, an autoload rule. This is the only way a provider changes that file: mapping it in `copy` is refused
(see [Security model](#security-model)).

```json
{
    "copy": ["src", "public"],
    "extends": ["acme/base"],
    "composer": {
        "require": { "acme/runtime": "^1.0" },
        "require-dev": { "acme/debug": "^2.0" },
        "config": { "allow-plugins": { "acme/installer": true } },
        "scripts": { "assets": "vite build" },
        "autoload": { "psr-4": { "app\\": "src/" } }
    }
}
```

- Only [`vendor/bin/scaffold add`](console.md#add) applies it, after showing the change and with `--yes`. A Composer run
  never writes the root `composer.json`, so listing the provider by hand in `allowed-packages` scaffolds its files and
  leaves the contributions out.
- The sections a provider may contribute to are `autoload`, `autoload-dev`, `config`, `extra`, `require`, `require-dev`
  and `scripts`; any other section is rejected, and so is `extra.scaffold`: only the project decides which providers are
  allowed.
- In `require` and `require-dev` every package needs a version constraint, a non-empty string:
  `Manifest "composer" section "require" must give "acme/runtime" a version constraint as a non-empty string.`
- `add` writes the requirements and does not install them: it never runs Composer, so it ends by naming the new packages
  and asking for `composer update`. A package the project already requires keeps its constraint and its section; `add`
  says so when the provider asks for another constraint or for the other section. When the project sets
  `config.sort-packages`, a section that gains a package is sorted as `composer require` sorts it.
- A contribution never replaces a value of the project. Keys the project lacks are added, lists take the items they
  lack, and for anything else the project value stays and `add` says so.
- `add` records in `scaffold-lock.json` what it wrote, and [`vendor/bin/scaffold remove`](console.md#remove) takes back
  what the project still holds as it was written and no other allowed provider records or contributes; a section or a
  list `add` created goes once it is empty. A value the project changed stays and `remove` names it. Contributions of a
  provider added before scaffold `0.6.0` are not recorded: `remove` names them and leaves them.

## External manifest

Point `extra.scaffold.manifest` at a JSON file inside the provider. `php-forge/baseline` declares:

```json
{
    "name": "php-forge/baseline",
    "type": "library",
    "extra": {
        "scaffold": {
            "manifest": "scaffold.json"
        }
    }
}
```

and ships this `scaffold.json`:

```json
{
    "copy": [
        { "from": "metadata/.editorconfig", "to": ".editorconfig" },
        { "from": "metadata/gitattributes", "to": ".gitattributes" },
        { "from": "metadata/.gitignore", "to": ".gitignore" },
        { "from": "metadata/.styleci.yml", "to": ".styleci.yml" },
        {
            "from": "metadata/composer-require-checker.json",
            "to": "composer-require-checker.json"
        },
        { "from": "metadata/.github/linters", "to": ".github/linters" }
    ],
    "modes": {
        ".editorconfig": "append",
        ".gitignore": "append",
        "composer-require-checker.json": "preserve"
    }
}
```

The provider keeps its templates under `metadata/`, so its own `.gitignore` and `.editorconfig` never leak into
consumers. The `.github/linters` directory entry copies every file below it with the default `replace` mode.

The manifest path is resolved inside the provider's install directory; it must be relative and must not contain `..`. An
external manifest may contain only the manifest keys of the table above.

## Inline manifest

The manifest keys can also sit directly under `extra.scaffold` of the provider's `composer.json`. A package that is both
a provider and a consumer keeps its consumer keys (`allowed-packages`, `auto`, `ignore`, `layer`) in the same block;
they apply only when the package is the root project. `php-forge/coding-standard` combines an external manifest with its
own consumer configuration:

```json
{
    "name": "php-forge/coding-standard",
    "extra": {
        "scaffold": {
            "manifest": "scaffold.json",
            "allowed-packages": ["php-forge/baseline"]
        }
    }
}
```

Its `scaffold.json` seeds two files that the consumer owns afterwards:

```json
{
    "copy": [
        { "from": "src/config/ecs.php", "to": "ecs.php" },
        { "from": "src/config/rector.php", "to": "rector.php" }
    ],
    "modes": {
        "ecs.php": "preserve",
        "rector.php": "preserve"
    }
}
```

An inline manifest with a `merge` override: `.env.dist` would default to `text`, which compares whole lines; `ini`
compares keys, so a consumer `APP_ENV=prod` is kept and no second `APP_ENV` line is added.

```json
{
    "extra": {
        "scaffold": {
            "copy": [{ "from": "stubs/env.dist", "to": ".env.dist" }],
            "modes": { ".env.dist": "append" },
            "merge": { ".env.dist": "ini" }
        }
    }
}
```

## Glob syntax

Patterns in `exclude`, `modes` and `merge` match the whole forward-slash path:

| Token   | Matches                                                                                  |
| ------- | ---------------------------------------------------------------------------------------- |
| `*`     | Any sequence of characters except `/`.                                                   |
| `**`    | Any sequence of characters, `/` included.                                                |
| `**/`   | Zero or more directory levels, so `**/.gitignore` also matches the root `.gitignore`.    |
| `?`     | One character except `/`.                                                                |
| `{a,b}` | One of the comma-separated alternatives (one level; braces without a comma are literal). |
| other   | The character itself, byte for byte.                                                     |

## Default excludes

These patterns are always skipped while walking a `copy` directory, so a provider never ships its own development files.
They are matched against the provider-relative source path. The generated API reference lists the exact current
[`DefaultExcludes::PATTERNS`](https://yii2-framework.github.io/docs/extensions/scaffold/reference/manifest/defaultexcludes/#const-PATTERNS);
the guide does not duplicate that implementation-owned list.

Patterns match the whole path from the provider root: `.gitignore` excludes the root `.gitignore`, not
`metadata/.gitignore`. To ship a file that matches a default exclude, such as `runtime/.gitignore`, list it explicitly
in `copy`.

## Security model

- **Allowlist**: only packages listed in the consumer's `allowed-packages` are read; any other installed package is
  ignored. The console commands report lock entries of providers that are no longer allowed and never read from or write
  to them.
- **Paths**: manifest paths and patterns must be relative without `..`, and so must every destination and source of
  `scaffold-lock.json`, checked when the lock is read, since a pull request can edit it and `prune --force` deletes its
  destinations. Before each write, the source must resolve inside the provider root and the destination inside the
  project root, also through symbolic links, a dangling symbolic link included. `scaffold-lock.json` and the root
  `composer.json` (or the file `COMPOSER` names, when it is inside the project root) are never valid destinations: a
  provider that maps one fails to load, on every command, with
  `Destination "composer.json" is the root manifest of the project; a provider contributes to it through the "composer" key of its manifest.`
- **Failures are loud**: an invalid manifest of an allowed provider fails the Composer run before any file is written;
  see [Output and failure policy](configuration.md#output-and-failure-policy).

## Test a provider locally

Install the provider into a scratch project through a path repository and run the inspection commands:

```json
{
    "repositories": [{ "type": "path", "url": "../baseline", "options": { "symlink": false } }],
    "require-dev": {
        "php-forge/baseline": "@dev",
        "php-forge/scaffold": "^0.7"
    },
    "config": {
        "allow-plugins": { "php-forge/scaffold": true }
    },
    "extra": {
        "scaffold": { "allowed-packages": ["php-forge/baseline"] }
    }
}
```

```bash
composer install
vendor/bin/scaffold status
vendor/bin/scaffold diff --all
```

## Next steps

- 📖 [Readme](../README.md)
- 🔀 [File Modes](modes.md)
- 🖥️ [Console Commands](console.md)
