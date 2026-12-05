# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.3.0 Under development

- feat!: rename package to `php-forge/scaffold` with namespace `PHPForge\Scaffold`; update `require`, `allow-plugins` and class references.
- feat!: overhaul sync, merge modes and CLI; enforce strict manifests and locks; support Console 8 and drop Composer runtime dependency.
- feat: add docblocks for constructors across multiple classes to enhance code clarity.
- docs(skills): add package AI guidance and discovery links; align `README.md` links, badges, Security and AI assistance sections.

## 0.2.0 July 04, 2026

- ci: migrate GitHub workflows to pinned reusable quality and security checks.
- chore: enable name importing in Rector configuration.
- chore: add social media links to `README.md`.
- feat!: contextual LCS line merge in `append` mode and git-style colored unified diff output for `scaffold diff`.

## 0.1.0 May 05, 2026

- feat: initial `yii2-extensions/scaffold` package structure.
- fix: update package names in documentation and code references to reflect new naming conventions.
- refactor: extract `PathResolver` to centralize destination, source, directory and provider-root resolution.
- test: raise Infection MSI and Covered Code MSI to `100%` via targeted tests, `xepozz/internal-mocker` fixtures, and explicit ignores for POSIX-equivalent mutants.
- feat: record `providers[name]` in `scaffold-lock.json` as `{version, path}` with project-root-relative paths so committed locks stay stable across machines.
- test: add real-Composer functional tests for `post-install-cmd`, `post-create-project-cmd`, and multi-layer provider precedence.
- test: cover `eject`, `providers`, and `reapply` console commands via buffered-output spies (un-final'd for subclassing); add `docs/testing.md` and a lock-example fix.
- test: raise suite to 100% line/method/class coverage by exercising error paths via `xepozz/internal-mocker` intercepts and removing dead defensive code.
- feat: add `scaffold/help` console command listing module subcommands with descriptions.
- feat: port console commands to Symfony Console and ship `vendor/bin/scaffold` as a standalone CLI usable from Yii2, Yii3, Laravel, Symfony, or plain PHP projects.
- test: kill remaining path-normalization mutants and keep Infection MSI at `100%`.
- feat!: replace `file-mapping` with `copy` / `exclude` / `modes` in `scaffold.json`; providers declare directories to copy and glob-based mode overrides instead of enumerating every file.
- test: shorten test assertion messages and inline comments; extract inline data providers to `tests/providers/` using `#[DataProviderExternal]`.
- feat!: make `AppendMode` idempotent: append only stub lines not already present in the destination; repeated runs are a no-op and consumer-specific additions are never removed or duplicated.
- feat: support `{from, to}` object entries in `copy[]` for source-to-destination remapping; providers can ship templates from a dedicated subdirectory (for example, `metadata/`) without polluting the consumer's vendor with their own development copies.
- feat: support `extra.scaffold.auto` flag so consumers can opt out of post-install/post-update/post-create-project auto-trigger and manage provider templates manually via `vendor/bin/scaffold`.
- chore: prepare the `0.1.0` release.
