import { DocumentComponentBase } from '../../../../../../../modules/editor/assets/js/editor.extension.documentcomponent.base.js';

// Each open menu document renders its own item form island; a per-instance
// counter keeps the container id and form widget alias (which prefixes every
// field id) unique, so checkbox labels always target their own tab's inputs.
let menuItemFormUid = 0;

export default {
    extends: DocumentComponentBase,
    data: function() {
        const uid = ++menuItemFormUid;

        return {
            documentSettingsPopupTitle: this.trans('Menu') || 'Menu',
            documentTitleProperty: 'name',
            menuItemFormContainerId: 'pagesMenuItemForm' + uid,
            menuItemFormAlias: 'menuItemForm' + uid,
            items: [],
            selectedItem: null,
            itemFormLoaded: false,
            modalVisible: false,
            modalLoading: false,
            newItemTitle: this.trans('New menu item'),
            nextItemId: 1,
            dragItemId: null,
            dropTargetId: null,
            dropMode: null
        };
    },
    computed: {
        flatItems: function() {
            // Flatten the nested tree into a list with depth for indented rendering.
            const result = [];
            const walk = (list, depth, parent) => {
                list.forEach((item) => {
                    result.push({ item: item, depth: depth, parent: parent, siblings: list });
                    if (item._children && item._children.length) {
                        walk(item._children, depth + 1, item);
                    }
                });
            };
            walk(this.items, 0, null);
            return result;
        },

        toolbarElements: function() {
            return [
                {
                    type: 'button',
                    icon: 'icon-save-cloud',
                    label: this.trans('backend::lang.form.save'),
                    hotkey: 'ctrl+s, cmd+s',
                    tooltip: this.trans('backend::lang.form.save'),
                    command: 'save'
                },
                {
                    type: 'button',
                    icon: 'icon-settings',
                    label: this.trans('editor::lang.common.settings'),
                    command: 'settings',
                    hidden: !this.hasSettingsForm
                },
                {
                    type: 'button',
                    icon: 'icon-plus',
                    label: this.trans('Add item'),
                    command: 'add-item'
                },
                {
                    type: 'separator'
                },
                {
                    type: 'button',
                    icon: 'icon-delete',
                    disabled: this.isNewDocument,
                    command: 'delete',
                    hotkey: 'shift+option+d',
                    tooltip: this.trans('backend::lang.form.delete')
                },
                {
                    type: 'button',
                    icon: this.documentHeaderCollapsed ? 'icon-angle-down' : 'icon-angle-up',
                    command: 'document:toggleToolbar',
                    fixedRight: true,
                    tooltip: this.trans('editor::lang.common.toggle_document_header')
                }
            ];
        }
    },
    watch: {
        // The header subtitle edits the top-level code; saving and the settings
        // popup read settings.code - keep the two in sync both ways.
        'documentData.code': function(value) {
            if (this.documentData && this.documentData.settings && this.documentData.settings.code !== value) {
                this.documentData.settings.code = value;
            }
        },
        'documentData.settings.code': function(value) {
            if (this.documentData && this.documentData.code !== value) {
                this.documentData.code = value;
            }
        }
    },
    methods: {
        getRootProperties: function() {
            return ['code', 'items'];
        },

        getMainUiDocumentProperties: function() {
            return ['name', 'code', 'items'];
        },

        getSaveDocumentData: function(inspectorDocumentData) {
            const rootProperties = this.getRootProperties();
            const documentData = inspectorDocumentData ? inspectorDocumentData : this.documentData;
            const data = $.oc.vueUtils.getCleanObject(documentData);
            const result = { settings: {} };
            const ignoredProperties = ['items'];

            Object.keys(data).forEach((property) => {
                if (property === 'settings' || ignoredProperties.indexOf(property) !== -1) {
                    return;
                }
                if (rootProperties.indexOf(property) !== -1) {
                    result[property] = data[property];
                }
                else {
                    result.settings[property] = data[property];
                }
            });

            if (typeof data.settings === 'object' && data.settings !== null) {
                Object.keys(data.settings).forEach((property) => {
                    if (rootProperties.indexOf(property) === -1 && result.settings[property] === undefined) {
                        result.settings[property] = data.settings[property];
                    }
                });
            }

            result.items = this.serializeItems(this.items);

            return result;
        },

        syncItemsToDocument: function() {
            if (this.documentData) {
                this.documentData.items = this.serializeItems(this.items);
            }
        },

        serializeItems: function(items) {
            return items.map((item) => {
                const copy = Object.assign({}, item);
                delete copy._children;
                delete copy._selected;
                delete copy._id;
                delete copy.typeLabel;
                if (item._children && item._children.length) {
                    copy.items = this.serializeItems(item._children);
                }
                else {
                    delete copy.items;
                }
                return copy;
            });
        },

        inflateItems: function(rawItems) {
            return (rawItems || []).map((raw) => {
                const item = Object.assign({}, raw);
                item._id = this.nextItemId++;
                item._children = this.inflateItems(raw.items || []);
                item._selected = false;
                delete item.items;
                return item;
            });
        },

        // Subtitle shown under a menu item row (e.g. "Static page").
        itemSubtitle: function(item) {
            return item.typeLabel || item.type || '';
        },

        // Hidden state for the row indicator. The server overlays the active
        // site's locale value into viewBag.isHidden, so this is locale-aware.
        isItemHidden: function(item) {
            return !!(item.viewBag && item.viewBag.isHidden && item.viewBag.isHidden !== '0');
        },

        newBlankItem: function() {
            return {
                _id: this.nextItemId++,
                title: this.newItemTitle,
                type: 'url',
                typeLabel: 'URL',
                url: '/',
                code: '',
                reference: '',
                cmsPage: '',
                nesting: false,
                replace: false,
                viewBag: {},
                _children: [],
                _selected: false
            };
        },

        addItem: function() {
            const item = this.newBlankItem();
            this.items.push(item);
            this.syncItemsToDocument();
            this.editItem(item);
        },

        // Creates a new child item under the given row and opens it for editing.
        addSubItem: function(entry) {
            const item = this.newBlankItem();
            if (!entry.item._children) {
                entry.item._children = [];
            }
            entry.item._children.push(item);
            this.syncItemsToDocument();
            this.editItem(item);
        },

        deleteItem: function(item, list) {
            const arr = list || this.items;
            const idx = arr.indexOf(item);
            if (idx !== -1) {
                arr.splice(idx, 1);
                if (this.selectedItem === item) {
                    this.selectedItem = null;
                }
                this.syncItemsToDocument();
            }
        },

        // Delete the item open in the modal, wherever it lives in the tree, then close.
        deleteSelectedItem: function() {
            const target = this.selectedItem;
            if (!target) {
                return;
            }
            const removeFrom = (list) => {
                const idx = list.indexOf(target);
                if (idx !== -1) {
                    list.splice(idx, 1);
                    return true;
                }
                return list.some((item) => item._children && removeFrom(item._children));
            };
            removeFrom(this.items);
            this.closeModal();
            this.syncItemsToDocument();
        },

        moveItemUp: function(entry) {
            const arr = entry.siblings;
            const idx = arr.indexOf(entry.item);
            if (idx > 0) {
                arr.splice(idx, 1);
                arr.splice(idx - 1, 0, entry.item);
                this.syncItemsToDocument();
            }
        },

        moveItemDown: function(entry) {
            const arr = entry.siblings;
            const idx = arr.indexOf(entry.item);
            if (idx !== -1 && idx < arr.length - 1) {
                arr.splice(idx, 1);
                arr.splice(idx + 1, 0, entry.item);
                this.syncItemsToDocument();
            }
        },

        indentItem: function(entry) {
            const arr = entry.siblings;
            const idx = arr.indexOf(entry.item);
            if (idx > 0) {
                arr.splice(idx, 1);
                arr[idx - 1]._children.push(entry.item);
                this.syncItemsToDocument();
            }
        },

        outdentItem: function(entry) {
            if (!entry.parent) {
                return;
            }
            const grand = this.findParentContext(entry.parent);
            const arr = entry.siblings;
            const idx = arr.indexOf(entry.item);
            if (idx !== -1) {
                arr.splice(idx, 1);
                const parentIdx = grand.list.indexOf(entry.parent);
                grand.list.splice(parentIdx + 1, 0, entry.item);
                this.syncItemsToDocument();
            }
        },

        findParentContext: function(target) {
            let found = { list: this.items };
            const walk = (list) => {
                list.forEach((item) => {
                    if (item === target) {
                        return;
                    }
                    if (item._children && item._children.indexOf(target) !== -1) {
                        found = { list: item._children, parent: item };
                    }
                    if (item._children) {
                        walk(item._children);
                    }
                });
            };
            walk(this.items);
            return found;
        },

        // --- Drag and drop reordering + nesting ---------------------------
        // Mirrors the sidebar page tree: dropping on the top/bottom edge of a row reorders
        // it before/after that row; dropping on the middle nests it inside that row.

        onDragStart: function(entry, ev) {
            this.dragItemId = entry.item._id;
            if (ev.dataTransfer) {
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('text/plain', String(entry.item._id));
            }
        },

        onDragOver: function(entry, ev) {
            if (this.dragItemId === null || this.dragItemId === entry.item._id) {
                return;
            }

            // Cannot drop a node into its own descendant.
            const dragged = this.findEntryById(this.dragItemId);
            if (dragged && this.isDescendant(dragged.item, entry.item)) {
                return;
            }

            ev.preventDefault();

            // Which third of the row is the cursor over? top = before, middle = inside,
            // bottom = after.
            const rect = ev.currentTarget.getBoundingClientRect();
            const offset = ev.clientY - rect.top;
            const third = rect.height / 3;

            let mode;
            if (offset < third) {
                mode = 'before';
            }
            else if (offset > third * 2) {
                mode = 'after';
            }
            else {
                mode = 'inside';
            }

            this.dropTargetId = entry.item._id;
            this.dropMode = mode;
        },

        onDrop: function(entry) {
            const draggedId = this.dragItemId;
            const mode = this.dropMode;
            this.dropTargetId = null;
            this.dropMode = null;
            this.dragItemId = null;

            if (draggedId === null || draggedId === entry.item._id) {
                return;
            }

            const dragged = this.findEntryById(draggedId);
            if (!dragged || this.isDescendant(dragged.item, entry.item)) {
                return;
            }

            // Detach the dragged item from its current parent list.
            const fromArr = dragged.siblings;
            fromArr.splice(fromArr.indexOf(dragged.item), 1);

            if (mode === 'inside') {
                // Nest as the first child of the target.
                if (!entry.item._children) {
                    entry.item._children = [];
                }
                entry.item._children.unshift(dragged.item);
            }
            else {
                // Reorder within the target's sibling list, before or after it.
                const toArr = entry.siblings;
                let targetIdx = toArr.indexOf(entry.item);
                if (mode === 'after') {
                    targetIdx += 1;
                }
                toArr.splice(targetIdx, 0, dragged.item);
            }

            this.syncItemsToDocument();
        },

        onDragEnd: function() {
            this.dragItemId = null;
            this.dropTargetId = null;
            this.dropMode = null;
        },

        findEntryById: function(id) {
            return this.flatItems.find((e) => e.item._id === id) || null;
        },

        isDescendant: function(ancestor, node) {
            let found = false;
            const walk = (list) => {
                list.forEach((child) => {
                    if (child === node) {
                        found = true;
                    }
                    if (child._children) {
                        walk(child._children);
                    }
                });
            };
            walk(ancestor._children || []);
            return found;
        },

        // --- Edit Menu Item modal -----------------------------------------

        editItem: function(item) {
            if (this.selectedItem) {
                this.selectedItem._selected = false;
            }
            this.selectedItem = item;
            item._selected = true;
            this.modalVisible = true;
            this.modalLoading = true;

            this.$nextTick(() => {
                this.loadItemForm(item);
            });
        },

        closeModal: function() {
            this.modalVisible = false;

            // The row highlight only marks the item being edited - clear it when
            // the modal closes.
            if (this.selectedItem) {
                this.selectedItem._selected = false;
                this.selectedItem = null;
            }
        },

        applyAndClose: function() {
            this.applyItemForm();
            this.closeModal();
        },

        loadItemForm: function(item) {
            const container = this.$refs.menuItemForm;
            if (!container) {
                this.modalLoading = false;
                return;
            }

            // The form is hidden behind a loading indicator until it is fully
            // rendered, populated and the type field visibility applied - otherwise
            // the previous item's content flashes and the fields jump around.
            oc.request(container, 'onLoadMenuItemForm', {
                data: {
                    bindMenuItemForm: 1,
                    containerId: this.menuItemFormContainerId,
                    formAlias: this.menuItemFormAlias
                }
            }).then(() => {
                this.itemFormLoaded = true;
                this.populateItemForm(item);
                this.bindTypeChange();
                this.bindReferenceSearch();
                return this.refreshReferenceOptions(item.reference, item.cmsPage);
            }).then(
                () => { this.modalLoading = false; },
                () => { this.modalLoading = false; }
            );
        },

        // Wire the Type dropdown so switching type reloads the reference/cmsPage options.
        bindTypeChange: function() {
            const form = this.$refs.menuItemForm;
            if (!form) {
                return;
            }
            const typeInput = form.querySelector('[name="menuItem[type]"]');
            if (typeInput && !typeInput._pagesTypeBound) {
                typeInput._pagesTypeBound = true;
                typeInput.addEventListener('change', () => {
                    this.refreshReferenceOptions('', '');
                });
            }
        },

        // Wire the "Search all references" field so picking a result (value format
        // "type::reference" from MenuItemSearch) populates the Type + Reference fields.
        bindReferenceSearch: function() {
            const form = this.$refs.menuItemForm;
            if (!form) {
                return;
            }
            const searchInput = form.querySelector('[name="referenceSearch"]');
            if (searchInput && !searchInput._pagesSearchBound) {
                searchInput._pagesSearchBound = true;
                searchInput.addEventListener('change', () => {
                    const value = searchInput.value || '';
                    const pos = value.indexOf('::');
                    if (pos === -1) {
                        return;
                    }

                    const type = value.substring(0, pos);
                    const reference = value.substring(pos + 2);

                    const typeInput = form.querySelector('[name="menuItem[type]"]');
                    if (typeInput && typeInput.value !== type) {
                        typeInput.value = type;
                        // Update the dropdown's display without firing regular change
                        // handlers, the type cascade would clear the selection made here.
                        const customSelect = window.oc && oc.fetchControl ? oc.fetchControl(typeInput, 'custom-select') : null;

                        // Custom select control (v5)
                        if (customSelect && customSelect.refresh) {
                            customSelect.refresh();
                        }
                        // Global Select2 (v1-4)
                        else if (window.jQuery) {
                            window.jQuery(typeInput).trigger('change.select2');
                        }
                    }

                    this.refreshReferenceOptions(reference, '');
                });
            }
        },

        // Fetch type info for the current type, (re)populate the reference + cmsPage
        // dropdowns, and restrict field visibility to what the type supports (url only
        // for the url type, reference/cmsPage/nesting/replace only when advertised).
        refreshReferenceOptions: function(selectedReference, selectedCmsPage) {
            const form = this.$refs.menuItemForm;
            if (!form) {
                return Promise.resolve();
            }
            const typeInput = form.querySelector('[name="menuItem[type]"]');
            const type = typeInput ? typeInput.value : '';
            if (!type) {
                return Promise.resolve();
            }

            return oc.request(form, 'onGetMenuItemTypeInfo', {
                data: { type: type }
            }).then((data) => {
                const info = (data && data.menuItemTypeInfo) || {};
                this.fillSelect(
                    form.querySelector('[name="menuItem[reference]"]'),
                    this.flattenReferences(info.references || {}),
                    selectedReference
                );
                this.fillSelect(
                    form.querySelector('[name="menuItem[cmsPage]"]'),
                    info.cmsPages || {},
                    selectedCmsPage
                );

                this.applyTypeFieldVisibility(type, info);
            });
        },

        // Show only the fields relevant to the selected type.
        applyTypeFieldVisibility: function(type, info) {
            const form = this.$refs.menuItemForm;
            if (!form) {
                return;
            }

            const toggleGroup = (name, visible) => {
                const group = form.querySelector('[data-field-name="' + name + '"]');
                if (group) {
                    group.style.display = visible ? '' : 'none';
                }
            };

            toggleGroup('url', type === 'url');
            toggleGroup('reference', !!info.references);
            toggleGroup('cmsPage', !!info.cmsPages);
            toggleGroup('nesting', !!info.nesting);
            toggleGroup('replace', !!info.dynamicItems);
        },

        // Flatten the (possibly nested) references structure into a flat {key: label} map.
        flattenReferences: function(references) {
            const flat = {};
            const walk = (map, prefix) => {
                Object.keys(map).forEach((key) => {
                    const entry = map[key];
                    const title = (entry && typeof entry === 'object') ? entry.title : entry;
                    flat[key] = (prefix ? prefix + ' / ' : '') + (title || key);
                    if (entry && typeof entry === 'object' && entry.items) {
                        walk(entry.items, flat[key]);
                    }
                });
            };
            walk(references || {}, '');
            return flat;
        },

        fillSelect: function(select, options, selectedValue) {
            if (!select) {
                return;
            }
            select.innerHTML = '';
            Object.keys(options).forEach((value) => {
                const opt = document.createElement('option');
                opt.value = value;
                opt.textContent = options[value];
                if (value === selectedValue) {
                    opt.selected = true;
                }
                select.appendChild(opt);
            });
            select.dispatchEvent(new Event('change', { bubbles: true }));
        },

        populateItemForm: function(item) {
            const form = this.$refs.menuItemForm;
            if (!form) {
                return;
            }

            // Checkboxes must be matched explicitly - October renders a hidden
            // "0" input with the same name before each checkbox, which a plain
            // name selector would match instead.
            const setField = (name, value) => {
                const checkbox = form.querySelector('input[type="checkbox"][name="' + name + '"]');
                if (checkbox) {
                    checkbox.checked = !!value && value !== '0';
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                    return;
                }

                const input = form.querySelector('[name="' + name + '"]');
                if (input) {
                    input.value = (value === null || value === undefined) ? '' : value;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
            };

            Object.keys(item).forEach((key) => {
                if (key.charAt(0) === '_' || key === 'typeLabel') {
                    return;
                }

                // View bag values map to nested field names; the locale key holds
                // per-locale translations, not form fields.
                if (key === 'viewBag' && item.viewBag && typeof item.viewBag === 'object') {
                    Object.keys(item.viewBag).forEach((vbKey) => {
                        if (vbKey === 'locale') {
                            return;
                        }
                        setField('menuItem[viewBag][' + vbKey + ']', item.viewBag[vbKey]);
                    });
                    return;
                }

                setField('menuItem[' + key + ']', item[key]);
            });
        },

        applyItemForm: function() {
            const form = this.$refs.menuItemForm;
            if (!form || !this.selectedItem) {
                return;
            }

            const formData = new FormData(form);
            const viewBag = {};
            for (const [name, value] of formData.entries()) {
                const vbMatch = name.match(/^menuItem\[viewBag\]\[([^\]]+)\]$/);
                if (vbMatch) {
                    viewBag[vbMatch[1]] = value;
                    continue;
                }
                const m = name.match(/^menuItem\[([^\]]+)\]$/);
                if (m) {
                    this.selectedItem[m[1]] = value;
                }
            }
            // Merge over the existing view bag - keys not represented in the form
            // (e.g. the nested locale translations) must survive the round trip.
            this.selectedItem.viewBag = Object.assign({}, this.selectedItem.viewBag, viewBag);

            // Refresh the row subtitle from the (possibly changed) type.
            const typeInput = form.querySelector('[name="menuItem[type]"]');
            if (typeInput) {
                const opt = typeInput.options ? typeInput.options[typeInput.selectedIndex] : null;
                this.selectedItem.typeLabel = opt ? opt.text : this.selectedItem.type;
            }

            this.syncItemsToDocument();
        },

        documentCreatedOrLoaded: function() {
            this.items = this.inflateItems(this.documentData.items || []);
        },

        onToolbarCommand: function(command, isHotkey) {
            if (command === 'add-item') {
                this.addItem();
                return;
            }
            this.handleBasicDocumentCommands(command, isHotkey);
        }
    }
};
