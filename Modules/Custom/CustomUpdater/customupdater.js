(function () {
    'use strict';

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function setStatus(msg, isError) {
        var el = document.getElementById('cuStatus');
        el.textContent = msg || '';
        el.className = isError ? 'cu-error' : '';
    }

    function repoOf(el) {
        return $(el).closest('.cu-repo');
    }

    function render($repo, data) {
        var html = '';
        data.modules.forEach(function (m) {
            var inst = m.installed === null ? '<span class="cu-badge cu-none">non installé</span>'
                : (m.installed === 'dev' ? '<span class="cu-badge cu-none">dev</span>' : esc(m.installed));
            var latest = m.latest ? esc(m.latest)
                : '<span class="cu-badge cu-none">aucune release</span>';
            var action;
            if (m.canUpdate) {
                action = '<input type="button" class="Button" value="' + (m.installed === null ? 'Installer' : 'Mettre à jour')
                    + '" data-module="' + esc(m.name) + '">';
            } else if (m.latest) {
                action = '<span class="cu-badge cu-ok">à jour</span> <input type="button" class="Button" value="Réinstaller" data-module="'
                    + esc(m.name) + '" data-force="1">';
            } else {
                action = '';
            }
            html += '<tr><td><b>' + esc(m.name) + '</b></td><td>' + inst + '</td><td>' + latest + '</td><td>'
                + esc(m.date || '') + '</td><td>' + action + '</td></tr>';
        });
        $repo.find('.cu-body').html(html || '<tr><td colspan="5">Aucun module.</td></tr>');
    }

    function params($repo) {
        return { repo: $repo.data('repo'), branch: $repo.find('.cu-branch').val() };
    }

    function refresh($repo, keepMessage) {
        if (!keepMessage) setStatus('Vérification…');
        return $.getJSON(CU_AJAX, $.extend({ action: 'status' }, params($repo))).done(function (data) {
            render($repo, data);
            if (data.root) $('#cuRoot').text(data.root);
            if (keepMessage) return;
            if (data.error) setStatus(data.error, true);
            else if (!data.env.zip || !data.env.curl) setStatus('Extensions PHP manquantes (zip, curl).', true);
            else setStatus('');
        }).fail(function () {
            setStatus('Erreur de communication avec le serveur.', true);
        });
    }

    function update($repo, name, btn, force) {
        var q = force ? 'Réinstaller ' + name + ' en écrasant les fichiers actuels (même version) ?' : 'Mettre à jour ' + name + ' ?';
        if ($repo.data('type') === 'git') {
            q = 'TOUT le contenu de ' + name + ' va être remplacé par celui de la branche ' + $repo.find('.cu-branch').val()
                + ' (une sauvegarde est faite avant). Continuer ?';
        }
        if (!window.confirm(q)) return;
        $(btn).prop('disabled', true);
        setStatus('Mise à jour de ' + name + '…');
        $.post(CU_AJAX + '?action=update', $.extend({ module: name }, params($repo)), null, 'json').done(function (r) {
            setStatus(r.message || r.error, !r.ok);
            refresh($repo, true);
        }).fail(function () {
            setStatus('Erreur de communication avec le serveur.', true);
            $(btn).prop('disabled', false);
        });
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('input[data-module]');
        if (b) return update(repoOf(b), b.getAttribute('data-module'), b, b.getAttribute('data-force') === '1');
        var c = e.target.closest && e.target.closest('.cu-check');
        if (c) refresh(repoOf(c));
    });
    document.addEventListener('change', function (e) {
        if (e.target.classList && e.target.classList.contains('cu-branch')) refresh(repoOf(e.target));
    });
    $(function () {
        $('.cu-repo').each(function () { refresh($(this)); });
    });
})();
