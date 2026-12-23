<?php

declare(strict_types=1);

namespace CoolMS\Dtmpl\Tests\Lexer;

use CoolMS\Dtmpl\Exception\SyntaxException;
use CoolMS\Dtmpl\Lexer\Lexer;
use CoolMS\Dtmpl\Lexer\Token;
use CoolMS\Dtmpl\Lexer\TokenType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The source is read in blocks of 4096 characters: no token knows where a block ends, and the memory stays small.
 *
 * @internal
 */
final class ALongSourceTest extends TestCase
{
    private const int BLOCK = 4096;

    /** @return iterable<string, array{string, string}> what fills the block, and what is moved over its end */
    public static function sources(): iterable
    {
        $fillings = ['one byte' => 'x', 'two bytes' => 'Ж', 'four bytes' => "\u{1F600}", 'lines' => "\n"];
        $templates = [
            'a variable' => '{var:user.name} and more',
            'a condition' => '{if a == 1}Жук{else}{var:b}{/if}!',
            'verbatim' => 'a{verbatim}{var:x} Ж{endverbatim}b',
            'comments' => 'a{comment:Ж no}b{comment}{var:x}{endcomment}c',
            'escaped braces' => 'a{{var:x}}b{{ }}c',
            'an asset block' => 'a{css}.Ж { color: red }{endcss}b',
            'a brace of the text' => 'a { "b": 1 } {',
        ];
        foreach ($fillings as $filled => $filling) {
            foreach ($templates as $name => $template) {
                yield sprintf('%s after %s', $name, $filled) => [$filling, $template];
            }
        }
    }

    /** Every place of the template stands once at the end of the first block. */
    #[Test]
    #[DataProvider('sources')]
    public function aBlockEndsAnywhereInATemplate(string $filling, string $template): void
    {
        $wanted = self::seen($filling, 10, $template);
        for ($before = self::BLOCK - mb_strlen($template) - 1; $before <= self::BLOCK + 1; ++$before) {
            self::assertSame($wanted, self::seen($filling, $before, $template), sprintf('%d before it', $before));
        }
    }

    #[Test]
    public function theEndIsFoundWhereverTheLastBlockEnds(): void
    {
        foreach ([0, 1, self::BLOCK - 1, self::BLOCK, self::BLOCK + 1, 2 * self::BLOCK] as $length) {
            $found = new Lexer()->tokenize(str_repeat('Ж', $length));
            $end = $found[count($found) - 1];
            self::assertSame([TokenType::Eof, $length], [$end->type, $end->position]);
        }
    }

    #[Test]
    public function brokenBytesAreReadAsBefore(): void
    {
        $broken = "\xD0x\xFF" . str_repeat("\xD0\x96\xC3", 3000) . "\xE2\x82";

        $found = new Lexer()->tokenize($broken);

        self::assertSame(implode('', mb_str_split($broken, 1, 'UTF-8')), $found[0]->value);
        self::assertSame(count(mb_str_split($broken, 1, 'UTF-8')), $found[1]->position);
    }

    /** A photo of seven megabytes, as a document editor sends it. */
    #[Test]
    public function aLargePhotoTakesNoMoreThanAFewCopiesOfItself(): void
    {
        $photo = str_repeat('QUJD', 2_300_000);
        $source = '<img src="data:image/jpeg;base64,' . $photo . '">{var:a}';
        $lexer = new Lexer();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $found = $lexer->tokenize($source);

        self::assertLessThan(6 * strlen($source), memory_get_peak_usage() - $before);
        self::assertTrue(str_contains($found[0]->value, $photo), 'the photo, byte for byte');
        unset($found);
        self::assertLessThan(3 * strlen($source), memory_get_usage() - $before, 'the source is not kept');
    }

    #[Test]
    public function aSourceThatCannotBeReadIsLetGoToo(): void
    {
        $lexer = new Lexer();
        $before = memory_get_usage();

        try {
            $lexer->tokenize('{if $a}' . str_repeat('x', 4_000_000));
            self::fail('it was read');
        } catch (SyntaxException) {
            self::assertLessThan(1_000_000, memory_get_usage() - $before);
        }
    }

    /** @return list<array{string, string, int, int, int}> type, value, place, line and column of each */
    private static function seen(string $filling, int $before, string $template): array
    {
        $seen = [];
        foreach (new Lexer()->tokenize(str_repeat($filling, $before) . $template) as $at => $token) {
            $value = $token->value;
            if (0 === $at) {
                self::assertTrue(str_starts_with($value, str_repeat($filling, $before)));
                $value = substr($value, strlen($filling) * $before);
            }
            $seen[] = [
                $token->type->name,
                $value,
                0 === $at ? 0 : $token->position - $before,
                0 === $at ? 0 : $token->line - ("\n" === $filling ? $before : 0),
                0 === $at ? 0 : $token->column - ("\n" === $filling ? 0 : $before),
            ];
        }

        return $seen;
    }
}
