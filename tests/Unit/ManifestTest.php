<?php

declare(strict_types=1);

namespace Phprun\Tests\Unit;

use Phprun\Exception\PhprunException;
use Phprun\Manifest;
use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    private static function script(string ...$blockLines): string
    {
        return implode("\n", [
            '#!/usr/bin/env phprun',
            '<?php',
            '// /// composer',
            ...$blockLines,
            '// ///',
            'echo "hi";',
        ]);
    }

    public function testReturnsNullWhenThereIsNoBlock(): void
    {
        self::assertNull(Manifest::fromSource("<?php\necho 'hi';\n"));
    }

    public function testExtractsTheBlockBetweenItsMarkers(): void
    {
        $manifest = Manifest::fromSource(self::script(
            '// {',
            '//   "require": { "nesbot/carbon": "^3.8" }',
            '// }',
        ));

        self::assertNotNull($manifest);
        self::assertStringContainsString('nesbot/carbon', $manifest->toJson());
    }

    public function testStripsBothCommentPrefixForms(): void
    {
        // "// {" has a space after the slashes; "//}" does not. Both must work.
        $manifest = Manifest::fromSource(self::script('// {"require":{"a/b":"^1"}', '//}'));

        self::assertNotNull($manifest);
        self::assertStringContainsString('a/b', $manifest->toJson());
    }

    public function testRejectsANonCommentLineInsideTheBlock(): void
    {
        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('metadata block contains a non-comment line: echo "oops";');

        Manifest::fromSource(self::script('// {', 'echo "oops";', '// }'));
    }

    public function testRejectsAnUnterminatedBlock(): void
    {
        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('never closed');

        Manifest::fromSource("<?php\n// /// composer\n// {}");
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('metadata block is not valid JSON');

        Manifest::fromSource(self::script('// { not json'));
    }

    public function testRejectsJsonThatIsNotAnObject(): void
    {
        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('metadata block must be a JSON object');

        Manifest::fromSource(self::script('// ["a", "b"]'));
    }

    public function testAcceptsAnEmptyObject(): void
    {
        // An empty object decodes to [], which array_is_list() calls a list.
        // Distinguishing {} from [] is why the type check decodes twice.
        $manifest = Manifest::fromSource(self::script('// {}'));

        self::assertNotNull($manifest);
        self::assertSame("{}\n", $manifest->toJson());
    }

    public function testKeyIgnoresTopLevelKeyOrder(): void
    {
        $a = Manifest::fromSource(self::script('// {"require":{"a/b":"^1"},"minimum-stability":"dev"}'));
        $b = Manifest::fromSource(self::script('// {"minimum-stability":"dev","require":{"a/b":"^1"}}'));

        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame($a->cacheKey('8.1'), $b->cacheKey('8.1'));
    }

    public function testKeyIgnoresNestedKeyOrder(): void
    {
        $a = Manifest::fromSource(self::script('// {"require":{"a/b":"^1","c/d":"^2"}}'));
        $b = Manifest::fromSource(self::script('// {"require":{"c/d":"^2","a/b":"^1"}}'));

        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame($a->cacheKey('8.1'), $b->cacheKey('8.1'));
    }

    public function testKeyRespectsListOrder(): void
    {
        // Reordering a JSON array is a real change — Composer's "repositories"
        // is order-sensitive — so it must not be sorted away.
        $a = Manifest::fromSource(self::script('// {"repositories":[{"type":"path"},{"type":"vcs"}]}'));
        $b = Manifest::fromSource(self::script('// {"repositories":[{"type":"vcs"},{"type":"path"}]}'));

        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNotSame($a->cacheKey('8.1'), $b->cacheKey('8.1'));
    }

    public function testKeyDiffersByPhpVersion(): void
    {
        $manifest = Manifest::fromSource(self::script('// {"require":{"a/b":"^1"}}'));

        self::assertNotNull($manifest);
        self::assertNotSame($manifest->cacheKey('8.1'), $manifest->cacheKey('8.2'));
    }

    public function testKeyIsASha256Hex(): void
    {
        $manifest = Manifest::fromSource(self::script('// {}'));

        self::assertNotNull($manifest);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $manifest->cacheKey('8.1'));
    }

    public function testJsonIsPrettyPrintedWithUnescapedSlashes(): void
    {
        $manifest = Manifest::fromSource(self::script('// {"repositories":[{"url":"https://example.com/x"}]}'));

        self::assertNotNull($manifest);
        $json = $manifest->toJson();

        self::assertStringContainsString('https://example.com/x', $json);
        self::assertStringContainsString("\n    ", $json);
        self::assertStringEndsWith("\n", $json);
    }

    public function testPreservesNestedEmptyObjectsInJson(): void
    {
        $manifest = Manifest::fromSource(self::script('// {"require":{},"extra":{"a":{}}}'));

        self::assertNotNull($manifest);
        $json = $manifest->toJson();

        self::assertStringContainsString('"require": {}', $json);
        self::assertStringContainsString('"a": {}', $json);
        self::assertStringNotContainsString('[]', $json);
    }

    public function testPreservesEmptyListsInJson(): void
    {
        $manifest = Manifest::fromSource(self::script('// {"keywords":[]}'));

        self::assertNotNull($manifest);
        self::assertStringContainsString('"keywords": []', $manifest->toJson());
    }

    public function testEmptyObjectAndEmptyListHashAsTheOriginalScriptDid(): void
    {
        // The original script decoded associatively, so {} and [] were
        // indistinguishable to the hash. Preserving that is what keeps existing
        // cache directories valid; toJson() is where the distinction is kept.
        $object = Manifest::fromSource(self::script('// {"require":{}}'));
        $list = Manifest::fromSource(self::script('// {"require":[]}'));

        self::assertNotNull($object);
        self::assertNotNull($list);
        self::assertSame($object->cacheKey('8.1'), $list->cacheKey('8.1'));
    }

    public function testRejectsABlankLineInsideTheBlock(): void
    {
        // A blank line is not a comment line. The original script raised here,
        // and behavior parity with it is a project constraint.
        $this->expectException(PhprunException::class);
        $this->expectExceptionMessage('metadata block contains a non-comment line');

        Manifest::fromSource(self::script('// {', '', '// }'));
    }
}
