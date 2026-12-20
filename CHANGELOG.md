# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.7.4 Under development

## 0.7.3 December 20, 2026

- fix: `add` and `remove --layer` keep the bytes of a `json` file whose value stays, so `prune` still deletes it as an orphan.

## 0.7.2 December 17, 2026

- fix: `remove` takes out of an `ini` file a key before the first section that sits above a comment.

## 0.7.1 December 17, 2026

- feat: a provider can declare in `groups` that a group takes several layers, and give a group a `summary` for a chooser.

## 0.7.0 December 17, 2026

- feat: a provider can put its layers in groups with `group`; a project takes one layer of each, as a list in `extra.scaffold.layer`.
- fix!: make a layer selection end the same by any route: `add --layer` replaces, `composer` merges by key, `remove` takes its lines back.
- fix!: validate `extra.scaffold` and `scaffold-lock.json` once when they are read; a malformed value is one error, no longer skipped.
- fix!: `add` prints its requirement notices on stderr, and `reapply` reports a provider whose manifest does not load and exits with `1`.
- refactor: inline single-use methods and merge twin helpers in `src/`, with no behaviour change.
- docs: trim the docblocks of `src/` to one sentence and one line per tag, and correct four stale ones.
- fix!: `add` names a new package once, and `reapply` reports a file whose bytes do not change as already up to date, counted as unchanged.
- chore: update documentation and SVG for version `0.7`, including installation instructions and feature descriptions.
- fix: `remove` of the last provider drops the empty `extra.scaffold`, `--version` falls back to `0.7.x-dev`, and `--force` help says what it does.
- fix: `add` lists the provider before it merges the contributions, so `composer.json` keeps one key order whatever the route.
- fix: `remove --layer` drops a layer a release made clash with another, and `add` sorts the requirements it adds when `sort-packages` is set.
- fix: a `list` entry that would override a negation of the destination lands before the block of that negation.
- feat: `providers` shows the selected layers, and runs and inspections warn and name the repair while two selected layers clash in `composer.json`.

## 0.6.0 December 09, 2026

- fix!: `remove` takes back what `add` wrote into `composer.json` and the project left unchanged, as `scaffold-lock.json` now records it.

## 0.5.1 December 08, 2026

- feat: a layer can be marked `recommended`, so a tool that offers the choice knows which one to preselect.

## 0.5.0 December 08, 2026

- feat: a provider can ship `layers`; a project selects one per provider with `extra.scaffold.layer`.
- fix: a layer keeps map entries named with digits, and selecting a layer of a package without a manifest is an error.
- feat: `add --layer` records the layer a project takes of a provider, and `remove` takes the selection away.
- feat: a provider or a layer can contribute `require` and `require-dev`; `add` writes them and asks for `composer update`.
- fix: `add` no longer suggests `composer update --lock` after writing new requirements, which would install nothing.
- docs: document version `0.5` in the installation constraint, the `CHANGELOG.md` section and the upgrade guide.

## 0.4.2 December 07, 2026

- feat: `reapply --merge` merges a provider update into a user-modified file with a three-way merge.
- fix: remove the stored merge base when its file is rewritten, ejected or pruned; exclude `.scaffold/` from provider copies.

## 0.4.1 December 06, 2026

- fix: `status --exit-code` no longer fails for a `preserve` file the project edited.

## 0.4.0 December 06, 2026

- fix: reapply a file from the provider that ships it now when its lock entry names a provider that is no longer allowed.
- feat: add the `extends` manifest key so a provider is applied after the providers it layers on, whatever the `allowed-packages` order.
- feat!: a provider that overrides a file without naming a mode inherits the mode and merge strategy of the provider it overrides.
- feat: add the `remove` manifest key so a provider takes destinations away from the providers applied before it.
- feat: add `extra.scaffold.ignore` so a project takes the listed destinations from no provider.
- feat!: report overrides once per pair of providers, and show in `status` the provider that writes a file whose owner changes.
- feat!: merge the stubs of every provider that ships a file in the `append` or `prepend` mode, and add the `json` merge strategy as the default for `*.json` files.
- feat: add the `add` and `remove` commands and the `composer` manifest key, so a provider is listed in `allowed-packages` and contributes to the root `composer.json` after showing the change.
- chore: update scaffold version to `^0.4` in documentation and configuration files.

## 0.3.0 December 05, 2026

- feat!: rename package to `php-forge/scaffold` with namespace `PHPForge\Scaffold`; update `require`, `allow-plugins` and class references.
- feat!: overhaul sync, merge modes and CLI; enforce strict manifests and locks; support Console 8 and drop Composer runtime dependency.
- feat: add docblocks for constructors across multiple classes to enhance code clarity.
- docs(skills): add package AI guidance and discovery links; align `README.md` links, badges, Security and AI assistance sections.
- test: raise line coverage to `100%`, route `reapply` writes through `FileApplier` and simplify the `README.md` quick start.

## 0.2.0 July 04, 2026

- ci: migrate GitHub workflows to pinned reusable quality and security checks.
- chore: enable name importing in Rector configuration.
- chore: add social media links to `README.md`.
- feat!: contextual LCS line merge in `append` mode and git-style colored unified diff output for `scaffold diff`.

## 0.1.0 May 05, 2026

- feat: initial development release.
