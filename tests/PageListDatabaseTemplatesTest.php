<?php

use RainLab\Pages\Classes\Page;
use RainLab\Pages\Classes\PageList;
use October\Rain\Halcyon\Datasource\DbDatasource;

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * PageListDatabaseTemplatesTest covers the page hierarchy stored in the database template layer.
 */
class PageListDatabaseTemplatesTest extends PagesPluginTestCase
{
    /**
     * @var string structureFilePath of the fixture theme's static-pages.yaml on disk
     */
    protected $structureFilePath;

    /**
     * setUp enables the database layer and stores a structure that differs from the file
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->enableDatabaseTemplates();

        $this->structureFilePath = $this->theme->getPath().'/meta/static-pages.yaml';

        (new DbDatasource('test', 'cms_theme_templates'))->insert('meta', 'static-pages', 'yaml', Yaml::render([
            'static-pages' => [
                'index' => [],
                'about' => [
                    'about-team' => [],
                    'sidebar-page' => [],
                ],
                'hidden-page' => [],
            ],
        ]));
    }

    public function testPageTreeReadsDatabaseStructure()
    {
        $pageList = new PageList($this->theme);
        $tree = $pageList->getPageTree(true);

        $this->assertCount(3, $tree);
        $this->assertEquals('about', $tree[1]->page->getBaseFileName());
        $this->assertCount(2, $tree[1]->subpages);
        $this->assertEquals('sidebar-page', $tree[1]->subpages[1]->page->getBaseFileName());

        $page = Page::load($this->theme, 'sidebar-page');
        $this->assertEquals('about', $pageList->getPageParent($page));
        $this->assertArrayHasKey('sidebar-page', $pageList->getPageSubTree(Page::load($this->theme, 'about')));
    }

    public function testStructuralEditKeepsDatabaseStructure()
    {
        $fileContents = File::get($this->structureFilePath);

        $pageList = new PageList($this->theme);
        $pageList->removeSubtree(Page::load($this->theme, 'hidden-page'));

        $freshList = new PageList($this->theme);
        $page = Page::load($this->theme, 'sidebar-page');
        $this->assertEquals('about', $freshList->getPageParent($page));

        $names = array_map(function($node) {
            return $node->page->getBaseFileName();
        }, $freshList->getPageTree(true));
        $this->assertEquals(['index', 'about'], $names);

        // Writes land in the database layer, leaving the file untouched.
        $this->assertEquals($fileContents, File::get($this->structureFilePath));
    }
}
