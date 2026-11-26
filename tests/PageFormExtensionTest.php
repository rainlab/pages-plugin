<?php

use RainLab\Pages\Classes\Page;
use RainLab\Pages\Controllers\Index;

require_once __DIR__.'/PagesPluginTestCase.php';

/**
 * PageFormExtensionTest covers fields that plugins add to the static page form
 * with the backend.form.extendFields event
 */
class PageFormExtensionTest extends PagesPluginTestCase
{
    public function testExtensionTabsAreListedWhenOpeningPage()
    {
        $this->extendPageForm([
            'viewBag[revision_at]' => ['tab' => 'Revision', 'label' => 'Revised at', 'type' => 'datepicker'],
            'viewBag[context]' => ['tab' => 'Other', 'label' => 'Context', 'type' => 'dropdown', 'options' => ['common' => 'Common']],
            'viewBag[audience]' => ['tab' => 'Other', 'label' => 'Audience'],
        ]);

        $this->assertSame(['Revision', 'Other'], $this->openPageTabs('about'));
    }

    public function testExtensionTabsFollowLayoutSyntaxTabs()
    {
        $this->makeBlocksPage();

        $this->extendPageForm([
            'viewBag[revision_at]' => ['tab' => 'Revision', 'label' => 'Revised at'],
            'viewBag[blocks_note]' => ['tab' => 'Blocks', 'label' => 'Blocks note'],
        ]);

        $this->assertSame(['Blocks', 'Revision'], $this->openPageTabs('blocks-page'));
    }

    public function testExtensionFieldWithoutTabJoinsFieldsTab()
    {
        $this->extendPageForm([
            'viewBag[context]' => ['label' => 'Context'],
        ]);

        $this->assertSame(['Fields'], $this->openPageTabs('about'));
        $this->assertSame(['viewBag[context]'], $this->listTabFieldNames('about', 'Fields'));
    }

    public function testPageWithoutExtensionsHasNoTabs()
    {
        $this->assertSame([], $this->openPageTabs('about'));
    }

    public function testTabShowsOnlyItsOwnExtensionFields()
    {
        $this->extendPageForm([
            'viewBag[revision_at]' => ['tab' => 'Revision', 'label' => 'Revised at'],
            'viewBag[context]' => ['tab' => 'Other', 'label' => 'Context'],
        ]);

        $widget = $this->makeTabWidget('about', 'Revision');
        $html = $widget->render(['useContainer' => false]);

        $this->assertSame(['viewBag[revision_at]'], array_keys($widget->getFields()));
        $this->assertStringContainsString('syntaxFields[viewBag][revision_at]', $html);
        $this->assertStringNotContainsString('syntaxFields[viewBag][context]', $html);

        // The editor provides the tab, so the form shows the field without its own tab strip
        $this->assertStringNotContainsString('data-control="tab"', $html);
    }

    public function testTabShowsSyntaxFieldsWithExtensionFieldsOfSameTab()
    {
        $this->makeBlocksPage();

        $this->extendPageForm([
            'viewBag[blocks_note]' => ['tab' => 'Blocks', 'label' => 'Blocks note'],
            'viewBag[revision_at]' => ['tab' => 'Revision', 'label' => 'Revised at'],
        ]);

        $this->assertSame(
            ['viewBag[sections]', 'viewBag[blocks_note]'],
            $this->listTabFieldNames('blocks-page', 'Blocks')
        );

        $this->assertSame(['viewBag[revision_at]'], $this->listTabFieldNames('blocks-page', 'Revision'));
    }

    public function testSecondaryTabFieldsGetAnEditorTab()
    {
        Event::listen('backend.form.extendFields', function ($widget) {
            if ($widget->model instanceof Page && !$widget->isNested) {
                $widget->addSecondaryTabFields([
                    'viewBag[summary]' => ['tab' => 'Summary', 'label' => 'Summary', 'type' => 'textarea'],
                ]);
            }
        });

        $this->assertSame(['Summary'], $this->openPageTabs('about'));
        $this->assertSame(['viewBag[summary]'], $this->listTabFieldNames('about', 'Summary'));
    }

    public function testExtensionFieldShowsSavedValue()
    {
        $this->putViewBagValue('about', 'context', 'special');

        $this->extendPageForm([
            'viewBag[context]' => ['tab' => 'Other', 'label' => 'Context'],
        ]);

        $widget = $this->makeTabWidget('about', 'Other');

        $this->assertSame('special', $widget->getField('viewBag[context]')->value);
    }

    public function testExtensionFieldValuesAreSaved()
    {
        $this->extendPageForm([
            'viewBag[revision_at]' => ['tab' => 'Revision', 'label' => 'Revised at'],
            'viewBag[context]' => ['tab' => 'Other', 'label' => 'Context'],
        ]);

        $result = $this->savePage('about', [
            'syntaxFields' => ['viewBag' => ['revision_at' => '2026-11-26 10:00:00', 'context' => 'special']],
        ]);

        $viewBag = Page::load($this->theme, 'about')->getViewBag()->getProperties();

        $this->assertSame('2026-11-26 10:00:00', $viewBag['revision_at']);
        $this->assertSame('special', $viewBag['context']);
        $this->assertSame(['Revision', 'Other'], array_column($result['syntaxFieldGroups'], 'title'));
    }

    public function testSavingWithoutOpeningTabKeepsExtensionValues()
    {
        $this->putViewBagValue('about', 'context', 'special');

        $this->extendPageForm([
            'viewBag[context]' => ['tab' => 'Other', 'label' => 'Context'],
        ]);

        // The document carries the whole view bag, no tab form was loaded
        $this->savePage('about', [], ['context' => 'special']);

        $this->assertSame('special', Page::load($this->theme, 'about')->getViewBag()->property('context'));
    }

    /**
     * extendPageForm adds tab fields to the page form the way a plugin does
     */
    protected function extendPageForm(array $fields): void
    {
        Event::listen('backend.form.extendFields', function ($widget) use ($fields) {
            if (
                !$widget->getController() instanceof Index ||
                !$widget->model instanceof Page
            ) {
                return;
            }

            $widget->addTabFields($fields);
        });
    }

    /**
     * putViewBagValue stores a view bag value in a page file
     */
    protected function putViewBagValue(string $path, string $name, $value): void
    {
        $page = Page::load($this->theme, $path);
        $viewBag = $page->getViewBag()->getProperties();

        $page->fill(['settings' => ['viewBag' => [$name => $value] + $viewBag]]);
        $page->save();
    }

    /**
     * makeBlocksPage saves a page on the layout that has a syntax field in a Blocks tab
     */
    protected function makeBlocksPage(): Page
    {
        $page = Page::inTheme($this->theme);
        $page->fill([
            'settings' => [
                'viewBag' => [
                    'title' => 'Blocks Page',
                    'url' => '/blocks-page',
                    'layout' => 'blocks',
                ],
            ],
            'markup' => '<p>Blocks</p>',
        ]);
        $page->save();

        return $page;
    }

    /**
     * openPageTabs opens a page in the editor and returns its field tab titles
     */
    protected function openPageTabs(string $path): array
    {
        $this->swapPost(['documentData' => ['key' => $path]]);

        $result = $this->invokeCommand('openPageDocument');

        return array_column($result['document']['syntaxFieldGroups'], 'title');
    }

    /**
     * makeTabWidget builds the form shown in one editor tab of a page
     */
    protected function makeTabWidget(string $path, string $tab)
    {
        return self::callProtectedMethod(new Index, 'makeSyntaxFieldsWidget', [$path, $tab]);
    }

    /**
     * listTabFieldNames returns the field names rendered in one editor tab of a page
     */
    protected function listTabFieldNames(string $path, string $tab): array
    {
        $widget = $this->makeTabWidget($path, $tab);

        $this->assertFalse($widget->getTab('primary')->hasFields());
        $this->assertFalse($widget->getTab('secondary')->hasFields());

        return array_keys($widget->getTab('outside')->getAllFields());
    }

    /**
     * savePage saves a page through the editor with the given tab form postback
     */
    protected function savePage(string $path, array $postback, array $settings = []): array
    {
        $page = Page::load($this->theme, $path);
        $viewBag = $page->getViewBag()->getProperties();

        $this->swapPost([
            'documentData' => [
                'fileName' => $path,
                'markup' => $page->markup,
                'settings' => $settings + [
                    'title' => $viewBag['title'],
                    'url' => $viewBag['url'],
                    'layout' => $viewBag['layout'],
                ],
                'syntaxFormData' => $postback,
                'syntaxFormAlias' => 'pagesSyntaxForm1',
            ],
            'documentMetadata' => ['path' => $path, 'mtime' => $page->mtime],
        ]);

        return $this->invokeCommand('savePageDocument');
    }
}
