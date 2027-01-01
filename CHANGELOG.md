# Changelog

All notable changes to `coolms/dtmpl` are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Versioning is described in the [CoolMS contributing guide](https://github.com/coolms/.github/blob/develop/CONTRIBUTING.md)
-- read it before assuming what a major number means here.

!! Entries dated before 2026-09-01 were **reconstructed** from tags and commit
history when this file was created. Every entry after that is written in the
same commit as the change it describes.

## Unreleased

### Fixed

- **A link between the pages of the reference names the page it leads to**, in place of a file such as `filters.md`.
- **The language reference says what the engine does.** Two statements were wrong: a tag between two `{verbatim}` blocks
  does run, and a fill with no matching slot is named in a comment of the page when the engine is created with
  `debug: true`. The parts around them are shorter and in plain words, and the file is plain ASCII.
- **The README and the pages on the language, filters, loaders and widgets hold for the engine.** Every sentence was
  tried. The first example of the README printed the name of a file; the `href` filter was missing from the list, and
  the page said there is none; an include needs the whole name of its file; a loader's place comes from its tag, not
  from `getPriority()`, and the example loader lacked `resolve()`; the example widget returned a `WidgetResult`, which
  cannot be made that way, instead of a `WidgetView`. Two tests keep the list of filters and the names of includes right.
- **A long source no longer takes some sixty bytes of memory for each of its characters.** The lexer split the whole
  source into an array of characters; it now splits blocks of 4096 as it reads them. A source of 9.3 million characters
  (a document with a photo in it) needs 27 MB at its peak instead of 550, and takes 2.0 seconds instead of 1.9.
  Tokens, positions, lines and columns are the same.

## 2.3.0-alpha8 - 2026-11-27

### Added

- **An opt-in collector of printed variables with no value**: `DtmplEngine::withMissingValues(MissingValues $c)`
  returns an engine whose renders record, in `$c`, every `{var:}` printed with no value (null, an empty or blank
  string, an empty list) and no default of its own -- where it is actually printed: in the branch taken, in each
  loop item (with the loop's path, index and key), inside an include (with the included template's path).
  **Off by default:** an engine not given a collector behaves exactly as before, and the output is the same with
  or without one. For a host that refuses output with a hole in it (a generated document), not for one that
  prints what it can (a page).

## 2.3.0-alpha7 - 2026-11-21

### Changed

- `capitalize` and `title` change the first letter in any script: `{var:w capitalize}` gives "Українська" for
  "українська". They were `ucfirst` and `ucwords`, which change ASCII letters only. `capitalize` leaves the rest as
  written; `title` capitalises each word's first letter and also leaves the rest as written (`USA today` gives
  `USA Today`, as before), so what an existing template renders in ASCII does not change.

- **A comment or a `{css}` / `{js}` asset block alone on its line takes the line with it**, as a `{def:}` line
  does: its indentation and newline are no longer printed. A block over several lines, alone on its lines,
  collapses from its opening tag to its closing tag; consecutive such lines all collapse. Written mid-line or
  after other content on its line, it leaves the line as authored. A template that relied on the blank line a
  comment used to leave prints one line fewer. The lexer now emits a `COMMENT` token (no value) where a comment
  was, and the parser a `SilentNode` for a comment or an asset block; the AST cache version moves to 5, so
  cached trees from earlier versions are rebuilt.

### Fixed

- **A comment no longer changes how the lines around it collapse.** Comments and asset blocks are taken out
  before any other trimming: the text on either side of one is joined, and its own line goes with it when nothing
  else is written there. `{def:}` and the blocks then see the text as if no comment had been written. Before, a
  chain of `{if:}` lines with notes between them, as a block dispatch is written, printed one indented blank line
  per note, and a comment beside an `{endif}` on the same line left a blank line.

## 2.3.0-alpha6 - 2026-11-02

### Added

- **`pluck:key`**, a built-in collection filter: the field `key` of every element, as `array_column` does.
  Each element is read the way `{var:}` reads a segment -- an array by its key, an object by its property or
  getter, a secret never -- through one shared reader (`SegmentReader`), so the two cannot disagree; an element
  without the field is left out. ``{var:ancestors reverse pluck:`title` join:` — `}`` is a breadcrumb in one
  expression. Being built in, it is available to a confined renderer as the other built-ins are.

## 2.3.0-alpha5 - 2026-10-28

### Fixed

- **2.3.0-alpha4 broke every cached template on upgrade.** `FilterNode` gained
  `$placeholder` without a new `AST_VERSION`, so ASTs cached by an earlier
  version were read back without it, and rendering failed with "typed property
  CoolMS\Dtmpl\AST\FilterNode::$placeholder must not be accessed before
  initialization". `AST_VERSION` is now `4`: entries cached by earlier
  versions are no longer read. A host that upgraded to 2.3.0-alpha4 with a
  persistent cache must clear the entries keyed `dtmpl_3_` (or the whole pool)
  until it takes this release.
- A test now records the shape of every AST node for each `AST_VERSION`: a
  node that changes shape without a new version fails the suite.
- The persistent cache key also carries the installed release (version and
  commit, read through Composer's runtime API when it is there), so a cached
  AST is never read back by a different build of this package, even when
  `AST_VERSION` was not bumped.

## 2.3.0-alpha4 - 2026-10-27

### Added

- `?` marks the argument that receives the piped value, aligned with PHP 8.6
  Partial Function Application syntax: `{var:text php.str_replace:`a`,`b`,?}`
  calls `str_replace('a', 'b', $text)`. Without `?` the value stays the first
  argument, as before. One `?` per filter; a second one is a syntax error.
  Outside a filter's argument list `?` is refused in a tag and is plain text
  everywhere else. `...` is reserved. Additive: `?` was a lexer error inside a
  tag, and `_` is unchanged (an ordinary identifier, not a placeholder).

### Security

The same fix ships alone as 2.2.1 on the 2.2 line. Affected: every release before
these two (1.0.0 to 2.2.0, and 2.3.0-alpha1 to 2.3.0-alpha3).

- `FilesystemTemplateLoader` reads only inside its base path. An existing file
  is served only when its canonical path (`..` and symlinks resolved) lies
  inside the canonical base path; an absolute path, a `../` climb or a symlink
  that lands outside is not found. It used to take an absolute path as-is and
  join a relative one with no check, so an include in a template somebody wrote
  could read any file the process could.
- A path holding a NUL byte is not found, never an error: `realpath()` throws
  `ValueError` on one (PHP 8.5).
- `load()` reads only a canonical path that is a file inside the base path, at
  the moment it reads, never a path it was handed back unchecked.

## 2.3.0-alpha3 - 2026-10-22

### Added: `{content}`, where a frame draws the page

`{content}` includes the template the host names under the render-data key
`__content` (`ContentNode::CONTEXT_KEY`), exactly as `{include:}` would. A
frame (the chrome around a page) can then draw any kind of page without
knowing which kind it is. With no template named it throws rather than
rendering an empty middle; it takes no argument. `DtmplEngine::gatherAssets()`
takes an optional third argument, the content template, so its `{css}` /
`{js}` declarations are gathered with the frame's. `content` is a new tag
keyword only at the start of a tag: `{var:content.body}` is unchanged.

## 2.3.0-alpha2 - 2026-10-09

### Added: a wrapper can read only what a read guard allows

`EntityWrapperFactory::wrap(object $entity, ?Closure $fieldsFor = null)` takes
an optional read guard, `$fieldsFor(object): ?list<string>`: the fields a
template may read of a record, or null when it may read none of it. With one:

- `wrap()` answers null when the guard refuses the record itself, so a refused
  record reads as an absent one;
- the wrapper reads only the allowed fields, under any spelling of their name
  (`first_name`, `firstName`, `getFirstName`); any other field reads as absent;
- it hands out no object of its own. A related record, or one in an array or a
  collection, is asked of the same guard and comes back wrapped, or absent when
  the guard refuses it -- left out of a collection -- so a template's next step
  on it is limited too, however deep the path. Dates, enums and Symfony uids
  are values and come back as they are;
- it prints as the empty string: an entity's string form is not one of its
  fields.

Without a guard, `wrap()` and the wrapper behave as before.
`EntityWrapper::guarded()` builds the same thing directly, and
`ObjectReadPolicy::namesReadBy()` names the fields a path segment may read.

### Changed: printing a value and the `json` filter never dump an object

`Output::stringify()` and the `json` filter take arrays and scalars only. An
object becomes its date text, its enum value (or its name), its string form, or
nothing -- never a JSON dump of its public properties, which read around every
limit on what a template may read of it. In an array, such an object becomes
null. A template that printed an object without a string form, or passed one
to `json`, now gets the empty string or null there; read the fields it needs
instead. `Output::plain()` is the conversion both use.

Taking away output that used to print is a removal, which `CONTRIBUTING.md`
counts as a break: ordinarily it would arrive as a deprecation and wait for a
planned major. It ships in this minor, with no deprecation first, because it is
a security fix: the dump read around the limits that 2.3.0-alpha1 and the read
guard above put on a template.

### Added: a variable can be marked as filled by the caller

`ContextSchemaVariable::$callerFillable` is the author's mark that whoever asks
for a render may supply the variable's value. It is off unless an author
switches it on. A template's text says what the template reads, never who may
fill it, so nothing the validator extracts is marked, and a host that takes
values from a caller can refuse every path not in
`ContextSchema::callerFillablePaths()`.

The mark is persisted only when it is on (`"callerFillable": true`), and only a
JSON `true` reads back as one. A `"true"` or a `1` stays unmarked, because this
mark grants something.

A host re-extracts the schema after every edit of the template's text, and that
would unmark every variable. `ContextSchema::withCallerFillableCarriedFrom()`
carries the marks over from the schema being replaced, for each path that still
exists.

An entity reference (a variable that names an `entityType`) is never marked,
however it is built: from a stored schema that marks it, constructed marked, or
marked afterwards. A reference is a read of a record, which the host checks
against the caller's access, and never a value the caller types in, so a path
that has become a reference loses its mark across a re-extraction as well.

### Fixed: `develop` is aliased as 2.3.x-dev

The branch alias in `composer.json` still named `develop` 2.2.x-dev after
2.3.0-alpha1. It now reads 2.3.x-dev, so a project that requires `2.3.x-dev`
gets `develop`, and one that requires `2.2.x-dev` no longer does.

## 2.3.0-alpha1 - 2026-10-08

### Changed: a template reads an object's fields, not its secrets, and does not call its methods

A path segment that reaches an object was handed to `PropertyAccessor`, which
reads a public property, a `get`/`is`/`has`/`can` getter, a magic `__get` or an
`ArrayAccess` index -- and also CALLS a public method whose name is the segment
itself. Two things followed from that, and both are now refused.

- A field whose name says it holds a secret -- a password, a token, a
  credential, a recovery code, a secret of any kind -- is refused, and the name
  is judged after the getter prefix is stripped. `password` and `getPassword`
  are therefore the same refusal: making the property private and keeping a
  getter for the framework that needs it does not reopen the field to a
  template.
- A segment that is a bare method call rather than a property or a getter is
  refused outright. Such a method may change state -- an entity's
  `reactivate()`, `uninstall()`, `hide()`, `end()` -- and a template is read, so
  a reader of one should not have to know which of its paths act.

Both refusals judge the name `PropertyAccessor` will go looking for, not the one
written: it camelizes a segment before it tries a method, and PHP matches a
method name without regard to case. Judging the written segment would have left
every refusal walkable by writing the same name another way -- `re_activate`
reaching `reactivate()`, `hashed_code` reaching `hashedCode()`.

A method refuses the segment even where a public property of the same name
shadows it: `PropertyAccessor` tries methods before properties, so on an object
carrying both, reading the field was never what happened -- the method ran and
its value came back.

The `filter_by` filter asks the same policy. It reads a field off an object
itself rather than through a context path, so without that it was an equality
test against a secret, one guess per render, around both refusals; it also now
reads a public property only, where before a private one of the same name
raised.

A refusal reads as a miss: the segment resolves to null, exactly as an absent
property already does, so a template cannot learn from the answer whether the
field is there. Arrays are untouched -- an array holds what a renderer put in
it, and holds no methods. The rule is one class, `Runtime\ObjectReadPolicy`, and
it is asked in both places an object is read: `Runtime\Context` for an object a
renderer put in a context, and `Runtime\EntityWrapper` for one handed to a
widget's caller. Neither depends on the other being the only way in.

A template that used such a field or called such a method renders an empty
value where it used to render one. The names are matched, not the values,
because a template engine cannot know an application's entities; an application
that holds a secret in a field whose name does not say so marks it, and the
layer that can see the marker refuses it as well.

Taking away a read that used to work is a removal, which `CONTRIBUTING.md`
counts as a break: ordinarily it would arrive as a deprecation and wait for a
planned major. It ships in this minor, with no deprecation first, because it is
a security fix.

### Added

- Declares `support` -- `issues` and `source` -- so a page imported from this
  package, and the catalogue, know where a correction is filed. Packagist filled
  the gap from GitHub when the manifest was silent; the declared field is the
  one that holds on any registry.

### Fixed: the lexer no longer re-walks the source for every character it reads

`Lexer::peek()` and `Lexer::advance()` called `mb_substr($source, $n, 1)` once
per character. That call is O(n) -- it counts characters from the start of the
string to find the nth -- so tokenizing was O(n^2) in the length of the
template. Short templates hid it completely; long ones did not.

What a caller notices is render time, and only on long templates. Measured on
the documentation site that surfaced this, a 100KB page:

| | cold render |
| --- | --- |
| before | 29.0s |
| after | 0.56s |

At 6KB larger, the same page crossed PHP's default 60-second limit and died
with `Maximum execution time exceeded` pointing at the `mb_substr` in `peek()`
-- so on a long enough template this was a failure, not only a slow path.

The source is now split into characters once and indexed. No public signature
changed and no behaviour changed: the package's 569 tests and 899 assertions
pass unaltered. The private `$source` property is gone with the last read of
it, since a field kept only to be assigned is a wrong turn for the next reader.

## 2.2.0 - 2026-09-15

The first version on this line cut under the branch rule: `develop` was
promoted into `main` and the tag taken from there. Consumers that pinned the
engine to its development branch while this class was unreleased can drop
the pin: `^2.2` resolves to a tag now.

Additive: nothing was removed and no public signature changed. The number goes
up a minor for a new class and a new port, and `dev-develop` is aliased to the
line it is now on.

### Added: a validator that says what a template reads

**`Validation\DtmplSyntaxValidator` lexes, parses and walks a template into
the `ContextSchema` this package already owns.** `DtmplEngine::validate()`
answers whether a template compiles; this answers what it reads: every
variable, constant, loop and conditional, with loop scope and filters,
deduplicated. A syntax error surfaces as `TemplateValidationException` with the
`SyntaxException` chained, so a caller can show line and column. Empty input is
an empty schema, not an error. The injected `Parser` is shared on purpose:
`parse()` resets its cursor on entry.

The `@alias` prefix on a variable path is resolved through a new port,
**`Validation\AliasResolverInterface`** (`resolve()` and `knownAliases()`), and
the answer is stamped onto the entry as `entityType`. The engine declares the
question only; a host wires the answer, and `coolms/entity-bundle` does so from
its entity alias registry. Without a resolver every alias is unknown and the
refusal says the dictionary is empty. **`Validation\ArrayAliasResolver`** is the
fixed-map implementation, for tests and for a host with a handful of aliases.

The class and its tests came from the application that had been carrying them
since the engine was extracted, and it left behind the one thing that did not
belong here: the alias lookup, which now sits behind the port. The docblock on
`TemplateValidationException`, which named the class all along, is true.

## 2.1.0 - 2026-09-10

!! Cut from `develop`, before the branch rule existed. From 2026-09-10 the rule
is that alphas are cut from `develop` and beta and stable from `main`; this tag
predates it and stands as it is. Nothing was deleted and no tag was moved. The
next version on this line is promoted into `main` first and tagged from there.

Additive throughout: nothing was removed and no public signature changed, so
`^2.0` keeps resolving and no consumer manifest moves. The number goes up for
new template syntax, a new loader and a new filter.

### Added: an `href` filter, because `escape` answers a different question

A block field holding `javascript:alert(1)` reached the page intact through
`{var:block.ctaUrl escape}`. `escape` answers "can this break out of the
attribute"; it reads as though it answered "is this a URL the page should
navigate to". It does not, and the gap is silent, because encoded output looks
exactly like safe output.

`href` answers the second question. Control characters are stripped ANYWHERE
rather than trimmed, since a browser ignores them inside a scheme and an
interior tab or NUL makes a scheme live while a prefix check on the raw string
sees something harmless. Backslashes fold to slashes before the checks, as every
browser's URL parser folds them. Authority-relative `//host` is rejected: an
off-site link wearing a first-party spelling. A colon counts as a scheme only
when it precedes the first slash, so `docs/a:b` stays a path this filter has no
business having an opinion about.

Use it on any value that becomes an `href` or `src`.

### Added: `{css}` ... `{endcss}` and `{js}` ... `{endjs}`

A partial can now declare the stylesheet and script it needs in the same file
as the markup that needs them. The interior is scanned like `{verbatim}` --
never tokenized, because CSS is made of braces -- but it renders nothing where
it is written. The declarations are lifted into the compiled AST as metadata;
`DtmplEngine::gatherAssets()` walks a template and everything it includes,
deduplicates, and hands the host one `<style>` and one `<script>` to put in the
document head before the render starts.

The alternative it replaces was a choice between two defects: a `<style>` in
the partial ships one copy per instance, in the body, in an order nobody chose;
a separate stylesheet fixes that and breaks the pairing, so the rules and the
markup are then edited apart and drift.

Rules, all enforced at compile time: top level only (a conditional asset block
would ship regardless of its branch, so it is refused rather than quietly
meaning something else); the body cannot contain its own closing tag; empty
blocks contribute nothing. The gather is deliberately STATIC -- every
`{include:}` is followed, including ones a given render will not reach -- because
the head is written before any branch is taken.

!! `AST_VERSION` is bumped to `3`: `TemplateNode` gained a property.

### Added: `{comment}` ... `{endcomment}` and `{comment:...}`

A template had no comment syntax. `<!-- ... -->` is ordinary text to this
engine and is emitted like any other text, so there was nowhere to leave a note
the visitor does not read -- and a comment is usually exactly where an author
writes down what they did not want visible.

Removed by the lexer, so the contents reach neither `OutputMode::Html` nor
`OutputMode::Text`. `OutputMode::Text` turns *encoding* off, not the lexer.

The block form does not parse its body, which is what makes it usable for
commenting out a chunk of template while debugging. Comments do not nest --
the first `{endcomment}` terminates -- and an inline comment cannot contain
`}`, both for the same reason: the body is never read, so there is nothing
tracking braces. Only the exact forms open one, so `{commentary}`,
`{comment foo}` and `{comments}` remain ordinary text.

Additive: no existing template changes meaning unless it contained the literal
text `{comment}` or `{comment:`, which previously rendered as itself.

Also: contributor documentation (`CONTRIBUTING.md`), describing the Tuesday
release train, the deprecation window, and how this package's version number
relates to the CoolMS platform packages.

### Added: `VfsTemplateLoader`

It implements this package's `PrioritizedLoaderInterface`, takes this package's
`TemplateStorageInterface` and throws this package's `TemplateException`, naming
no type from anywhere else -- so it was this engine's adapter living in the
contracts package, and the sole reason that package imported a template engine.
It lands beside `FilesystemTemplateLoader`, which is the same shape over
different storage. Nothing published ever shipped it from its old home, so
nothing has to be migrated.

### Changed: a fill whose partial declares no such slot is now reported

**This answers the open question that stood in this section, and answers it
differently.** That note recommended a thrown exception in debug; the
implementation emits a notice.

`{fill:name}` against a partial with no `{slot:name}` was inert and silent: the
body rendered, went into the slot map and was never read, so the page came back
missing whatever the fill was for with nothing saying which end was wrong. It
cost a session on a real site -- a page filled `head`, the layout declared
`styles`, and the token set evaporated three layers from the typo.

A notice rather than an exception, because an unread fill is harmless in itself
and a template that renders is worth more than a template that is right. The
slot walk is reflective: a slot inside an `{if}` branch or a `{loop}` body still
counts as declared, since reporting it missing would send a reader hunting a typo
that is not there.

### Changed: an asset block that never reached the document head is now reported

The gather is a static walk of `{include:}` from the page root, so a template
reached any other way -- a widget names its partial at render time -- is
invisible to it, and a `{css}` block inside one was silently dropped. A notice
again, and deliberately: a menu widget catches `Throwable` and degrades to an
empty menu on every public page, so throwing would turn an unstyled menu into no
menu. The problem was the silence, not the limitation.

### Changed: a widget lookup builds one renderer, not all of them

`WidgetRegistry` could only learn a renderer's key by constructing it, so the
first widget lookup on a page constructed every registered renderer and whatever
each constructor pulls in. `registerKeyed(key, factory)` takes the key from the
caller, so `has()`, `get()` and `isExactMatch()` answer from the key alone and
build only what they matched. `registerLazy()` stays for renderers whose key is
not known at compile time; behaviour is unchanged and only the count moves.

### Also

- `CONTRIBUTING.md`, describing the release train, the deprecation window and how
  this package's version relates to the platform packages.
- The package declares its own documentation in the manifest.
- A test asserts that every imported sibling class exists in the installed tree,
  reporting every file that imports an absent one rather than stopping at the
  first, and another asserts the two keyword lists agree.
- Comments, docblocks and changelogs are ascii and no longer carry identifiers a
  reader outside this organisation cannot resolve.
- Development-only files are export-ignored, so `composer require` no longer
  downloads them.

## 2.0.0 - 2026-08-26

Two breaking changes. Both affect templates, not the PHP API.

### Output is HTML-encoded

`{var:}`, `{const:}` and `{t:}` encode what they emit, including the values
interpolated into a translation. 1.x encoded nothing.

**Migration:** add the `raw` filter to any value that is deliberately markup --
`{var:page.body raw}`. For a catalogue entry containing markup, `{t:key raw}`
emits the sentence as markup and encodes its parameters instead. A host can put
a `CoolMS\Dtmpl\Runtime\RenderedHtml` in the context to mark a value as markup
without every template remembering `raw`.

`OutputMode::Text` turns encoding off for a render that is not producing HTML --
a filename pattern, a spreadsheet cell, an OOXML run.

### `{raw}` renamed to `{verbatim}`

The verbatim block and the `raw` filter shared a word while doing unrelated
things. The block suppresses *parsing* of a region of source; the filter
suppresses *encoding* of a value. The block is renamed; the filter is unchanged.

**Migration:** `{raw}` to `{verbatim}`, `{endraw}` to `{endverbatim}`. Leave
every `raw` filter usage alone.

`{raw}` and `{endraw}` raise `RemovedKeywordException` naming the replacement,
so no template silently degrades to literal text. Template source stored outside
the repository -- document templates, spreadsheet templates, user-authored
content -- needs the same rename and fails at render time until it gets it.

### Also in 2.0

- Filter arguments are comma-separated after a single colon. A second colon was
  silently dropping every argument after it; it is now a syntax error naming the
  corrected form.
- `==`, `!==` and `> =` raise messages naming the real operator.
- An unrecognised `{loop:}` modifier is an error naming the nearest real one,
  instead of being ignored.
- Unknown filters raise `UnknownFilterException` (under `TemplateException`)
  rather than a bare SPL `InvalidArgumentException`.
- The `php.` prefix is reserved: registering a filter under it is refused.
- Negative number literals parse -- `{def:offset=-5}`, `{var:n add:-5}`.
- `{var:x default:` ... `}` reaches the `default` filter; `default=` remains the
  path fallback.
- A widget rendering nothing collapses its line, like every other construct that
  can render empty.
- The compiled-AST cache key carries a schema version, so an engine upgrade
  cannot read back a stale object graph.

## 1.0.0 - 2026-08-14

First release. The DTMPL template engine: a designer-facing template language
with a lexer, parser, AST and runtime, plus a widget seam for host-supplied
components.
