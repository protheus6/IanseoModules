<?php
/**
 * Tableau complet des finales (épreuve + sous-épreuves de classement) :
 * fonctions de calcul et de dessin, sans accès à la base. Utilisé par PrnBracketFull.php.
 *
 * Mise en page : une colonne par tour ; chaque colonne contient tous les matchs joués
 * à ce tour, épreuve principale en haut puis sous-épreuves dans l'ordre des places.
 * Une case = une place : le match qui décide des places 9 à 16 est donc toujours
 * à la hauteur des lignes 9 à 16, quelle que soit la colonne.
 * Traits verts : où va le vainqueur ; traits rouges : où va le perdant.
 */

/** Phase d'un numéro de match ianseo : 1 = finale or (0-1), 0 = finale bronze (2-3), 2 = demies (4-7), 4 = quarts (8-15)… */
function bf_phase($m) {
	$m = intval($m);
	if ($m < 2) return 1;
	if ($m < 4) return 0;
	$p = 2;
	while ($p * 4 <= $m) $p *= 2;
	return $p;
}

/** Premier numéro de match de la phase de $m (finales or et bronze : 0). */
function bf_base($m) {
	return $m < 4 ? 0 : 2 * bf_phase($m);
}

/** Première phase « binaire » d'une épreuve (1/24 → 32, 1/12 → 16…). */
function bf_bitPhase($firstPhase) {
	$f = intval(valueFirstPhase(intval($firstPhase)));
	$p = 1;
	while ($p < $f) $p *= 2;
	return $p;
}

function bf_ord($n) {
	return $n == 1 ? '1ère' : $n . 'ème';
}

/**
 * « Duel pour la 5ème place » ou « Duels de la 9ème place à la 16ème place » en individuel ;
 * « Match… » / « Matchs… » pour les équipes et les doubles mixtes.
 */
function bf_placeLabel($from, $to, $team = 0) {
	$word = $team ? 'Match' : 'Duel';
	if ($to <= $from + 1) return $word . ' pour la ' . bf_ord($from) . ' place';
	return $word . 's de la ' . bf_ord($from) . ' place à la ' . bf_ord($to) . ' place';
}

/** Horaires prévus « AAAA-MM-JJ HH:MM:SS » (FinSchedule) regroupés par jour : date => heures triées. */
function bf_schedParse($keys) {
	$byDate = array();
	foreach ($keys as $k) {
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:\s+(\d{2}):(\d{2}))?/', trim((string)$k), $r) || intval($r[1]) == 0) continue;
		$d = $r[1] . '-' . $r[2] . '-' . $r[3];
		if (!isset($byDate[$d])) $byDate[$d] = array();
		if (isset($r[4]) && $r[4] !== '') $byDate[$d][$r[4] . ':' . $r[5]] = true;
	}
	ksort($byDate);
	foreach ($byDate as $d => $times) {
		ksort($times);
		$byDate[$d] = array_keys($times);
	}
	return $byDate;
}

/** Jour AAAA-MM-JJ : « Dim. 15/06/2025 », ou « Dimanche 15/06/2025 » en forme longue. */
function bf_dayText($d, $long = false) {
	$days = $long
		? array('Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi')
		: array('Dim.', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.');
	$ts = mktime(12, 0, 0, intval(substr($d, 5, 2)), intval(substr($d, 8, 2)), intval(substr($d, 0, 4)));
	return $days[intval(date('w', $ts))] . ' ' . date('d/m/Y', $ts);
}

/**
 * Texte d'un horaire prévu : « Dim. 15/06/2025 à 15:15 », « Dim. 15/06/2025 de 15:15 à 16:45 »…
 * Si $sameDay (AAAA-MM-JJ) est le seul jour concerné, l'heure seule : « 17:45 », « 16:45 à 17:15 ».
 * '' s'il n'y a aucun horaire.
 */
function bf_schedText($keys, $sameDay = '') {
	$byDate = bf_schedParse($keys);
	if (!$byDate) return '';
	if ($sameDay !== '' && array_keys($byDate) === array($sameDay) && $byDate[$sameDay]) {
		$t = $byDate[$sameDay];
		return count($t) == 1 ? $t[0] : $t[0] . ' à ' . end($t);
	}
	$parts = array();
	foreach ($byDate as $d => $times) {
		$txt = bf_dayText($d);
		if (count($times) == 1) $txt .= ' à ' . $times[0];
		elseif ($times) $txt .= ' de ' . $times[0] . ' à ' . end($times);
		$parts[] = $txt;
	}
	return implode(' / ', $parts);
}

/** Nom de colonne d'après la phase affichée par ianseo (namePhase). */
function bf_phaseName($n) {
	switch (intval($n)) {
		case 1:  return 'Finale';
		case 2:  return 'Demi-finale';
		case 4:  return 'Quart de finale';
		case 7:  return '1/6ème de finale';
		case 14: return '1/12ème de finale';
	}
	return '1/' . intval($n) . 'ème de finale';
}

/** Valeur d'un champ du match pour la case 0 (premier) ou 1 (adversaire). */
function bf_val($it, $s, $field) {
	$k = $s ? 'opp' . ucfirst($field) : $field;
	return isset($it[$k]) ? $it[$k] : '';
}

/** Identifiant du participant d'une case ('' si vide). */
function bf_slotId($it, $s, $team) {
	if ($team) {
		$id = intval(bf_val($it, $s, 'teamId'));
		return $id ? $id . '-' . intval(bf_val($it, $s, 'subTeam')) : '';
	}
	$id = intval(bf_val($it, $s, 'id'));
	return $id ? (string)$id : '';
}

/**
 * Construit le modèle d'une page.
 *
 * @param array  $evs      code => objet (EvCode, EvEventName, EvCodeParent, EvCodeParentWinnerBranch,
 *                         EvFinalFirstPhase, EvWinnerFinalRank) : toutes les épreuves du type
 * @param array  $sections rankData['sections'] de GridInd / GridTeam (épreuve dessinée,
 *                         ses sous-épreuves et ses ancêtres)
 * @param string $root     épreuve dessinée (avec toutes ses sous-épreuves)
 * @param int    $team     0 individuel, 1 équipes
 * @param callable|null $flagFor code club → array(fichier, 'JPG'|'SVG') ou null (drapeaux)
 * @return array|null
 */
function bf_buildModel($evs, $sections, $root, $team, $flagFor = null) {
	if (empty($evs[$root]) || intval($evs[$root]->EvFinalFirstPhase) == 0) return null;

	$hasBracket = function ($c) use ($evs) {
		return isset($evs[$c]) && intval($evs[$c]->EvFinalFirstPhase) != 0;
	};
	$parentOf = function ($c) use ($evs, $hasBracket) {
		$p = (string)$evs[$c]->EvCodeParent;
		return ($p !== '' && $p !== $c && $hasBracket($p)) ? $p : '';
	};
	$bitF = function ($c) use ($evs) {
		return bf_bitPhase($evs[$c]->EvFinalFirstPhase);
	};

	// Sous-épreuves avec tableau
	$kids = array();
	foreach ($evs as $c => $ev) {
		if ($hasBracket($c) && ($p = $parentOf($c)) !== '') $kids[$p][] = $c;
	}

	// Matchs : [épreuve][numéro pair] => match
	$M = array();
	foreach ($sections as $c => $sec) {
		if (empty($sec['phases'])) continue;
		foreach ($sec['phases'] as $ph) {
			if (empty($ph['items'])) continue;
			foreach ($ph['items'] as $it) {
				$m = intval($it['matchNo']);
				$M[$c][$m - ($m % 2)] = $it;
			}
		}
	}
	if (empty($M[$root])) return null;

	// Sous-arbre dessiné et décalage (en lignes) de chaque épreuve par rapport à la racine :
	// les perdants d'une phase de N matchs prennent les N lignes situées sous elle.
	$rowOff = array($root => 0);
	$stack = array($root);
	while ($stack) {
		$c = array_pop($stack);
		if (empty($kids[$c])) continue;
		foreach ($kids[$c] as $k) {
			if (isset($rowOff[$k])) continue;
			$rowOff[$k] = $rowOff[$c] + (empty($evs[$k]->EvCodeParentWinnerBranch) ? 2 * $bitF($k) : 0);
			$stack[] = $k;
		}
	}

	$rootR = max(1, intval($evs[$root]->EvWinnerFinalRank));
	$placeOf = function ($c) use ($evs, $rowOff, $rootR) {
		$r = intval($evs[$c]->EvWinnerFinalRank);
		return $r > 0 ? $r : $rootR + $rowOff[$c];
	};

	$rootBit = $bitF($root);
	$nCols = 1;
	for ($x = $rootBit; $x > 1; $x /= 2) $nCols++;
	$colOf = function ($m) use ($rootBit, $nCols) {
		if ($m < 4) return $nCols;
		$P = bf_phase($m);
		if ($P > $rootBit) return 0;
		$col = 1;
		for ($x = $rootBit; $x > $P; $x /= 2) $col++;
		return $col;
	};

	// Têtes de série : position dans la première phase de l'épreuve la plus haute
	$top = $root;
	for ($i = 0; $i < 20 && ($p = $parentOf($top)) !== ''; $i++) $top = $p;
	$seed = array();
	if (!empty($M[$top])) {
		$topBit = $bitF($top);
		foreach ($M[$top] as $m => $it) {
			if (bf_phase($m) != $topBit) continue;
			for ($s = 0; $s < 2; $s++) {
				$id = bf_slotId($it, $s, $team);
				$pos = bf_val($it, $s, 'position');
				if ($id !== '' && $pos) $seed[$id] = $pos;
			}
		}
	}

	// Case vide : « BYE » si personne ne peut plus y arriver, sinon en attente
	$populated = array();
	foreach ($M as $c => $ms) {
		foreach ($ms as $m => $it) {
			if (bf_slotId($it, 0, $team) !== '' || bf_slotId($it, 1, $team) !== '') $populated[$c][bf_phase($m)] = true;
		}
	}
	$source = function ($c, $s) use ($evs, $bitF, $parentOf) {
		if ($s < 2) return array($c, 4 + 2 * $s, 'W');
		if ($s < 4) return array($c, 4 + 2 * ($s - 2), 'L');
		if (bf_phase($s) < $bitF($c)) return array($c, 2 * $s, 'W');
		$p = $parentOf($c);
		if ($p === '') return null;
		return array($p, 2 * $s, empty($evs[$c]->EvCodeParentWinnerBranch) ? 'L' : 'W');
	};
	$memo = array();
	$state = function ($c, $s) use (&$state, &$memo, $M, $source, $populated, $team) {
		$key = $c . '#' . $s;
		if (isset($memo[$key])) return $memo[$key];
		$memo[$key] = '';
		$mEven = $s - ($s % 2);
		if (empty($M[$c][$mEven])) return '';
		if (bf_slotId($M[$c][$mEven], $s % 2, $team) !== '') return $memo[$key] = 'P';
		$src = $source($c, $s);
		if ($src === null || empty($M[$src[0]][$src[1]])) {
			return $memo[$key] = (empty($populated[$c][bf_phase($s)]) ? '' : 'B');
		}
		$a = $state($src[0], $src[1]);
		$b = $state($src[0], $src[1] + 1);
		if ($src[2] == 'W') return $memo[$key] = ($a == 'B' && $b == 'B') ? 'B' : '';
		return $memo[$key] = ($a == 'B' || $b == 'B') ? 'B' : '';
	};

	// Matchs dessinés
	$matches = array();
	$used = array();
	$maxK = 0;
	foreach ($rowOff as $c => $off0) {
		if (empty($M[$c])) continue;
		$mm = $M[$c];
		ksort($mm);
		$matchMode = !empty($sections[$c]['meta']['matchMode']);
		foreach ($mm as $m => $it) {
			$col = $colOf($m);
			$off = $off0 + ($m - bf_base($m));
			if ($col < 1 || $off < 0) continue;
			$k = intdiv($off, 2);
			if (isset($used[$col][$k])) continue;
			$used[$col][$k] = true;
			$maxK = max($maxK, $k);

			$st = array($state($c, $m), $state($c, $m + 1));
			$win = null;
			if (intval(bf_val($it, 0, 'winner'))) $win = 0;
			elseif (intval(bf_val($it, 1, 'winner'))) $win = 1;
			elseif ($st[0] == 'P' && $st[1] == 'B') $win = 0;
			elseif ($st[0] == 'B' && $st[1] == 'P') $win = 1;

			$started = false;
			foreach (array(0, 1) as $s) {
				if (intval(bf_val($it, $s, 'tie')) == 1 || intval(bf_val($it, $s, 'winner'))
					|| intval(bf_val($it, $s, 'score')) || intval(bf_val($it, $s, 'setScore'))
					|| bf_val($it, $s, 'irmText') != '') $started = true;
			}

			$slots = array();
			foreach (array(0, 1) as $s) {
				$id = bf_slotId($it, $s, $team);
				$sl = array('id' => $id, 'target' => (string)bf_val($it, $s, 'target'), 'pos' => '', 'name' => '', 'sub' => '',
					'flag' => null, 'score' => '', 'tb' => '', 'rank' => '', 'win' => ($win === $s), 'bye' => ($st[$s] == 'B'));
				if ($st[$s] == 'P') {
					$sl['pos'] = isset($seed[$id]) ? $seed[$id] : (string)bf_val($it, $s, 'position');
					$sl['name'] = trim((string)bf_val($it, $s, $team ? 'countryName' : 'athlete'));
					$sl['sub'] = $team ? '' : trim((string)bf_val($it, $s, 'countryName'));
					$cc = trim((string)bf_val($it, $s, 'countryCode'));
					if ($flagFor && $cc !== '') $sl['flag'] = $flagFor($cc);
					if ($started && intval(bf_val($it, $s, 'tie')) != 2) {
						$irm = trim((string)bf_val($it, $s, 'irmText'));
						$sl['score'] = $irm !== '' ? $irm : (string)bf_val($it, $s, $matchMode ? 'setScore' : 'score');
					}
					$tb = trim((string)bf_val($it, $s, 'tiebreakDecoded'));
					$sl['tb'] = $tb !== '' ? $tb : (intval(bf_val($it, $s, 'tie')) == 1 ? '+' : '');
				}
				$slots[$s] = $sl;
			}

			$matches[$c . '#' . $m] = array('kind' => 'match', 'ev' => $c, 'm' => $m, 'col' => $col, 'k' => $k,
				'group' => ($m < 2 ? 'G' : ($m < 4 ? 'B' : bf_phase($m))), 'win' => $win, 'st' => $st, 'slots' => $slots, 'label' => '',
				'when' => (string)bf_val($it, 0, 'scheduledKey'));
		}
	}

	// Perdants sans match suivant (pas de sous-épreuve, pas de petite finale) : affichés avec
	// leur classement dans la colonne suivante, à la ligne de leur place, là où serait la
	// sous-épreuve. Classement des perdants d'un même tour, à partir de la première place du
	// tour : par les points de set (système à sets) ou le score (score cumulé) du match perdu ;
	// en sets, à égalité, celui qui a gagné le plus de sets sur tous ses matchs passe devant ;
	// égalité restante : ex aequo. IRM (abandon, disqualification…) : après les autres. Tant
	// que le tour n'est pas terminé, chacun a la première place du tour.
	$setsWon = array();      // participant => sets gagnés (2 points de set) sur tous ses matchs
	foreach ($M as $list) {
		foreach ($list as $it) {
			for ($s = 0; $s < 2; $s++) {
				$id = bf_slotId($it, $s, $team);
				if ($id === '') continue;
				$n = 0;
				foreach (explode('|', (string)bf_val($it, $s, 'setPointsByEnd')) as $p) {
					if (trim($p) === '2') $n++;
				}
				$setsWon[$id] = (isset($setsWon[$id]) ? $setsWon[$id] : 0) + $n;
			}
		}
	}
	$rankBoxes = array();
	$rankLinks = array();
	$rankGroups = array();   // épreuve|phase => perdants (case, ligne, résultat) et tour terminé
	foreach ($matches as $key => $mt) {
		$m = $mt['m'];
		$c = $mt['ev'];
		if ($m < 4) continue;
		$P = bf_phase($m);
		$half = intdiv($m, 2);
		if ($P == 2) {
			$hasNext = isset($matches[$c . '#2']);
		} else {
			$hasNext = false;
			if (!empty($kids[$c])) {
				foreach ($kids[$c] as $kc) {
					if (isset($rowOff[$kc]) && $bitF($kc) * 2 == $P && empty($evs[$kc]->EvCodeParentWinnerBranch)) $hasNext = true;
				}
			}
		}
		if ($hasNext) continue;

		$col = $mt['col'] + 1;
		$row = $rowOff[$c] + $half;
		$k = intdiv($row, 2);
		$s = $row % 2;
		$bk = 'rank#' . $col . '#' . $k;
		if (!isset($rankBoxes[$bk])) {
			if (isset($used[$col][$k])) continue; // ligne déjà occupée par un match
			$empty = array('id' => '', 'target' => '', 'pos' => '', 'name' => '', 'sub' => '', 'flag' => null,
				'score' => '', 'tb' => '', 'rank' => '', 'win' => false, 'bye' => false);
			$rankBoxes[$bk] = array('kind' => 'rank', 'ev' => $c, 'm' => -1, 'P' => $P, 'col' => $col, 'k' => $k,
				'group' => 'R' . $P, 'win' => null, 'st' => array('', ''), 'slots' => array($empty, $empty), 'label' => '');
		}

		$ls = null;
		$lst = '';
		if ($mt['win'] !== null) {
			$ls = 1 - $mt['win'];
			$lst = $mt['st'][$ls];
		} elseif ($mt['st'][0] == 'B' && $mt['st'][1] == 'B') {
			$lst = 'B';
		}
		$rankBoxes[$bk]['st'][$s] = $lst;
		$rg = $c . '|' . $P;
		if (!isset($rankGroups[$rg])) {
			$rankGroups[$rg] = array('from' => $placeOf($c) + ($P == 2 ? 2 : $P), 'done' => true, 'losers' => array());
		}
		if ($lst == 'B') continue; // pas de perdant (BYE) : ni nom ni trait
		if ($mt['win'] === null) $rankGroups[$rg]['done'] = false; // match pas encore joué
		if ($lst == 'P') {
			$sl = $mt['slots'][$ls];
			$sl['target'] = '';
			$sl['score'] = '';
			$sl['tb'] = '';
			$sl['win'] = false;
			$rankBoxes[$bk]['slots'][$s] = $sl;
			$it = $M[$c][$m];
			$setMode = !empty($sections[$c]['meta']['matchMode']);
			$irm = trim((string)bf_val($it, $ls, 'irmText')) !== '';
			$rankGroups[$rg]['losers'][] = array('bk' => $bk, 's' => $s,
				'val' => $irm ? -1 : intval(bf_val($it, $ls, $setMode ? 'setScore' : 'score')),
				'sets' => ($setMode && !$irm && isset($setsWon[$sl['id']])) ? $setsWon[$sl['id']] : 0);
		}
		$rankLinks[] = array('type' => 'L', 'from' => $key, 'fromSlot' => $ls, 'to' => $bk, 'toSlot' => $s);
	}
	foreach ($rankGroups as $rg) {
		foreach ($rg['losers'] as $l) {
			$better = 0;   // perdants du tour classés devant
			if ($rg['done']) {
				foreach ($rg['losers'] as $o) {
					if ($o['val'] > $l['val'] || ($o['val'] == $l['val'] && $o['sets'] > $l['sets'])) $better++;
				}
			}
			$rankBoxes[$l['bk']]['slots'][$l['s']]['rank'] = bf_ord($rg['from'] + $better);
		}
	}
	foreach ($rankBoxes as $bk => $box) {
		if ($box['st'][0] == 'B' && $box['st'][1] == 'B') continue; // que des BYE
		$matches[$bk] = $box;
		$used[$box['col']][$box['k']] = true;
		$maxK = max($maxK, $box['k']);
	}

	// Horaire prévu de chaque colonne, affiché sous son titre : celui des matchs de l'épreuve
	// dessinée (le titre est sa phase), finale Bronze à part : la dernière colonne a celui de la
	// finale Or. Colonne sans match de l'épreuve dessinée : celui de tous ses matchs.
	$rootWhen = array();
	$allWhen = array();
	foreach ($matches as $mt) {
		if ($mt['kind'] !== 'match') continue;
		$allWhen[$mt['col']][] = $mt['when'];
		if ($mt['ev'] === $root && $mt['group'] !== 'B') $rootWhen[$mt['col']][] = $mt['when'];
	}
	$colKeys = array();
	$colSched = array();
	$colDay = array();
	for ($col = 1; $col <= $nCols; $col++) {
		$colKeys[$col] = !empty($rootWhen[$col]) ? $rootWhen[$col] : (isset($allWhen[$col]) ? $allWhen[$col] : array());
		$colSched[$col] = bf_schedText($colKeys[$col]);
		$days = array_keys(bf_schedParse($colKeys[$col]));
		$colDay[$col] = count($days) == 1 ? $days[0] : '';
	}
	// Toutes les phases de la page le même jour : le jour va sous le titre de l'épreuve,
	// les colonnes et les bandeaux n'ont que l'heure
	$pageDays = array();
	foreach ($allWhen as $list) {
		foreach (bf_schedParse($list) as $d => $t) $pageDays[$d] = true;
	}
	$pageDay = count($pageDays) == 1 ? key($pageDays) : '';

	// Libellés : un par groupe de matchs consécutifs d'une même épreuve et d'une même phase.
	// Horaire du groupe à côté du libellé (finale Bronze comprise) seulement s'il diffère de celui
	// de la colonne ; heure seule si c'est le même jour.
	$byCol = array();
	foreach ($matches as $key => $mt) $byCol[$mt['col']][$mt['k']] = $key;
	foreach ($byCol as $col => $list) {
		ksort($list);
		$groups = array();
		$prev = null;
		foreach ($list as $k => $key) {
			$mt = $matches[$key];
			$gk = $mt['ev'] . '|' . $mt['group'];
			if ($prev !== null && $prev['gk'] === $gk && $prev['k'] == $k - 1) {
				$groups[count($groups) - 1]['n']++;
				$groups[count($groups) - 1]['keys'][] = $key;
			} else {
				$groups[] = array('first' => $key, 'n' => 1, 'keys' => array($key));
			}
			$prev = array('gk' => $gk, 'k' => $k);
		}
		foreach ($groups as $g) {
			$mt = $matches[$g['first']];
			$c = $mt['ev'];
			if ($mt['kind'] === 'rank') {
				$label = 'Éliminés en ' . lcfirst(bf_phaseName(namePhase(intval($evs[$c]->EvFinalFirstPhase), $mt['P'])));
			} elseif ($c === $root) {
				if ($mt['group'] !== 'B') continue; // titre de colonne
				$label = $rootR == 1 ? 'Finale Bronze' : bf_placeLabel($rootR + 2, $rootR + 3, $team);
			} else {
				$from = $placeOf($c) + ($mt['m'] - bf_base($mt['m']));
				$label = bf_placeLabel($from, $from + 2 * $g['n'] - 1, $team);
			}
			$when = '';
			if ($mt['kind'] === 'match') {
				$gKeys = array();
				foreach ($g['keys'] as $gk2) {
					if ($matches[$gk2]['kind'] === 'match') $gKeys[] = $matches[$gk2]['when'];
				}
				$full = bf_schedText($gKeys);
				if ($full === '') {
					if ($colSched[$col] !== '') $when = 'sans horaire';
				} elseif ($full !== $colSched[$col]) {
					$when = bf_schedText($gKeys, $pageDay !== '' ? $pageDay : $colDay[$col]);
				}
			}
			$matches[$g['first']]['label'] = $label;
			$matches[$g['first']]['labelWhen'] = $when;
			// Finale Bronze à une autre heure que l'Or : son propre en-tête (si la place le permet)
			if ($c === $root && $mt['kind'] === 'match' && $mt['group'] === 'B' && $when !== '' && $when !== 'sans horaire') {
				$matches[$g['first']]['ownHead'] = true;
			}
		}
	}

	// Traits : vainqueur (W) et perdant (L) vers leur match suivant
	$links = array();
	foreach ($rankLinks as $ln) {
		if (isset($matches[$ln['to']])) $links[] = $ln;
	}
	foreach ($matches as $key => $mt) {
		$m = $mt['m'];
		$c = $mt['ev'];
		if ($mt['kind'] !== 'match' || $m < 4) continue;
		$P = bf_phase($m);
		$half = intdiv($m, 2);
		$dest = array('W' => null, 'L' => null);
		if ($P == 2) {
			$dest['W'] = array($c, $half - 2);
			$dest['L'] = array($c, $half);
		} else {
			$dest['W'] = array($c, $half);
			if (!empty($kids[$c])) {
				foreach ($kids[$c] as $kc) {
					if (!isset($rowOff[$kc]) || $bitF($kc) * 2 != $P) continue;
					if (empty($evs[$kc]->EvCodeParentWinnerBranch)) {
						if ($dest['L'] === null) $dest['L'] = array($kc, $half);
					} else {
						$dest['W'] = array($kc, $half);
					}
				}
			}
		}
		foreach ($dest as $type => $d) {
			if ($d === null) continue;
			$dk = $d[0] . '#' . ($d[1] - $d[1] % 2);
			if (!isset($matches[$dk])) continue;
			$from = null;
			if ($mt['win'] !== null) $from = ($type == 'W') ? $mt['win'] : 1 - $mt['win'];
			$links[] = array('type' => $type, 'from' => $key, 'fromSlot' => $from, 'to' => $dk, 'toSlot' => $d[1] % 2);
		}
	}

	$ev = $evs[$root];
	$title = $ev->EvCode . ' - ' . get_text($ev->EvEventName, '', '', true);

	$colTitles = array();
	for ($col = 1; $col <= $nCols; $col++) {
		if ($col == $nCols) {
			$colTitles[$col] = $rootR == 1 ? 'Finale Or' : bf_placeLabel($rootR, $rootR + 1, $team);
		} else {
			$P = $rootBit >> ($col - 1);
			$colTitles[$col] = bf_phaseName(namePhase(intval($ev->EvFinalFirstPhase), $P));
		}
	}

	$colScheds = array();
	for ($col = 1; $col <= $nCols; $col++) {
		$colScheds[$col] = $colSched[$col] === '' ? 'Phases sans horaire' : bf_schedText($colKeys[$col], $pageDay);
	}

	return array(
		'root' => $root,
		'title' => $title,
		'team' => $team,
		'nCols' => $nCols,
		'nMatches' => $maxK + 1,
		'colTitles' => $colTitles,
		'colScheds' => $colScheds,
		'day' => $pageDay !== '' ? bf_dayText($pageDay, true) : '',
		'matches' => $matches,
		'links' => $links,
	);
}

/**
 * Contenu d'une case nom : drapeau du club (s'il existe), puis le nom ;
 * pour un archer, le club suit en gris, resserré si la place manque.
 */
function bf_drawName($pdf, $font, $x, $y, $w, $h, $sl, $fs, $bold) {
	if ($sl['name'] === '') return;
	$pad = 0.6;
	$x0 = $x + $pad;
	$avail = $w - 2 * $pad;
	if (!empty($sl['flag'])) {
		$fh = $h * 0.66;
		$fw = $fh * 1.5;
		$fy = $y + ($h - $fh) / 2;
		if ($sl['flag'][1] == 'SVG') {
			$pdf->ImageSVG($sl['flag'][0], $x0, $fy, $fw, $fh);
		} else {
			$pdf->Image($sl['flag'][0], $x0, $fy, $fw, $fh, 'JPG', '', '', true, 300, '', false, false, 0, true);
		}
		$x0 += $fw + 0.8;
		$avail -= $fw + 0.8;
	}
	if ($avail < 3) return;

	$pt = 0.3528; // mm par point
	if ($sl['sub'] !== '' && $h >= 4.2) {
		// Case assez haute : nom en haut, club en dessous
		$h1 = $h * 0.56;
		$h2 = $h - $h1;
		$pdf->SetFont($font, $bold ? 'B' : '', min($fs, $h1 / $pt * 0.9));
		$pdf->SetXY($x0 - 0.5, $y + 0.15);
		$pdf->Cell($avail + 0.5, $h1, $sl['name'], 0, 0, 'L');
		$pdf->SetFont($font, '', min($fs * 0.8, $h2 / $pt * 0.85));
		$pdf->SetTextColor(110);
		$pdf->SetXY($x0 - 0.5, $y + $h1 - 0.25);
		$pdf->Cell($avail + 0.5, $h2, bf_fitText($pdf, $sl['sub'], $avail), 0, 0, 'L');
		$pdf->SetTextColor(0);
		return;
	}

	$pdf->SetFont($font, $bold ? 'B' : '', $fs);
	$mainW = $pdf->GetStringWidth($sl['name']) + 0.6;
	$pdf->SetXY($x0 - 0.5, $y); // annule la marge intérieure de la cellule
	if ($sl['sub'] === '') {
		$pdf->Cell($avail + 0.5, $h, $sl['name'], 0, 0, 'L');
		return;
	}
	// Une seule ligne : le nom garde au moins 60 % de la place, le club suit, coupé si besoin
	$pdf->SetFont($font, '', $fs * 0.75);
	$subW = $pdf->GetStringWidth($sl['sub']) + 1;
	$wMain = ($mainW + $subW <= $avail) ? $mainW : min($mainW, max($avail * 0.6, $avail - $subW));
	$pdf->SetFont($font, $bold ? 'B' : '', $fs);
	$pdf->Cell($wMain + 0.5, $h, $sl['name'], 0, 0, 'L');
	if ($avail - $wMain >= 4) {
		$pdf->SetFont($font, '', $fs * 0.75);
		$pdf->SetTextColor(110);
		$pdf->SetXY($x0 + $wMain, $y);
		$pdf->Cell($avail - $wMain, $h, bf_fitText($pdf, $sl['sub'], $avail - $wMain), 0, 0, 'L');
		$pdf->SetTextColor(0);
	}
}

/**
 * Raccourcit un texte (police courante) pour qu'il tienne dans $w mm avec au plus
 * 20 % de resserrement ; un point final signale la coupure.
 */
function bf_fitText($pdf, $txt, $w) {
	$max = $w / 0.8 - 1;
	if ($pdf->GetStringWidth($txt) <= $max) return $txt;
	$len = function_exists('mb_strlen') ? mb_strlen($txt, 'UTF-8') : strlen($txt);
	while ($len > 1) {
		$len--;
		$cut = rtrim(function_exists('mb_substr') ? mb_substr($txt, 0, $len, 'UTF-8') : substr($txt, 0, $len)) . '.';
		if ($pdf->GetStringWidth($cut) <= $max) return $cut;
	}
	return '';
}

/** Format de papier conseillé : A4 jusqu'à 16 matchs par colonne (32 places), A3 au-delà. */
function bf_paperFor($model, $default = 'A4') {
	return $model['nMatches'] > 16 ? 'A3' : $default;
}

/**
 * Dessine une page (paysage) à partir du modèle.
 * $pdf : IanseoPdf (ou TCPDF avec une propriété FontStd).
 */
function bf_drawPage($pdf, $model, $format = 'A4') {
	$font = isset($pdf->FontStd) ? $pdf->FontStd : 'helvetica';
	$pdf->AddPage('L', $format);
	$bm = $pdf->getBreakMargin();
	$pdf->SetAutoPageBreak(false, $bm);

	$W = $pdf->getPageWidth();
	$H = $pdf->getPageHeight();
	$x0 = 10;
	$x1 = $W - 10;
	$y = max($pdf->GetY(), 10);
	$savedPad = method_exists($pdf, 'getCellPaddings') ? $pdf->getCellPaddings() : null;
	$pdf->setCellPaddings(0.5, 0, 0.5, 0);
	$pdf->SetTextColor(0);
	$pdf->SetDrawColor(0x33);

	// Titre et légende
	$pdf->SetFont($font, 'B', 11);
	$pdf->SetXY($x0, $y);
	$pdf->Cell(($x1 - $x0) * 0.62, 6, $model['title'], 0, 0, 'L');
	// Toutes les phases le même jour : le jour sous le titre, l'heure seule dans les colonnes
	$withDay = !empty($model['day']);
	if ($withDay) {
		$pdf->SetFont($font, 'B', 9);
		$pdf->SetXY($x0, $y + 5.2);
		$pdf->Cell(($x1 - $x0) * 0.62, 4, $model['day'], 0, 0, 'L');
	}

	$lx = $x1 - 62;
	$ly = $y + 3;
	$pdf->SetFont($font, '', 7);
	$pdf->SetLineStyle(array('width' => 0.4, 'color' => array(0, 150, 60), 'dash' => 0));
	$pdf->Line($lx, $ly, $lx + 7, $ly);
	$pdf->SetXY($lx + 8, $ly - 2);
	$pdf->Cell(22, 4, 'vainqueur', 0, 0, 'L');
	$pdf->SetLineStyle(array('width' => 0.4, 'color' => array(210, 40, 40), 'dash' => 0));
	$pdf->Line($lx + 31, $ly, $lx + 38, $ly);
	$pdf->SetXY($lx + 39, $ly - 2);
	$pdf->Cell(22, 4, 'perdant', 0, 0, 'L');

	// Dimensions
	$yHead = $y + ($withDay ? 10 : 6.8);
	$ySched = $yHead + 3.9;   // horaire prévu sous le titre de colonne
	$yGrid = $ySched + 3.4;
	$yEnd = $H - $bm - 1;
	$nM = max(1, $model['nMatches']);
	$pitch = min(18, ($yEnd - $yGrid) / $nM);

	// Finale Bronze à une autre heure que l'Or : elle descend sous son propre en-tête (titre +
	// horaire, comme en haut de colonne). Place libre sous elle dans sa colonne : dernière case
	// collée dessous, et hauteur libre après celle-ci (jusqu'à la case suivante ou le bas).
	$headGap = 0.8;   // entre la case de l'Or et le titre de la Bronze
	$headH = 7.3;     // titre + horaire
	$freeBelow = function ($mt, $pitch) use ($model, $nM, $yEnd, $yGrid) {
		$occ = array();
		foreach ($model['matches'] as $m2) {
			if ($m2['col'] == $mt['col']) $occ[$m2['k']] = true;
		}
		$last = $mt['k'];
		while (isset($occ[$last + 1])) $last++;
		$free = 0;
		for ($j = $last + 1; $j < $nM && !isset($occ[$j]); $j++) $free += $pitch;
		if ($j >= $nM) $free += $yEnd - $yGrid - $nM * $pitch;
		return array($last, $free);
	};
	// Colonne pleine : toutes les cases rapetissent un peu pour libérer cette place en bas
	// (en-têtes des cases gardés dès 8 mm par ligne au lieu de 8,5, polices inchangées)
	$reserved = false;
	foreach ($model['matches'] as $mt) {
		if (empty($mt['ownHead'])) continue;
		list(, $free) = $freeBelow($mt, $pitch);
		if ($free < $headGap + $headH - $pitch * 0.2) {
			$pitch = min(18, ($yEnd - $yGrid - $headGap - $headH - 0.1) / ($nM - 0.2));
			$reserved = true;
		}
	}
	$withHead = ($pitch >= ($reserved ? 8.0 : 8.5));
	if ($withHead) {
		$g = $pitch * 0.20;
		$h = $pitch * 0.18;
		$r = $pitch * 0.31;
	} else {
		$g = $pitch * 0.22;
		$h = 0;
		$r = $pitch * 0.39;
	}
	$pt = 0.3528; // mm par point
	$fsName = max(4, min(8, $r / $pt * 0.72));
	$fsHead = max(3.5, min(6, $h / $pt * 0.8));
	$fsLabel = max(4, min(7, $g / $pt * 0.8));

	$n = $model['nCols'];
	$avail = $x1 - $x0;
	$colW = min(75, $avail / ($n + 0.3 * ($n - 1)));
	$gap = $n > 1 ? min(35, ($avail - $n * $colW) / ($n - 1)) : 0;
	$xs = $x0 + ($avail - ($n * $colW + ($n - 1) * $gap)) / 2;
	$wT = min(7, $colW * 0.11);
	$wP = $wT;
	$wS = min(9, $colW * 0.13);
	$wB = $wS;
	$wN = $colW - $wT - $wP - $wS - $wB;

	$colX = function ($col) use ($xs, $colW, $gap) {
		return $xs + ($col - 1) * ($colW + $gap);
	};
	// Descente de la finale Bronze sous son en-tête : les cases collées dessous dans la colonne
	// descendent d'autant ; sans assez de place malgré tout, on garde le bandeau.
	$dy = array();
	$ownHead = array();
	$shift = $headGap + $headH - $g;
	foreach ($model['matches'] as $key => $mt) {
		if (empty($mt['ownHead'])) continue;
		list($last, $free) = $freeBelow($mt, $pitch);
		if ($free < $shift) continue;
		for ($i = $mt['k']; $i <= $last; $i++) $dy[$mt['col']][$i] = $shift;
		$ownHead[$key] = true;
	}
	$boxY = function ($k, $col = 0) use ($yGrid, $pitch, $g, $dy) {
		return $yGrid + $k * $pitch + $g + (isset($dy[$col][$k]) ? $dy[$col][$k] : 0);
	};
	$slotY = function ($k, $s, $col = 0) use ($boxY, $h, $r) {
		return $boxY($k, $col) + $h + $r * ($s + 0.5);
	};

	// Titres de colonnes
	$pdf->SetFont($font, 'B', 8.5);
	for ($col = 1; $col <= $n; $col++) {
		$pdf->SetXY($colX($col), $yHead);
		$pdf->Cell($colW, 4.5, $model['colTitles'][$col], 0, 0, 'C');
	}
	foreach ($model['colScheds'] as $col => $txt) {
		$none = ($txt === 'Phases sans horaire');
		$pdf->SetFont($font, $none ? 'I' : '', 7);
		$pdf->SetTextColor($none ? 130 : 60);
		$fs = 7;
		while ($fs > 4.5 && $pdf->GetStringWidth($txt) > $colW - 1) {
			$fs -= 0.25;
			$pdf->SetFont($font, $none ? 'I' : '', $fs);
		}
		$pdf->SetXY($colX($col), $ySched);
		$pdf->Cell($colW, 3.5, $txt, 0, 0, 'C');
	}
	$pdf->SetTextColor(0);

	// Bandeaux des sous-épreuves
	$pdf->SetFillColor(225);
	foreach ($ownHead as $key => $x) {
		// En-tête de la finale Bronze, comme celui de l'Or en haut de colonne
		$mt = $model['matches'][$key];
		$bx = $colX($mt['col']);
		$ty = $boxY($mt['k'], $mt['col']) - $headH;
		$pdf->SetFont($font, 'B', 8.5);
		$pdf->SetXY($bx, $ty);
		$pdf->Cell($colW, 4.5, $mt['label'], 0, 0, 'C');
		$pdf->SetFont($font, '', 7);
		$pdf->SetTextColor(60);
		$pdf->SetXY($bx, $ty + 3.9);
		$pdf->Cell($colW, 3.5, $mt['labelWhen'], 0, 0, 'C');
		$pdf->SetTextColor(0);
	}
	foreach ($model['matches'] as $key => $mt) {
		if ($mt['label'] === '' || isset($ownHead[$key])) continue;
		$bx = $colX($mt['col']);
		$top = $yGrid + $mt['k'] * $pitch + (isset($dy[$mt['col']][$mt['k']]) ? $dy[$mt['col']][$mt['k']] : 0);
		$pdf->Rect($bx, $top + $g * 0.08, $colW, $g * 0.84, 'F');
		// Libellé en gras, puis son horaire s'il y en a un (« Finale Bronze - 17:45 ») ;
		// police réduite si la ligne ne tient pas dans la colonne
		$when = !empty($mt['labelWhen']) ? ' - ' . $mt['labelWhen'] : '';
		$fs = $fsLabel;
		while (true) {
			$pdf->SetFont($font, 'B', $fs);
			$w1 = $pdf->GetStringWidth($mt['label']);
			$pdf->SetFont($font, '', $fs);
			$w2 = $when !== '' ? $pdf->GetStringWidth($when) : 0;
			if ($w1 + $w2 <= $colW - 1 || $fs <= 3.5) break;
			$fs -= 0.25;
		}
		$pdf->setCellPaddings(0, 0, 0, 0);
		$pdf->SetXY($bx + max(0, ($colW - $w1 - $w2) / 2), $top + $g * 0.08);
		$pdf->SetFont($font, 'B', $fs);
		$pdf->Cell($w1, $g * 0.84, $mt['label'], 0, 0, 'L');
		if ($when !== '') {
			$pdf->SetFont($font, '', $fs);
			$pdf->SetTextColor(60);
			$pdf->Cell($w2, $g * 0.84, $when, 0, 0, 'L');
			$pdf->SetTextColor(0);
		}
		$pdf->setCellPaddings(0.5, 0, 0.5, 0);
	}

	// Traits (sous les cases)
	foreach ($model['links'] as $ln) {
		$a = $model['matches'][$ln['from']];
		$b = $model['matches'][$ln['to']];
		$xa = $colX($a['col']) + $colW;
		$ya = $ln['fromSlot'] === null ? $boxY($a['k'], $a['col']) + $h + $r : $slotY($a['k'], $ln['fromSlot'], $a['col']);
		$xb = $colX($b['col']);
		$yb = $slotY($b['k'], $ln['toSlot'], $b['col']);
		$color = $ln['type'] == 'W' ? array(0, 150, 60) : array(210, 40, 40);
		$pdf->SetLineStyle(array('width' => 0.3, 'color' => $color, 'dash' => 0));
		$pdf->Line($xa, $ya, $xb, $yb);
	}
	$pdf->SetLineStyle(array('width' => 0.15, 'color' => array(0x33, 0x33, 0x33), 'dash' => 0));

	// Cases des matchs et des perdants classés
	$nameHead = $model['team'] ? 'Équipe' : 'Archer';
	foreach ($model['matches'] as $mt) {
		$bx = $colX($mt['col']);
		$by = $boxY($mt['k'], $mt['col']);
		$isRank = ($mt['kind'] === 'rank');
		if ($withHead) {
			$pdf->SetFont($font, 'B', $fsHead);
			$pdf->SetXY($bx, $by);
			if ($isRank) {
				$pdf->SetFillColor(250, 226, 226);
				$pdf->Cell($wT, $h, 'Pos', 1, 0, 'C', 1);
				$pdf->Cell($wP + $wN, $h, $nameHead, 1, 0, 'C', 1);
				$pdf->Cell($wS + $wB, $h, 'Classement', 1, 0, 'C', 1);
			} else {
				$pdf->SetFillColor(240);
				$pdf->Cell($wT, $h, 'Cible', 1, 0, 'C', 1);
				$pdf->Cell($wP, $h, 'Pos', 1, 0, 'C', 1);
				$pdf->Cell($wN, $h, $nameHead, 1, 0, 'C', 1);
				$pdf->Cell($wS, $h, 'Score', 1, 0, 'C', 1);
				$pdf->Cell($wB, $h, 'Barr.', 1, 0, 'C', 1);
			}
		}
		$pdf->SetFillColor(255);
		foreach (array(0, 1) as $s) {
			$sl = $mt['slots'][$s];
			$ry = $by + $h + $s * $r;
			$pdf->SetFont($font, '', $fsName * 0.85);
			$pdf->SetXY($bx, $ry);
			if ($isRank) {
				$pdf->Cell($wT, $r, $sl['pos'], 1, 0, 'C', 1);
				$pdf->Cell($wP + $wN, $r, '', 1, 0, 'L', 1);
				bf_drawName($pdf, $font, $bx + $wT, $ry, $wP + $wN, $r, $sl, $fsName, false);
				$pdf->SetXY($bx + $wT + $wP + $wN, $ry);
				$pdf->SetFont($font, 'B', $fsName);
				$pdf->Cell($wS + $wB, $r, $sl['rank'], 1, 0, 'C', 1);
				continue;
			}
			$pdf->Cell($wT, $r, $sl['target'], 1, 0, 'C', 1);
			$pdf->Cell($wP, $r, $sl['pos'], 1, 0, 'C', 1);

			$nx = $bx + $wT + $wP;
			$pdf->Cell($wN, $r, '', 1, 0, 'L', 1);
			if ($sl['bye']) {
				$pdf->SetFont($font, 'I', $fsName * 0.9);
				$pdf->SetTextColor(110);
				$pdf->SetXY($nx, $ry);
				$pdf->Cell($wN, $r, '-- BYE --', 0, 0, 'C');
				$pdf->SetTextColor(0);
			} else {
				bf_drawName($pdf, $font, $nx, $ry, $wN, $r, $sl, $fsName, $sl['win']);
			}

			$pdf->SetXY($nx + $wN, $ry);
			$pdf->SetFont($font, $sl['win'] ? 'B' : '', $fsName);
			$pdf->Cell($wS, $r, $sl['score'], 1, 0, 'C', 1);
			$pdf->SetFont($font, '', $fsName * 0.8);
			$pdf->Cell($wB, $r, $sl['tb'], 1, 0, 'C', 1);
		}
	}

	// Réglages remis comme avant, pour les pages suivantes (Round Robin…)
	$pdf->SetAutoPageBreak(true, $bm);
	if ($savedPad) $pdf->setCellPaddings($savedPad['L'], $savedPad['T'], $savedPad['R'], $savedPad['B']);
	if (method_exists($pdf, 'SetDefaultColor')) $pdf->SetDefaultColor();
	$pdf->SetLineWidth(0.1);
}
