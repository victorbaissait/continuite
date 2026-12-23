<?php
// api/storyboard.php — Le storyboard : des plans dessinés pour chaque scène, ou le crayonné de chaque case d'une BD
// Les plans vivent dans la base du projet, les images dans data/…/storyboard/ à côté

const SB_IMAGE_MAX = 8 * 1024 * 1024;
const SB_TYPES_IMAGE = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];
const SB_TYPES_SON = ['webm' => 'audio/webm', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav'];
const SB_SON_MAX = 30 * 1024 * 1024;

function assurerStoryboard(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS storyboard_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        episode_id INTEGER NOT NULL,
        scene INTEGER NOT NULL,
        ordre INTEGER NOT NULL DEFAULT 0,
        donnees TEXT NOT NULL DEFAULT '{}',
        image TEXT,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_storyboard_episode ON storyboard_plans (episode_id, scene, ordre)');
    // La voix enregistrée sur l'animatique d'une scène
    $db->exec("CREATE TABLE IF NOT EXISTS storyboard_sons (
        episode_id INTEGER NOT NULL,
        scene INTEGER NOT NULL,
        fichier TEXT NOT NULL,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (episode_id, scene)
    )");
}

// Un dessin ou un son entier, ou une erreur claire : jamais un fichier coupé annoncé comme enregistré
function ecrireMedia(string $chemin, string $octets): void {
    if (@file_put_contents($chemin, $octets) === strlen($octets)) return;
    @unlink($chemin);
    throw new RequeteInvalide('Le fichier n\'a pas pu être enregistré : le disque est peut-être plein. L\'ancien est toujours là.');
}

function dossierStoryboard(): string {
    $dossier = dirname(DB_PATH) . '/storyboard';
    if (!is_dir($dossier)) @mkdir($dossier, 0775, true);
    return $dossier;
}

function planStoryboard(array $r): array {
    return ['id' => (int)$r['id'], 'scene' => (int)$r['scene'], 'ordre' => (int)$r['ordre'], 'd' => json_decode((string)$r['donnees'], true) ?: (object)[], 'image' => $r['image'] ? (string)$r['updated_at'] : null];
}

// Les scènes de l'épisode telles que les lit l'analyse, avec leurs répliques numérotées
function scenesStoryboard(string $texte): array {
    if (estBD()) {
        $cases = lireBD($texte);
        return array_map(fn($c, $i) => [
            'i' => $i, 'slug' => 'Case ' . $c['n'], 'lieu' => $c['lieu'], 'desc' => $c['desc'], 'mots' => $c['mots'], 'secondes' => 0,
            'lignes' => array_map(fn($b, $k) => ['k' => $k, 'qui' => $b['qui'], 'texte' => $b['texte'], 'type' => $b['type'], 'mots' => $b['mots']], $c['bulles'], array_keys($c['bulles'])),
        ], $cases, array_keys($cases));
    }
    $lu = lireLignesEpisode($texte);
    $scenes = [];
    foreach ($lu['scenes'] as $i => [$slug, $lieu]) $scenes[$i] = ['i' => $i, 'slug' => $slug, 'lieu' => $lieu, 'lignes' => [], 'brut' => $slug];
    foreach ($lu['lignes'] as [$i, $qui, $t]) {
        $scenes[$i]['lignes'][] = ['k' => count($scenes[$i]['lignes']), 'qui' => $qui, 'texte' => $t];
        $scenes[$i]['brut'] .= "\n\n" . ($qui !== null ? "$qui\n" : '') . $t;
    }
    // Ce qui précède la première scène n'est une scène que s'il contient quelque chose
    if (!$scenes[0]['lignes']) unset($scenes[0]);
    // Dans un spot, chaque plan a déjà sa durée, celle de la vue « Script image et son »
    $plans = estPub() ? lirePub($texte)['plans'] : [];
    return array_values(array_map(function ($s) use ($plans) {
        // Une page de scénario dure à peu près une minute ; un roman n'a pas de durée à l'écran
        $s['secondes'] = estRoman() ? 0 : (estPub() ? (int)ceil($plans[$s['i'] - 1]['duree'] ?? 0) : (int)round(pagesScenario($s['brut']) * 60));
        unset($s['brut']);
        return $s;
    }, $scenes));
}

// ─── Ce qui est attaché à une scène la suit quand le script change ───────────

// Les plans d'une scène retirée du script attendent au-delà de ce rang : ils reviennent si la scène revient
const SB_RESERVE = 1000000;

// Chaque scène en empreintes : son en-tête, chacune de ses lignes, et ses mots
function empreintesScenes(string $texte): array {
    $s = [];
    foreach (trim($texte) === '' ? [] : scenesStoryboard($texte) as $x) $s[$x['i']] = empreinteDe($x);
    return $s;
}

function empreinteDe(array $x): array {
    $lignes = array_map(fn($l) => $l['qui'] . '|' . $l['texte'], $x['lignes']);
    return empreinteScene(estBD() ? (string)($x['desc'] ?? '') : (string)$x['slug'], $lignes, 0, (estBD() ? ($x['desc'] ?? '') . ' ' : '') . implode(' ', array_column($x['lignes'], 'texte')));
}

// Les scènes telles que l'analyse les compte (sans les scènes muettes) : les intrigues y sont notées
function empreintesScenesAnalyse(string $texte): array {
    if (trim($texte) === '') return [];
    $analyse = array_values(analyserTexte($texte)['scenes'] ?? []);
    // Les mêmes scènes, lues avec leur texte quand les deux lectures s'accordent
    $toutes = scenesStoryboard($texte);
    foreach ([array_values(array_filter($toutes, fn($s) => array_filter(array_column($s['lignes'], 'qui'), fn($q) => $q !== null))), $toutes] as $lues) {
        if (count($lues) !== count($analyse)) continue;
        foreach ($analyse as $k => $s) if (!estBD() && trim((string)($s['slugline'] ?? '')) !== trim((string)$lues[$k]['slug'])) continue 2;
        return array_map('empreinteDe', $lues);
    }
    return array_map(fn($s) => empreinteScene((string)($s['slugline'] ?? ''), array_map(fn($qui, $n) => "$qui|$n", array_keys($s['repliques'] ?? []), $s['repliques'] ?? []), (int)($s['mots'] ?? 0)), $analyse);
}

function empreinteScene(string $titre, array $lignes, int $mots = 0, string $texte = ''): array {
    // Le numéro posé par un logiciel (« #12# », « 12. INT. … 12 ») change quand on ajoute une scène : il ne compte pas
    $titre = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', sansNumeroScene($titre))), 'UTF-8');
    $court = fn($l) => substr(md5($l), 0, 12);
    // Ses 80 premiers mots d'au moins quatre lettres : une ligne dont un mot change reste reconnaissable
    preg_match_all('/\p{L}{4,}/u', mb_strtolower($texte, 'UTF-8'), $m);
    // « INT. PLAN 3 », « INT. », « --- » : un titre que toutes les scènes portent, ou qui n'est qu'un numéro, ne dit pas laquelle c'est
    if (preg_match('/^(INT\.?|EXT\.?|[-*#\s]*|INT\. PLAN \d+)$/u', $titre)) $titre = '';
    $vocabulaire = array_fill_keys(array_map(fn($x) => substr(md5($x), 0, 8), array_slice(array_values(array_unique($m[0])), 0, 80)), 1);
    return ['sig' => md5(json_encode([$titre, $lignes, $mots])), 'titre' => $titre === '' ? '' : $court($titre), 'lignes' => array_count_values(array_map($court, $lignes)), 'n' => count($lignes), 'mots' => $vocabulaire];
}

/**
 * Où est passée chaque scène ? D'abord celles de l'épisode : identiques, puis ressemblantes. Ensuite les scènes mises de côté qui
 * reviennent telles quelles, celles qui tiennent la même place entre deux scènes retrouvées (elles ont été réécrites), et en dernier
 * les scènes mises de côté qui reviennent retouchées. Dans le doute, une scène n'est pas retrouvée : ses plans attendent, visibles.
 * $avant, $apres et $reserve : [épisode => [rang => empreinte]].
 * Rend ["épisode:rang" => [épisode, rang] ou null si la scène n'est plus là].
 */
function apparierScenes(array $avant, array $apres, array $reserve = []): array {
    $libres = [];
    $parSig = [];
    foreach ($apres as $id => $l) foreach ($l as $j => $e) { $libres["$id:$j"] = [$id, $j, $e]; $parSig[$e['sig']]["$id:$j"] = true; }
    $vers = [];
    $prendre = function (string $a, string $b) use (&$vers, &$libres, &$parSig) {
        [$id, $j, $e] = $libres[$b];
        $vers[$a] = [$id, $j];
        unset($libres[$b], $parSig[$e['sig']][$b]);
    };
    // La même scène encore libre : à la même place, sinon dans le même épisode, sinon ailleurs
    $pareille = function (string $sig, int $id, int $i, bool $ailleurs) use (&$parSig): ?string {
        if (isset($parSig[$sig]["$id:$i"])) return "$id:$i";
        foreach ($parSig[$sig] ?? [] as $b => $_) if (str_starts_with($b, "$id:")) return $b;
        return $ailleurs ? array_key_first($parSig[$sig] ?? []) : null;
    };
    // Un film recoupé en actes : les mêmes scènes dans le même ordre, seules les limites des épisodes ont bougé
    $file = function (array $eps): array { $f = []; foreach ($eps as $id => $l) foreach ($l as $i => $e) $f["$id:$i"] = $e['sig']; return $f; };
    if (count($avant) > 1 && array_values($x = $file($avant)) === array_values($y = $file($apres))) foreach (array_combine(array_keys($x), array_keys($y)) as $a => $b) $prendre((string)$a, (string)$b);
    foreach ($avant as $id => $l) {
        $l = array_filter($l, fn($i) => !isset($vers["$id:$i"]), ARRAY_FILTER_USE_KEY);
        // Des scènes jumelles, aussi nombreuses qu'avant dans l'épisode, gardent leur ordre
        $jumelles = [];
        foreach ($l as $i => $e) $jumelles[$e['sig']][] = "$id:$i";
        $inegales = false;
        foreach ($jumelles as $sig => $a) {
            $b = array_values(array_filter(array_keys($parSig[$sig] ?? []), fn($c) => str_starts_with($c, "$id:")));
            if (count($a) === count($b)) foreach ($a as $k => $c) $prendre($c, $b[$k]);
            elseif ($b) $inegales = true;
        }
        // Une jumelle retirée ou ajoutée : ce sont les scènes voisines qui disent laquelle
        if ($inegales) {
            $x = $y = [];
            foreach ($l as $i => $e) $x["$id:$i"] = isset($vers["$id:$i"]) ? 'm' . implode(':', $vers["$id:$i"]) : $e['sig'];
            foreach ($apres[$id] ?? [] as $j => $e) $y["$id:$j"] = isset($libres["$id:$j"]) ? $e['sig'] : "m$id:$j";
            foreach (suiteCommune($x, $y) as [$a, $b]) if (!isset($vers[$a])) $prendre($a, $b);
        }
    }
    $restent = [];
    foreach ($avant as $id => $l) foreach ($l as $i => $e) {
        if (isset($vers["$id:$i"])) continue;
        $vers["$id:$i"] = null;
        $cle = $pareille($e['sig'], $id, $i, true);
        if ($cle !== null) $prendre("$id:$i", $cle); else $restent["$id:$i"] = [$id, $i, $e];
    }
    $ressembler = function (array $restent, callable $noter) use (&$libres, $prendre): void {
        // Très long texte : on ne compare que les scènes voisines et celles qui partagent une ligne peu courante
        $vaste = count($restent) * count($libres) > 60000;
        $parLigne = [];
        if ($vaste) foreach ($libres as $b => [, , $f]) foreach ($f['lignes'] as $x => $_) $parLigne[$x][] = $b;
        $notes = [];
        foreach ($restent as $a => [$id, $i, $e]) {
            $choix = $libres;
            if ($vaste) {
                $choix = [];
                for ($j = $i >= SB_RESERVE ? $i : $i - 30; $j <= $i + 30; $j++) if (isset($libres["$id:$j"])) $choix["$id:$j"] = $libres["$id:$j"];
                foreach ($e['lignes'] as $x => $_) if (count($parLigne[$x] ?? []) <= 40) foreach ($parLigne[$x] ?? [] as $b) $choix[$b] = $libres[$b];
            }
            foreach ($choix as $b => [$id2, $j, $f]) {
                $note = $noter($e, $f, $id === $id2);
                if ($note > 0) $notes[] = [$note, $id === $id2 && $i < SB_RESERVE ? abs($i - $j) : 1000000, $a, $b];
            }
        }
        usort($notes, fn($x, $y) => $y[0] <=> $x[0] ?: $x[1] <=> $y[1]);
        foreach ($notes as [, , $a, $b]) {
            if (!isset($restent[$a], $libres[$b])) continue;
            $prendre($a, $b);
            unset($restent[$a]);
        }
    };
    // Le même en-tête aide à choisir, mais ne suffit pas : une série tourne dans trois décors. Une scène encore vide n'a que lui
    $ressembler($restent, function (array $e, array $f): float {
        $pareil = contenuCommun($e, $f);
        $note = $pareil + ($e['titre'] !== '' && $e['titre'] === $f['titre'] && ($pareil >= 0.2 || !$e['n']) ? 0.4 : 0);
        return $note >= 0.35 ? $note : 0;
    });
    $cote = [];
    foreach ([true, false] as $ici) foreach ($reserve as $id => $l) foreach ($l as $i => $e) {
        if (isset($vers["$id:$i"])) continue;
        $vers["$id:$i"] = null;
        $cle = $pareille($e['sig'], $id, $i, !$ici && $e['n'] > 0);
        if ($cle === null && $e['sig'] === '') foreach ($libres as $b => [$id2, , $f]) if ($id === $id2 && rangReserve($f['sig']) === $i) { $cle = $b; break; }
        if ($cle !== null) $prendre("$id:$i", $cle); else $cote["$id:$i"] = [$id, $i, $e];
    }
    // Entre deux scènes retrouvées, autant de scènes qu'avant : ce sont les mêmes, réécrites
    foreach ($avant as $id => $l) {
        $trous = [[], []];
        $repere = '';
        foreach ($l as $i => $_) if ($vers["$id:$i"]) $repere = implode(':', $vers["$id:$i"]); else $trous[0][$repere][] = "$id:$i";
        $repere = '';
        foreach ($apres[$id] ?? [] as $j => $_) if (!isset($libres["$id:$j"])) $repere = "$id:$j"; else $trous[1][$repere][] = "$id:$j";
        foreach ($trous[0] as $repere => $a) if (count($a) === count($trous[1][$repere] ?? [])) foreach ($a as $k => $c) $prendre($c, $trous[1][$repere][$k]);
    }
    // Une scène mise de côté revient retouchée ; dans un autre épisode, il faut presque la même
    $ressembler(array_filter($cote, fn($x, $a) => !$vers[$a], ARRAY_FILTER_USE_BOTH), function (array $e, array $f, bool $ici): float {
        $pareil = contenuCommun($e, $f);
        $titre = $e['titre'] !== '' && $e['titre'] === $f['titre'];
        return ($ici ? $pareil > ($titre ? 0.35 : 0.5) : $titre && $e['n'] > 1 && $pareil >= 0.75) ? $pareil + ($titre ? 0.4 : 0) : 0;
    });
    return $vers;
}

// De 0 à 1 : ce que deux scènes ont en commun, par leurs lignes ou, si elles ont été retouchées, par leurs mots
function contenuCommun(array $e, array $f): float {
    $commun = 0;
    foreach ($e['lignes'] as $x => $n) $commun += min($n, $f['lignes'][$x] ?? 0);
    $pareil = $e['n'] + $f['n'] ? 2 * $commun / ($e['n'] + $f['n']) : 0;
    $deux = count($e['mots']) + count($f['mots']);
    return $deux && $pareil < 0.9 ? max($pareil, 0.9 * 2 * count(array_intersect_key($e['mots'], $f['mots'])) / $deux) : $pareil;
}

// La plus longue suite d'éléments égaux gardés dans le même ordre : [[clé de $x, clé de $y], …]
function suiteCommune(array $x, array $y): array {
    [$cx, $cy, $x, $y] = [array_keys($x), array_keys($y), array_values($x), array_values($y)];
    $paires = [];
    [$d, $fx, $fy] = [0, count($x), count($y)];
    while ($d < $fx && $d < $fy && $x[$d] === $y[$d]) { $paires[] = [$cx[$d], $cy[$d]]; $d++; }
    while ($fx > $d && $fy > $d && $x[$fx - 1] === $y[$fy - 1]) $paires[] = [$cx[--$fx], $cy[--$fy]];
    if (($fx - $d) * ($fy - $d) > 1000000) return $paires;
    $t = array_fill($d, $fx - $d + 1, array_fill($d, $fy - $d + 1, 0));
    for ($i = $fx - 1; $i >= $d; $i--) for ($j = $fy - 1; $j >= $d; $j--) $t[$i][$j] = $x[$i] === $y[$j] ? $t[$i + 1][$j + 1] + 1 : max($t[$i + 1][$j], $t[$i][$j + 1]);
    for ($i = $j = $d; $i < $fx && $j < $fy;) {
        if ($x[$i] === $y[$j]) $paires[] = [$cx[$i++], $cy[$j++]];
        elseif ($t[$i + 1][$j] >= $t[$i][$j + 1]) $i++;
        else $j++;
    }
    return $paires;
}

function rangReserve(string $sig): int {
    return SB_RESERVE + (crc32($sig) & 0x3FFFFFFF);
}

// Pendant qu'on réordonne plusieurs épisodes, le suivi se fait une seule fois, à la fin
function suiviSuspendu(?bool $etat = null): bool {
    static $suspendu = false;
    if ($etat !== null) $suspendu = $etat;
    return $suspendu;
}

// Les plans, la voix, le plan au sol, les intrigues et les secrets suivent leur scène. $avant et $apres : [épisode => texte]
// $relecture : le texte n'a pas changé, c'est la façon de le lire (adopterLecture)
function suivreScenes(PDO $db, array $avant, array $apres, bool $relecture = false): void {
    $lireAvant = function (callable $f, ...$x) use ($relecture) {
        ancienneLecture($relecture);
        try { return $f(...$x); } finally { ancienneLecture(false); }
    };
    $touches = $avant + $apres;
    $ids = implode(',', array_map('intval', array_keys($touches)));
    if ($ids === '') return;
    $places = [];
    if ($db->query("SELECT 1 FROM sqlite_master WHERE name = 'storyboard_plans'")->fetchColumn()) {
        assurerStoryboard($db);
        foreach ($db->query('SELECT DISTINCT episode_id, scene FROM storyboard_plans WHERE episode_id > 0 AND (episode_id IN (' . $ids . ') OR scene >= ' . SB_RESERVE . ') UNION SELECT episode_id, scene FROM storyboard_sons WHERE episode_id > 0 AND (episode_id IN (' . $ids . ') OR scene >= ' . SB_RESERVE . ')')->fetchAll(PDO::FETCH_NUM) as [$e, $s]) $places["$e:$s"] = [(int)$e, (int)$s];
    }
    // Les notes d'une scène de ces épisodes, ou d'une scène mise de côté n'importe où
    $notes = function (string $prefixe) use ($db, $touches): array {
        $l = [];
        foreach ($db->query("SELECT cle FROM analyse_notes WHERE cle GLOB '$prefixe:*'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
            if (preg_match('/^[a-z-]+:(\d+):(\d+)$/', $c, $m) && (isset($touches[(int)$m[1]]) || (int)$m[2] >= SB_RESERVE)) $l["$m[1]:$m[2]"] = [(int)$m[1], (int)$m[2]];
        }
        return $l;
    };
    $places += $notes('sb-sol');
    $brut = lireNoteJson($db, 'secrets');
    $secrets = is_array($brut['secrets'] ?? null) && preg_match('/"ep":(' . str_replace(',', '|', $ids) . ')\b/', json_encode($brut)) ? $brut : null;
    if ($places || $secrets) {
        $ea = $lireAvant('array_map', 'empreintesScenes', $avant);
        $eb = array_map('empreintesScenes', $apres);
        // Un secret appris dans une scène la suit aussi, même de côté. Sans scène (épisode pas encore écrit), il ne bouge pas
        $suivi = [];
        $parSecret = function (callable $faire) use (&$secrets): void {
            foreach ($secrets['secrets'] ?? [] as $n => $s) {
                if (!is_array($s)) continue;
                if (is_array($s['savent'] ?? null)) $secrets['secrets'][$n]['savent'] = (object)array_map($faire, $s['savent']);
                if (isset($s['public'])) $secrets['secrets'][$n]['public'] = $faire($s['public']);
            }
        };
        $parSecret(function ($q) use (&$suivi, $ea) {
            if (is_array($q)) {
                [$e, $i] = [(int)($q['ep'] ?? 0), (int)($q['i'] ?? 0)];
                if ($i >= SB_RESERVE || isset($ea[$e][$i])) $suivi["$e:$i"] = [$e, $i];
            }
            return $q;
        });
        $secrets = $secrets ? $brut : null;
        $places += $suivi;
        $lues = [];
        // Le nom d'une scène d'avant, et ses lignes telles qu'elles sont écrites : de quoi la chercher dans un autre épisode
        $fiche = function (int $e, int $s) use ($avant, $lireAvant, &$lues): array {
            $lues[$e] ??= array_column(trim((string)$avant[$e]) === '' ? [] : $lireAvant('scenesStoryboard', (string)$avant[$e]), null, 'i');
            $x = $lues[$e][$s] ?? null;
            return $x ? [estBD() ? $x['slug'] . ($x['desc'] !== '' ? ' : ' . mb_substr((string)$x['desc'], 0, 60) : '') : (string)$x['slug'], implode("\n", array_column($x['lignes'], 'texte'))] : ['', ''];
        };
        $libre = function (int $e, int $s) use ($db): bool {
            foreach (['storyboard_plans', 'storyboard_sons'] as $table) if ($db->query("SELECT 1 FROM $table WHERE episode_id = $e AND scene = $s")->fetchColumn()) return false;
            return true;
        };
        assurerStoryboard($db);
        $vers = apparierScenes($ea, $eb, reserveScenes($db, 'sb-reserve', $places));
        $dest = destinationsScenes($db, 'sb-reserve', $places, $vers, $ea, $eb, $fiche, 'empreintesScenes', $libre);
        deplacerScenes($db, $dest);
        if ($secrets && $suivi) {
            $ou = [];
            foreach ($dest as [$e, $s, $e2, $s2]) $ou["$e:$s"] = ['ep' => $e2, 'i' => $s2];
            $parSecret(function ($q) use ($suivi, $ou) {
                $cle = is_array($q) ? (int)($q['ep'] ?? 0) . ':' . (int)($q['i'] ?? 0) : '';
                return isset($suivi[$cle]) ? $ou[$cle] ?? $q : $q;
            });
            if (json_encode($secrets) !== json_encode($brut)) ecrireNoteJson($db, 'secrets', $secrets);
        }
        // L'empreinte d'une scène de côté dont il ne reste rien (son dernier plan a été effacé) ne sert plus
        $gardees = $places;
        foreach ($dest as [$e, $s, $e2, $s2]) { unset($gardees["$e:$s"]); $gardees["$e2:$s2"] = [$e2, $s2]; }
        foreach (array_diff_key($notes('sb-reserve'), $gardees) as $cle => $_) $db->prepare('DELETE FROM analyse_notes WHERE cle = ?')->execute(["sb-reserve:$cle"]);
    }
    // Les Arcs rangent leurs scènes à l'intérieur de la note de chaque personnage (« épisode:scène »), avec le même rang que l'Analyse
    $arcs = [];
    $intrigues = $notes('intrigue');
    foreach ($db->query("SELECT cle, valeur FROM analyse_notes WHERE cle GLOB 'arc:*'")->fetchAll(PDO::FETCH_KEY_PAIR) as $cle => $v) {
        $note = json_decode((string)$v, true);
        foreach (is_array($note) ? $note : [] as $k => $_) {
            if (!preg_match('/^(\d+):(\d+)$/', (string)$k, $m) || !(isset($touches[(int)$m[1]]) || (int)$m[2] >= SB_RESERVE)) continue;
            $arcs[$cle] = $note;
            $intrigues["$m[1]:$m[2]"] = [(int)$m[1], (int)$m[2]];
        }
    }
    if ($intrigues) {
        $ea = $lireAvant('array_map', 'empreintesScenesAnalyse', $avant);
        $eb = array_map('empreintesScenesAnalyse', $apres);
        $vers = apparierScenes($ea, $eb, reserveScenes($db, 'intrigue-reserve', $intrigues));
        $lues = [];
        $fiche = function (int $e, int $s) use ($avant, $lireAvant, &$lues): array {
            $lues[$e] ??= trim((string)$avant[$e]) === '' ? [] : array_values($lireAvant('analyserTexte', (string)$avant[$e])['scenes'] ?? []);
            $slug = (string)($lues[$e][$s]['slugline'] ?? '');
            return [$slug, $slug];
        };
        $libre = fn(int $e, int $s): bool => !$db->query("SELECT 1 FROM analyse_notes WHERE cle = 'intrigue:$e:$s'")->fetchColumn();
        $dest = destinationsScenes($db, 'intrigue-reserve', $intrigues, $vers, $ea, $eb, $fiche, 'empreintesScenesAnalyse', $libre);
        deplacerNotesScenes($db, 'intrigue', $dest);
        $ou = [];
        foreach ($dest as [$e, $s, $e2, $s2]) $ou["$e:$s"] = "$e2:$s2";
        foreach ($ou ? $arcs : [] as $cle => $note) {
            $suite = [];
            foreach ($note as $k => $v) $suite[$ou[$k] ?? $k] = $v;
            if ($suite !== $note) ecrireNoteJson($db, $cle, $suite);
        }
    }
}

// Les scènes mises de côté, avec l'empreinte gardée ce jour-là : elles se reconnaissent même si elles reviennent un peu réécrites
function reserveScenes(PDO $db, string $genre, array $places): array {
    $reserve = [];
    $lire = $db->prepare('SELECT valeur FROM analyse_notes WHERE cle = ?');
    foreach ($places as [$e, $s]) {
        if ($s < SB_RESERVE) continue;
        $lire->execute(["$genre:$e:$s"]);
        $x = json_decode((string)$lire->fetchColumn(), true);
        $reserve[$e][$s] = is_array($x) && is_array($x['lignes'] ?? null) && is_string($x['sig'] ?? null) ? ['sig' => $x['sig'], 'titre' => (string)($x['titre'] ?? ''), 'lignes' => array_map('intval', $x['lignes']), 'n' => (int)($x['n'] ?? 0), 'mots' => is_array($x['mots'] ?? null) ? $x['mots'] : []] : ['sig' => '', 'titre' => '', 'lignes' => [], 'n' => 0, 'mots' => []];
    }
    return $reserve;
}

/**
 * Pour chaque place occupée, sa nouvelle place : la scène d'arrivée ; sinon la même scène, déjà collée dans un autre épisode ;
 * sinon la réserve, avec son empreinte, si la scène a disparu. Une place sans scène (laissée par une vieille version) y va aussi :
 * une autre scène pourrait prendre son rang.
 */
function destinationsScenes(PDO $db, string $genre, array $places, array $vers, array $avant, array $apres, callable $fiche, callable $lire, callable $libre): array {
    $dest = [];
    $prises = $places;
    foreach ($vers as $v) if ($v) $prises["$v[0]:$v[1]"] = $v;
    foreach ($places as $cle => [$e, $s]) {
        $v = $vers[$cle] ?? null;
        if ($s >= SB_RESERVE) {
            if ($v) $db->prepare('DELETE FROM analyse_notes WHERE cle = ?')->execute(["$genre:$cle"]);
        } elseif (!$v) {
            if (!isset($avant[$e])) continue;
            $x = $avant[$e][$s] ?? null;
            [$nom, $extrait] = $x ? $fiche($e, $s) : ['', ''];
            if ($x) $v = sceneAilleurs($db, $x, $extrait, array_keys($avant), array_column(array_filter($apres[$e] ?? [], fn($y) => $y['n'] > 0), null, 'sig'), $lire, fn($e2, $s2) => !isset($prises["$e2:$s2"]) && $libre($e2, $s2));
            if (!$v) {
                $x ??= ['sig' => '', 'titre' => '', 'lignes' => [], 'n' => 0, 'mots' => []];
                for ($rang = rangReserve($x['sig']); isset($prises["$e:$rang"]); $rang++);
                $v = [$e, $rang];
                $db->prepare('INSERT OR REPLACE INTO analyse_notes (cle, valeur) VALUES (?, ?)')->execute(["$genre:$e:$rang", json_encode(['nom' => $nom, 'lignes' => (object)$x['lignes'], 'mots' => (object)$x['mots']] + $x, JSON_UNESCAPED_UNICODE)]);
            }
            $prises["$v[0]:$v[1]"] = $v;
        }
        if ($v && $v !== [$e, $s]) $dest[] = [$e, $s, $v[0], $v[1]];
    }
    return $dest;
}

/**
 * Collée dans un autre épisode puis coupée ici : la même scène, encore sans rien, ailleurs dans le projet.
 * Si cet autre épisode a encore des scènes en commun avec celui-ci ($gardees), c'en est une copie de travail : rien n'a déménagé.
 */
function sceneAilleurs(PDO $db, array $empreinte, string $extrait, array $sauf, array $gardees, callable $lire, callable $libre): ?array {
    static $lus = [];
    // Le plus long passage sans signe que l'analyse réécrit (apostrophes, espaces insécables, retours à la ligne)
    $passages = preg_split("/['’\"\\x{00A0}\\x{202F}\\t\\n]+| {2,}/u", $extrait) ?: [];
    usort($passages, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $passage = trim($passages[0] ?? '');
    if (mb_strlen($passage) < 10) return null;
    $st = $db->prepare('SELECT id, texte_episode FROM episodes WHERE id NOT IN (' . (implode(',', array_map('intval', $sauf)) ?: '0') . ') AND instr(texte_episode, ?) > 0 ORDER BY id LIMIT 20');
    $st->execute([$passage]);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $texte]) {
        $scenes = $lus[(is_string($lire) ? $lire : '') . md5((string)$texte)] ??= $lire((string)$texte);
        foreach ($scenes as $e) if ($e['sig'] !== $empreinte['sig'] && isset($gardees[$e['sig']])) continue 2;
        foreach ($scenes as $j => $e) if ($e['sig'] === $empreinte['sig'] && $libre((int)$id, $j)) return [(int)$id, $j];
    }
    return null;
}

function deplacerScenes(PDO $db, array $dest): void {
    if (!$dest) return;
    if ($db->query("SELECT 1 FROM sqlite_master WHERE name = 'storyboard_plans'")->fetchColumn()) {
        // En deux temps, par des places provisoires : deux scènes échangées ne se mélangent pas
        foreach (['storyboard_plans', 'storyboard_sons'] as $table) {
            $maj = $db->prepare("UPDATE OR REPLACE $table SET episode_id = ?, scene = ? WHERE episode_id = ? AND scene = ?");
            foreach ($dest as $n => [$e, $s]) $maj->execute([-1 - $n, 0, $e, $s]);
            foreach ($dest as $n => [, , $e, $s]) $maj->execute([$e, $s, -1 - $n, 0]);
        }
    }
    deplacerNotesScenes($db, 'sb-sol', $dest);
}

function deplacerNotesScenes(PDO $db, string $prefixe, array $dest): void {
    $lire = $db->prepare('SELECT valeur FROM analyse_notes WHERE cle = ?');
    $suppr = $db->prepare('DELETE FROM analyse_notes WHERE cle = ?');
    $ajout = $db->prepare('INSERT OR REPLACE INTO analyse_notes (cle, valeur) VALUES (?, ?)');
    $valeurs = [];
    foreach ($dest as $n => [$e, $s]) {
        $lire->execute(["$prefixe:$e:$s"]);
        $v = $lire->fetchColumn();
        if ($v !== false) { $valeurs[$n] = $v; $suppr->execute(["$prefixe:$e:$s"]); }
    }
    foreach ($valeurs as $n => $v) $ajout->execute(["$prefixe:{$dest[$n][2]}:{$dest[$n][3]}", $v]);
}

function storyboardEpisode(PDO $db, int $epId): array {
    $st = $db->prepare('SELECT texte_episode FROM episodes WHERE id = ?');
    $st->execute([$epId]);
    $texte = (string)$st->fetchColumn();
    $plans = $db->prepare('SELECT * FROM storyboard_plans WHERE episode_id = ? ORDER BY scene, ordre, id');
    $plans->execute([$epId]);
    $plans = $plans->fetchAll();
    // Les plans d'une scène retirée du script : gardés, mais plus montrés
    $retires = count(array_filter($plans, fn($p) => (int)$p['scene'] >= SB_RESERVE));
    $plans = array_values(array_filter($plans, fn($p) => (int)$p['scene'] < SB_RESERVE));
    $sons = $db->prepare('SELECT scene, updated_at FROM storyboard_sons WHERE episode_id = ?');
    $sons->execute([$epId]);
    $voix = array_filter($sons->fetchAll(PDO::FETCH_KEY_PAIR), fn($s) => $s < SB_RESERVE, ARRAY_FILTER_USE_KEY);
    $scenes = trim($texte) === '' ? [] : scenesStoryboard($texte);
    $noms = array_values(array_unique(array_filter(array_merge(...array_map(fn($s) => array_column($s['lignes'], 'qui'), $scenes)))));
    return ['scenes' => $scenes, 'noms' => (object)aQuiReviennent($db, $noms), 'plans' => array_map('planStoryboard', $plans), 'retires' => $retires, 'cote' => scenesDeCote($db, $epId), 'sons' => $voix];
}

// Ce qui était attaché à une scène retirée du script, dans cet épisode d'abord, puis dans les autres
function scenesDeCote(PDO $db, int $epId): array {
    $cote = [];
    $ajouter = function (int $e, int $s, string $quoi, int $n = 1) use (&$cote) { $cote["$e:$s"] = ($cote["$e:$s"] ?? ['e' => $e, 'rang' => $s, 'plans' => 0, 'voix' => 0, 'sol' => 0]); $cote["$e:$s"][$quoi] += $n; };
    foreach ($db->query('SELECT episode_id, scene, COUNT(*) FROM storyboard_plans WHERE scene >= ' . SB_RESERVE . ' GROUP BY episode_id, scene')->fetchAll(PDO::FETCH_NUM) as [$e, $s, $n]) $ajouter((int)$e, (int)$s, 'plans', (int)$n);
    foreach ($db->query('SELECT episode_id, scene FROM storyboard_sons WHERE scene >= ' . SB_RESERVE)->fetchAll(PDO::FETCH_NUM) as [$e, $s]) $ajouter((int)$e, (int)$s, 'voix');
    foreach ($db->query("SELECT cle FROM analyse_notes WHERE cle GLOB 'sb-sol:*:[0-9][0-9][0-9][0-9][0-9][0-9][0-9]*'")->fetchAll(PDO::FETCH_COLUMN) as $c) if (preg_match('/^sb-sol:(\d+):(\d+)$/', $c, $m)) $ajouter((int)$m[1], (int)$m[2], 'sol');
    if (!$cote) return [];
    $codes = $db->query('SELECT e.id, s.numero, e.numero_episode FROM episodes e JOIN saisons s ON s.id = e.saison_id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_NUM);
    $lire = $db->prepare('SELECT valeur FROM analyse_notes WHERE cle = ?');
    foreach ($cote as &$c) {
        $lire->execute(["sb-reserve:$c[e]:$c[rang]"]);
        $c['nom'] = texteCorps((json_decode((string)$lire->fetchColumn(), true) ?: [])['nom'] ?? '');
        $c['episode'] = isset($codes[$c['e']]) ? array_map('intval', $codes[$c['e']]) : null;
    }
    unset($c);
    $cote = array_values(array_filter($cote, fn($c) => $c['episode'] !== null));
    usort($cote, fn($a, $b) => ($b['e'] === $epId) <=> ($a['e'] === $epId) ?: $a['episode'] <=> $b['episode'] ?: $a['rang'] <=> $b['rang']);
    return $cote;
}

// À la main : ce qui attendait va sur une scène du script. Une voix ou un plan au sol déjà là ne sont pas remplacés : l'ancien reste de côté
function rattacherScene(PDO $db, int $de, int $rang, int $epId, int $scene): void {
    if ($rang < SB_RESERVE) throw new RequeteInvalide('Cette scène n\'est pas de côté.');
    toutOuRien($db, function () use ($db, $de, $rang, $epId, $scene) {
        if (!in_array($scene, array_column(storyboardEpisode($db, $epId)['scenes'], 'i'), true)) throw new RequeteInvalide('Cette scène n\'est plus dans le script : rouvre l\'épisode.');
        $max = $db->prepare('SELECT COALESCE(MAX(ordre), -1) + 1 FROM storyboard_plans WHERE episode_id = ? AND scene = ?');
        $max->execute([$epId, $scene]);
        $db->prepare('UPDATE storyboard_plans SET episode_id = ?, scene = ?, ordre = ordre + ? WHERE episode_id = ? AND scene = ?')->execute([$epId, $scene, (int)$max->fetchColumn(), $de, $rang]);
        $db->prepare('UPDATE OR IGNORE storyboard_sons SET episode_id = ?, scene = ? WHERE episode_id = ? AND scene = ?')->execute([$epId, $scene, $de, $rang]);
        $db->prepare('UPDATE OR IGNORE analyse_notes SET cle = ? WHERE cle = ?')->execute(["sb-sol:$epId:$scene", "sb-sol:$de:$rang"]);
        $notes = lireNoteJson($db, 'secrets');
        $avant = json_encode($notes);
        $suivre = fn($q) => is_array($q) && (int)($q['ep'] ?? 0) === $de && (int)($q['i'] ?? 0) === $rang ? ['ep' => $epId, 'i' => $scene] : $q;
        foreach (is_array($notes['secrets'] ?? null) ? $notes['secrets'] : [] as $n => $s) {
            if (is_array($s['savent'] ?? null)) $notes['secrets'][$n]['savent'] = (object)array_map($suivre, $s['savent']);
            if (isset($s['public'])) $notes['secrets'][$n]['public'] = $suivre($s['public']);
        }
        if (json_encode($notes) !== $avant) ecrireNoteJson($db, 'secrets', $notes);
        if (!array_filter(scenesDeCote($db, $epId), fn($c) => $c['e'] === $de && $c['rang'] === $rang)) $db->prepare('DELETE FROM analyse_notes WHERE cle = ?')->execute(["sb-reserve:$de:$rang"]);
    });
}

// Un premier découpage : un plan d'ensemble, puis un plan sur chaque personnage qui prend la parole
function genererPlans(PDO $db, int $epId, int $scene): array {
    $scenes = storyboardEpisode($db, $epId)['scenes'];
    $s = array_values(array_filter($scenes, fn($x) => $x['i'] === $scene))[0] ?? null;
    if (!$s) return [];
    $max = $db->prepare('SELECT COALESCE(MAX(ordre), -1) FROM storyboard_plans WHERE episode_id = ? AND scene = ?');
    $max->execute([$epId, $scene]);
    $ordre = (int)$max->fetchColumn() + 1;
    $persos = array_values(array_unique(array_filter(array_column($s['lignes'], 'qui'), fn($q) => $q !== null)));
    $ajout = $db->prepare('INSERT INTO storyboard_plans (episode_id, scene, ordre, donnees) VALUES (?, ?, ?, ?)');
    $nouveaux = [['valeur' => 'PE', 'angle' => 'normal', 'mvt' => 'fixe', 'focale' => 24, 'duree' => 4, 'transition' => 'cut', 'axe' => 'A', 'persos' => array_slice($persos, 0, 4), 'ligne' => null, 'note' => 'Plan d\'installation']];
    $precedent = null;
    foreach ($s['lignes'] as $l) {
        if ($l['qui'] === null || $l['qui'] === $precedent) continue;
        $precedent = $l['qui'];
        $mots = preg_match_all('/\S+/u', $l['texte']);
        $nouveaux[] = ['valeur' => count($persos) > 2 ? 'PM' : 'PR', 'angle' => count($persos) === 2 ? 'epaule' : 'normal', 'mvt' => 'fixe', 'focale' => 50, 'duree' => max(2, (int)round($mots / 2.5)), 'transition' => 'cut', 'axe' => 'A', 'persos' => [$l['qui']], 'ligne' => $l['k'], 'extrait' => mb_substr($l['texte'], 0, 80)];
    }
    foreach ($nouveaux as $d) $ajout->execute([$epId, $scene, $ordre++, json_encode($d, JSON_UNESCAPED_UNICODE)]);
    return storyboardEpisode($db, $epId)['plans'];
}

function handleStoryboard(PDO $db, string $resource, string $method, array $body): void {
    assurerStoryboard($db);
    if ($resource === 'ecriture_sb_image' && $method === 'GET') {
        $st = $db->prepare('SELECT image FROM storyboard_plans WHERE id = ?');
        $st->execute([(int)($_GET['id'] ?? 0)]);
        $fichier = (string)$st->fetchColumn();
        $chemin = dossierStoryboard() . '/' . basename($fichier);
        if ($fichier === '' || !is_file($chemin)) { http_response_code(404); echo json_encode(['error' => 'Image introuvable']); return; }
        header('Content-Type: ' . (SB_TYPES_IMAGE[pathinfo($chemin, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
        header('Cache-Control: private, max-age=31536000');
        readfile($chemin);
        return;
    }
    if ($resource === 'ecriture_sb_son' && $method === 'GET') {
        $st = $db->prepare('SELECT fichier FROM storyboard_sons WHERE episode_id = ? AND scene = ?');
        $st->execute([(int)($_GET['episode_id'] ?? 0), (int)($_GET['scene'] ?? 0)]);
        $chemin = dossierStoryboard() . '/' . basename((string)$st->fetchColumn());
        if (!is_file($chemin)) { http_response_code(404); echo json_encode(['error' => 'Son introuvable']); return; }
        header('Content-Type: ' . (SB_TYPES_SON[pathinfo($chemin, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
        readfile($chemin);
        return;
    }
    // Tous les plans du projet, sans le détail : pour le suivi de production
    if ($resource === 'ecriture_sb_tous' && $method === 'GET') {
        $rows = $db->query('SELECT id, episode_id, scene, donnees, image FROM storyboard_plans WHERE episode_id IN (SELECT id FROM episodes) AND scene < ' . SB_RESERVE)->fetchAll();
        echo json_encode(array_map(function ($r) {
            $d = json_decode((string)$r['donnees'], true) ?: [];
            return ['e' => (int)$r['episode_id'], 's' => (int)$r['scene'], 'statut' => $d['statut'] ?? '', 'date' => $d['statut_date'] ?? '', 'image' => (bool)$r['image'], 'ref' => !empty($d['ref'])];
        }, $rows), JSON_UNESCAPED_UNICODE);
        return;
    }
    // Les fiches dessinées des personnages vivent hors des épisodes (episode_id = 0)
    if ($resource === 'ecriture_sb_fiches' && $method === 'GET') {
        echo json_encode(array_map('planStoryboard', $db->query('SELECT * FROM storyboard_plans WHERE episode_id = 0 ORDER BY ordre, id')->fetchAll()), JSON_UNESCAPED_UNICODE);
        return;
    }
    if ($method === 'GET') {
        echo json_encode(storyboardEpisode($db, (int)($_GET['episode_id'] ?? 0)), JSON_UNESCAPED_UNICODE);
        return;
    }
    $id = (int)($body['id'] ?? 0);
    $action = texteCorps($body['action'] ?? '');
    $retirerImage = function (int $id) use ($db): void {
        $st = $db->prepare('SELECT image FROM storyboard_plans WHERE id = ?');
        $st->execute([$id]);
        $ancien = (string)$st->fetchColumn();
        if ($ancien !== '') @unlink(dossierStoryboard() . '/' . basename($ancien));
    };
    switch ($action) {
        case 'enregistrer':
            $d = json_encode($body['d'] ?? (object)[], JSON_UNESCAPED_UNICODE);
            if ($id) {
                $db->prepare('UPDATE storyboard_plans SET donnees = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$d, $id]);
            } else {
                $epId = (int)($body['episode_id'] ?? 0);
                $scene = (int)($body['scene'] ?? 0);
                $max = $db->prepare('SELECT COALESCE(MAX(ordre), -1) FROM storyboard_plans WHERE episode_id = ? AND scene = ?');
                $max->execute([$epId, $scene]);
                $db->prepare('INSERT INTO storyboard_plans (episode_id, scene, ordre, donnees) VALUES (?, ?, ?, ?)')->execute([$epId, $scene, (int)$max->fetchColumn() + 1, $d]);
                $id = (int)$db->lastInsertId();
            }
            $st = $db->prepare('SELECT * FROM storyboard_plans WHERE id = ?');
            $st->execute([$id]);
            $plan = $st->fetch();
            if (!$plan) { http_response_code(404); echo json_encode(['error' => 'Plan introuvable']); return; }
            echo json_encode(planStoryboard($plan), JSON_UNESCAPED_UNICODE);
            return;
        case 'supprimer':
            $retirerImage($id);
            $db->prepare('DELETE FROM storyboard_plans WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            return;
        case 'ordonner':
            $maj = $db->prepare('UPDATE storyboard_plans SET ordre = ? WHERE id = ?');
            foreach (array_values((array)($body['ids'] ?? [])) as $n => $pid) $maj->execute([$n, (int)$pid]);
            echo json_encode(['ok' => true]);
            return;
        case 'rattacher':
            rattacherScene($db, (int)($body['de'] ?? 0), (int)($body['rang'] ?? 0), (int)($body['episode_id'] ?? 0), (int)($body['scene'] ?? 0));
            echo json_encode(storyboardEpisode($db, (int)$body['episode_id']), JSON_UNESCAPED_UNICODE);
            return;
        case 'generer':
            echo json_encode(['plans' => genererPlans($db, (int)($body['episode_id'] ?? 0), (int)($body['scene'] ?? 0))], JSON_UNESCAPED_UNICODE);
            return;
        case 'image':
            $existe = $db->prepare('SELECT 1 FROM storyboard_plans WHERE id = ?');
            $existe->execute([$id]);
            if (!$existe->fetchColumn()) { http_response_code(404); echo json_encode(['error' => 'Plan introuvable']); return; }
            $ext = array_search(texteCorps($body['type'] ?? ''), SB_TYPES_IMAGE, true);
            $octets = base64_decode(texteCorps($body['donnees'] ?? ''), true);
            if ($ext === false || $octets === false || $octets === '') { http_response_code(422); echo json_encode(['error' => 'Image illisible : PNG, JPEG ou WebP seulement.']); return; }
            if (strlen($octets) > SB_IMAGE_MAX) { http_response_code(422); echo json_encode(['error' => 'Image trop lourde (8 Mo au plus).']); return; }
            if (@getimagesizefromstring($octets) === false) { http_response_code(422); echo json_encode(['error' => 'Ce fichier n\'est pas une image.']); return; }
            $nom = "plan-$id-" . bin2hex(random_bytes(4)) . ".$ext";
            ecrireMedia(dossierStoryboard() . "/$nom", $octets);
            $st = $db->prepare('SELECT image FROM storyboard_plans WHERE id = ?');
            $st->execute([$id]);
            $ancien = (string)$st->fetchColumn();
            $db->prepare('UPDATE storyboard_plans SET image = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$nom, $id]);
            if ($ancien !== '') @unlink(dossierStoryboard() . '/' . basename($ancien));
            $st = $db->prepare('SELECT * FROM storyboard_plans WHERE id = ?');
            $st->execute([$id]);
            echo json_encode(planStoryboard($st->fetch()), JSON_UNESCAPED_UNICODE);
            return;
        case 'son':
            $epId = (int)($body['episode_id'] ?? 0);
            $scene = (int)($body['scene'] ?? 0);
            $type = preg_replace('/;.*$/', '', texteCorps($body['type'] ?? ''));
            $ext = array_search($type, SB_TYPES_SON, true);
            $octets = base64_decode(texteCorps($body['donnees'] ?? ''), true);
            if ($ext === false || $octets === false || $octets === '') { http_response_code(422); echo json_encode(['error' => 'Son illisible.']); return; }
            if (strlen($octets) > SB_SON_MAX) { http_response_code(422); echo json_encode(['error' => 'Enregistrement trop long (30 Mo au plus).']); return; }
            $st = $db->prepare('SELECT fichier FROM storyboard_sons WHERE episode_id = ? AND scene = ?');
            $st->execute([$epId, $scene]);
            $ancien = (string)$st->fetchColumn();
            $nom = "voix-$epId-$scene-" . bin2hex(random_bytes(4)) . ".$ext";
            ecrireMedia(dossierStoryboard() . "/$nom", $octets);
            $db->prepare('INSERT OR REPLACE INTO storyboard_sons (episode_id, scene, fichier, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)')->execute([$epId, $scene, $nom]);
            if ($ancien !== '') @unlink(dossierStoryboard() . '/' . basename($ancien));
            echo json_encode(['ok' => true, 'maj' => date('Y-m-d H:i:s')]);
            return;
        case 'sans_son':
            $st = $db->prepare('SELECT fichier FROM storyboard_sons WHERE episode_id = ? AND scene = ?');
            $st->execute([(int)($body['episode_id'] ?? 0), (int)($body['scene'] ?? 0)]);
            if ($ancien = $st->fetchColumn()) @unlink(dossierStoryboard() . '/' . basename($ancien));
            $db->prepare('DELETE FROM storyboard_sons WHERE episode_id = ? AND scene = ?')->execute([(int)($body['episode_id'] ?? 0), (int)($body['scene'] ?? 0)]);
            echo json_encode(['ok' => true]);
            return;
        case 'sans_image':
            $retirerImage($id);
            $db->prepare('UPDATE storyboard_plans SET image = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            return;
    }
    http_response_code(404);
    echo json_encode(['error' => 'Action inconnue']);
}
