<?php

use Cms\Classes\Theme;
use RainLab\Pages\Classes\Page;
use RainLab\Pages\Classes\PageList;

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * PageListChildThemeTest covers static page structure merging across theme layers, so a
 * child theme inherits the parent's page hierarchy and overlays its own changes.
 */
class PageListChildThemeTest extends PagesPluginTestCase
{
    /**
     * @var \Cms\Classes\Theme childTheme fixture instance
     */
    protected $childTheme;

    /**
     * @var array childSnapshot of child fixture file contents, keyed by absolute path
     */
    protected $childSnapshot = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->childTheme = Theme::load('test-child');
        $this->childTheme->registerHalcyonDatasource();

        $this->childSnapshot = [];
        foreach (File::allFiles($this->childTheme->getPath()) as $file) {
            $this->childSnapshot[$file->getPathname()] = File::get($file->getPathname());
        }
    }

    public function tearDown(): void
    {
        // Restore any child fixture files a structural-edit test wrote.
        foreach (File::allFiles($this->childTheme->getPath()) as $file) {
            if (!array_key_exists($file->getPathname(), $this->childSnapshot)) {
                File::delete($file->getPathname());
            }
        }
        foreach ($this->childSnapshot as $path => $contents) {
            if (!File::exists($path) || File::get($path) !== $contents) {
                File::put($path, $contents);
            }
        }

        parent::tearDown();
    }

    public function testChildInheritsParentPageFiles()
    {
        $pageList = new PageList($this->childTheme);

        $fileNames = $pageList->listPages(true)->map(function($page) {
            return $page->getBaseFileName();
        })->all();

        // The child sees its own pages plus the parent's, with the child winning on overlap.
        $this->assertContains('child-only', $fileNames);
        $this->assertContains('sidebar-page', $fileNames);
        $this->assertContains('about', $fileNames);
    }

    public function testChildOverridesParentPageContent()
    {
        $page = Page::load($this->childTheme, 'about');

        $this->assertEquals('About (child override)', $page->getViewBag()->property('title'));
    }

    public function testMergedTreeResurfacesParentOnlyPages()
    {
        $pageList = new PageList($this->childTheme);
        $tree = $pageList->getPageTree(true);

        $names = [];
        $collect = function($nodes) use (&$collect, &$names) {
            foreach ($nodes as $node) {
                $names[] = $node->page->getBaseFileName();
                $collect($node->subpages);
            }
        };
        $collect($tree);

        // Parent-only pages (absent from the child's own static-pages.yaml) still appear.
        $this->assertContains('sidebar-page', $names);
        $this->assertContains('hidden-page', $names);
        // Child-only page appears too.
        $this->assertContains('child-only', $names);
        // The overridden page keeps its nested child.
        $this->assertContains('about-team', $names);
    }

    public function testMergedGetPageParentSpansLayers()
    {
        $pageList = new PageList($this->childTheme);

        // about-team is nested under about in the child structure.
        $child = Page::load($this->childTheme, 'about-team');
        $this->assertEquals('about', $pageList->getPageParent($child));
    }

    public function testStructuralEditKeepsParentPagesVisible()
    {
        $pageList = new PageList($this->childTheme);

        // A structural change writes only the child's static-pages.yaml.
        $page = Page::load($this->childTheme, 'about');
        $pageList->renameKey('about', 'company');

        // Re-reading merges the parent again, so parent-only pages are not dropped and
        // the rename is reflected.
        $freshList = new PageList($this->childTheme);
        $tree = $freshList->getPageTree(true);

        $names = [];
        $collect = function($nodes) use (&$collect, &$names) {
            foreach ($nodes as $node) {
                $names[] = $node->page->getBaseFileName();
                $collect($node->subpages);
            }
        };
        $collect($tree);

        $this->assertContains('sidebar-page', $names);
        $this->assertContains('hidden-page', $names);
    }

    public function testCreatePageAvoidsParentPageFileName()
    {
        // The URL differs from the parent's /sidebar-page but slugs to the same file name
        $page = $this->createStaticPage($this->childTheme, '/sidebar/page', 'Child Page');

        $this->assertEquals('sidebar-page-2.htm', $page->fileName);

        // The parent's page is still reachable from the child theme
        $inherited = Page::load($this->childTheme, 'sidebar-page');
        $this->assertEquals('/sidebar-page', $inherited->getViewBag()->property('url'));
    }

    public function testChildStructureDecidesPageOrder()
    {
        $structure = [
            'child-only' => [],
            'sidebar-page' => [],
            'about' => [
                'about-team' => [],
            ],
            'index' => [],
            'hidden-page' => [],
        ];

        $this->putChildStructure($structure);

        $this->assertSame($structure, $this->readChildTree());
    }

    public function testParentOnlyPageFollowsItsParentSibling()
    {
        // index and hidden-page are listed by the parent theme only
        $this->putChildStructure([
            'child-only' => [],
            'sidebar-page' => [],
            'about' => [
                'about-team' => [],
            ],
        ]);

        $this->assertSame([
            'index' => [],
            'child-only' => [],
            'sidebar-page' => [],
            'about' => [
                'about-team' => [],
            ],
            'hidden-page' => [],
        ], $this->readChildTree());
    }

    public function testParentOnlySubpageStaysUnderMovedParent()
    {
        // about-team is listed by the parent theme only, under about
        $this->putChildStructure([
            'index' => [
                'about' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
            'child-only' => [],
        ]);

        $this->assertSame([
            'index' => [
                'about' => [
                    'about-team' => [],
                ],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
            'child-only' => [],
        ], $this->readChildTree());
    }

    public function testPageNestedByChildIsListedOnce()
    {
        $structure = [
            'index' => [],
            'about' => [
                'about-team' => [],
                'sidebar-page' => [],
            ],
            'hidden-page' => [],
            'child-only' => [],
        ];

        $this->putChildStructure($structure);

        $this->assertSame($structure, $this->readChildTree());
    }

    public function testPageMovedToTopLevelByChildIsListedOnce()
    {
        $structure = [
            'index' => [],
            'about' => [],
            'about-team' => [],
            'hidden-page' => [],
            'sidebar-page' => [],
            'child-only' => [],
        ];

        $this->putChildStructure($structure);

        $this->assertSame($structure, $this->readChildTree());
    }

    public function testCreatePageKeepsChildOrder()
    {
        $this->putChildStructure([
            'child-only' => [],
            'sidebar-page' => [],
            'about' => [
                'about-team' => [],
            ],
            'index' => [],
            'hidden-page' => [],
        ]);

        $this->createStaticPage($this->childTheme, '/contact');

        $this->assertSame([
            'child-only' => [],
            'sidebar-page' => [],
            'about' => [
                'about-team' => [],
            ],
            'index' => [],
            'hidden-page' => [],
            'contact' => [],
        ], $this->readChildTree());
    }

    public function testPageListedTwiceIsShownOnce()
    {
        // Earlier versions saved a re-nested page at both positions
        $this->putChildStructure([
            'index' => [],
            'about' => [
                'about-team' => [],
                'sidebar-page' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
            'child-only' => [],
        ]);

        $this->assertSame([
            'index' => [],
            'about' => [
                'about-team' => [],
                'sidebar-page' => [],
            ],
            'hidden-page' => [],
            'child-only' => [],
        ], $this->readChildTree());
    }

    public function testPageListedTwiceKeepsChildPositionOverParentPosition()
    {
        // The copy at the parent theme's position comes first in the file
        $this->putChildStructure([
            'index' => [],
            'about' => [
                'about-team' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
            'child-only' => [
                'about' => [],
            ],
        ]);

        $this->assertSame([
            'index' => [],
            'hidden-page' => [],
            'sidebar-page' => [],
            'child-only' => [
                'about' => [
                    'about-team' => [],
                ],
            ],
        ], $this->readChildTree());
    }

    public function testPageListedTwiceKeepsSubpagesOfBothPositions()
    {
        $this->putChildStructure([
            'index' => [],
            'about' => [
                'about-team' => [],
            ],
            'hidden-page' => [
                'about' => [
                    'child-only' => [],
                ],
            ],
            'sidebar-page' => [],
        ]);

        $this->assertSame([
            'index' => [],
            'hidden-page' => [
                'about' => [
                    'about-team' => [],
                    'child-only' => [],
                ],
            ],
            'sidebar-page' => [],
        ], $this->readChildTree());
    }

    public function testPageListedInsideItselfStaysInTree()
    {
        $this->putChildStructure([
            'index' => [],
            'about' => [
                'child-only' => [
                    'about' => [],
                ],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ]);

        $this->assertSame([
            'index' => [],
            'about' => [
                'about-team' => [],
                'child-only' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ], $this->readChildTree());
    }

    /**
     * putChildStructure saves a page hierarchy to the child theme
     */
    protected function putChildStructure(array $structure): void
    {
        (new PageList($this->childTheme))->updateStructure($structure);
    }

    /**
     * readChildTree returns the child theme page tree as nested file names
     */
    protected function readChildTree(): array
    {
        $names = function($nodes) use (&$names) {
            $result = [];

            foreach ($nodes as $node) {
                $result[$node->page->getBaseFileName()] = $names($node->subpages);
            }

            return $result;
        };

        return $names((new PageList($this->childTheme))->getPageTree(true));
    }
}
