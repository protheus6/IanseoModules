/*
 * Résultats par Ronde (module Prints) : tableau des Rondes du concours + éditeur des structures.
 * Données de départ : window.RD_INIT (PrnRonde.inc.php, rd_renderSection).
 * Stockage : fichier du concours sur le serveur (AjaxRonde.php) ; si le serveur ne peut pas écrire,
 * les Rondes sont gardées dans ce navigateur (localStorage) et passées dans l'URL des PDF.
 * Tout texte venant des données est inséré avec textContent (jamais en HTML).
 */
(function () {
	"use strict";
	var INIT = window.RD_INIT;
	var root = document.getElementById("rdApp");
	if (!INIT || !root) return;

	var DEPTS = {
		"01": "Ain", "02": "Aisne", "03": "Allier", "04": "Alpes-de-Haute-Provence", "05": "Hautes-Alpes", "06": "Alpes-Maritimes",
		"07": "Ardèche", "08": "Ardennes", "09": "Ariège", "10": "Aube", "11": "Aude", "12": "Aveyron", "13": "Bouches-du-Rhône",
		"14": "Calvados", "15": "Cantal", "16": "Charente", "17": "Charente-Maritime", "18": "Cher", "19": "Corrèze", "20": "Corse",
		"21": "Côte-d'Or", "22": "Côtes-d'Armor", "23": "Creuse", "24": "Dordogne", "25": "Doubs", "26": "Drôme", "27": "Eure",
		"28": "Eure-et-Loir", "29": "Finistère", "30": "Gard", "31": "Haute-Garonne", "32": "Gers", "33": "Gironde", "34": "Hérault",
		"35": "Ille-et-Vilaine", "36": "Indre", "37": "Indre-et-Loire", "38": "Isère", "39": "Jura", "40": "Landes", "41": "Loir-et-Cher",
		"42": "Loire", "43": "Haute-Loire", "44": "Loire-Atlantique", "45": "Loiret", "46": "Lot", "47": "Lot-et-Garonne", "48": "Lozère",
		"49": "Maine-et-Loire", "50": "Manche", "51": "Marne", "52": "Haute-Marne", "53": "Mayenne", "54": "Meurthe-et-Moselle",
		"55": "Meuse", "56": "Morbihan", "57": "Moselle", "58": "Nièvre", "59": "Nord", "60": "Oise", "61": "Orne", "62": "Pas-de-Calais",
		"63": "Puy-de-Dôme", "64": "Pyrénées-Atlantiques", "65": "Hautes-Pyrénées", "66": "Pyrénées-Orientales", "67": "Bas-Rhin",
		"68": "Haut-Rhin", "69": "Rhône", "70": "Haute-Saône", "71": "Saône-et-Loire", "72": "Sarthe", "73": "Savoie", "74": "Haute-Savoie",
		"75": "Paris", "76": "Seine-Maritime", "77": "Seine-et-Marne", "78": "Yvelines", "79": "Deux-Sèvres", "80": "Somme", "81": "Tarn",
		"82": "Tarn-et-Garonne", "83": "Var", "84": "Vaucluse", "85": "Vendée", "86": "Vienne", "87": "Haute-Vienne", "88": "Vosges",
		"89": "Yonne", "90": "Territoire de Belfort", "91": "Essonne", "92": "Hauts-de-Seine", "93": "Seine-Saint-Denis",
		"94": "Val-de-Marne", "95": "Val-d'Oise"
	};
	var NAME_MAX = 60;
	var MAX_RONDES = 50;

	var clubs = INIT.clubs || [];
	var clubByCode = {};
	clubs.forEach(function (c) { clubByCode[c.code] = c; });
	// Regroupement par département seulement pour des codes FFTA (7 chiffres : région, département, club)
	var byDept = clubs.length > 0 && clubs.every(function (c) { return /^\d{7}$/.test(c.code); });

	var mode = INIT.storage && INIT.storage.ok ? "server" : "browser";
	var canWrite = mode === "browser" || !!INIT.canWrite;
	var LS_KEY = "ianseo.prints.rondes." + INIT.key;
	var state = { rev: INIT.rev || 0, rondes: INIT.rondes || [] };
	if (mode === "browser") state.rondes = lsLoad();
	var editor = null;   // Ronde en cours de modification
	var others = null;   // liste « Reprendre une Ronde d'un autre concours »
	var message = null;  // {type: ok|err|warn, text}
	var cutRank = "";
	var busy = false;

	// ── Outils ────────────────────────────────────────────────────────────────
	function el(tag, attrs, children) {
		var e = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				var v = attrs[k];
				if (v === null || v === undefined || v === false) return;
				if (k === "text") e.textContent = v;
				else if (k === "className") e.className = v;
				else if (k.substr(0, 2) === "on") e.addEventListener(k.substr(2), v);
				else e.setAttribute(k, v === true ? "" : v);
			});
		}
		(children || []).forEach(function (c) {
			if (c === null || c === undefined || c === false) return;
			e.appendChild(typeof c === "string" ? document.createTextNode(c) : c);
		});
		return e;
	}
	function fold(s) {
		return String(s).toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
	}
	function cleanName(s) {
		s = String(s || "").replace(/[\u0000-\u001f\u007f]+/g, " ").replace(/\s+/g, " ").trim();
		return s.length > NAME_MAX ? s.substr(0, NAME_MAX).trim() : s;
	}
	function nameTaken(name, exceptId) {
		var k = name.toLowerCase();
		return state.rondes.some(function (r) { return r.id !== exceptId && r.name.toLowerCase() === k; });
	}
	function uniqueName(name) {
		if (!nameTaken(name, "")) return name;
		for (var i = 2; i < 1000; i++) {
			var suffix = " (" + i + ")";
			var cand = name.substr(0, NAME_MAX - suffix.length).trim() + suffix;
			if (!nameTaken(cand, "")) return cand;
		}
		return name;
	}
	// Dates en UTC (ISO 8601), affichées à l'heure locale du poste
	function nowStr() {
		return new Date().toISOString().replace(/\.\d{3}Z$/, "Z");
	}
	function shortDate(s) {
		if (!/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(s || "")) return "";
		var d = new Date(s);
		function p(n) { return (n < 10 ? "0" : "") + n; }
		return p(d.getDate()) + "/" + p(d.getMonth() + 1) + " " + p(d.getHours()) + ":" + p(d.getMinutes());
	}
	function newId() {
		var a = new Uint8Array(4);
		(window.crypto || window.msCrypto).getRandomValues(a);
		return "r" + Array.prototype.map.call(a, function (b) { return (b < 16 ? "0" : "") + b.toString(16); }).join("");
	}
	function stats(codes) {
		var n = 0, a = 0, absent = 0;
		codes.forEach(function (c) {
			if (clubByCode[c]) { n++; a += clubByCode[c].n; } else absent++;
		});
		return { n: n, archers: a, absent: absent };
	}
	function setMessage(type, text) { message = text ? { type: type, text: text } : null; }

	// ── Stockage navigateur (si le serveur ne peut pas écrire) ────────────────
	function lsLoad() {
		try {
			var d = JSON.parse(window.localStorage.getItem(LS_KEY) || "{}");
			return (Array.isArray(d.rondes) ? d.rondes : []).filter(function (r) {
				return r && typeof r.id === "string" && typeof r.name === "string" && Array.isArray(r.codes);
			});
		} catch (e) { return []; }
	}
	function lsSave() {
		try {
			window.localStorage.setItem(LS_KEY, JSON.stringify({ rondes: state.rondes }));
			return true;
		} catch (e) { return false; }
	}

	// ── Serveur ───────────────────────────────────────────────────────────────
	function request(act, payload) {
		var opts = { credentials: "same-origin", headers: { "Accept": "application/json" } };
		if (payload !== undefined) {
			opts.method = "POST";
			opts.headers["Content-Type"] = "application/json";
			opts.body = JSON.stringify(payload);
		}
		return fetch(INIT.urls.ajax + "?act=" + encodeURIComponent(act), opts).then(function (r) {
			return r.json().catch(function () {
				return { ok: false, error: "Réponse inattendue du serveur (" + r.status + ")." };
			});
		}, function () {
			return { ok: false, error: "Le serveur ne répond pas : rien n'a été enregistré." };
		});
	}
	function applyServerState(res) {
		if (res && Array.isArray(res.rondes)) {
			state.rondes = res.rondes;
			state.rev = res.rev;
		}
	}

	/** Opérations communes aux deux stockages : save {id?, rev?, name, codes, uniq?}, delete {id, rev}, import {rondes}. */
	function perform(act, payload) {
		if (mode === "server") {
			busy = true;
			render();
			return request(act, payload).then(function (res) {
				busy = false;
				applyServerState(res);
				return res;
			});
		}
		var res = localOp(act, payload);
		if (res.ok && !lsSave()) res = { ok: false, error: "Le navigateur refuse d'enregistrer les Rondes." };
		if (!res.ok) state.rondes = lsLoad();
		return Promise.resolve(res);
	}
	function localOp(act, p) {
		var i, r;
		if (act === "save") {
			var name = cleanName(p.name);
			if (!name) return { ok: false, error: "Donnez un nom à la Ronde." };
			if (!p.id) {
				if (state.rondes.length >= MAX_RONDES) return { ok: false, error: "Nombre maximal de Rondes atteint (" + MAX_RONDES + ")." };
				if (p.uniq) name = uniqueName(name);
				else if (nameTaken(name, "")) return { ok: false, error: "Une Ronde s'appelle déjà « " + name + " »." };
				r = { id: newId(), name: name, codes: p.codes.slice().sort(), rev: 1, updated: nowStr() };
				state.rondes.push(r);
				return { ok: true, id: r.id, name: name };
			}
			for (i = 0; i < state.rondes.length; i++) if (state.rondes[i].id === p.id) break;
			if (i === state.rondes.length) return { ok: false, conflict: true, error: "Cette Ronde n'existe plus." };
			if (nameTaken(name, p.id)) return { ok: false, error: "Une Ronde s'appelle déjà « " + name + " »." };
			state.rondes[i] = { id: p.id, name: name, codes: p.codes.slice().sort(), rev: state.rondes[i].rev + 1, updated: nowStr() };
			return { ok: true, id: p.id, name: name };
		}
		if (act === "delete") {
			var before = state.rondes.length;
			state.rondes = state.rondes.filter(function (x) { return x.id !== p.id; });
			return state.rondes.length < before ? { ok: true } : { ok: false, error: "Cette Ronde a déjà été supprimée." };
		}
		if (act === "import") {
			var added = 0;
			(p.rondes || []).forEach(function (x) {
				var n = cleanName(x && x.name);
				if (!n || state.rondes.length >= MAX_RONDES) return;
				state.rondes.push({ id: newId(), name: uniqueName(n), codes: (x.codes || []).map(String).slice(0, 1000).sort(), rev: 1, updated: nowStr() });
				added++;
			});
			return added ? { ok: true, added: added } : { ok: false, error: "Aucune Ronde valable à importer." };
		}
		return { ok: false, error: "Action inconnue." };
	}

	// ── Liens PDF ─────────────────────────────────────────────────────────────
	function pdfUrl(team, ronde) {
		var q = [];
		if (team) q.push("Team=1");
		if (mode === "server") {
			q.push("Ronde=" + encodeURIComponent(ronde ? ronde.id : "all"));
		} else {
			var list = (ronde ? [ronde] : state.rondes).map(function (r) { return { name: r.name, codes: r.codes }; });
			q.push("Def=" + encodeURIComponent(JSON.stringify(list)));
		}
		if (/^\d+$/.test(cutRank) && +cutRank > 0) q.push("CutRank=" + cutRank);
		return INIT.urls.pdf + "?" + q.join("&");
	}
	function pdfLink(team, ronde, title) {
		return el("a", { href: pdfUrl(team, ronde), className: "Link", target: "PrintOut", title: title },
			[el("img", { src: INIT.urls.pdfImg, border: "0", alt: "PDF" })]);
	}

	// ── Actions ───────────────────────────────────────────────────────────────
	function confirmLeaveEditor() {
		return !editor || !editor.dirty || window.confirm("Abandonner les modifications de la Ronde en cours ?");
	}
	function openEditor(ronde) {
		if (!confirmLeaveEditor()) return;
		others = null;
		var codes = {};
		(ronde ? ronde.codes : []).forEach(function (c) { codes[c] = true; });
		editor = { id: ronde ? ronde.id : "", rev: ronde ? ronde.rev : 0, name: ronde ? ronde.name : "", codes: codes, dirty: false, search: "" };
		editor.groups = buildGroups(codes);
		setMessage(null);
		render();
		var inp = root.querySelector(".rd-editor input[type=text]");
		if (inp && !ronde) inp.focus();
	}
	function closeEditor() {
		editor = null;
		render();
	}
	function saveEditor() {
		var name = cleanName(editor.name);
		if (!name) { setMessage("err", "Donnez un nom à la Ronde."); render(); return; }
		var payload = { id: editor.id, rev: editor.rev, name: name, codes: Object.keys(editor.codes).filter(function (c) { return editor.codes[c]; }) };
		perform("save", payload).then(function (res) {
			if (res.ok) {
				editor = null;
				setMessage("ok", "Ronde « " + res.name + " » enregistrée.");
			} else {
				if (res.conflict) editor = null;
				setMessage("err", res.error || "L'enregistrement a échoué.");
			}
			render();
		});
	}
	function duplicate(ronde) {
		if (!confirmLeaveEditor()) return;
		editor = null;
		perform("save", { name: ronde.name + " (copie)", codes: ronde.codes, uniq: true }).then(function (res) {
			setMessage(res.ok ? "ok" : "err", res.ok ? "Copie créée : « " + res.name + " »." : res.error);
			render();
		});
	}
	function remove(ronde) {
		if (!window.confirm("Supprimer la Ronde « " + ronde.name + " » ?")) return;
		if (editor && editor.id === ronde.id) editor = null;
		perform("delete", { id: ronde.id, rev: ronde.rev }).then(function (res) {
			setMessage(res.ok ? "ok" : "err", res.ok ? "Ronde « " + ronde.name + " » supprimée." : res.error);
			render();
		});
	}
	function showOthers() {
		if (!confirmLeaveEditor()) return;
		editor = null;
		others = { loading: true, list: [] };
		render();
		request("others").then(function (res) {
			others = { loading: false, list: res.ok ? res.tournaments : [], error: res.ok ? "" : res.error };
			render();
		});
	}
	function takeOver(r) {
		perform("save", { name: r.name, codes: r.codes, uniq: true }).then(function (res) {
			setMessage(res.ok ? "ok" : "err", res.ok ? "Ronde « " + res.name + " » ajoutée à ce concours." : res.error);
			if (res.ok) others = null;
			render();
		});
	}
	function exportFile() {
		var data = {
			format: "ianseo-rondes", version: 1, tourCode: INIT.tourCode, tourName: INIT.tourName, exported: nowStr(),
			rondes: state.rondes.map(function (r) { return { name: r.name, codes: r.codes }; })
		};
		var blob = new Blob([JSON.stringify(data, null, 2)], { type: "application/json" });
		var a = el("a", { href: URL.createObjectURL(blob), download: "rondes_" + INIT.key + ".json" });
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
	}
	function importFile(file) {
		if (!file) return;
		var reader = new FileReader();
		reader.onload = function () {
			var list = null;
			try {
				var d = JSON.parse(reader.result);
				list = Array.isArray(d) ? d : (d && Array.isArray(d.rondes) ? d.rondes : null);
			} catch (e) { list = null; }
			if (!list) { setMessage("err", "Ce fichier n'est pas un export de Rondes."); render(); return; }
			list = list.filter(function (r) { return r && typeof r.name === "string" && Array.isArray(r.codes); })
				.map(function (r) { return { name: r.name, codes: r.codes.map(String) }; });
			perform("import", { rondes: list }).then(function (res) {
				setMessage(res.ok ? "ok" : "err", res.ok ? res.added + " Ronde(s) importée(s)." : res.error);
				render();
			});
		};
		reader.readAsText(file);
	}

	// ── Éditeur : groupes de structures ───────────────────────────────────────
	function buildGroups(codes) {
		var map = {};
		clubs.forEach(function (c) {
			var k = byDept ? c.code.substr(2, 2) : "";
			(map[k] = map[k] || []).push(c);
		});
		function nSel(list) { return list.filter(function (c) { return codes[c.code]; }).length; }
		return Object.keys(map).sort(function (a, b) {
			return nSel(map[b]) - nSel(map[a]) || map[b].length - map[a].length || a.localeCompare(b);
		}).map(function (k) {
			return {
				label: k ? k + " – " + (DEPTS[k] || "Département " + k) : "Structures du concours",
				clubs: map[k].slice().sort(function (a, b) { return a.name.localeCompare(b.name, "fr"); })
			};
		});
	}

	function renderEditor() {
		var ed = editor;
		var summary = el("span");
		var dirty = el("span", { className: "rd-dirty" });
		var groupEls = [];

		function refresh() {
			var sel = Object.keys(ed.codes).filter(function (c) { return ed.codes[c]; });
			var s = stats(sel);
			summary.textContent = "";
			summary.appendChild(el("b", { text: String(s.n) }));
			summary.appendChild(document.createTextNode(" structure" + (s.n > 1 ? "s" : "") + " cochée" + (s.n > 1 ? "s" : "") + " sur " + clubs.length + " · "));
			summary.appendChild(el("b", { text: String(s.archers) }));
			summary.appendChild(document.createTextNode(" archer" + (s.archers > 1 ? "s" : "")));
			if (s.absent) summary.appendChild(document.createTextNode(" · " + s.absent + " structure(s) de la Ronde absente(s) de ce concours (gardée(s))"));
			dirty.textContent = ed.dirty ? "● modifications non enregistrées" : "";
			groupEls.forEach(function (g) {
				var on = g.boxes.filter(function (b) { return b.input.checked; }).length;
				g.count.textContent = g.label + " · " + g.boxes.length + " structure" + (g.boxes.length > 1 ? "s" : "") + (on ? " · " + on + " cochée" + (on > 1 ? "s" : "") : "");
				g.boxes.forEach(function (b) { b.label.className = b.input.checked ? "on" : ""; });
			});
		}
		function setCodes(boxes, value) {
			boxes.forEach(function (b) {
				if (b.label.style.display === "none") return;
				b.input.checked = value;
				ed.codes[b.code] = value;
			});
			ed.dirty = true;
			refresh();
		}
		function applySearch() {
			var q = fold(ed.search.trim());
			groupEls.forEach(function (g) {
				var visible = 0;
				g.boxes.forEach(function (b) {
					var show = !q || b.key.indexOf(q) >= 0;
					b.label.style.display = show ? "" : "none";
					if (show) visible++;
				});
				g.wrap.style.display = visible ? "" : "none";
			});
		}

		var box = el("div", { className: "rd-box" });
		ed.groups.forEach(function (gr) {
			var g = { label: gr.label, boxes: [], count: el("span") };
			var grid = el("div", { className: "rd-clubs" });
			gr.clubs.forEach(function (c) {
				var input = el("input", { type: "checkbox" });
				input.checked = !!ed.codes[c.code];
				var label = el("label", { title: c.name + " (" + c.code + ") : " + c.n + " archer" + (c.n > 1 ? "s" : "") },
					[input, " " + c.name + " ", el("small", { text: c.code + " · " + c.n })]);
				input.addEventListener("change", function () {
					ed.codes[c.code] = input.checked;
					ed.dirty = true;
					refresh();
				});
				g.boxes.push({ code: c.code, input: input, label: label, key: fold(c.name + " " + c.code) });
				grid.appendChild(label);
			});
			var links = el("span", null, [
				el("a", { text: "cocher" + (byDept ? " le département" : " tout"), onclick: function () { setCodes(g.boxes, true); } }),
				el("a", { text: "décocher", onclick: function () { setCodes(g.boxes, false); } })
			]);
			g.wrap = el("div", { className: "rd-dep" }, [el("div", { className: "rd-dep-h" }, [g.count, links]), grid]);
			groupEls.push(g);
			box.appendChild(g.wrap);
		});
		if (!clubs.length) box.appendChild(el("p", { text: "Aucune structure avec des archers dans ce concours." }));

		var nameInput = el("input", { type: "text", maxlength: String(NAME_MAX), value: ed.name, style: "width:16em", placeholder: "ex. Ronde du Valois" });
		nameInput.addEventListener("input", function () { ed.name = nameInput.value; ed.dirty = true; refresh(); });
		var searchInput = el("input", { type: "text", style: "width:10em", placeholder: "nom ou code", value: ed.search });
		searchInput.addEventListener("input", function () { ed.search = searchInput.value; applySearch(); });
		function allBoxes() { return groupEls.reduce(function (a, g) { return a.concat(g.boxes); }, []); }

		var title = ed.id ? "Modifier la Ronde « " + ed.name + " »" : "Nouvelle Ronde";
		var panel = el("div", { className: "rd-editor" }, [
			el("h4", { text: title }),
			el("div", { className: "rd-bar", style: "margin-top:0" }, [
				el("label", null, ["Nom : ", nameInput]),
				el("label", null, ["Rechercher : ", searchInput]),
				el("button", { type: "button", className: "button", text: "Tout cocher", onclick: function () { setCodes(allBoxes(), true); } }),
				el("button", { type: "button", className: "button", text: "Tout décocher", onclick: function () { setCodes(allBoxes(), false); } })
			]),
			box,
			el("div", { className: "rd-sum" }, [
				summary, " ",
				el("button", { type: "button", className: "button", style: "margin-left:10px", disabled: busy, onclick: saveEditor }, [el("b", { text: "Enregistrer" })]),
				" ",
				el("button", { type: "button", className: "button", text: "Annuler", onclick: function () { if (confirmLeaveEditor()) closeEditor(); } }),
				dirty
			])
		]);
		refresh();
		applySearch();
		return panel;
	}

	// ── Affichage ─────────────────────────────────────────────────────────────
	function render() {
		root.textContent = "";
		if (mode === "browser") {
			var w = el("div", { className: "rd-msg warn" }, [
				el("b", { text: "Rondes gardées dans ce navigateur uniquement. " }),
				(INIT.storage && INIT.storage.message ? INIT.storage.message + " " : ""),
				(INIT.storage && INIT.storage.path ? "Dossier : " + INIT.storage.path + ". " : ""),
				"Pour partager les Rondes entre les postes, donnez au serveur web le droit d'écrire dans ce dossier (sur un VPS Linux, par exemple : chown www-data et chmod 775). En attendant, utilisez Exporter / Importer pour les transférer."
			]);
			root.appendChild(w);
		} else if (!canWrite) {
			root.appendChild(el("div", { className: "rd-msg warn", text: "Consultation seule : il faut le droit Qualification en écriture pour créer ou modifier des Rondes." }));
		}
		if (message) root.appendChild(el("div", { className: "rd-msg " + message.type, text: message.text }));

		var head = ["Ronde", "Structures", "Archers", "Individuel"];
		if (INIT.hasTeams) head.push("Équipes");
		head.push("Dernière modification");
		if (canWrite) head.push("Actions");
		var table = el("table", { className: "rd-tab" }, [el("tr", null, head.map(function (h, i) {
			return el("th", { text: h, style: i === 0 ? "text-align:left" : null });
		}))]);

		if (!state.rondes.length) {
			table.appendChild(el("tr", null, [el("td", { colspan: String(head.length), style: "color:#777;font-style:italic", text: canWrite
				? "Aucune Ronde pour ce concours : cliquez sur « + Nouvelle Ronde »."
				: "Aucune Ronde pour ce concours." })]));
		}
		state.rondes.slice().sort(function (a, b) { return a.name.localeCompare(b.name, "fr"); }).forEach(function (r) {
			var s = stats(r.codes);
			var cells = [
				el("td", { className: "rd-name", text: r.name }),
				el("td", null, [String(s.n), s.absent ? el("small", { text: " (+" + s.absent + " absente" + (s.absent > 1 ? "s" : "") + ")" }) : null]),
				el("td", { text: String(s.archers) }),
				el("td", null, [pdfLink(false, r, r.name + " : résultats individuels")])
			];
			if (INIT.hasTeams) cells.push(el("td", null, [pdfLink(true, r, r.name + " : résultats par équipes")]));
			cells.push(el("td", { style: "font-size:0.85em;color:#555", text: shortDate(r.updated) }));
			if (canWrite) {
				var editing = editor && editor.id === r.id;
				cells.push(el("td", { className: "rd-act" }, [
					editing ? el("b", { style: "color:#6b5200", text: "en cours de modification" }) : el("a", { text: "Modifier", onclick: function () { openEditor(r); } }),
					el("a", { text: "Dupliquer", onclick: function () { duplicate(r); } }),
					el("a", { className: "rd-del", text: "Supprimer", onclick: function () { remove(r); } })
				]));
			}
			table.appendChild(el("tr", { className: editor && editor.id === r.id ? "rd-editing" : null }, cells));
		});
		if (state.rondes.length > 1) {
			var all = [
				el("td", { className: "rd-name", colspan: "3" }, ["Toutes les Rondes ", el("small", { text: "(un seul PDF, Rondes à la suite)" })]),
				el("td", null, [pdfLink(false, null, "Toutes les Rondes : résultats individuels")])
			];
			if (INIT.hasTeams) all.push(el("td", null, [pdfLink(true, null, "Toutes les Rondes : résultats par équipes")]));
			all.push(el("td", { colspan: canWrite ? "2" : "1" }));
			table.appendChild(el("tr", null, all));
		}
		root.appendChild(table);

		var cut = el("input", { type: "number", min: "1", style: "width:4em;text-align:center", placeholder: "tout", value: cutRank });
		cut.addEventListener("input", function () {
			cutRank = cut.value.trim();
			root.querySelectorAll("a[target=PrintOut]").forEach(function (a) {
				a.href = a.href.replace(/&CutRank=\d+/, "") + (/^\d+$/.test(cutRank) && +cutRank > 0 ? "&CutRank=" + cutRank : "");
			});
		});
		var fileInput = el("input", { type: "file", accept: ".json,application/json", style: "display:none" });
		fileInput.addEventListener("change", function () { importFile(fileInput.files[0]); fileInput.value = ""; });
		var bar = el("div", { className: "rd-bar" }, [
			canWrite ? el("button", { type: "button", className: "button", disabled: busy, onclick: function () { openEditor(null); } }, [el("b", { text: "+ Nouvelle Ronde" })]) : null,
			canWrite && mode === "server" ? el("button", { type: "button", className: "button", disabled: busy, text: "Reprendre une Ronde d'un autre concours…", onclick: showOthers }) : null,
			el("span", { className: "rd-sp" }),
			state.rondes.length ? el("button", { type: "button", className: "button", text: "Exporter (fichier)", onclick: exportFile }) : null,
			canWrite ? el("button", { type: "button", className: "button", disabled: busy, text: "Importer (fichier)", onclick: function () { fileInput.click(); } }) : null,
			fileInput,
			el("label", null, ["Nb places : ", cut])
		]);
		root.appendChild(bar);

		if (others) root.appendChild(renderOthers());
		if (editor) root.appendChild(renderEditor());
	}

	function renderOthers() {
		var box = el("div", { className: "rd-others" }, [
			el("div", { style: "display:flex;justify-content:space-between" }, [
				el("b", { text: "Reprendre une Ronde d'un autre concours de ce serveur" }),
				el("a", { text: "Fermer", style: "color:#0a58ca;text-decoration:underline;cursor:pointer", onclick: function () { others = null; render(); } })
			])
		]);
		if (others.loading) { box.appendChild(el("p", { text: "Chargement…" })); return box; }
		if (others.error) { box.appendChild(el("p", { text: others.error })); return box; }
		if (!others.list.length) { box.appendChild(el("p", { text: "Aucune Ronde enregistrée dans les autres concours de ce serveur." })); return box; }
		others.list.forEach(function (t) {
			var ul = el("ul", { style: "margin:4px 0 8px 0" });
			t.rondes.forEach(function (r) {
				var s = stats(r.codes);
				ul.appendChild(el("li", null, [
					el("b", { text: r.name }),
					" – " + r.codes.length + " structure" + (r.codes.length > 1 ? "s" : "") + " dont " + s.n + " présente" + (s.n > 1 ? "s" : "") + " ici (" + s.archers + " archers) ",
					el("button", { type: "button", className: "button", text: "Reprendre", onclick: function () { takeOver(r); } })
				]));
			});
			box.appendChild(el("div", { style: "margin-top:6px" }, [el("div", { text: t.code + (t.name ? " – " + t.name : "") }), ul]));
		});
		return box;
	}

	window.addEventListener("beforeunload", function (e) {
		if (editor && editor.dirty) { e.preventDefault(); e.returnValue = ""; }
	});
	render();
})();
