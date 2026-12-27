# Widgets

A widget is how an application offers real functionality to template authors
without letting them write PHP.

```
{widget:comments}
{widget:document:my-template-slug}
```

The engine resolves the name to a registered renderer, calls it with the current
context, and inserts what comes back.

## Writing one

```php
use CoolMS\Dtmpl\Widget\WidgetRendererInterface;
use CoolMS\Dtmpl\Widget\WidgetView;
use Stringable;

final class CommentsWidgetRenderer implements WidgetRendererInterface
{
    public string $key { get => 'comments'; }

    public function __invoke(array $context, array $params = []): ?Stringable
    {
        $comments = $this->repository->findFor($params['id'] ?? null);

        return new WidgetView('widgets/comments.html.dtmpl', [
            'items' => $comments,
            'total' => count($comments),
        ]);
    }
}
```

`$key` is the name authors type. `__invoke` receives the render context and the
tag's parameters, and returns anything `Stringable` -- or `null` to render
nothing at all, which is the honest answer when a widget has nothing to show.

Under Symfony the bundle tags every implementation automatically; there is
nothing to register.

## Returning data rather than markup

A widget can return its own HTML as a `RenderedHtml`. That puts markup inside PHP
and out of the designer's reach.

`WidgetView` is the alternative. It names a template and carries the data for it.
The engine draws the template and keeps the data with the result, so a template
can use the widget in three ways:

```
{widget:comments}                     <- draws the widget's template

{def:c=widget:comments}
{var:c.total}                         <- reads a field of the data
{loop:c}{var:item.text}{endloop}      <- goes through its `items`
```

`{def:}` gives the result a name. Without it there is nothing to read a field
from. When the data has no `items`, a loop goes through the data itself.

The template can be chosen by the host, so that a theme restyles a widget without
touching PHP. For that the renderer asks a `WidgetTemplateResolverInterface` with
its key and its own template. Under Symfony the answer comes from
`dtmpl.widget_templates` in the configuration.

## Parameters

```
{widget:document:my-slug}
{widget:comments id=`42`}
```

Each `name=value` reaches `__invoke` in `$params`: text in backticks as text, `5` as
a number, `true` as a boolean. A bare word is that word and not a variable; the
variables of the template are in `$context`.

What stands after the second colon arrives as `$params['_id']`, here `my-slug`. If a
widget is registered under the whole name `document:my-slug`, that one is called.

## Encoding

What a `WidgetView` draws **is markup** and reaches the page unencoded, and so does
a `RenderedHtml` or anything else that is `HtmlSafe`. Any other `Stringable` is a
value: its tags are encoded and the visitor sees them as text.

A widget's **data is not markup**. Reading a field is reading a value, and it is
encoded like any other:

```
{def:c=widget:comments}
{var:c}                               <- markup, emitted as-is
{var:c.total}                         <- a value, encoded
```

So a renderer that builds HTML in PHP returns a `RenderedHtml` and is responsible
for encoding what it puts into it. The better answer is usually a `WidgetView`,
where `{var:}` in the template handles encoding for you.

## Two rules worth keeping

**Return `null` when there is nothing to show.** After `{def:c=widget:comments}`,
`{if:c}` is false for `null`, so the template can leave out the markup around the
widget. Any other result counts as something, an empty one too.

**Don't query per element.** A widget runs once per occurrence, but a widget
inside a `{loop:}` runs once per iteration. Load in bulk before the loop, or the
page turns into N queries -- the same trap as a filter that touches the database.
