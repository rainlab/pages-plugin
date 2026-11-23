<?php namespace RainLab\Pages\Classes;

use Url;
use Site;
use Event;
use Request;
use SystemException;
use Cms\Classes\Meta;
use October\Rain\Support\Str;

/**
 * Menu represents a front-end menu.
 */
class Menu extends Meta
{
    /**
     * @var string dirName associated with the model, eg: pages.
     */
    protected $dirName = 'meta/menus';

    /**
     * @var array fillable attributes that are mass assignable.
     */
    protected $fillable = [
        'content',
        'code',
        'name',
        'itemData',
    ];

    /**
     * @var array purgeable attribute names which are not considered "settings".
     */
    protected $purgeable = [
        'code',
    ];

    /**
     * @var array rules to be applied to the data.
     */
    public $rules = [
        'code' => 'required|regex:/^[0-9a-z\-\_]+$/i',
    ];

    /**
     * @var array customMessages for validation errors.
     */
    public $customMessages = [
        'required' => 'The Code is required',
        'regex' => 'Invalid Code format. The Code can contain digits, Latin letters and the following symbols: _-',
    ];

    /**
     * getCodeAttribute returns the menu code
     * @return string
     */
    public function getCodeAttribute()
    {
        return $this->getBaseFileName();
    }

    /**
     * setCodeAttribute sets the menu code
     * @param string $code Specifies the file code.
     * @return \Cms\Classes\CmsObject Returns the object instance.
     */
    public function setCodeAttribute($code)
    {
        $code = trim($code);

        if (strlen($code)) {
            $this->fileName = $code.'.yaml';
            $this->attributes = array_merge($this->attributes, ['code' => $code]);
        }

        return $this;
    }

    /**
     * getItemsAttribute returns a default value for the items attribute
     * Items are objects of the \RainLab\Pages\Classes\MenuItem class.
     * @return array
     */
    public function getItemsAttribute()
    {
        $items = [];
        if (!empty($this->attributes['items'])) {
            $items = MenuItem::initFromArray($this->attributes['items']);
        }

        return $items;
    }

    /**
     * setItemDataAttribute stores the itemData in the items attribute
     * @param array $data
     */
    public function setItemDataAttribute($data)
    {
        $this->items = $data;
        return $this;
    }

    /**
     * parseContent processes the content attribute to an array of menu data
     * @return array|null
     */
    protected function parseContent()
    {
        $parsedData = parent::parseContent();

        // An empty file loads as a menu without a name or items.
        if ($parsedData === null && !strlen(trim((string) $this->content))) {
            return [];
        }

        if (!is_array($parsedData) || !array_key_exists('name', $parsedData)) {
            throw new SystemException(sprintf('The content of the %s file is invalid: the name element is not found.', $this->fileName));
        }

        return $parsedData;
    }

    /**
     * initCacheItem initializes a cache item
     * @param array &$item The cached item array.
     */
    public static function initCacheItem(&$item)
    {
        $obj = new static($item);
        $item['name'] = $obj->name;
        $item['items'] = $obj->items;
    }

    /**
     * generateReferences returns the menu item references, used on the front-end
     * @param \Cms\Classes\Page $page The current page object.
     * @return array Returns an array of the \RainLab\Pages\Classes\MenuItemReference objects.
     */
    public function generateReferences($page)
    {
        $currentUrl = Request::path();

        if (!strlen($currentUrl)) {
            $currentUrl = '/';
        }

        $currentUrl = Str::lower(Url::to($currentUrl));

        $activeMenuItem = $page->activeMenuItem ?: false;
        $iterator = function($items) use ($currentUrl, &$iterator, $activeMenuItem) {
            $result = [];

            foreach ($items as $item) {
                $parentReference = new MenuItemReference;
                $parentReference->type = $item->type;
                $parentReference->title = $item->title;
                $parentReference->code = $item->code;
                $parentReference->viewBag = $item->viewBag;

                /*
                 * If the item type is URL, assign the reference the item's URL and compare the current URL with the item URL
                 * to determine whether the item is active.
                 */
                if ($item->type == 'url') {
                    $parentReference->url = $item->url;
                    $parentReference->isActive = $currentUrl == Str::lower(Url::to($item->url)) || $activeMenuItem === $item->code;
                }
                else {
                    /*
                     * If the item type is not URL, use the shared page lookup system
                     * (cms.pageLookup.resolveItem) to request the item type's provider to
                     * return the item URL, subitems and determine whether the item is active.
                     */
                    $apiResult = Event::fire('cms.pageLookup.resolveItem', [$item->type, $item, $currentUrl, $this->theme]);
                    if (is_array($apiResult)) {
                        foreach ($apiResult as $itemInfo) {
                            if (!is_array($itemInfo)) {
                                continue;
                            }

                            if (!$item->replace && isset($itemInfo['url'])) {
                                $parentReference->url = $itemInfo['url'];
                                $parentReference->isActive = $itemInfo['isActive'] || $activeMenuItem === $item->code;
                            }

                            if (isset($itemInfo['items'])) {
                                $itemIterator = function($items) use (&$itemIterator, $parentReference) {
                                    $result = [];

                                    foreach ($items as $item) {
                                        $reference = new MenuItemReference;
                                        $reference->type = isset($item['type']) ? $item['type'] : null;
                                        $reference->title = isset($item['title']) ? $item['title'] : '--no title--';
                                        $reference->url = isset($item['url']) ? $item['url'] : '#';
                                        $reference->isActive = isset($item['isActive']) ? $item['isActive'] : false;
                                        $reference->viewBag = isset($item['viewBag']) ? $item['viewBag'] : [];
                                        $reference->code = isset($item['code']) ? $item['code'] : null;

                                        if (!$parentReference->url) {
                                            $parentReference->url = $reference->url;
                                            $parentReference->isActive = $reference->isActive;
                                        }

                                        if (isset($item['items'])) {
                                            $reference->items = $itemIterator($item['items']);
                                        }

                                        $result[] = $reference;
                                    }

                                    return $result;
                                };

                                $parentReference->items = $itemIterator($itemInfo['items']);
                            }
                        }
                    }
                }

                if ($item->items) {
                    $parentReference->items = $iterator($item->items);
                }

                if (!$item->replace) {
                    $result[] = $parentReference;
                }
                else {
                    foreach ($parentReference->items as $subItem) {
                        $result[] = $subItem;
                    }
                }
            }

            return $result;
        };

        $items = $iterator($this->items);

        /*
         * Populate the isChildActive property
         */
        $hasActiveChild = function($items) use (&$hasActiveChild) {
            foreach ($items as $item) {
                if ($item->isActive) {
                    return true;
                }

                $result = $hasActiveChild($item->items);
                if ($result) {
                    return $result;
                }
            }
        };

        $iterator = function($items) use (&$iterator, &$hasActiveChild) {
            foreach ($items as $item) {
                $item->isChildActive = $hasActiveChild($item->items);

                $iterator($item->items);
            }
        };

        $iterator($items);

        /*
         * Apply per-item locale overrides stored by the menu editor in the item
         * view bag (viewBag.locale.{locale}.{field}) for the active site's locale.
         */
        $this->applyLocaleOverrides($items);

        /*
         * @event pages.menu.referencesGenerated
         * Provides opportunity to dynamically change menu entries right after reference generation.
         *
         * For example you can use it to filter menu entries for user groups from RainLab.User
         * Before doing so you have to add custom field 'group' to menu viewBag using backend.form.extendFields event
         * where the group can be selected by the user. See how to do this here:
         * https://octobercms.com/docs/backend/forms#extend-form-fields
         *
         * Parameter provided is `$items` - a collection of the MenuItemReference objects passed by reference
         *
         * For example to hide entries where group is not 'registered' you can use the following code. It can
         * be used to show different menus for different user groups.
         *
         * Event::listen('pages.menu.referencesGenerated', function (&$items) {
         *     $iterator = function ($menuItems) use (&$iterator, $clusterRepository) {
         *         $result = [];
         *         foreach ($menuItems as $item) {
         *             if (isset($item->viewBag['group']) && $item->viewBag['group'] !== "registered") {
         *                 $item->viewBag['isHidden'] = "1";
         *             }
         *             if ($item->items) {
         *                 $item->items = $iterator($item->items);
         *             }
         *             $result[] = $item;
         *         }
         *         return $result;
         *     };
         *     $items = $iterator($items);
         * });
         */
        Event::fire('pages.menu.referencesGenerated', [&$items]);

        return $items;
    }

    /**
     * applyLocaleOverrides replaces item fields with translated values stored in
     * the item view bag (viewBag.locale.{locale}.{field}).
     */
    protected function applyLocaleOverrides($items)
    {
        if (!Site::hasMultiSite()) {
            return;
        }

        $site = Site::getActiveSite();
        $primary = Site::getPrimarySite();
        if (!$site || !$primary) {
            return;
        }

        $locale = (string) $site->hard_locale;
        if (!strlen($locale) || $locale === (string) $primary->hard_locale) {
            return;
        }

        $currentUrl = Request::path();
        if (!strlen($currentUrl)) {
            $currentUrl = '/';
        }
        $currentUrl = Str::lower(Url::to($currentUrl));

        $iterator = function($menuItems) use (&$iterator, $locale, $currentUrl) {
            foreach ($menuItems as $item) {
                $localeFields = array_get($item->viewBag, "locale.{$locale}", []);
                foreach ($localeFields as $fieldName => $fieldValue) {
                    // The hidden flag can be toggled per locale; a missing value
                    // inherits the base value.
                    if ($fieldName === 'isHidden') {
                        if ($fieldValue !== null && $fieldValue !== '') {
                            $item->viewBag['isHidden'] = $fieldValue;
                        }
                        continue;
                    }

                    if ($fieldValue) {
                        $item->$fieldName = $fieldValue;

                        // A translated URL changes which item matches the current page
                        if ($fieldName === 'url') {
                            $item->isActive = $item->isActive || $currentUrl == Str::lower(Url::to($fieldValue));
                        }
                    }
                }

                if ($item->items) {
                    $iterator($item->items);
                }
            }
        };

        $iterator($items);
    }
}
