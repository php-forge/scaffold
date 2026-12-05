# AI assistance

Use the package-owned [php-forge-scaffold](../skills/php-forge-scaffold/SKILL.md) skill for reviewing and applying PHP
Forge scaffold providers while preserving consumer files. The canonical source is `skills/`; checkout discovery links in
`.agents/skills/` and `.claude/skills/` point to that same source.

## Install in an application

### Automatic Composer installation

Composer is the primary distribution path. `extra.skills.source` declares the bundle; installing the package alone does
not register its skill at the application root. In a consumer already configured for `llm/skills`, a package the
application requires directly is trusted implicitly; a transitive one must be trusted explicitly through that installed
synchronizer's documented setup. Do not enable plugins or broaden trust by copying an example.

```bash
composer require --dev php-forge/scaffold
composer skills:show
```

With auto-sync enabled, installation and updates synchronize the bundle; otherwise run `composer skills:update` and
inspect `composer skills:show`. Composer exit zero is not proof of client activation.

### Optional npx installation

An optional pinned installer can use a local checkout or an installed package that contains the bundle:

```bash
npx skills@1.7.2 add /absolute/path/to/scaffold --list
npx skills@1.7.2 add /absolute/path/to/scaffold --skill php-forge-scaffold --agent claude-code codex opencode
```

Keep project scope. Inspect a remote source with `--list` before claiming an unpublished skill is available there.
Copied installations must be refreshed after upgrades. The complete skill directory is the unit of installation.

## Discover and invoke

Open a fresh client session at the checkout or consumer root. Codex discovers `.agents/skills/php-forge-scaffold/` and
supports `$php-forge-scaffold` or its skill picker. Claude Code uses `.claude/skills/php-forge-scaffold/` and
`/php-forge-scaffold`. For OpenCode, verify the installed client's native skill tool and shared paths. Do not assume one
client's invocation syntax works in another.

In a consumer, the Composer synchronizer writes to `.agents/skills` by default and creates no `.claude/skills`; the link
in this checkout is not part of the package archive. For Claude Code, list `.claude/skills` under `extra.skills.aliases`
so the synchronizer mirrors its target there, or use the npx installation with `--agent claude-code`.

## Example prompts

Explicit Codex invocation:

```text
$php-forge-scaffold
Inspect a synthetic provider conflict and an edited consumer file. Explain the winning owner and preserve/replace behavior, propose a dry-run verification, and do not apply changes or enable a plugin.
```

For natural selection, repeat the task without the first line. Record whether the client loads this skill rather than a
global same-named copy. As an unrelated negative control, ask it to explain HTTP 301 versus 302 without inspecting the
repository or loading package skills.

## Verify the result

Capture the native load/tool evidence and selected source path, then execute the generated task checks against the
installed package. Cover the normal operation, the described boundary case and a failure/unsupported input. Inspect
generated code before executing it; use disposable fixtures for writes. Run the package's actual non-mutating checks and
report runtime versions, warnings and unavailable dependencies. Listing, manually reading the skill, or supplying its
body in a prompt does not prove native activation or functional execution.

[Back to README](../README.md)
