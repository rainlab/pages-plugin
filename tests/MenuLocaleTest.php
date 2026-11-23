<?php

use Cms\Classes\Page as CmsPage;
use RainLab\Pages\Classes\Menu;
use RainLab\Pages\Classes\EditorExtension;

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * MenuLocaleTest covers per-locale menu item overrides (title, url, hidden flag)
 */
class MenuLocaleTest extends PagesPluginTestCase
{
    public function testGenerateReferencesUsesBaseValuesOnPrimarySite()
    {
        $menu = Menu::load($this->theme, 'main-menu.yaml');
        $references = $menu->generateReferences($this->makeCmsPage());

        [$home, $about, $external] = $references;

        $this->assertEquals('Home', $home->title);
        $this->assertEquals('1', array_get($about->viewBag, 'isHidden'));
        $this->assertEquals('0', array_get($external->viewBag, 'isHidden'));
    }

    public function testGenerateReferencesAppliesLocaleOverrides()
    {
        $this->setUpMultisite();

        $menu = Menu::load($this->theme, 'main-menu.yaml');
        $references = $menu->generateReferences($this->makeCmsPage());

        [$home, $about, $external] = $references;

        $this->assertEquals('Accueil', $home->title);

        // The hidden flag is toggleable in both directions
        $this->assertEquals('0', array_get($about->viewBag, 'isHidden'));
        $this->assertEquals('1', array_get($external->viewBag, 'isHidden'));
    }

    public function testLocalizeItemDataStoresHiddenFlagPerLocale()
    {
        $postedItems = $this->openItemsInLocale([
            ['title' => 'Base', 'type' => 'url', 'url' => '/base', 'viewBag' => ['isHidden' => '0']],
        ], 'fr');

        $postedItems[0]['title'] = 'Base FR';
        $postedItems[0]['url'] = '/base-fr';
        $postedItems[0]['viewBag']['isHidden'] = '1';

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        // Base values are restored, posted values become locale overrides
        $this->assertEquals('Base', $result[0]['title']);
        $this->assertEquals('0', array_get($result[0], 'viewBag.isHidden'));
        $this->assertEquals('Base FR', array_get($result[0], 'viewBag.locale.fr.title'));
        $this->assertEquals('1', array_get($result[0], 'viewBag.locale.fr.isHidden'));
    }

    public function testLocalizeItemDataDropsHiddenOverrideMatchingBase()
    {
        $postedItems = $this->openItemsInLocale([
            [
                'title' => 'Base',
                'type' => 'url',
                'url' => '/base',
                'viewBag' => ['isHidden' => '1', 'locale' => ['fr' => ['isHidden' => '0']]]
            ],
        ], 'fr');

        // The locale editor re-checks the box, matching the base state again
        $postedItems[0]['viewBag']['isHidden'] = '1';

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        $this->assertEquals('1', array_get($result[0], 'viewBag.isHidden'));

        // The emptied locale group is removed entirely
        $this->assertNull(array_get($result[0], 'viewBag.locale'));
    }

    public function testLocalizeItemDataSkipsValuesMatchingBase()
    {
        $postedItems = $this->openItemsInLocale([
            ['title' => 'Base', 'type' => 'url', 'url' => '/base', 'viewBag' => []],
        ], 'fr');

        // Only the title differs from the base values
        $postedItems[0]['title'] = 'Base FR';
        $postedItems[0]['viewBag']['isHidden'] = '0';

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        $this->assertEquals('Base FR', array_get($result[0], 'viewBag.locale.fr.title'));
        $this->assertNull(array_get($result[0], 'viewBag.locale.fr.url'));
        $this->assertNull(array_get($result[0], 'viewBag.locale.fr.isHidden'));
    }

    public function testLocalizeItemDataDropsTitleOverrideMatchingBase()
    {
        $postedItems = $this->openItemsInLocale([
            [
                'title' => 'Base',
                'type' => 'url',
                'url' => '/base',
                'viewBag' => ['locale' => ['fr' => ['title' => 'Ancien']]]
            ],
        ], 'fr');

        // The locale editor retypes the base title, re-inheriting it
        $postedItems[0]['title'] = 'Base';

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        $this->assertNull(array_get($result[0], 'viewBag.locale'));
    }

    public function testLocalizeItemDataKeepsBaseWhenFieldCleared()
    {
        $postedItems = $this->openItemsInLocale([
            [
                'title' => 'Base',
                'type' => 'url',
                'url' => '/base',
                'viewBag' => ['locale' => ['fr' => ['title' => 'Ancien', 'url' => '/ancien']]]
            ],
        ], 'fr');

        // Emptied fields post as null and inherit the base again
        $postedItems[0]['title'] = null;
        $postedItems[0]['url'] = null;

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        $this->assertEquals('Base', $result[0]['title']);
        $this->assertEquals('/base', $result[0]['url']);
        $this->assertNull(array_get($result[0], 'viewBag.locale'));
    }

    public function testLocalizeItemDataFollowsMovedItems()
    {
        $postedItems = $this->openItemsInLocale([
            ['title' => 'Home', 'type' => 'url', 'url' => '/', 'viewBag' => ['locale' => ['fr' => ['title' => 'Accueil']]]],
            ['title' => 'About', 'type' => 'url', 'url' => '/about', 'viewBag' => []],
            ['title' => 'Contact', 'type' => 'url', 'url' => '/contact', 'viewBag' => ['locale' => ['fr' => ['url' => '/contactez']]]],
        ], 'fr');

        // The first item is deleted and the remaining two swap places
        $postedItems = [$postedItems[2], $postedItems[1]];
        $postedItems[1]['title'] = 'À propos';

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        $this->assertEquals('Contact', $result[0]['title']);
        $this->assertEquals('/contact', $result[0]['url']);
        $this->assertEquals(['url' => '/contactez'], array_get($result[0], 'viewBag.locale.fr'));

        $this->assertEquals('About', $result[1]['title']);
        $this->assertEquals('/about', $result[1]['url']);
        $this->assertEquals(['title' => 'À propos'], array_get($result[1], 'viewBag.locale.fr'));
    }

    public function testLocalizeItemDataTreatsItemsWithoutBaseAsNew()
    {
        $postedItems = [
            ['title' => 'Nouveau', 'type' => 'url', 'url' => '/nouveau', 'viewBag' => []],
        ];

        $result = $this->callLocalizeItemData($postedItems, 'fr');

        // The posted values become the base values
        $this->assertEquals('Nouveau', $result[0]['title']);
        $this->assertEquals('/nouveau', $result[0]['url']);
        $this->assertNull(array_get($result[0], 'viewBag.locale'));
    }

    public function testSaveMenuInLocaleKeepsBaseItemsWhenAnItemIsDeleted()
    {
        $this->setUpMultisite();

        $menu = Menu::load($this->theme, 'main-menu.yaml');
        $postedItems = $this->openItemsInLocale($menu->attributes['items'], 'fr');

        // The first item is deleted while the French site is selected
        array_shift($postedItems);

        $this->swapPost([
            'documentData' => [
                'code' => 'main-menu',
                'settings' => ['name' => 'Main Menu', 'code' => 'main-menu'],
                'items' => $postedItems
            ],
            'documentMetadata' => ['path' => 'main-menu', 'mtime' => $menu->mtime, 'type' => 'menu']
        ]);

        $this->invokeCommand('saveMenuDocument');

        $items = Menu::load($this->theme, 'main-menu.yaml')->attributes['items'];

        $this->assertCount(2, $items);

        $this->assertEquals('About', $items[0]['title']);
        $this->assertEquals('about', $items[0]['reference']);
        $this->assertEquals('1', array_get($items[0], 'viewBag.isHidden'));
        $this->assertEquals(['isHidden' => '0'], array_get($items[0], 'viewBag.locale.fr'));

        $this->assertEquals('External', $items[1]['title']);
        $this->assertEquals('https://example.com', $items[1]['url']);
        $this->assertEquals('0', array_get($items[1], 'viewBag.isHidden'));
        $this->assertEquals(['isHidden' => '1'], array_get($items[1], 'viewBag.locale.fr'));

        // The carried base values are never stored
        $this->assertArrayNotHasKey('_base', $items[0]);
        $this->assertArrayNotHasKey('_base', $items[1]);
    }

    public function testApplyItemsEditLocaleOverlaysHiddenFlag()
    {
        $items = [
            [
                'title' => 'Base',
                'type' => 'url',
                'url' => '/base',
                'viewBag' => ['isHidden' => '0', 'locale' => ['fr' => ['title' => 'Base FR', 'isHidden' => '1']]]
            ],
        ];

        $result = $this->openItemsInLocale($items, 'fr');

        $this->assertEquals('Base FR', $result[0]['title']);
        $this->assertEquals('1', array_get($result[0], 'viewBag.isHidden'));

        // The base values ride along for the save
        $this->assertEquals(['title' => 'Base', 'url' => '/base', 'isHidden' => '0'], $result[0]['_base']);
    }

    /**
     * openItemsInLocale returns stored items as the editor receives them for a locale
     */
    protected function openItemsInLocale(array $items, string $locale): array
    {
        $method = new ReflectionMethod(EditorExtension::class, 'applyItemsEditLocale');
        $method->setAccessible(true);

        return $method->invoke(new EditorExtension, $items, $locale);
    }

    /**
     * callLocalizeItemData invokes the protected save-path helper
     */
    protected function callLocalizeItemData(array $postedItems, string $locale): array
    {
        $method = new ReflectionMethod(EditorExtension::class, 'localizeItemData');
        $method->setAccessible(true);

        return $method->invoke(new EditorExtension, $postedItems, $locale);
    }

    /**
     * setUpMultisite installs a two-site fixture with a French secondary site active
     */
    protected function setUpMultisite()
    {
        $this->setUpSites([
            [
                'id' => 1,
                'name' => 'Primary',
                'code' => 'primary',
                'locale' => 'en',
                'is_primary' => true,
                'is_enabled' => true,
                'is_enabled_edit' => true
            ],
            [
                'id' => 2,
                'name' => 'French',
                'code' => 'french',
                'locale' => 'fr',
                'is_primary' => false,
                'is_enabled' => true,
                'is_enabled_edit' => true
            ]
        ]);

        Config::set('system.active_site', 2);
    }

    /**
     * makeCmsPage returns a host page for reference generation
     */
    protected function makeCmsPage()
    {
        return CmsPage::inTheme($this->theme);
    }
}
