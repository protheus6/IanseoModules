<?php
/**
 * DragDropTarget — « Placement Auto » : port PHP de « Placement optimal » d'ArcManager
 * (BlasonCapacityService::ProposerPlacementOptimal).
 *
 * Première partie : algorithme PUR (aucune requête SQL), travaille sur de simples tableaux (ap_compute).
 * Seconde partie : lecture du départ via QP_Session (models.php doit être chargé) et écriture du plan.
 *
 * Correspondance ArcManager -> iAnseo :
 *   Participant.Blason / ImageBlason  -> QP_Blason (imgH, imgV, imgNbArcher, physicalCompatKey())
 *   Participant.Structure             -> Countries (EnCountry) = club
 *   Distance (via catégorie + arme)   -> QP_Participant::distance (TournamentDistances, déjà calculée)
 *   Cible Numero + Vague              -> QuTarget + QuLetter
 *   Grille 2x4 par cible              -> règles de colonne (A/C, B/D) + blason pleine largeur
 *   CibleExclusions                   -> volontairement non portées (pas de règle d'exclusion dans DragDropTarget)
 */

/**
 * Colonne physique d'une lettre. Sur une cible à 4 positions, A/C partagent la colonne de gauche
 * et B/D celle de droite (même logique que QP_Cible::makeVagues()). Au-delà de 4 positions,
 * toute la cible est traitée comme un seul groupe.
 */
function ap_column(string $letter, int $ath): string
{
    if ($ath > 4) return 'ALL';
    return in_array($letter, ['A', 'C'], true) ? 'AC' : 'BD';
}

/** Rangée arrière (C/D) d'une cible à 4 positions : même règle que QP_Cible::isBackRowOrder(). */
function ap_is_back_row(string $letter, int $ath): bool
{
    return $ath === 4 && in_array($letter, ['C', 'D'], true);
}

/** Lettre de la même colonne sur l'autre rangée (A<->C, B<->D), '' si non applicable. */
function ap_paired_letter(string $letter, int $ath): string
{
    if ($ath !== 4) return '';
    static $pair = ['A' => 'C', 'B' => 'D', 'C' => 'A', 'D' => 'B'];
    return $pair[$letter] ?? '';
}

/**
 * La place ($target, $letter) est-elle valide pour l'archer $p, vu l'état courant du plan ?
 * (= contraintes dures d'ArcManager : verrou de distance, grille de blason)
 *
 * @param array $state ['seats'=>[t][letter]=>archer, 'dist'=>[t]=>distance, 'strictFace'=>bool]
 *                     strictFace : une cible ne porte qu'un seul type de blason
 */
function ap_can_place(array $p, int $target, string $letter, array $state, int $ath): bool
{
    $seats = $state['seats'][$target] ?? [];
    if (isset($seats[$letter])) return false; // place déjà prise dans le plan

    // Verrou de distance : tous les archers d'une même cible tirent à la même distance
    if ($p['distance'] > 0 && isset($state['dist'][$target]) && $state['dist'][$target] > 0
        && $state['dist'][$target] !== $p['distance']) {
        return false;
    }

    // Fauteuil roulant (mêmes règles que QP_UpdateParticipant::updateParticipant)
    if (ap_is_back_row($letter, $ath)) {
        if ($p['wheelchair']) return false;
        $front = ap_paired_letter($letter, $ath);
        if ($front !== '' && isset($seats[$front]) && $seats[$front]['wheelchair']) return false;
    } elseif ($p['wheelchair'] && $ath === 4 && in_array($letter, ['A', 'B'], true)) {
        $back = ap_paired_letter($letter, $ath);
        if ($back !== '' && isset($seats[$back])) return false;
    }

    // Compatibilité des blasons (équivalent de la grille 2x4 d'ArcManager,
    // même règle que QP_Cible::checkBlasonIncompatibility)
    $col = ap_column($letter, $ath);
    foreach ($seats as $l => $other) {
        if (!empty($state['strictFace']) && $other['faceKey'] !== $p['faceKey']) return false;
        if (ap_column($l, $ath) === $col && $other['faceKey'] !== $p['faceKey']) return false;
        if ($other['faceKey'] !== $p['faceKey'] && ($other['imgV'] >= 4 || $p['imgV'] >= 4)) return false;
    }
    return true;
}

/**
 * Cette place permet-elle de rejoindre un blason physique déjà posé du même type ?
 * (ArcManager : « candidatsPartage » — rejoindre un blason existant évite d'en ouvrir un nouveau.)
 * Ne vaut que pour les blasons prévus pour plusieurs archers (imgNbArcher > 1).
 */
function ap_joins_existing_face(array $p, int $target, string $letter, array $state, int $ath): bool
{
    if ($p['nbArcher'] <= 1) return false;
    $col = ap_column($letter, $ath);
    foreach (($state['seats'][$target] ?? []) as $l => $other) {
        if ($other['faceKey'] !== $p['faceKey']) continue;
        // Blason pleine largeur : partagé par toute la cible ; sinon par la colonne
        if ($p['imgV'] >= 4 || ap_column($l, $ath) === $col) return true;
    }
    return false;
}

function ap_struct_key(string $s): string
{
    return strtoupper(trim($s));
}

/**
 * Normalise les options du placement (liste blanche : ces valeurs viennent du navigateur).
 *   faceMode: 'mixed'     plusieurs blasons possibles sur une cible, s'ils sont compatibles (comportement d'origine)
 *             'identical' une cible ne porte qu'un seul type de blason (deux blasons physiquement identiques,
 *                         comme les trispots classique / poulies, comptent pour un seul type)
 *   catMode : 'mixed'   catégories mélangées (comportement d'origine)
 *             'grouped' catégories regroupées : les archers d'une même catégorie se suivent sur les cibles
 *   order   : 'default' gros blasons puis clubs les plus nombreux (comportement d'origine)
 *             'alpha'   ordre alphabétique (nom, prénom)
 *             'random'  ordre aléatoire (reproductible grâce à 'seed')
 *   clubMode: 'spread'  répartir les clubs sur les cibles (comportement d'origine)
 *             'free'    remplir dans l'ordre, sans contrainte de club
 *             'grouped' regrouper les archers d'un même club sur des cibles qui se suivent
 *   keep    : true = conserver les placements existants, ne placer que les archers sans cible
 *   maxPerTarget : nombre maximum d'archers par cible (0 = toutes les places)
 *   targetFrom / targetTo : plage de cibles utilisables (0 = pas de limite)
 *   seed    : graine du tirage aléatoire (tirée au hasard si absente)
 */
function ap_opts(array $src): array
{
    $cat    = $src['catMode'] ?? 'mixed';
    $order  = $src['order'] ?? 'default';
    $club   = $src['clubMode'] ?? 'spread';
    $face   = $src['faceMode'] ?? 'mixed';
    $keep   = $src['keep'] ?? false;
    $seed   = intval($src['seed'] ?? 0);
    $from   = max(0, intval($src['targetFrom'] ?? 0));
    $to     = max(0, intval($src['targetTo'] ?? 0));
    if ($from > 0 && $to > 0 && $from > $to) [$from, $to] = [$to, $from];
    return [
        'catMode'      => in_array($cat, ['mixed', 'grouped'], true) ? $cat : 'mixed',
        'order'        => in_array($order, ['default', 'alpha', 'random'], true) ? $order : 'default',
        'clubMode'     => in_array($club, ['spread', 'free', 'grouped'], true) ? $club : 'spread',
        'faceMode'     => in_array($face, ['mixed', 'identical'], true) ? $face : 'mixed',
        'keep'         => in_array($keep, [true, 1, '1', 'true', 'yes'], true),
        'maxPerTarget' => max(0, intval($src['maxPerTarget'] ?? 0)),
        'targetFrom'   => $from,
        'targetTo'     => $to,
        'seed'         => $seed > 0 ? $seed : mt_rand(1, 2147483646),
    ];
}

/**
 * Calcule le placement optimal.
 *
 * @param array $archers  Chaque archer :
 *        id, name, sortName, cat, structId, structName, distance(int), wheelchair(bool),
 *        faceKey(string), imgV(int), nbArcher(int), diameter(int), blasonName(string),
 *        curTarget(int), curLetter(string)
 * @param int[]    $targets  Numéros de cibles disponibles, dans l'ordre
 * @param string[] $letters  Lettres disponibles sur chaque cible (A,B,C,D…)
 * @param array    $opts     Voir ap_opts()
 * @return array ['placements'=>[...], 'nonPlaced'=>[...]]
 */
function ap_compute(array $archers, array $targets, array $letters, array $opts = []): array
{
    $ath       = count($letters);
    $opts      = ap_opts($opts);
    $grouped   = $opts['catMode'] === 'grouped';
    $clubMode  = $opts['clubMode'];
    $maxPer    = ($opts['maxPerTarget'] > 0) ? min($opts['maxPerTarget'], $ath) : $ath;
    $allTargets = $targets;
    // Plage de cibles utilisables pour les NOUVEAUX placements
    $targets = array_values(array_filter($allTargets, function ($t) use ($opts) {
        return ($opts['targetFrom'] === 0 || $t >= $opts['targetFrom'])
            && ($opts['targetTo'] === 0 || $t <= $opts['targetTo']);
    }));

    $state      = ['seats' => [], 'dist' => [], 'strictFace' => $opts['faceMode'] === 'identical'];
    $compo      = []; // [target][structure] => nb d'archers déjà placés
    $compoCat   = []; // [target][catégorie] => nb d'archers déjà placés
    $placements = [];
    $nonPlaced  = [];

    // Enregistre un archer à une place dans le plan
    $seat = function (array $p, int $t, string $l) use (&$state, &$compo, &$compoCat) {
        $state['seats'][$t][$l] = $p;
        if (empty($state['dist'][$t]) && $p['distance'] > 0) $state['dist'][$t] = $p['distance'];
        $sk = ap_struct_key($p['structName']);
        if ($sk !== '') $compo[$t][$sk] = ($compo[$t][$sk] ?? 0) + 1;
        $compoCat[$t][$p['cat']] = ($compoCat[$t][$p['cat']] ?? 0) + 1;
    };

    // Conserver les placements existants : les archers déjà sur une place valide y restent, et occupent
    // la place dans le plan (distance, clubs, blasons) ; seuls les autres sont placés.
    if ($opts['keep']) {
        usort($archers, fn($a, $b) => $a['id'] <=> $b['id']);
        $rest = [];
        foreach ($archers as $p) {
            $t = $p['curTarget']; $l = $p['curLetter'];
            if ($t > 0 && in_array($t, $allTargets, true) && in_array($l, $letters, true) && !isset($state['seats'][$t][$l])) {
                $seat($p, $t, $l);
                $placements[] = [
                    'id' => $p['id'], 'name' => $p['name'], 'structName' => $p['structName'], 'cat' => $p['cat'],
                    'blason' => $p['blasonName'], 'distance' => $p['distance'],
                    'target' => $t, 'letter' => $l, 'curTarget' => $t, 'curLetter' => $l, 'changed' => false,
                ];
            } else {
                $rest[] = $p;
            }
        }
        $archers = $rest;
    }

    // Effectif par structure : les plus représentées sont placées en premier (à taille de blason égale)
    // pour que leurs archers soient répartis avant que les cibles ne se remplissent.
    $effectif = [];
    foreach ($archers as $a) {
        $k = ap_struct_key($a['structName']);
        $effectif[$k] = ($effectif[$k] ?? 0) + 1;
    }

    // Rang aléatoire reproductible (même graine + mêmes archers = même tirage)
    $rnd = [];
    if ($opts['order'] === 'random') {
        $ids = array_column($archers, 'id');
        sort($ids);
        mt_srand($opts['seed']);
        shuffle($ids);
        $rnd = array_flip($ids);
    }

    // Ordre de placement. Fauteuils roulants d'abord (leur place de devant bloque celle de derrière,
    // donc ils doivent choisir avant que les autres n'occupent les rangées), puis les blasons pleine largeur
    // (80 / 122 cm : ils occupent toute la cible et ne se mélangent avec aucun autre, donc à placer avant).
    // Ensuite, TRIER PAR BLASON (gros d'abord) regroupe les types de blason en blocs : c'est voulu pour l'ordre
    // par défaut et pour « blasons identiques » ; avec « blasons mixtes » et un ordre alphabétique ou aléatoire,
    // on ne trie PAS par blason, sinon l'ordre choisi ne jouerait qu'à l'intérieur de chaque bloc et on n'obtiendrait
    // jamais de mélange. Puis, selon les options : catégorie (si regroupées), club (si regroupés), puis ordre
    // par défaut / alphabétique / aléatoire.
    $faceSort = ($opts['faceMode'] === 'identical' || $opts['order'] === 'default');
    usort($archers, function ($a, $b) use ($effectif, $grouped, $clubMode, $opts, $rnd, $faceSort) {
        if ($a['wheelchair'] !== $b['wheelchair']) return $a['wheelchair'] ? -1 : 1;
        $fa = $a['imgV'] >= 4; $fb = $b['imgV'] >= 4;
        if ($fa !== $fb) return $fa ? -1 : 1;
        if ($faceSort) {
            if ($a['diameter'] !== $b['diameter']) return $b['diameter'] <=> $a['diameter'];
            if ($a['imgV'] !== $b['imgV']) return $b['imgV'] <=> $a['imgV'];
        }
        if ($grouped) {
            $c = strcmp($a['cat'], $b['cat']);
            if ($c !== 0) return $c;
        }
        $ka = ap_struct_key($a['structName']);
        $kb = ap_struct_key($b['structName']);
        if ($clubMode === 'grouped') {
            $c = strcmp($ka, $kb);
            if ($c !== 0) return $c;
        }
        if ($opts['order'] === 'alpha') {
            $c = strcmp($a['sortName'], $b['sortName']);
            if ($c !== 0) return $c;
        } elseif ($opts['order'] === 'random') {
            if ($rnd[$a['id']] !== $rnd[$b['id']]) return $rnd[$a['id']] <=> $rnd[$b['id']];
        } else {
            $ea = $ka === '' ? 0 : $effectif[$ka];
            $eb = $kb === '' ? 0 : $effectif[$kb];
            if ($ea !== $eb) return $eb <=> $ea;
            $c = strcmp($ka, $kb);
            if ($c !== 0) return $c;
        }
        return $a['id'] <=> $b['id'];
    });

    foreach ($archers as $p) {
        $cands = [];      // nouvelle face / place valide
        $candsJoin = [];  // place sous une face déjà posée du même type
        foreach ($targets as $t) {
            if (count($state['seats'][$t] ?? []) >= $maxPer) continue; // cible « complète » selon la limite choisie
            foreach ($letters as $l) {
                if (!ap_can_place($p, $t, $l, $state, $ath)) continue;
                if (ap_joins_existing_face($p, $t, $l, $state, $ath)) $candsJoin[] = [$t, $l];
                else $cands[] = [$t, $l];
            }
        }
        // Priorité au regroupement sur un blason déjà posé
        if ($candsJoin) $cands = $candsJoin;

        if (!$cands) {
            $nonPlaced[] = [
                'id' => $p['id'], 'name' => $p['name'], 'blason' => $p['blasonName'],
                'curTarget' => $p['curTarget'], 'curLetter' => $p['curLetter'],
                'loseSeat' => false,
            ];
            continue;
        }

        // Choix de la place parmi les candidats : on minimise, dans l'ordre,
        //  - (catégories regroupées) 0 si la cible contient déjà cette catégorie, sinon 1 ;
        //  - (clubs regroupés)       0 si la cible contient déjà ce club, sinon 1 ;
        //  - (clubs répartis)        le nombre d'archers du MÊME club déjà sur la cible.
        // Les archers étant triés par catégorie / club, le regroupement vient du remplissage dans l'ordre :
        // on complète la cible de la catégorie / du club avant de passer à la suivante, sans laisser de
        // place vide ; une cible peut donc porter deux catégories ou deux clubs à la jonction.
        // À égalité (ou sans critère) : ordre naturel des cibles / lettres, le premier candidat gagne.
        $sk = ap_struct_key($p['structName']);
        $best = null; $bestScore = null;
        foreach ($cands as $c) {
            $score = [];
            if ($grouped) {
                $score[] = ($compoCat[$c[0]][$p['cat']] ?? 0) > 0 ? 0 : 1;
            }
            $sameClub = ($sk === '') ? 0 : ($compo[$c[0]][$sk] ?? 0);
            if ($clubMode === 'spread') {
                $score[] = $sameClub;
            } elseif ($clubMode === 'grouped') {
                $score[] = $sameClub > 0 ? 0 : 1;
            }
            if ($bestScore === null || $score < $bestScore) { $best = $c; $bestScore = $score; }
        }
        [$t, $l] = $best;

        $seat($p, $t, $l);

        $placements[] = [
            'id' => $p['id'], 'name' => $p['name'], 'structName' => $p['structName'],
            'cat' => $p['cat'],
            'blason' => $p['blasonName'], 'distance' => $p['distance'],
            'target' => $t, 'letter' => $l,
            'curTarget' => $p['curTarget'], 'curLetter' => $p['curLetter'],
            'changed' => ($p['curTarget'] !== $t || $p['curLetter'] !== $l),
        ];
    }

    // Un archer écarté qui occupe aujourd'hui une place la perd si le plan la donne à un autre
    $taken = [];
    foreach ($placements as $pl) $taken[$pl['target'] . '-' . $pl['letter']] = true;
    foreach ($nonPlaced as &$np) {
        $np['loseSeat'] = $np['curTarget'] > 0 && isset($taken[$np['curTarget'] . '-' . $np['curLetter']]);
    }
    unset($np);

    usort($placements, fn($a, $b) => [$a['target'], $a['letter']] <=> [$b['target'], $b['letter']]);
    return ['placements' => $placements, 'nonPlaced' => $nonPlaced];
}

// ===============================================================
//  Couche iAnseo : lecture du départ et écriture du plan
// ===============================================================

/** Lettres des positions d'une cible, selon le nombre d'archers par cible du départ. */
function ap_letters(int $ath): array
{
    return array_slice(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'], 0, max(0, $ath));
}

/** Charge le départ sous la forme attendue par ap_compute(). */
function ap_load(int $tourId, int $sessId): array
{
    $session = new QP_Session($tourId, $sessId);
    $letters = ap_letters($session->ath);
    $targets = ($session->targets > 0)
        ? range($session->firstTarget, $session->firstTarget + $session->targets - 1)
        : [];

    $archers = [];
    $skipped = [];
    foreach ($session->participants as $p) {
        /** @var QP_Participant $p */
        if ($p->blason === null) {
            $skipped[] = $p->getNomCourt();
            continue;
        }
        $b = $p->blason;
        $archers[] = [
            'id'         => $p->id,
            'name'       => $p->prenom . ' ' . $p->nom,
            'sortName'   => mb_strtoupper($p->nom . ' ' . $p->prenom),
            'cat'        => $p->getCategory(),
            'structId'   => $p->structId,
            'structName' => $p->structName,
            'distance'   => intval($p->distance),
            'wheelchair' => (bool)$p->wheelchair,
            // Deux blasons physiquement identiques (ex. trispot CL / CO) partagent la même clé
            'faceKey'    => $b->physicalCompatKey(),
            'imgV'       => intval($b->imgV),
            'nbArcher'   => intval($b->imgNbArcher),
            'diameter'   => intval($b->diameter),
            'blasonName' => $b->displayName(),
            'curTarget'  => intval($p->target),
            'curLetter'  => $p->target > 0 ? $p->letter : '',
        ];
    }
    return ['archers' => $archers, 'targets' => $targets, 'letters' => $letters, 'skipped' => $skipped];
}

/** Calcule le plan d'un départ (lecture seule). */
function ap_propose(int $tourId, int $sessId, array $optsSrc = []): array
{
    $d = ap_load($tourId, $sessId);
    if (!$d['targets'] || !$d['letters']) {
        return ['ok' => false, 'msg' => get_text('AutoPlacementNoSetup', 'DragDropTarget')];
    }
    $opts = ap_opts($optsSrc);
    $r = ap_compute($d['archers'], $d['targets'], $d['letters'], $opts);
    $changes = count(array_filter($r['placements'], fn($p) => $p['changed']));
    return [
        'ok'         => true,
        'placements' => $r['placements'],
        'nonPlaced'  => $r['nonPlaced'],
        'skipped'    => $d['skipped'],
        'changes'    => $changes,
        'opts'       => $opts, // dont la graine réellement utilisée : à renvoyer telle quelle pour appliquer le même tirage
    ];
}

/**
 * Recalcule le plan côté serveur puis écrit les changements choisis ($ids = ids des archers à déplacer ;
 * null = tous). On ne fait pas confiance au navigateur pour les places, seulement pour le choix des archers.
 *
 * Une sélection partielle peut être incohérente : si une place visée est occupée par un archer qui ne
 * bouge pas, le déplacement est écarté (et ceux qui en dépendent, en cascade) et signalé dans 'skipped'.
 * Une place ne porte qu'un archer : on libère d'abord TOUS les archers concernés, puis on réaffecte
 * (les déplacements forment des chaînes A -> place de B -> place de C...).
 */
function ap_apply(int $tourId, int $sessId, ?array $ids = null, array $optsSrc = []): array
{
    $plan = ap_propose($tourId, $sessId, $optsSrc);
    if (!$plan['ok']) return $plan;

    $changes = [];
    foreach ($plan['placements'] as $p) {
        if ($p['changed']) $changes[$p['id']] = $p;
    }
    $sel = [];
    foreach (($ids === null ? array_keys($changes) : $ids) as $id) {
        if (isset($changes[intval($id)])) $sel[intval($id)] = true;
    }

    // Qui occupe quelle place aujourd'hui (archers du départ, placés ou non par le plan)
    $occ = [];
    $nonPlacedIds = [];
    foreach ($plan['placements'] as $p) {
        if ($p['curTarget'] > 0) $occ[$p['curTarget'] . '-' . $p['curLetter']] = $p['id'];
    }
    foreach ($plan['nonPlaced'] as $np) {
        $nonPlacedIds[$np['id']] = true;
        if ($np['curTarget'] > 0) $occ[$np['curTarget'] . '-' . $np['curLetter']] = $np['id'];
    }

    // Écarter les déplacements dont la place visée est tenue par un archer qui reste (cascade)
    $skipped = [];
    do {
        $dropped = false;
        foreach (array_keys($sel) as $id) {
            $c = $changes[$id];
            $o = $occ[$c['target'] . '-' . $c['letter']] ?? null;
            if ($o !== null && $o !== $id && !isset($sel[$o]) && !isset($nonPlacedIds[$o])) {
                unset($sel[$id]);
                $skipped[] = $c['name'];
                $dropped = true;
            }
        }
    } while ($dropped);

    // Libérer : les archers déplacés + ceux, écartés du plan, dont la place est donnée à un autre
    $release = array_keys($sel);
    foreach (array_keys($sel) as $id) {
        $o = $occ[$changes[$id]['target'] . '-' . $changes[$id]['letter']] ?? null;
        if ($o !== null && isset($nonPlacedIds[$o])) $release[] = $o;
    }

    $sess = intval($sessId);
    $tId  = intval($tourId);
    foreach (array_unique($release) as $id) {
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTarget = 0, Q.QuLetter = '', Q.QuTargetNo = ''
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuId = " . intval($id));
    }
    foreach (array_keys($sel) as $id) {
        $c   = $changes[$id];
        $tno = $sess . str_pad((string)$c['target'], 3, '0', STR_PAD_LEFT) . $c['letter'];
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTarget = " . intval($c['target']) . ",
                        Q.QuLetter = " . StrSafe_DB($c['letter']) . ",
                        Q.QuTargetNo = " . StrSafe_DB($tno) . "
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuId = " . intval($id));
    }

    return ['ok' => true, 'moved' => count($sel), 'skipped' => $skipped];
}
