# Upgrading Scaffold

This file lists, for each release, the changes that need an action from you or that change what you see when scaffold
runs. Features that need neither are described in the [documentation](README.md#documentation) and the
[changelog](CHANGELOG.md).

## Upgrading from 0.7.x to 0.8.0

### A provider can declare groups that take several layers

The manifest key `groups`, next to `layers`, says which groups of a provider take several layers (see
[A group that takes several layers](docs/providers.md#a-group-that-takes-several-layers)). A manifest written for 0.7
behaves the same. A provider that declares `groups` needs this release in the project: 0.7 rejects its manifest on every
command with `Manifest contains unknown key "groups". Allowed keys: ...`.

## Upgrading from 0.6.x to 0.7.0

### A provider cannot ship the root `composer.json` as a file

In 0.6, a provider could map the root `composer.json` (or the file `COMPOSER` names) in `copy`, for example in the
`append` mode. From 0.7.0 that destination is reserved, as `scaffold-lock.json` already was, and a provider that maps
either fails to load on every command, before anything is written:
`Destination "composer.json" is the root manifest of the project; a provider contributes to it through the "composer" key of its manifest.`
Move what such a stub adds into the `composer` key of the manifest (see
[Contributing to composer.json](docs/providers.md#contributing-to-composerjson)), which `add` writes and `remove` takes
back. A provider that maps `scaffold-lock.json` used to fail only that file; it now fails to load like any other invalid
manifest.

### A provider listed twice in `allowed-packages` counts once

In 0.6, a provider named more than once in `allowed-packages` was applied at each position unless some provider declared
`extends`. From 0.7.0 it counts once, at its first position, in every command. Remove the repeated names; a project that
relied on a later position must move the name there.

### A list in `extra.scaffold.layer` selects layers

The release adds [groups of layers](docs/providers.md#groups-one-layer-of-each): a provider puts its layers in groups,
and a project takes one layer of each, as a list in [`extra.scaffold.layer`](docs/configuration.md#layer). A project or
a provider written for 0.6 behaves the same on 0.7, and `scaffold-lock.json` keeps its format, with one exception.

In 0.6, a list as the selection of a provider selected nothing, so `add --layer` replaced it and a provider that ships
files only through its layers stopped the run. From 0.7.0 the list selects the layers it names:

```json
{
    "extra": {
        "scaffold": {
            "layer": {
                "acme/starter-frontend": ["bootstrap"]
            }
        }
    }
}
```

Before you upgrade, look for a list under `extra.scaffold.layer`. Replace it with the name of the layer you want, or
take the entry out; otherwise the next run applies the layers it names, or stops when they are two layers without a
group or a name the provider does not declare. A list of non-empty names is the only new form; an empty string, an empty
list or a list with any other entry is an error, as the next section describes.

### A malformed `extra.scaffold` is an error

In 0.6, scaffold read what it could of `extra.scaffold` and skipped the rest: a non-string entry of `allowed-packages`
printed `[scaffold] Non-string entry in allowed-packages ignored.`, an `ignore` entry that was not a non-empty string
was dropped, a `layer` selection that was an empty string, an empty list or an object selected nothing, and an
`extra.scaffold` that was not an object counted as absent. From 0.7.0 `extra.scaffold` is checked when it is read, and a
value that is not of the kind its key holds stops the Composer run and every command but `eject` and `providers` before
anything is written, with one error that names the key:

```text
extra.scaffold.allowed-packages in composer.json must be a list of package names.
extra.scaffold.ignore in composer.json must be a list of non-empty paths or glob patterns.
extra.scaffold.layer.acme/starter-runtime in composer.json must be a layer name or a non-empty list of layer names.
```

Before you upgrade, make `allowed-packages` and `ignore` lists of non-empty strings, `layer` an object whose values are
a layer name or a non-empty list of them, and take out a selection that selects nothing. The `auto` key and the keys
scaffold does not know behave as before. See the [configuration reference](docs/configuration.md).

### A malformed `scaffold-lock.json` is an error

In 0.6, scaffold read what it could of `scaffold-lock.json`: a `providers` or `files` value that was not an object
counted as empty, `./a.txt` addressed the entry of `a.txt`, an entry without a provider was listed with `?`, `reapply`
warned about an unknown merge strategy and used the default, and a malformed `composer` record was skipped. From 0.7.0
the lock is checked when it is read, and a key that does not hold what scaffold writes there stops the Composer run and
every command before anything is written, with one error that names the key:

```text
Lock file "/app/scaffold-lock.json" is not valid: files."a.txt".mode must be append, prepend, preserve or replace.
Lock file "/app/scaffold-lock.json" is not valid: files."./a.txt" must be a relative path without empty, "." or ".." segments.
```

A lock that scaffold wrote passes, also one from 0.2.x without `stub-hash` or from 0.5.1 without `composer`, and the
keys scaffold does not know are kept as before. A lock written by 0.4.x or earlier for a provider whose manifest spells
a path with `./` or `//` holds that spelling: run `composer install` with 0.6 once before you upgrade, or write the
destination and its `source` in their canonical form. 0.6 leaves the entry of an ejected file as it is: write its
destination and its `source` by hand. See the [configuration reference](docs/configuration.md#scaffold-lockjson).

### A layer merges its `composer` sections with the provider's

In 0.6, a `composer` section a layer declares replaced the section of the same name in the provider, so a layer that
added one script dropped every script of the provider. From 0.7.0 the sections merge key by key: the layer adds its keys
and wins on a key both give, a list included. A provider whose layer relied on dropping keys of the provider must leave
those keys out of its own section. A project that already took such a layer gets the keys of the provider the next time
`add` changes its selection.

### `add` replaces the layer of a group

In 0.6, `add <package> --layer=<other>` stopped when the project already took a layer of the provider, and named the
`remove` to run first. From 0.7.0 it takes the new layer in place of the one of the same group, or of the one layer
without a group, in one step, and shows the whole change in its plan.

A provider that declares `group` or `requires-groups` needs scaffold 0.7: 0.6 rejects both keys as unknown. Raise the
constraint of such a provider to `^0.7` when it starts using them.

### `remove` takes the lines of the provider out of shared files

In 0.6, `vendor/bin/scaffold remove <package>` left the lines the provider had added to an `append` or `prepend` file
that another allowed provider also ships. From 0.7.0 those lines go, unless another allowed provider ships them too, as
`remove --layer` takes out the lines of a layer: your lines stay, except a line of yours that is identical to one of the
provider, which goes with it, since the two cannot be told apart. Run `remove` without `--yes` first: the plan shows the
diff of each of those files. A file only the removed provider shipped is still an orphan for `prune`.

`scaffold-lock.json` is deleted, instead of written with nothing in it, when a write would leave it recording nothing,
as `prune --force` does after the last provider is removed. Commit the deletion.

### `diff --exit-code` counts the files `status --exit-code` counts

In 0.6, `diff --exit-code` exited with `1` for every file whose diff it printed, and with `0` for an orphan, so it could
fail where `status --exit-code` passed and pass where it failed. From 0.7.0 both count the same tracked files:

- A `preserve` file the project edited, and an adopted `preserve` file whose stub did not change, no longer make
  `diff --exit-code` exit with `1`; `diff` still prints their difference to the stub.
- An orphan makes `diff --exit-code` exit with `1`, as it makes `status --exit-code` exit with `1`; run `prune`.
- An adopted file that its provider ships as `replace` now, which every run skips as user-modified, is `modified` in
  `status`, or `conflict` once its stub changes, where 0.6 reported `synced`; `status --exit-code` exits with `1` for
  it. Take the provider version with `reapply <file> --force`, or keep yours with `eject <file> --yes`.
- An unmodified `replace` file that differs from its stub is `outdated` even when the stub did not change since the last
  run, because the next run rewrites it.

### `remove` waits for a provider that cannot be read

In 0.6, `vendor/bin/scaffold remove <package>` took nothing back from `composer.json` while another allowed provider was
not installed or could not be read, named every contribution the project still held, and removed the provider, leaving
those values for you to review. From 0.7.0 it refuses and changes nothing:

```text
[scaffold] "acme/layer" cannot change while "acme/base" is allowed but not installed or cannot be read, since it may need what "acme/layer" contributes; run "composer require acme/base" or repair its manifest, or check extra.scaffold.allowed-packages, then run the command again.
```

Install or repair that provider, or take it out of `extra.scaffold.allowed-packages`, and run `remove` again: it then
takes back what the provider contributed. `add` and `remove --layer` refuse a change of the selection of layers the same
way; a first `add` of a provider is applied as before.

### Commands that messages name quote their arguments

A message that names a command to run writes a package, layer or file name the shell would split or expand in single
quotes, so the command can be copied as it is: `scaffold eject 'my file.txt' --yes` where 0.6 printed
`scaffold eject my file.txt --yes`. Names without such characters are written as before. A script that matches these
messages for such names needs the quoted form.

The commands the messages name also perform the step now. Where 0.6 printed `vendor/bin/scaffold add <package>` for an
extended provider that is not allowed, `vendor/bin/scaffold remove <package>` for a provider another provider extends,
and `vendor/bin/scaffold` for a run with `auto: false`, 0.7 prints `vendor/bin/scaffold add <package> --yes`,
`vendor/bin/scaffold remove <package> --yes` and `vendor/bin/scaffold sync`.

### `add` prints its requirement notices on stderr, and `reapply` reports a manifest that does not load

In 0.6, `add` printed `composer.json requires new packages` on stdout. From 0.7.0 the line goes to stderr, with the
other notices, as do the lines `add` prints when it replaces a layer:
`composer.json requires ... with another constraint` and `composer.json no longer requires ...`. The line also names a
package once: in 0.6 a package the provider asks for in `require` and in `require-dev` appeared twice in the list.

In 0.6, `reapply` said nothing about an allowed provider whose manifest could not be loaded and exited with `0`. From
0.7.0 it prints the failure on stderr, as `status` and `diff` do, counts it as an error and exits with `1`; it still
reapplies the files the lock records.

### `reapply` reports a file whose bytes do not change as already up to date

In 0.6, `reapply` printed `Reapplied "<file>".` and counted the file as written for every `replace` file it wrote from
its stub, also when the file already held the same bytes. From 0.7.0 such a file is reported as
`"<file>" is already up to date.` and counted as unchanged, with or without `--force`, as `append` and `prepend` files
already were and as `reapply --dry-run` shows it. A script that counts the `Reapplied` lines or reads the `written`
total sees only the files whose content changed.

### A `list` entry that would override a negation lands before it

In 0.6, the `list` strategy appended a missing entry after every line of the destination, so `*.log` added below a
project `!keep.log` ignored `keep.log` again. From 0.7.0 such an entry goes before the block of that negation (see
[list](docs/modes.md#list)). A file that already holds the entry is not rewritten: if 0.6 wrote it below the negation,
move it above by hand. A stacked file whose later stub overrides a negation of an earlier stub gets a new `stub-hash` in
`scaffold-lock.json` on the next `sync`; commit it.

### `providers` shows the layers the project selects

`providers` prints a third column, `Layers`, with the layers `extra.scaffold.layer` selects of each provider, separated
by a comma and a space (`nginx, vscode`); it is empty for a provider without a selection. A script that reads the table
needs to expect the third column.

### `MergeStrategy` gained `remove()`

`PHPForge\Scaffold\Merge\MergeStrategy` declares `remove(string $provider, string $consumer, array $kept): string`.
Scaffold resolves only its own strategies, so this affects only code that implements the interface itself: add the
method, returning `$consumer` unchanged when the strategy cannot take entries out.

Raise the constraint to `^0.7` and run `composer update php-forge/scaffold`.

## Upgrading from 0.5.x to 0.6.0

### `remove` takes back what `add` wrote into composer.json

In 0.5.1, `vendor/bin/scaffold remove` left every [`composer`](docs/providers.md#contributing-to-composerjson)
contribution of the provider in the root `composer.json` and named it. A script that ran a file of the provider then
failed once `prune` deleted the file:

```text
Could not open input file: docker/host-user.php
```

From 0.6.0, `add` records what it writes under a new key, [`composer`](docs/configuration.md#scaffold-lockjson), of
`scaffold-lock.json`, and `remove` takes back what the project still holds as it was written, unless another allowed
provider records or contributes it. A section or a list `add` created goes once it is empty. A value the project changed
stays and is named, as every contribution was before. Run `remove` without `--yes` first: the plan shows each line that
goes.

A requirement taken back leaves its package installed. `remove` then prints `[scaffold] Updated composer.json.` instead
of asking for `composer update --lock`, which would not uninstall it, and its last line names the `composer update` to
run. To keep a package a provider required, give it a constraint of your own before the `remove`.

A provider added with 0.5.1 or earlier has no record, so `remove` leaves its contributions and names them as before;
take out by hand the ones you no longer need. Running `add` again does not record them, because `composer.json` already
holds them.

`scaffold-lock.json` keeps its format otherwise: `composer` is one more top-level key, written only after an `add` that
contributes something, and 0.5.1 keeps it as a key it does not know.

Raise the constraint to `^0.6` and run `composer update php-forge/scaffold`.

## Upgrading from 0.4.x to 0.5.x

No change is required: a project and a provider written for 0.4 behave the same on 0.5, and `scaffold-lock.json` keeps
its format. Raise the constraint to `^0.5` and run `composer update php-forge/scaffold`.

The release adds [layers](docs/providers.md#layers-several-variants-in-one-provider) (several variants in one provider,
selected with [`extra.scaffold.layer`](docs/configuration.md#layer) or `add --layer`) and `require` and `require-dev` in
the [`composer`](docs/providers.md#contributing-to-composerjson) contributions of a provider.

### `add` can leave packages to install

When a provider you add contributes requirements, `add` writes them into `composer.json` and does not install them. Its
last line names the new packages:

```text
[scaffold] composer.json requires new packages (acme/runtime, acme/debug); run "composer update" to install them.
```

Run `composer update` before using the files the provider wrote. A provider without requirements ends as in 0.4, with
`run "composer update --lock"`.

## Upgrading from 0.3.x to 0.4.x

### A provider that overrides a file inherits its mode

When two allowed providers ship the same destination, the later one wins. In 0.3 its file used the mode of its own
manifest, `replace` when the manifest named none. From 0.4, a provider that overrides a destination without naming a
mode for it in `modes` takes the mode, and the merge strategy, the earlier provider declared.

A project is affected only when a later provider overrides a file that an earlier provider declares as `preserve`,
`append` or `prepend`, and names no mode for it. That file is no longer overwritten as a `replace` file: a `preserve`
file stays as the project has it, and an `append` or `prepend` file is merged.

To keep the 0.3 behavior, name the mode in the manifest of the overriding provider:

```json
{
    "copy": ["config"],
    "modes": {
        "config/params.php": "replace"
    }
}
```

### Providers that append to the same file all contribute

In 0.3, when two allowed providers shipped the same destination in the `append` or `prepend` mode, only the stub of the
later one was merged into the file. From 0.4 every stub is merged, in the order the providers are applied, and the later
provider is the one the lock records.

A project is affected only when two of its providers ship the same `append` or `prepend` destination: on the first run
after the upgrade the lines of the earlier provider arrive in the file. To keep only the later stub, list the
destination in the `remove` key of the later provider and name its mode in `modes` again.

### `append` merges `*.json` files as JSON

In 0.3 a `*.json` destination in the `append` mode used the `text` strategy, which adds lines and breaks the document.
From 0.4 it uses the new `json` strategy, which merges objects by key. To keep the old behavior for a file, name the
strategy in the manifest: `"merge": {"data.json": "text"}`.

### Overrides are reported once per pair of providers

In 0.3 every run printed one line for each file that a later provider took from an earlier one:

```text
[scaffold] "config/web.php" from "acme/layer" overrides "acme/base" (last provider in allowed-packages wins).
```

From 0.4 the run prints one line per pair of providers, with the number of files:

```text
[scaffold] "acme/layer" overrides 12 files of "acme/base" (last provider in allowed-packages wins).
```

A script that reads the old line has to change. To see which provider writes each file, run
`vendor/bin/scaffold status`.

## Upgrading from yii2-extensions/scaffold 0.2.x to php-forge/scaffold 0.3.x

### Rename the package

The package moved from `yii2-extensions/scaffold` to `php-forge/scaffold`. Composer cannot rename a package, so change
both keys in the same commit; a project whose `allow-plugins` still names only the old package fails non-interactive
installs because the new plugin is not allowed.

```json
{
    "require-dev": {
        "php-forge/scaffold": "^0.3"
    },
    "config": {
        "allow-plugins": {
            "php-forge/scaffold": true
        }
    }
}
```

Remove `yii2-extensions/scaffold` from `require-dev` and from `config.allow-plugins`, then run:

```bash
composer update php-forge/scaffold --with-all-dependencies
vendor/bin/scaffold status --exit-code
git diff
```

`vendor/bin/scaffold` and `extra.scaffold` keep their names. Existing 0.2 lock files are still readable. See the changes
to the lock and provider manifests below.

### PHP API

The namespace moved from `yii\scaffold` to `PHPForge\Scaffold`. If you call Scaffold from PHP, changing imports is not
enough:

- `DiffService::run()` and `StatusService::run()` now take a `ProjectContext` instead of project path arguments.
- `DiffService::buildDiff()` and `StatusService::getStatuses()` were removed. For scripts, use
  `vendor/bin/scaffold diff` or `vendor/bin/scaffold status --format=json`.
- `ManifestLoader::load()` was split into `loadFromExtra()` and `loadFromPath()`.
- `LockFile::getHashAtScaffold()` was removed; read the entry's `hash` from `LockFile::read()`.
- `Plugin` no longer implements Composer's `Capable` interface.

### Dependencies

- `symfony/console` `^7.4 || ^8.0` (Symfony Console 8 requires PHP 8.4).
- [`php-forge/diff`](https://github.com/php-forge/diff) renders the unified diffs with Git's default algorithm (Myers
  with the indent heuristic).
- `composer/composer` and `sebastian/diff` are no longer installed with the plugin. A project that relied on them
  transitively must require them itself.
- Require the plugin in `require-dev`: with `require`, a fresh `composer install --no-dev` scaffolds production builds.

### First run after the upgrade

The first `composer update` or `composer install` with 0.3 can change files that 0.2 left alone. Review `git diff`:

- `append` files are now merged on every run with a format-aware strategy (`ini` for `.editorconfig`, `list` for
  `.gitignore` and other ignore files, `text` otherwise), so provider entries that 0.2 never delivered are added.
  Existing keys and entries are never changed or duplicated. See
  [File Modes](https://github.com/php-forge/scaffold/blob/9137e327e0fa198a5977c9cbd708ce53c4ac7f2a/docs/modes.md#append).
- `prepend` is idempotent: the block is added only when the file does not contain it.
- A `replace` file that exists but is not tracked yet is still overwritten on adoption, now with an
  `Overwrote untracked existing file "<file>"` warning that points to `git diff` and `eject`.
- Lock entries gain `stub-hash` when they are applied again. Until then `status` prints
  `[scaffold] N entries lack stub-hash; run composer install to refresh.`

### scaffold-lock.json

The format is additive; a 0.2 lock is read as is. Entries gain `stub-hash` (hash of the provider source at the last
apply), and, when they apply, `merge`, `ejected: true` and `adopted: true`. The file is now written with sorted keys and
a trailing newline, so the first write produces a reordering diff. Unknown keys are kept. See
[Configuration Reference](https://github.com/php-forge/scaffold/blob/9137e327e0fa198a5977c9cbd708ce53c4ac7f2a/docs/configuration.md#scaffold-lockjson).

### Composer runs

- A run that writes files or needs attention prints a summary line, such as
  `[scaffold] 2 files written, 7 unchanged, 1 conflict, 1 orphan, 1 warning.`; 0.2 printed nothing on success.
- These failures now fail the Composer command with exit code `1` instead of a message and exit code `0`: an unreadable
  or conflicted `scaffold-lock.json`, an invalid manifest of an allowed provider (nothing is applied), and a file that
  cannot be applied.
- Provider manifests with unknown keys are rejected. Check the providers you maintain: a typo such as `mode` instead of
  `modes` used to be ignored silently.
- An allowed provider that is not installed is reported as
  `Provider "<name>" is allowed but not installed; check extra.scaffold.allowed-packages or require it.`
- Files that no allowed provider ships anymore are listed as orphans on every run, with the `prune` hint; they are never
  deleted by Composer.
- `post-create-project-cmd` no longer applies a second time after `post-update-cmd`, so templates without
  `composer.lock` no longer get duplicated `prepend` blocks.

### Console commands

- `diff` reversed its direction: it shows what applying the provider would change, from the current file (`a/`) to the
  result of the apply (`b/`). 0.2 diffed from the stub to the current file. It needs a `<file>` or `--all`; without
  either it exits with `2`.
- `status` has new states (`pending`, `outdated`, `conflict`, `orphan`, `ejected`), a summary line, provider version
  drift on stderr, `--format=json`, and exits with `1` when an entry is in the `error` state. Add
  `vendor/bin/scaffold status --exit-code` to CI to fail on drift.
- `reapply` merges `append` and `prepend` files instead of refusing them, rewrites them from the stub with `--force`,
  skips orphans, ends with a summary line, and exits with `1` when an entry is skipped for an error (provider not
  allowed, unsafe entry, missing stub, unknown mode, read or write failure). It never reads providers that are not in
  `allowed-packages`.
- `eject` is durable: the entry stays in the lock with `ejected: true`, and no Composer run writes the file again. In
  0.2 the entry was removed and the next `composer install` overwrote the file. `reapply <file> --force` takes it back.
- `providers` sizes its columns to their content, like the `status` and `prune` tables.
- New commands: `sync` (apply the providers outside Composer, the bootstrap for `auto: false`) and `prune` (review and
  remove orphans).
- Every command finds the project root by walking up to the nearest `composer.json`, and accepts the global
  `--working-dir` (`-d`) option.

### Providers

- New manifest key `merge` selects the `append` strategy per destination.
- Brace alternatives `{a,b}` now work in `exclude`, `modes` and `merge` patterns.
- Default excludes gained `.git` as a file, `node_modules/**`, `.idea/**` and `.DS_Store`.
