# Static Pages

Static pages are managed in the backend under the Pages area and stored as content files in the active theme.

## Displaying a Static Page

Include the [Static Page component](./component-static-page.md) in a layout. The layout can then be selected when editing a static page. It is recommended to render the page contents using `{% page %}` rather than the component's default partial, to match how CMS pages are rendered.

## Linking to Static Pages

When a static page is first created it is assigned a file name based on the URL. For example, a page with the URL **/chairs** creates a content file called **static-pages/chairs.htm** in the theme. This file does not change even if the URL is changed at a later time.

To create a link to a static page, use the `|staticPage` filter:

```twig
<a href="{{ 'chairs'|staticPage }}">Go to Chairs</a>
```

This filter translates to PHP code as:

```php
echo \RainLab\Pages\Classes\Page::url('chairs');
```

If you want to link to the static page by its URL, simply use the `|app` filter:

```twig
<a href="{{ '/chairs'|app }}">Go to Chairs</a>
```

Linking to the current page, if the component name is `staticPage`:

```twig
{{ staticPage.page.baseFileName|staticPage }}
```

## Custom Page Form Fields

Plugins can add their own fields to the static page editor with the `backend.form.extendFields` event. The values are stored in the page view bag, so the field names use the `viewBag[...]` format.

```php
Event::listen('backend.form.extendFields', function ($widget) {
    if (
        !$widget->getController() instanceof \RainLab\Pages\Controllers\Index ||
        !$widget->model instanceof \RainLab\Pages\Classes\Page ||
        $widget->isNested
    ) {
        return;
    }

    $widget->addTabFields([
        'viewBag[revision_at]' => [
            'tab' => 'Revision',
            'label' => 'Revised at',
            'type' => 'datepicker'
        ]
    ]);
});
```

Each tab name becomes a tab in the page editor, next to the content and [syntax field](./syntax-fields.md) tabs. A field that names the same tab as a syntax field is shown below it, and a field without a tab is placed in the **Fields** tab. The tabs appear after the page has been saved for the first time.

The value can then be accessed in Twig as a page variable, the same way as a syntax field.

```twig
{{ revision_at }}
```
