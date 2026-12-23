(function () {
    'use strict';

    var themesById = {};
    var searchTimer = null;
    var currentSide = '';
    var activeId = null;

    function el(id) { return document.getElementById(id); }

    function debounceSearch() {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(doSearch, 220);
    }

    function loadMeta() {
        fetch(FH_AJAX + '?action=meta')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                (data.themes || []).forEach(function (t) { themesById[t.id] = t.label; });
                renderProgress(data.progress);
            });
    }

    function renderProgress(progress) {
        var body = el('fhProgressBody');
        if (!progress || !progress.phase2_enrichment) {
            body.innerHTML = '<span style="color:#999;">No data.</span>';
            return;
        }
        var html = '';
        var totalAll = 0, enrichedAll = 0;
        var sections = Object.keys(progress.phase2_enrichment).sort();
        sections.forEach(function (s) {
            var p = progress.phase2_enrichment[s];
            var total = p.totalFunctions || 0;
            var done = p.enrichedFunctions || 0;
            totalAll += total;
            enrichedAll += done;
            var pct = total > 0 ? Math.round((done / total) * 100) : 0;
            html += '<div class="fh-progress-row"><span>' + s + '</span><span>' + done + ' / ' + total + '</span></div>';
            html += '<div class="fh-progress-bar-outer"><div class="fh-progress-bar-inner" style="width:' + pct + '%;"></div></div>';
        });
        var pctAll = totalAll > 0 ? Math.round((enrichedAll / totalAll) * 100) : 0;
        html = '<div style="font-weight:bold; margin-bottom:4px;">Total: ' + enrichedAll + ' / ' + totalAll + ' (' + pctAll + '%)</div>' + html;
        body.innerHTML = html;
    }

    function doSearch() {
        var q = el('fhQuery').value;
        var theme = el('fhTheme').value;
        var section = el('fhSection').value;
        var enrichedOnly = el('fhEnrichedOnly').checked ? '1' : '';

        var params = new URLSearchParams({
            action: 'search',
            q: q,
            theme: theme,
            section: section,
            side: currentSide,
            enrichedOnly: enrichedOnly,
            sort: el('fhSort').value,
            limit: 100
        });

        el('fhResultsMeta').textContent = 'Searching…';

        fetch(FH_AJAX + '?' + params.toString())
            .then(function (r) { return r.json(); })
            .then(renderResults);
    }

    function sideLabel(side) {
        return side === 'client' ? 'Client (JS)' : 'Server (PHP)';
    }

    function renderResults(data) {
        var meta = el('fhResultsMeta');
        var list = el('fhResultsList');
        meta.textContent = data.total + ' result(s)' + (data.total > data.results.length ? ' — ' + data.results.length + ' shown' : '');
        list.innerHTML = '';

        if (data.results.length === 0) {
            list.innerHTML = '<div style="color:#999; padding:10px;">No function found.</div>';
            return;
        }

        data.results.forEach(function (f) {
            var item = document.createElement('div');
            item.className = 'fh-result-item' + (f.id === activeId ? ' fh-result-item-active' : '');
            item.dataset.id = f.id;
            item.onclick = function () {
                var prev = list.querySelector('.fh-result-item-active');
                if (prev) prev.classList.remove('fh-result-item-active');
                item.classList.add('fh-result-item-active');
                activeId = f.id;
                showDetail(f.id);
            };

            var themesHtml = (f.themes || []).map(function (t) {
                return '<span class="fh-theme-tag">' + escapeHtml(themesById[t] || t) + '</span>';
            }).join('');

            item.innerHTML =
                '<div class="fh-result-header">' +
                '<span class="fh-side-tag fh-side-' + escapeHtml(f.side) + '">' + escapeHtml(sideLabel(f.side)) + '</span>' +
                (f.class ? '<span class="fh-result-class">' + escapeHtml(f.class) + '::</span>' : '') +
                '<span class="fh-result-name">' + escapeHtml(f.name) + '()</span>' +
                (f.enriched ? '<span class="fh-badge">documented</span>' : '<span class="fh-badge fh-badge-undoc">undocumented</span>') +
                (f.stale ? '<span class="fh-badge fh-badge-stale">source changed since documented</span>' : '') +
                '<span class="fh-result-location">' + escapeHtml(f.section) + ' — ' + escapeHtml(f.file) + ':' + f.line + '</span>' +
                '</div>' +
                '<div class="fh-result-date">Last modified: ' + formatDate(f.fileModifiedAt, 'unknown') + '</div>' +
                (f.description ? '<div class="fh-result-desc">' + escapeHtml(f.description) + '</div>' : '') +
                (themesHtml ? '<div>' + themesHtml + '</div>' : '');

            list.appendChild(item);
        });
    }

    function showDetail(id) {
        var detail = el('fhDetail');
        detail.innerHTML = '<div class="fh-detail-placeholder">Loading…</div>';

        fetch(FH_AJAX + '?action=detail&id=' + encodeURIComponent(id))
            .then(function (r) { return r.json(); })
            .then(function (f) {
                if (f.error) {
                    detail.innerHTML = '<div class="fh-detail-placeholder">Function not found.</div>';
                    return;
                }

                var paramsHtml = '';
                if (f.parameters && f.parameters.length) {
                    paramsHtml = '<ul>' + f.parameters.map(function (p) {
                        return '<li><code>' + escapeHtml(p.name || '') + '</code>' +
                            (p.type ? ' <em>(' + escapeHtml(p.type) + ')</em>' : '') +
                            (p.description ? ' — ' + escapeHtml(p.description) : '') + '</li>';
                    }).join('') + '</ul>';
                } else if (f.paramsRaw) {
                    paramsHtml = '<div class="fh-detail-sig">' + escapeHtml(f.paramsRaw) + '</div>';
                } else {
                    paramsHtml = '<em style="color:#999;">No parameters.</em>';
                }

                var returnsHtml = '<em style="color:#999;">Not documented.</em>';
                if (f.returns) {
                    returnsHtml = (f.returns.type ? '<code>' + escapeHtml(f.returns.type) + '</code> — ' : '') + escapeHtml(f.returns.description || '');
                }

                var depsHtml = (f.dependencies && f.dependencies.length)
                    ? f.dependencies.map(function (d) { return '<span class="fh-badge">' + escapeHtml(d) + '</span>'; }).join(' ')
                    : '<em style="color:#999;">No documented dependency.</em>';

                var themesHtml = (f.themes && f.themes.length)
                    ? f.themes.map(function (t) { return '<span class="fh-theme-tag">' + escapeHtml(themesById[t] || t) + '</span>'; }).join('')
                    : '<em style="color:#999;">No theme assigned.</em>';

                var staleHtml = f.stale
                    ? '<div class="fh-detail-stale-warning">⚠ The source file was modified after this function was documented (' +
                      formatDate(f.fileModifiedAt) + ' &gt; ' + formatDate(f.catalogedAt) + '). Review it for drift.</div>'
                    : '';

                var datesHtml =
                    '<div class="fh-detail-dates">' +
                    '<span>Documented: <strong>' + formatDate(f.catalogedAt, 'not documented yet') + '</strong></span>' +
                    '<span>File last modified: <strong>' + formatDate(f.fileModifiedAt, 'unknown') + '</strong></span>' +
                    '</div>';

                detail.innerHTML =
                    '<h3><span class="fh-side-tag fh-side-' + escapeHtml(f.side) + '">' + escapeHtml(sideLabel(f.side)) + '</span> ' +
                    (f.class ? escapeHtml(f.class) + '::' : '') + escapeHtml(f.name) + '()</h3>' +
                    '<div style="color:#888; font-size:.85em;">' + escapeHtml(f.section) + ' — ' + escapeHtml(f.file) + ':' + f.line + '</div>' +
                    datesHtml +
                    staleHtml +
                    '<div class="fh-detail-sig">' + escapeHtml(f.signatureRaw || '') + '</div>' +
                    '<div class="fh-detail-section"><div class="fh-detail-section-title">Description</div>' +
                    (f.description ? '<div>' + escapeHtml(f.description).replace(/\n/g, '<br>') + '</div>' : '<em style="color:#999;">Not documented yet.</em>') + '</div>' +
                    '<div class="fh-detail-section"><div class="fh-detail-section-title">Themes</div>' + themesHtml + '</div>' +
                    '<div class="fh-detail-section"><div class="fh-detail-section-title">Parameters</div>' + paramsHtml + '</div>' +
                    '<div class="fh-detail-section"><div class="fh-detail-section-title">Return value</div>' + returnsHtml + '</div>' +
                    '<div class="fh-detail-section"><div class="fh-detail-section-title">Dependencies</div>' + depsHtml + '</div>' +
                    (f.notes ? '<div class="fh-detail-section"><div class="fh-detail-section-title">Notes</div><div>' + escapeHtml(f.notes).replace(/\n/g, '<br>') + '</div></div>' : '');
            });
    }

    function formatDate(iso, fallback) {
        if (!iso) return fallback || '—';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return iso;
        return d.toISOString().slice(0, 10);
    }

    function escapeHtml(s) {
        if (s === null || s === undefined) return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    document.addEventListener('DOMContentLoaded', function () {
        el('fhQuery').addEventListener('input', debounceSearch);
        el('fhTheme').addEventListener('change', doSearch);
        el('fhSection').addEventListener('change', doSearch);
        el('fhEnrichedOnly').addEventListener('change', doSearch);
        el('fhSort').addEventListener('change', doSearch);

        var switchEl = el('fhSideSwitch');
        switchEl.querySelectorAll('.fh-switch-opt').forEach(function (btn) {
            btn.addEventListener('click', function () {
                currentSide = btn.getAttribute('data-value') || '';
                switchEl.querySelectorAll('.fh-switch-opt').forEach(function (b) {
                    b.classList.toggle('fh-switch-opt-active', b === btn);
                });
                doSearch();
            });
        });

        loadMeta();
        doSearch();
    });
})();
