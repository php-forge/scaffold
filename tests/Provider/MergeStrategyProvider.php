<?php

declare(strict_types=1);

namespace PHPForge\Scaffold\Tests\Provider;

use RuntimeException;

use function file_get_contents;
use function rtrim;
use function sprintf;
use function str_replace;

/**
 * Data provider for {@see \PHPForge\Scaffold\Merge\IniMergeStrategy}, {@see \PHPForge\Scaffold\Merge\ListMergeStrategy}
 * and {@see \PHPForge\Scaffold\Merge\TextMergeStrategy} test cases.
 */
final class MergeStrategyProvider
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function iniCases(): iterable
    {
        $provider = self::fixture('ini/provider.txt');

        $cases = [
            'php-forge/scaffold (brace section, unset value)' => [
                $provider,
                self::fixture('ini/consumer-scaffold.txt'),
                self::fixture('ini/consumer-scaffold.expected.txt'),
            ],
            'consumer identical to provider' => [
                $provider,
                $provider,
                $provider,
            ],
            'yii2-extensions/app-inertia-react (five sections missing)' => [
                $provider,
                self::fixture('ini/consumer-app-inertia-react.txt'),
                self::fixture('ini/consumer-app-inertia-react.expected.txt'),
            ],
            'custom indent_size and custom section' => [
                $provider,
                self::fixture('ini/consumer-custom-sections.txt'),
                self::fixture('ini/consumer-custom-sections.expected.txt'),
            ],
        ];

        yield from $cases;

        yield from self::crlfVariants($cases);

        yield 'CRLF consumer without a final newline gaining a key' => [
            "[*]\na = 1\nb = 2",
            "[*]\r\na = 1",
            "[*]\r\na = 1\r\nb = 2",
        ];
        yield 'empty consumer' => [
            $provider,
            '',
            $provider,
        ];
        yield 'first preamble occurrence of a duplicated key wins' => [
            "a = 1\na = 2\n\n[*]\n",
            "[*]\n",
            "a = 1\n\n[*]\n",
        ];
        yield 'first section occurrence of a duplicated key wins' => [
            "[*]\na = 1\na = 2\n",
            "[*]\n",
            "[*]\na = 1\n",
        ];
        yield 'missing key lands in the first occurrence of a duplicated section' => [
            "[*]\na = 1\nb = 2\nc = 3\n",
            "[*]\na = 1\n\n[*.md]\nx = 1\n\n[*]\nb = 2\n",
            "[*]\na = 1\nc = 3\n\n[*.md]\nx = 1\n\n[*]\nb = 2\n",
        ];
        yield 'numeric key present in the consumer section is kept' => [
            "[numbers]\n2 = provider\n",
            "[numbers]\n1 = one\n\n[numbers]\n2 = consumer\n",
            "[numbers]\n1 = one\n\n[numbers]\n2 = consumer\n",
        ];
        yield 'header with a trailing semicolon comment keeps its consumer values' => [
            "[numbers]\nsize = 2\n",
            "[numbers] ; local settings\nsize = 4\n",
            "[numbers] ; local settings\nsize = 4\n",
        ];
        yield 'missing key lands in a section whose header has a trailing hash comment' => [
            "[numbers]\nsize = 2\nmode = x\n",
            "[numbers]# local\nsize = 4\n",
            "[numbers]# local\nsize = 4\nmode = x\n",
        ];
        yield 'appended section keeps the trailing comment of its header' => [
            "[*.md] ; docs\nb = 2\n",
            "[*]\n",
            "[*]\n\n[*.md] ; docs\nb = 2\n",
        ];
        yield 'text after a closing bracket that is no comment makes no header' => [
            "[a] x\nk = 1\n",
            "root = true\n",
            "root = true\nk = 1\n",
        ];
        yield 'comment lead travels with its appended section' => [
            "[*]\na = 1\n\n# Markdown\n[*.md]\nb = 2\n",
            "[*]\na = 1\n",
            "[*]\na = 1\n\n# Markdown\n[*.md]\nb = 2\n",
        ];
        yield 'comment on the first provider line leads the first section' => [
            "# c\n[*.md]\nb = 1\n",
            "[*]\n",
            "[*]\n\n# c\n[*.md]\nb = 1\n",
        ];
        yield 'indented comment counts as a lead line' => [
            "  # lead\n[*.md]\nb = 1\n",
            "[*]\n",
            "[*]\n\n  # lead\n[*.md]\nb = 1\n",
        ];
        yield 'lead of a middle section moves with it' => [
            "[a]\nx = 1\n# lead b\n[b]\ny = 1\n[c]\nz = 1\n",
            "root = true\n",
            "root = true\n\n[a]\nx = 1\n\n# lead b\n[b]\ny = 1\n\n[c]\nz = 1\n",
        ];
        yield 'comment right after a header leads the next section' => [
            "[a]\n# lead b\n[b]\ny = 1\n",
            "root = true\n",
            "root = true\n\n[a]\n\n# lead b\n[b]\ny = 1\n",
        ];
        yield 'section after a repeated provider section is still appended' => [
            "[*.md]\na = 1\n\n[*.md]\nb = 2\n\n[*.js]\nc = 3\n",
            "root = true\n",
            "root = true\n\n[*.md]\na = 1\nb = 2\n\n[*.js]\nc = 3\n",
        ];
        yield 'second provider occurrence adds only its new keys' => [
            "[*.md]\na = 1\n\n[*.md]\na = 9\nb = 2\n",
            "root = true\n",
            "root = true\n\n[*.md]\na = 1\nb = 2\n",
        ];
        yield 'comment holding an equals sign is no key' => [
            "[*]\n# a = 1\n",
            "[*]\n",
            "[*]\n",
        ];
        yield 'indented comment holding an equals sign is no key' => [
            "[*]\n  # a = 1\n",
            "[*]\n",
            "[*]\n",
        ];
        yield 'only key lines are inserted' => [
            "[*]\n; comment\nno-equals\n= x\na = 1\n",
            "[*]\n",
            "[*]\na = 1\n",
        ];
        yield 'key right after the header of a keyless consumer section' => [
            "[*]\na = 1\n",
            "[*]\n# note\n\n[*.md]\nb = 2\n",
            "[*]\na = 1\n# note\n\n[*.md]\nb = 2\n",
        ];
        yield 'key after the last consumer key of its section' => [
            "[*]\nc = 3\n",
            "[*]\na = 1\nb = 2\n",
            "[*]\na = 1\nb = 2\nc = 3\n",
        ];
        yield 'preamble key after the last consumer preamble key' => [
            "root = true\nfoo = bar\n\n[*]\n",
            "# c\nroot = false\n\n[*]\n",
            "# c\nroot = false\nfoo = bar\n\n[*]\n",
        ];
        yield 'preamble key at the top, separated from the first section' => [
            "root = true\n\n[*]\na = 1\n",
            "[*]\na = 1\n",
            "root = true\n\n[*]\na = 1\n",
        ];
        yield 'preamble key at the top of a keyless consumer preamble' => [
            "root = true\n",
            "# editorconfig.org\n\n[*]\n",
            "root = true\n# editorconfig.org\n\n[*]\n",
        ];
        yield 'inserted preamble key is trimmed' => [
            "  root = true\n\n[*]\n",
            "[*]\n",
            "root = true\n\n[*]\n",
        ];
        yield 'empty provider' => ['', "[*]\nb = 2\n", "[*]\nb = 2\n"];
        yield 'key differing only in case keeps the consumer value' => [
            "[*]\nindent_size = 4\n",
            "[*]\nINDENT_SIZE = 2\n",
            "[*]\nINDENT_SIZE = 2\n",
        ];
        yield 'key names are trimmed' => [
            "[*]\na=1\n",
            "[*]\na = 2\n",
            "[*]\na = 2\n",
        ];
        yield 'indented header is the same section' => [
            "[*.md]\nb = 2\n",
            "  [*.md]\nb = 2\n",
            "  [*.md]\nb = 2\n",
        ];
        yield 'no trailing newline on either side' => [
            "[*]\na = 1",
            "[*]\nb = 2",
            "[*]\nb = 2\na = 1",
        ];
        yield 'value ending in a bracket stays a key' => [
            "[*]\nlist = [a]\n",
            "[*]\n",
            "[*]\nlist = [a]\n",
        ];
        yield 'line starting with a bracket stays a key' => [
            "[*]\n[a]b = 1\n",
            "[*]\n",
            "[*]\n[a]b = 1\n",
        ];
        yield 'CR-only consumer' => [
            "[*]\na = 1\n",
            "[*]\rb = 2\r",
            "[*]\rb = 2\ra = 1\r",
        ];
        yield 'whitespace-only lines ending an appended section are dropped' => [
            "[a]\nx=1\n   \n[b]\ny=2\n",
            "[c]\nz=3\n",
            "[c]\nz=3\n\n[a]\nx=1\n\n[b]\ny=2\n",
        ];
        yield 'consumer unset value wins and a missing section is appended whole' => [
            "[*.md]\nindent_size = 2\ntrim_trailing_whitespace = false\n\n[*.js]\nindent_size = 2\n",
            "[*.md]\nindent_size = unset\n",
            "[*.md]\nindent_size = unset\ntrim_trailing_whitespace = false\n\n[*.js]\nindent_size = 2\n",
        ];
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function iniRemoveCases(): iterable
    {
        yield 'ini section' => [
            "[*.js]\nindent_size = 2\n",
            "root = true\n\n[*]\nx = 1\n\n[*.js]\nindent_size = 2\n",
            [],
            "root = true\n\n[*]\nx = 1\n",
        ];
        yield 'ini section with a key of the consumer' => [
            "[*.js]\nindent_size = 2\n",
            "[*.js]\nindent_size = 2\nown = 1\n",
            [],
            "[*.js]\nown = 1\n",
        ];
        yield 'ini value the consumer changed' => [
            "[*]\nindent_size = 2\n",
            "[*]\nindent_size = 4\n",
            [],
            "[*]\nindent_size = 4\n",
        ];
        yield 'ini indented section' => [
            "[a]\nk = 1\n",
            "[z]\nx = 1\n\n  [a]\n  k = 1\n",
            [],
            "[z]\nx = 1\n",
        ];
        yield 'ini comment of the section' => [
            "# c\n[a]\nk = 1\n",
            "[z]\nx = 1\n\n# c\n[a]\nk = 1\n",
            [],
            "[z]\nx = 1\n",
        ];
        yield 'ini comment of the consumer above its own key' => [
            "# c\n[a]\nk = 1\n",
            "[z]\n# c\nx = 1\n\n# c\n[a]\nk = 1\n",
            [],
            "[z]\n# c\nx = 1\n",
        ];
        yield 'ini key with the text of a key in a section of the consumer' => [
            "[a]\nk = 1\n",
            "[a]\nk = 1\n\n[b]\nk = 1\n",
            [],
            "[b]\nk = 1\n",
        ];
        yield 'ini key before the sections, above a comment another stub keeps' => [
            "k = 1\n",
            "k = 1\n# c\n",
            ["# c\n"],
            "# c\n",
        ];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function listCases(): iterable
    {
        $v1 = self::fixture('list/provider-v1.txt');
        $v2 = self::fixture('list/provider-v2.txt');

        $cases = [
            'php-forge/scaffold (custom headers, negation) with v1' => [
                $v1,
                self::fixture('list/consumer-scaffold.txt'),
                self::fixture('list/consumer-scaffold.v1.expected.txt'),
            ],
            'php-forge/scaffold (custom headers, negation) with v2' => [
                $v2,
                self::fixture('list/consumer-scaffold.txt'),
                self::fixture('list/consumer-scaffold.v2.expected.txt'),
            ],
            'consumer identical to v1' => [
                $v1,
                $v1,
                $v1,
            ],
            'consumer identical to v1 with v2' => [
                $v2,
                $v1,
                $v2,
            ],
            'every entry present in a different order' => [
                $v1,
                self::fixture('list/consumer-reordered.txt'),
                self::fixture('list/consumer-reordered.txt'),
            ],
        ];

        yield from $cases;

        yield from self::crlfVariants($cases);

        yield 'no trailing newline with v1' => [
            $v1,
            rtrim($v1, "\n"),
            rtrim($v1, "\n"),
        ];
        yield 'no trailing newline with v2' => [
            $v2,
            rtrim($v1, "\n"),
            $v2,
        ];
        yield 'empty consumer' => [
            $v1,
            '',
            $v1,
        ];
        yield 'block that overrides a consumer negation lands before its block' => [
            "# logs\n*.log\n",
            "build\n!keep.log\n",
            "# logs\n*.log\n\nbuild\n!keep.log\n",
        ];
        yield 'block that overrides nothing is appended after a negation' => [
            "# logs\n*.log\n\n# env\n.env\n",
            "build\n!keep.log\n",
            "# logs\n*.log\n\nbuild\n!keep.log\n\n# env\n.env\n",
        ];
        yield 'negations of the starter template override no block' => [
            "# environment\n.env\n",
            "/runtime/*\n!/runtime/.gitignore\n\n/public/assets/*\n!/public/assets/.gitignore\n",
            "/runtime/*\n!/runtime/.gitignore\n\n/public/assets/*\n!/public/assets/.gitignore\n\n# environment\n.env\n",
        ];
        yield 'rooted pattern lands before a negation after a whitespace-only line' => [
            "/storage/*\n",
            "# app\nsrc\n  \n!/storage/.gitkeep\n",
            "# app\nsrc\n  \n/storage/*\n\n!/storage/.gitkeep\n",
        ];
        yield 'whole group moves when one of its entries overrides' => [
            "# logs\n*.log\n*.tmp\n",
            "build\n!keep.log\n",
            "# logs\n*.log\n*.tmp\n\nbuild\n!keep.log\n",
        ];
        // The provider added '*.tmp' to a group the first merge moved: it lands where a fresh merge puts it.
        yield 'entry added to a moved group' => [
            "# logs\n*.log\n*.tmp\n",
            "# logs\n*.log\n\nbuild\n!keep.log\n",
            "# logs\n*.log\n*.tmp\n\nbuild\n!keep.log\n",
        ];
        yield 'groups that override one block keep their order before it' => [
            "# logs\n*.log\n\n# tmp\n*.tmp\n",
            "!a.log\n!b.tmp\n",
            "# logs\n*.log\n\n# tmp\n*.tmp\n\n!a.log\n!b.tmp\n",
        ];
        yield 'entry under its header moves above a negation in that block' => [
            "# logs\n*.log\n",
            "# logs\n!keep.log\n",
            "*.log\n\n# logs\n!keep.log\n",
        ];
        yield 'entry under its header stays above a later negation' => [
            "# logs\n*.log\n",
            "# logs\nx.log\n\n!keep.log\n",
            "# logs\nx.log\n*.log\n\n!keep.log\n",
        ];
        yield 'pattern without a slash overrides a negation at any depth' => [
            "*.log\n",
            "!logs/keep.log\n",
            "*.log\n\n!logs/keep.log\n",
        ];
        yield 'rooted pattern overrides no negation deeper down' => [
            "/keep.log\n",
            "!logs/keep.log\n",
            "!logs/keep.log\n\n/keep.log\n",
        ];
        yield 'directory pattern overrides the negation of that directory' => [
            "logs/\n",
            "!logs/\n",
            "logs/\n\n!logs/\n",
        ];
        yield 'directory pattern stays after the negation of a file inside it' => [
            "logs/\n",
            "!logs/keep\n",
            "!logs/keep\n\nlogs/\n",
        ];
        yield 'negation holding a wildcard is not decided' => [
            "*.log\n",
            "!keep*.log\n",
            "!keep*.log\n\n*.log\n",
        ];
        yield 'negation holding an escape is not decided' => [
            "*.log\n",
            "!\\#keep.log\n",
            "!\\#keep.log\n\n*.log\n",
        ];
        yield 'group without comment appended as entries only' => [
            "a\n\nb\nc\n",
            "a\n",
            "a\n\nb\nc\n",
        ];
        yield 'every uncommented group appended' => [
            "a\n\nb\n",
            "x\n",
            "x\n\na\n\nb\n",
        ];
        yield 'entry repeated in the provider added once' => [
            "# one\nx\n\n# two\nx\ny\n",
            "z\n",
            "z\n\n# one\nx\n\n# two\ny\n",
        ];
        yield 'entry after the matching comment header without entries' => [
            "# cache\n.cache\n",
            "# cache\n# (if present)\n\nother\n",
            "# cache\n# (if present)\n.cache\n\nother\n",
        ];
        yield 'entry after the entries below a multi-line comment' => [
            "# vendor\nvendor\ncomposer.lock\n",
            "# vendor\n# more\nvendor\n",
            "# vendor\n# more\nvendor\ncomposer.lock\n",
        ];
        yield 'entry stays inside the matching group' => [
            "# tools\n.idea\n.vscode\n",
            "# tools\n.idea\n# other\nfoo\n",
            "# tools\n.idea\n.vscode\n# other\nfoo\n",
        ];
        yield 'comment after entries starts a new provider group' => [
            "# a\nx\nnew-x\n# b\ny\n",
            "# a\nx\n\n# b\ny\n",
            "# a\nx\nnew-x\n\n# b\ny\n",
        ];
        yield 'CR-only consumer' => [
            "# b\nb\n",
            "a\r",
            "a\r\r# b\rb\r",
        ];
        yield 'consumer entry with surrounding spaces is present' => [
            "x\n",
            " x \n",
            " x \n",
        ];
        yield 'provider entry with surrounding spaces is trimmed' => [
            " x \n",
            "x\n",
            "x\n",
        ];
        yield 'provider header with trailing spaces matches the consumer header' => [
            "# cache  \n.cache\n",
            "# cache\nother\n",
            "# cache\nother\n.cache\n",
        ];
        yield 'consumer header with trailing spaces matches the provider header' => [
            "# cache\n.cache\n",
            "# cache  \nother\n",
            "# cache  \nother\n.cache\n",
        ];
        yield 'whitespace-only consumer line ends the matching group' => [
            "# cache\n.cache\n",
            "# cache\nfoo\n  \nbar\n",
            "# cache\nfoo\n.cache\n  \nbar\n",
        ];
        yield 'consecutive provider comments head one group' => [
            "# a\n# b\nx\n",
            "y\n",
            "y\n\n# a\n# b\nx\n",
        ];
        yield 'differing comments alone change nothing' => [
            "# Local AI agent config (if present)\n.claude\n",
            "# AI agents\n.claude\n",
            "# AI agents\n.claude\n",
        ];
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function listRemoveCases(): iterable
    {
        yield 'list block at the end' => ["/a/\n/b/\n", "/vendor/\n\n/a/\n/b/\n", [], "/vendor/\n"];
        yield 'list line that stays' => ["/a/\n/b/\n", "/vendor/\n\n/a/\n/b/\n", ["/b/\n"], "/vendor/\n\n/b/\n"];
        yield 'list block at the start' => ["/a/\n", "/a/\n\n/vendor/\n", [], "/vendor/\n"];
        yield 'list block in the middle' => ["/a/\n", "x\n\n/a/\n\ny\n", [], "x\n\ny\n"];
        yield 'list comment of the consumer' => ["# Tools\n/a/\n", "# Tools\n/tools/\n/a/\n", [], "# Tools\n/tools/\n"];
        yield 'list commented block' => ["# A\n/a/\n", "/vendor/\n\n# A\n/a/\n", [], "/vendor/\n"];
        yield 'list without the lines' => ["/a/\n", "/vendor/\n", [], "/vendor/\n"];
        yield 'list lines of two contents that stay' => [
            "/a/\n/b/\n/c/\n",
            "/vendor/\n\n/a/\n/b/\n/c/\n",
            ["/b/\n", "/c/\n"],
            "/vendor/\n\n/b/\n/c/\n",
        ];
        yield 'list blank lines of the consumer' => ["/a/\n\n/b/\n", "x\n\n\ny\n\n/a/\n\n/b/\n", [], "x\n\n\ny\n"];
        yield 'list whitespace around lines' => ["/a/\n", "/vendor/\n   \n  /a/  \n", [], "/vendor/\n"];
        yield 'list comment after a removed line' => ["/x/\n# Tools\n/a/\n", "/x/\n\n# Tools\n/tools/\n/a/\n", [], "# Tools\n/tools/\n"];
        yield 'list two blank lines below' => ["/a/\n", "x\n\n/a/\n\n\ny\n", [], "x\n\n\ny\n"];
        yield 'list leading blank line of the consumer' => ["/a/\n", "\nx\n/a/\n", [], "\nx\n"];
        yield 'list trailing blank line of the consumer' => ["/a/\n", "/a/\nx\n\n", [], "x\n\n"];
        yield 'list block moved before a negation' => [
            "# logs\n*.log\n*.tmp\n",
            "# logs\n*.log\n*.tmp\n\nbuild\n!keep.log\n",
            [],
            "build\n!keep.log\n",
        ];
        yield 'list entry moved above the header of a negation' => [
            "# logs\n*.log\n",
            "*.log\n\n# logs\n!keep.log\n",
            [],
            "# logs\n!keep.log\n",
        ];
        yield 'list block moved before a negation in the middle' => [
            "/storage/*\n",
            "# app\nsrc\n\n/storage/*\n\n!/storage/.gitkeep\n",
            [],
            "# app\nsrc\n\n!/storage/.gitkeep\n",
        ];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function textCases(): iterable
    {
        $provider = self::fixture('text/provider.txt');

        $cases = [
            'env-like file' => [
                $provider,
                self::fixture('text/consumer.txt'),
                self::fixture('text/consumer.expected.txt'),
            ],
        ];

        yield from $cases;

        yield from self::crlfVariants($cases);

        yield 'empty consumer' => [
            $provider,
            '',
            $provider,
        ];
        yield 'existing trailing blank line serves as the separator' => [
            "b\n",
            "a\n\n",
            "a\n\nb\n",
        ];
        yield 'trailing whitespace is ignored' => [
            "alpha  \n",
            "alpha\n",
            "alpha\n",
        ];
        yield 'consumer trailing whitespace is ignored' => [
            "alpha\n",
            "alpha  \n",
            "alpha  \n",
        ];
        yield 'leading whitespace is significant' => [
            "  alpha\n",
            "alpha\n",
            "alpha\n\n  alpha\n",
        ];
        yield 'no trailing newline on either side' => [
            'b',
            'a',
            "a\n\nb",
        ];
        yield 'blank provider lines are not content' => [
            "a\n\n\nb\n",
            "a\n",
            "a\n\nb\n",
        ];
        yield 'consumer without trailing newline is terminated' => [
            "b\n",
            'a',
            "a\n\nb\n",
        ];
        yield 'shared line terminated before the appended block' => [
            "alpha\nbeta\n",
            'alpha',
            "alpha\n\nbeta\n",
        ];
        yield 'only missing lines appended' => [
            "alpha\nbeta\ngamma\n",
            "alpha\nbeta\n",
            "alpha\nbeta\n\ngamma\n",
        ];
        yield 'missing line appended' => [
            "alpha\nbeta\n",
            "alpha\n",
            "alpha\n\nbeta\n",
        ];
        yield 'consumer additions kept' => [
            "alpha\nbeta\n",
            "alpha\nproject-specific-line\n",
            "alpha\nproject-specific-line\n\nbeta\n",
        ];
        yield 'CR-only consumer' => [
            "alpha\nbeta\n",
            "alpha\r",
            "alpha\r\rbeta\r",
        ];
        yield 'mixed line endings kept, appended lines use the dominant one' => [
            "alpha\ngamma\nbeta\n",
            "alpha\nbeta\r\n",
            "alpha\nbeta\r\n\r\ngamma\r\n",
        ];
        yield 'empty provider' => [
            '',
            "alpha\n",
            "alpha\n",
        ];
        yield 'consumer differing only by the final newline' => [
            "alpha\n",
            'alpha',
            'alpha',
        ];
        yield 'provider ending with a blank line' => [
            "alpha\n\n",
            '',
            "alpha\n\n",
        ];
        yield 'CRLF consumer holding every provider line' => [
            "alpha\nbeta\n",
            "alpha\r\nbeta\r\n",
            "alpha\r\nbeta\r\n",
        ];
        yield 'consumer holding every provider line and more' => [
            "alpha\nbeta\n",
            "alpha\nbeta\ngamma\n",
            "alpha\nbeta\ngamma\n",
        ];
        yield 'provider lines in a different order' => [
            "alpha\nbeta\n",
            "beta\nalpha\n",
            "beta\nalpha\n",
        ];
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function textRemoveCases(): iterable
    {
        yield 'text line that stays' => ["A=1\nB=2\n", "X=0\n\nA=1\nB=2\n", ["B=2\n"], "X=0\n\nB=2\n"];
        yield 'text two lines' => ["A=1\nB=2\n", "X=0\n\nA=1\nB=2\n", [], "X=0\n"];
        yield 'text whitespace around lines' => ["A=1\n", "X=0\n  \nA=1   \n", [], "X=0\n"];
    }

    /**
     * Returns the cases with consumer and expected output converted to CRLF; the provider stays LF.
     *
     * @param array<string, array{string, string, string}> $cases Cases to convert.
     *
     * @return iterable<string, array{string, string, string}> Converted cases keyed with a ` (CRLF)` suffix.
     */
    private static function crlfVariants(array $cases): iterable
    {
        foreach ($cases as $name => [$provider, $consumer, $expected]) {
            yield "{$name} (CRLF)" => [
                $provider,
                str_replace("\n", "\r\n", $consumer),
                str_replace("\n", "\r\n", $expected),
            ];
        }
    }

    /**
     * Reads a fixture file from `tests/Fixtures/merge`.
     *
     * @param string $path Path relative to `tests/Fixtures/merge`.
     *
     * @throws RuntimeException if the fixture cannot be read.
     *
     * @return string Fixture content.
     */
    private static function fixture(string $path): string
    {
        $content = file_get_contents(__DIR__ . '/../Fixtures/merge/' . $path);

        if ($content === false) {
            throw new RuntimeException(sprintf('Could not read merge fixture "%s".', $path));
        }

        return $content;
    }
}
