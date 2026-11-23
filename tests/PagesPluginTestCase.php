<?php

use Cms\Classes\Theme;
use System\Classes\SiteManager;
use System\Classes\SiteCollection;
use System\Models\SiteDefinition;
use RainLab\Pages\Classes\Page;
use RainLab\Pages\Classes\Router;
use RainLab\Pages\Classes\PageList;
use RainLab\Pages\Classes\EditorExtension;
use RainLab\Pages\Controllers\Index;
use October\Rain\Halcyon\Datasource\DbDatasource;

/**
 * PagesPluginTestCase is the base class for the plugin test suite. It activates
 * the fixture theme and restores any theme files modified during a test.
 */
abstract class PagesPluginTestCase extends PluginTestCase
{
    /**
     * @var \Cms\Classes\Theme theme fixture instance
     */
    protected $theme;

    /**
     * @var array themeSnapshot of fixture file contents, keyed by absolute path
     */
    protected $themeSnapshot = [];

    /**
     * @var bool themeSnapshotComplete guards against restoring from a snapshot
     * that failed part-way, which would wrongly delete unrecorded fixture files
     */
    protected $themeSnapshotComplete = false;

    /**
     * @var bool databaseTemplatesEnabled is set while the fixture theme uses the database layer
     */
    protected $databaseTemplatesEnabled = false;

    /**
     * setUp the test case
     */
    public function setUp(): void
    {
        parent::setUp();

        Config::set('cms.active_theme', 'test');
        Event::forget('cms.theme.getActiveTheme');
        Theme::resetCache();
        Page::unsetModelValidator();
        \RainLab\Pages\Classes\Menu::unsetModelValidator();

        $this->theme = Theme::load('test');
        $this->resetPluginCaches();
        $this->snapshotThemeFiles();
    }

    /**
     * tearDown the test case
     */
    public function tearDown(): void
    {
        $this->restoreThemeFiles();
        $this->resetPluginCaches();

        if ($this->databaseTemplatesEnabled) {
            $this->disableDatabaseTemplates();
        }

        parent::tearDown();
    }

    /**
     * enableDatabaseTemplates registers the fixture theme again with the database layer on top
     */
    protected function enableDatabaseTemplates(): void
    {
        $this->databaseTemplatesEnabled = true;

        Config::set('cms.database_templates', true);
        DbDatasource::clearCache('test', 'cms_theme_templates');
        $this->forgetThemeDatasource();
        $this->theme->registerHalcyonDatasource();
    }

    /**
     * disableDatabaseTemplates restores the file-only datasource
     */
    protected function disableDatabaseTemplates(): void
    {
        $this->databaseTemplatesEnabled = false;

        DbDatasource::clearCache('test', 'cms_theme_templates');
        $this->forgetThemeDatasource();
        Config::set('cms.database_templates', false);
    }

    /**
     * forgetThemeDatasource drops the fixture theme datasource so it registers again with the current config
     */
    protected function forgetThemeDatasource(): void
    {
        $resolver = App::make('halcyon');
        $property = new ReflectionProperty($resolver, 'datasources');
        $datasources = $property->getValue($resolver);
        unset($datasources['test']);
        $property->setValue($resolver, $datasources);
    }

    /**
     * createStaticPage saves a new page in a theme, named from its URL
     */
    protected function createStaticPage(Theme $theme, string $url, string $title = 'New Page', ?string $parentFileName = null): Page
    {
        $page = Page::inTheme($theme);
        $page->parentFileName = $parentFileName;
        $page->fill([
            'settings' => [
                'viewBag' => [
                    'title' => $title,
                    'url' => $url,
                    'layout' => 'default',
                ],
            ],
            'markup' => '<p>New page content</p>',
        ]);
        $page->save();

        return $page;
    }

    /**
     * resetPluginCaches clears static caches held between requests
     */
    protected function resetPluginCaches()
    {
        (new Router($this->theme))->clearCache();
        Page::clearMenuCache($this->theme);
        \RainLab\Pages\Classes\Controller::forgetInstance();

        $this->resetStaticProperty(Page::class, 'menuTreeCache', null);
        $this->resetStaticProperty(PageList::class, 'configCache', false);
        $this->resetStaticProperty(PageList::class, 'structureCache', false);
    }

    /**
     * swapPost installs a POST request so post() and the larajax request read the payload
     */
    protected function swapPost(array $data): void
    {
        $request = \Illuminate\Http\Request::create('/', 'POST', $data);
        app()->instance('request', $request);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
    }

    /**
     * invokeCommand calls a protected editor extension command handler
     */
    protected function invokeCommand(string $name): mixed
    {
        return self::callProtectedMethod(new EditorExtension, $name, [new Index]);
    }

    /**
     * setUpSites installs a site fixture built from the given site attributes
     */
    protected function setUpSites(array $definitions): void
    {
        $sites = Model::unguarded(function() use ($definitions) {
            return new SiteCollection(array_map(function($attributes) {
                return new SiteDefinition($attributes);
            }, $definitions));
        });

        $this->setProtectedProperty(SiteManager::instance(), 'sites', $sites);
    }

    /**
     * resetStaticProperty forces a static property back to its initial value
     */
    protected function resetStaticProperty(string $class, string $property, $value)
    {
        $reflection = new ReflectionProperty($class, $property);
        $reflection->setAccessible(true);
        $reflection->setValue(null, $value);
    }

    /**
     * snapshotThemeFiles records the fixture theme contents
     */
    protected function snapshotThemeFiles()
    {
        $this->themeSnapshot = [];
        $this->themeSnapshotComplete = false;

        foreach (File::allFiles($this->theme->getPath()) as $file) {
            $this->themeSnapshot[$file->getPathname()] = $this->readWithRetry($file->getPathname());
        }

        $this->themeSnapshotComplete = true;
    }

    /**
     * restoreThemeFiles reverts the fixture theme to its recorded state
     */
    protected function restoreThemeFiles()
    {
        if (!$this->themeSnapshot || !$this->themeSnapshotComplete) {
            return;
        }

        foreach (File::allFiles($this->theme->getPath()) as $file) {
            if (!array_key_exists($file->getPathname(), $this->themeSnapshot)) {
                $this->deleteWithRetry($file->getPathname());
            }
        }

        foreach ($this->themeSnapshot as $path => $contents) {
            if (!File::exists($path) || file_get_contents($path) !== $contents) {
                File::put($path, $contents);
            }
        }
    }

    /**
     * readWithRetry reads a file, retrying while external processes hold a lock
     */
    protected function readWithRetry(string $path): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $contents = @file_get_contents($path);
            if ($contents !== false) {
                return $contents;
            }

            usleep(100000);
            clearstatcache(true, $path);
        }

        throw new RuntimeException('Unable to read theme fixture file: '.$path);
    }

    /**
     * deleteWithRetry deletes a file, retrying while external processes hold a lock
     */
    protected function deleteWithRetry(string $path)
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            File::delete($path);
            clearstatcache(true, $path);

            if (!File::exists($path)) {
                return;
            }

            usleep(100000);
        }
    }
}
