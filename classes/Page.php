<?php namespace RainLab\Pages\Classes;

use Cms;
use Site;
use Cache;
use Event;
use Config;
use Validator;
use RainLab\Pages\Classes\PageList;
use Cms\Classes\Theme;
use Cms\Classes\Layout;
use Cms\Classes\Content as ContentBase;
use System\Helpers\View as ViewHelper;
use October\Rain\Support\Str;
use October\Rain\Router\Helper as RouterHelper;
use October\Rain\Parse\Bracket as TextParser;
use October\Rain\Parse\Syntax\Parser as SyntaxParser;
use Twig\Node\Node as TwigNode;

/**
 * Page represents a static page.
 */
class Page extends ContentBase
{
    use \Cms\Classes\Page\HasTranslatableBag;

    /**
     * @var string dirName associated with the model, eg: pages
     */
    protected $dirName = 'content/static-pages';

    /**
     * @var bool wrapCode section in PHP tags
     */
    protected $wrapCode = false;

    /**
     * @var array fillable properties that can be set with fill()
     */
    protected $fillable = [
        'markup',
        'settings',
        'placeholders',
    ];

    /**
     * @var array purgeable list of attribute names which are not considered "settings"
     */
    protected $purgeable = ['parsedMarkup', 'placeholders'];

    /**
     * @var array rules to be applied to the data
     */
    public $rules = [
        'title' => 'required',
        'url' => ['required', 'regex:/^\/[a-z0-9\/_\-\.]*$/i', 'uniqueUrl']
    ];

    /**
     * @var array attributeNames of custom attribute names
     */
    public $attributeNames = [
        'title' => 'title',
        'url' => 'url',
    ];

    /**
     * @var string parentFileName used by the page editor internally
     */
    public $parentFileName;

    /**
     * @var mixed menuTreeCache
     */
    protected static $menuTreeCache = null;

    /**
     * @var mixed parentCache
     */
    protected $parentCache = null;

    /**
     * @var mixed childrenCache
     */
    protected $childrenCache = null;

    /**
     * @var mixed processedMarkupCache
     */
    protected $processedMarkupCache = false;

    /**
     * @var mixed processedBlockMarkupCache
     */
    protected $processedBlockMarkupCache = [];

    /**
     * __construct an instance of the object and associates it with a CMS theme.
     * @param array $attributes
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->customMessages = [
            'url.regex' => __("Invalid URL format. The URL should start with the forward slash symbol and can contain digits, Latin letters and the following symbols: _-/."),
            'url.unique_url' => __("This URL is already used by another page."),
        ];
    }

    //
    // CMS Object
    //

    /**
     * initCacheItem skips content parsing, static pages render through getProcessedMarkup instead.
     * @param array $item
     */
    public static function initCacheItem(&$item)
    {
    }

    /**
     * fill sets the object attributes
     * @param array $attributes A list of attributes to set.
     */
    public function fill(array $attributes)
    {
        parent::fill($attributes);

        /*
         * When the page is saved, copy setting properties to the view bag.
         * This is required for the back-end editors.
         */
        if (array_key_exists('settings', $attributes) && array_key_exists('viewBag', $attributes['settings'])) {
            $this->getViewBag()->setProperties($attributes['settings']['viewBag']);
            $this->fillViewBagArray();
        }
    }

    /**
     * getValidationAttributes returns the attributes used for validation
     * @return array
     */
    protected function getValidationAttributes()
    {
        return $this->getAttributes() + $this->viewBag;
    }

    /**
     * beforeValidate validates the object properties
     */
    public function beforeValidate()
    {
        $pages = Page::listInTheme($this->theme, true);

        // While a rename is pending the file still exists on disk under its old base
        // name, so both the old and new names identify this same page.
        $ownNames = array_filter([$this->getBaseFileName(), $this->renamedFromBaseFileName]);

        Validator::extend('uniqueUrl', function($attribute, $value, $parameters) use ($pages, $ownNames) {
            $value = trim(strtolower($value));

            foreach ($pages as $existingPage) {
                if (
                    !in_array($existingPage->getBaseFileName(), $ownNames, true) &&
                    strtolower($existingPage->getViewBag()->property('url')) == $value
                ) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * beforeCreate is triggered before a new object is saved
     */
    public function beforeCreate()
    {
        $this->fileName = $this->generateFilenameFromCode();
    }

    /**
     * afterCreate is triggered after a new object is saved
     */
    public function afterCreate()
    {
        $this->appendToMeta();
    }

    /**
     * appendToMeta adds this page to the meta index
     */
    protected function appendToMeta()
    {
        $pageList = new PageList($this->theme);
        $pageList->appendPage($this);
    }

    /**
     * generateFilenameFromCode based on the URL
     */
    protected function generateFilenameFromCode()
    {
        $fileName = trim(str_slug(str_replace('/', '-', $this->getViewBag()->property('url')), '-'));
        if (strlen($fileName) > 200) {
            $fileName = substr($fileName, 0, 200);
        }

        if (!strlen($fileName)) {
            $fileName = 'index';
        }

        $curName = trim($fileName).'.htm';
        $counter = 2;

        while ($this->isFileNameTaken($curName)) {
            $curName = $fileName.'-'.$counter.'.htm';
            $counter++;
        }

        return $curName;
    }

    /**
     * isFileNameTaken checks every layer of the theme datasource for a page file.
     * @param string $fileName
     * @return bool
     */
    protected function isFileNameTaken($fileName)
    {
        [$baseName, $extension] = $this->getFileNameParts($fileName);

        return $this->getDatasource()->hasTemplate($this->getObjectTypeDirName(), $baseName, $extension);
    }

    /**
     * delete the object from the disk, recursively deleting subpages
     * @return array Returns a list of file names of deleted pages.
     */
    public function delete()
    {
        $result = [];

        /*
         * Delete subpages
         */
        foreach ($this->getChildren() as $subPage) {
            $result = array_merge($result, $subPage->delete());
        }

        /*
         * Delete the object, along with any translated mirror files
         */
        $result = array_merge($result, [$this->getBaseFileName()]);

        $this->deleteLocaleMirrors();

        parent::delete();

        /*
         * Remove from meta
         */
        $this->removeFromMeta();

        return $result;
    }

    /**
     * @var string|null renamedFromBaseFileName holds the previous base file name while a
     * rename is pending, so the meta index key can be updated after the file is saved.
     */
    protected $renamedFromBaseFileName = null;

    /**
     * renameFileName marks this page's file to be renamed on the next save, keeping its
     * children nested under it in the meta index
     */
    public function renameFileName($newFileName)
    {
        $newFileName = $this->normalizeFileName($newFileName);

        if ($newFileName === $this->fileName) {
            return;
        }

        $this->renamedFromBaseFileName = $this->getBaseFileName();

        // Setting the dirty fileName makes Halcyon rename the file on disk when saved.
        $this->fileName = $newFileName;
    }

    /**
     * afterSave finalizes a pending rename by updating the meta index key in place.
     */
    public function afterSave()
    {
        if ($this->renamedFromBaseFileName !== null) {
            $pageList = new PageList($this->theme);
            $pageList->renameKey($this->renamedFromBaseFileName, $this->getBaseFileName());

            // Locale mirrors follow only once the page file itself has been renamed.
            $this->renameLocaleMirrors($this->getOriginal('fileName'), $this->fileName);

            $this->renamedFromBaseFileName = null;
        }
    }

    /**
     * normalizeFileName trims a posted file name and ensures the .htm extension.
     * @param string $fileName
     * @return string
     */
    protected function normalizeFileName($fileName)
    {
        $fileName = trim((string) $fileName, '/');

        if (!strlen(pathinfo($fileName, PATHINFO_EXTENSION))) {
            $fileName .= '.htm';
        }

        return $fileName;
    }

    /**
     * renameLocaleMirrors moves any translated mirror files to follow a base rename.
     * @param string $oldFileName
     * @param string $newFileName
     */
    protected function renameLocaleMirrors($oldFileName, $newFileName)
    {
        foreach ($this->listMirrorLocales($oldFileName) as $locale) {
            PageLocale::withLocale($locale, function() use ($oldFileName, $newFileName) {
                $mirror = PageLocale::load($this->theme, $oldFileName);
                if (!$mirror || PageLocale::load($this->theme, $newFileName)) {
                    return;
                }

                $mirror->fileName = $newFileName;
                $mirror->save();
            });
        }
    }

    /**
     * listMirrorLocales returns the locales holding a translated mirror of a page file.
     * @param string $fileName
     * @return array
     */
    protected function listMirrorLocales($fileName)
    {
        $locales = [];

        foreach (ContentBase::inTheme($this->theme)->newQuery()->lists('fileName') as $contentFileName) {
            if (
                preg_match('#^static-pages-([^/]+)/(.+)$#', ltrim($contentFileName, '/'), $matches) &&
                $matches[2] === $fileName
            ) {
                $locales[] = $matches[1];
            }
        }

        return $locales;
    }

    /**
     * removeFromMeta removes this page from the meta index
     */
    protected function removeFromMeta()
    {
        $pageList = new PageList($this->theme);
        $pageList->removeSubtree($this);
    }

    //
    // Public API
    //

    /**
     * url makes a URL for a static page in the active theme
     *
     * Guide for the page reference:
     * - chairs -> content/static-pages/chairs.htm
     *
     * @param mixed $page Specifies the Content file name.
     * @return string
     */
    public static function url($name)
    {
        if (empty($name) || !$page = static::find($name)) {
            return null;
        }

        $url = $page->getTranslatableUrl() ?: array_get($page->attributes, 'viewBag.url');

        return Cms::url($url);
    }

    /**
     * setDefaultLayout determines the default layout for a new page
     * @param \RainLab\Pages\Classes\Page $parentPage
     */
    public function setDefaultLayout($parentPage)
    {
        // Check parent page for a defined child layout
        if ($parentPage && $parentPage->layout) {
            $layout = Layout::load($this->theme, $parentPage->layout);
            $component = $layout ? $layout->getComponent('staticPage') : null;
            $childLayoutName = $component ? $component->property('childLayout', null) : null;
            if ($childLayoutName) {
                $this->getViewBag()->setProperty('layout', $childLayoutName);
                $this->fillViewBagArray();
                return;
            }
        }

        // Check theme layouts for one marked as the default
        foreach (Layout::listInTheme($this->theme) as $layout) {
            $component = $layout->getComponent('staticPage');
            if ($component && $component->property('default', false)) {
                $this->getViewBag()->setProperty('layout', $layout->getBaseFileName());
                $this->fillViewBagArray();
                return;
            }
        }
    }

    //
    // Getters
    //

    /**
     * getParent returns the parent page that belongs to this one, or null
     * @return mixed
     */
    public function getParent()
    {
        if ($this->parentCache !== null) {
            return $this->parentCache;
        }

        $pageList = new PageList($this->theme);

        $parent = null;
        if ($fileName = $pageList->getPageParent($this)) {
            $parent = static::load($this->theme, $fileName);
        }

        if ($parent) {
            $this->shareSiteContext($parent);
        }

        return $this->parentCache = $parent;
    }

    /**
     * getChildren returns all the child pages that belong to this one
     * @return array
     */
    public function getChildren()
    {
        if ($this->childrenCache !== null) {
            return $this->childrenCache;
        }

        $children = [];
        $pageList = new PageList($this->theme);

        $subtree = $pageList->getPageSubTree($this);

        foreach ($subtree as $fileName => $subPages) {
            $subPage = static::load($this->theme, $fileName);
            if ($subPage) {
                $this->shareSiteContext($subPage);
                $children[] = $subPage;
            }
        }

        return $this->childrenCache = $children;
    }

    /**
     * shareSiteContext applies this page's site context, if any, to a related page.
     */
    protected function shareSiteContext(Page $page)
    {
        if ($this->appliedSite !== null) {
            $page->applySiteContext($this->appliedSite);
        }
    }

    /**
     * getLayoutOptions returns a list of layouts available in the theme
     * @return array Returns an array of strings.
     */
    public function getLayoutOptions()
    {
        $result = [];
        $layouts = Layout::listInTheme($this->theme, true);

        foreach ($layouts as $layout) {
            if (!$layout->hasComponent('staticPage')) {
                continue;
            }

            $baseName = $layout->getBaseFileName();
            $result[$baseName] = strlen($layout->description) ? $layout->description : $baseName;
        }

        if (!$result) {
            $result[null] = __("Layouts not found");
        }

        return $result;
    }

    /**
     * getLayoutObject looks up the Layout Cms object for this page
     * @return Cms\Classes\Layout
     */
    public function getLayoutObject()
    {
        $viewBag = $this->getViewBag();
        $layout = $viewBag->property('layout');

        if (!$layout) {
            $layouts = $this->getLayoutOptions();
            $layout = count($layouts) ? array_keys($layouts)[0] : null;
        }

        if (!$layout) {
            return null;
        }

        $layout = Layout::load($this->theme, $layout);
        if (!$layout) {
            return null;
        }

        return $layout;
    }

    /**
     * getTwigContent returns the Twig content string
     */
    public function getTwigContent()
    {
        return $this->code;
    }

    //
    // Syntax field processing
    //

    /**
     * listLayoutSyntaxFields
     */
    public function listLayoutSyntaxFields()
    {
        if (!$layout = $this->getLayoutObject()) {
            return [];
        }

        $syntax = SyntaxParser::parse($layout->markup, ['tagPrefix' => 'page:']);
        $result = $syntax->toEditor();

        return $result;
    }

    //
    // Placeholder processing
    //

    /**
     * listLayoutPlaceholders gets information about placeholders defined in the page layout
     * @return array
     */
    public function listLayoutPlaceholders()
    {
        if (!$layout = $this->getLayoutObject()) {
            return [];
        }

        $result = [];
        $bodyNode = $layout->getTwigNodeTree()->getNode('body')->getNode(0);
        $nodes = array_merge([$bodyNode], $this->flattenTwigNode($bodyNode));

        foreach ($nodes as $node) {
            if (!$node instanceof \Cms\Twig\Node\PlaceholderNode) {
                continue;
            }

            $title = $node->hasAttribute('title') ? trim($node->getAttribute('title')) : null;
            if (!strlen($title)) {
                $title = $node->getAttribute('name');
            }

            $type = $node->hasAttribute('type') ? trim($node->getAttribute('type')) : null;
            $ignore = $node->hasAttribute('ignore') ? trim($node->getAttribute('ignore')) : false;
            if ($type === 'hidden') {
                $ignore = true;
            }

            $placeholderInfo = [
                'title' => $title,
                'type' => $type ?: 'html',
                'ignore' => $ignore
            ];

            $result[$node->getAttribute('name')] = $placeholderInfo;
        }

        return $result;
    }

    /**
     * flattenTwigNode recursively flattens a twig node and children
     * @param $node
     * @return array Returns a flat array of twig nodes.
     */
    protected function flattenTwigNode($node)
    {
        $result = [];
        if (!$node instanceof TwigNode) {
            return $result;
        }

        foreach ($node as $subNode) {
            $flatNodes = $this->flattenTwigNode($subNode);
            $result = array_merge($result, [$subNode], $flatNodes);
        }

        return $result;
    }

    /**
     * getPlaceholdersAttribute parses the page placeholder {% put %} tags and extracts the placeholder values
     * @return array
     */
    public function getPlaceholdersAttribute()
    {
        if (!strlen($this->code)) {
            return [];
        }

        if ($placeholders = array_get($this->attributes, 'placeholders')) {
            return $placeholders;
        }

        $bodyNode = $this->getTwigNodeTree($this->code)->getNode('body')->getNode(0);
        if ($bodyNode instanceof \Cms\Twig\Node\PutNode) {
            $bodyNode = [$bodyNode];
        }

        $result = [];
        foreach ($bodyNode as $node) {
            if (!$node instanceof \Cms\Twig\Node\PutNode) {
                continue;
            }

            $names = $node->getNode('names');
            $values = $node->getNode('values');
            $isCapture = $node->getAttribute('capture');
            if ($isCapture) {
                $name = $names->getNode(0);
                $result[$name->getAttribute('name')] = trim($values->getAttribute('data'));
            }
        }

        $this->attributes['placeholders'] = $result;

        return $result;
    }

    /**
     * setPlaceholdersAttribute takes an array of placeholder data and renders it as Twig markup against the "code" attribute
     * @param array $value
     */
    public function setPlaceholdersAttribute($value)
    {
        if (!is_array($value)) {
            return;
        }

        // Prune any attempt at setting a placeholder that
        // is not actually defined by this pages layout.
        $placeholders = array_intersect_key($value, $this->listLayoutPlaceholders());

        $result = '';

        foreach ($placeholders as $code => $content) {
            if (!strlen(trim($content))) {
                continue;
            }

            $result .= '{% put '.$code.' %}'.PHP_EOL;
            $result .= $content.PHP_EOL;
            $result .= '{% endput %}'.PHP_EOL;
            $result .= PHP_EOL;
        }

        $this->attributes['code'] = trim($result);
        $this->attributes['placeholders'] = $placeholders;
    }

    //
    // Localization
    //

    /**
     * @var string|null appliedSiteLocale is set once locale overrides have been applied,
     * also used to differentiate the Twig cache between locales.
     */
    protected $appliedSiteLocale = null;

    /**
     * @var \System\Models\SiteDefinition|null appliedSite is the site those overrides were applied for.
     */
    protected $appliedSite = null;

    /**
     * applySiteContext overlays translated content for the active site's locale.
     *
     * Translated page content lives in a locale-suffixed mirror directory
     * (content/static-pages-{locale}/) controlled entirely by this plugin - the
     * core content/{locale}/ convention only applies to the {% content %} tag.
     * Mirror values (view bag, markup, placeholders) override the base page
     * where present. Translated URLs come from viewBag.localeUrl in the base
     * file via the HasTranslatableBag trait.
     */
    public function applySiteContext($site = null)
    {
        if ($this->appliedSiteLocale !== null || !Site::hasMultiSite()) {
            return;
        }

        $site = $site ?: Site::getActiveSite();
        $primary = Site::getPrimarySite();
        if (!$site || !$primary) {
            return;
        }

        $locale = (string) $site->hard_locale;
        if (!strlen($locale) || $locale === (string) $primary->hard_locale) {
            return;
        }

        $this->appliedSite = $site;

        foreach (Site::getLocaleKeyChain($locale) as $localeKey) {
            if ($mirror = PageLocale::findLocale($localeKey, $this)) {
                $this->applyLocaleMirror($mirror);
                $this->appliedSiteLocale = $localeKey;
                return;
            }
        }

        $this->appliedSiteLocale = $locale;
    }

    /**
     * applyLocaleMirror overlays a translated mirror's values over this page.
     */
    protected function applyLocaleMirror(PageLocale $mirror)
    {
        // Non-empty view bag values override the base. The URL and layout stay
        // structural - the URL is resolved via getTranslatableUrl and the layout
        // always comes from the base page.
        foreach ((array) $mirror->getViewBag()->getProperties() as $name => $value) {
            if (in_array($name, ['url', 'layout', 'localeUrl']) || $value === null || $value === '') {
                continue;
            }

            $this->getViewBag()->setProperty($name, $value);
        }

        $this->fillViewBagArray();

        if (strlen(trim((string) $mirror->markup))) {
            $this->markup = $mirror->markup;
            $this->processedMarkupCache = false;
        }

        // Placeholder content is stored as {% put %} blocks in the code section.
        // Mirror placeholders merge per code so untranslated placeholders keep
        // inheriting the base content.
        $mirrorPlaceholders = array_filter((array) $mirror->placeholders, function($content) {
            return strlen(trim((string) $content));
        });

        if ($mirrorPlaceholders) {
            $this->placeholders = array_merge((array) $this->placeholders, $mirrorPlaceholders);
        }
    }

    /**
     * getTwigCacheKey differentiates compiled templates per applied locale, since
     * translated markup is rendered under the base page's file path.
     */
    public function getTwigCacheKey()
    {
        $key = parent::getTwigCacheKey();

        if ($this->appliedSiteLocale !== null) {
            $key .= '-'.$this->appliedSiteLocale;
        }

        return $key;
    }

    /**
     * deleteLocaleMirrors removes any translated mirror files for this page.
     */
    protected function deleteLocaleMirrors()
    {
        foreach ($this->listMirrorLocales($this->fileName) as $locale) {
            PageLocale::withLocale($locale, function() {
                if ($mirror = PageLocale::load($this->theme, $this->fileName)) {
                    $mirror->delete();
                }
            });
        }
    }

    /**
     * getProcessedMarkup will return the processed markup of a page
     */
    public function getProcessedMarkup()
    {
        if ($this->processedMarkupCache !== false) {
            return $this->processedMarkupCache;
        }

        $markup = $this->markup;

        // Inject global view variables
        $globalVars = ViewHelper::getGlobalVars();
        if (!empty($globalVars)) {
            $markup = TextParser::parse($markup, $globalVars);
        }

        // Process content using core parser
        if (class_exists(\Cms\Classes\PageManager::class)) {
            $markup = \Cms\Classes\PageManager::processMarkup($markup);
        }

        // Event hook
        Event::fire('pages.page.getProcessedMarkup', [&$markup]);

        return $this->processedMarkupCache = $markup;
    }

    /**
     * getProcessedPlaceholderMarkup
     */
    public function getProcessedPlaceholderMarkup($placeholderName, $placeholderContents)
    {
        if (array_key_exists($placeholderName, $this->processedBlockMarkupCache)) {
            return $this->processedBlockMarkupCache[$placeholderName];
        }

        $markup = $placeholderContents;

        // Inject global view variables
        $globalVars = ViewHelper::getGlobalVars();
        if (!empty($globalVars)) {
            $markup = TextParser::parse($markup, $globalVars);
        }

        // Process content using core parser
        if (class_exists(\Cms\Classes\PageManager::class)) {
            $markup = \Cms\Classes\PageManager::processMarkup($markup);
        }

        // Event hook
        Event::fire('pages.page.getProcessedPlaceholderMarkup', [&$markup]);

        return $this->processedBlockMarkupCache[$placeholderName] = $markup;
    }

    //
    // Static Menu API
    //

    /**
     * getMenuCacheKey returns a cache key for this record
     */
    protected static function getMenuCacheKey($theme, $locale = null)
    {
        $key = crc32($theme->getPath()).'static-page-menu';

        // Menu trees hold translated URLs and titles, cache them per locale
        if ($locale === null && Site::hasMultiSite()) {
            $locale = Site::getActiveSite()?->hard_locale;
        }

        if ($locale) {
            $key .= '-'.$locale;
        }

        /**
         * @event pages.page.getMenuCacheKey
         * Enables modifying the key used to reference cached RainLab.Pages menu trees
         *
         * Example usage:
         *
         *     Event::listen('pages.page.getMenuCacheKey', function (&$key) {
         *          $key = $key . '-' . App::getLocale();
         *     });
         *
         */
        Event::fire('pages.page.getMenuCacheKey', [&$key]);
        return $key;
    }

    /**
     * urlsAreEqual returns whether the specified URLs are equal
     */
    protected static function urlsAreEqual($url, $other)
    {
        return rawurldecode($url) === rawurldecode($other);
    }

    /**
     * clearMenuCache clears the menu item cache
     * @param \Cms\Classes\Theme $theme Specifies the current theme.
     */
    public static function clearMenuCache($theme)
    {
        Cache::forget(self::getMenuCacheKey($theme));

        // Clear every locale's menu tree
        if (Site::hasMultiSite()) {
            foreach (Site::listSites() as $site) {
                if ($site->hard_locale) {
                    Cache::forget(self::getMenuCacheKey($theme, $site->hard_locale));
                }
            }
        }
    }

    /**
     * getMenuTypeInfo is the handler for the cms.pageLookup.getTypeInfo event
     *
     * The type information is returned as array with the following elements:
     * - references - a list of the item type reference options. The options are returned in the
     *   ["key"] => "title" format for options that don't have sub-options, and in the format
     *   ["key"] => ["title"=>"Option title", "items"=>[...]] for options that have sub-options. Optional,
     *   required only if the menu item type requires references.
     * - nesting - Boolean value indicating whether the item type supports nested items. Optional,
     *   false if omitted.
     * - dynamicItems - Boolean value indicating whether the item type could generate new menu items.
     *   Optional, false if omitted.
     * - cmsPages - a list of CMS pages (objects of the Cms\Classes\Page class), if the item type requires a CMS page reference to
     *   resolve the item URL.
     * @param string $type Specifies the menu item type
     * @return array Returns an array
     */
    public static function getMenuTypeInfo($type)
    {
        if ($type == 'all-static-pages') {
            return [
                'dynamicItems' => true
            ];
        }

        if ($type == 'static-page') {
            return [
                'references'   => self::listStaticPageMenuOptions(),
                'nesting'      => true,
                'dynamicItems' => true
            ];
        }
    }

    /**
     * resolveMenuItem is the handler for the cms.pageLookup.resolveItem event
     *
     * The result is an array with the following keys:
     * - url - the menu item URL. Not required for menu item types that return all available records.
     *   The URL should be returned relative to the website root and include the subdirectory, if any.
     *   Use the Cms::url() helper to generate the URLs.
     * - isActive - determines whether the menu item is active. Not required for menu item types that
     *   return all available records.
     * - items - an array of arrays with the same keys (url, isActive, items) + the title key.
     *   The items array should be added only if the $item's $nesting property value is TRUE.
     * @param \RainLab\Pages\Classes\MenuItem $item Specifies the menu item.
     * @param \Cms\Classes\Theme $theme Specifies the current theme.
     * @param string $url Specifies the current page URL, normalized, in lower case.
     * @return mixed Returns an array. Returns null if the item cannot be resolved.
     */
    public static function resolveMenuItem($item, $url, $theme)
    {
        $tree = self::buildMenuTree($theme);

        if ($item->type == 'static-page' && !isset($tree[$item->reference])) {
            return;
        }

        $result = [];

        if ($item->type == 'static-page') {
            $pageInfo = $tree[$item->reference];
            $result['url'] = Cms::url($pageInfo['url']);
            $result['mtime'] = $pageInfo['mtime'];
            $result['isActive'] = self::urlsAreEqual($result['url'], $url);
        }

        if ($item->nesting || $item->type == 'all-static-pages') {
            $iterator = function($items) use (&$iterator, &$tree, $url) {
                $branch = [];

                foreach ($items as $itemName) {
                    if (!isset($tree[$itemName])) {
                        continue;
                    }

                    $itemInfo = $tree[$itemName];

                    if ($itemInfo['navigation_hidden']) {
                        continue;
                    }

                    $branchItem = [];
                    $branchItem['url'] = Cms::url($itemInfo['url']);
                    $branchItem['isActive'] = self::urlsAreEqual($branchItem['url'], $url);
                    $branchItem['title'] = $itemInfo['title'];
                    $branchItem['mtime'] = $itemInfo['mtime'];

                    if ($itemInfo['items']) {
                        $branchItem['items'] = $iterator($itemInfo['items']);
                    }

                    $branch[] = $branchItem;
                }

                return $branch;
            };

            $result['items'] = $iterator($item->type == 'static-page' ? $pageInfo['items'] : $tree['--root-pages--']);
        }

        return $result;
    }

    /**
     * getRichEditorTypeInfo is the handler for the backend.richeditor.getTypeInfo event
     * @param string $type Specifies the page link type
     * @return array Array of available link targets keyed by URL ['https://example.com/' => 'Homepage]
     */
    public static function getRichEditorTypeInfo($type)
    {
        if ($type == 'static-page') {

            $pages = self::listStaticPageMenuOptions();

            $iterator = function($pages) use (&$iterator) {
                $result = [];
                foreach ($pages as $pageFile => $page) {
                    $url = self::url($pageFile);

                    if (is_array($page)) {
                        $result[$url] = [
                            'title' => array_get($page, 'title', []),
                            'links' => $iterator(array_get($page, 'items', []))
                        ];
                    }
                    else {
                        $result[$url] = $page;
                    }
                }

                return $result;
            };

            return $iterator($pages);
        }

        return [];
    }

    /**
     * buildMenuTree builds and caches a menu item tree
     * @param \Cms\Classes\Theme $theme Specifies the current theme.
     * @return array Returns an array containing the page information
     */
    public static function buildMenuTree($theme)
    {
        // The request-level cache is keyed per theme and locale, matching the
        // persistent cache, so iterating sites in one request stays correct.
        $key = self::getMenuCacheKey($theme);

        if (is_array(self::$menuTreeCache) && array_key_exists($key, self::$menuTreeCache)) {
            return self::$menuTreeCache[$key];
        }

        $cached = Cache::get($key, false);
        $unserialized = $cached ? @unserialize($cached) : false;

        if ($unserialized !== false) {
            return self::$menuTreeCache[$key] = $unserialized;
        }

        $menuTree = [
            '--root-pages--' => []
        ];

        $iterator = function($items, $parent, $level) use (&$menuTree, &$iterator) {
            $result = [];

            foreach ($items as $item) {
                // Overlay the active site's translated title and URL, if any
                $item->page->applySiteContext();

                $viewBag = $item->page->viewBag;
                $pageCode = $item->page->getBaseFileName();
                $pageUrl = $item->page->getTranslatableUrl() ?: array_get($viewBag, 'url');
                $pageUrl = Str::lower(RouterHelper::normalizeUrl($pageUrl));

                $itemData = [
                    'url'    => $pageUrl,
                    'title'  => array_get($viewBag, 'title'),
                    'mtime'  => $item->page->mtime,
                    'items'  => $iterator($item->subpages, $pageCode, $level+1),
                    'parent' => $parent,
                    'navigation_hidden' => array_get($viewBag, 'navigation_hidden')
                ];

                if ($level == 0) {
                    $menuTree['--root-pages--'][] = $pageCode;
                }

                $result[] = $pageCode;
                $menuTree[$pageCode] = $itemData;
            }

            return $result;
        };

        $pageList = new PageList($theme);
        $iterator($pageList->getPageTree(), null, 0);

        self::$menuTreeCache[$key] = $menuTree;
        $comboConfig = Config::get('cms.template_cache_ttl', 10);
        $expiresAt = now()->addMinutes($comboConfig);
        Cache::put($key, serialize($menuTree), $expiresAt);

        return self::$menuTreeCache[$key];
    }

    /**
     * listStaticPageMenuOptions returns a list of options for the Reference drop-down menu in the menu item configuration form
     * @return array Returns an array
     */
    protected static function listStaticPageMenuOptions()
    {
        $theme = Theme::getEditTheme();

        $pageList = new PageList($theme);
        $pageTree = $pageList->getPageTree(true);

        $iterator = function($pages) use (&$iterator) {
            $result = [];

            foreach ($pages as $pageInfo) {
                $pageName = $pageInfo->page->getViewBag()->property('title');
                $fileName = $pageInfo->page->getBaseFileName();

                if (!$pageInfo->subpages) {
                    $result[$fileName] = $pageName;
                }
                else {
                    $result[$fileName] = [
                        'title' => $pageName,
                        'items' => $iterator($pageInfo->subpages)
                    ];
                }
            }

            return $result;
        };

        return $iterator($pageTree);
    }

    /**
     * checkSafeMode disables the safe mode check for static pages, allowing placeholders in layouts even if safe mode is enabled
     */
    protected function checkSafeMode()
    {
    }
}
