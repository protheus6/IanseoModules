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

/** « Match pour la 5ème place » ou « Match de la 9ème place à la 16ème place ». */
function bf_placeLabel($from, $to) {
	if ($to <= $from + 1) return 'Match pour la ' . bf_ord($from) . ' place';
	return 'Match de la ' . bf_ord($from) . ' place à la ' . bf_ord($to) . ' place';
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
	$entrants = array(); // participants réels du premier tour (sans les BYE)
	if (!empty($M[$top])) {
		$topBit = $bitF($top);
		foreach ($M[$top] as $m => $it) {
			if (bf_phase($m) != $topBit) continue;
			for ($s = 0; $s < 2; $s++) {
				$id = bf_slotId($it, $s, $team);
				$pos = bf_val($it, $s, 'position');
				if ($id !== '') $entrants[$id] = true;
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
				'group' => ($m < 2 ? 'G' : ($m < 4 ? 'B' : bf_phase($m))), 'win' => $win, 'st' => $st, 'slots' => $slots, 'label' => '');
		}
	}

	// Perdants sans match suivant (pas de sous-épreuve, pas de petite finale) : affichés avec
	// leur classement dans la colonne suivante, à la ligne de leur place, là où serait la
	// sous-épreuve. Classement : celui calculé par ianseo, sinon la place du tour perdu.
	$finRank = array();
	foreach (array_unique(array_merge(array($top), array_keys($M))) as $c) {
		if (empty($M[$c])) continue;
		foreach ($M[$c] as $it) {
			for ($s = 0; $s < 2; $s++) {
				$id = bf_slotId($it, $s, $team);
				$fr = intval(bf_val($it, $s, 'finRank'));
				if ($id !== '' && $fr > 0 && !isset($finRank[$id])) $finRank[$id] = $fr;
			}
		}
	}
	$rankBoxes = array();
	$rankLinks = array();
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
		if ($lst == 'B') continue; // pas de perdant (BYE) : ni nom ni trait
		if ($lst == 'P') {
			$sl = $mt['slots'][$ls];
			$sl['target'] = '';
			$sl['score'] = '';
			$sl['tb'] = '';
			$sl['win'] = false;
			$sl['rank'] = bf_ord(isset($finRank[$sl['id']]) ? $finRank[$sl['id']] : $placeOf($c) + ($P == 2 ? 2 : $P));
			$rankBoxes[$bk]['slots'][$s] = $sl;
		}
		$rankLinks[] = array('type' => 'L', 'from' => $key, 'fromSlot' => $ls, 'to' => $bk, 'toSlot' => $s);
	}
	foreach ($rankBoxes as $bk => $box) {
		if ($box['st'][0] == 'B' && $box['st'][1] == 'B') continue; // que des BYE
		$matches[$bk] = $box;
		$used[$box['col']][$box['k']] = true;
		$maxK = max($maxK, $box['k']);
	}

	// Libellés : un par groupe de matchs consécutifs d'une même épreuve et d'une même phase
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
			} else {
				$groups[] = array('first' => $key, 'n' => 1);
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
				$label = $rootR == 1 ? 'Finale Bronze' : bf_placeLabel($rootR + 2, $rootR + 3);
			} else {
				$from = $placeOf($c) + ($mt['m'] - bf_base($mt['m']));
				$label = bf_placeLabel($from, $from + 2 * $g['n'] - 1);
			}
			$matches[$g['first']]['label'] = $label;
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

	// Dernière place : nombre réel de participants (ex. 28 dans un tableau de 32),
	// sinon nombre de qualifiés de l'épreuve, sinon taille du tableau
	$nReal = count($entrants);
	if (!$nReal && isset($evs[$top]->EvNumQualified)) $nReal = intval($evs[$top]->EvNumQualified);
	$placeTo = $rootR + 2 * $rootBit - 1;
	if ($nReal > 0) {
		$lastReal = max(1, intval($evs[$top]->EvWinnerFinalRank)) + $nReal - 1;
		if ($lastReal >= $rootR) $placeTo = min($placeTo, $lastReal);
	}

	$colTitles = array();
	for ($col = 1; $col <= $nCols; $col++) {
		if ($col == $nCols) {
			$colTitles[$col] = $rootR == 1 ? 'Finale Or' : bf_placeLabel($rootR, $rootR + 1);
		} else {
			$P = $rootBit >> ($col - 1);
			$colTitles[$col] = bf_phaseName(namePhase(intval($ev->EvFinalFirstPhase), $P));
		}
	}

	return array(
		'root' => $root,
		'title' => $title,
		'subtitle' => (count($rowOff) > 1 ? 'Tableau complet' : 'Tableau')
			. ($nCols > 1 ? ' (1er tour : ' . $colTitles[1] . ')' : '')
			. ' - places ' . $rootR . ' à ' . $placeTo,
		'team' => $team,
		'nCols' => $nCols,
		'nMatches' => $maxK + 1,
		'colTitles' => $colTitles,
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
	$pdf->SetFont($font, '', 8);
	$pdf->SetXY($x0, $y + 5.5);
	$pdf->Cell(($x1 - $x0) * 0.62, 4, $model['subtitle'], 0, 0, 'L');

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
	$yHead = $y + 11;
	$yGrid = $yHead + 5;
	$yEnd = $H - $bm - 1;
	$nM = max(1, $model['nMatches']);
	$pitch = min(18, ($yEnd - $yGrid) / $nM);
	$withHead = ($pitch >= 8.5);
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
	$boxY = function ($k) use ($yGrid, $pitch, $g) {
		return $yGrid + $k * $pitch + $g;
	};
	$slotY = function ($k, $s) use ($boxY, $h, $r) {
		return $boxY($k) + $h + $r * ($s + 0.5);
	};

	// Titres de colonnes
	$pdf->SetFont($font, 'B', 8.5);
	for ($col = 1; $col <= $n; $col++) {
		$pdf->SetXY($colX($col), $yHead);
		$pdf->Cell($colW, 4.5, $model['colTitles'][$col], 0, 0, 'C');
	}

	// Bandeaux des sous-épreuves
	$pdf->SetFillColor(225);
	foreach ($model['matches'] as $mt) {
		if ($mt['label'] === '') continue;
		$bx = $colX($mt['col']);
		$top = $yGrid + $mt['k'] * $pitch;
		$pdf->Rect($bx, $top + $g * 0.08, $colW, $g * 0.84, 'F');
		$pdf->SetFont($font, 'B', $fsLabel);
		$pdf->SetXY($bx, $top + $g * 0.08);
		$pdf->Cell($colW, $g * 0.84, $mt['label'], 0, 0, 'C');
	}

	// Traits (sous les cases)
	foreach ($model['links'] as $ln) {
		$a = $model['matches'][$ln['from']];
		$b = $model['matches'][$ln['to']];
		$xa = $colX($a['col']) + $colW;
		$ya = $ln['fromSlot'] === null ? $boxY($a['k']) + $h + $r : $slotY($a['k'], $ln['fromSlot']);
		$xb = $colX($b['col']);
		$yb = $slotY($b['k'], $ln['toSlot']);
		$color = $ln['type'] == 'W' ? array(0, 150, 60) : array(210, 40, 40);
		$pdf->SetLineStyle(array('width' => 0.3, 'color' => $color, 'dash' => 0));
		$pdf->Line($xa, $ya, $xb, $yb);
	}
	$pdf->SetLineStyle(array('width' => 0.15, 'color' => array(0x33, 0x33, 0x33), 'dash' => 0));

	// Cases des matchs et des perdants classés
	$nameHead = $model['team'] ? 'Équipe' : 'Archer';
	foreach ($model['matches'] as $mt) {
		$bx = $colX($mt['col']);
		$by = $boxY($mt['k']);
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
