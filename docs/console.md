# Console commands

The plugin ships a standalone [Symfony Console](https://symfony.com/doc/current/components/console.html) application at
`vendor/bin/scaffold`. It needs no framework bootstrap and works in any Composer project. Run `vendor/bin/scaffold list`
for the command list and `vendor/bin/scaffold <command> --help` for the options of one command.

| Command     | Purpose                                                                                                     |
| ----------- | ----------------------------------------------------------------------------------------------------------- |
| `status`    | Shows the state of every tracked and pending file; `--exit-code` gates CI.                                  |
| `diff`      | Shows what applying the provider would change, as a Git-style unified diff.                                 |
| `reapply`   | Applies the stubs of tracked files again; `--force` rewrites every shipped file, whatever its state.        |
| `eject`     | Marks a file as owned by the project, so scaffold never writes it again.                                    |
| `prune`     | Lists the files no allowed provider ships anymore; `--force` removes them.                                  |
| `sync`      | Applies every allowed provider outside Composer, as `composer install` would.                               |
| `providers` | Lists the providers recorded in `scaffold-lock.json` with their file counts and selected layers.            |
| `add`       | Lists an installed provider in `allowed-packages`, merges what it contributes to `composer.json` and syncs. |
| `remove`    | Takes a provider, or one of its layers, out of the project, takes back what `add` wrote for it, and syncs.  |

## Project root and global options

Every command looks for the project root by walking up from the current directory to the nearest `composer.json` (or the
file named by the `COMPOSER` environment variable), so `cd src && ../vendor/bin/scaffold status` works. The global
option `--working-dir=<path>` (`-d <path>`) starts the search from another directory:

```bash
vendor/bin/scaffold --working-dir=../app status
```

The vendor directory follows `COMPOSER_VENDOR_DIR`, then `config.vendor-dir`, then `vendor`. Provider roots come from
the project's `vendor/composer/installed.php`, so custom installers and symlinked path repositories resolve correctly;
the path recorded in the lock is the fallback.

Every command except `eject`, `providers` and `add` reads only the providers listed in
`extra.scaffold.allowed-packages`. `status`, `diff` and `reapply` report a lock entry whose provider is no longer
allowed on stderr (`[scaffold] "<file>": provider "<name>" is not in extra.scaffold.allowed-packages; skipped.`); `diff`
and `reapply` then exit with `1` without touching the file. `prune` lists such entries as orphans.

Tables, diffs and summary lines go to stdout; notices, warnings and errors go to stderr, prefixed with `[scaffold]`. The
notices that go with the plan of `add` and `remove` (the plugin they allow, a value that stays, a requirement that is
not moved) are the exception: they are on stdout, before the diff. On an ANSI-capable terminal, diffs are colorized;
pass `--no-ansi` for plain output.

## status

```text
vendor/bin/scaffold status [--format=table|json] [--exit-code]
```

Compares every tracked file with the disk and with the current provider stubs, and lists the provider files that are not
tracked yet. Output after a provider release that changed `.styleci.yml` (edited in the project) and dropped
`.github/linters/.gitleaks.toml`:

```text
File                                        Provider                   Mode      Status
-----------------------------------------------------------------------------------------
.editorconfig                               php-forge/baseline         append    synced
.gitattributes                              php-forge/baseline         replace   synced
.github/linters/.codespellrc                php-forge/baseline         replace   synced
.github/linters/.editorconfig-checker.json  php-forge/baseline         replace   synced
.github/linters/.gitleaks.toml              php-forge/baseline         replace   orphan
.github/linters/.markdown-lint.yml          php-forge/baseline         replace   synced
.gitignore                                  php-forge/baseline         append    synced
.styleci.yml                                php-forge/baseline         replace   conflict
composer-require-checker.json               php-forge/baseline         preserve  synced
ecs.php                                     php-forge/coding-standard  preserve  synced
rector.php                                  php-forge/coding-standard  preserve  synced
[scaffold] 11 files: 9 synced, 1 conflict, 1 orphan.
```

The generated
[`FileStatus` API reference](https://yii2-framework.github.io/docs/extensions/scaffold/reference/services/filestatus/)
defines every state. A tracked file gets the first applicable state in this evaluation order: `ejected`, `error` for an
unsafe destination (a reserved file, or a path that leaves the project through a symbolic link), `orphan`, `missing`,
`error` for a read, manifest or stub failure, `conflict`, `modified`, `outdated`, then `synced`. After tracked entries,
provider mappings without a lock entry are reported as `pending`.

A tracked file that another provider ships now, because a layer was added or dropped, shows both in the `Provider`
column as `<recorded> -> <next>`; its state is already compared with the stub of the next provider. In the JSON report
the same file carries `next-provider`. The next provider is the one that ships the file now: it becomes the recorded one
when a run or `reapply` writes the file, so a `conflict` file keeps showing both until you resolve it. An ejected file,
and a file whose recorded provider cannot be loaded, show only the recorded provider.

Notices on stderr:

- Provider version drift between the lock and the installed package:
  `[scaffold] php-forge/baseline: lock 0.2.0, installed 0.2.1 (run composer install).`
- Entries written before stub hashes were recorded:
  `[scaffold] 3 entries lack stub-hash; run composer install to refresh.`
- Lock entries of providers that are no longer allowed, and manifests that cannot be loaded.
- Two selected layers of a provider that give one key of `composer.json` different values, as a provider release can
  make them, so `add` of that provider stops. The next line names the `remove` that takes one of them out, the second if
  `remove` accepts it, else the first. It names none when no single layer can go: each one's group is required by
  another selected layer, or the layers that would stay still clash:
  `[scaffold] Selected layers of "acme/starter-runtime": The layers "nginx" and "vscode" contribute different values to "scripts.serve" of composer.json.`
  `[scaffold] Run "vendor/bin/scaffold remove acme/starter-runtime --layer=vscode --yes" to take the layer "vscode" out of the selection of "acme/starter-runtime".`
  `diff`, `prune`, `reapply`, `sync`, and `composer install`, `update` and `create-project` unless `extra.scaffold.auto`
  is `false`, print it too. The files of both layers still apply, and no exit code changes, `--exit-code` included.

`--format=json` prints one JSON document on stdout and nothing else:

```json
{
    "files": {
        ".styleci.yml": {
            "provider": "php-forge/baseline",
            "mode": "replace",
            "status": "conflict"
        }
    },
    "providers": {
        "php-forge/baseline": {
            "lock": "0.2.1",
            "installed": "0.2.1"
        }
    },
    "summary": {
        "total": 11,
        "synced": 9,
        "pending": 0,
        "outdated": 0,
        "modified": 0,
        "conflict": 1,
        "missing": 0,
        "orphan": 1,
        "ejected": 0,
        "error": 0
    }
}
```

| Key         | Type                                                                                                                                                                 |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `files`     | Object keyed by destination; each value has `provider`, `mode` and `status` (one of the states above), and `next-provider` when another provider ships the file now. |
| `providers` | Object keyed by the providers recorded in the lock; `lock` and `installed` are version strings or `null`.                                                            |
| `summary`   | `total` and one count per state, always all ten keys, in the order shown.                                                                                            |

`status` exits with `1` when any file is in the `error` state. With `--exit-code`, it also exits with `1` when any file
is neither `synced` nor `ejected`, `pending` included. A `modified` file in the `preserve` mode does not count: it is
seeded once for the project to edit, as a configuration file with a generated key is. `diff --exit-code` counts the same
tracked files. This is the CI gate:

```bash
vendor/bin/scaffold status --exit-code
```

## diff

```text
vendor/bin/scaffold diff <file> | --all [--exit-code]
```

Shows what applying the provider would change right now, as a Git-style unified diff from the current file (`a/<file>`)
to the result of the apply (`b/<file>`), rendered by [php-forge/diff](https://github.com/php-forge/diff) with Git's
default algorithm. `--all` covers every tracked, non-ejected file in lock order and reports orphans without diffing
them. Pass exactly one of `<file>` and `--all`.

```text
[scaffold] .github/linters/.gitleaks.toml: orphan; no allowed provider ships it anymore.
[scaffold] .gitignore: no changes.
[scaffold] .styleci.yml (replace, php-forge/baseline): changes applying the provider would make (user-modified: scaffold skips it; use reapply --force)
--- a/.styleci.yml
+++ b/.styleci.yml
@@ -1,5 +1,5 @@
-preset: psr12
-risky: false
+preset: per
+risky: true

 version: 8.3

```

- `replace` diffs to the stub. A user-modified file gets the suffix
  `(user-modified: scaffold skips it; use reapply --force)`.
- `preserve` diffs to the stub with the suffix `(preserve: applied only with reapply --force)`, named or with `--all`,
  also when the project edited the file or had it before scaffold tracked it.
- `append` and `prepend` diff to the merge result, so a file that already holds every provider entry prints
  `[scaffold] <file>: no changes.`
- A missing file diffs from empty. A file that differs only in line endings prints `differs only in line endings.`
- An ejected file prints `[scaffold] <file>: ejected; scaffold does not manage it (see reapply --force).`

`diff` exits with `1` when the file is not tracked, an entry is unsafe, its provider is not allowed or its manifest
cannot be loaded, or a file cannot be read. With `--exit-code`, it also exits with `1` when a file it covers is one
`status --exit-code` counts: any state but `synced` and `ejected`, orphans included. A `modified` file in the `preserve`
mode, and an adopted `preserve` file whose stub did not change, print their difference to the stub but do not count;
`sync` never changes them. Pending files are not tracked yet, so only `status` covers them.

## reapply

```text
vendor/bin/scaffold reapply [<file>] [--provider=<name>] [--force] [--merge] [--dry-run] [--exit-code]
```

Applies the stubs of the tracked files again and records the new hashes. `<file>` and `--provider` restrict the run to
one destination or one provider. Output on the project of the [`status`](#status) example, where every file that is not
skipped already holds its stub:

```text
[scaffold] ".editorconfig" is already up to date.
[scaffold] ".gitattributes" is already up to date.
[scaffold] ".github/linters/.codespellrc" is already up to date.
[scaffold] ".github/linters/.editorconfig-checker.json" is already up to date.
[scaffold] ".github/linters/.markdown-lint.yml" is already up to date.
[scaffold] ".gitignore" is already up to date.
[scaffold] reapply: 0 written, 6 unchanged, 5 skipped (1 orphaned, 1 user-modified, 3 preserve), 0 errors.
```

with the skip reasons on stderr:

```text
[scaffold] ".github/linters/.gitleaks.toml" is orphaned; run "vendor/bin/scaffold prune" to review.
[scaffold] ".styleci.yml" is user-modified. Use --force to overwrite.
[scaffold] "composer-require-checker.json" uses mode "preserve". Use --force to overwrite.
[scaffold] "ecs.php" uses mode "preserve". Use --force to overwrite.
[scaffold] "rector.php" uses mode "preserve". Use --force to overwrite.
```

- Without `--force`: `replace` files are rewritten unless they are user-modified or adopted; `append` and `prepend`
  files are merged as on a Composer run; existing `preserve` files and ejected files are skipped. A file whose bytes do
  not change, with or without `--force`, is reported as already up to date and counted as unchanged; one that changes is
  reported as `[scaffold] Reapplied "<file>".` and counted as written.
- With `--force`: every matching file is rewritten from its stub, user-modified, adopted, `preserve`, `append`,
  `prepend` and ejected files included; the `ejected` and `adopted` flags are cleared. Consumer additions to `append`
  and `prepend` files are lost.
- With `--merge`: a user-modified `replace` file whose stub changed gets the provider update merged into it instead of
  being skipped; see [Merging a provider update](#merging-a-provider-update). `--force` wins over `--merge`.
- Orphans are always skipped, even with `--force`.
- A file is reapplied from the provider that wins it now, which becomes its owner in the lock, when the lock entry names
  another provider: one removed from `allowed-packages`, or one that a later allowed provider overrides. Skipped files,
  failures and dry runs leave the recorded owner. A provider whose manifest cannot be loaded keeps its files.
- `--dry-run` prints the diff of every file that would change, as `diff` does, and writes nothing. With `--exit-code`, a
  dry run exits with `1` when any file would change.

`reapply` exits with `1` when `<file>` or `--provider` matches no tracked file, when a provider manifest cannot be
loaded, or when an entry is skipped for an error (unsafe entry, provider not allowed, missing stub, read, hash or write
failure, or a merge git cannot do). Skips for user-modified, `preserve`, ejected and orphaned files are not errors, and
neither is a merge that leaves conflict markers.

### Merging a provider update

```bash
vendor/bin/scaffold reapply config/web.php --merge --dry-run   # show what the merge would change
vendor/bin/scaffold reapply config/web.php --merge
```

`--merge` is a three-way merge done by `git merge-file`: it takes what changed between the stub scaffold last wrote and
the stub the provider ships now, and applies it to your edited file. Changes in different places are both kept:

```text
[scaffold] Merged the provider update into "config/web.php".
```

Where you and the provider changed the same lines, the file gets both versions between conflict markers, and you resolve
them as after a `git merge`:

```text
[scaffold] Merged the provider update into "config/web.php" with 1 conflict; resolve the markers in the file.
```

With `--dry-run` nothing is written, and the same case is announced as
`Merging the provider update into "config/web.php" would leave 1 conflict to resolve.` The merged file keeps its
permissions.

When the stub did not change since the last apply, there is nothing to merge: the file stays as it is, and `reapply`
prints `[scaffold] "config/web.php" is user-modified and its provider stub did not change.` and counts it as unchanged.

Scaffold never merges on its own: a Composer run and `sync` keep skipping and reporting the file. After a merge the lock
records the new stub, so the file is still reported as `modified`, and no longer as a `conflict`.

The merge needs the stub scaffold last wrote. Scaffold looks for it in this order:

1. `.scaffold/base/<file>`, where it stores the stub after each merge, once the lock is written. Commit this directory:
   the next merge of the same file starts from it, and no commit of the project holds that stub alone. Your ignore rules
   apply there too, so a pattern such as `*.yaml` leaves `.scaffold/base/config.yaml` out of a plain `git add`; check
   with `git status --ignored .scaffold` and add such a file with `git add --force`.
2. The git history of the file: any committed version, or the staged one, with the hash the lock records. This covers a
   file committed or staged as scaffold wrote it before you edited it.

Scaffold removes the stored copy, and the directories it leaves empty, when the file stops being a merged one: when it
is written again from its stub (`reapply --force`, `sync --force`), ejected or pruned. It does so after the lock is
written; a copy it cannot remove is reported, and `prune` keeps the entry so the next run tries again. Scaffold neither
reads, writes nor removes a copy whose path passes through a symbolic link.

`.scaffold/**` is a default exclude, so the walk of a `copy` directory skips a provider's own `.scaffold/`; a file under
it that a provider lists explicitly in `copy` is still shipped.

When neither has it, the file is skipped as today:

```text
[scaffold] "config/web.php" is user-modified and the version scaffold wrote is not in ".scaffold/base" or in the git history. Use --force to overwrite.
```

That happens when the file was edited before it was ever staged, in a shallow clone that lacks the commit, without git,
or when git stores other bytes than the stub has (line-ending conversion). Adopted files, files several providers stack,
and binary files are not merged.

## eject

```text
vendor/bin/scaffold eject <file> [--yes]
```

Marks a tracked file as `ejected` in `scaffold-lock.json`. The file stays on disk and in the lock. Composer runs and
`sync`, with or without `--force`, never write it again; only `reapply --force` does, and
`vendor/bin/scaffold reapply <file> --force` takes back this file alone.

```text
$ vendor/bin/scaffold eject .styleci.yml
[scaffold] Would eject ".styleci.yml": it will not be managed until reapplied with --force. Run with --yes to confirm.
$ vendor/bin/scaffold eject .styleci.yml --yes
[scaffold] Ejected ".styleci.yml": it will not be managed until reapplied with --force. The file was not deleted from disk.
```

`eject` exits with `1` when the file is not tracked. Ejecting an ejected file prints `is already ejected.` and exits
with `0`.

## prune

```text
vendor/bin/scaffold prune [--force] [--delete-modified] [--exit-code]
```

Lists the orphans: tracked files that no allowed and installed provider ships anymore, because the provider dropped the
file, or the provider was removed from `allowed-packages` or uninstalled. Ejected files are never orphans. Without
`--force`, `prune` only prints a table:

```text
File                            Provider            Disk        With --force
----------------------------------------------------------------------------
.github/linters/.gitleaks.toml  php-forge/baseline  unmodified  delete
[scaffold] prune --dry-run: 1 would be removed, 0 would be kept (modified), 0 errors; run with --force to apply.
```

| Disk         | Meaning                                                                                                | With `--force`                       |
| ------------ | ------------------------------------------------------------------------------------------------------ | ------------------------------------ |
| `unmodified` | The file holds only the provider content of the last apply.                                            | `delete`                             |
| `modified`   | The file changed since the last apply.                                                                 | `keep` (`--delete-modified` deletes) |
| `merged`     | An `append` or `prepend` file that also holds consumer content.                                        | `keep` (`--delete-modified` deletes) |
| `adopted`    | The file existed before scaffold tracked it.                                                           | `keep` (`--delete-modified` deletes) |
| `missing`    | The file is already gone.                                                                              | `drop entry`                         |
| `unsafe`     | The destination is reserved or leaves the project through a symbolic link; nothing is touched on disk. | `drop entry`                         |
| `error`      | The destination cannot be read, for example a directory; nothing is touched.                           | `keep` (never deleted)               |

```text
$ vendor/bin/scaffold prune --force
[scaffold] Deleted ".github/linters/.gitleaks.toml".
[scaffold] prune: 1 removed, 0 kept (modified), 0 errors.
```

- `--force` removes every orphan entry from the lock, deletes the `unmodified` files and the empty directories they
  leave (never the project root), keeps every other file on disk as yours, and removes the providers that have no entry
  left and are no longer allowed or installed. A `scaffold-lock.json` left with nothing to record is deleted.
- `--delete-modified` (destructive, only with `--force`) also deletes `modified`, `merged` and `adopted` orphans and
  prints each path.
- `--exit-code` (without `--force`) exits with `1` when orphans exist.

`prune` exits with `1` when a provider manifest cannot be loaded (the orphans of that provider are never pruned, except
the files the project lists in `ignore` and the ones a provider listed after it takes away with `remove`), an orphan is
in the `error` state, or a file cannot be deleted. An empty parent directory that cannot be removed is only reported.

## sync

```text
vendor/bin/scaffold sync [--dry-run] [--exit-code] [--force]
```

Applies every allowed and installed provider exactly as a Composer run does, without Composer: for projects with
`auto: false`, installs run with `--no-plugins`, bots and CI. It creates `scaffold-lock.json` when it is missing.

```text
$ vendor/bin/scaffold sync --dry-run --exit-code
...
[scaffold] sync --dry-run: 10 files would change, 0 unchanged, 0 orphan, 0 errors.
$ vendor/bin/scaffold sync
[scaffold] sync: 10 files written, 0 unchanged.
```

- `--dry-run` prints, for every file the providers ship, the diff that applying it would make (as `diff`), then the
  orphans on stderr, and writes nothing. A file that is not tracked yet counts as a change.
- `--exit-code` (with `--dry-run`) exits with `1` when applying would write a file or add an entry to the lock.
- `--force` overwrites user-modified and adopted `replace` files with their stubs; ejected files are never written.

`sync` exits with `1` when a provider manifest is invalid (nothing is applied), a file fails to apply, or the lock
cannot be read or written. With no `allowed-packages`, it prints `No allowed-packages configured. Nothing to sync.` and
exits with `0`.

## providers

```text
vendor/bin/scaffold providers
```

Lists the providers recorded in `scaffold-lock.json` with the number of tracked files of each and the layers the project
selects of it in `extra.scaffold.layer`, in the order the project lists them:

```text
Provider                   Files  Layers
----------------------------------------
acme/starter-runtime       3      nginx, vscode
php-forge/baseline         9
php-forge/coding-standard  2
```

The rows are what the lock records: a provider that is allowed but no run has applied yet is not listed, and one that is
no longer allowed stays listed, with any selection left for it, until [`prune --force`](#prune) takes its files out.
`providers` also runs while `extra.scaffold` is malformed: it lists the lock with the `Layers` column empty.

## add

```text
vendor/bin/scaffold add <package> [--layer=<name>]... [--yes]
```

Adds a provider that Composer already installed. Require it first; `add` never runs Composer:

```bash
composer require acme/layer
vendor/bin/scaffold add acme/layer          # shows the plan
vendor/bin/scaffold add acme/layer --yes    # applies it
```

For a provider that ships [layers](providers.md#layers-several-variants-in-one-provider), `--layer` takes one of them
and records it in `extra.scaffold.layer`:

```bash
vendor/bin/scaffold add acme/starter-frontend --layer=bootstrap --yes
```

A project takes one layer of a provider at a time. `add` with another layer of a provider that is already added takes it
in place of the old one in one step, and leaves the project as one `add` of the new layer would: what the old layer
contributed to `composer.json` and added to `append` or `prepend` files goes, the files only it shipped become orphans,
and the plan shows all of it. Without `--layer`, `add` keeps the layers the project already selects.

For a provider whose layers are in [groups](providers.md#groups-one-layer-of-each), the project takes at most one layer
of each group, or any number of the layers of a group that
[takes several](providers.md#a-group-that-takes-several-layers). Repeat `--layer` to take several at once, or run `add`
again to take a layer of another group; the layers the project already takes stay:

```bash
vendor/bin/scaffold add acme/starter-runtime --layer=nginx --layer=vscode --yes
vendor/bin/scaffold add acme/starter-runtime --layer=xdebug --yes
```

- One selected layer is written as its name, several as a list in the order the provider declares them:
  `"acme/starter-runtime": ["nginx", "vscode", "xdebug"]`. A list of the same layers in another order is left as it is.
- Asking again for a layer the project takes adds nothing:
  `[scaffold] "acme/starter-runtime" is already allowed and composer.json holds what it contributes.`
- A layer the provider no longer declares leaves the selection when `add` names another, since it could never be
  applied.
- A layer of a group the project already takes replaces the layer of that group in the same step, as above; the layers
  that require the group stay, since the new layer is of the same group:
  `vendor/bin/scaffold add acme/starter-runtime --layer=frankenphp --yes` leaves `["frankenphp", "vscode", "xdebug"]`.
- With several layers, what each layer writes into `composer.json` is recorded for that layer, so dropping it takes back
  only its entries.

`add` changes the root `composer.json` and nothing else until it syncs:

- The provider goes to the end of `extra.scaffold.allowed-packages`; the section is created when the project has none. A
  provider that declares [`extends`](providers.md#layering-on-another-provider) is applied after its base wherever it is
  listed, and `add` refuses it while a provider it extends is not allowed.
- What the provider declares under the manifest key [`composer`](providers.md#contributing-to-composerjson) is merged
  like the [`json`](modes.md#json) strategy: keys the project lacks are added, lists take the items they lack, and a
  value the project already has stays. The file keeps its indentation.
- What the merge writes, and only that, is recorded under the key [`composer`](configuration.md#scaffold-lockjson) of
  `scaffold-lock.json`, so [`remove`](#remove) can take it back. A value the project already held is not recorded.
- Packages the provider contributes to `require` or `require-dev` are written, not installed. A package the project
  already requires stays where it is, with its constraint, also when the provider asks for it in the other section. When
  the project sets `config.sort-packages`, a section that gains a package is sorted as `composer require` sorts it.
  After the sync `add` names the packages that are new on stderr, each one once, also when the provider asks for it in
  `require` and in `require-dev`, and the next step is yours:

  ```text
  [scaffold] composer.json requires new packages (acme/runtime, acme/debug); run "composer update" to install them.
  ```

  A layer that replaces another and requires a package the project requires with another constraint names it too:

  ```text
  [scaffold] composer.json requires acme/runtime with another constraint; run "composer update acme/runtime" so Composer installs a version that matches it.
  ```

  A layer that replaces another and no longer requires a package the old one required names it as well, with the update
  that uninstalls it:

  ```text
  [scaffold] composer.json no longer requires acme/runtime; run "composer update acme/runtime" so Composer uninstalls what nothing else requires.
  ```

Without `--yes` the command prints the plan and writes nothing:

```text
$ vendor/bin/scaffold add acme/layer
[scaffold] "acme/layer" asks Composer to allow the plugin "acme/installer" (config.allow-plugins).
[scaffold] composer.json keeps its own "scripts.build"; the value "acme/layer" contributes is not taken.
--- a/composer.json
+++ b/composer.json
@@ -12,7 +12,8 @@
     "scaffold": {
       "allowed-packages": [
-        "acme/base"
+        "acme/base",
+        "acme/layer"
       ]
     }
[scaffold] Nothing was written. Run with --yes to apply this change.
```

- Each Composer plugin the change allows is named on its own line before the diff, also one that a layer turns on where
  the layer it replaces turned it off, so a plugin is never allowed without being shown.
- With `--yes` the command writes `composer.json`, prints
  `[scaffold] Updated composer.json; run "composer update --lock" so composer.lock matches it.` and then runs `sync`.
  When the change adds, takes back or gives another constraint to a package in `require` or `require-dev`, the line is
  only `[scaffold] Updated composer.json.`: a lock refresh would not install or uninstall it, and the last line of the
  command asks for `composer update` instead. Contributions to `autoload`, `scripts` or `config` take effect on the next
  Composer run.

`add` exits with `1` when the package is not installed, declares no scaffold manifest, has an invalid manifest, the
selection breaks a rule of the [layers](providers.md#layers-several-variants-in-one-provider), it extends a provider
that is not allowed, the change would leave a provider that a run cannot apply, it changes the selection of an allowed
provider while another allowed provider is not installed or cannot be read (as [`remove`](#remove) refuses), or the sync
fails. A first `add` of a provider takes nothing back, so it is applied in that case; the next run writes the files the
failing provider held back. A provider that is already listed and contributes nothing new prints a notice and exits with
`0`.

When the record cannot be written to `scaffold-lock.json`, `add` writes `composer.json` back as it was, syncs nothing,
reports the error on stderr and exits with `1`: nothing changed, so run it again once the lock can be written. Should
writing `composer.json` back fail too, both errors are reported and the file keeps the change; restore it from version
control. `remove` follows the same rule.

## remove

```text
vendor/bin/scaffold remove <package> [--layer=<name>] [--yes]
```

Takes a provider out of `extra.scaffold.allowed-packages`, with the layer the project took of it in
`extra.scaffold.layer`, and takes back what `add` wrote for it into `composer.json`. Without `--yes` it prints the plan
and writes nothing; with `--yes` it writes `composer.json`, updates the record in `scaffold-lock.json` and runs `sync`:

- A file another allowed provider also ships goes back to that provider. In a file in the `append` or `prepend` mode,
  the lines of the removed provider go, unless another allowed provider ships them too; your lines stay. The plan shows
  the diff of those files. See [Several providers, one file](modes.md#several-providers-one-file).
- A file only the removed provider shipped becomes an orphan: it stays on disk, every run lists it, and
  `vendor/bin/scaffold prune --force` deletes the ones you did not edit. Once nothing is left to record, `prune` deletes
  `scaffold-lock.json` too, so the project is as it was before the `add`.
- When the removal leaves no allowed provider, the sync has nothing to apply and lists no orphan; run
  `vendor/bin/scaffold status` or `vendor/bin/scaffold prune` to see them.
- What `add` wrote for the provider into `composer.json`, as `scaffold-lock.json` records it, is taken back where the
  project still holds it as it was written: a value goes with its key, a list item leaves its list, and a section or a
  list that `add` created goes once it is empty. `composer.json` returns to what it was before the `add`, in the
  formatting `add` writes; the diff of the plan shows every line that goes.
- An entry stays while another allowed provider records it or contributes it too: the same item of the same list, any
  value at the same key, or for a package a constraint in either `require` or `require-dev`. The lock records the entry
  for that provider from then on, so removing the last one takes it back.
- A value you changed stays and is named, for you to review:
  `[scaffold] composer.json still holds "scripts.test", which "acme/layer" contributes; review it by hand.` A list item
  you changed is yours: it stays, without a notice.
- While another allowed provider is not installed or cannot be read, `remove` refuses and changes nothing, since that
  provider may need any of it; once it can be read, `remove` takes back what it would have taken back:

  ```text
  [scaffold] "acme/layer" cannot change while "acme/base" is allowed but not installed or cannot be read, since it may need what "acme/layer" contributes; run "composer require acme/base" or repair its manifest, or check extra.scaffold.allowed-packages, then run the command again.
  ```

- A provider added before scaffold `0.6.0` has no record: its contributions stay, and each one the project still holds
  is named.
- A requirement taken back leaves its package installed, and `composer update --lock` would not uninstall it. The line
  after the write is then `[scaffold] Updated composer.json.`, and the last line, on stderr, names the update to run. To
  keep a package a provider required, give it a constraint of your own before you remove the provider.

  ```text
  [scaffold] composer.json no longer requires acme/runtime; run "composer update acme/runtime" so Composer uninstalls what nothing else requires.
  ```

- The package of the provider stays installed; run `composer remove <package>` when you no longer need it.

With `--layer`, `remove` drops one layer of a provider that ships
[layers](providers.md#layers-several-variants-in-one-provider), in groups or not, and keeps the provider:

```bash
vendor/bin/scaffold remove acme/starter-runtime --layer=vscode --yes
```

- The layer leaves `extra.scaffold.layer`; one layer left is written as its name, and no layer left takes the selection
  away. The sync then treats the files only that layer shipped as orphans, as above.
- The lines the layer added to a file in the `append` or `prepend` mode go, unless a layer that stays or another allowed
  provider ships them; the plan shows the diff of those files. See
  [Several providers, one file](modes.md#several-providers-one-file).
- What the provider contributes to `composer.json` is taken back by the rules above and merged again with the layers
  that stay, as one `add` of them would leave it: an entry only the dropped layer gave goes, a value it gave a key the
  provider declares too is replaced by the value of the provider, and an entry it replaced is written again. A value you
  changed stays and is named. A plugin that is allowed again is named before the diff, as `add` names it, and a package
  that is required with another constraint is named on stderr with the `composer update` to run.
- It refuses, and changes nothing, when the layers that stay could not be applied, such as two layers that would ship
  one file on a mode they cannot stack on, with the error a run would report.
- It refuses, and changes nothing, when another layer the project takes requires the group of the layer, when the
  project does not take the layer, and when the layer is the only one of a provider that ships files only through its
  layers:

  ```text
  [scaffold] The layer "vscode" requires a layer of the group "runtime"; run "vendor/bin/scaffold remove acme/starter-runtime --layer=vscode --yes" first.
  [scaffold] The project takes no layer "phpstorm" of "acme/starter-runtime".
  [scaffold] "acme/starter-runtime" ships its files only through layers and "nginx" is the only one the project takes; run "vendor/bin/scaffold remove acme/starter-runtime --yes" to remove the provider.
  ```

To take another layer of a group, use [`add`](#add): it replaces the layer of that group in one step. `remove --layer`
drops a layer without a replacement, so it keeps refusing when that would leave the selection invalid.

`remove` exits with `1` when the package is not in `allowed-packages`, another allowed provider extends it (remove that
one first), another allowed provider is not installed or cannot be read, `--layer` is given without a name, a layer
cannot be dropped as listed above or the manifest of its provider cannot be loaded, `composer.json` holds a number
beyond the range PHP can represent (it could not be written back unchanged), or the sync fails. When the record in
`scaffold-lock.json` cannot be updated, `remove` writes `composer.json`, and the files it took lines out of, back as
they were and syncs nothing, as [`add`](#add) does, so the provider stays allowed and `remove` can run again.

## Typical workflow

```bash
composer update                              # install a provider release
vendor/bin/scaffold status                   # what needs attention
vendor/bin/scaffold diff --all               # what applying the providers would change
vendor/bin/scaffold reapply .styleci.yml --force   # take the provider version of a file
vendor/bin/scaffold eject .styleci.yml --yes       # or keep yours for good
vendor/bin/scaffold prune                    # review files no provider ships anymore
```

In CI, fail the build when the committed files drift from the providers:

```bash
vendor/bin/scaffold status --exit-code
```

## Exit codes

| Code | Meaning                                                                                                                                                                                                                                                                                                        |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `0`  | Success, including previews, skips and runs that change nothing.                                                                                                                                                                                                                                               |
| `1`  | Error: no project root, unreadable or invalid lock, unreadable `composer.json`, untracked file, unsafe entry, provider not allowed, invalid manifest, missing stub, write failure, `status` entry in the `error` state, unknown option or missing argument. With `--exit-code`, also drift or pending changes. |
| `2`  | Invalid input detected by the command: `diff` without a file and without `--all`, or with both; `status --format` other than `table` or `json`.                                                                                                                                                                |

## Next steps

- 📖 [Readme](../README.md)
- 🔀 [File Modes](modes.md)
- ⚙️ [Configuration Reference](configuration.md)
- 📦 [Creating Providers](providers.md)
- 🧪 [Testing Guide](testing.md)
