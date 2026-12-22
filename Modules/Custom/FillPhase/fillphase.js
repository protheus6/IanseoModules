(function () {
    'use strict';

    function setStatus(msg) {
        var el = document.getElementById('fpStatus');
        if (el) el.textContent = msg || '';
    }

    function showOverlay(text, isError) {
        var overlay = document.getElementById('fpOverlay');
        var textEl = document.getElementById('fpOverlayText');
        if (!overlay) return;
        overlay.classList.remove('fp-hidden');
        overlay.classList.toggle('fp-overlay-error', !!isError);
        if (textEl) textEl.textContent = text || '';
    }

    function hideOverlay() {
        var overlay = document.getElementById('fpOverlay');
        if (overlay) overlay.classList.add('fp-hidden');
    }

    function el(tag, opts) {
        var e = document.createElement(tag);
        opts = opts || {};
        if (opts.text) e.textContent = opts.text;
        if (opts.className) e.className = opts.className;
        return e;
    }

    function button(label, onClick, stateClass) {
        var b = document.createElement('input');
        b.type = 'button';
        b.className = 'Button' + (stateClass ? ' ' + stateClass : '');
        b.value = label;
        b.onclick = onClick;
        return b;
    }

    function badge(status) {
        var labels = { done: 'Terminé', ongoing: 'En cours', waiting: 'En attente' };
        return el('span', { className: 'fp-badge fp-badge-' + status, text: labels[status] || status });
    }

    // Sérialise params en query string ; une valeur tableau devient plusieurs paires key[]=valeur
    // (PHP reconstitue alors $_REQUEST['key'] comme un tableau côté serveur).
    function doFetch(action, params) {
        var parts = [];
        Object.keys(params || {}).forEach(function (k) {
            var v = params[k];
            if (Array.isArray(v)) {
                v.forEach(function (item) {
                    parts.push(encodeURIComponent(k + '[]') + '=' + encodeURIComponent(item));
                });
            } else {
                parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v));
            }
        });
        var qs  = parts.join('&');
        var url = FP_AJAX + '?action=' + encodeURIComponent(action) + (qs ? '&' + qs : '');
        return fetch(url).then(function (r) { return r.json(); });
    }

    function showFetchError(data, errText) {
        var msg = (data && data.error) ? data.error : errText;
        setStatus('Erreur : ' + msg);
        showOverlay('Erreur : ' + msg, true);
        setTimeout(hideOverlay, 3000);
    }

    // Action simple en un seul appel : affiche le voile, exécute, rafraîchit le tableau, referme.
    function call(action, params, onDone, progressLabel) {
        setStatus('Traitement...');
        showOverlay(progressLabel || 'Traitement en cours...');
        doFetch(action, params).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
            } else {
                setStatus('OK.');
                showOverlay('Mise à jour de l’affichage...');
            }
            if (onDone) onDone(data);
            fpLoadStatus(function () {
                if (!data || !data.error) hideOverlay();
            });
        }).catch(function (e) {
            showFetchError(null, e);
        });
    }

    // Remplissage qualif, série par série, avec affichage de l'avancement (départ X, série Y, n/total).
    function qualTodoFrom(statusData, sessionFilter) {
        var todo = [];
        (statusData.qual || []).forEach(function (ses) {
            if (sessionFilter !== null && ses.session !== sessionFilter) return;
            (ses.distances || []).forEach(function (d) {
                if (d.total > 0 && d.filled < d.total) {
                    todo.push({ session: ses.session, dist: d.dist });
                }
            });
        });
        return todo;
    }

    // Validation / dévalidation qualif, série par série (bascule selon l'état actuel de chaque
    // série : on valide ce qui est rempli et pas encore confirmé, ou on dévalide ce qui l'est).
    function qualValidateTodoFrom(statusData, sessionFilter, validate) {
        var todo = [];
        (statusData.qual || []).forEach(function (ses) {
            if (sessionFilter !== null && ses.session !== sessionFilter) return;
            (ses.distances || []).forEach(function (d) {
                if (validate ? (d.filled > 0 && d.confirmed < d.filled) : (d.confirmed > 0)) {
                    todo.push({ session: ses.session, dist: d.dist });
                }
            });
        });
        return todo;
    }

    function runQualValidateQueue(todo, idx, validate) {
        if (idx >= todo.length) {
            setStatus('OK.');
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
            return;
        }
        var item = todo[idx];
        var verb = validate ? 'Validation' : 'Dévalidation';
        showOverlay(verb + ' : départ ' + item.session + ', série ' + item.dist + ' (' + (idx + 1) + '/' + todo.length + ')...');
        doFetch('validateQualDist', { session: item.session, dist: item.dist, value: validate ? 1 : 0 }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                return;
            }
            runQualValidateQueue(todo, idx + 1, validate);
        }).catch(function (e) {
            showFetchError(null, e);
        });
    }

    function startQualValidateQueue(sessionFilter, validate) {
        setStatus('Traitement...');
        showOverlay('Préparation...');
        doFetch('status', {}).then(function (data) {
            var todo = qualValidateTodoFrom(data, sessionFilter, validate);
            if (!todo.length) {
                hideOverlay();
                setStatus(validate ? 'Rien à valider.' : 'Rien à dévalider.');
                return;
            }
            runQualValidateQueue(todo, 0, validate);
        }).catch(function (e) {
            showFetchError(null, e);
        });
    }

    function runQualQueue(todo, idx) {
        if (idx >= todo.length) {
            setStatus('OK.');
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
            return;
        }
        var item = todo[idx];
        showOverlay('Remplissage : départ ' + item.session + ', série ' + item.dist + ' (' + (idx + 1) + '/' + todo.length + ')...');
        doFetch('fillQualDist', { session: item.session, dist: item.dist }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                return;
            }
            runQualQueue(todo, idx + 1);
        }).catch(function (e) {
            showFetchError(null, e);
        });
    }

    function startQualQueue(sessionFilter) {
        setStatus('Traitement...');
        showOverlay('Préparation...');
        doFetch('status', {}).then(function (data) {
            var todo = qualTodoFrom(data, sessionFilter);
            if (!todo.length) {
                hideOverlay();
                setStatus('Rien à remplir.');
                return;
            }
            runQualQueue(todo, 0);
        }).catch(function (e) {
            showFetchError(null, e);
        });
    }

    window.fpFillQual = function (session) {
        startQualQueue(session);
    };

    window.fpFillQualDist = function (session, dist) {
        call('fillQualDist', { session: session, dist: dist }, null, 'Remplissage de la série ' + dist + ' du départ ' + session + '...');
    };

    window.fpFillQualAll = function () {
        startQualQueue(null);
    };

    window.fpClearQual = function (session) {
        if (!window.confirm('Supprimer tous les scores du départ ' + session + ' (toutes séries) ? ' +
            'Les archers restent affectés à ce départ, seuls leurs scores et validations sont effacés. ' +
            'Action irréversible.')) {
            return;
        }
        call('clearQual', { session: session }, null, 'Suppression des scores du départ ' + session + '...');
    };

    window.fpClearQualDist = function (session, dist) {
        if (!window.confirm('Supprimer les scores de la série ' + dist + ' du départ ' + session + ' ? ' +
            'Action irréversible.')) {
            return;
        }
        call('clearQualDist', { session: session, dist: dist }, null,
            'Suppression des scores de la série ' + dist + ' du départ ' + session + '...');
    };

    window.fpValidateQual = function (session, validate) {
        startQualValidateQueue(session, validate !== false);
    };

    window.fpValidateQualDist = function (session, dist, validate) {
        validate = validate !== false;
        var verb = validate ? 'Validation' : 'Dévalidation';
        call('validateQualDist', { session: session, dist: dist, value: validate ? 1 : 0 }, null, verb + ' de la série ' + dist + ' du départ ' + session + '...');
    };

    window.fpFillFinal = function (event, team) {
        call('fillFinal', { event: event, team: team }, null, 'Avancement d’un tour pour ' + event + '...');
    };

    // Avancement des finales, tour par tour, avec affichage du nom de la phase en cours
    // (1/8, 1/4, 1/2, Bronze, Finale Or...) quand on le connaît, sinon le numéro de tour.
    function runFinalQueue(event, team, round, firstLabel) {
        var MAX_ROUNDS = 20;
        var label = (round === 1 && firstLabel) ? firstLabel : ('tour n°' + round);
        showOverlay('Avancement : ' + label + ' — ' + event + '...');
        doFetch('fillFinal', { event: event, team: team }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                return;
            }
            if (data.status === 'ongoing' && round < MAX_ROUNDS) {
                runFinalQueue(event, team, round + 1, firstLabel);
                return;
            }
            setStatus('OK.');
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) {
            showFetchError(null, e);
        });
    }

    window.fpFillFinalAll = function (event, team, phaseLabel) {
        runFinalQueue(event, team, 1, phaseLabel);
    };

    window.fpResetTournament = function () {
        if (!window.confirm('Réinitialiser TOUT le tournoi (qualifications + finales) ? Cette action est irréversible.')) {
            return;
        }
        call('resetTournament', {}, null, 'Réinitialisation du tournoi...');
    };

    window.fpResetFinalsAll = function (team) {
        var label = team ? 'les finales par équipes' : 'les finales individuelles';
        if (!window.confirm('Réinitialiser ' + label + ' ? Le tableau de chaque catégorie (tirage compris) sera entièrement vidé, comme avant tout tirage, et il faudra réinitialiser les phases pour retirer. Action irréversible.')) {
            return;
        }
        call('resetFinalsAll', { team: team ? 1 : 0 }, null, 'Réinitialisation de ' + label + '...');
    };

    // Initialise (tirage) les catégories de finales pas encore tirées, une fois les
    // qualifications terminées — équivalent du bouton "Initialiser les duels" de
    // Final/Individual/AbsIndividual.php ou Final/Team/AbsTeam.php, pour toutes les catégories
    // d'un coup. Les égalités simples sont résolues par tirage au sort automatique ; les
    // catégories avec un vrai barrage en attente (flèches à saisir) sont laissées de côté pour
    // être traitées à la main sur l'écran standard.
    window.fpInitFinalPhases = function (team) {
        var label = team ? 'par équipes' : 'individuelles';
        if (!window.confirm('Initialiser les phases finales ' + label + ' pour toutes les catégories prêtes (qualifications terminées, pas encore tirées) ?\n\nLes égalités simples seront résolues par tirage au sort aléatoire. Les catégories ayant un vrai barrage en attente ne seront pas touchées (à traiter sur l’écran standard).')) {
            return;
        }
        setStatus('Traitement...');
        showOverlay('Initialisation des phases finales ' + label + '...');
        doFetch('initFinalPhases', { team: team ? 1 : 0 }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                fpLoadStatus(function () { hideOverlay(); });
                return;
            }
            var parts = [];
            if (data.initialized && data.initialized.length) {
                parts.push(data.initialized.length + ' catégorie(s) initialisée(s) : ' + data.initialized.join(', '));
            }
            if (data.skipped && data.skipped.length) {
                parts.push(data.skipped.length + ' catégorie(s) avec barrage en attente (à traiter sur l’écran standard) : ' +
                    data.skipped.map(function (s) { return s.event; }).join(', '));
            }
            if (data.unresolved && data.unresolved.length) {
                parts.push(data.unresolved.length + ' catégorie(s) non résolue(s) : ' + data.unresolved.join(', '));
            }
            setStatus(parts.length ? parts.join(' — ') : 'Rien à initialiser.');
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) {
            showFetchError(null, e);
        });
    };

    window.fpResetFinalEvent = function (event, team, label) {
        if (!window.confirm('Réinitialiser les finales de « ' + label + ' » ? Le tableau (tirage compris) sera entièrement vidé, comme avant tout tirage. Action irréversible.')) {
            return;
        }
        call('resetFinalEvent', { event: event, team: team }, null, 'Réinitialisation de « ' + label + ' »...');
    };

    // Formulaire "Compléter le départ" : place au hasard des archers déjà inscrits au tournoi
    // mais pas encore affectés à un départ, dans les emplacements (cible+lettre) encore libres.
    var fpCompleteSession     = null;
    var fpFilterOptionsCache  = null;

    // Catégories d'âge : une case par tranche d'âge (sans le genre, déjà regroupé côté serveur —
    // chaque case porte en data-attribute la liste des ClId qu'elle représente, en pratique un par
    // genre). Armes : une case par arme, valeur = DivId directement.
    function populateClassChecklist(container, groups) {
        container.innerHTML = '';
        (groups || []).forEach(function (g) {
            var lbl = el('label');
            var cb  = document.createElement('input');
            cb.type = 'checkbox';
            cb.dataset.classIds = JSON.stringify(g.classIds || []);
            lbl.appendChild(cb);
            lbl.appendChild(document.createTextNode(' ' + (g.label || '')));
            container.appendChild(lbl);
        });
    }

    function populateDivisionChecklist(container, divisions) {
        container.innerHTML = '';
        (divisions || []).forEach(function (d) {
            var lbl = el('label');
            var cb  = document.createElement('input');
            cb.type  = 'checkbox';
            cb.value = d.id;
            lbl.appendChild(cb);
            lbl.appendChild(document.createTextNode(' ' + (d.label || d.id)));
            container.appendChild(lbl);
        });
    }

    function checkedValues(containerId) {
        return Array.prototype.slice.call(
            document.querySelectorAll('#' + containerId + ' input[type="checkbox"]:checked')
        );
    }

    function showCompleteModal(session, emptySlots, options) {
        fpCompleteSession = session;
        document.getElementById('fpCompleteModalSession').textContent = session;
        populateClassChecklist(document.getElementById('fpCompleteClass'), options.classes);
        populateDivisionChecklist(document.getElementById('fpCompleteDivision'), options.divisions);
        checkedValues('fpCompleteSex').forEach(function (cb) { cb.checked = false; });
        document.getElementById('fpCompleteClubPrefix').value = '';
        var countInput = document.getElementById('fpCompleteCount');
        countInput.value = emptySlots > 0 ? emptySlots : 1;
        countInput.max = emptySlots > 0 ? emptySlots : '';
        document.getElementById('fpCompleteModal').classList.remove('fp-hidden');
    }

    window.fpOpenCompleteModal = function (session, emptySlots) {
        if (fpFilterOptionsCache) {
            showCompleteModal(session, emptySlots, fpFilterOptionsCache);
            return;
        }
        doFetch('qualFilterOptions', {}).then(function (data) {
            fpFilterOptionsCache = data;
            showCompleteModal(session, emptySlots, data);
        }).catch(function (e) {
            showFetchError(null, e);
        });
    };

    window.fpCloseCompleteModal = function () {
        document.getElementById('fpCompleteModal').classList.add('fp-hidden');
    };

    window.fpSubmitCompleteModal = function () {
        var session = fpCompleteSession;

        var classIds = [];
        checkedValues('fpCompleteClass').forEach(function (cb) {
            (JSON.parse(cb.dataset.classIds || '[]')).forEach(function (id) { classIds.push(id); });
        });
        var sexList     = checkedValues('fpCompleteSex').map(function (cb) { return cb.value; });
        var divIds      = checkedValues('fpCompleteDivision').map(function (cb) { return cb.value; });
        var clubPrefix  = document.getElementById('fpCompleteClubPrefix').value.trim();
        var count       = parseInt(document.getElementById('fpCompleteCount').value, 10) || 0;

        window.fpCloseCompleteModal();
        setStatus('Traitement...');
        showOverlay('Complétion du départ ' + session + '...');
        doFetch('completeQualSession', {
            session: session, class: classIds, sex: sexList, division: divIds,
            clubPrefix: clubPrefix, count: count
        }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                fpLoadStatus(function () { hideOverlay(); });
                return;
            }
            var msg;
            if (data.emptySlots === 0 && data.assigned === 0) {
                msg = 'Départ déjà complet, rien à ajouter.';
            } else if (data.assigned < data.requested) {
                msg = data.assigned + ' archer(s) ajouté(s) sur ' + data.requested + ' demandé(s) ' +
                    '(seulement ' + data.available + ' disponible(s) avec ces filtres), sans cible — ' +
                    'utilisez « Affecter les cibles » pour les placer.';
            } else {
                msg = data.assigned + ' archer(s) ajouté(s) au départ ' + session + ', sans cible — ' +
                    'utilisez « Affecter les cibles » pour les placer.';
            }
            setStatus(msg);
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) {
            showFetchError(null, e);
        });
    };

    window.fpEmptyQualSession = function (session) {
        if (!window.confirm('Vider le départ ' + session + ' ? Tous les archers qui y sont affectés ' +
            'seront entièrement supprimés du tournoi (inscription et scores compris), pas seulement ' +
            'retirés de ce départ. Action irréversible.')) {
            return;
        }
        setStatus('Traitement...');
        showOverlay('Vidage du départ ' + session + '...');
        doFetch('emptyQualSession', { session: session }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                fpLoadStatus(function () { hideOverlay(); });
                return;
            }
            setStatus(data.emptied + ' archer(s) supprimé(s) du départ ' + session + '.');
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) {
            showFetchError(null, e);
        });
    };

    window.fpAssignQualTargets = function (session) {
        setStatus('Traitement...');
        showOverlay('Affectation des cibles du départ ' + session + '...');
        doFetch('assignQualTargets', { session: session }).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                fpLoadStatus(function () { hideOverlay(); });
                return;
            }
            var msg = data.assigned > 0
                ? data.assigned + ' archer(s) affecté(s) à une cible sur le départ ' + session + '.'
                : 'Aucun archer à affecter sur le départ ' + session + ' (tous ont déjà une cible, ou plus de place libre).';
            setStatus(msg);
            showOverlay('Mise à jour de l’affichage...');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) {
            showFetchError(null, e);
        });
    };

    window.fpUnassignQualTargets = function (session) {
        call('unassignQualTargets', { session: session }, function (data) {
            if (data && !data.error) {
                setStatus(data.unassigned + ' archer(s) retiré(s) de leur cible sur le départ ' + session + '.');
            }
        }, 'Désaffectation des cibles du départ ' + session + '...');
    };

    function renderVegasFR(data) {
        var badge = document.getElementById('fpVegasFRBadge');
        var btn   = document.getElementById('fpVegasFRBtn');
        if (!badge || !btn) return;

        if (data.installed) {
            badge.className   = 'fp-badge fp-badge-done';
            badge.textContent = 'Installé';
            btn.value         = 'Réinstaller le blason Vegas FR';
            btn.className     = 'Button fp-btn-done';
        } else if (data.partial) {
            badge.className   = 'fp-badge fp-badge-ongoing';
            badge.textContent = 'Incomplet';
            btn.value         = "Terminer l'installation du blason Vegas FR";
            btn.className     = 'Button fp-btn-go';
        } else {
            badge.className   = 'fp-badge fp-badge-waiting';
            badge.textContent = 'Non installé';
            btn.value         = 'Installer le blason Vegas FR';
            btn.className     = 'Button fp-btn-go';
        }
    }

    window.fpLoadVegasFRStatus = function () {
        doFetch('vegasFRStatus', {}).then(renderVegasFR).catch(function (e) {
            setStatus('Erreur de chargement : ' + e);
        });
    };

    window.fpInstallVegasFRTarget = function () {
        setStatus('Traitement...');
        showOverlay('Installation du blason Vegas FR...');
        doFetch('installVegasFRTarget', {}).then(function (data) {
            if (data && data.error) {
                showFetchError(data);
                hideOverlay();
                return;
            }
            renderVegasFR(data);
            setStatus((data.messages || []).join(' — '));
            hideOverlay();
        }).catch(function (e) {
            showFetchError(null, e);
        });
    };

    function renderQual(rows) {
        var body = document.getElementById('fpQualBody');
        body.innerHTML = '';
        if (!rows.length) {
            var tr = el('tr');
            var td = el('td', { text: 'Aucun départ de qualification.' });
            td.colSpan = 6;
            tr.appendChild(td);
            body.appendChild(tr);
            return;
        }
        rows.forEach(function (ses) {
            var trHead = el('tr', { className: 'fp-row-session' });

            trHead.appendChild(el('td', { text: String(ses.label) }));
            trHead.appendChild(el('td', { text: '' }));
            trHead.appendChild(el('td', { text: String(ses.total) }));
            trHead.appendChild(el('td', { text: ses.filled + ' / ' + ses.total }));
            trHead.appendChild(el('td', { text: ses.confirmed + ' / ' + ses.total }));

            var tdAction = el('td');
            // une fois toute la saisie faite, "Saisir tout le départ" devient "Supprimer les
            // scores" (l'inverse) plutôt qu'un bouton "Déjà saisi" désactivé : les archers restent
            // affectés, seuls les scores et validations sont effacés.
            var filledDone = ses.total > 0 && ses.filled >= ses.total;
            var btnFill = filledDone
                ? button('Supprimer les scores', function () { window.fpClearQual(ses.session); }, 'fp-btn-danger')
                : button('Saisir tout le départ', function () { window.fpFillQual(ses.session); }, 'fp-btn-go');
            tdAction.appendChild(btnFill);
            tdAction.appendChild(document.createTextNode(' '));

            // bouton à 3 états : rien à valider (désactivé, gris) / valider (vert) / dévalider (orange)
            var anyFilledSes      = (ses.distances || []).some(function (d) { return d.filled > 0; });
            var anyToValidateSes  = (ses.distances || []).some(function (d) { return d.filled > d.confirmed; });
            var allValidatedSes   = anyFilledSes && !anyToValidateSes;
            var validateSesClass  = !anyFilledSes ? 'fp-btn-done' : (allValidatedSes ? 'fp-btn-undo' : 'fp-btn-go');
            var btnValidate = button(
                !anyFilledSes ? 'Rien à valider' : (allValidatedSes ? 'Dévalider tout le départ' : 'Valider tout le départ'),
                function () {
                    window.fpValidateQual(ses.session, !allValidatedSes);
                },
                validateSesClass
            );
            if (!anyFilledSes) btnValidate.disabled = true;
            tdAction.appendChild(btnValidate);
            tdAction.appendChild(document.createTextNode(' '));

            // "Compléter"/"Vider" sont le même bouton : une fois le départ complet (plus de place
            // libre, et au moins une cible physique), il sert à le vider plutôt qu'à le compléter.
            // Un départ sans aucune cible configurée (capacity=0) reste "Départ complet" désactivé,
            // comme avant — il n'y a jamais rien à compléter ni à vider.
            var emptySlots = ses.emptySlots || 0;
            var noCapacity = !ses.capacity;
            var isFull     = !noCapacity && emptySlots <= 0;
            var btnComplete = button(
                isFull ? 'Vider le départ' : (emptySlots > 0 ? 'Compléter le départ' : 'Départ complet'),
                isFull
                    ? function () { window.fpEmptyQualSession(ses.session); }
                    : function () { window.fpOpenCompleteModal(ses.session, emptySlots); },
                isFull ? 'fp-btn-danger' : (emptySlots > 0 ? 'fp-btn-go' : 'fp-btn-done')
            );
            if (noCapacity) btnComplete.disabled = true;
            tdAction.appendChild(btnComplete);
            tdAction.appendChild(document.createTextNode(' '));

            // "Affecter les cibles" : étape séparée de "Compléter le départ" (qui n'inscrit plus
            // que sur le départ, sans cible) — place sur un emplacement libre les archers présents
            // qui n'en ont pas encore. Une fois tout le monde placé, bascule en "Désaffecter les
            // cibles" (l'inverse — retire la cible de tout le monde, sans désinscrire personne).
            var unassigned  = ses.unassigned || 0;
            var allAssigned = ses.total > 0 && unassigned === 0;
            var btnAssign = allAssigned
                ? button('Désaffecter les cibles', function () { window.fpUnassignQualTargets(ses.session); }, 'fp-btn-undo')
                : button(
                    unassigned > 0 ? ('Affecter les cibles (' + unassigned + ')') : 'Cibles affectées',
                    function () { window.fpAssignQualTargets(ses.session); },
                    unassigned > 0 ? 'fp-btn-go' : 'fp-btn-done'
                );
            if (!allAssigned && !(unassigned > 0)) btnAssign.disabled = true;
            tdAction.appendChild(btnAssign);
            trHead.appendChild(tdAction);

            body.appendChild(trHead);

            (ses.distances || []).forEach(function (d) {
                var trDist = el('tr', { className: 'fp-row-dist' });

                trDist.appendChild(el('td', { text: '' }));
                trDist.appendChild(el('td', { text: 'Série ' + d.dist }));
                trDist.appendChild(el('td', { text: String(d.total) }));
                trDist.appendChild(el('td', { text: d.filled + ' / ' + d.total }));
                trDist.appendChild(el('td', { text: d.confirmed + ' / ' + d.total }));

                var tdDistAction = el('td');
                // même bascule que pour le départ entier, au niveau d'une seule série.
                var distFilledDone = d.total > 0 && d.filled >= d.total;
                var btnDistFill = distFilledDone
                    ? button('Supprimer les scores', function () { window.fpClearQualDist(ses.session, d.dist); }, 'fp-btn-danger')
                    : button('Saisir cette série', function () { window.fpFillQualDist(ses.session, d.dist); }, 'fp-btn-go');
                tdDistAction.appendChild(btnDistFill);
                tdDistAction.appendChild(document.createTextNode(' '));

                // bouton à 3 états : rien à valider (désactivé, gris) / valider (vert) / dévalider (orange)
                var distConfirmedDone = d.filled > 0 && d.confirmed >= d.filled;
                var distValidateClass = d.filled === 0 ? 'fp-btn-done' : (distConfirmedDone ? 'fp-btn-undo' : 'fp-btn-go');
                var btnDistValidate = button(
                    d.filled === 0 ? 'Rien à valider' : (distConfirmedDone ? 'Dévalider cette série' : 'Valider cette série'),
                    function () {
                        window.fpValidateQualDist(ses.session, d.dist, !distConfirmedDone);
                    },
                    distValidateClass
                );
                if (d.filled === 0) btnDistValidate.disabled = true;
                tdDistAction.appendChild(btnDistValidate);
                trDist.appendChild(tdDistAction);

                body.appendChild(trDist);
            });
        });
    }

    function renderFinal(rows) {
        var body = document.getElementById('fpFinalBody');
        body.innerHTML = '';
        if (!rows.length) {
            var tr = el('tr');
            var td = el('td', { text: 'Aucune catégorie en finale.' });
            td.colSpan = 5;
            tr.appendChild(td);
            body.appendChild(tr);
            return;
        }
        rows.forEach(function (ev) {
            var tr = el('tr');

            tr.appendChild(el('td', { text: String(ev.name || ev.event) }));
            tr.appendChild(el('td', { text: ev.team ? 'Équipe' : 'Individuel' }));
            tr.appendChild(el('td', { text: ev.phaseName !== null && ev.phaseName !== undefined ? String(ev.phaseName) : '—' }));

            var tdStatus = el('td');
            tdStatus.appendChild(badge(ev.status));
            tr.appendChild(tdStatus);

            var tdAction = el('td');
            var ongoingClass = ev.status === 'ongoing' ? 'fp-btn-go' : 'fp-btn-done';
            var btn1 = button('Avancer d’un tour', function () {
                window.fpFillFinal(ev.event, ev.team);
            }, ongoingClass);
            var btn2 = button('Avancer jusqu’à la finale', function () {
                window.fpFillFinalAll(ev.event, ev.team, ev.phaseName);
            }, ongoingClass);
            if (ev.status !== 'ongoing') { btn1.disabled = true; btn2.disabled = true; }
            var btn3 = button('Réinitialiser', function () {
                window.fpResetFinalEvent(ev.event, ev.team, ev.name || ev.event);
            }, 'fp-btn-danger');
            tdAction.appendChild(btn1);
            tdAction.appendChild(document.createTextNode(' '));
            tdAction.appendChild(btn2);
            tdAction.appendChild(document.createTextNode(' '));
            tdAction.appendChild(btn3);
            tr.appendChild(tdAction);

            body.appendChild(tr);
        });
    }

    window.fpLoadStatus = function (onDone) {
        fetch(FP_AJAX + '?action=status').then(function (r) { return r.json(); }).then(function (data) {
            renderQual(data.qual || []);
            renderFinal(data.final || []);
            if (onDone) onDone();
        }).catch(function (e) {
            setStatus('Erreur de chargement : ' + e);
            if (onDone) onDone();
        });
    };

    document.addEventListener('DOMContentLoaded', function () {
        window.fpLoadStatus();
        window.fpLoadVegasFRStatus();
    });
})();
