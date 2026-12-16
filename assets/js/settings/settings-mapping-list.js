(function () {
    'use strict';

    /**
     * The ReBit mappings list: saving a mapping, deleting it with Undo, restoring the defaults and
     * keeping the rows and the count up to date.
     *
     * Methods of BitStream.Settings (assets/js/bitstream-settings.js), merged into it when that
     * script loads: `this` is the Settings object, which holds the elements and the state.
     */
    window.BitStream = window.BitStream || {};
    window.BitStream.SettingsParts = window.BitStream.SettingsParts || {};
    window.BitStream.SettingsParts.mappingList = {
        saveMapping: function () {
            var self = this;
            var mode = this.modeInput ? this.modeInput.value : 'add';
            var rawDomain = this.inputDomain ? this.inputDomain.value : '';
            var domain = this.normalizeDomain(rawDomain);
            var label = this.inputLabel ? this.inputLabel.value.trim() : '';
            var icon = this.inputIcon ? this.inputIcon.value.trim() : '';
            var origDomain = this.origDomainInput ? this.origDomainInput.value.trim() : '';

            if (!domain) {
                window.BitStream.notify('Please enter a valid domain name (e.g. example.com).', { type: 'error' });
                if (this.inputDomain) this.inputDomain.focus();
                return;
            }

            if (!label) {
                window.BitStream.notify('Please enter an action label (e.g. shared a link).', { type: 'error' });
                if (this.inputLabel) this.inputLabel.focus();
                return;
            }

            if (!icon) {
                window.BitStream.notify('Please choose or enter an icon class.', { type: 'error' });
                if (this.inputIcon) this.inputIcon.focus();
                return;
            }

            // Disable button during AJAX
            if (this.drawerSaveBtn) {
                this.drawerSaveBtn.disabled = true;
                if (this.drawerSaveText) this.drawerSaveText.textContent = 'Saving…';
            }

            var formData = new FormData();
            formData.append('action', 'bitstream_save_rebit_mapping');
            formData.append('nonce', this.getNonce());
            formData.append('mode', mode);
            formData.append('domain', domain);
            formData.append('label', label);
            formData.append('icon', icon);
            formData.append('original_domain', origDomain);

            window.BitStream.ajax(null, formData)
                .then(function (data) {
                    if (self.drawerSaveBtn) {
                        self.drawerSaveBtn.disabled = false;
                        if (self.drawerSaveText) {
                            self.drawerSaveText.textContent = (mode === 'edit' ? 'Update Mapping' : 'Save Mapping');
                        }
                    }

                    if (!data || !data.success) {
                        window.BitStream.notify(data && data.data && data.data.message ? data.data.message : 'Error saving mapping.', { type: 'error' });
                        return;
                    }

                    var mapping = data.data.mapping;
                    if (mode === 'edit') {
                        self.updateRowInList(origDomain, mapping);
                    } else {
                        self.appendRowToList(mapping, true);
                    }
                    self.updatePresetPillsMappedStatus();

                    self.closeDrawer();
                    window.BitStream.notify(data.data.message || 'Mapping saved successfully!');
                })
                .catch(function (err) {
                    console.error('Error saving mapping:', err);
                    if (self.drawerSaveBtn) {
                        self.drawerSaveBtn.disabled = false;
                        if (self.drawerSaveText) {
                            self.drawerSaveText.textContent = (mode === 'edit' ? 'Update Mapping' : 'Save Mapping');
                        }
                    }
                    window.BitStream.notify('Network error while saving mapping.', { type: 'error' });
                });
        },

        stageDelete: function (row) {
            var self = this;

            // If another delete is pending, commit it immediately first
            if (this.pendingUndo) {
                this.pendingUndo.commit();
            }

            var domain = row.getAttribute('data-domain');
            var label = row.getAttribute('data-label');
            var icon = row.getAttribute('data-icon');

            this.pendingDeletedRow = row;
            this.pendingDeletedData = { domain: domain, label: label, icon: icon };

            // Hide the row visually with animation
            row.style.transition = 'all 0.25s ease';
            row.style.opacity = '0';
            row.style.transform = 'translateX(-16px)';
            setTimeout(function () {
                row.hidden = true;
                self.updateCount();
                self.updatePresetPillsMappedStatus();
            }, 250);

            // Deleted for good when the Undo toast closes.
            this.pendingUndo = window.BitStream.undoable('Removed ' + domain + ' mapping', function () {
                self.commitDelete(domain);
            }, function () {
                self.cancelPendingDelete();
            });
        },

        cancelPendingDelete: function () {
            this.pendingUndo = null;

            if (this.pendingDeletedRow) {
                this.pendingDeletedRow.hidden = false;
                var row = this.pendingDeletedRow;
                setTimeout(function () {
                    row.style.opacity = '1';
                    row.style.transform = 'translateX(0)';
                }, 10);
                this.updateCount();
                this.updatePresetPillsMappedStatus();
            }

            this.pendingDeletedRow = null;
            this.pendingDeletedData = null;
        },

        commitDelete: function (domain) {
            var self = this;
            this.pendingUndo = null;

            var dataToDelete = this.pendingDeletedData;
            var rowToDelete = this.pendingDeletedRow;

            this.pendingDeletedRow = null;
            this.pendingDeletedData = null;

            if (rowToDelete) {
                rowToDelete.remove();
                this.updateCount();
                this.updatePresetPillsMappedStatus();
            }

            var formData = new FormData();
            formData.append('action', 'bitstream_delete_rebit_mapping');
            formData.append('nonce', this.getNonce());
            formData.append('domain', domain);

            window.BitStream.ajax(null, formData)
                .then(function (resData) {
                    if (!resData || !resData.success) {
                        console.warn('Failed to delete mapping on server:', resData);
                    }
                })
                .catch(function (err) {
                    console.error('Error committing delete mapping:', err);
                });
        },

        resetToDefaults: function () {
            var self = this;
            window.BitStream.confirm({
                kind: 'reset',
                title: 'Reset mappings?',
                confirmLabel: 'Reset',
                message: 'Reset all ReBit mappings to factory defaults? Any custom domains will be replaced.',
                onConfirm: function () {
                    self.performReset();
                }
            });
        },

        performReset: function () {
            var self = this;

            window.BitStream.ajax('bitstream_reset_rebit_mappings', { nonce: this.getNonce() })
                .then(function (data) {
                    if (!data || !data.success) {
                        window.BitStream.notify(data && data.data && data.data.message ? data.data.message : 'Error resetting mappings.', { type: 'error' });
                        return;
                    }

                    // Rebuild rows from server list
                    if (self.listContainer) {
                        self.listContainer.innerHTML = '';
                        var mappings = data.data.mappings || [];
                        mappings.forEach(function (m) {
                            self.appendRowToList(m, false);
                        });
                        self.updateCount();
                        self.updatePresetPillsMappedStatus();
                    }

                    window.BitStream.notify('ReBit mappings reset to factory defaults.');
                })
                .catch(function (err) {
                    console.error('Error resetting mappings:', err);
                    window.BitStream.notify('Network error while resetting mappings.', { type: 'error' });
                });
        },

        appendRowToList: function (mapping, highlight) {
            if (!this.listContainer) return;

            // Remove empty placeholder if present
            var empty = document.getElementById('bitstream-rebit-empty');
            if (empty) empty.remove();

            var row = document.createElement('div');
            row.className = 'bitstream-rebit-item';
            row.setAttribute('data-domain', mapping.domain);
            row.setAttribute('data-label', mapping.label);
            row.setAttribute('data-icon', mapping.icon);

            row.innerHTML =
                '<div class="bitstream-rebit-item-badge">' +
                '<i class="' + window.BitStream.escapeHtml(mapping.icon) + '" aria-hidden="true"></i>' +
                '</div>' +
                '<div class="bitstream-rebit-item-details">' +
                '<span class="bitstream-rebit-item-label">' + window.BitStream.escapeHtml(mapping.label) + '</span>' +
                '<span class="bitstream-rebit-item-domain">' + window.BitStream.escapeHtml(mapping.domain) + '</span>' +
                '</div>' +
                '<div class="bitstream-rebit-item-actions">' +
                '<button type="button" class="bitstream-rebit-action-btn bitstream-rebit-action-edit" title="Edit mapping" aria-label="Edit">' +
                '<i class="fa-solid fa-pencil" aria-hidden="true"></i>' +
                '</button>' +
                '<button type="button" class="bitstream-rebit-action-btn bitstream-rebit-action-delete" title="Delete mapping" aria-label="Delete">' +
                '<i class="fa-solid fa-trash-can" aria-hidden="true"></i>' +
                '</button>' +
                '</div>';

            if (highlight) {
                row.style.opacity = '0';
                row.style.transform = 'translateY(10px)';
                this.listContainer.insertBefore(row, this.listContainer.firstChild);
                setTimeout(function () {
                    row.style.transition = 'all 0.3s cubic-bezier(0.16, 1, 0.3, 1)';
                    row.style.opacity = '1';
                    row.style.transform = 'translateY(0)';
                    row.classList.add('is-highlighted');
                    setTimeout(function () { row.classList.remove('is-highlighted'); }, 1200);
                }, 20);
            } else {
                this.listContainer.appendChild(row);
            }

            this.updateCount();
        },

        updateRowInList: function (origDomain, newMapping) {
            if (!this.listContainer) return;
            var rows = this.listContainer.querySelectorAll('.bitstream-rebit-item');
            var targetRow = null;

            rows.forEach(function (r) {
                if (r.getAttribute('data-domain') === origDomain) {
                    targetRow = r;
                }
            });

            if (targetRow) {
                targetRow.setAttribute('data-domain', newMapping.domain);
                targetRow.setAttribute('data-label', newMapping.label);
                targetRow.setAttribute('data-icon', newMapping.icon);

                // <i> with webfont Font Awesome, <svg.svg-inline--fa> with the official plugin's SVG mode
                var badge = targetRow.querySelector('.bitstream-rebit-item-badge i, .bitstream-rebit-item-badge svg.svg-inline--fa');
                var label = targetRow.querySelector('.bitstream-rebit-item-label');
                var domain = targetRow.querySelector('.bitstream-rebit-item-domain');

                if (badge) {
                    var freshIcon = document.createElement('i');
                    freshIcon.className = newMapping.icon;
                    freshIcon.setAttribute('aria-hidden', 'true');
                    badge.replaceWith(freshIcon);
                }
                if (label) label.textContent = newMapping.label;
                if (domain) domain.textContent = newMapping.domain;

                targetRow.classList.add('is-highlighted');
                setTimeout(function () { targetRow.classList.remove('is-highlighted'); }, 1200);
            }
        },

        updateCount: function () {
            var items = this.listContainer ? this.listContainer.querySelectorAll('.bitstream-rebit-item:not([hidden])') : [];
            var totalItems = this.listContainer ? this.listContainer.querySelectorAll('.bitstream-rebit-item') : [];
            if (this.countBadge) {
                this.countBadge.textContent = totalItems.length;
            }

            if (totalItems.length === 0 && !document.getElementById('bitstream-rebit-empty')) {
                var empty = document.createElement('div');
                empty.className = 'bitstream-rebit-empty';
                empty.id = 'bitstream-rebit-empty';
                empty.innerHTML =
                    '<div class="bitstream-rebit-empty-icon"><i class="fa-solid fa-sitemap" aria-hidden="true"></i></div>' +
                    '<h4>No mappings configured yet</h4>' +
                    '<p>Add your favorite sites or import defaults to show branded icons when sharing links.</p>' +
                    '<button type="button" class="bitstream-rebit-btn-import-defaults" id="bitstream-rebit-btn-empty-import">' +
                    '<i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>' +
                    '<span>Import Default Mappings</span>' +
                    '</button>';
                this.listContainer.appendChild(empty);

                var emptyBtn = document.getElementById('bitstream-rebit-btn-empty-import');
                var self = this;
                if (emptyBtn) {
                    emptyBtn.addEventListener('click', function () {
                        self.resetToDefaults();
                    });
                }
            }
        },
    };
})();
