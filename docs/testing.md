# Testing

This package provides a consistent set of [Composer](https://getcomposer.org/) scripts for local validation. Install the
development dependencies first:

```bash
composer install
```

Tool references:

- [Actionlint](https://github.com/rhysd/actionlint) for GitHub Actions workflow linting.
- [Codespell](https://github.com/codespell-project/codespell) for spelling checks.
- [Composer Require Checker](https://github.com/maglnet/ComposerRequireChecker) for dependency definition checks.
- [Easy Coding Standard (ECS)](https://github.com/easy-coding-standard/easy-coding-standard) for coding standards.
- [EditorConfig Checker](https://github.com/editorconfig-checker/editorconfig-checker) for EditorConfig compliance.
- [Gitleaks](https://github.com/gitleaks/gitleaks) for secret scanning.
- [Infection](https://infection.github.io/) for mutation testing.
- [Markdownlint-cli2](https://github.com/DavidAnson/markdownlint-cli2) for Markdown linting.
- [PHPStan](https://phpstan.org/) for static analysis.
- [Prettier](https://prettier.io/) for Markdown and YAML formatting checks.
- [Rector](https://github.com/rectorphp/rector) for automated refactoring.
- [Testo](https://github.com/php-testo/testo) for unit, functional and real-Composer tests.
- [Yamllint](https://github.com/adrienverge/yamllint) for YAML linting.
- [Zizmor](https://github.com/zizmorcore/zizmor) for GitHub Actions security audits.

The Testo configuration lives in `testo.php` and defines two suites:

- `Unit` reads `tests/` without `tests/Composer`, `tests/Fixtures`, `tests/Provider` and `tests/Support`. It holds the
  unit, command and functional tests, which run in the current process.
- `Composer` reads `tests/Composer`. It runs a real Composer binary in subprocesses against temporary projects (see
  [Real Composer tests](#real-composer-tests)).

Both suites fail a test on any PHP warning, notice or deprecation, and on a test without assertions
(`tests/Support/StrictTestPlugin.php`). Filesystem failures are exercised against the real filesystem (a directory where
a file is expected, a regular file as a parent directory, a missing source, `chmod 0000`), without function mocks; the
`chmod` cases are skipped on Windows and when running as root.

## Automated refactoring (Rector)

Run Rector to apply automated code refactoring. This command modifies files.

```bash
composer rector
```

Preview the refactoring without modifying files.

```bash
composer rector-check
```

## Coding standards (ECS)

Check coding standards without modifying files.

```bash
composer ecs-check
```

Apply coding standard fixes. Review the changes before keeping them.

```bash
composer ecs
```

## Dependency definition check

Verify that runtime dependencies are correctly declared in `composer.json`.

```bash
composer check-dependencies
```

## Mutation testing (Infection)

Run mutation testing. Infection runs the `Unit` suite through `testo/bridge-infection`, and needs a coverage driver
(PCOV or Xdebug) enabled in the PHP CLI configuration.

```bash
composer mutation
```

Run mutation testing with PHPStan static analysis enabled. This is the command CI runs.

```bash
composer mutation-static
```

Thresholds, thread count and memory options live in `infection.json5`. CI enforces the same thresholds: a 100 % mutation
score indicator (MSI) and covered MSI, without ignored mutants. The `Composer` suite is left out because its
subprocesses install a snapshot of the working tree instead of running the mutated code.

## Repository quality checks

CI runs actionlint, codespell, EditorConfig Checker, markdownlint-cli2, Prettier and yamllint through the shared
[php-forge/actions](https://github.com/php-forge/actions) quality workflow. The repository's formatting rules stay in
`.editorconfig`. The workflow uses its own defaults for the other tools.

Make actionlint and ShellCheck available on `PATH` to lint workflows locally.

```bash
composer actionlint
```

## Static analysis (PHPStan)

Run static analysis at level max with the strict checks from `phpstan.neon`. The Composer script removes the PHP memory
limit.

```bash
composer static
```

## Tests (Testo)

Run both suites.

```bash
composer tests
```

Run only the `Unit` suite.

```bash
composer tests-unit
```

CI runs the suites on PHP 8.3, 8.4, 8.5 and 8.6, on Ubuntu and Windows, and uploads the coverage to Codecov.

### Real Composer tests

The `Composer` suite covers the plugin lifecycle and the provider integration that an in-process test cannot reproduce:
`composer install`, `update` and `create-project` against a snapshot of this working tree and a provider fixture,
offline. The harness uses the `COMPOSER_BINARY` environment variable when set; otherwise it looks for `composer.phar`
and then `composer` on `PATH`. When none is available, every test of the suite is skipped.

Run only this suite:

```bash
composer tests -- --suite=Composer
```

Run it with a specific Composer PHAR:

```bash
COMPOSER_BINARY=/path/to/composer.phar composer tests -- --suite=Composer
```

### Running one test

Filter the tests by class or method name (the match is case-sensitive), and print a single JSON summary with the failed
tests instead of the terminal report.

```bash
vendor/bin/testo --json --filter=ScaffolderTest
```

### Code coverage

Collect coverage with PCOV or Xdebug enabled and write a Clover XML report.

```bash
composer tests-unit -- --coverage-clover=runtime/clover.xml
```

## Workflow security checks

CI runs zizmor and Gitleaks through the shared security workflow. Gitleaks uses its default rules. The Gitleaks scan
requires `GITLEAKS_LICENSE` in the workflow.

Make zizmor available on `PATH` to audit the workflows locally with the same pedantic persona.

```bash
composer zizmor
```

Zizmor needs GitHub API access for its online audits. Use the offline flag to run without API access.

```bash
composer zizmor -- --offline
```

Report hosted CI execution and its PHP/OS matrix separately from these local commands. Keep generated reports in ignored
`internal/` or `runtime/` paths.

## Passing extra arguments

Composer scripts forward additional arguments after `--`.

Run PHPStan with debug output.

```bash
composer static -- --debug
```

## Documentation checks

Check edited guides and skill files with the shared Prettier, EditorConfig Checker and Markdownlint settings described
under [Repository quality checks](#repository-quality-checks).

## Next steps

- 📖 [Readme](../README.md)
- 🔀 [File Modes](modes.md)
- ⚙️ [Configuration Reference](configuration.md)
- 📦 [Creating Providers](providers.md)
- 🖥️ [Console Commands](console.md)
