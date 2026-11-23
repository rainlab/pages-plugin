<?php

use Cms\Classes\Theme;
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

        Config::set('cms.database_templates', true);
        DbDatasource::clearCache('test', 'cms_theme_templates');
        $this->forgetRegisteredDatasource('test');
        $this->theme->registerHalcyonDatasource();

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

    /**
     * tearDown restores the file-only datasource
     */
    public function tearDown(): void
    {
        DbDatasource::clearCache('test', 'cms_theme_templates');
        $this->forgetRegisteredDatasource('test');
        Config::set('cms.database_templates', false);

        parent::tearDown();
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

    /**
     * forgetRegisteredDatasource drops a theme datasource so it registers again with the current config
     */
    protected function forgetRegisteredDatasource(string $name): void
    {
        $resolver = App::make('halcyon');
        $property = new ReflectionProperty($resolver, 'datasources');
        $datasources = $property->getValue($resolver);
        unset($datasources[$name]);
        $property->setValue($resolver, $datasources);
    }
}
