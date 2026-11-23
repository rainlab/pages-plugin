<?php

use RainLab\Pages\Classes\Page;
use RainLab\Pages\Classes\PageList;

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * StaticPageTest covers the static page model
 */
class StaticPageTest extends PagesPluginTestCase
{
    public function testLoadPage()
    {
        $page = Page::load($this->theme, 'about');

        $this->assertNotNull($page);
        $this->assertEquals('About', $page->getViewBag()->property('title'));
        $this->assertEquals('/about', $page->getViewBag()->property('url'));
        $this->assertEquals('<p>About content</p>', trim($page->markup));
    }

    public function testCachedLoadDoesNotParseContent()
    {
        $resolved = 0;

        Event::listen('cms.pageLookup.resolveItem', function () use (&$resolved) {
            $resolved++;
        });

        // Static pages render through getProcessedMarkup, so caching must not resolve links
        $page = Page::loadCached($this->theme, 'about.htm');

        $this->assertNotNull($page);
        $this->assertArrayNotHasKey('parsedMarkup', $page->getAttributes());
        $this->assertEquals(0, $resolved);
    }

    public function testUrlHelper()
    {
        $this->assertEquals(url('/about'), Page::url('about'));
        $this->assertNull(Page::url('missing-page'));
        $this->assertNull(Page::url(''));
    }

    public function testGetParentAndChildren()
    {
        $page = Page::load($this->theme, 'about');
        $children = $page->getChildren();

        $this->assertCount(1, $children);
        $this->assertEquals('about-team', $children[0]->getBaseFileName());

        $child = Page::load($this->theme, 'about-team');
        $parent = $child->getParent();

        $this->assertNotNull($parent);
        $this->assertEquals('about', $parent->getBaseFileName());
    }

    public function testGetLayoutOptions()
    {
        $page = Page::inTheme($this->theme);
        $options = $page->getLayoutOptions();

        $this->assertArrayHasKey('default', $options);
        $this->assertArrayHasKey('sidebar', $options);
        $this->assertArrayNotHasKey('plain', $options);
        $this->assertEquals('Default layout', $options['default']);
    }

    public function testSyntaxFieldGroupsKeepRawTabAndTranslateLabel()
    {
        $page = $this->makeStubPageWithSyntaxFields([
            'plain'      => ['type' => 'text'],
            'featured'   => ['type' => 'text', 'tab' => 'Pages & menus features.'],
            'ignored'    => ['type' => 'fileupload', 'tab' => 'Pages & menus features.'],
        ]);

        // The plugin's JSON lang is only wired to the translator in backend context, so register
        // it here to exercise the real __() label path under the French locale.
        app('translator')->addJsonPath(plugins_path('rainlab/pages/lang'));
        $originalLocale = App::getLocale();
        App::setLocale('fr');

        try {
            $groups = $this->invokeGetSyntaxFieldGroups($page);
        }
        finally {
            App::setLocale($originalLocale);
        }

        $byTitle = [];
        foreach ($groups as $group) {
            $byTitle[$group['title']] = $group;
        }

        // The no-tab field falls back to the raw "Fields" identity, translated for display.
        $this->assertArrayHasKey('Fields', $byTitle);
        $this->assertEquals('Fields', $byTitle['Fields']['title']);
        $this->assertEquals('Champs', $byTitle['Fields']['label']);

        // The tab identity stays raw (used for keying and postback); the label is translated.
        $this->assertArrayHasKey('Pages & menus features.', $byTitle);
        $this->assertEquals('Pages & menus features.', $byTitle['Pages & menus features.']['title']);
        $this->assertEquals('Fonctionnalités de pages et menus statiques.', $byTitle['Pages & menus features.']['label']);

        // The fileupload field is skipped, so its tab produces no extra group.
        $this->assertCount(2, $groups);
    }

    /**
     * makeStubPageWithSyntaxFields returns a page double whose listLayoutSyntaxFields is fixed.
     */
    protected function makeStubPageWithSyntaxFields(array $fields)
    {
        return new class($fields) extends Page {
            public function __construct(protected array $syntaxFields)
            {
            }

            public function listLayoutSyntaxFields()
            {
                return $this->syntaxFields;
            }
        };
    }

    /**
     * invokeGetSyntaxFieldGroups reaches the protected editor-extension grouping helper.
     */
    protected function invokeGetSyntaxFieldGroups(Page $page): array
    {
        $host = new class {
            use \RainLab\Pages\Classes\EditorExtension\HasStaticPageCrud;

            public function call(Page $page): array
            {
                return $this->getSyntaxFieldGroups($page);
            }
        };

        return $host->call($page);
    }

    public function testListLayoutPlaceholders()
    {
        $page = Page::load($this->theme, 'sidebar-page');
        $placeholders = $page->listLayoutPlaceholders();

        $this->assertArrayHasKey('sidebar', $placeholders);
        $this->assertEquals('Sidebar', $placeholders['sidebar']['title']);
        $this->assertEquals('html', $placeholders['sidebar']['type']);

        $this->assertArrayHasKey('notes', $placeholders);
        $this->assertEquals('text', $placeholders['notes']['type']);
    }

    public function testGetPlaceholdersAttribute()
    {
        $page = Page::load($this->theme, 'sidebar-page');
        $placeholders = $page->placeholders;

        $this->assertArrayHasKey('sidebar', $placeholders);
        $this->assertEquals('<p>Sidebar placeholder content</p>', trim($placeholders['sidebar']));
    }

    public function testSetPlaceholdersRendersPutBlocks()
    {
        $page = Page::load($this->theme, 'sidebar-page');

        $page->placeholders = [
            'sidebar' => '<p>Updated</p>',
            'unknown' => '<p>Not defined by the layout</p>',
        ];

        $this->assertStringContainsString('{% put sidebar %}', $page->code);
        $this->assertStringContainsString('<p>Updated</p>', $page->code);
        $this->assertStringNotContainsString('unknown', $page->code);
    }

    public function testCreatePageAppendsToMeta()
    {
        $page = Page::inTheme($this->theme);
        $page->fill([
            'settings' => [
                'viewBag' => [
                    'title' => 'New Page',
                    'url' => '/new-page',
                    'layout' => 'default',
                ],
            ],
            'markup' => '<p>New page content</p>',
        ]);
        $page->save();

        $this->assertEquals('new-page.htm', $page->fileName);
        $this->assertFileExists($this->theme->getPath().'/content/static-pages/new-page.htm');

        $pageList = new PageList($this->theme);
        $tree = $pageList->getPageTree(true);
        $names = array_map(function($node) {
            return $node->page->getBaseFileName();
        }, $tree);

        $this->assertContains('new-page', $names);
    }

    public function testCreatePageAvoidsTakenFileName()
    {
        // The URL differs from /about/team but slugs to the same file name
        $page = $this->createStaticPage($this->theme, '/about-team');

        $this->assertEquals('about-team-2.htm', $page->fileName);
        $this->assertEquals('/about/team', Page::load($this->theme, 'about-team')->getViewBag()->property('url'));
    }

    public function testCreatePageAvoidsFileNameTakenInDatabase()
    {
        $this->enableDatabaseTemplates();

        $first = $this->createStaticPage($this->theme, '/contact-us', 'Contact');
        $this->assertEquals('contact-us.htm', $first->fileName);
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages/contact-us.htm');

        $second = $this->createStaticPage($this->theme, '/contact/us', 'Contact Us');
        $this->assertEquals('contact-us-2.htm', $second->fileName);

        $this->assertEquals('Contact', Page::load($this->theme, 'contact-us')->getViewBag()->property('title'));
        $this->assertEquals('Contact Us', Page::load($this->theme, 'contact-us-2')->getViewBag()->property('title'));
    }

    public function testCreatePageReusesFileNameOfDeletedPage()
    {
        $this->enableDatabaseTemplates();

        // The database layer hides the deleted page, its file stays on disk
        Page::load($this->theme, 'hidden-page')->delete();
        $this->assertFileExists($this->theme->getPath().'/content/static-pages/hidden-page.htm');

        $page = $this->createStaticPage($this->theme, '/hidden-page', 'Replacement');

        $this->assertEquals('hidden-page.htm', $page->fileName);
        $this->assertEquals('Replacement', Page::load($this->theme, 'hidden-page')->getViewBag()->property('title'));
    }

    public function testRenameFileNameMovesFileAndMetaKey()
    {
        $page = Page::load($this->theme, 'about');
        $page->renameFileName('company');
        $page->save();

        $this->assertEquals('company.htm', $page->fileName);
        $this->assertFileExists($this->theme->getPath().'/content/static-pages/company.htm');
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages/about.htm');

        // The meta index key is renamed in place and the child stays nested under it.
        $pageList = new PageList($this->theme);
        $config = $pageList->getPageTree(true);

        $company = null;
        foreach ($config as $node) {
            if ($node->page->getBaseFileName() === 'company') {
                $company = $node;
            }
        }

        $this->assertNotNull($company);
        $this->assertCount(1, $company->subpages);
        $this->assertEquals('about-team', $company->subpages[0]->page->getBaseFileName());
    }

    public function testRenameFileNameMovesLocaleMirror()
    {
        $page = Page::load($this->theme, 'about');
        $page->renameFileName('company.htm');
        $page->save();

        $this->assertFileExists($this->theme->getPath().'/content/static-pages-fr/company.htm');
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages-fr/about.htm');
    }

    public function testRenameFileNameMovesNumericMetaKey()
    {
        $this->createStaticPage($this->theme, '/404', 'Not Found');
        $this->createStaticPage($this->theme, '/404/help', 'Help', '404');

        $page = Page::load($this->theme, '404');
        $page->renameFileName('not-found');
        $page->save();

        // The subpage stays nested under the renamed page
        $pageList = new PageList($this->theme);
        $this->assertEquals('not-found', $pageList->getPageParent(Page::load($this->theme, '404-help')));
        $this->assertArrayHasKey('404-help', $pageList->getPageSubTree($page));
    }

    public function testRenameFileNameToNumericNameAndBack()
    {
        $page = Page::load($this->theme, 'about');
        $page->renameFileName('2024');
        $page->save();

        $page = Page::load($this->theme, '2024');
        $page->renameFileName('archive');
        $page->save();

        $pageList = new PageList($this->theme);
        $this->assertEquals('archive', $pageList->getPageParent(Page::load($this->theme, 'about-team')));
    }

    public function testFailedRenameKeepsLocaleMirror()
    {
        $page = Page::load($this->theme, 'about');
        $page->renameFileName('company.htm');
        $page->fill(['settings' => ['viewBag' => ['title' => '', 'url' => '/about']]]);

        try {
            $page->save();
            $this->fail('Saving a page without a title should not pass validation.');
        }
        catch (\October\Rain\Halcyon\Exception\ModelException $ex) {
        }

        // Neither the page nor its translation moved
        $this->assertFileExists($this->theme->getPath().'/content/static-pages/about.htm');
        $this->assertFileExists($this->theme->getPath().'/content/static-pages-fr/about.htm');
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages-fr/company.htm');
    }

    public function testRenameOntoExistingPageKeepsLocaleMirror()
    {
        $page = Page::load($this->theme, 'about');
        $page->renameFileName('index.htm');

        try {
            $page->save();
            $this->fail('Renaming a page onto an existing file name should fail.');
        }
        catch (ValidationException $ex) {
        }

        // The translation stays with its own page instead of attaching to the other one
        $this->assertFileExists($this->theme->getPath().'/content/static-pages-fr/about.htm');
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages-fr/index.htm');
        $this->assertEquals('/', Page::load($this->theme, 'index')->getViewBag()->property('url'));
    }

    public function testRenameFileNameNoOpWhenUnchanged()
    {
        $page = Page::load($this->theme, 'about');
        $page->renameFileName('about');

        $this->assertFalse($page->isDirty('fileName'));
    }

    public function testDeletePageRemovesChildrenAndMeta()
    {
        $page = Page::load($this->theme, 'about');
        $deleted = $page->delete();

        sort($deleted);
        $this->assertEquals(['about', 'about-team'], $deleted);
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages/about.htm');
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages/about-team.htm');
        $this->assertFileDoesNotExist($this->theme->getPath().'/content/static-pages-fr/about.htm');
    }

    public function testValidationRequiresTitleAndUrl()
    {
        $page = Page::inTheme($this->theme);
        $page->fill([
            'settings' => [
                'viewBag' => [
                    'title' => '',
                    'url' => '/valid-url',
                ],
            ],
        ]);

        $this->expectException(\October\Rain\Halcyon\Exception\ModelException::class);
        $page->save();
    }

    public function testValidationRejectsMalformedUrl()
    {
        $page = Page::inTheme($this->theme);
        $page->fill([
            'settings' => [
                'viewBag' => [
                    'title' => 'Bad URL',
                    'url' => 'no-leading-slash',
                ],
            ],
        ]);

        $this->expectException(\October\Rain\Halcyon\Exception\ModelException::class);
        $page->save();
    }

    public function testValidationRejectsDuplicateUrl()
    {
        $page = Page::inTheme($this->theme);
        $page->fill([
            'settings' => [
                'viewBag' => [
                    'title' => 'Duplicate',
                    'url' => '/about',
                ],
            ],
        ]);

        $this->expectException(\October\Rain\Halcyon\Exception\ModelException::class);
        $page->save();
    }

    public function testResolveMenuItemForStaticPage()
    {
        $item = new \RainLab\Pages\Classes\MenuItem;
        $item->type = 'static-page';
        $item->reference = 'about';
        $item->nesting = true;

        $result = Page::resolveMenuItem($item, url('/'), $this->theme);

        $this->assertEquals(url('/about'), $result['url']);
        $this->assertFalse($result['isActive']);
        $this->assertCount(1, $result['items']);
        $this->assertEquals('Team', $result['items'][0]['title']);
    }

    public function testResolveMenuItemForAllPagesSkipsHiddenNavigation()
    {
        $item = new \RainLab\Pages\Classes\MenuItem;
        $item->type = 'all-static-pages';

        $result = Page::resolveMenuItem($item, url('/'), $this->theme);
        $titles = array_column($result['items'], 'title');

        $this->assertContains('Home', $titles);
        $this->assertContains('About', $titles);
        $this->assertNotContains('Hidden', $titles);
    }

    public function testGetMenuTypeInfo()
    {
        $info = Page::getMenuTypeInfo('static-page');

        $this->assertTrue($info['nesting']);
        $this->assertTrue($info['dynamicItems']);
        $this->assertArrayHasKey('about', $info['references']);

        $info = Page::getMenuTypeInfo('all-static-pages');
        $this->assertTrue($info['dynamicItems']);
    }
}
