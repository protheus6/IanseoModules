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

    // Replie/déplie un bloc ".fp-section" au clic sur son titre — ignore les clics sur un bouton
    // d'action qui vivrait dans ce même titre (ex: la section Round robin).
    window.fpToggleSection = function (titleEl, evt) {
        if (evt && evt.target && evt.target.tagName === 'INPUT') return;
        var section = titleEl.closest('.fp-section');
        if (section) section.classList.toggle('fp-collapsed');
    };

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
                setStatus('');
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
            setStatus('');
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
            setStatus('');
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
            setStatus('');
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
        showOverlay('Inscription des archers sur le départ ' + session + '...');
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
        if (!window.confirm('Supprimer les archers du départ ' + session + ' ? Tous les archers qui y sont affectés ' +
            'seront entièrement supprimés du tournoi (inscription et scores compris), pas seulement ' +
            'retirés de ce départ. Action irréversible.')) {
            return;
        }
        setStatus('Traitement...');
        showOverlay('Suppression des archers du départ ' + session + '...');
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

    window.fpAssignUnsessioned = function (session) {
        call('assignUnsessioned', { session: session }, function (data) {
            if (data && !data.error) {
                setStatus(data.assigned + ' archer(s) affecté(s) au départ ' + session + (data.waiting > data.assigned ? ' (' + (data.waiting - data.assigned) + ' toujours sans départ, plus de place).' : '.'));
            }
        }, 'Affectation des archers sans départ au départ ' + session + '...');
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
            td.colSpan = 7;
            tr.appendChild(td);
            body.appendChild(tr);
            return;
        }
        rows.forEach(function (ses) {
            var trHead = el('tr', { className: 'fp-row-session' });

            trHead.appendChild(el('td', { text: String(ses.label) }));
            trHead.appendChild(el('td', { text: '' }));
            trHead.appendChild(el('td', { text: ses.total + ' / ' + ses.capacity }));
            trHead.appendChild(el('td', { text: ses.filled + ' / ' + ses.total }));
            trHead.appendChild(el('td', { text: ses.confirmed + ' / ' + ses.total }));

            // Deux colonnes bien séparées : "Score / Validation" (saisie + validation des feuilles)
            // et "Gestion archers" (qui est sur le départ, et sur quelle cible), pour ne pas
            // mélanger deux familles d'actions très différentes dans une même colonne.
            var tdScore = el('td');
            // une fois toute la saisie faite, "Saisir tout le départ" devient "Supprimer les
            // scores" (l'inverse) plutôt qu'un bouton "Déjà saisi" désactivé : les archers restent
            // affectés, seuls les scores et validations sont effacés.
            var filledDone = ses.total > 0 && ses.filled >= ses.total;
            var btnFill = filledDone
                ? button('Supprimer les scores', function () { window.fpClearQual(ses.session); }, 'fp-btn-danger')
                : button('Saisir tout le départ', function () { window.fpFillQual(ses.session); }, 'fp-btn-go');
            tdScore.appendChild(btnFill);
            tdScore.appendChild(document.createTextNode(' '));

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
            tdScore.appendChild(btnValidate);
            trHead.appendChild(tdScore);

            var tdArchers = el('td');
            // "Compléter"/"Vider" sont le même bouton : une fois le départ complet (plus de place
            // libre, et au moins une cible physique), il sert à le vider plutôt qu'à le compléter.
            // Un départ sans aucune cible configurée (capacity=0) reste "Départ complet" désactivé.
            // "Inscrire"/"Supprimer" sont deux boutons distincts (plus une bascule) : il doit être
            // possible de supprimer des archers d'un départ même s'il n'est pas complet, dès qu'il
            // y en a au moins un.
            var emptySlots = ses.emptySlots || 0;
            var btnInscrire = button(
                emptySlots > 0 ? 'Inscrire des archers' : 'Départ complet',
                function () { window.fpOpenCompleteModal(ses.session, emptySlots); },
                emptySlots > 0 ? 'fp-btn-go' : 'fp-btn-done'
            );
            if (!(emptySlots > 0)) btnInscrire.disabled = true;
            tdArchers.appendChild(btnInscrire);
            tdArchers.appendChild(document.createTextNode(' '));

            var btnSupprimer = button(
                ses.total > 0 ? 'Supprimer les archers' : 'Aucun archer',
                function () { window.fpEmptyQualSession(ses.session); },
                ses.total > 0 ? 'fp-btn-danger' : 'fp-btn-done'
            );
            if (!(ses.total > 0)) btnSupprimer.disabled = true;
            tdArchers.appendChild(btnSupprimer);
            tdArchers.appendChild(document.createTextNode(' '));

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
            tdArchers.appendChild(btnAssign);

            // archers inscrits au tournoi mais sans départ : bouton pour les affecter à ce départ
            // (dans la limite des places libres ; la cible se pose ensuite avec "Affecter les cibles").
            if ((ses.noSession || 0) > 0) {
                tdArchers.appendChild(document.createTextNode(' '));
                var btnNoSes = button('Affecter les archers sans départ (' + ses.noSession + ')',
                    function () { window.fpAssignUnsessioned(ses.session); },
                    emptySlots > 0 ? 'fp-btn-go' : 'fp-btn-done');
                if (!(emptySlots > 0)) btnNoSes.disabled = true;
                tdArchers.appendChild(btnNoSes);
            }
            trHead.appendChild(tdArchers);

            body.appendChild(trHead);

            (ses.distances || []).forEach(function (d) {
                var trDist = el('tr', { className: 'fp-row-dist' });

                trDist.appendChild(el('td', { text: '' }));
                trDist.appendChild(el('td', { text: 'Série ' + d.dist }));
                trDist.appendChild(el('td', { text: '' }));
                trDist.appendChild(el('td', { text: d.filled + ' / ' + d.total }));
                trDist.appendChild(el('td', { text: d.confirmed + ' / ' + d.total }));

                var tdDistScore = el('td');
                // même bascule que pour le départ entier, au niveau d'une seule série.
                var distFilledDone = d.total > 0 && d.filled >= d.total;
                var btnDistFill = distFilledDone
                    ? button('Supprimer les scores', function () { window.fpClearQualDist(ses.session, d.dist); }, 'fp-btn-danger')
                    : button('Saisir cette série', function () { window.fpFillQualDist(ses.session, d.dist); }, 'fp-btn-go');
                tdDistScore.appendChild(btnDistFill);
                tdDistScore.appendChild(document.createTextNode(' '));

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
                tdDistScore.appendChild(btnDistValidate);
                trDist.appendChild(tdDistScore);

                // pas de gestion d'archers au niveau d'une série (cible/lettre = tout le départ) —
                // cellule vide pour garder l'alignement avec la colonne du départ.
                trDist.appendChild(el('td', { text: '' }));

                body.appendChild(trDist);
            });
        });
    }

    // Table séparée par type (ind./équipe) — plus de colonne "Type" puisque chaque table n'affiche
    // déjà qu'un seul des deux.
    function renderFinalTable(rows, bodyId) {
        var body = document.getElementById(bodyId);
        body.innerHTML = '';
        if (!rows.length) {
            var tr = el('tr');
            var td = el('td', { text: 'Aucune catégorie en finale.' });
            td.colSpan = 4;
            tr.appendChild(td);
            body.appendChild(tr);
            return;
        }
        rows.forEach(function (ev) {
            var tr = el('tr');

            tr.appendChild(el('td', { text: String(ev.name || ev.event) }));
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
            if (ev.rr) {
                // épreuve à poules : le tableau est alimenté par la résolution du round robin (section
                // ci-dessus), pas par "Initialiser les phases". Tant que les poules ne sont pas finies
                // il n'y a rien à jouer ici, et réinitialiser le tableau seul le désynchroniserait du
                // round robin : le bouton remet donc à zéro le round robin de l'épreuve ET son tableau.
                if (ev.rrOnly) {
                    tr.children[1].textContent = 'Poules seulement (pas de tableau)';
                } else if (ev.status === 'waiting') {
                    tr.children[1].textContent = 'En attente du round robin';
                }
                btn3.value = 'Réinitialiser (round robin + tableau)';
                btn3.onclick = function () { window.fpRRReset(ev.event, ev.name || ev.event); };
            }
            tdAction.appendChild(btn1);
            tdAction.appendChild(document.createTextNode(' '));
            tdAction.appendChild(btn2);
            tdAction.appendChild(document.createTextNode(' '));
            tdAction.appendChild(btn3);
            tr.appendChild(tdAction);

            body.appendChild(tr);
        });
    }

    function renderFinal(rows) {
        renderFinalTable(rows.filter(function (ev) { return !ev.team; }), 'fpFinalIndBody');
        renderFinalTable(rows.filter(function (ev) { return ev.team; }), 'fpFinalTeamBody');
    }


    // ═══════════════════════════════════════════════════════════════════
    // ROUND ROBIN
    // ═══════════════════════════════════════════════════════════════════

    var RR_STEP_LABELS = {
        fill: 'saisie des matchs',
        resolveGroup: 'résolution de la poule',
        resolveLevel: 'résolution du niveau',
        waiting: 'en attente',
        done: 'terminé'
    };

    // Une étape de l'événement RR : retourne une promesse { kind: 'fill'|'resolve'|'done'|'waiting', sig, data }.
    // La résolution passe par AbsRobin-action.php, dont la réponse contient event/level/group (et pas 'step').
    function rrDoStep(event, team) {
        return doFetch('rrStep', { event: event, team: team }).then(function (data) {
            // la réponse de buildSoTable (résolution) contient 'tables' et un 'error' toujours à 1 par défaut :
            // on la reconnaît d'abord, sans regarder 'error'.
            if (data && data.tables !== undefined && data.step === undefined) {
                return { kind: 'resolve', sig: 'res-' + data.level + '-' + data.group, data: data };
            }
            if (data && data.error) return { kind: 'error', data: data };
            if (data && data.step === 'fill')  return { kind: 'fill', sig: 'fill-' + data.level, data: data };
            if (data && (data.step === 'done' || data.step === 'waiting')) return { kind: data.step, data: data };
            if (data && data.level !== undefined) return { kind: 'resolve', sig: 'res-' + data.level + '-' + data.group, data: data };
            return { kind: 'error', data: { error: 'Réponse inattendue : ' + JSON.stringify(data).slice(0, 200) } };
        });
    }

    // Enchaîne les étapes d'un événement jusqu'à "done"/"waiting" ; $maxSteps évite toute boucle infinie.
    // onProgress(kind, n) permet d'afficher l'avancement. Retourne une promesse { end: kind, steps: n }.
    function rrRunEvent(event, team, label, onProgress) {
        var MAX_STEPS = 40, SAME_LIMIT = 3;
        return new Promise(function (resolve, reject) {
            var n = 0, lastSig = '', same = 0;
            (function loop() {
                rrDoStep(event, team).then(function (res) {
                    if (res.kind === 'error') { reject(res.data); return; }
                    if (res.kind === 'done' || res.kind === 'waiting') { resolve({ end: res.kind, steps: n, why: res.data && res.data.why }); return; }
                    n++;
                    same = (res.sig === lastSig) ? same + 1 : 0;
                    lastSig = res.sig;
                    if (onProgress) onProgress(res.kind, n);
                    if (same >= SAME_LIMIT) { reject({ error: 'Bloqué sur « ' + res.sig + ' » pour ' + event + ' (la résolution n’avance pas — égalité à départager à la main ?).' }); return; }
                    if (n >= MAX_STEPS) { reject({ error: 'Trop d’étapes pour ' + event + '.' }); return; }
                    loop();
                }).catch(reject);
            })();
        });
    }

    window.fpRRStep = function (event, team) {
        showOverlay('Étape RR : ' + event + '...');
        rrDoStep(event, team).then(function (res) {
            if (res.kind === 'error') { showFetchError(res.data); return; }
            setStatus('OK (' + (RR_STEP_LABELS[res.data.step] || res.kind) + ').');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) { showFetchError(null, e); });
    };

    // Remplit + valide un tour d'une poule (roundNo>0), ou toute la poule (roundNo=0).
    window.fpRRFillCell = function (event, team, level, group, roundNo, label) {
        call('rrFill', { event: event, team: team, level: level, group: group, roundNo: roundNo || 0 }, null,
            'Remplissage : ' + label + (roundNo ? ' — tour ' + roundNo : ' — tous les tours') + '...');
    };

    window.fpRRRunEvent = function (event, team, name) {
        showOverlay('Round robin ' + (name || event) + '...');
        rrRunEvent(event, team, name, function (kind, n) {
            showOverlay('Round robin ' + (name || event) + ' — étape ' + n + ' (' + (RR_STEP_LABELS[kind === 'resolve' ? 'resolveGroup' : kind] || kind) + ')...');
        }).then(function (res) {
            setStatus('OK — ' + event + ' : ' + res.steps + ' étape(s), ' + (RR_STEP_LABELS[res.end] || res.end) + (res.why ? ' (' + res.why + ')' : '') + '.');
            fpLoadStatus(function () { hideOverlay(); });
        }).catch(function (e) { showFetchError(e); });
    };

    // Tous les événements RR : plusieurs passes car un événement (play-off/play-down) n'est alimenté
    // qu'à la résolution de son événement source. S'arrête quand une passe n'a plus rien fait avancer.
    window.fpRRRunAll = function () {
        showOverlay('Round robin : lecture des événements...');
        doFetch('status', {}).then(function (st) {
            var events = (st.rr || []).filter(function (e) { return e.status !== 'done'; });
            if (!events.length) { setStatus('Rien à faire.'); hideOverlay(); return; }
            var pass = 0, MAX_PASS = 4;
            (function nextPass() {
                pass++;
                var progressed = 0, idx = 0;
                (function nextEvent() {
                    if (idx >= events.length) {
                        if (progressed && pass < MAX_PASS) { nextPass(); return; }
                        setStatus('OK — passes : ' + pass + '.');
                        fpLoadStatus(function () { hideOverlay(); });
                        return;
                    }
                    var ev = events[idx++];
                    showOverlay('Round robin — passe ' + pass + ' : ' + (ev.name || ev.event) + '...');
                    rrRunEvent(ev.event, ev.team, ev.name, null).then(function (res) {
                        progressed += res.steps;
                        nextEvent();
                    }).catch(function (e) { showFetchError(e); });
                })();
            })();
        }).catch(function (e) { showFetchError(null, e); });
    };

    window.fpRRReset = function (event, label) {
        var what = event ? ('l’événement ' + (label || event)) : 'TOUS les événements round robin';
        if (!window.confirm('Réinitialiser ' + what + ' ? Les scores, classements, résolutions de poules et tableaux finals seront remis à zéro (équipes et grilles conservées). Irréversible.')) {
            return;
        }
        call('rrReset', event ? { event: event } : {}, null, 'Réinitialisation du round robin...');
    };

    // Même structure que la page Impressions du module Prints (« Feuilles de marque des Poules ») :
    // une ligne par poule (niveau · poule), une colonne par tour, une case colorée par (poule, tour) —
    // gris = équipes pas encore connues, orange = matchs à valider, vert = tout validé. Un clic sur
    // une case remplit + valide ce tour ; « Remplir la poule » fait tous les tours ; « Résoudre la
    // poule » (poule terminée) fait passer au niveau suivant / alimente play-off, play-down, tableau.
    var RR_CELL_ICON = { waiting: '●', ongoing: '▶', done: '✓' };

    function renderRR(grid, statusRows) {
        var table = document.getElementById('fpRRTable');
        var body  = document.getElementById('fpRRBody');
        if (!table || !body) return;
        body.innerHTML = '';
        var sect = document.getElementById('fpRRSection');
        if (sect) sect.style.display = grid.length ? '' : 'none';
        var thead = table.querySelector('thead');
        thead.innerHTML = '';

        if (!grid.length) {
            var tr0 = el('tr'), td0 = el('td', { text: 'Aucun événement round robin.' });
            td0.colSpan = 3; tr0.appendChild(td0); body.appendChild(tr0);
            return;
        }

        var maxRound = 0;
        grid.forEach(function (ev) { maxRound = Math.max(maxRound, ev.maxRound || 0); });
        var nCols = maxRound + 2;

        var trH = el('tr');
        trH.appendChild(el('th', { text: 'Épreuve · Niveau · Poule' }));
        for (var n = 1; n <= maxRound; n++) trH.appendChild(el('th', { text: 'Tour ' + n }));
        trH.appendChild(el('th', { text: 'Action' }));
        thead.appendChild(trH);

        var statusOf = {};
        (statusRows || []).forEach(function (s) { statusOf[s.event + '|' + s.team] = s.status; });

        grid.forEach(function (ev) {
            var evStatus = statusOf[ev.event + '|' + ev.team] || 'waiting';
            var canRun   = (ev.next.step !== 'done' && ev.next.step !== 'waiting');

            // ligne d'en-tête de l'épreuve
            var trEv = el('tr', { className: 'fp-row-session' });
            var tdEv = el('td');
            tdEv.colSpan = nCols;
            tdEv.appendChild(el('strong', { text: ev.event + ' — ' + String(ev.name || '') + '  ' }));
            tdEv.appendChild(badge(evStatus));
            tdEv.appendChild(el('span', { text: '  prochaine étape : ' + (RR_STEP_LABELS[ev.next.step] || ev.next.step) + (ev.next.level ? ' (niveau ' + ev.next.level + ')' : '') + '  ' }));
            var bAll = button('Jusqu’au bout', function () { window.fpRRRunEvent(ev.event, ev.team, ev.name); }, canRun ? 'fp-btn-go' : 'fp-btn-done');
            bAll.disabled = !canRun;
            tdEv.appendChild(bAll);
            tdEv.appendChild(document.createTextNode(' '));
            tdEv.appendChild(button('Réinitialiser', function () { window.fpRRReset(ev.event, ev.name); }, 'fp-btn-danger'));
            trEv.appendChild(tdEv);
            body.appendChild(trEv);

            ev.groups.forEach(function (g) {
                var label = ev.event + ' · ' + (g.levelName ? g.levelName + ' · ' : '') + g.name;
                var tr = el('tr', { className: 'fp-row-dist' });
                tr.appendChild(el('td', { text: label }));

                var allDone = true, anyTodo = false;
                for (var r = 1; r <= maxRound; r++) {
                    var c = g.rounds[r];
                    var td = el('td', { className: 'fp-rr-cell' });
                    if (!c) {
                        td.textContent = '—';
                        td.className += ' fp-rr-none';
                    } else {
                        td.className += ' fp-rr-' + c.status;
                        td.textContent = RR_CELL_ICON[c.status] + ' ' + c.confirmed + '/' + c.matches;
                        if (c.status !== 'done') allDone = false;
                        if (c.status === 'ongoing') {
                            anyTodo = true;
                            td.title = 'Remplir et valider ce tour';
                            (function (round) {
                                td.onclick = function () { window.fpRRFillCell(ev.event, ev.team, g.level, g.group, round, label); };
                            })(r);
                        } else if (c.status === 'waiting') {
                            td.title = 'Équipes pas encore connues';
                        }
                    }
                    tr.appendChild(td);
                }

                var tdA = el('td');
                var bPool = button('Remplir la poule', function () { window.fpRRFillCell(ev.event, ev.team, g.level, g.group, 0, label); }, anyTodo ? 'fp-btn-go' : 'fp-btn-done');
                bPool.disabled = !anyTodo;
                tdA.appendChild(bPool);
                tdA.appendChild(document.createTextNode(' '));
                if (g.terminal) {
                    tdA.appendChild(el('span', { text: allDone ? '✓ terminée (rien à alimenter derrière)' : '' }));
                } else if (g.solved) {
                    tdA.appendChild(el('span', { text: '✓ poule résolue' }));
                } else {
                    var canResolve = allDone && Object.keys(g.rounds).length > 0;
                    var bRes = button('Résoudre la poule', function () { window.fpRRStep(ev.event, ev.team); }, canResolve ? 'fp-btn-go' : 'fp-btn-done');
                    bRes.disabled = !canResolve;
                    bRes.title = 'Classement de la poule validé : alimente le niveau suivant / les play-off, play-down / le tableau final';
                    tdA.appendChild(bRes);
                }
                tr.appendChild(tdA);
                body.appendChild(tr);
            });
        });
    }

    window.fpLoadStatus = function (onDone) {
        fetch(FP_AJAX + '?action=status').then(function (r) { return r.json(); }).then(function (data) {
            renderQual(data.qual || []);
            renderFinal(data.final || []);
            renderRR(data.rrGrid || [], data.rr || []);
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
