# Loaders

A loader turns a template name into template source. What
``{include:`partials/header.html.dtmpl`}`` resolves to depends entirely on which
loaders are installed and in what order.

## The chain

`CompositeTemplateLoader` holds the chain and asks each loader in turn. The
first one that `supports()` the path wins.

```php
interface PrioritizedLoaderInterface extends TemplateLoaderInterface
{
    public function getPriority(): int;
    public function supports(string $path, string $basePath = ''): bool;
}
```

The composite asks in the order of its list and does not sort. Under Symfony the
list is sorted for you, higher priority first: see below.
`FilesystemTemplateLoader` sits at priority `0`, so anything that should override
files on disk takes a positive number, and anything that is a last resort takes a
negative one.

When no loader has the template, the chain throws a `TemplateNotFoundException`
with its name.

`FallbackTemplateLoader` puts a loader of your choice in front of the files on
disk, for one render: `withPrimary()` returns a copy that asks that loader first,
and reads from disk what it does not have. Under Symfony it stands at the very end
of the chain, whatever its priority.

## Adding one

```php
use CoolMS\Dtmpl\Loader\PrioritizedLoaderInterface;

final class DatabaseTemplateLoader implements PrioritizedLoaderInterface
{
    public function __construct(private TemplateRepository $repository)
    {
    }

    public function getPriority(): int
    {
        return 10;   // ahead of the filesystem
    }

    public function supports(string $path, string $basePath = ''): bool
    {
        return str_starts_with($path, 'db:');
    }

    public function load(string $path, string $basePath = ''): string
    {
        return $this->repository->sourceFor(substr($path, 3));
    }

    public function resolve(string $path, string $basePath = ''): string
    {
        return $path;   // one fixed name for each template
    }
}
```

`resolve()` gives the name under which the engine knows the template. It finds a
template that includes itself by that name.

Under Symfony the bundle tags every `TemplateLoaderInterface` implementation
`dtmpl.template_loader` automatically, and a compiler pass sorts the chain by the
priority **in the tag**. It does not call `getPriority()`: a tag without a number
counts as `0`. So give the number in your own bundle's `build()`:

```php
$container->registerForAutoconfiguration(DatabaseTemplateLoader::class)
    ->addTag('dtmpl.template_loader', ['priority' => 10]);
```

Without Symfony, construct the composite yourself, the first to be asked first:

```php
$loader = new CompositeTemplateLoader([
    new DatabaseTemplateLoader($repository),
    new FilesystemTemplateLoader('/path/to/templates'),
]);

$engine = new DtmplEngine(loader: $loader);
```

## `supports()` is the whole contract

A loader that returns `true` too eagerly silently shadows every loader behind
it, and the failure looks like "my template changes aren't showing up" rather
than like an error. Make `supports()` as narrow as the loader actually is -- a
prefix, an extension, a known directory -- and never `return true`.

## Relative includes

The composite looks for a name twice. First every loader looks from its own root,
so `partials/header.html.dtmpl` is the same file wherever it is included. Only when
no loader has it there, they look beside the template that does the including, and
`$basePath` is the path of that template. So a name that stands in both places
means the one at the root.

A loader that ignores `$basePath` works for names from the root and fails for
`../sibling.html.dtmpl`. A `FilesystemTemplateLoader` used alone, without the
composite, looks only beside the including template.
