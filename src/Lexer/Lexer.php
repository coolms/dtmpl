<?php

declare(strict_types=1);

namespace CoolMS\Dtmpl\Lexer;

use CoolMS\Dtmpl\Exception\RemovedKeywordException;
use CoolMS\Dtmpl\Exception\SyntaxException;

/**
 * Lexer (Tokenizer).
 *
 * Converts template source code into a stream of tokens.
 * Supports dTMPL syntax: {var:name filter1 filter2}
 */
final class Lexer
{
    private const int BLOCK = 4096;

    private const array KEYWORDS = [
        'var' => TokenType::Var,
        'loop' => TokenType::Loop,
        'endloop' => TokenType::EndLoop,
        'item' => TokenType::Item,
        'if' => TokenType::If,
        'endif' => TokenType::EndIf,
        'ifno' => TokenType::Unless,
        'unless' => TokenType::Unless,
        'endno' => TokenType::EndUnless,
        'endunless' => TokenType::EndUnless,
        'else' => TokenType::Else,
        'def' => TokenType::Define,
        'define' => TokenType::Define,
        'include' => TokenType::Include,
        'endinclude' => TokenType::EndInclude,
        'slot' => TokenType::Slot,
        'endslot' => TokenType::EndSlot,
        'fill' => TokenType::Fill,
        'endfill' => TokenType::EndFill,
        'widget' => TokenType::Widget,
        'const' => TokenType::Const,
        't' => TokenType::Translate,
        'content' => TokenType::Content,
    ];

    /**
     * Delimiters of the verbatim block. Every scan offset below is
     * derived from these, so the two stay in step by construction.
     */
    private const string VERBATIM_OPEN = 'verbatim';

    private const string VERBATIM_CLOSE = 'endverbatim';

    /**
     * Delimiters of the comment block, and the inline form's keyword.
     *
     * A comment is the verbatim scan with the emit removed: same shape, same
     * first-close-wins rule, same hard error when unterminated -- it just
     * produces no token. Deliberately spelled as a keyword pair rather than as
     * `{# ... #}`, because the language's one distinguishing promise is that
     * every tag is `{keyword:argument}` and blocks close with `{endkeyword}`.
     * A second delimiter shape would buy three saved characters and cost that.
     *
     * !! `comment` is NOT in {@see KeywordRegistry::KEYWORDS} and must not be.
     * Keywords there become tokens the parser expects to handle; a comment is
     * consumed here and never reaches the parser at all.
     */
    private const string COMMENT_OPEN = 'comment';

    private const string COMMENT_CLOSE = 'endcomment';

    /**
     * The asset blocks: `{css}`...`{endcss}` and `{js}`...`{endjs}`.
     *
     * Scanned exactly like {@see VERBATIM_OPEN} -- the interior is never
     * tokenized -- and for a harder reason than convenience: CSS is made of
     * braces. `.cap { color: red }` would enter the tag scanner at `{ color`,
     * and a media query would nest them. There is no version of this construct
     * whose body is parsed.
     *
     * !! Like `comment`, these are NOT in {@see KeywordRegistry::KEYWORDS} and
     * must not be: a keyword there becomes a token the parser routes through
     * `parseTag()`, and these are consumed whole right here.
     *
     * @var array<string, array{TokenType, string}> open marker => [token type, close marker]
     */
    private const array ASSET_BLOCKS = [
        'css' => [TokenType::AssetCss, 'endcss'],
        'js' => [TokenType::AssetJs, 'endjs'],
    ];

    private const array BOOLEAN_LITERALS = [
        'true' => true,
        'false' => false,
    ];

    /**
     * The source in blocks of BLOCK characters. The scanner reads by character offset, and `mb_substr($source, $n, 1)`
     * walks the string from its start; an array of all characters takes some sixty bytes for each of them. One block at
     * a time is split into characters. The blocks are a copy of the source, let go when it is read.
     *
     * @var list<string>
     */
    private array $blocks = [];

    /** @var list<string> the characters of the block that is being read */
    private array $chars = [];

    /** The position in the source of the first of `$chars`. */
    private int $first = 0;

    private int $length;
    private int $position = 0;
    private int $line = 1;
    private int $column = 1;

    /** @var Token[] */
    private array $tokens = [];

    public function __construct(
        private readonly string $encoding = 'UTF-8',
    ) {
    }

    /**
     * Tokenize template source.
     *
     * @return Token[]
     */
    public function tokenize(string $source): array
    {
        $this->blocks = mb_str_split($source, self::BLOCK, $this->encoding);
        $this->chars = [];
        $last = array_key_last($this->blocks);
        $this->length = null === $last
            ? 0
            : $last * self::BLOCK + count(mb_str_split($this->blocks[$last], 1, $this->encoding));
        $this->position = 0;
        $this->line = 1;
        $this->column = 1;
        $this->tokens = [];

        try {
            $this->scan();
        } finally {
            $this->blocks = [];
            $this->chars = [];
        }

        return $this->tokens;
    }

    /**
     * Offset of the `}` in `{keyword}`, measured from the `{`.
     */
    private static function closingBraceOffset(string $keyword): int
    {
        return 1 + strlen($keyword);
    }

    /**
     * Character count of `{keyword}`, including both braces.
     */
    private static function markerLength(string $keyword): int
    {
        return 2 + strlen($keyword);
    }

    private function scan(): void
    {
        while (!$this->isEof()) {
            // `{verbatim}...{endverbatim}` is a verbatim block: its interior
            // is emitted literally and never tokenized, so `<script>`/`<style>`
            // blocks, JSON, and DTMPL code samples survive intact. Checked
            // first so the marker never reaches the tag scanner.
            //
            // `{comment}...{endcomment}` and `{comment:...}` are removed
            // outright: nothing is emitted, so the contents cannot reach any
            // output mode. Checked after verbatim so a comment marker shown
            // inside a verbatim block survives as the sample text it is.
            //
            // Otherwise `{` enters tag mode only when followed by a
            // registered keyword -- every other `{...` (whitespace, digits,
            // symbols, unrelated words) stays literal so code samples / JSON
            // / set notation in template content survive the lex pass.
            // `{{` is the escape sequence and is handled by scanText.
            if ($this->isVerbatimBlockStart()) {
                $this->scanVerbatimBlock();
            } elseif ($this->isCommentBlockStart()) {
                $this->scanCommentBlock();
            } elseif ($this->isInlineCommentStart()) {
                $this->scanInlineComment();
            } elseif (null !== ($assetOpen = $this->peekAssetBlockStart())) {
                $this->scanAssetBlock($assetOpen);
            } elseif ($this->isTagStart()) {
                $this->scanTag();
            } else {
                $this->scanText();
            }
        }

        $this->tokens[] = new Token(TokenType::Eof, '', $this->position, $this->line, $this->column);
    }

    /**
     * True iff the cursor sits on a `{` followed (without an escape)
     * by a registered keyword identifier. This is the only entry point
     * to tag mode; the resemblance / literal cases are handled inside
     * scanText.
     */
    private function isTagStart(): bool
    {
        if ('{' !== $this->peek() || '{' === $this->peek(1)) {
            return false;
        }
        $candidate = $this->peekKeywordCandidate();

        return '' !== $candidate && KeywordRegistry::isKeyword($candidate);
    }

    /**
     * True iff the cursor sits on a literal `{verbatim}` (the exact form,
     * no arguments). Opens a verbatim block whose interior bypasses
     * tokenization -- see {@see scanVerbatimBlock()}. Checked before
     * {@see isTagStart()} so the marker never reaches the tag scanner.
     *
     * The exact-form requirement (`}` directly after the keyword) keeps a
     * stray `{verbatimish...` or `{verbatim something}` out of verbatim
     * mode -- those fall through to the ordinary literal-text path.
     */
    private function isVerbatimBlockStart(): bool
    {
        if ('{' !== $this->peek() || '{' === $this->peek(1)) {
            return false;
        }

        return self::VERBATIM_OPEN === $this->peekKeywordCandidate()
            && '}' === $this->peek(self::closingBraceOffset(self::VERBATIM_OPEN));
    }

    /**
     * Scan a `{verbatim}...{endverbatim}` block. Everything between the
     * markers is emitted as a single literal {@see TokenType::Text}
     * token -- the interior is never tokenized, so braces, DTMPL keyword
     * lookalikes, `<script>`/`<style>` blocks, and DTMPL code samples
     * all survive untouched. The FIRST `{endverbatim}` terminates; an
     * unterminated block is a hard error.
     *
     * Reached only via {@see isVerbatimBlockStart()}, which guarantees
     * the cursor sits on a literal `{verbatim}`.
     */
    private function scanVerbatimBlock(): void
    {
        $this->skip(self::markerLength(self::VERBATIM_OPEN));

        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;
        $text = '';

        while (!$this->isEof()) {
            // A near-miss like `{endverbatimer}` or `{endverbatim ` (no `}`)
            // is not a terminator and stays part of the verbatim body.
            if ('{' === $this->peek()
                && self::VERBATIM_CLOSE === $this->peekKeywordCandidate()
                && '}' === $this->peek(self::closingBraceOffset(self::VERBATIM_CLOSE))
            ) {
                if ('' !== $text) {
                    $this->tokens[] = new Token(TokenType::Text, $text, $start, $startLine, $startColumn);
                }
                $this->skip(self::markerLength(self::VERBATIM_CLOSE));

                return;
            }

            $text .= $this->advance();
        }

        throw new SyntaxException(sprintf('Unclosed `{%s}` block -- expected a matching `{%s}`.', self::VERBATIM_OPEN, self::VERBATIM_CLOSE), $startLine, $startColumn);
    }

    /**
     * The {@see ASSET_BLOCKS} key the cursor sits on, or null.
     *
     * Same exact-form rule as verbatim and comment: `{cssoverride}` or
     * `{css foo}` are not asset markers and fall through to ordinary text.
     */
    private function peekAssetBlockStart(): ?string
    {
        if ('{' !== $this->peek() || '{' === $this->peek(1)) {
            return null;
        }

        $candidate = $this->peekKeywordCandidate();

        return isset(self::ASSET_BLOCKS[$candidate])
            && '}' === $this->peek(self::closingBraceOffset($candidate))
                ? $candidate
                : null;
    }

    /**
     * Scan `{css}`...`{endcss}` / `{js}`...`{endjs}` into a single token
     * carrying the interior verbatim.
     *
     * The FIRST matching close terminates; an unterminated block is a hard
     * error, for the same reason it is in a verbatim block -- silently
     * swallowing the rest of the file is not a recoverable state.
     */
    private function scanAssetBlock(string $open): void
    {
        [$type, $close] = self::ASSET_BLOCKS[$open];

        $startLine = $this->line;
        $startColumn = $this->column;

        $this->skip(self::markerLength($open));

        $start = $this->position;
        $text = '';

        while (!$this->isEof()) {
            if ('{' === $this->peek()
                && $close === $this->peekKeywordCandidate()
                && '}' === $this->peek(self::closingBraceOffset($close))
            ) {
                $this->skip(self::markerLength($close));
                $this->tokens[] = new Token($type, $text, $start, $startLine, $startColumn);

                return;
            }

            $text .= $this->advance();
        }

        throw new SyntaxException(sprintf('Unclosed `{%s}` block -- expected a matching `{%s}`.', $open, $close), $startLine, $startColumn);
    }

    /**
     * True iff the cursor sits on a literal `{comment}` (the exact form).
     *
     * Same exact-form rule as verbatim: `{commentary}` or `{comment foo}` are
     * not comment markers and fall through to ordinary text.
     */
    private function isCommentBlockStart(): bool
    {
        if ('{' !== $this->peek() || '{' === $this->peek(1)) {
            return false;
        }

        return self::COMMENT_OPEN === $this->peekKeywordCandidate()
            && '}' === $this->peek(self::closingBraceOffset(self::COMMENT_OPEN));
    }

    /**
     * True iff the cursor sits on `{comment:` -- the inline form.
     */
    private function isInlineCommentStart(): bool
    {
        if ('{' !== $this->peek() || '{' === $this->peek(1)) {
            return false;
        }

        return self::COMMENT_OPEN === $this->peekKeywordCandidate()
            && ':' === $this->peek(self::closingBraceOffset(self::COMMENT_OPEN));
    }

    /**
     * Scan `{comment}...{endcomment}` and emit nothing.
     *
     * The interior is never tokenized, so a commented-out region may contain
     * anything at all -- unbalanced braces, half-written tags, another
     * `{verbatim}` -- which is the point: the common use is commenting out a
     * chunk of template while debugging, and that chunk is usually broken.
     *
     * The FIRST `{endcomment}` terminates. Comments do not nest, for the same
     * reason verbatim blocks do not: the scanner would have to parse the body
     * it is deliberately not parsing.
     */
    private function scanCommentBlock(): void
    {
        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;

        $this->skip(self::markerLength(self::COMMENT_OPEN));

        while (!$this->isEof()) {
            if ('{' === $this->peek()
                && self::COMMENT_CLOSE === $this->peekKeywordCandidate()
                && '}' === $this->peek(self::closingBraceOffset(self::COMMENT_CLOSE))
            ) {
                $this->skip(self::markerLength(self::COMMENT_CLOSE));
                $this->addToken(TokenType::Comment, '', $start, $startLine, $startColumn);

                return;
            }

            $this->advance();
        }

        throw new SyntaxException(sprintf('Unclosed `{%s}` block -- expected a matching `{%s}`.', self::COMMENT_OPEN, self::COMMENT_CLOSE), $startLine, $startColumn);
    }

    /**
     * Scan `{comment:...}` and emit nothing.
     *
     * !! Terminates at the FIRST `}`, because the body is deliberately never
     * parsed -- there is no string or brace tracking to tell an inner `}` from
     * the terminator. An inline comment therefore cannot contain `}`; the block
     * form has no such limit and is the answer when the note needs one.
     */
    private function scanInlineComment(): void
    {
        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;

        $this->skip(self::markerLength(self::COMMENT_OPEN));

        while (!$this->isEof()) {
            if ('}' === $this->advance()) {
                $this->addToken(TokenType::Comment, '', $start, $startLine, $startColumn);

                return;
            }
        }

        throw new SyntaxException(sprintf('Unclosed `{%s:` -- expected a closing `}`.', self::COMMENT_OPEN), $startLine, $startColumn);
    }

    /**
     * Advance the cursor by `$count` characters.
     */
    private function skip(int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->advance();
        }
    }

    /**
     * Look-ahead `[a-zA-Z]+` immediately after the `{` at the cursor.
     * Returns '' when the next char isn't a letter (e.g. `{`, `{ `,
     * `{42`, `{/`). No state change.
     */
    private function peekKeywordCandidate(): string
    {
        $candidate = '';
        $offset = 1;
        while (true) {
            $char = $this->peek($offset);
            if ('' === $char || !$this->isAlpha($char)) {
                break;
            }
            $candidate .= $char;
            ++$offset;
        }

        return $candidate;
    }

    /**
     * Scan text content (outside of tags). Owns the brace-escape and
     * literal-brace cases so the dispatch loop only has to ask "is the
     * cursor on a real tag?".
     *
     * Behaviour at each `{`:
     *   - `{{` -- escape, emit a single literal `{`
     *   - `{` + registered-keyword -> break so the dispatcher calls
     *     scanTag (already determined by isTagStart, but re-checked
     *     here defensively for the run-on case after a literal `{`)
     *   - `{` + word that resembles a keyword (1-edit / anagram) ->
     *     SyntaxException with "Did you mean ..." hint. A near-miss is
     *     committed intent to write a tag, so a silent literal would
     *     mask the typo
     *   - `{` + anything else -> literal `{`, no error (code samples,
     *     JSON, set notation, prose all survive)
     *
     * `}` outside tag mode is always literal -- the closing brace
     * carries no meaning without a preceding open-tag, so prose like
     * "the } character" never produces an error.
     */
    private function scanText(): void
    {
        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;
        $text = '';

        while (!$this->isEof()) {
            $ch = $this->peek();

            // {{ escape
            if ('{' === $ch && '{' === $this->peek(1)) {
                $text .= $this->advance();
                $this->advance();
                continue;
            }

            // }} escape
            if ('}' === $ch && '}' === $this->peek(1)) {
                $text .= $this->advance();
                $this->advance();
                continue;
            }

            if ('{' === $ch) {
                // A verbatim block ends the current text run -- hand back
                // to the dispatcher, which calls scanVerbatimBlock().
                // (Checked here too, not just in tokenize(), because a
                // text run can swallow right up to a marker mid-stream.)
                if ($this->isVerbatimBlockStart()) {
                    break;
                }
                // A comment ends the text run for the same reason, and it has
                // to be checked HERE as well as in tokenize(): a text run
                // swallows characters until something breaks it, so a marker
                // that is not at the start of the run is only ever seen from
                // inside this loop. Without this the feature works at position
                // 0 and nowhere else -- which is exactly how it first shipped.
                if ($this->isCommentBlockStart() || $this->isInlineCommentStart()) {
                    break;
                }
                // And an asset block, for the third time and the same reason.
                // Omitting this is not a partial failure: `{css}` at the top of
                // a file is found by tokenize() and a `{js}` four lines below
                // it is swallowed into the text run and rendered to the page as
                // its own source. Measured, not reasoned about -- that is
                // exactly what the first version of this did.
                if (null !== $this->peekAssetBlockStart()) {
                    break;
                }
                $candidate = $this->peekKeywordCandidate();
                if ('' !== $candidate && KeywordRegistry::isKeyword($candidate)) {
                    break;
                }
                if ('' !== $candidate) {
                    // A renamed keyword is refused where it used to be
                    // accepted, and nowhere else: the `}` must sit at the
                    // same offset the old marker required, so `{raw x}`
                    // and `{rawish}` stay literal text.
                    $removed = KeywordRegistry::findRemoved($candidate);
                    if (null !== $removed && '}' === $this->peek(self::closingBraceOffset($candidate))) {
                        throw RemovedKeywordException::forKeyword($candidate, $removed, $this->line, $this->column);
                    }
                    $hint = KeywordRegistry::findResemblance($candidate);
                    if (null !== $hint) {
                        throw new SyntaxException(sprintf('Unknown DTMPL keyword `%s`. Did you mean `%s`?', $candidate, $hint), $this->line, $this->column);
                    }
                }
                // Far from any keyword -- `{` is literal text.
                $text .= $this->advance();
                continue;
            }

            // Standalone `}` -- literal, never error.
            $text .= $this->advance();
        }

        if ('' !== $text) {
            $this->tokens[] = new Token(TokenType::Text, $text, $start, $startLine, $startColumn);
        }
    }

    /**
     * Scan a template tag: {var:name filter1 filter2}.
     *
     * Strict-whitespace rule (F.lex-strict): no whitespace between
     * `{`-keyword, keyword-`:` and `:`-firstArg. The keyword separators
     * must follow each other directly so `{var :name}` and `{var: x}`
     * raise a clear error instead of silently parsing. After the first
     * argument identifier whitespace is fine -- filter chains and arg
     * lists rely on it (`{var:name uppercase trim}`).
     */
    private function scanTag(): void
    {
        // Opening brace
        $this->addToken(TokenType::OpenBrace, $this->advance());

        // No whitespace between `{` and the keyword. Reached only via
        // `isTagStart()` so the next char is guaranteed to be a letter
        // -- kept as a defensive assert in case of refactor drift.
        if ($this->isWhitespace($this->peek())) {
            throw new SyntaxException('Unexpected whitespace after `{`', $this->line, $this->column);
        }

        $identifier = $this->scanIdentifier();
        if (isset(self::KEYWORDS[$identifier])) {
            $this->tokens[count($this->tokens) - 1] = new Token(
                self::KEYWORDS[$identifier],
                $identifier,
                $this->tokens[count($this->tokens) - 1]->position,
                $this->tokens[count($this->tokens) - 1]->line,
                $this->tokens[count($this->tokens) - 1]->column,
            );
        }

        // No whitespace between keyword and its `:` separator. Trailing
        // whitespace before `}` (e.g. `{endif }`) is fine -- only the
        // keyword/`:` adjacency is enforced. Peek through any spaces;
        // if they lead to `:`, that's the offending separation.
        if ($this->isWhitespace($this->peek())) {
            $offset = 0;
            while (true) {
                $next = $this->peek($offset);
                if ('' === $next || !$this->isWhitespace($next)) {
                    break;
                }
                ++$offset;
            }
            if (':' === $this->peek($offset)) {
                throw new SyntaxException(sprintf('Unexpected whitespace between keyword `%s` and `:`', $identifier), $this->line, $this->column);
            }
        }

        // Optional `:` separator + strict no-whitespace before the
        // first argument.
        if (':' === $this->peek()) {
            $this->addToken(TokenType::Colon, $this->advance());
            if ($this->isWhitespace($this->peek())) {
                throw new SyntaxException('Unexpected whitespace after `:`', $this->line, $this->column);
            }
        }

        // Scan tag contents until closing brace
        $depth = 1;
        while (!$this->isEof() && $depth > 0) {
            $this->skipWhitespace();

            $char = $this->peek();

            if ('{' === $char) {
                $this->addToken(TokenType::OpenBrace, $this->advance());
                ++$depth;
            } elseif ('}' === $char) {
                --$depth;
                $this->addToken(TokenType::CloseBrace, $this->advance());
            } elseif (':' === $char) {
                $this->addToken(TokenType::Colon, $this->advance());
            } elseif ('[' === $char) {
                $this->addToken(TokenType::OpenBracket, $this->advance());
            } elseif (']' === $char) {
                $this->addToken(TokenType::CloseBracket, $this->advance());
            } elseif ('|' === $char) {
                $this->addToken(TokenType::Pipe, $this->advance());
            } elseif (',' === $char) {
                $this->addToken(TokenType::Comma, $this->advance());
            } elseif ('.' === $char && '.' === $this->peek(1) && '.' === $this->peek(2)) {
                // Reserved so it can mean something later without changing a template that parses today.
                throw new SyntaxException('`...` is reserved and not supported: a filter takes the piped value once, marked with `?`, or first when nothing is marked.', $this->line, $this->column);
            } elseif ('.' === $char) {
                $this->addToken(TokenType::Dot, $this->advance());
            } elseif ('?' === $char) {
                // Tag mode only: in text and inside a backtick string `?` stays what it is. The parser accepts it in a
                // filter's argument list and nowhere else.
                $this->addToken(TokenType::Placeholder, $this->advance());
            } elseif ('!' === $char) {
                // `!` is only valid as the first char of `!=`. A bare
                // `!` is not a DTMPL operator and gets a targeted error.
                if ('=' !== $this->peek(1)) {
                    throw new SyntaxException('Unexpected `!` -- expected `!=` (use `!=` for not-equal comparison).', $this->line, $this->column);
                }
                $this->advance();
                $this->advance();
                $this->addToken(TokenType::Neq, '!=');
            } elseif ('>' === $char) {
                if ('=' === $this->peek(1)) {
                    $this->advance();
                    $this->advance();
                    $this->addToken(TokenType::Gte, '>=');
                } else {
                    $this->advance();
                    $this->addToken(TokenType::Gt, '>');
                }
            } elseif ('<' === $char) {
                if ('=' === $this->peek(1)) {
                    $this->advance();
                    $this->advance();
                    $this->addToken(TokenType::Lte, '<=');
                } else {
                    $this->advance();
                    $this->addToken(TokenType::Lt, '<');
                }
            } elseif ('=' === $char) {
                $this->addToken(TokenType::Equals, $this->advance());
            } elseif ('`' === $char) {
                $this->scanString();
            } elseif ($this->isDigit($char)) {
                // Widget ID segments may be UUIDs that start with a
                // digit (e.g., `019d3dbc-...`); scan as an identifier
                // so the dash-accepting path applies, otherwise fall
                // through to numeric scanning.
                if ($this->isScanningWidgetIdSegment()) {
                    $this->scanIdentifier();
                } else {
                    $this->scanNumber();
                }
            } elseif ('-' === $char && $this->isDigit($this->peek(1)) && !$this->isScanningWidgetIdSegment()) {
                // A leading `-` on a number literal. Unambiguous: DTMPL
                // has no arithmetic operators, and a general identifier
                // cannot contain `-` (only a widget id segment can, which
                // the guard above excludes). Without this branch
                // `{def:offset=-5}` and `{var:n add:-5}` died on the
                // catch-all "unexpected character" -- a negative had to
                // arrive as a backtick string or through the context.
                $this->scanNumber();
            } elseif ($this->isAlpha($char) || '_' === $char || '@' === $char) {
                // `@` opens an entity-alias identifier (a later extension). Lives in tag mode only; `scanText` continues
                // to treat `@` as literal so email addresses and prose
                // outside braces are unaffected.
                $this->scanIdentifier();
            } else {
                throw new SyntaxException("Unexpected character '$char' at position $this->position", $this->line, $this->column);
            }
        }

        if ($depth > 0) {
            throw new SyntaxException('Unclosed tag: missing closing brace', $this->line, $this->column);
        }
    }

    /**
     * Scan identifier (variable name, function name, etc.).
     *
     * Widget ID segments accept dashes to support UUID-form IDs
     * (e.g., `{widget:media:019d3dbc-45e8-7e01-aaad-8aa3db96e95c}`);
     * see MediaWidgetRenderer docblock. Dashes are accepted ONLY when
     * the just-emitted token chain shows we are positioned at a
     * `widget:ns[:id[:...]]` segment -- never for general identifiers,
     * so subtraction expressions and similar are unaffected.
     */
    private function scanIdentifier(): string
    {
        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;
        $identifier = '';
        $allowDashes = $this->isScanningWidgetIdSegment();

        // `@` is valid as the FIRST character only -- entity-alias
        // identifiers can't carry an `@` mid-token, and `@@foo` is a
        // typo we want to surface rather than accept. Consume the
        // leading `@` here (if present), then validate the *next* char
        // immediately so we don't re-peek the same position later
        // (PHPStan would infer that the second peek must yield `@`
        // because the first one did, even though `advance()` mutated
        // state -- restructuring avoids the false positive without
        // touching `peek()`'s purity contract).
        $hadAtPrefix = '@' === $this->peek();
        if ($hadAtPrefix) {
            $identifier .= $this->advance();
            // Validate the char that follows the consumed `@` once.
            // PHPStan models `peek()` as a pure function and so infers
            // that subsequent peeks must return `'@'` because the first
            // one did; in reality `advance()` moved the cursor. Reading
            // the source string directly bypasses that inference
            // without marking `peek()` impure platform-wide.
            $nextChar = $this->position < $this->length
                ? $this->chars[$this->position - $this->first] ?? $this->read($this->position)
                : '';
            if ('@' === $nextChar) {
                throw new SyntaxException('Unexpected `@` -- entity-alias prefix must appear once at the start of an identifier.', $this->line, $this->column);
            }
            if ('' === $nextChar || (!$this->isAlphaNumeric($nextChar) && '_' !== $nextChar)) {
                throw new SyntaxException('Empty entity-alias after `@` -- expected `@name`.', $this->line, $this->column);
            }
        }

        while (!$this->isEof() && ($this->isAlphaNumeric($this->peek()) || '_' === $this->peek() || ($allowDashes && '-' === $this->peek()))) {
            $identifier .= $this->advance();
        }

        // Check for boolean literals
        if (isset(self::BOOLEAN_LITERALS[$identifier])) {
            $this->addToken(TokenType::Boolean, $identifier, $start, $startLine, $startColumn);
        } else {
            $this->addToken(TokenType::Identifier, $identifier, $start, $startLine, $startColumn);
        }

        return $identifier;
    }

    /**
     * True when the just-emitted token chain shows the cursor sits on
     * a widget ID segment -- either the namespace right after
     * `widget:`, or any subsequent `:segment` chained from it.
     *
     * Matches both tokenizations of `widget`: the Widget keyword (at
     * tag-start) and a plain Identifier with value `widget` (inside a
     * tag body, e.g., `{var:foo=widget:ns:id}`).
     *
     * The tail must end in Colon, and walking back through alternating
     * (Identifier, Colon) pairs must land on the `widget` token. Any
     * other token (Equals, OpenBracket, etc.) breaks the chain.
     */
    private function isScanningWidgetIdSegment(): bool
    {
        $count = count($this->tokens);
        if ($count < 2) {
            return false;
        }
        // Must directly follow a `:`.
        if (!$this->tokens[$count - 1]->is(TokenType::Colon)) {
            return false;
        }
        // Walk back through (Identifier, Colon) pairs to find the
        // `widget` anchor; if found, this is a widget id segment.
        $i = $count - 2;
        while ($i >= 0) {
            $token = $this->tokens[$i];
            if ($token->is(TokenType::Widget)
                || ($token->is(TokenType::Identifier) && 'widget' === $token->value)
            ) {
                return true;
            }
            if (!$token->is(TokenType::Identifier)) {
                return false;
            }
            --$i;
            if ($i < 0 || !$this->tokens[$i]->is(TokenType::Colon)) {
                return false;
            }
            --$i;
        }

        return false;
    }

    /**
     * Scan string literal: `string content`.
     */
    private function scanString(): void
    {
        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;

        // Opening backtick
        $this->advance();

        $string = '';

        while (!$this->isEof() && '`' !== $this->peek()) {
            // Handle escape sequences
            if ('\\' === $this->peek() && '`' === $this->peek(1)) {
                $this->advance(); // Skip backslash
            }
            $string .= $this->advance(); // Add backtick
        }

        if ($this->isEof()) {
            throw new SyntaxException('Unterminated string literal', $startLine, $startColumn);
        }

        // Closing backtick
        $this->advance();

        $this->addToken(TokenType::String, $string, $start, $startLine, $startColumn);
    }

    /**
     * Scan number literal, with an optional leading `-`.
     *
     * The sign is consumed here rather than treated as an operator
     * because DTMPL has no arithmetic: a `-` in tag mode is only ever
     * part of a number (or of a widget id segment, which
     * {@see scanIdentifier()} owns). Only the FIRST character may be a
     * sign -- `5-3` still scans as one malformed number and fails at the
     * parser, exactly as `5..3` does.
     */
    private function scanNumber(): void
    {
        $start = $this->position;
        $startLine = $this->line;
        $startColumn = $this->column;
        $number = '';

        if ('-' === $this->peek()) {
            $number .= $this->advance();
        }

        while (!$this->isEof() && ($this->isDigit($this->peek()) || '.' === $this->peek())) {
            $number .= $this->advance();
        }

        $this->addToken(TokenType::Number, $number, $start, $startLine, $startColumn);
    }

    /**
     * Skip whitespace.
     */
    private function skipWhitespace(): void
    {
        while (!$this->isEof() && $this->isWhitespace($this->peek())) {
            $this->advance();
        }
    }

    /**
     * Check if the character is whitespace.
     */
    private function isWhitespace(string $char): bool
    {
        return in_array($char, [' ', "\t", "\n", "\r"], true);
    }

    /**
     * Check if the character is alphabetic.
     */
    private function isAlpha(string $char): bool
    {
        return ($char >= 'a' && $char <= 'z') || ($char >= 'A' && $char <= 'Z');
    }

    /**
     * Check if character is a digit.
     */
    private function isDigit(string $char): bool
    {
        return $char >= '0' && $char <= '9';
    }

    /**
     * Check if character is alphanumeric.
     */
    private function isAlphaNumeric(string $char): bool
    {
        return $this->isAlpha($char) || $this->isDigit($char);
    }

    /** Splits the block a position lies in, and returns the character there. */
    private function read(int $position): string
    {
        $block = intdiv($position, self::BLOCK);
        $this->chars = mb_str_split($this->blocks[$block], 1, $this->encoding);
        $this->first = $block * self::BLOCK;

        return $this->chars[$position - $this->first];
    }

    /**
     * Peek at the character at the offset.
     */
    private function peek(int $offset = 0): string
    {
        $pos = $this->position + $offset;
        if ($pos >= $this->length) {
            return '';
        }

        return $this->chars[$pos - $this->first] ?? $this->read($pos);
    }

    /**
     * Advance position and return current character.
     */
    private function advance(): string
    {
        if ($this->isEof()) {
            return '';
        }

        $char = $this->chars[$this->position - $this->first] ?? $this->read($this->position);
        ++$this->position;

        if ("\n" === $char) {
            ++$this->line;
            $this->column = 1;
        } else {
            ++$this->column;
        }

        return $char;
    }

    /**
     * Check if at the end of the source.
     */
    private function isEof(): bool
    {
        return $this->position >= $this->length;
    }

    /**
     * Add a token to the list.
     */
    private function addToken(
        TokenType $type,
        string $value,
        ?int $position = null,
        ?int $line = null,
        ?int $column = null,
    ): void {
        $this->tokens[] = new Token(
            $type,
            $value,
            $position ?? $this->position,
            $line ?? $this->line,
            $column ?? $this->column,
        );
    }
}
