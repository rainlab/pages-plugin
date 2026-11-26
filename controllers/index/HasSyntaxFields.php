<?php namespace RainLab\Pages\Controllers\Index;

use Site;
use Cms\Classes\Theme;
use RainLab\Pages\Classes\Page as StaticPage;

/**
 * HasSyntaxFields hosts a Form widget island for a page's layout syntax fields.
 *
 * Syntax fields (repeater, mediafinder, custom widgets) have no Vue equivalent, so they are
 * rendered by a real Backend\Widgets\Form embedded in the Vue editor via AJAX.
 */
trait HasSyntaxFields
{
    /**
     * @var \Backend\Widgets\Form syntaxFieldsWidget cache for the current request.
     */
    protected $syntaxFieldsWidget;

    /**
     * makeSyntaxFieldsWidget builds the Form widget for a page's layout syntax fields.
     * When $tab is given only the fields assigned to that tab are included, so each
     * editor tab hosts its own island.
     */
    protected function makeSyntaxFieldsWidget($path, $tab = null)
    {
        if ($this->syntaxFieldsWidget !== null) {
            return $this->syntaxFieldsWidget;
        }

        $theme = Theme::getEditTheme();
        $page = StaticPage::load($theme, $path);
        if (!$page) {
            return null;
        }

        // Overlay the translated mirror so syntax fields show that locale's values
        $page->applySiteContext(Site::getSiteFromContext());

        $config = $this->makeConfig(['fields' => []]);
        $config->model = $page;
        $config->alias = $this->getSyntaxFieldsAlias();
        $config->arrayName = 'syntaxFields';
        $config->context = $page->exists ? 'update' : 'create';

        $widget = $this->makeWidget(\Backend\Widgets\Form::class, $config);

        $syntaxFieldNames = [];
        $widget->bindEvent('form.extendFieldsBefore', function () use ($widget, $page, $tab, &$syntaxFieldNames) {
            $syntaxFieldNames = $this->addPageSyntaxFields($widget, $page, $tab);
        });

        $widget->bindToController();

        if ($tab !== null) {
            $this->showExtensionFieldsForTab($widget, $syntaxFieldNames, $tab);
        }

        return $this->syntaxFieldsWidget = $widget;
    }

    /**
     * showExtensionFieldsForTab keeps the fields that form extensions added for the given
     * editor tab, below the syntax fields and without a tab strip, and removes the others.
     */
    protected function showExtensionFieldsForTab($formWidget, array $syntaxFieldNames, $tab)
    {
        $sections = $formWidget->getTabs();

        foreach ($formWidget->getFields() as $fieldName => $field) {
            if (in_array($fieldName, $syntaxFieldNames)) {
                continue;
            }

            if ((trim((string) $field->tab) ?: "Fields") !== $tab) {
                $formWidget->removeField($fieldName);
                continue;
            }

            $sections->primary->removeField($fieldName);
            $sections->secondary->removeField($fieldName);
            $sections->outside->addField($fieldName, $field);
        }
    }

    /**
     * listExtensionFieldTabs returns the editor tab names of the fields that form extensions
     * add to a page, where fields without a tab belong to the "Fields" group.
     */
    public function listExtensionFieldTabs($page): array
    {
        $config = $this->makeConfig(['fields' => []]);
        $config->model = $page;
        $config->alias = 'pagesSyntaxTabs';
        $config->arrayName = 'syntaxFields';
        $config->context = $page->exists ? 'update' : 'create';

        $widget = $this->makeWidget(\Backend\Widgets\Form::class, $config);
        $widget->bindToController();

        $tabs = [];
        foreach ($widget->getFields() as $field) {
            $tabs[] = trim((string) $field->tab) ?: "Fields";
        }

        return array_values(array_unique($tabs));
    }

    /**
     * addPageSyntaxFields injects the layout syntax fields into the form widget and returns
     * the names of the fields it added.
     *
     * When $tab is provided, only fields whose config tab matches are added (fields without
     * a tab belong to the "Fields" group).
     */
    protected function addPageSyntaxFields($formWidget, $page, $tab = null)
    {
        $fields = $page->listLayoutSyntaxFields();
        $fieldNames = [];

        foreach ($fields as $fieldCode => $fieldConfig) {
            if ($fieldConfig['type'] === 'fileupload') {
                continue;
            }

            if ($tab !== null) {
                $fieldTab = trim((string) ($fieldConfig['tab'] ?? '')) ?: "Fields";
                if ($fieldTab !== $tab) {
                    continue;
                }
            }

            if (in_array($fieldConfig['type'], ['repeater', 'nestedform'])) {
                if (empty($fieldConfig['form']) || !is_string($fieldConfig['form'])) {
                    $repeaterFields = array_get($fieldConfig, 'fields', []);
                    $fieldConfig['form']['fields'] = $repeaterFields;
                    unset($fieldConfig['fields']);
                }
            }

            // Drop the tab hint so the island doesn't render its own tab strip; the editor
            // provides the tab.
            unset($fieldConfig['tab']);

            $formWidget->addFields(['viewBag[' . $fieldCode . ']' => $fieldConfig]);
            $fieldNames[] = 'viewBag[' . $fieldCode . ']';
        }

        return $fieldNames;
    }

    /**
     * getSyntaxFieldsAlias returns the client-supplied form alias. Each open page
     * document uses its own alias so the generated field ids are unique, keeping
     * checkbox labels bound to their own document's inputs. The alias also rides
     * along on nested widget AJAX requests via the pagesSyntaxAlias hidden field.
     */
    protected function getSyntaxFieldsAlias(): string
    {
        $alias = preg_replace('/[^a-zA-Z0-9]/', '', (string) (post('formAlias') ?: post('pagesSyntaxAlias')));

        return strlen($alias) ? $alias : 'pagesSyntaxForm';
    }

    /**
     * processSyntaxFieldPostback runs the raw island postback through the Form widget so each
     * nested widget's getSaveValue() applies, matching how a native backend form saves.
     *
     * The Vue editor issues its save over the command bus rather than submitting the island
     * form, so the raw island inputs are forwarded verbatim as $postback (repeater indexes,
     * group markers and _loaded flags included). They are merged into the request so the
     * rebuilt Form widget and its nested widgets read them as genuine postback data, then the
     * processed viewBag is extracted via getSaveData(). Returns the given $fallback when no
     * postback is available, or the page has no syntax fields.
     */
    public function processSyntaxFieldPostback($path, $postback, array $fallback, $alias = null): array
    {
        if (!is_array($postback) || !$postback) {
            return $fallback;
        }

        // Nested widgets (repeater items) re-read their values from the request during save,
        // so the raw postback must be present there, keyed by the widget's array name.
        request()->merge($postback);

        $widget = $this->buildSyntaxFieldsSaveWidget($path, $alias);
        if (!$widget) {
            return $fallback;
        }

        return (array) array_get($widget->getSaveData(), 'viewBag', $fallback);
    }

    /**
     * buildSyntaxFieldsSaveWidget builds a Form widget carrying every syntax field for a page,
     * regardless of tab, for processing posted values on save. The alias matches the rendered
     * island so nested repeater postback markers (for example {alias}Form0_loaded) resolve. It
     * bypasses the per-request widget cache so a tab-scoped island bound earlier in the request
     * is not reused.
     */
    protected function buildSyntaxFieldsSaveWidget($path, $alias = null)
    {
        $theme = Theme::getEditTheme();
        $page = StaticPage::load($theme, $path);
        if (!$page) {
            return null;
        }

        $page->applySiteContext(Site::getSiteFromContext());

        $alias = preg_replace('/[^a-zA-Z0-9]/', '', (string) $alias);

        $config = $this->makeConfig(['fields' => []]);
        $config->model = $page;
        $config->alias = strlen($alias) ? $alias : $this->getSyntaxFieldsAlias();
        $config->arrayName = 'syntaxFields';
        $config->context = $page->exists ? 'update' : 'create';

        $widget = $this->makeWidget(\Backend\Widgets\Form::class, $config);

        $widget->bindEvent('form.extendFieldsBefore', function () use ($widget, $page) {
            $this->addPageSyntaxFields($widget, $page, null);
        });

        $widget->bindToController();

        return $widget;
    }

    /**
     * bindSyntaxFieldsWidget rebuilds the widget on any request carrying a page path.
     *
     * Nested widgets (repeater, mediafinder) fire their own AJAX handlers, which require the
     * parent form to be re-bound to the controller on every request, not only on initial load.
     */
    public function bindSyntaxFieldsWidget()
    {
        $path = trim((string) post('pagesSyntaxPath'));
        if (strlen($path)) {
            $tab = post('pagesSyntaxTab');
            $this->makeSyntaxFieldsWidget($path, is_string($tab) && strlen($tab) ? $tab : null);
        }
    }

    /**
     * onLoadSyntaxFields renders one tab group of syntax fields for a page over AJAX.
     */
    public function onLoadSyntaxFields()
    {
        if (!$this->user || !$this->user->hasAnyAccess(['rainlab.pages.manage_pages'])) {
            throw new \ApplicationException(__("You don't have permissions to manage :type documents.", ['type' => 'static-page']));
        }

        $path = trim((string) post('path'));
        $tab = post('tab');
        $tab = is_string($tab) && strlen($tab) ? $tab : null;

        $widget = $this->makeSyntaxFieldsWidget($path, $tab);

        $containerId = trim((string) post('containerId')) ?: 'pagesSyntaxFieldsForm';

        if (!$widget) {
            return ['#'.$containerId => ''];
        }

        // Hidden fields let the per-request rebind (bindSyntaxFieldsWidget) rebuild the exact
        // same widget so nested repeater/mediafinder AJAX handlers resolve.
        $hidden = '<input type="hidden" name="pagesSyntaxPath" value="'.e($path).'" />'
            .'<input type="hidden" name="pagesSyntaxTab" value="'.e((string) $tab).'" />'
            .'<input type="hidden" name="pagesSyntaxAlias" value="'.e($this->getSyntaxFieldsAlias()).'" />';

        return [
            '#'.$containerId => $hidden.$widget->render(['useContainer' => false])
        ];
    }
}
