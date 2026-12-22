# Upgrading from 1.x

Two breaking changes, both in 2.0.

## 1. Output is encoded

**1.x did not encode anything.**
Every value your templates emit is now encoded, so a template relying on a
context value carrying markup renders that markup as text.

The fix is one word per site, and the compiler cannot find them for you,
because whether a value is markup is a fact about your data, not about the template:

```
{var:page.body raw}
```

Two things to check while upgrading:

- **Templates that emitted HTML from the context**: article bodies, rendered
  Markdown, stored snippets. Add `raw`.
- **Catalogue entries containing markup**: `{t:}` output is encoded too. Add
  `raw` to the tag, which then encodes the interpolated parameters instead.

Values that were already correct need no change. `escape` and `e` still work and
no longer double-encode, so an existing `{var:x escape}` is safe to leave alone.

Hosts that hand templates trusted HTML from PHP should wrap it rather than
teaching every template `raw`:

<!-- doctest:skip -->
```php
use CoolMS\Dtmpl\Runtime\RenderedHtml;

$engine->render($template, ['banner' => new RenderedHtml($trustedHtml)]);
```

## 2. `{raw}` is now `{verbatim}`

The verbatim block and the `raw` filter used to share a word while doing
unrelated things: one suppresses *parsing* of a region of source, the other
suppresses *encoding* of a value. The block is renamed; the filter is not.

```
{verbatim}<script>if (a < b) { go({ready: true}); }</script>{endverbatim}
```

`{raw}` and `{endraw}` no longer render. They raise a syntax error naming the
replacement, so nothing degrades into literal text:

<!-- doctest:skip -->
```
`{raw}` was renamed to `{verbatim}` in DTMPL 2.0. Use `{verbatim}` ...
`{endverbatim}`. The `raw` *filter* is unrelated and unchanged.
```

**Every `raw` filter usage stays exactly as it is**: `{var:x raw}` and
`{t:key raw}` are untouched by this change.

Template source is not only in your theme directory. Document templates,
spreadsheet templates and anything a user authored live as content, and the
engine cannot rewrite those for you; the error above is what you get, at
render time, for each one you miss.
