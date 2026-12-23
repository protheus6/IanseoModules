$(function () {
    var state = null;
    var editing = null;          // blason en cours d'édition (null = éditeur fermé)
    var selected = new Set();    // cases cochées "ARME|CLASSE"
    var filterChanged = false;   // le filtre n'est réécrit que s'il a été touché
    var previewSeq = 0;
    var previewTimer = null;
    var pending = false;         // aperçu en attente de réponse

    function esc(s) {
        return $('<div>').text(s === null || s === undefined ? '' : s).html().replace(/"/g, '&quot;');
    }

    function call(method, data) {
        return $.ajax({url: CC_AJAX, method: method, data: data, dataType: 'json'}).fail(function () {
            alert('Erreur de communication avec le serveur.');
        });
    }

    function load() {
        call('GET', {action: 'state'}).done(function (r) {
            if (r.error) return alert(r.error);
            render(r.state);
        });
    }

    function targetName(id) {
        var t = state.targets.find(function (x) { return x.id === id; });
        return t ? t.name : '—';
    }

    // résumé lisible des cases : armes regroupées par liste de catégories identique,
    // en gras les catégories dont ce blason est le blason par défaut
    function summary(cells, defaultCells) {
        if (!cells.length) return '<em>aucune catégorie</em>';
        var has = new Set(cells);
        var def = new Set(defaultCells);
        var bold = function (text, on) { return on ? '<b>' + esc(text) + '</b>' : esc(text); };
        var groups = new Map();
        state.divisions.forEach(function (d) {
            var all = state.classes.filter(function (c) { return state.cells.indexOf(d.id + '|' + c.id) >= 0; });
            var got = all.filter(function (c) { return has.has(d.id + '|' + c.id); });
            if (!got.length) return;
            var isDef = got.map(function (c) { return def.has(d.id + '|' + c.id); });
            var allDef = isDef.every(Boolean);
            var noneDef = !isDef.some(Boolean);
            // "toutes" seulement si elles ont toutes le même statut par défaut
            var label = got.length === all.length && (allDef || noneDef)
                ? bold('toutes', allDef)
                : got.map(function (c, i) { return bold(c.id, isDef[i]); }).join(' ');
            if (!groups.has(label)) groups.set(label, []);
            groups.get(label).push(d.id);
        });
        var out = '';
        groups.forEach(function (divs, label) {
            out += '<div>' + esc(divs.join(', ')) + ' : ' + label + '</div>';
        });
        return out;
    }

    function render(newState) {
        state = newState;

        var head = '<th>Nom</th><th>Catégories<br><small>en gras : blason par défaut</small></th>';
        for (var i = 1; i <= state.numDist; i++) head += '<th>Distance ' + i + '</th>';
        $('#ccHead').html(head + '<th>Défaut</th><th>Archers</th><th></th>');

        $('#ccFaces').html(state.faces.map(function (f) {
            var row = '<tr data-id="' + f.id + '"><td>' + esc(f.name) + '</td>'
                + '<td class="cc-cats">' + summary(f.cells, f.defaultCells)
                + '<div class="cc-filter">' + esc(f.regexp || f.classes) + '</div></td>';
            f.dist.forEach(function (d) {
                row += '<td class="Center">' + esc(targetName(d.type)) + (d.diam ? '<br>ø ' + d.diam + ' cm' : '') + '</td>';
            });
            return row + '<td class="Center">' + (f.isDefault ? '✔' : '') + '</td>'
                + '<td class="Center">' + f.archers + '</td>'
                + '<td class="Center cc-nowrap">'
                + '<input type="button" class="Button cc-edit" value="Modifier"> '
                + '<input type="button" class="Button cc-copy" value="Dupliquer"> '
                + '<input type="button" class="Button cc-del" value="Supprimer"></td></tr>';
        }).join(''));

        var check = '';
        if (state.check.missing.length) {
            check += '<div class="cc-alert"><b>Sans blason par défaut (' + state.check.missing.length + ') :</b> '
                + esc(state.check.missing.join(', ')) + '</div>';
        }
        if (state.check.double.length) {
            check += '<div class="cc-alert"><b>Plusieurs blasons par défaut (' + state.check.double.length + ') :</b><ul>'
                + state.check.double.map(function (d) {
                    return '<li>' + esc(d.category) + ' : ' + esc(d.faces.join(' / ')) + ' → retenu : ' + esc(d.kept) + '</li>';
                }).join('') + '</ul></div>';
        }
        $('#ccCheck').html(check || '<div class="cc-ok">Chaque catégorie a un blason par défaut.</div>');
    }

    /* ---------------- éditeur ---------------- */

    function openEditor(face, isCopy) {
        editing = {id: face && !isCopy ? face.id : 0};
        selected = new Set(face ? face.cells : []);
        // une copie ou un nouveau blason doit toujours écrire son filtre
        filterChanged = !editing.id;
        previewSeq++;
        pending = false;

        $('#ccEditorTitle').text(editing.id ? 'Modifier le blason' : 'Nouveau blason');
        $('#ccName').val(face ? face.name + (isCopy ? ' (copie)' : '') : '');
        $('#ccDefault').prop('checked', face ? face.isDefault : true);
        $('#ccError').text('');
        $('#ccRegexpInfo').text('');

        var options = '<option value="0">---</option>' + state.targets.map(function (t) {
            return '<option value="' + t.id + '">' + esc(t.name) + '</option>';
        }).join('');
        var dist = '';
        for (var i = 0; i < state.numDist; i++) {
            dist += '<fieldset data-i="' + i + '"><legend>Distance ' + (i + 1) + '</legend>'
                + '<select class="cc-type">' + options + '</select> '
                + 'ø <input type="number" class="cc-diam" min="0" max="999"> cm</fieldset>';
        }
        $('#ccDistances').html(dist);
        $('#ccDistances fieldset').each(function (i) {
            if (!face) return;
            $(this).find('.cc-type').val(face.dist[i].type);
            $(this).find('.cc-diam').val(face.dist[i].diam || '');
        });

        var grid = '<tr><th></th>' + state.classes.map(function (c) {
            return '<th class="cc-col" data-cl="' + esc(c.id) + '" title="' + esc(c.name) + '">' + esc(c.id) + '</th>';
        }).join('') + '</tr>';
        state.divisions.forEach(function (d) {
            grid += '<tr><th class="cc-rowh" data-div="' + esc(d.id) + '" title="' + esc(d.name) + '">' + esc(d.id) + '</th>';
            state.classes.forEach(function (c) {
                var key = d.id + '|' + c.id;
                grid += state.cells.indexOf(key) < 0 ? '<td class="cc-off"></td>'
                    : '<td><input type="checkbox" data-key="' + esc(key) + '" title="' + esc(d.id + c.id) + '"></td>';
            });
            grid += '</tr>';
        });
        $('#ccGrid').html(grid);
        paintGrid();

        if (editing.id && face.regexp) {
            $('#ccRegexp').val(face.regexp);
        } else if (editing.id) {
            $('#ccRegexp').val(face.classes);
        } else {
            $('#ccRegexp').val('');
            if (selected.size) previewFromGrid();
        }
        $('#ccEditor').prop('hidden', false)[0].scrollIntoView({behavior: 'smooth'});
    }

    function paintGrid() {
        $('#ccGrid input').each(function () {
            this.checked = selected.has($(this).data('key') + '');
            $(this).parent().toggleClass('cc-on', this.checked);
        });
    }

    function closeEditor() {
        editing = null;
        previewSeq++;
        $('#ccEditor').prop('hidden', true);
    }

    function preview(data, fromText) {
        var seq = ++previewSeq;
        pending = true;
        clearTimeout(previewTimer);
        previewTimer = setTimeout(function () {
            call('POST', $.extend({action: 'preview'}, data)).done(function (r) {
                if (seq !== previewSeq) return;
                pending = false;
                if (r.cells === null) {
                    $('#ccRegexpInfo').text(r.error).addClass('cc-error');
                    return;
                }
                if (fromText) {
                    selected = new Set(r.cells);
                    paintGrid();
                } else {
                    $('#ccRegexp').val(r.regexp);
                }
                var len = r.regexp.length;
                $('#ccRegexpInfo').text(r.cells.length + ' catégorie(s), ' + len + '/255 caractères')
                    .toggleClass('cc-error', len > 255);
            });
        }, 250);
    }

    function previewFromGrid() {
        filterChanged = true;
        // tableau vide : jQuery n'envoie rien, le serveur reçoit alors "aucune case"
        preview({cells: Array.from(selected)}, false);
    }

    function toggle(keys) {
        if (!keys.length) return;
        var all = keys.every(function (k) { return selected.has(k); });
        keys.forEach(function (k) { all ? selected.delete(k) : selected.add(k); });
        paintGrid();
        previewFromGrid();
    }

    $('#ccGrid')
        .on('change', 'input', function () {
            var key = $(this).data('key') + '';
            this.checked ? selected.add(key) : selected.delete(key);
            $(this).parent().toggleClass('cc-on', this.checked);
            previewFromGrid();
        })
        .on('click', '.cc-col', function () {
            var cl = $(this).data('cl') + '';
            toggle(state.cells.filter(function (k) { return k.split('|')[1] === cl; }));
        })
        .on('click', '.cc-rowh', function () {
            var div = $(this).data('div') + '';
            toggle(state.cells.filter(function (k) { return k.split('|')[0] === div; }));
        });

    $('#ccRegexp').on('input', function () {
        filterChanged = true;
        preview({regexp: this.value}, true);
    });

    $('#ccNew').on('click', function () { openEditor(null, false); });
    $('#ccCancel').on('click', closeEditor);

    $('#ccFaces').on('click', 'input', function () {
        var id = +$(this).closest('tr').data('id');
        var face = state.faces.find(function (f) { return f.id === id; });
        if ($(this).hasClass('cc-edit')) return openEditor(face, false);
        if ($(this).hasClass('cc-copy')) return openEditor(face, true);
        var warn = face.archers ? '\n' + face.archers + ' archer(s) utilisent ce blason : pensez ensuite à réaffecter.' : '';
        if (!confirm('Supprimer le blason « ' + face.name + ' » ?' + warn)) return;
        call('POST', {action: 'delete', id: id}).done(function (r) {
            if (r.error) return alert(r.error);
            closeEditor();
            render(r.state);
        });
    });

    $('#ccSave').on('click', function () {
        if (pending) return $('#ccError').text('Filtre en cours de calcul, recliquez dans un instant.');
        var data = {
            action: 'save',
            id: editing.id,
            name: $('#ccName').val(),
            isDefault: $('#ccDefault').is(':checked') ? 1 : 0,
            dist: $('#ccDistances fieldset').map(function () {
                return {type: $(this).find('.cc-type').val(), diam: $(this).find('.cc-diam').val()};
            }).get()
        };
        if (filterChanged) data.regexp = $('#ccRegexp').val();
        call('POST', data).done(function (r) {
            if (r.error) return $('#ccError').text(r.error);
            closeEditor();
            render(r.state);
        });
    });

    // la distance 1 sert de modèle aux distances encore vides
    $('#ccDistances').on('change', 'fieldset[data-i="0"] :input', function () {
        var cls = $(this).hasClass('cc-type') ? '.cc-type' : '.cc-diam';
        var value = this.value;
        $('#ccDistances fieldset[data-i!="0"] ' + cls).each(function () {
            if (this.value === '' || this.value === '0') this.value = value;
        });
    });

    /* ---------------- réaffectation des archers ---------------- */

    $('#ccReassign').on('click', function () {
        call('GET', {action: 'reassignPreview'}).done(function (r) {
            if (r.error) return alert(r.error);
            var box = $('#ccReassignBox').prop('hidden', false);
            if (!r.changes.length) {
                return box.html('<div class="cc-ok">Tous les archers ont un blason autorisé : rien à changer.</div>');
            }
            box.html('<h3>' + r.changes.length + ' archer(s) à réaffecter</h3>'
                + '<div class="cc-scroll"><table class="Tabella"><tr><th>Archer</th><th>Catégorie</th><th>Blason actuel</th><th>Nouveau blason</th></tr>'
                + r.changes.map(function (c) {
                    return '<tr><td>' + esc(c.archer) + '</td><td>' + esc(c.category) + '</td><td>' + esc(c.from) + '</td><td>' + esc(c.to) + '</td></tr>';
                }).join('') + '</table></div>'
                + '<input type="button" class="Button" id="ccApply" value="Appliquer"> '
                + '<input type="button" class="Button" id="ccDismiss" value="Fermer">');
        });
    });

    $('#ccReassignBox')
        .on('click', '#ccApply', function () {
            call('POST', {action: 'reassign'}).done(function (r) {
                if (r.error) return alert(r.error);
                render(r.state);
                $('#ccReassignBox').html('<div class="cc-ok">' + r.changes.length + ' archer(s) réaffecté(s).</div>');
            });
        })
        .on('click', '#ccDismiss', function () { $('#ccReassignBox').prop('hidden', true); });

    load();
});
