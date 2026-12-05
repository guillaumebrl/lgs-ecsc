/* Association et échanges administratifs : dialogues, confirmations, aides à la saisie. */
(() => {
    'use strict';

    // Ouverture et fermeture des dialogues <dialog>.
    document.querySelectorAll('[data-dialog-open]').forEach(button => {
        button.addEventListener('click', () => {
            const dialog = document.getElementById(button.dataset.dialogOpen);
            if (dialog && typeof dialog.showModal === 'function') {
                dialog.showModal();
                dialog.querySelector('[data-select-filter], select:not([hidden]), input:not([type=hidden]):not([type=checkbox])')?.focus();
            }
        });
    });
    document.querySelectorAll('[data-dialog-close]').forEach(button => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });
    // Un clic sur le fond assombri ferme le dialogue.
    document.querySelectorAll('dialog.dialog').forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target === dialog) {
                dialog.close();
            }
        });
    });

    // Confirmation avant envoi : <form data-confirm="…">.
    document.querySelectorAll('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });

    // Liste déroulante qui navigue vers une URL : <select data-nav-select="url?param=">.
    document.querySelectorAll('select[data-nav-select]').forEach(select => {
        select.addEventListener('change', () => {
            if (select.value) {
                window.location.href = select.dataset.navSelect + encodeURIComponent(select.value);
            }
        });
    });

    // Filtre texte d'une liste de personnes (insensible aux accents et à la casse).
    const normalize = value => value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    document.querySelectorAll('[data-select-filter]').forEach(input => {
        const select = input.closest('.person-picker')?.querySelector('select');
        if (!select) {
            return;
        }
        const options = Array.from(select.options).map(option => ({
            value: option.value,
            label: option.textContent,
            search: normalize(option.textContent),
        }));
        input.addEventListener('input', () => {
            const terms = normalize(input.value).split(/\s+/).filter(Boolean);
            const previous = select.value;
            select.replaceChildren(...options
                .filter(option => terms.every(term => option.search.includes(term)))
                .map(option => new Option(option.label, option.value, false, option.value === previous)));
            if (!select.value && select.options.length === 1) {
                select.options[0].selected = true;
            }
        });
        input.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' && select.options.length) {
                event.preventDefault();
                select.focus();
                if (!select.value) {
                    select.options[0].selected = true;
                }
            }
        });
    });

    // Mandat : afficher prérequis, effets, cardinalité et titulaire actuel.
    const describePosition = select => {
        const info = select.closest('form')?.querySelector('[data-mandate-info]');
        const option = select.selectedOptions[0];
        if (!info || !option) {
            return;
        }
        info.replaceChildren();
        const line = (label, value, className = '') => {
            const row = document.createElement('span');
            row.className = className;
            const strong = document.createElement('strong');
            strong.textContent = label + ' : ';
            row.append(strong, document.createTextNode(value));
            info.append(row);
        };
        line('Prérequis', option.dataset.requires || 'aucun');
        line('Confère', option.dataset.effects || 'aucun statut');
        line('Titulaires', option.dataset.cardinality === 'single' ? 'un seul à la fois' : 'plusieurs possibles');
        if (option.dataset.title) {
            line('Civilité exigée', option.dataset.title);
        }
        if (option.dataset.holders) {
            line('Titulaire actuel', option.dataset.holders, option.dataset.cardinality === 'single' ? 'warning' : '');
        }
    };
    document.querySelectorAll('[data-mandate-position]').forEach(select => {
        select.addEventListener('change', () => describePosition(select));
        describePosition(select);
    });

    // Zones de dépôt de fichiers : nom du fichier choisi et glisser-déposer.
    document.querySelectorAll('.file-drop').forEach(zone => {
        const input = zone.querySelector('input[type=file]');
        const name = zone.querySelector('[data-file-name]');
        if (!input || !name) {
            return;
        }
        const placeholder = name.textContent;
        const refresh = () => {
            const file = input.files?.[0];
            zone.classList.toggle('has-file', Boolean(file));
            name.textContent = file ? `${file.name} (${Math.max(1, Math.round(file.size / 1024))} Ko)` : placeholder;
        };
        input.addEventListener('change', refresh);
        ['dragenter', 'dragover'].forEach(type => zone.addEventListener(type, () => zone.classList.add('dragover')));
        ['dragleave', 'drop'].forEach(type => zone.addEventListener(type, () => zone.classList.remove('dragover')));
        refresh();
    });

    // Import : n'afficher que les fichiers et paramètres attendus par le format choisi.
    document.querySelectorAll('[data-exchange-form]').forEach(form => {
        const connectors = Array.from(form.querySelectorAll('[data-exchange-connector]'));
        const yearField = form.querySelector('[data-year-field]');
        const refresh = () => {
            const selected = connectors.find(input => input.checked) ?? connectors[0];
            form.querySelectorAll('[data-exchange-files]').forEach(group => {
                const active = group.dataset.exchangeFiles === selected.value;
                group.classList.toggle('visible', active);
                group.querySelectorAll('input[type=file]').forEach(input => {
                    input.disabled = !active;
                    input.required = active;
                });
            });
            if (yearField) {
                yearField.hidden = selected.dataset.needsYear !== '1';
            }
        };
        connectors.forEach(input => input.addEventListener('change', refresh));
        refresh();
    });

    // Correspondance des colonnes : compteur, lignes ignorées, cibles en double.
    document.querySelectorAll('[data-mapping-form]').forEach(form => {
        const summary = form.querySelector('[data-mapping-summary]');
        const selects = Array.from(form.querySelectorAll('[data-mapping-target]'));
        const refresh = () => {
            const counts = {};
            selects.forEach(select => {
                if (select.value) {
                    counts[select.value] = (counts[select.value] ?? 0) + 1;
                }
            });
            let mapped = 0;
            selects.forEach(select => {
                const row = select.closest('[data-mapping-row]');
                mapped += select.value ? 1 : 0;
                row?.classList.toggle('mapped', Boolean(select.value));
                row?.classList.toggle('ignored', !select.value);
                row?.classList.toggle('duplicate', Boolean(select.value) && counts[select.value] > 1);
            });
            if (summary) {
                const duplicates = Object.values(counts).filter(count => count > 1).length;
                summary.replaceChildren(document.createTextNode(`${mapped} colonne(s) associée(s) sur ${selects.length}. `));
                if (duplicates) {
                    const warning = document.createElement('span');
                    warning.className = 'warning';
                    warning.textContent = `${duplicates} champ(s) associé(s) à plusieurs colonnes.`;
                    summary.append(warning);
                }
            }
        };
        selects.forEach(select => select.addEventListener('change', refresh));
        refresh();
    });

    // Décisions : choix groupé « conserver » / « prendre le fichier ».
    document.querySelectorAll('[data-resolution-form]').forEach(form => {
        form.querySelectorAll('[data-bulk-choice]').forEach(button => {
            button.addEventListener('click', () => {
                form.querySelectorAll(`input[type=radio][name^="fields["][value="${button.dataset.bulkChoice}"]`)
                    .forEach(radio => { radio.checked = true; });
            });
        });
    });

    // Case « tout cocher » : <input data-check-all="groupe"> et <input data-check-group="groupe">.
    document.querySelectorAll('[data-check-all]').forEach(master => {
        const group = master.dataset.checkAll;
        const items = () => document.querySelectorAll(`[data-check-group="${group}"]`);
        master.addEventListener('change', () => items().forEach(item => { item.checked = master.checked; }));
    });

    // Organisme : champs de commune réservés aux mairies.
    document.querySelectorAll('[data-organization-form]').forEach(form => {
        const type = form.querySelector('[data-organization-type]');
        const fields = form.querySelector('[data-municipality-fields]');
        if (!type || !fields) {
            return;
        }
        const refresh = () => { fields.hidden = type.value !== 'municipality'; };
        type.addEventListener('change', refresh);
        refresh();
    });
})();
