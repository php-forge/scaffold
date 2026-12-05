<!-- markdownlint-disable MD041 -->
<p align="center">
    <a href="https://github.com/php-forge/scaffold" target="_blank">
      <img src="https://avatars.githubusercontent.com/u/103309199?s=400&u=ca3561c692f53ed7eb290d3bb226a2828741606f&v=4" width="30%" alt="PHP Forge">
    </a>
    <h1 align="center">Scaffold</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/php-forge/scaffold/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/php-forge/scaffold/build.yml?style=for-the-badge&label=Testo&logo=github" alt="Testo">
    </a>
    <a href="https://codecov.io/github/php-forge/scaffold" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/php-forge/scaffold.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/php-forge/scaffold/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fphp-forge%2Fscaffold%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/php-forge/scaffold/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/php-forge/scaffold/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <strong>Declarative multi-layer file scaffolding for PHP projects</strong><br>
    <em>Distribute project files through Composer providers and manage them with a standalone Console CLI.</em>
</p>

## Features

<picture>
    <source media="(max-width: 767px)" srcset="https://raw.githubusercontent.com/php-forge/scaffold/main/docs/svgs/features-mobile.svg">
    <img src="https://raw.githubusercontent.com/php-forge/scaffold/main/docs/svgs/features.svg" alt="Feature Overview" style="width: 100%;">
</picture>

## Quick start

### Installation

Allow the plugin and install it with Composer:

```bash
composer config allow-plugins.php-forge/scaffold true
composer require --dev php-forge/scaffold:^0.3
```

The [Installation Guide](https://github.com/php-forge/scaffold/blob/main/docs/installation.md) covers `--no-dev`
installs, Composer flags and manual mode.

### Usage

A library takes its tooling files from two providers: `php-forge/baseline` ships files such as `.editorconfig`,
`.gitignore` and `.styleci.yml`, and `php-forge/coding-standard` ships `ecs.php` and `rector.php`. Require them and
list, in order, the ones allowed to write files into the project. When two providers ship the same file, the later one
wins.

```json
{
    "require-dev": {
        "php-forge/baseline": "^0.2",
        "php-forge/coding-standard": "^0.3",
        "php-forge/scaffold": "^0.3"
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

Each provider chooses a mode per file, and `scaffold-lock.json` records who owns each file and its hashes. That is how
scaffold tells your edits apart from provider updates:

```bash
# Copies the provider files and writes scaffold-lock.json. Shared files such as .editorconfig and
# .gitignore are merged, not replaced: your own lines stay where they are.
# Review the result with git diff and commit it together with the lock.
composer install

# Later, after composer update: what needs attention, file by file.
vendor/bin/scaffold status

# What applying the providers would change, as a unified diff.
vendor/bin/scaffold diff --all

# You edited .styleci.yml, a provider-owned file: scaffold skips it and warns instead of overwriting it.
# Take the provider version back...
vendor/bin/scaffold reapply .styleci.yml --force

# ...or keep yours for good. No run writes it again.
vendor/bin/scaffold eject .styleci.yml --yes

# Files the providers no longer ship are listed, never deleted for you.
vendor/bin/scaffold prune

# Fail CI when the committed files drift from the providers.
vendor/bin/scaffold status --exit-code
```

The [File Modes](https://github.com/php-forge/scaffold/blob/main/docs/modes.md) guide explains `replace`, `preserve`,
`append` and `prepend`; the [Console Commands](https://github.com/php-forge/scaffold/blob/main/docs/console.md) guide
lists every command, option and exit code. To ship your own files, read
[Creating Providers](https://github.com/php-forge/scaffold/blob/main/docs/providers.md).

## Documentation

Guides for installing the plugin, configuring a project, writing providers and using the console commands.

- 📚 [Installation Guide](https://github.com/php-forge/scaffold/blob/main/docs/installation.md)
- ⚙️ [Configuration Reference](https://github.com/php-forge/scaffold/blob/main/docs/configuration.md)
- 📦 [Creating Providers](https://github.com/php-forge/scaffold/blob/main/docs/providers.md)
- 🔀 [File Modes](https://github.com/php-forge/scaffold/blob/main/docs/modes.md)
- 🖥️ [Console Commands](https://github.com/php-forge/scaffold/blob/main/docs/console.md)
- ⬆️ [Upgrade Guide](UPGRADE.md)
- 🧪 [Testing Guide](https://github.com/php-forge/scaffold/blob/main/docs/testing.md)

The guides and the [API reference](https://yii2-framework.github.io/docs/extensions/scaffold/reference/) generated from
the PHPDoc in `src/` are published at <https://yii2-framework.github.io/docs/extensions/scaffold/>.

## AI assistance

AI agents: read the [documentation index](https://yii2-framework.github.io/docs/llms.txt) and fetch the Markdown version
of a page by appending `index.md` to its URL. The
[AI agents guide](https://github.com/yii2-framework/docs/blob/main/src/content/docs/project/ai-agents.md) covers skill
installation, client setup and verification.

- 🤖 [`php-forge-scaffold` skill](https://github.com/php-forge/scaffold/blob/main/docs/agents.md): review and apply
  scaffold providers, file modes, `scaffold-lock.json` and the `vendor/bin/scaffold` commands without overwriting
  consumer-edited files.

See the [repository guides](#documentation), the [skill source](skills/php-forge-scaffold/SKILL.md), the source PHPDoc
and the [changelog](CHANGELOG.md).

## Package information

[![PHP](https://img.shields.io/badge/%3E%3D8.3-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Latest Stable Version](https://img.shields.io/packagist/v/php-forge/scaffold.svg?style=for-the-badge&logo=packagist&logoColor=white&label=Stable)](https://packagist.org/packages/php-forge/scaffold)
[![Total Downloads](https://img.shields.io/packagist/dt/php-forge/scaffold.svg?style=for-the-badge&logo=composer&logoColor=white&label=Downloads)](https://packagist.org/packages/php-forge/scaffold)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/php-forge/scaffold/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/php-forge/scaffold/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/php-forge/scaffold/actions/workflows/quality.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F1212894073%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/1212894073?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/php-forge/scaffold/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/php-forge/scaffold)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/php-forge/scaffold/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/php-forge/scaffold/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
