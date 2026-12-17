---
name: php-forge-scaffold
description: "Use when reviewing and applying PHP Forge scaffold providers while preserving consumer files: provider manifests, the replace, preserve, append and prepend modes, scaffold-lock.json, extra.scaffold.allowed-packages and the vendor/bin/scaffold commands. Not for the content of a provider's template files, diff rendering (php-forge/diff), generic Composer or Symfony Console questions, or changes to the plugin's own source."
license: BSD-3-Clause
---

# Use php-forge/scaffold

## Resolve the package

Inspect the installed package path, actual source and Composer metadata before choosing APIs. The current PHP constraint
is `>=8.3`. A lockfile or branch alias alone does not prove the installed files match it. Use local guides at that
revision; if a guide is excluded from the archive, consult the matching repository revision, not unverified current
documentation. Installing this skill does not install dependencies or authorize mutations.

The supported interface is the Composer plugin, the `vendor/bin/scaffold` commands, the root `extra.scaffold` keys, the
provider manifest keys (`copy`, `exclude`, `modes`, `merge`, `extends`, `remove`, `composer`, `layers`) and the
`scaffold-lock.json` format. A provider with `layers` ships variants; the project takes at most one per `group` (layers
without `group` form one group; a layer can name `requires-groups`, so a project that takes it also takes a layer of
each) with `extra.scaffold.layer` (`{"vendor/package": "name"}` or a list of names), the layers are laid over the
provider in declaration order, their lists follow the provider's, their `modes` and `merge` entries replace the
provider's (two selected layers that declare one pattern must give it the same value), the `composer` sections of the
selected layers merge with the provider's key by key, the layer winning on a key both give (two layers that give one key
different values stop `add`; `status`, `diff`, `prune`, `reapply`, `sync`, and `composer install`, `update` and
`create-project` unless `auto` is `false`, warn and name the `remove --layer` that repairs it, or no command when no
single layer can go: each one's group is required, or the layers that would stay still clash), and the lock still
records the package name. A manifest key `groups` beside `layers` gives a group a `summary` and, with `multiple: true`,
lets a project take any number of its layers. Classes under `PHPForge\Scaffold` are implementation details and out of
scope for this skill.

## Package contracts

The plugin writes consumer files on `post-install-cmd`, `post-update-cmd` and `post-create-project-cmd`; the last is
skipped when one of the others already ran in the same process. `vendor/bin/scaffold` `sync`, `reapply`, `eject`,
`prune`, `add` and `remove` also write, outside Composer; the last two also change the root `composer.json`. Only the
root `extra.scaffold` configures a project: `ignore` (destination patterns taken from no provider), `allowed-packages`
(ordered; a name listed again counts once, at its first position; a provider that is not listed is ignored without a
message), `layer` (the layer, or list of layers, one per group, the project takes of a provider that ships `layers`) and
`auto` (only an explicit `false` disables the Composer hooks). A provider declares its manifest inline in
`extra.scaffold` or in the file named by `extra.scaffold.manifest`; a `scaffold.json` that nothing references is not
read. Inspect those keys, `scaffold-lock.json` and the current files before an operation. For one destination the
provider listed later in `allowed-packages` wins, except that a provider is always applied after the providers its
manifest `extends`; `extends` orders and grants nothing, and an extended provider that is not allowed and installed
fails the run. A provider that overrides a destination without naming a mode for it inherits the mode and merge strategy
of the provider it overrides. Providers that ship the same destination in `append` or in `prepend` all contribute, in
the order they are applied; the last one is the recorded owner. `remove` takes destinations away from the providers
applied before; files already written become orphans. A run reports overrides once per pair of providers, counting only
the override that decides each file in the end; `status` shows `<recorded> -> <next>` for a file that another provider
ships now, which becomes its owner when a run or `reapply` writes the file. The lock records per file `hash` (the
destination as scaffold last left it) and `stub-hash` (the provider source at that moment), and under `composer` the
values and list items `add` wrote into the root `composer.json`, with the providers that contribute them.

Do not "fix" these intended behaviors:

- A tracked `replace` file edited by the consumer is skipped with a warning and exit 0, and becomes a `conflict` only
  when the provider stub also changed. An existing untracked `replace` file is overwritten on first adoption, with a
  warning when the content differs. Only `reapply --force` or `sync --force` overwrites an edited one.
  `reapply <file> --merge` merges the provider update into the edited file with `git merge-file`, leaving conflict
  markers on overlap; it needs the stub scaffold last wrote, from `.scaffold/base/` (stored after each merge, to be
  committed) or from the git history, and skips the file when neither has it. Adopted files and binary files are never
  merged, and `append` and `prepend` files, stacked ones included, keep their own merge. No Composer run merges on its
  own.
- `preserve` seeds a missing file once and never updates it. A changed stub is reported as `outdated` once, then the
  lock takes the new `stub-hash`; `diff <file>` keeps showing the difference. Only `reapply <file> --force` rewrites it.
- `append` never removes, reorders or overrides consumer lines. The `text` strategy compares whole lines, so a provider
  `APP_ENV=dev` lands under a consumer `APP_ENV=prod`; `ini` keeps the consumer value; `json` (the default for `*.json`)
  merges objects by key and keeps the consumer value; a `list` entry that would override a consumer negation lands
  before it, unless the negation holds a wildcard or an escape or matches only in a subdirectory; YAML is not
  understood. `prepend` writes the block once and counts it as present wherever it already appears in the file.
  `reapply --force` bypasses both merges: it rewrites the file from its stub and consumer additions are lost, for every
  tracked file unless a file or `--provider` narrows the run.
- Warnings never fail a run: conflicts, skipped user-modified files and orphans exit 0. Errors (invalid manifest,
  `extra.scaffold` or lock, unsafe path, failed write) exit 1; `status --exit-code` is the drift gate, `pending` counts
  as drift, and `diff --exit-code` counts the same tracked files, orphans included.
- Manifests are strict: an unknown key (`mode` for `modes`), unknown mode or merge strategy, absolute path, `..` segment
  or empty `copy` fails the run before any file is written. So are the root `extra.scaffold` and `scaffold-lock.json`: a
  value of the wrong kind (`allowed-packages` that is not a list of names, an empty `layer` selection) or a lock key
  that does not hold what scaffold writes there is one error that names the key, and nothing is written; scaffold
  rewrites neither file to repair it. Do not relax these checks.
- Orphans are listed, never deleted by Composer or `sync`. `prune` only previews; `--force` deletes the unmodified ones,
  keeps modified, merged and adopted files on disk but drops their lock entries, and `--delete-modified` needs
  `--force`.
- `add <package>` and `remove <package>` change the root `composer.json` and then sync, and only preview without
  `--yes`. `add` needs the package installed (`composer require` first), lists it in `allowed-packages` and merges the
  manifest key `composer` (sections `autoload`, `autoload-dev`, `config`, `extra`, `require`, `require-dev`, `scripts`;
  never `extra.scaffold`) without replacing a project value; it names each Composer plugin it would allow. Contributed
  requirements are written, never installed: `add` names the new packages and `composer update` is the next step; a
  package the project already requires keeps its constraint and its section. `add` records what it wrote under the lock
  key `composer`; `remove` unlists the provider and takes back what the project left as written and no other allowed
  provider records or contributes (for a package, in either requirement section), drops a section or list `add` created
  once it is empty, names a value the project changed and leaves it, and names `composer update <packages>` for
  requirements it took back. It takes nothing back while another allowed provider cannot be read, nor for a provider
  added before `0.6.0` (no record): it names those contributions. `remove <package>` also takes the provider's lines out
  of the `append`/`prepend` files another allowed provider still ships, and a lock that would record nothing is deleted.
  `add --layer=<name>` takes a layer in place of the one the project takes in its group (or of the one ungrouped layer);
  repeat `--layer` to take several, at most one per group. `remove <package> --layer=<name>` drops one layer, refusing
  while another selected layer `requires-groups` its group or when it is the last layer of a provider without `copy` of
  its own. Either change leaves `composer.json`, the record and the `append`/`prepend` lines as one `add` of the new
  selection would. No Composer run applies or takes back `composer` contributions. The notices that ask for a
  `composer update` go to stderr. In a group that takes several layers, `add --layer` keeps the others of that group.
- `reapply` reports `Reapplied "<file>"` only for a file whose bytes change and `"<file>" is already up to date`
  otherwise, ends with `reapply: N written, N unchanged, N skipped (...), N errors.`, and exits 1 when a provider
  manifest does not load, while it still reapplies the files the lock records.
- `eject <file>` only previews without `--yes`; an ejected file stays on disk and in the lock, and no run writes it,
  even with `sync --force`, until `reapply <file> --force`.
- `auto: false`, `composer --no-plugins` and a fresh `--no-dev` install (plugin in `require-dev`) write nothing.
  `vendor/bin/scaffold sync` still applies the providers where the plugin is installed; that `--no-dev` install has no
  `vendor/bin/scaffold` to run. `--no-scripts` still scaffolds.

Use `status` and `diff` (read-only) or `--dry-run` on `sync` and `reapply` before authorized writes. Inspect current
console help for exact flags. Input a command rejects itself (`diff` without a file or `--all`, an unknown
`status --format`) exits `2`; an unknown option or a missing argument exits `1`, like any other error. Do not enable
plugin permissions or add providers to `allowed-packages` silently. Preserve the path checks (absolute paths, `..`,
symlink escapes and the reserved destinations `scaffold-lock.json` and the root `composer.json` are rejected). Test
idempotence and edited files; a successful Composer install does not prove that the intended files were safely
synchronized.

## Verify the task

Run the relevant existing package checks and independent assertions for the selected operation. Read `composer.json`
scripts before executing them: fixers, installers and cleanup commands can mutate files. Use isolated synthetic inputs
for side-effecting behavior. Report the PHP version and missing dependencies.
