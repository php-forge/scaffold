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
| `layers`   | No               | Object of layer name to a manifest of its own: variants of the provider a project chooses one of. See [Layers](#layers-several-variants-in-one-provider).                                   |

Rules:

- Any other key is rejected, so a typo such as `mode` fails the Composer run instead of silently changing a mode:
  `Manifest contains unknown key "mode". Allowed keys: composer, copy, exclude, extends, merge, modes, remove.`
- Every path and pattern must be relative and must not contain `..` segments; absolute paths, `\` prefixes and Windows
  drive letters are rejected. A path listed in `copy` must exist in the provider.
- Paths and patterns are read with forward slashes and without empty or `.` segments, so `./a.txt`, `.\a.txt` and
  `a.txt` name the same destination in `copy`, in the patterns of every key and in the project's `ignore`. When two
  spellings of one pattern appear in `modes` or `merge`, the first one wins.
- `scaffold-lock.json` and the `file` argument of `diff`, `eject` and `reapply` drop empty and `.` segments too, so
  `./a.txt` finds the entry of `a.txt`. A backslash there stays part of the file name.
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
- `status`, `diff`, `reapply` and `prune` report such a provider like one whose manifest cannot be loaded.
- When any provider declares `extends`, a provider named more than once in `allowed-packages` is applied once, at its
  first position.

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
[layer](configuration.md#layer)); `vendor/bin/scaffold add <package> --layer=<name> --yes` writes the selection; without
`--yes` it only shows the plan. The provider is still one package: it is listed once in `allowed-packages`, and the lock
records it under its package name whatever the layer.

What the project gets is the body of the provider with the selected layer laid over it:

- `copy`, `exclude`, `extends` and `remove` of the layer follow the ones of the provider.
- An entry of `modes` or `merge`, or a section of `composer`, replaces the entry of the provider with the same name.
- `summary` (a string), `requires-tools` (a list of executable names) and `recommended` (`true` or `false`) describe the
  layer to a tool that offers the choice; scaffold checks their shape and does nothing else with them. A provider
  recommends at most one layer, the one a chooser offers already selected; a project still gets a layer only by
  selecting it.

Rules that are checked before anything is written:

- The shape of every layer is validated, selected or not: its keys, its entries and their types. Whether the paths in
  `copy` exist is checked only for the layer a project selects, when its files are resolved.
- A layer the provider does not declare stops the run:
  `The provider has no layer "tailwind". Available layers: bootstrap, plain.`
- A provider with no `copy` of its own ships files only through its layers; a project that lists it without selecting
  one stops with `The provider ships its files through layers; select one of: bootstrap, plain.`
- A project that selects a layer of a provider without `layers` stops too.
- A layer cannot declare `layers`.

Changing the selection changes what the provider ships: the files only the old layer shipped become orphans (see
`prune`), and the files of the new layer are written on the next run. A selection changed by hand leaves the
[`composer` contributions](#contributing-to-composerjson) of the old layer in `composer.json`; to switch them too, run
`vendor/bin/scaffold remove <package> --yes`, then `add <package> --layer=<name> --yes`.

## Contributing to composer.json

A provider can declare what a project needs in its root `composer.json` to use it: a package to require, a plugin to
allow, a script, an autoload rule.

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
  says so when the provider asks for another constraint or for the other section.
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
a provider and a consumer keeps its consumer keys (`allowed-packages`, `auto`) in the same block; they apply only when
the package is the root project. `php-forge/coding-standard` combines an external manifest with its own consumer
configuration:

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
- **Paths**: manifest paths and patterns must be relative without `..`. Before each write, the source must resolve
  inside the provider root and the destination inside the project root, also through symbolic links, a dangling symbolic
  link included. `scaffold-lock.json` is never a valid destination.
- **Failures are loud**: an invalid manifest of an allowed provider fails the Composer run before any file is written;
  see [Output and failure policy](configuration.md#output-and-failure-policy).

## Test a provider locally

Install the provider into a scratch project through a path repository and run the inspection commands:

```json
{
    "repositories": [{ "type": "path", "url": "../baseline", "options": { "symlink": false } }],
    "require-dev": {
        "php-forge/baseline": "@dev",
        "php-forge/scaffold": "^0.6"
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
