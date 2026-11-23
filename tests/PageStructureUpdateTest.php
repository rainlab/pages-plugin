<?php

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * PageStructureUpdateTest covers saving a reordered page tree from the editor
 */
class PageStructureUpdateTest extends PagesPluginTestCase
{
    public function testStructureUpdateReordersAndNestsPages()
    {
        $this->updatePageStructure([
            'hidden-page' => [],
            'about' => [
                'about-team' => [],
                'sidebar-page' => [],
            ],
            'index' => [],
        ]);

        $this->assertSame([
            'hidden-page' => [],
            'about' => [
                'about-team' => [],
                'sidebar-page' => [],
            ],
            'index' => [],
        ], $this->readPageStructure());
    }

    public function testStructureUpdateKeepsPagesMissingFromPostedTree()
    {
        // Pages created after the posted tree was loaded in the browser
        $this->createStaticPage($this->theme, '/contact');
        $this->createStaticPage($this->theme, '/about/careers', 'Careers', 'about');

        $this->updatePageStructure([
            'hidden-page' => [],
            'index' => [],
            'about' => [
                'about-team' => [],
            ],
            'sidebar-page' => [],
        ]);

        $this->assertSame([
            'hidden-page' => [],
            'index' => [],
            'about' => [
                'about-team' => [],
                'about-careers' => [],
            ],
            'sidebar-page' => [],
            'contact' => [],
        ], $this->readPageStructure());
    }

    public function testStructureUpdateKeepsMissingPageUnderMovedParent()
    {
        $this->createStaticPage($this->theme, '/about/careers', 'Careers', 'about');

        // The posted tree nests the parent somewhere else
        $this->updatePageStructure([
            'index' => [
                'about' => [
                    'about-team' => [],
                ],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ]);

        $this->assertSame([
            'index' => [
                'about' => [
                    'about-team' => [],
                    'about-careers' => [],
                ],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ], $this->readPageStructure());
    }

    public function testStructureUpdateKeepsMissingPageWithItsSubpages()
    {
        $this->createStaticPage($this->theme, '/services', 'Services');
        $this->createStaticPage($this->theme, '/services/web', 'Web', 'services');

        $this->updatePageStructure([
            'index' => [],
            'about' => [
                'about-team' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ]);

        $this->assertSame(['services-web' => []], array_get($this->readPageStructure(), 'services'));
    }

    public function testStructureUpdateKeepsNumericFileNames()
    {
        $this->createStaticPage($this->theme, '/404', 'Not Found');

        $this->updatePageStructure([
            '404' => [],
            'index' => [],
            'about' => [
                'about-team' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ]);

        $this->assertSame(
            ['404', 'index', 'about', 'hidden-page', 'sidebar-page'],
            array_map('strval', array_keys($this->readPageStructure()))
        );
    }

    public function testStructureUpdateDropsUnknownPages()
    {
        $this->updatePageStructure([
            'index' => [],
            'ghost' => [],
            'about' => [
                'about-team' => [],
                'phantom' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ]);

        $this->assertSame([
            'index' => [],
            'about' => [
                'about-team' => [],
            ],
            'hidden-page' => [],
            'sidebar-page' => [],
        ], $this->readPageStructure());
    }

    public function testStructureUpdateRefusesEmptyStructure()
    {
        $this->expectException(SystemException::class);

        $this->updatePageStructure([]);
    }

    /**
     * updatePageStructure posts a page tree the way the editor does, as a JSON string
     */
    protected function updatePageStructure(array $structure)
    {
        $this->swapPost(['documentData' => ['structure' => json_encode($structure)]]);

        return $this->invokeCommand('updatePageStructure');
    }

    /**
     * readPageStructure returns the page hierarchy stored in the fixture theme
     */
    protected function readPageStructure(): array
    {
        $config = Yaml::parse(File::get($this->theme->getPath().'/meta/static-pages.yaml'));

        return $config['static-pages'];
    }
}
