<?php namespace RainLab\Pages\Classes\EditorExtension;

use Event;
use SystemException;
use Cms\Classes\Theme;
use RainLab\Pages\Classes\Menu;
use RainLab\Pages\Classes\EditorExtension;

/**
 * HasMenuCrud provides the open/save/delete command handlers for menus.
 */
trait HasMenuCrud
{
    /**
     * command_onOpenMenu loads a menu for editing.
     */
    protected function openMenuDocument($controller)
    {
        $documentData = post('documentData');
        $code = $this->getRequestMenuCode($documentData);

        $menu = Menu::load($this->getMenuTheme(), $code . '.yaml');
        if (!$menu) {
            throw new SystemException(sprintf('The menu %s was not found.', $code));
        }

        return [
            'document' => $this->menuToDocumentArray($menu),
            'metadata' => $this->menuMetadata($menu)
        ];
    }

    /**
     * command_onSaveMenu creates or updates a menu.
     */
    protected function saveMenuDocument($controller)
    {
        $documentData = (array) post('documentData');
        $metadata = (array) post('documentMetadata');
        $forceSave = (bool) post('documentForceSave');

        $theme = $this->getMenuTheme();
        $code = trim((string) array_get($metadata, 'path'));
        $code = preg_replace('/\.yaml$/', '', $code);

        $menu = strlen($code)
            ? Menu::load($theme, $code . '.yaml')
            : Menu::inTheme($theme);

        if (!$menu) {
            throw new SystemException(sprintf('The menu %s was not found.', $code));
        }

        if (
            strlen($code) &&
            !$forceSave &&
            $menu->mtime &&
            array_get($metadata, 'mtime') != $menu->mtime
        ) {
            return ['mtimeMismatch' => true];
        }

        $settings = (array) array_get($documentData, 'settings', []);
        $items = array_get($documentData, 'items', []);
        $items = is_array($items) ? $items : [];

        // With a non-primary-locale site selected, posted title/url values are
        // stored as per-item locale translations and the base values are kept.
        if (strlen($code) && ($locale = $this->getEditLocale())) {
            $items = $this->localizeItemData($items, $locale);
        }

        $items = $this->normalizeItems($items);

        $menu->fill([
            'name' => (string) array_get($settings, 'name'),
            // The code is a root document property (edited in the header)
            'code' => (string) (array_get($documentData, 'code') ?: array_get($settings, 'code', $code)),
            'itemData' => $items
        ]);

        $menu->save();

        Event::fire('cms.template.save', [$controller, $menu, 'menu']);

        return [
            'metadata' => $this->menuMetadata($menu)
        ];
    }

    /**
     * command_onDeleteMenu removes a menu.
     */
    protected function deleteMenuDocument($controller)
    {
        $metadata = (array) post('documentMetadata');
        $code = preg_replace('/\.yaml$/', '', trim((string) array_get($metadata, 'path')));

        $menu = Menu::load($this->getMenuTheme(), $code . '.yaml');
        if ($menu) {
            $menu->delete();
            Event::fire('cms.template.delete', [$controller, $menu]);
        }
    }

    /**
     * menuToDocumentArray flattens a menu into the client document shape.
     */
    protected function menuToDocumentArray(Menu $menu): array
    {
        $items = $this->itemsToArray($menu->items);

        // When the backend site picker selects a non-primary locale, show that
        // locale's item translations (viewBag.locale.{locale}.{field}).
        if ($locale = $this->getEditLocale()) {
            $items = $this->applyItemsEditLocale($items, $locale);
        }

        return [
            'name' => $menu->name,
            'code' => $menu->getBaseFileName(),
            'items' => $items,
            'settings' => [
                'name' => $menu->name,
                'code' => $menu->getBaseFileName()
            ]
        ];
    }

    /**
     * applyItemsEditLocale replaces item fields with their translated values for
     * display in the editor (viewBag.locale.{locale}.{field}).
     */
    protected function applyItemsEditLocale(array $items, string $locale): array
    {
        foreach ($items as &$item) {
            $localeFields = (array) array_get($item, 'viewBag.locale.'.$locale, []);

            // Base values travel with the item so the save restores them wherever it moves.
            $item['_base'] = [
                'title' => (string) array_get($item, 'title'),
                'url' => (string) array_get($item, 'url'),
                'isHidden' => array_get($item, 'viewBag.isHidden') ?: '0'
            ];

            foreach (['title', 'url'] as $fieldName) {
                $value = array_get($localeFields, $fieldName);
                if ($value !== null && $value !== '' && array_key_exists($fieldName, $item)) {
                    $item[$fieldName] = $value;
                }
            }

            // The hidden flag can be toggled per locale
            $hidden = array_get($localeFields, 'isHidden');
            if ($hidden !== null && $hidden !== '') {
                array_set($item, 'viewBag.isHidden', $hidden);
            }

            if (!empty($item['items']) && is_array($item['items'])) {
                $item['items'] = $this->applyItemsEditLocale($item['items'], $locale);
            }
        }

        return $items;
    }

    /**
     * localizeItemData stores the posted title/url values and the hidden flag as
     * locale overrides and restores the base values carried by each item. The
     * url is only translated for url-type items. Values matching the base are
     * not stored, following the Translatable convention: no override means the
     * item inherits the base value, so base edits keep propagating.
     */
    protected function localizeItemData(array $postedItems, string $locale): array
    {
        foreach ($postedItems as &$item) {
            $original = array_get($item, '_base');
            $localeData = (array) array_get($item, 'viewBag.locale', []);

            foreach (['title', 'url'] as $fieldName) {
                // Restore the base value; for items new to this locale session the
                // posted value becomes the base value too.
                if (!is_array($original)) {
                    continue;
                }

                $value = (string) array_get($item, $fieldName);
                $originalValue = (string) array_get($original, $fieldName);
                array_set($item, $fieldName, $originalValue);

                if (strlen($value) && $value !== $originalValue) {
                    $localeData[$locale][$fieldName] = $value;
                }
                else {
                    unset($localeData[$locale][$fieldName]);
                }
            }

            // The hidden flag is only stored when it differs from the base value
            // so unchanged items keep inheriting the base state.
            $hidden = array_get($item, 'viewBag.isHidden');
            if ($hidden !== null) {
                $originalHidden = array_get((array) $original, 'isHidden') ?: '0';
                array_set($item, 'viewBag.isHidden', $originalHidden);

                if ((bool) $hidden !== (bool) $originalHidden) {
                    $localeData[$locale]['isHidden'] = $hidden;
                }
                else {
                    unset($localeData[$locale]['isHidden']);
                }
            }

            // Only url-type items carry a translated URL
            if (array_get($item, 'type', 'url') !== 'url') {
                foreach ($localeData as &$targetData) {
                    unset($targetData['url']);
                }
                unset($targetData);
            }

            // Dropped overrides can empty a locale group; remove empty groups and
            // clear the round-tripped locale data when nothing remains.
            $localeData = array_filter($localeData);

            if ($localeData) {
                array_set($item, 'viewBag.locale', $localeData);
            }
            else {
                $viewBag = (array) array_get($item, 'viewBag', []);
                unset($viewBag['locale']);
                array_set($item, 'viewBag', $viewBag);
            }

            if (!empty($item['items']) && is_array($item['items'])) {
                $item['items'] = $this->localizeItemData($item['items'], $locale);
            }
        }

        return $postedItems;
    }

    /**
     * normalizeItems recursively coerces boolean flags to the string format menus store and drops editor-only keys.
     */
    protected function normalizeItems(array $items): array
    {
        foreach ($items as &$item) {
            unset($item['_base']);

            foreach (['nesting', 'replace'] as $flag) {
                if (array_key_exists($flag, $item)) {
                    $item[$flag] = (!$item[$flag] || $item[$flag] === '0') ? '0' : '1';
                }
            }

            if (!empty($item['items']) && is_array($item['items'])) {
                $item['items'] = $this->normalizeItems($item['items']);
            }
        }

        return $items;
    }

    /**
     * itemsToArray recursively serializes menu items into plain arrays for the client.
     */
    protected function itemsToArray($items): array
    {
        $result = [];
        $typeOptions = $this->menuItemTypeOptions();

        foreach ($items as $item) {
            $data = $item->toArray();

            // typeLabel drives the tree-row subtitle (e.g. "Static page").
            $data['typeLabel'] = array_get($typeOptions, $item->type, $item->type);

            if ($item->items) {
                $data['items'] = $this->itemsToArray($item->items);
            }
            $result[] = $data;
        }

        return $result;
    }

    /**
     * menuItemTypeOptions returns the map of menu item type => human label.
     */
    protected function menuItemTypeOptions(): array
    {
        if ($this->menuItemTypeOptionsCache === null) {
            $this->menuItemTypeOptionsCache = (new \RainLab\Pages\Classes\MenuItem)->getTypeOptions();
        }

        return $this->menuItemTypeOptionsCache;
    }

    /**
     * @var array|null menuItemTypeOptionsCache caches the type option map per request.
     */
    protected $menuItemTypeOptionsCache = null;

    /**
     * menuMetadata builds the navigator/tab metadata for a menu.
     */
    protected function menuMetadata(Menu $menu): array
    {
        $code = $menu->getBaseFileName();

        return [
            'mtime' => $menu->mtime,
            'path' => $code,
            'fileName' => $code,
            'navigatorPath' => '',
            'uniqueKey' => $code,
            'type' => EditorExtension::DOCUMENT_TYPE_MENU
        ];
    }

    /**
     * getRequestMenuCode extracts the requested menu code from posted data.
     */
    protected function getRequestMenuCode($documentData): string
    {
        $code = is_array($documentData)
            ? array_get($documentData, 'key', array_get($documentData, 'path'))
            : $documentData;

        $code = preg_replace('/\.yaml$/', '', trim((string) $code));

        if (!strlen($code)) {
            throw new SystemException('Missing menu code.');
        }

        return $code;
    }

    /**
     * getMenuTheme returns the theme being edited.
     */
    protected function getMenuTheme(): Theme
    {
        $theme = Theme::getEditTheme();
        if (!$theme) {
            throw new SystemException('The edit theme is not set.');
        }

        return $theme;
    }
}
