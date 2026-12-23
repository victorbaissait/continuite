<?php
// api/genres.php — Théâtre, campagne de pub, jeu vidéo : chaque texte est lu selon ses usages, puis relu en script
// Théâtre : actes (saisons) et scènes (épisodes) ; pub : campagnes et spots ; jeu : chapitres et lieux

const THEATRE_ENTRE = "entre|entrent|arrive|arrivent|para[iî]t|paraissent|appara[iî]t|revient|reviennent|rentre|rentrent|surgit|se pr[ée]sente";
const THEATRE_SORT = "sort(?!\\s+(?:une?|des|du|les?|la|l'|sa|son|ses|leurs?|quelques?|\\d+)\\s*(?!premi|derni)\\p{L})|sortent(?!\\s+(?:une?|des|leurs?)\\s)|part|partent|s'en va|s'en vont|s'[ée]loigne|s'[ée]loignent|dispara[iî]t|disparaissent|quitte la sc[èe]ne|quittent la sc[èe]ne";
const PUB_DEBIT = 2.5;       // mots par seconde, pour une voix off posée
const PUB_MENTION = 4;       // mots par seconde qu'on lit à l'écran
const JEU_MINUTES_LIEU = 3;  // temps de jeu de base d'un lieu
const JEU_MINUTES_ENIGME = 4;

function estTheatre(): bool { return defined('PROJET_TYPE') && PROJET_TYPE === 'theatre'; }
function estPub(): bool { return defined('PROJET_TYPE') && PROJET_TYPE === 'pub'; }
function estJeu(): bool { return defined('PROJET_TYPE') && PROJET_TYPE === 'jeu'; }
function genreTexte(): bool { return estTheatre() || estPub() || estJeu(); }

function motsGenre(string $t): int {
    return preg_match_all("/[\p{L}\p{N}][\p{L}\p{N}'’-]*/u", $t);
}

function lignesPropres(string $texte): array {
    return explode("\n", sansCote(typoSimple(str_replace("\r", '', $texte))));
}

// « DÉCOR : un salon », « SLOGAN : le goût du vrai », « INDICE : sous le tapis » : ce qui précède « : » n'est pas toujours quelqu'un
const LIBELLES_ECRAN = 'titre|sous-titre|texte|super|carton|incrustation|slogan|signature|baseline|accroche';
const LIBELLES = '/^(?:(?:' . LIBELLES_ECRAN . '|(?:tr[èe]s )?gros plan|plan|vue|(?:contre-?)?plong[ée]e|(?:contre-?)?champ|cadrage|cadre|d[ée]cors?|description|actions?|ambiance|fin|fondu|coupe|g[ée]n[ée]rique|lieux?|moment|notes?|insert'
    . '|d[ée]tails?|zoom|travelling|panoramique|ext|int|jour|nuit|dessins?|couleurs?|lumi[èe]res?|noir|silence|rideau|entracte|musique|sons?|bruits?|bruitages?|jingle|chanson|costumes?|accessoires?|personnages'
    . '|distribution|[ée]poque|dur[ée]e|r[ée]f[ée]rences?|transition|sc[èe]ne|s[ée]quence|case|pleine page|double page|logo|packshot|produit|format|cible|indices?|qu[êe]tes?|missions?|objectifs?|r[ée]compenses?'
    . '|interactions?|conditions?|cin[ée]matique|examiner|regarder|observer|parler|prendre|ramasser|ouvrir|fermer|pousser|tirer|fouiller|lire)'
    . '(?:\s+(?:\d|de\b|du\b|des\b|d\'|à\b|au\b|aux\b|sur\b|sous\b|en\b|dans\b|large|moyen|rapproch|serr[ée]|am[ée]ricain|g[ée]n[ée]ral|principal|secondaire|final|muette?).*)?'
    . '|(?:page|planche|strip|bande|partie|chapitre|[ée]pisode|saison|acte|tableau|salle|niveau|[ée]tape|choix|option|[ée]nigme|phase|semaine|version)\s*\d.*)$/iu';
// « FIN », « À DROITE », « LE ROI EST MORT » : des indications, pas des noms
const PAS_UN_NOM = '/^(?:FONDU|COUPE|G[ÉE]N[ÉE]RIQUE|FIN|DE|DU|DES|AUX?|EN|À|DANS|PAR|SUR|SOUS|AVEC|PUIS|VERS|APR[ÈE]S|AVANT|PENDANT|OK|HTTPS?|WWW)\b'
    . '|\b(?:EST|SONT|[ÉE]TAIT|ENTRE|ENTRENT|SORT|SORTENT|VIENT|VIENNENT|VA|VONT|FAIT|FONT|ARRIVE|ARRIVENT|OUVRE|FERME|TOMBE|TOMBENT|REGARDE|REGARDENT|ALLUME|ÉTEINT|BAISSE)\b/u';

// … sauf si une fiche porte ce nom, ou s'il est gardé dans Config → Noms détectés. Dans un scénario, vaut aussi pour « TEXTE : Trois ans plus tard »
function estLibelle(string $nom): bool {
    if (ancienneLecture() || !preg_match(LIBELLES, trim($nom))) return false;
    $n = normaliserNomPersoPourMatch($nom);
    return !isset(nomsDesFiches()[$n]) && (reglesNoms()[$n]['regle'] ?? '') !== 'garder';
}

// Une ligne sans minuscule qui ressemble à un nom de personnage
function estNomGenre(string $nom): bool {
    $nom = trim($nom);
    return $nom !== '' && mb_strlen($nom) <= 30 && mb_strtoupper($nom, 'UTF-8') === $nom && preg_match('/\p{Lu}{2}/u', $nom) && !estFauxPersonnage($nom) && !estLibelle($nom);
}

// Devant « : » ou « . — », le doute est mince : « LE COMTE DE LA TOUR » est quelqu'un, alors que seul sur sa ligne ce pourrait être une didascalie
function estNomDevant(string $nom): bool {
    $nom = trim($nom);
    if (ancienneLecture()) return estNomGenre($nom);
    $n = normaliserNomPersoPourMatch($nom);
    // « LA VIEILLE », rattachée à Marie dans Config, parle toujours
    if ($regle = reglesNoms()[$n]['regle'] ?? '') return $regle !== 'ignorer';
    if (isset(nomsDesFiches()[$n]) || nomsReunis($nom)) return true;
    // Dans un jeu, « A : sauter » est une touche
    return preg_match('/^\p{Lu}[\p{Lu}\d\s.\'’&\/-]*$/u', $nom) && (!estJeu() || mb_strlen($nom) > 1) && count(preg_split('/\s+/u', $nom)) <= 6 && !estLibelle($nom) && !preg_match(PAS_UN_NOM, $nom);
}

// « FEMME 1 (off) : Bonjour. » dans une BD, un spot ou un jeu : [le nom, la parenthèse, la réplique], ou null si personne n'y parle.
// Un nom s'y écrit en capitales, ou comme sur sa fiche (« Paul : Bonjour. ») ; $autres dit lesquels le genre accepte en plus
function nomDevant(string $l, ?callable $autres = null): ?array {
    if (!preg_match('/^([\p{L}\d][^:()]{0,39}?)\s*(?:\(([^()]{0,60})\)\s*)?:(?!\d|\/\/)\s*(.+)$/u', $l, $m)) return null;
    return estNomDevant($m[1]) || ($autres && $autres($m[1])) ? [trim($m[1]), trim($m[2]), trim($m[3])] : null;
}

// « Garde 1 », « Le garde 2 »
function estNomNumerote(string $nom): bool {
    return preg_match('/^(?:(?:Le|La|Un|Une) |L\')?\p{L}+ \d{1,2}$/u', $nom) && preg_match('/^\p{Lu}/u', $nom) && !estLibelle($nom);
}

// ─── Théâtre ─────────────────────────────────────────────────────────────────

// Ce qui suit un nom en minuscules : « , à part. — Bonjour. », « (bas) : Bonjour. ». Derrière un point seul (« Paul. Il entre. »), c'est une didascalie
const THEATRE_NOM = "(?:(?:MM?|Mme|Mmes|Mlle|Dr|Pr|Me)\\.?\\s+)?\\p{Lu}[\\p{L}\\d\\s'&\\/-]{0,38}?";
const THEATRE_DEVANT = '/^(' . THEATRE_NOM . ')(?:\s*,\s*([^.:—]{1,60})|\s*\(([^()]{1,120})\))?\s*(?:\.\s*[—–-]|:|—|–)\s*(.+)$/u';

// « PERSONNAGES », puis « PAUL : un jeune homme » : le premier paragraphe dessous décrit, personne n'y parle. Même motif dans ecriture.js
const THEATRE_LISTE = '/^(?:les\s+)?(?:personnages|distribution|r[ôo]les)\s*[:.]?$/iu';

/**
 * Les noms d'une pièce tapée en minuscules : « Paul. — Bonjour. », « Le garde : Halte ! », ou « Paul » seul au-dessus de sa réplique.
 * Seulement si c'est l'usage du texte : dans une pièce aux noms en capitales ($capitales : combien de répliques), « Paul : un jeune homme » décrit quelqu'un.
 * $cites : les noms de la liste des personnages.
 */
function nomsTheatreMinuscules(array $lignes, int $capitales, array $cites): array {
    $propre = '/^(?:\p{Lu}[\p{L}\'-]*\.?|\d{1,2}|de|du|des|et)(?:\s+(?:\p{Lu}[\p{L}\'-]*|\d{1,2}|de|du|des|et|&))*$/u';
    $fois = $surs = $seuls = [];
    foreach ($lignes as $i => $l) {
        if ($l === '' || preg_match('/^(?:acte|sc[èe]ne|tableau)\b/iu', $l)) continue;
        if (preg_match(THEATRE_DEVANT, $l, $m)) {
            $fois[$nom = trim($m[1])] = ($fois[$nom] ?? 0) + 1;
            if (preg_match('/^.{' . mb_strlen($m[1]) . '}[^—–:]*\.\s*[—–-]/u', $l)) $surs[$nom] = true;
        } elseif (($lignes[$i - 1] ?? '') === '' && ($lignes[$i + 1] ?? '') !== '' && preg_match('/^(' . THEATRE_NOM . ')(?:\s*\([^()]*\))?\s*[.:]?$/u', $l, $m)) {
            $seuls[$nom = trim($m[1])] = ($seuls[$nom] ?? 0) + 1;
        }
    }
    $noms = [];
    $total = 0;
    foreach ($fois + $seuls as $nom => $_) {
        $nom = (string)$nom;
        if (!preg_match('/\p{Ll}/u', $nom) || estLibelle($nom) || nomIgnore($nom)) continue;
        $n = ($fois[$nom] ?? 0) + ($seuls[$nom] ?? 0);
        $cle = normaliserNomPersoPourMatch($nom);
        // Sans fiche, il faut que le nom revienne, ou qu'il soit devant « . — » : « Il sort. — Silence. » n'en est pas un
        $connu = isset($cites[$nom]) || isset(nomsDesFiches()[$cle]) || isset(reglesNoms()[$cle]) || nomsReunis($nom);
        if (!$connu) {
            if (count(preg_split('/\s+/u', $nom)) > 5 || preg_match(PAS_UN_NOM, mb_strtoupper($nom, 'UTF-8')) || preg_match('/^(?:ils?|elles?|on|je|tu|nous|vous|ici|là|alors|et|mais|un temps)\s/iu', "$nom ")
                && !preg_match('/^(?:elles?|ils?)$/iu', $nom)) continue;
            if ($n < 2 && !(isset($surs[$nom]) && preg_match($propre, $nom))) continue;
            // « Toinette range la table : tout tombe. » : une didascalie qui commence par un nom
            for ($mots = explode(' ', $nom), $k = 1; $k < count($mots); $k++) {
                $tete = implode(' ', array_slice($mots, 0, $k));
                if ((isset($fois[$tete]) || isset($seuls[$tete])) && preg_match('/^(?!(?:de|du|des|et|le|la|les)$)\p{Ll}/u', $mots[$k])) continue 2;
            }
        }
        $noms[$nom] = true;
        $total += $n;
    }
    return $total > $capitales ? $noms : [];
}

// Une scène en événements, dans l'ordre : qui parle, qui entre, qui sort, et les didascalies
function lireTheatre(string $texte): array {
    $ev = [];
    $courant = null;
    // Une réplique va jusqu'à la ligne vide ou au nom suivant : douze vers font une seule tirade
    $tirade = '';
    // Les noms sous lesquels, ou derrière lesquels, quelqu'un parle dans ce texte ; $nouveau : la lecture vient d'en trouver un de plus
    $connus = [];
    $nouveau = false;
    $finir = function () use (&$ev, &$courant, &$tirade, &$connus, &$nouveau) {
        if ($courant !== null && $tirade !== '') {
            if (!isset($connus[$courant])) $connus[$courant] = $nouveau = true;
            theatreReplique($ev, $courant, $tirade);
        }
        $tirade = '';
    };
    $ancienne = ancienneLecture();
    // « PAUL, MARIE, GARDE 1. »
    $liste = fn(string $l): bool => preg_match($ancienne ? '/^[\p{Lu}\s,\'’.-]+$/u' : '/^\p{Lu}[\p{Lu}\d\s,\'.-]+$/u', $l) && str_contains($l, ',');
    // « NOIR », « RIDEAU. »
    $indication = fn(string $l): bool => preg_match('/^[^\p{Ll}!?]+$/u', $l) && estLibelle(rtrim($l, '. '));
    // « JULIETTE. — Texte », « JULIETTE, à part. Texte », « JULIETTE (souriant) : Texte », « M. JOURDAIN. — Texte »
    $minuscules = $decrit = [];
    $devant = function (string $l) use ($ancienne, $liste, &$minuscules): ?array {
        // « LÉA, M. JOURDAIN. » est une liste : personne n'y dit « JOURDAIN »
        if (!$ancienne && $liste($l)) return null;
        if ($minuscules && preg_match(THEATRE_DEVANT, $l, $m, PREG_UNMATCHED_AS_NULL) && isset($minuscules[trim($m[1])])) return $m;
        $noms = $ancienne ? '\p{Lu}[\p{Lu}\d\s\'’-]{1,28}?' : '\p{Lu}[\p{Lu}\d\s\'’&\/-]{0,38}?';
        if (!preg_match('/^(' . TITRES_NOM . $noms . ')(?:\s*,\s*([^.:—]{1,60})|\s*\(([^()]{1,120})\))?\s*(?:\.\s*[—–-]?|:|—|–)\s*(.+)$/u', $l, $m, PREG_UNMATCHED_AS_NULL)) return null;
        // « LE COMTE DE LA TOUR. — » est sûr ; derrière un point seul, « RIDEAU. », « LA NUIT TOMBE. » le sont moins
        return (preg_match('/^\.\s*+[^—–-]/u', substr($l, strlen($m[1]))) ? estNomGenre($m[1]) : estNomDevant($m[1])) ? $m : null;
    };
    // Le nom seul sur sa ligne, la réplique dessous (« ROMÉO. » aussi, s'il ouvre la réplique) ; $sur : une réplique suit, « LE ROI DE FRANCE » parle
    $seul = function (string $l, bool $ouvre, bool $sur = false) use (&$connus, &$minuscules, $ancienne): ?string {
        $nom = trim(preg_replace($ouvre && !$ancienne ? ['/\s*(?:\.\s*[—–-]?|:|—|–)$/u', '/\s*\(.*\)$/u'] : '/\s*\(.*\)$/u', '', $l));
        if (!$ancienne && preg_match('/\p{Ll}/u', $nom)) return $ouvre && isset($minuscules[$nom]) ? $nom : null;
        return (estNomGenre($nom) || isset($connus[$nom]) || ($sur && estNomDevant($nom))) && !preg_match('/[.!?]$/u', $nom) ? $nom : null;
    };
    // La liste des présents vient sous le titre de la scène, ou tout en haut quand l'import a retiré le titre ($apresTitre)
    $lignes = array_map(fn($ligne) => trim(preg_replace('/^#{1,6}\s+/u', '', $ligne)), lignesPropres($texte));
    if (!$ancienne) {
        // 1 : le titre de la liste est passé, 2 : on est dedans
        $etape = 0;
        $cites = [];
        foreach ($lignes as $i => $l) {
            if ($etape && $l !== '') {
                $decrit[$i] = $etape = 2;
                if (preg_match('/^(' . THEATRE_NOM . ')\s*(?:[,:(—–-].*)?$/u', $l, $m)) $cites[trim($m[1])] = true;
            } elseif ($etape === 2) $etape = 0;
            elseif (!$etape && ($lignes[$i - 1] ?? '') === '' && preg_match(THEATRE_LISTE, $l)) $etape = $decrit[$i] = 1;
        }
        $lisible = array_map(fn($l, $i) => isset($decrit[$i]) ? '' : $l, $lignes, array_keys($lignes));
        $tete = [];
        foreach ($lisible as $i => $l) if ($m = $devant($l)) $connus[trim($m[1])] = $tete[$i] = true;
        // De bas en haut : quelqu'un parle-t-il sous cette ligne ? « NON », s'il n'a rien dessous, n'est pas un nom, c'est ce qui se dit ; de même
        // au milieu d'une tirade, si la pièce écrit « PAUL. — ». Deux fois : un nom reconnu en haut de la scène l'est aussi en bas
        foreach ([1, 2] as $_) {
            $dit = false;
            $capitales = count($tete);
            for ($i = count($lignes) - 1; $i >= 0; $i--) {
                $l = $lisible[$i];
                if (preg_match('/^\(.*\)\.?$/u', $l)) continue;
                if ($l === '' || isset($tete[$i]) || $indication($l)) { $dit = false; continue; }
                $apresVide = ($lisible[$i - 1] ?? '') === '';
                $sur = $apresVide && preg_match('/\p{Ll}/u', $lisible[$i + 1] ?? '');
                if ($dit && ($apresVide || !$tete) && ($nom = $seul($l, true, (bool)$sur)) !== null) { $connus[$nom] = ($connus[$nom] ?? false) || $apresVide; $capitales++; }
                $dit = !$dit || $seul($l, false) === null;
            }
        }
        // Dans une pièce aux noms en minuscules, « JAMAIS » au milieu d'une tirade est crié
        if ($minuscules = nomsTheatreMinuscules($lisible, $capitales, $cites)) $connus = array_filter($connus);
    }
    $liste2 = fn(string $l): bool => $minuscules && str_contains($l, ',') && !array_diff(array_map('trim', explode(',', rtrim($l, '. '))), array_map('strval', array_keys($minuscules)));
    // Deux fois si besoin : « LE VOISIN », qui a ouvert une réplique plus bas, en ouvre aussi une au milieu d'une tirade
    do {
        [$ev, $debut, $courant, $apresTitre, $relire, $nouveau] = [[], [], null, true, $nouveau, false];
        foreach ($lignes as $i => $l) {
            if ($l === '') { $finir(); $courant = null; continue; }
            if (isset($decrit[$i])) { $finir(); $courant = null; $ev[] = ['did', $l, null]; continue; }
            // « Scène de ménage tous les soirs. » au milieu d'une tirade n'est pas un titre
            if (preg_match('/^(acte|sc[èe]ne|tableau)\b' . ($courant !== null ? '\s+([IVXLC\d]+|premi[èe]re?|unique|derni[èe]re?)\b' : '') . '/iu', $l) && mb_strlen($l) < 60) { $finir(); $courant = null; $apresTitre = true; continue; }
            // Juste sous le titre de la scène, la liste des personnages présents
            if ($apresTitre && ($liste($l) || $liste2($l))) {
                $debut = array_values(array_filter(array_map('trim', explode(',', rtrim($l, '.'))), fn($n) => isset($minuscules[$n]) || estNomDevant($n)));
                $apresTitre = false;
                continue;
            }
            $apresTitre = false;
            // « NOIR », « RIDEAU. » : une indication, même collée à une réplique ; « PAUL, MARIE. » : ceux qui restent en scène
            if (!$ancienne && ($indication($l) || ($courant === null && $liste($l)))) {
                $finir();
                $courant = null;
                $ev[] = ['did', $l, null];
                continue;
            }
            // Une didascalie seule : entre parenthèses, ou en italique. Collée à une réplique, elle en fait partie
            if (preg_match('/^\((.*)\)\.?$/su', $l, $m) || preg_match('/^[_*](.+)[_*]$/u', $l, $m)) {
                if ($courant !== null) $tirade .= ' (' . str_replace(['(', ')'], '', trim($m[1])) . ')';
                else $ev[] = ['did', trim($m[1]), null];
                continue;
            }
            if ($m = $devant($l)) {
                $finir();
                $courant = trim($m[1]);
                if (($did = trim(($m[2] ?? '') . ($m[3] ?? ''))) !== '') $ev[] = ['did', $did, $courant];
                $tirade = $m[4];
                continue;
            }
            $nom = $seul($l, $courant === null);
            // « NON », crié au milieu d'une tirade : personne ne parle sous ce nom, et aucune fiche ne le porte
            if ($nom !== null && ($courant === null || $ancienne || isset($connus[$nom]) || isset(nomsDesFiches()[normaliserNomPersoPourMatch($nom)]) || nomsReunis($nom))) {
                $finir();
                $courant = $nom;
                if (preg_match('/\((.+)\)/u', $l, $m)) $tirade = "($m[1])";
                continue;
            }
            if ($courant !== null) { $tirade = trim("$tirade $l"); continue; }
            $ev[] = ['did', $l, null];
        }
        $finir();
    } while ($nouveau && !$relire && !$ancienne);
    return ['debut' => $debut, 'evenements' => $ev];
}

// Les didascalies glissées dans une réplique en sont retirées : « (Il sort.) »
function theatreReplique(array &$ev, string $qui, string $texte): void {
    // « (Elle entre.) Bonjour. » : elle entre avant de parler
    if (preg_match('/^\s*(?:\([^)]*\)\s*)+/u', $texte, $m)) {
        preg_match_all('/\(([^)]*)\)/u', $m[0], $avant);
        foreach ($avant[1] as $d) $ev[] = ['did', trim($d), $qui];
        $texte = substr($texte, strlen($m[0]));
    }
    $parle = trim(preg_replace('/\s*\(([^)]*)\)\s*/u', ' ', $texte));
    if ($parle !== '') $ev[] = ['dit', $parle, $qui];
    if (preg_match_all('/\(([^)]*)\)/u', $texte, $m)) foreach ($m[1] as $d) $ev[] = ['did', trim($d), $qui];
}

// Qui entre ou sort dans une didascalie : un nom connu, ou « il / elle » pour celui qui parle
function mouvementsTheatre(string $did, ?string $qui, array $noms): array {
    $res = ['entre' => [], 'sort' => [], 'tous' => false, 'sauf' => []];
    $did = typoSimple(mb_strtolower($did, 'UTF-8'));
    $parCle = [];
    foreach ($noms as $n) $parCle[mb_strtolower(typoSimple((string)$n), 'UTF-8')] = (string)$n;
    uksort($parCle, fn($a, $b) => mb_strlen((string)$b) <=> mb_strlen((string)$a));
    $motifNoms = $parCle ? implode('|', array_map(fn($k) => preg_quote((string)$k, '/'), array_keys($parCle))) : '(?!)';
    $citer = function (string $t) use ($motifNoms, $parCle): array {
        preg_match_all('/(?<!\p{L})(' . $motifNoms . ')(?!\p{L})/u', $t, $m);
        return array_values(array_unique(array_map(fn($k) => $parCle[$k], $m[1])));
    };
    if (preg_match('/\b(tous|toutes|tout le monde)\b.{0,20}\b(' . THEATRE_SORT . ')\b(.*)$/isu', $did, $m)) {
        $res['tous'] = true;
        if (preg_match('/\b(?:sauf|except[ée]|hormis|à part)\b(.*)$/su', $did, $x)) $res['sauf'] = $citer($x[1]);
        return $res;
    }
    // Chaque verbe a son sujet : « Roméo sort, Juliette entre ». « entre », « part » et « sort » ne sont des verbes
    // qu'après un sujet ou au début : ni « assise entre Roméo et la porte », ni « à part », ni « le sort de Roméo »
    $verbe = '/(?:(?<=^|[.;,!?:…])\s*|(?<!\p{L})(?:' . $motifNoms . '|ils?|elles?|on|et|puis|qui|y|lentement|aussitôt|enfin|alors)\s+)\K(?:(?<entre>' . THEATRE_ENTRE . ')|(?<sort>' . THEATRE_SORT . '))(?!\p{L})/u';
    if (!preg_match_all($verbe, $did, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) return $res;
    $debut = 0;
    $avant = [];
    foreach ($m as $k => $v) {
        [$mot, $pos] = $v[0];
        $devant = substr($did, $debut, $pos - $debut);
        $cites = $citer($devant);
        if (!$cites && $qui !== null && preg_match('/(?<!\p{L})(ils?|elles?)(?!\p{L})/u', $devant)) $cites = [$qui];
        // « Entre Juliette. » : le sujet vient après ; « Roméo se lève et sort, puis revient » : c'est toujours lui
        $fin = $m[$k + 1][0][1] ?? strlen($did);
        $apres = preg_split('/[.;!?]/u', substr($did, $pos + strlen($mot), $fin - $pos - strlen($mot)))[0];
        if (!$cites && trim($devant, " \t\n,.;:!?…") === '') $cites = $citer($apres);
        $cites = $cites ?: $avant;
        $avant = $cites;
        $res[($v['sort'][0] ?? '') !== '' ? 'sort' : 'entre'] = array_values(array_unique(array_merge($res[($v['sort'][0] ?? '') !== '' ? 'sort' : 'entre'], $cites)));
        $debut = $pos + strlen($mot);
    }
    return $res;
}

function theatreVersScript(string $texte): string {
    $lignes = ['INT. SCÈNE'];
    foreach (lireTheatre($texte)['evenements'] as [$type, $t, $qui]) {
        $lignes[] = $type === 'dit' ? repliqueLue($qui, $t) : recitLu($t);
    }
    return implode("\n\n", $lignes);
}

// La pièce acte par acte : qui est en scène dans chaque scène, qui parle, qui reste muet
function donneesTheatre(PDO $db): array {
    $rows = $db->query("
        SELECT e.id, e.numero_episode, e.titre, e.texte_episode, sa.numero AS acte FROM episodes e JOIN saisons sa ON sa.id = e.saison_id
        WHERE COALESCE(TRIM(e.texte_episode), '') != '' ORDER BY sa.numero, e.numero_episode
    ")->fetchAll();
    $lus = array_map(fn($r) => lireTheatre((string)$r['texte_episode']), $rows);
    $noms = [];
    foreach ($lus as $l) foreach ($l['evenements'] as $e) if ($e[0] === 'dit') $noms[$e[2]] = true;
    foreach ($lus as $l) foreach ($l['debut'] as $n) $noms[$n] = true;
    $noms = array_keys($noms);
    $actes = [];
    $etat = [];
    $acte = null;
    foreach ($rows as $i => $r) {
        if ($r['acte'] !== $acte) { $acte = $r['acte']; $etat = []; }
        $lu = $lus[$i];
        if ($lu['debut']) $etat = array_fill_keys($lu['debut'], true);
        $presents = $etat;
        $parle = [];
        $tirade = [];
        $entrees = $sorties = [];
        $sansEntree = [];
        $motsDid = 0;
        foreach ($lu['evenements'] as [$type, $t, $qui]) {
            if ($type === 'dit') {
                if (!isset($etat[$qui])) $sansEntree[$qui] = true;
                $etat[$qui] = true;
                $presents[$qui] = true;
                $parle[$qui] = ($parle[$qui] ?? 0) + motsGenre($t);
                $tirade[$qui] = max($tirade[$qui] ?? 0, motsGenre($t));
                continue;
            }
            $motsDid += motsGenre($t);
            $mv = mouvementsTheatre($t, $qui, $noms);
            if ($mv['tous']) { $restent = array_flip($mv['sauf']); $sorties = array_merge($sorties, array_keys(array_diff_key($etat, $restent))); $etat = array_intersect_key($etat, $restent); continue; }
            foreach ($mv['entre'] as $n) { $etat[$n] = true; $presents[$n] = true; $entrees[] = $n; }
            foreach ($mv['sort'] as $n) { $presents[$n] = true; unset($etat[$n]); $sorties[] = $n; }
        }
        $actes[(int)$r['acte']][] = [
            'id' => (int)$r['id'], 'n' => (int)$r['numero_episode'], 'titre' => (string)$r['titre'],
            'presents' => array_keys($presents), 'parle' => $parle, 'muets' => array_values(array_diff(array_keys($presents), array_keys($parle))),
            'entrees' => array_values(array_unique($entrees)), 'sorties' => array_values(array_unique($sorties)),
            'sans_entree' => array_keys($sansEntree), 'mots' => array_sum($parle), 'mots_did' => $motsDid, 'tirade' => (object)$tirade,
        ];
    }
    return ['noms' => $noms, 'actes' => array_map(fn($a, $n) => ['n' => $n, 'scenes' => $a], $actes, array_keys($actes))];
}

// ─── Campagne de pub ─────────────────────────────────────────────────────────

// Un spot en plans : « IMAGE : » ouvre un plan, puis « VO : », « SON : », « MENTION : », « NOM : » pour le son
// Ce qui ouvre un plan : « PLAN 2 », ou « IMAGE : » dans un spot qui ne numérote pas ses plans
const PUB_PLAN = '/^(?:#{1,6}\s+|[-*•]\s+)?plan\s*\d+\b/iu';
const PUB_IMAGE = '/^(?:#{1,6}\s+|[-*•]\s+)?(?:image|visuel|img)\s*:/iu';

function lirePub(string $texte): array {
    $plans = [];
    $courant = null;
    $ouvrir = function () use (&$plans, &$courant) {
        if ($courant !== null) $plans[] = $courant;
        $courant = ['image' => '', 'sons' => [], 'fixe' => 0, 'garder' => false];
    };
    // « [3 s] », « (3 s) » et « [garder] », sur la ligne IMAGE ou sur la ligne PLAN
    $reperes = function (string $l) use (&$courant): string {
        if (preg_match('/[\[(](\d+(?:[.,]\d+)?)\s*s(?:ec\w*)?[\])]/iu', $l, $d)) { $courant['fixe'] = (float)str_replace(',', '.', $d[1]); $l = trim(str_replace($d[0], '', $l)); }
        if (preg_match('/\[(garder|à garder|court)\]/iu', $l, $g)) { $courant['garder'] = true; $l = trim(str_replace($g[0], '', $l)); }
        return $l;
    };
    foreach (lignesPropres($texte) as $ligne) {
        $l = trim(preg_replace('/^#{1,6}\s+|^[-*•]\s+/u', '', $ligne));
        if ($l === '' || preg_match('/^(spot|campagne)\b/iu', $l)) continue;
        if (preg_match('/^plan\s*\d+\b\s*[:.—–-]?\s*(.*)$/iu', $l, $m)) {
            $ouvrir();
            $l = $m[1];
            // « PLAN 1 - 3 s : une cuisine »
            if (!ancienneLecture()) {
                $l = trim((string)preg_replace('/^(\d+(?:[.,]\d+)?\s*s(?:ec\w*)?)(?!\p{L})\s*[:.—–-]*\s*/iu', '[$1] ', $l));
                $l = preg_replace('/^[:.—–-]+\s*/u', '', $reperes($l));
            }
            if ($l === '') continue;
        }
        if (preg_match('/^(image|visuel|img)\s*:\s*(.*)$/iu', $l, $m)) {
            if ($courant === null || $courant['image'] !== '' || $courant['sons']) $ouvrir();
            $courant['image'] = $reperes($m[2]);
            continue;
        }
        if ($courant === null) $ouvrir();
        if (preg_match('/^(vo|voix off|off)\s*:\s*(.+)$/iu', $l, $m)) { $courant['sons'][] = ['vo', 'VOIX OFF', $m[2]]; continue; }
        if (preg_match('/^(mention|mentions|légal|mention légale)\s*:\s*(.+)$/iu', $l, $m)) { $courant['sons'][] = ['mention', 'MENTION', $m[2]]; continue; }
        if (preg_match('/^(son|sfx|musique|bruit|ambiance)\s*:\s*(.+)$/iu', $l, $m)) { $courant['sons'][] = ['son', mb_strtoupper($m[1], 'UTF-8'), $m[2]]; continue; }
        if (ancienneLecture()) {
            if (preg_match('/^([\p{Lu}][\p{Lu}\s\'’-]{1,24}?)\s*:\s*(.+)$/u', $l, $m) && estNomGenre($m[1])) { $courant['sons'][] = ['dit', trim($m[1]), $m[2]]; continue; }
        } else {
            // « VO FEMME : », « VOIX OFF (douce) : » : une voix de plus ; « SLOGAN : », « SUPER : » se lisent à l'écran
            if (preg_match('/^(?:vo|voix[ -]off|off)(?:\s+(\p{L}+(?:\s\d)?))?\s*(?:\(([^()]*)\)\s*)?:\s*(.+)$/iu', $l, $m)) { $courant['sons'][] = ['vo', trim('VOIX OFF ' . mb_strtoupper($m[1], 'UTF-8')), $m[3], trim($m[2])]; continue; }
            if (preg_match('/^(' . LIBELLES_ECRAN . ')\s*:\s*(.+)$/iu', $l, $m) && estLibelle($m[1])) { $courant['sons'][] = ['ecran', mb_strtoupper($m[1], 'UTF-8'), $m[2]]; continue; }
            if (preg_match('/^(bruits|bruitages?|jingle|chanson)\s*:\s*(.+)$/iu', $l, $m) && estLibelle($m[1])) { $courant['sons'][] = ['son', mb_strtoupper($m[1], 'UTF-8'), $m[2]]; continue; }
            if ($r = nomDevant($l)) { $courant['sons'][] = ['dit', mb_strtoupper($r[0], 'UTF-8'), $r[2], $r[1]]; continue; }
        }
        // Une ligne libre complète l'image du plan
        $courant['image'] = trim($courant['image'] . ' ' . $l);
    }
    if ($courant !== null) $plans[] = $courant;
    $t = 0;
    foreach ($plans as &$p) {
        $parle = array_sum(array_map(fn($s) => in_array($s[0], ['vo', 'dit'], true) ? motsGenre($s[2]) : 0, $p['sons']));
        $mention = array_sum(array_map(fn($s) => $s[0] === 'mention' ? motsGenre($s[2]) : 0, $p['sons']));
        $aLire = $mention + array_sum(array_map(fn($s) => $s[0] === 'ecran' ? motsGenre($s[2]) : 0, $p['sons']));
        $p['mots'] = $parle;
        $p['mots_mention'] = $mention;
        $p['duree'] = max($p['fixe'], $parle ? ceil($parle / PUB_DEBIT) : ($p['fixe'] ?: 2), $aLire ? ceil($aLire / PUB_MENTION) : 0);
        $p['debut'] = $t;
        $t += $p['duree'];
        $p['packshot'] = (bool)preg_match('/packshot|logo|produit final/iu', $p['image']);
        $p['large'] = (bool)preg_match('/plan large|panoramique|grand angle|plan général|plan d\'ensemble/iu', $p['image']);
    }
    unset($p);
    return ['plans' => $plans, 'total' => $t];
}

function pubVersScript(string $texte): string {
    $lignes = [];
    foreach (lirePub($texte)['plans'] as $n => $p) {
        $lignes[] = 'INT. PLAN ' . ($n + 1);
        // « PACKSHOT : le pain » décrit l'image : ce n'est pas un personnage qui parle
        $image = str_replace(' : ', ' — ', $p['image']);
        if ($image !== '') $lignes[] = recitLu($image);
        foreach ($p['sons'] as [$type, $qui, $t]) $lignes[] = in_array($type, ['vo', 'dit'], true) ? repliqueLue($qui, $t) : texteLu(mb_convert_case(mb_strtolower($qui, 'UTF-8'), MB_CASE_TITLE, 'UTF-8') . ' — ' . $t);
    }
    return implode("\n\n", $lignes);
}

function donneesPub(PDO $db): array {
    $rows = $db->query("
        SELECT e.id, e.texte_episode FROM episodes e JOIN saisons sa ON sa.id = e.saison_id
        WHERE COALESCE(TRIM(e.texte_episode), '') != '' ORDER BY sa.numero, e.numero_episode
    ")->fetchAll();
    $spots = [];
    foreach ($rows as $r) $spots[(int)$r['id']] = lirePub((string)$r['texte_episode']);
    return ['debit' => PUB_DEBIT, 'mention' => PUB_MENTION, 'spots' => (object)$spots];
}

// ─── Jeu vidéo ───────────────────────────────────────────────────────────────

function listeObjets(string $t): array {
    return array_values(array_filter(array_map(fn($x) => mb_strtolower(trim($x, " \t.[]"), 'UTF-8'), preg_split('/\s*(?:\+|,|\bet\b)\s*/u', $t))));
}

// Un lieu : description, objets, sorties (avec leur condition), combinaisons, dialogues à choix
function lireJeu(string $texte): array {
    $lieu = ['nom' => '', 'description' => '', 'objets' => [], 'sorties' => [], 'combos' => [], 'dialogue' => [], 'donne' => [], 'persos' => []];
    $niveauChoix = -1;
    $siChoix = [];
    // [si corde] demande un objet ; [utilise corde] le demande et le fait disparaître
    $consomme = [];
    $condition = function (string &$t) use (&$consomme): array {
        if (!preg_match('/\[\s*(si|utilise|utiliser|consomme)\s*:?\s*([^\]]+)\]/iu', $t, $m)) return [];
        $t = trim(str_replace($m[0], '', $t));
        $objets = listeObjets($m[2]);
        if (mb_strtolower($m[1], 'UTF-8') !== 'si') $consomme = array_merge($consomme, $objets);
        return $objets;
    };
    foreach (lignesPropres($texte) as $ligne) {
        if (trim($ligne) === '') continue;
        $retrait = strlen($ligne) - strlen(ltrim($ligne, " \t"));
        $l = trim(preg_replace('/^#{1,6}\s+/u', '', $ligne));
        // Chaque sortie d'une liste garde sa propre condition : « Le port, La falaise [si corde] »
        if (preg_match('/^(sortie|sorties|aller|vers|->|→)\s*:?\s*(.+)$/iu', $l, $m) && !preg_match('/^->\s*$/u', $l)) {
            foreach (preg_split('/\s*,\s*(?![^\[]*\])/u', $m[2]) as $v) {
                $si = $condition($v);
                if (trim($v) !== '') $lieu['sorties'][] = ['vers' => trim($v), 'si' => $si];
            }
            continue;
        }
        $si = $condition($l);
        // Ce que la ligne demande elle-même, sans compter la condition du choix dont elle dépend
        $sien = $si;
        // Sous un choix, ce qui est en retrait dépend de la condition du choix
        if ($niveauChoix >= 0 && $retrait > $niveauChoix) $si = array_values(array_unique(array_merge($siChoix, $si)));
        elseif ($retrait <= $niveauChoix) { $niveauChoix = -1; $siChoix = []; }
        if (preg_match('/^lieu\s*:\s*(.+)$/iu', $l, $m)) { $lieu['nom'] = trim($m[1]); continue; }
        if (preg_match('/^(objets?|ramasser|trouve)\s*:\s*(.+)$/iu', $l, $m)) { $lieu['objets'] = array_merge($lieu['objets'], listeObjets($m[2])); continue; }
        if (preg_match('/^(énigme|enigme|combiner|combinaison|utiliser)\s*:\s*(.+)$/iu', $l, $m)) {
            [$gauche, $resultat] = array_pad(preg_split('/\s*(?:->|→|=>|=)\s*/u', $m[2], 2), 2, '');
            $titre = '';
            if (str_contains($gauche, ':')) [$titre, $gauche] = array_map('trim', explode(':', $gauche, 2));
            $lieu['combos'][] = ['titre' => $titre ?: $m[2], 'entree' => listeObjets($gauche), 'resultat' => mb_strtolower(trim($resultat, " ."), 'UTF-8')];
            continue;
        }
        if (preg_match('/^(donne|recevoir|reçoit)\s*:\s*(.+)$/iu', $l, $m)) {
            foreach (listeObjets($m[2]) as $o) $lieu['donne'][] = ['objet' => $o, 'si' => $si, 'sien' => $sien, 'choix' => $niveauChoix >= 0 && $retrait > $niveauChoix];
            continue;
        }
        if (preg_match('/^(>>|»|\*|\+)\s*(.+)$/u', $l, $m)) {
            $niveauChoix = $retrait;
            $siChoix = $si;
            $lieu['dialogue'][] = ['niv' => intdiv($retrait, 2), 'type' => 'choix', 'qui' => 'JOUEUR', 'texte' => $m[2], 'si' => $si, 'sien' => $sien];
            continue;
        }
        // « LE GARDE (en colère) : Halte ! », « Garde 1 : Halte ! », « Lou : Halte ! » ; « La porte : fermée à clé » décrit le lieu
        $autre = fn(string $n): bool => preg_match('/^\p{Lu}[\p{L}\s\'’-]{1,24}$/u', $n) && !preg_match('/\s(de|du|des|la|le|les)\s/iu', " $n ") && !estLibelle($n);
        if ($r = ancienneLecture() ? (preg_match('/^([\p{Lu}][\p{L}\s\'’-]{1,24}?)\s*:\s*(.+)$/u', $l, $m) && $autre($m[1]) ? [$m[1], '', $m[2]] : null) : nomDevant($l, fn($n) => $autre($n) || estNomNumerote($n))) {
            $qui = mb_strtoupper(trim($r[0]), 'UTF-8');
            $lieu['persos'][$qui] = true;
            $lieu['dialogue'][] = ['niv' => intdiv($retrait, 2), 'type' => 'ligne', 'qui' => $qui, 'texte' => $r[2], 'si' => $si, 'sien' => $sien, 'ton' => $r[1]];
            continue;
        }
        if ($retrait > 0 && $lieu['dialogue']) { $lieu['dialogue'][count($lieu['dialogue']) - 1]['texte'] .= ' ' . $l; continue; }
        $lieu['description'] = trim($lieu['description'] . ' ' . $l);
    }
    $lieu['objets'] = array_values(array_unique($lieu['objets']));
    $lieu['persos'] = array_keys($lieu['persos']);
    // Une combinaison consomme ses objets, comme dans la plupart des point and click
    foreach ($lieu['combos'] as $c) $consomme = array_merge($consomme, $c['entree']);
    $lieu['consomme'] = array_values(array_unique($consomme));
    return $lieu;
}

function jeuVersScript(string $texte): string {
    $j = lireJeu($texte);
    $lignes = ['INT. ' . mb_strtoupper($j['nom'], 'UTF-8')];
    if ($j['description'] !== '') $lignes[] = texteLu($j['description']);
    foreach ($j['dialogue'] as $d) $lignes[] = repliqueLue($d['qui'], $d['texte']);
    return implode("\n\n", $lignes);
}

// Ce que le joueur peut atteindre : on avance tant qu'un passage s'ouvre ou qu'une combinaison donne un objet
function analyseJeu(PDO $db): array {
    $rows = $db->query("
        SELECT e.id, e.numero_episode, e.titre, e.texte_episode, sa.numero AS chapitre FROM episodes e JOIN saisons sa ON sa.id = e.saison_id
        WHERE COALESCE(TRIM(e.texte_episode), '') != '' ORDER BY sa.numero, e.numero_episode
    ")->fetchAll();
    $chapitres = [];
    foreach ($rows as $r) {
        $j = lireJeu((string)$r['texte_episode']);
        $j['id'] = (int)$r['id'];
        $j['nom'] = $j['nom'] ?: (trim((string)$r['titre']) ?: 'Lieu ' . $r['numero_episode']);
        $chapitres[(int)$r['chapitre']][] = $j;
    }
    $sortie = [];
    $poches = [];
    foreach ($chapitres as $n => $lieux) {
        $cle = fn($nom) => mb_strtolower(trim($nom), 'UTF-8');
        $index = [];
        foreach ($lieux as $i => $l) $index[$cle($l['nom'])] = $i;
        $atteint = [0 => 0];
        // Ce que le joueur a ramassé dans les chapitres d'avant est encore dans ses poches, sauf ce qui a servi
        $inv = $poches;
        $etapes = [];
        $ouvert = [];
        $faits = [];
        // Par référence : l'inventaire grandit pendant qu'on avance
        $possede = function (array $liste) use (&$inv): bool { return !array_diff($liste, array_keys($inv)); };
        for ($tour = 0, $change = true; $change && $tour < 200; $tour++) {
            $change = false;
            foreach (array_keys($atteint) as $i) {
                $l = $lieux[$i];
                foreach ($l['objets'] as $o) if (!isset($inv[$o])) { $inv[$o] = $l['nom']; $change = true; }
                foreach ($l['donne'] as $d) if (!isset($inv[$d['objet']]) && $possede($d['si'])) { $inv[$d['objet']] = $l['nom'] . ' (dialogue)'; $change = true; }
                foreach ($l['combos'] as $k => $c) {
                    if (isset($faits["$i:$k"]) || !$c['entree'] || !$possede($c['entree'])) continue;
                    $faits["$i:$k"] = true;
                    if ($c['resultat'] !== '') $inv[$c['resultat']] = $l['nom'];
                    $etapes[] = ['type' => 'combo', 'lieu' => $l['nom'], 'texte' => $c['titre'], 'avec' => $c['entree'], 'donne' => $c['resultat']];
                    $change = true;
                }
                foreach ($l['sorties'] as $k => $s) {
                    $j = $index[$cle($s['vers'])] ?? null;
                    if ($j === null || isset($atteint[$j]) || !$possede($s['si'])) continue;
                    $atteint[$j] = count($atteint);
                    if ($s['si']) $etapes[] = ['type' => 'passage', 'lieu' => $l['nom'], 'texte' => 'Aller à ' . $lieux[$j]['nom'], 'avec' => $s['si'], 'donne' => ''];
                    $change = true;
                }
            }
        }
        // Les objets demandés quelque part, et ceux qu'on ne peut jamais avoir
        $demandes = [];
        foreach ($lieux as $l) {
            foreach ($l['sorties'] as $s) foreach ($s['si'] as $o) $demandes[$o][] = $l['nom'];
            foreach ($l['combos'] as $c) foreach ($c['entree'] as $o) $demandes[$o][] = $l['nom'];
            foreach ($l['dialogue'] as $d) foreach ($d['sien'] as $o) $demandes[$o][] = $l['nom'];
            foreach ($l['donne'] as $d) foreach ($d['sien'] as $o) $demandes[$o][] = $l['nom'];
        }
        $trouves = [];
        foreach (array_intersect_key($poches, $demandes) as $o => $ou) $trouves[$o][] = $ou;
        foreach ($lieux as $l) {
            foreach ($l['objets'] as $o) $trouves[$o][] = $l['nom'];
            foreach ($l['donne'] as $d) $trouves[$d['objet']][] = $l['nom'] . ' (dialogue)';
            foreach ($l['combos'] as $c) if ($c['resultat'] !== '') $trouves[$c['resultat']][] = $l['nom'] . ' (combinaison)';
        }
        $objets = [];
        foreach (array_unique(array_merge(array_keys($demandes), array_keys($trouves))) as $o) {
            $objets[] = ['nom' => $o, 'trouve' => array_values(array_unique($trouves[$o] ?? [])), 'sert' => array_values(array_unique($demandes[$o] ?? [])), 'obtenu' => isset($inv[$o])];
        }
        // Un objet qui disparaît à sa première utilisation alors qu'il sert ailleurs : le joueur peut se bloquer
        $blocages = [];
        $consommes = [];
        foreach ($lieux as $l) foreach ($l['consomme'] as $o) $consommes[$o][] = $l['nom'];
        foreach ($consommes as $o => $ou) {
            $usages = $demandes[$o] ?? [];
            $sources = count($trouves[$o] ?? []);
            if (count($usages) > 1 && $sources <= 1) $blocages[] = ['objet' => $o, 'usages' => array_values(array_unique($usages)), 'consomme' => array_values(array_unique($ou))];
        }
        foreach ($inv as $o => $ou) if (!isset($consommes[$o])) $poches[$o] ??= "chapitre $n";
        foreach (array_keys($consommes) as $o) unset($poches[$o]);
        // Sorties vers un lieu qui n'existe pas
        $orphelines = [];
        foreach ($lieux as $l) foreach ($l['sorties'] as $s) if (!isset($index[$cle($s['vers'])])) $orphelines[] = ['de' => $l['nom'], 'vers' => $s['vers']];
        $lignes = array_sum(array_map(fn($l) => count($l['dialogue']), $lieux));
        $combos = array_sum(array_map(fn($l) => count($l['combos']), $lieux));
        $sortie[] = [
            'n' => $n,
            'lieux' => array_map(fn($l, $i) => [
                'id' => $l['id'], 'nom' => $l['nom'], 'description' => mb_substr($l['description'], 0, 240), 'objets' => $l['objets'],
                'sorties' => array_map(fn($s) => ['vers' => $s['vers'], 'si' => $s['si'], 'existe' => isset($index[$cle($s['vers'])])], $l['sorties']),
                'persos' => $l['persos'], 'combos' => $l['combos'], 'dialogue' => $l['dialogue'], 'donne' => $l['donne'],
                'atteint' => isset($atteint[$i]), 'ordre' => $atteint[$i] ?? null,
            ], $lieux, array_keys($lieux)),
            'etapes' => $etapes, 'objets' => $objets, 'orphelines' => $orphelines, 'inventaire' => array_keys($inv), 'blocages' => $blocages,
            'minutes' => count($lieux) * JEU_MINUTES_LIEU + $combos * JEU_MINUTES_ENIGME + (int)round($lignes * 5 / 60),
        ];
    }
    return ['chapitres' => $sortie];
}

// ─── Communs ─────────────────────────────────────────────────────────────────

function genreVersScript(string $texte): string {
    if (estTheatre()) return theatreVersScript($texte);
    if (estPub()) return pubVersScript($texte);
    return jeuVersScript($texte);
}

// La durée d'une unité : la représentation (150 mots par minute), le spot (en secondes, arrondi à la minute), le temps de jeu
function dureeGenre(string $texte): int {
    if (estTheatre()) {
        $mots = array_sum(array_map(fn($e) => $e[0] === 'dit' ? motsGenre($e[1]) : 0, lireTheatre($texte)['evenements']));
        return max(1, (int)round($mots / 150));
    }
    if (estPub()) return max(1, (int)ceil(lirePub($texte)['total'] / 60));
    $j = lireJeu($texte);
    return JEU_MINUTES_LIEU + count($j['combos']) * JEU_MINUTES_ENIGME + (int)round(count($j['dialogue']) * 5 / 60);
}

// ─── Export vers les moteurs de jeu ─────────────────────────────────────────

function slugJeu(string $t): string {
    $plat = strtr(mb_strtolower($t, 'UTF-8'), ['à' => 'a', 'â' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe']);
    return trim(preg_replace('/[^a-z0-9]+/', '_', $plat), '_') ?: 'lieu';
}

// Twine (Twee 3) : un passage par lieu, ses sorties en liens ; les conditions restent écrites en commentaire
function exportTwee(array $chapitres, string $titre): string {
    $sortie = [":: StoryTitle\n$titre", ":: Init [startup]\n(set: \$inventaire to (a:))", ':: StoryData' . "\n" . json_encode(['ifid' => strtoupper(substr(md5($titre), 0, 8) . '-0000-4000-8000-' . substr(md5($titre), 8, 12)), 'format' => 'Harlowe', 'format-version' => '3.3.8'], JSON_PRETTY_PRINT)];
    foreach ($chapitres as $c) foreach ($c['lieux'] as $l) {
        $p = [":: {$l['nom']}"];
        if ($l['description'] !== '') $p[] = $l['description'];
        if ($l['objets']) $p[] = '(set: $inventaire to it + (a: "' . implode('", "', $l['objets']) . '"))';
        foreach ($l['dialogue'] as $d) $p[] = ($d['type'] === 'choix' ? '- ' : "''{$d['qui']}'' : ") . $d['texte'] . ($d['si'] ? ' <!-- si ' . implode(' + ', $d['si']) . ' -->' : '');
        foreach ($l['sorties'] as $s) $p[] = ($s['si'] ? '(if: $inventaire contains "' . implode('" and $inventaire contains "', $s['si']) . '")[' : '') . "[[{$s['vers']}]]" . ($s['si'] ? ']' : '');
        $sortie[] = implode("\n", $p);
    }
    return implode("\n\n", $sortie) . "\n";
}

// Ink : un nœud par lieu, les choix du joueur en options, les sorties en détours
function exportInk(array $chapitres, string $titre): string {
    // Une liste Ink déclare d'avance tous les objets du jeu
    $objets = [];
    foreach ($chapitres as $c) foreach ($c['objets'] as $o) $objets[slugJeu($o['nom'])] = true;
    $knots = [];
    foreach ($chapitres as $c) foreach ($c['lieux'] as $l) $knots[slugJeu($l['nom'])] = true;
    $lignes = ["// $titre", 'LIST inventaire = ' . (implode(', ', array_keys($objets)) ?: 'rien')];
    $premier = $chapitres[0]['lieux'][0]['nom'] ?? null;
    if ($premier) $lignes[] = '-> ' . slugJeu($premier);
    foreach ($chapitres as $c) foreach ($c['lieux'] as $l) {
        $lignes[] = '';
        $lignes[] = '=== ' . slugJeu($l['nom']) . ' ===';
        if ($l['description'] !== '') $lignes[] = $l['description'];
        foreach ($l['objets'] as $o) $lignes[] = '~ inventaire += ' . slugJeu($o);
        foreach ($l['dialogue'] as $d) $lignes[] = ($d['type'] === 'choix' ? str_repeat('*', max(1, $d['niv'] + 1)) . ' [' . $d['texte'] . ']' : "{$d['qui']}: {$d['texte']}");
        // Une sortie vers un lieu qui n'existe pas casserait la compilation : elle reste en commentaire
        foreach ($l['sorties'] as $s) if (!isset($knots[slugJeu($s['vers'])])) $lignes[] = "// sortie vers « {$s['vers']} » : ce lieu n'existe pas";
        foreach (array_filter($l['sorties'], fn($s) => isset($knots[slugJeu($s['vers'])])) as $s) $lignes[] = '+ ' . ($s['si'] ? '{' . implode(' && ', array_map(fn($o) => 'inventaire ? ' . slugJeu($o), $s['si'])) . '} ' : '') . "[Aller à {$s['vers']}] -> " . slugJeu($s['vers']);
        if (!array_filter($l['sorties'], fn($s) => isset($knots[slugJeu($s['vers'])]))) $lignes[] = '-> END';
    }
    return implode("\n", $lignes) . "\n";
}
