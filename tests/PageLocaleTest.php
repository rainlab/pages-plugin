<?php

use RainLab\Pages\Classes\Page;
use RainLab\Pages\Classes\PageLocale;

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * PageLocaleTest covers loading translated page mirror files
 */
class PageLocaleTest extends PagesPluginTestCase
{
    public function testFindLocaleReturnsMirror()
    {
        $page = Page::load($this->theme, 'about');
        $mirror = PageLocale::findLocale('fr', $page);

        $this->assertNotNull($mirror);
        $this->assertEquals('À propos', $mirror->getViewBag()->property('title'));
        $this->assertEquals('<p>Contenu à propos</p>', trim($mirror->markup));
    }

    public function testFindLocaleReturnsNullWhenMissing()
    {
        $page = Page::load($this->theme, 'index');

        $this->assertNull(PageLocale::findLocale('fr', $page));
        $this->assertNull(PageLocale::findLocale('de', $page));
    }

    public function testTranslatableUrlFallsBackToBaseUrl()
    {
        $page = Page::load($this->theme, 'about');

        $this->assertEquals('/a-propos', array_get($page->attributes, 'viewBag.localeUrl.fr'));
    }

    public function testApplyLocaleMirrorMergesPlaceholdersPerCode()
    {
        // A partial mirror translating only the "notes" placeholder
        File::put(
            $this->theme->getPath().'/content/static-pages-fr/sidebar-page.htm',
            "##\n[viewBag]\n==\n{% put notes %}\nNotes en français\n{% endput %}\n==\n"
        );

        $page = Page::load($this->theme, 'sidebar-page');
        $mirror = PageLocale::findLocale('fr', $page);
        $this->assertNotNull($mirror);

        $method = new ReflectionMethod($page, 'applyLocaleMirror');
        $method->setAccessible(true);
        $method->invoke($page, $mirror);

        $placeholders = $page->placeholders;

        $this->assertEquals('Notes en français', trim(array_get($placeholders, 'notes')));

        // The untranslated placeholder and view bag values inherit the base
        $this->assertEquals('<p>Sidebar placeholder content</p>', trim(array_get($placeholders, 'sidebar')));
        $this->assertEquals('Sidebar Page', $page->getViewBag()->property('title'));
        $this->assertEquals('<p>Sidebar page content</p>', trim($page->markup));
    }

    public function testApplyLocaleMirrorOverridesPlaceholder()
    {
        File::put(
            $this->theme->getPath().'/content/static-pages-fr/sidebar-page.htm',
            "##\n[viewBag]\n==\n{% put sidebar %}\nBarre latérale\n{% endput %}\n==\n"
        );

        $page = Page::load($this->theme, 'sidebar-page');
        $mirror = PageLocale::findLocale('fr', $page);

        $method = new ReflectionMethod($page, 'applyLocaleMirror');
        $method->setAccessible(true);
        $method->invoke($page, $mirror);

        $this->assertEquals('Barre latérale', trim(array_get($page->placeholders, 'sidebar')));
    }

    public function testApplyLocaleMirrorKeepsBaseLocaleUrls()
    {
        $this->putStaleLocaleUrlMirror();

        $page = Page::load($this->theme, 'about');
        $mirror = PageLocale::findLocale('fr', $page);

        $method = new ReflectionMethod($page, 'applyLocaleMirror');
        $method->setAccessible(true);
        $method->invoke($page, $mirror);

        // The translated URLs always come from the base page
        $this->assertEquals('À propos', $page->getViewBag()->property('title'));
        $this->assertEquals(['fr' => '/a-propos'], array_get($page->viewBag, 'localeUrl'));
    }

    public function testOpenLocaleDocumentKeepsBaseLocaleUrls()
    {
        $this->setUpMultisite();
        $this->putStaleLocaleUrlMirror();

        $opened = $this->openPageDocument('about');

        $this->assertEquals('À propos', array_get($opened, 'document.settings.title'));
        $this->assertEquals('/a-propos', array_get($opened, 'document.settings.url'));
        $this->assertEquals(['fr' => '/a-propos'], array_get($opened, 'document.settings.localeUrl'));
    }

    public function testLocaleSaveKeepsTranslatedUrlsInBasePage()
    {
        $this->setUpMultisite();

        $opened = $this->openPageDocument('about');

        // The editor posts back every setting it received, translated URLs included
        $settings = $opened['document']['settings'];
        $settings['url'] = '/a-propos-de-nous';

        $this->savePageDocument('about', $opened, $settings);

        $page = Page::load($this->theme, 'about');
        $this->assertEquals(['fr' => '/a-propos-de-nous'], array_get($page->viewBag, 'localeUrl'));

        // The mirror keeps its translation without a copy of the translated URLs
        $mirror = PageLocale::findLocale('fr', $page);
        $this->assertEquals('À propos', $mirror->getViewBag()->property('title'));
        $this->assertNull($mirror->getViewBag()->property('localeUrl'));

        $page->applySiteContext();
        $this->assertEquals('/a-propos-de-nous', $page->getTranslatableUrl());
    }

    public function testClearingTranslationRemovesMirror()
    {
        $this->setUpMultisite();

        $opened = $this->openPageDocument('index');
        $settings = $opened['document']['settings'];

        $this->savePageDocument('index', $opened, ['title' => 'Accueil'] + $settings);

        $page = Page::load($this->theme, 'index');
        $this->assertNotNull(PageLocale::findLocale('fr', $page));

        // Matching the base title again leaves nothing translated
        $this->savePageDocument('index', $this->openPageDocument('index'), $settings);

        $this->assertNull(PageLocale::findLocale('fr', $page));
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages-fr/index.htm');
    }

    public function testClearingTranslationRemovesDatabaseMirror()
    {
        $this->enableDatabaseTemplates();
        $this->setUpMultisite();

        $opened = $this->openPageDocument('index');
        $settings = $opened['document']['settings'];

        $this->savePageDocument('index', $opened, ['title' => 'Accueil'] + $settings);

        // The mirror is stored in the database layer, not on disk
        $page = Page::load($this->theme, 'index');
        $this->assertNotNull(PageLocale::findLocale('fr', $page));
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages-fr/index.htm');

        $this->savePageDocument('index', $this->openPageDocument('index'), $settings);

        $this->assertNull(PageLocale::findLocale('fr', $page));
    }

    public function testDeletingPageRemovesDatabaseMirror()
    {
        $this->enableDatabaseTemplates();
        $this->setUpMultisite();

        $opened = $this->openPageDocument('index');
        $this->savePageDocument('index', $opened, ['title' => 'Accueil'] + $opened['document']['settings']);

        $page = Page::load($this->theme, 'index');
        $this->assertNotNull(PageLocale::findLocale('fr', $page));

        $page->delete();

        $this->assertNull(PageLocale::findLocale('fr', $page));
    }

    public function testRenamingPageMovesDatabaseMirror()
    {
        $this->enableDatabaseTemplates();
        $this->setUpMultisite();

        $opened = $this->openPageDocument('index');
        $this->savePageDocument('index', $opened, ['title' => 'Accueil'] + $opened['document']['settings']);

        $page = Page::load($this->theme, 'index');
        $page->renameFileName('home.htm');
        $page->save();

        $mirror = PageLocale::findLocale('fr', $page);
        $this->assertNotNull($mirror);
        $this->assertEquals('home.htm', $mirror->fileName);
        $this->assertEquals('Accueil', $mirror->getViewBag()->property('title'));

        // Nothing is left under the previous file name
        $this->assertNull(PageLocale::withLocale('fr', function() {
            return PageLocale::load($this->theme, 'index.htm');
        }));
    }

    public function testChildrenShareSiteContext()
    {
        $this->setUpMultisite();
        $this->putTeamMirror();

        $page = Page::load($this->theme, 'about');
        $page->applySiteContext();

        $children = $page->getChildren();

        $this->assertCount(1, $children);
        $this->assertEquals('Équipe', $children[0]->getViewBag()->property('title'));
        $this->assertEquals('<p>Contenu équipe</p>', trim($children[0]->markup));
    }

    public function testParentSharesSiteContext()
    {
        $this->setUpMultisite();

        $page = Page::load($this->theme, 'about-team');
        $page->applySiteContext();

        $this->assertEquals('À propos', $page->getParent()->getViewBag()->property('title'));
    }

    public function testRelativesStayUntranslatedWithoutSiteContext()
    {
        $this->setUpMultisite();
        $this->putTeamMirror();

        // A page loaded for editing never has the site context applied
        $page = Page::load($this->theme, 'about');
        $this->assertEquals('Team', $page->getChildren()[0]->getViewBag()->property('title'));

        $child = Page::load($this->theme, 'about-team');
        $this->assertEquals('About', $child->getParent()->getViewBag()->property('title'));
    }

    public function testChildPagesComponentListsTranslatedPages()
    {
        $this->setUpMultisite();
        $this->putTeamMirror();

        $page = Page::load($this->theme, 'index');
        $page->applySiteContext();

        // The index page has no subpages, so nest the translated page under it
        (new \RainLab\Pages\Classes\PageList($this->theme))->updateStructure([
            'index' => ['about' => [], 'about-team' => []],
        ]);

        $component = new class(null, []) extends \RainLab\Pages\Components\ChildPages {
            public $staticPage;

            public function findComponentByName($name)
            {
                return (object) ['pageObject' => $this->staticPage];
            }
        };
        $component->staticPage = $page;
        $component->onRun();

        $this->assertEquals(['À propos', 'Équipe'], array_column($component->pages, 'title'));
        $this->assertEquals(['/a-propos', '/about/team'], array_column($component->pages, 'url'));
    }

    public function testLocaleValueMatchesBase()
    {
        $extension = new \RainLab\Pages\Classes\EditorExtension;
        $method = new ReflectionMethod($extension, 'localeValueMatchesBase');
        $method->setAccessible(true);

        // Whitespace differences are ignored, including richeditor reserialization
        $this->assertTrue($method->invoke($extension, "Line\r\nTwo\n", "Line\nTwo"));
        $this->assertTrue($method->invoke($extension, "<h3>Hi</h3>\n<p>There</p>", '<h3>Hi</h3><p>There</p>'));
        $this->assertTrue($method->invoke($extension, "<p>\n    Hello\n    there\n</p>", '<p>Hello there</p>'));
        $this->assertTrue($method->invoke($extension, "Hello  there ", 'Hello there'));
        $this->assertTrue($method->invoke($extension, '', null));
        $this->assertTrue($method->invoke($extension, ['a' => '1'], ['a' => '1']));

        $this->assertFalse($method->invoke($extension, 'Bonjour', 'Hello'));
        $this->assertFalse($method->invoke($extension, ['a' => '1'], ['a' => '2']));

        // A space added or removed inside the text is a translation
        $this->assertFalse($method->invoke($extension, 'Website', 'Web site'));
        $this->assertFalse($method->invoke($extension, '<p>Website</p>', '<p>Web site</p>'));
    }

    public function testLocaleSaveKeepsTranslationDifferingOnlyBySpaces()
    {
        $this->setUpMultisite();

        $opened = $this->openPageDocument('sidebar-page');
        $settings = $opened['document']['settings'];
        $this->assertEquals('Sidebar Page', $settings['title']);

        $this->savePageDocument('sidebar-page', $opened, ['title' => 'SidebarPage'] + $settings);

        $mirror = PageLocale::findLocale('fr', Page::load($this->theme, 'sidebar-page'));
        $this->assertNotNull($mirror);
        $this->assertEquals('SidebarPage', $mirror->getViewBag()->property('title'));
    }

    public function testCleanSyntaxFieldDataKeepsGroupKeys()
    {
        $extension = new \RainLab\Pages\Classes\EditorExtension;
        $method = new ReflectionMethod($extension, 'cleanSyntaxFieldData');
        $method->setAccessible(true);

        $result = $method->invoke($extension, [
            'title' => 'Hello',
            'blocks' => [
                ['title' => 'One', '_index' => 0, '_group' => 'banner'],
                ['title' => 'Two', '_index' => 1, '_group' => 'spacer'],
            ],
        ]);

        // The _index key is bookkeeping, but _group defines the item type for
        // group repeaters and must survive so mirrors stay comparable to base values
        $this->assertEquals([
            'title' => 'Hello',
            'blocks' => [
                ['title' => 'One', '_group' => 'banner'],
                ['title' => 'Two', '_group' => 'spacer'],
            ],
        ], $result);
    }

    /**
     * putStaleLocaleUrlMirror writes a French mirror carrying its own copy of the translated URLs
     */
    protected function putStaleLocaleUrlMirror()
    {
        File::put(
            $this->theme->getPath().'/content/static-pages-fr/about.htm',
            "##\n[viewBag]\ntitle = \"À propos\"\nlocaleUrl[fr] = \"/ancien\"\n==\n<p>Contenu à propos</p>\n"
        );
    }

    /**
     * putTeamMirror writes a French mirror for the about-team subpage
     */
    protected function putTeamMirror()
    {
        File::put(
            $this->theme->getPath().'/content/static-pages-fr/about-team.htm',
            "##\n[viewBag]\ntitle = \"Équipe\"\n==\n<p>Contenu équipe</p>\n"
        );
    }

    /**
     * openPageDocument opens a page in the editor for the selected site
     */
    protected function openPageDocument(string $path): array
    {
        $this->swapPost(['documentData' => ['type' => 'static-page', 'key' => $path]]);

        return $this->invokeCommand('openPageDocument');
    }

    /**
     * savePageDocument saves an opened page through the editor with the given settings
     */
    protected function savePageDocument(string $path, array $opened, array $settings)
    {
        $this->swapPost([
            'documentData' => [
                'fileName' => $path,
                'markup' => $opened['document']['markup'],
                'settings' => $settings
            ],
            'documentMetadata' => [
                'path' => $path,
                'mtime' => $opened['metadata']['mtime'],
                'type' => 'static-page'
            ]
        ]);

        return $this->invokeCommand('savePageDocument');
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
}
