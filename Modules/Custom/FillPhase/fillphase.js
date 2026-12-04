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

    function doFetch(action, params) {
        var qs = Object.keys(params || {}).map(function (k) {
            return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
        }).join('&');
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
            var filledDone = ses.total > 0 && ses.filled >= ses.total;
            var btnFill = button(filledDone ? 'Déjà rempli' : 'Remplir tout le départ', function () {
                window.fpFillQual(ses.session);
            }, filledDone ? 'fp-btn-done' : 'fp-btn-go');
            if (filledDone) btnFill.disabled = true;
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
                var distFilledDone = d.total > 0 && d.filled >= d.total;
                var btnDistFill = button(distFilledDone ? 'Déjà remplie' : 'Remplir cette série', function () {
                    window.fpFillQualDist(ses.session, d.dist);
                }, distFilledDone ? 'fp-btn-done' : 'fp-btn-go');
                if (distFilledDone) btnDistFill.disabled = true;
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
    });
})();
