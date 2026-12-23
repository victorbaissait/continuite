<?php
// api/db.php — Connexion et initialisation de la base SQLite

/**
 * Lire une seule ligne (fetch, fetchColumn) laisse la lecture ouverte tant que personne ne la ferme. La base refuse alors
 * aussitôt (« database is locked »), sans attendre son tour, l'écriture qui suit si un autre enregistrement est passé
 * entre-temps. Ici, une ligne lue referme la lecture : pour parcourir plusieurs lignes, foreach ou fetchAll.
 */
class LectureUneLigne extends PDOStatement {
    protected function __construct() {}

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        $ligne = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        $this->closeCursor();
        return $ligne;
    }

    public function fetchColumn(int $column = 0): mixed {
        $valeur = parent::fetchColumn($column);
        $this->closeCursor();
        return $valeur;
    }
}

function getDB(): PDO {
    $pdo = new PDO('sqlite:' . DB_PATH);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [LectureUneLigne::class]);
    // Plusieurs requêtes arrivent ensemble (l'app de bureau en traite plusieurs à la fois) : on attend son tour
    $pdo->exec('PRAGMA busy_timeout = 20000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    // En WAL, une coupure ne peut pas abîmer la base ; attendre le disque à chaque ligne rendait l'import très lent
    $pdo->exec('PRAGMA synchronous = NORMAL');

    mettreAJourSchema($pdo, DB_PATH);
    return $pdo;
}

/**
 * Commence une écriture en plusieurs étapes en prenant tout de suite la main sur la base. Une transaction qui lit d'abord
 * et n'écrit qu'ensuite échoue aussitôt (« database is locked ») si un autre enregistrement est passé entre-temps.
 */
function debuterEcriture(PDO $db): void {
    $db->beginTransaction();
    try {
        $db->exec('UPDATE app_meta SET value = value WHERE key = \'\'');
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// Tout ou rien : si une étape échoue, rien n'est à moitié enregistré. Dans une écriture déjà commencée, on s'y joint.
function toutOuRien(PDO $db, callable $faire) {
    if ($db->inTransaction()) return $faire();
    debuterEcriture($db);
    try {
        $r = $faire();
        $db->commit();
        return $r;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// L'empreinte du code qui décrit la base : quand un fichier de l'API change, les migrations repassent une fois
function versionSchema(): string {
    static $v = null;
    if ($v === null) {
        $t = '';
        foreach (glob(__DIR__ . '/*.php') ?: [] as $f) $t .= basename($f) . filemtime($f) . filesize($f);
        $v = md5($t);
    }
    return $v;
}

// Structure et migrations : une seule fois par version du code, et un seul processus à la fois.
// Avant, elles tournaient à chaque requête : deux requêtes simultanées ajoutaient la même colonne ensemble.
function mettreAJourSchema(PDO $pdo, string $chemin): void {
    $aJour = function () use ($pdo): bool {
        try { return $pdo->query("SELECT value FROM app_meta WHERE key = 'schema_version'")->fetchColumn() === versionSchema(); }
        catch (Throwable $e) { return false; }
    };
    if ($aJour()) return;
    $verrou = fopen($chemin . '.verrou', 'c');
    if ($verrou) flock($verrou, LOCK_EX);
    try {
        if ($aJour()) return;
        // Le mode WAL reste acquis une fois posé ; deux processus qui le posent ensemble se gênent
        $pdo->exec('PRAGMA journal_mode = WAL');
        // Une base neuve se reconnaît à ses tables, pas à son fichier : la liste des projets peut avoir créé un fichier vide
        preparerSchema($pdo);
        migrateSchema($pdo);
        // Les structures que les routes ajoutaient elles-mêmes, à chaque requête : ici une seule fois
        foreach (['ensureEpisodesSchema', 'ensureFriseSchema', 'ensurePersonnageEditorialSchema', 'ensureBibleNotes', 'ensurePromessesNarratives', 'ensureAnalyseNotes', 'ensureStatsTablesBackfilled'] as $f) {
            if (function_exists($f)) $f($pdo);
        }
        assainirBase($pdo);
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (key TEXT PRIMARY KEY, value TEXT)');
        $pdo->prepare("INSERT OR REPLACE INTO app_meta (key, value) VALUES ('schema_version', ?)")->execute([versionSchema()]);
    } finally {
        if ($verrou) { flock($verrou, LOCK_UN); fclose($verrou); }
    }
}

// Une couleur va telle quelle dans la page : jamais de guillemet, de chevron ni d'adresse
const COULEUR_SURE = '/^[\p{L}\p{N}#(),.% -]{0,60}$/u';

// Un nom seul sur sa ligne, en capitales : « PAUL », « ŒDIPE », « M. DUPONT ». Le même motif est dans assets/js/api.js
const TITRES_NOM = "(?:(?:LE |LA |L')?(?:MMES|MME|MM|MLLE|MRS|MR|MS|M|DR|PR|ME|STE|ST)\\.\\s*)?";
const NOM_CAPITALES = TITRES_NOM . "\\p{Lu}[\\p{Lu}\\s'\\-\\d]{0,35}";
// Un en-tête de scène : « INT. », « EXT. », « INT/EXT. », « I/E. », même numéroté (« 12. INT. », « SÉQ. 12 - INT. »). Le même motif est dans assets/js/api.js
const NUMERO_SCENE = '(?:(?:S[ÉE]Q(?:UENCE)?|SC[ÈE]NE)\\.?\\s*)?\\d{1,4}[A-Z]?\\s*[.):\\-–—]*\\s*';
const INT_EXT = '(?:(?:INT|EXT)\\.?\\s*[\\/-]\\s*(?:INT|EXT)(?!\\p{L})\\.?|I\\s*\\/\\s*E(?!\\p{L})\\.?|(?:INT|EXT)(?:\\.|(?=[\\s:–—-]|$)))';
const EN_TETE = '/^(?:' . NUMERO_SCENE . ')?' . INT_EXT . '/iu';
// Et devant sa réplique : « PAUL : Bonjour » (repliqueEnLigne)
const NOM_EN_LIGNE = TITRES_NOM . "\\p{Lu}[\\p{L}\\s'\\-]{0,25}(?:(?<=\\p{L})\\s?\\d{1,2})?";

// Le jour qu'il est chez l'utilisateur. PHP compte en temps universel : après minuit, il en serait encore à la veille
function aujourdhui(): string {
    static $jour = null;
    return $jour ??= (string)(new PDO('sqlite::memory:'))->query("SELECT date('now', 'localtime')")->fetchColumn();
}

function dateReelle($valeur): ?DateTime {
    if (!is_string($valeur) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valeur, $m)) return null;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? new DateTime($valeur) : null;
}

/**
 * Une base peut venir de n'importe où (projet reçu, vieille version). SQLite accepte du texte dans une colonne de nombres :
 * on n'y laisse rien qui puisse devenir du code dans la page, et un script au mauvais encodage redevient lisible.
 * Ce qui est ordinaire (« 30 environ » dans un âge) n'est pas touché.
 */
// Ces colonnes sont des nombres, quel que soit le type annoncé par le fichier reçu : la page les affiche tels quels
const COLONNES_NOMBRES = ['age', 'arc_partie', 'arc_total', 'avancement', 'duree_estimee_min', 'duree_min', 'mots', 'numero', 'numero_episode', 'ordre', 'position', 'present', 'scene', 'scene_index', 'taille', 'note_generale'];

// Un projet n'a ni déclencheur ni vue : ceux d'un fichier reçu n'ont rien à faire ici, et s'en vont avant toute lecture
function retirerVues(PDO $pdo): void {
    foreach ($pdo->query("SELECT type, name FROM sqlite_master WHERE type IN ('trigger', 'view')")->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $pdo->exec("DROP {$o['type']} \"" . str_replace('"', '""', $o['name']) . '"');
    }
}

function assainirBase(PDO $pdo): void {
    $q = fn($n) => '"' . str_replace('"', '""', $n) . '"';
    // Les signes qui sortiraient d'un champ de la page s'en vont, les mots restent : « vers l'été 1980 » devient « vers l’été 1980 »
    $sansSignes = fn($col) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($col, '''', '’'), '\"', ''), '<', ''), '>', ''), '&', ''), ';', ''), '`', '')";
    $aRelire = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        foreach ($pdo->query('PRAGMA table_info(' . $q($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $col = $q($c['name']);
            $nombre = in_array(strtolower($c['name']), COLONNES_NOMBRES, true) || preg_match('/^(nb_|est_)|(^|_)id$/i', $c['name']) || ($table === 'lecteur_episodes' && $c['name'] === 'note');
            if (preg_match('/^date(_|$)|_date$/i', $c['name'])) {
                $pdo->exec('UPDATE OR IGNORE ' . $q($table) . " SET $col = " . $sansSignes($col) . " WHERE $col GLOB '*[\"''<>&;`]*'");
            } elseif (preg_match('/^couleur/i', $c['name'])) {
                $pdo->exec('UPDATE ' . $q($table) . " SET $col = '#888888' WHERE $col GLOB '*[\"''<>&;:{}/\\`]*'");
            } elseif (!$nombre && preg_match('/TEXT|CHAR|CLOB/i', (string)$c['type'])) {
                // Des accents écrits en deux signes : un même nom doit s'écrire partout pareil
                $lignes = $pdo->query('SELECT rowid, ' . $col . ' FROM ' . $q($table) . " WHERE $col GLOB '*[" . mb_chr(0x300) . '-' . mb_chr(0x36F) . "]*'")->fetchAll(PDO::FETCH_NUM);
                $entier = $lignes ? $pdo->prepare('UPDATE OR IGNORE ' . $q($table) . " SET $col = ? WHERE rowid = ?") : null;
                foreach ($lignes as [$id, $t]) {
                    $n = accentsEntiers((string)$t);
                    if ($n === (string)$t) continue;
                    $entier->execute([$n, $id]);
                    if ($table === 'episodes' && $c['name'] === 'texte_episode') $aRelire[] = (int)$id;
                }
            } elseif ($nombre || preg_match('/INT|REAL|NUM|FLOA|DOUB/i', (string)$c['type'])) {
                $ou = preg_match('/(^|_)id$/i', $c['name']) ? '' : " AND $col GLOB '*[\"''<>&;`]*'";
                $pdo->exec('UPDATE OR IGNORE ' . $q($table) . " SET $col = " . ($c['name'] === 'age' ? $sansSignes($col) : "CAST($col AS NUMERIC)") . " WHERE typeof($col) IN ('text', 'blob')$ou");
            }
        }
    }
    $maj = $pdo->prepare('UPDATE episodes SET texte_episode = ? WHERE id = ?');
    $autre = null;
    foreach ($pdo->query('SELECT id FROM episodes WHERE texte_episode IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $texte = (string)$pdo->query('SELECT CAST(texte_episode AS BLOB) FROM episodes WHERE id = ' . (int)$id)->fetchColumn();
        if (mb_check_encoding($texte, 'UTF-8')) continue;
        $lu = texteLisible($texte);
        // Un signe abîmé dans un texte sain : une seule lecture possible
        if (reparerUtf8($texte) === null) {
            // L'encodage d'origine se devine : l'autre lecture attend dans les Versions, au cas où
            $seconde = texteLisible($lu === texteLisible(depuisMacRoman($texte)) ? mb_convert_encoding($texte, 'UTF-8', 'Windows-1252') : depuisMacRoman($texte));
            if ($autre === null) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS brouillon_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, episode_id INTEGER NOT NULL, texte TEXT NOT NULL, motif TEXT NOT NULL, mots INTEGER NOT NULL, cree_le TEXT NOT NULL DEFAULT (datetime('now', 'localtime')))");
                $autre = $pdo->prepare('INSERT INTO brouillon_versions (episode_id, texte, motif, mots) VALUES (?, ?, ?, ?)');
            }
            $autre->execute([$id, $seconde, 'Même texte, accents lus autrement', preg_match_all('/\p{L}+/u', $seconde)]);
        }
        $maj->execute([$lu, $id]);
        $aRelire[] = (int)$id;
    }
    if (!$aRelire) return;
    // Leurs répliques ont été comptées sur le texte d'avant : à recompter à la prochaine ouverture (relireScripts)
    $pdo->exec('CREATE TABLE IF NOT EXISTS app_meta (key TEXT PRIMARY KEY, value TEXT)');
    $pdo->prepare("INSERT OR REPLACE INTO app_meta (key, value) VALUES ('scripts_a_relire', ?)")->execute([json_encode(array_values(array_unique($aRelire)))]);
}

// Les scripts réparés par assainirBase sont relus une fois ; tous le sont quand la façon de lire a changé (LECTURE)
function relireScripts(PDO $db): void {
    $meta = fn(string $cle) => (string)$db->query('SELECT value FROM app_meta WHERE key = ' . $db->quote($cle))->fetchColumn();
    $lire = fn() => json_decode($meta('scripts_a_relire'), true);
    $fini = fn(): bool => !$lire() && (int)$meta('lecture') >= LECTURE;
    if ($fini()) return;
    @set_time_limit(180);
    // Une requête à la fois : les suivantes attendent, puis trouvent le travail fait
    $verrou = fopen(DB_PATH . '.verrou', 'c');
    if ($verrou) flock($verrou, LOCK_EX);
    try {
        if ($fini()) return;
        if ((int)$meta('lecture') < LECTURE && $db->query("SELECT 1 FROM episodes WHERE TRIM(COALESCE(texte_episode, '')) <> '' LIMIT 1")->fetchColumn()) {
            // Des notes et des plans vont changer de scène : le projet d'avant reste dans les sauvegardes
            try { copieAvantSuppression($db); } catch (Throwable $e) { error_log("Pas de copie avant la relecture : $e"); }
        }
        contexteNoms($db);
        toutOuRien($db, function () use ($db, $lire, $meta) {
            $texte = $db->prepare('SELECT texte_episode FROM episodes WHERE id = ?');
            foreach ($lire() ?: [] as $id) {
                $texte->execute([(int)$id]);
                $t = (string)$texte->fetchColumn();
                if (trim($t) === '') continue;
                // Un script qui ne se relit pas garde ses anciens chiffres : il ne doit pas empêcher d'ouvrir le projet
                try { enregistrerScriptEpisode($db, (int)$id, $t); }
                catch (Throwable $e) { if (panneBase($e)) throw $e; error_log("Script $id non relu : $e"); }
            }
            $db->exec("DELETE FROM app_meta WHERE key = 'scripts_a_relire'");
            if ((int)$meta('lecture') < LECTURE) {
                adopterLecture($db);
                $db->prepare("INSERT OR REPLACE INTO app_meta (key, value) VALUES ('lecture', ?)")->execute([LECTURE]);
            }
        });
    } finally {
        if ($verrou) { flock($verrou, LOCK_UN); fclose($verrou); }
    }
}

// La façon de lire un script a changé : à augmenter quand analyserTexte() ou lireLignesEpisode() comptent autrement
const LECTURE = 2;

// Le dernier jet : « Terminé » dans la fiche d'un épisode, « Final » dans les projets où l'édition groupée l'a noté ainsi
const JETS_FINIS = ['Terminé', 'Final'];

/**
 * Une seule fois par projet : « INT/EXT. VOITURE », « 12. INT. SALON » n'ouvraient pas de scène avant la version 0.1.2, et une scène
 * où seul « M. DUPONT » parle ne comptait pas. Tous les scripts sont relus ; là où les scènes ne sont plus les mêmes, leurs plans,
 * notes, intrigues et secrets passent au nouveau rang de leur scène.
 */
function adopterLecture(PDO $db): void {
    // Les scènes du storyboard, celles que compte l'analyse et, dans une série (où une scène muette n'y est pas), celles où quelqu'un parle
    $scenes = function (string $t, bool $ancienne): array {
        ancienneLecture($ancienne);
        try {
            $s = scenesStoryboard($t);
            $parlees = PROJET_TYPE === 'serie' ? array_filter($s, fn($x) => array_filter(array_column($x['lignes'], 'qui'), fn($q) => $q !== null)) : [];
            return [array_column($s, 'slug', 'i'), array_column($parlees, 'i'), array_column(analyserTexte($t)['scenes'], 'slugline')];
        } finally { ancienneLecture(false); }
    };
    foreach ($db->query("SELECT id FROM episodes WHERE TRIM(COALESCE(texte_episode, '')) <> ''")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $avant = (string)$db->query('SELECT texte_episode FROM episodes WHERE id = ' . (int)$id)->fetchColumn();
        // Un script reçu avant avec des fins de ligne ou des signes invisibles d'un autre logiciel est repris au passage
        $t = preg_match(SIGNES_ETRANGERS, $avant) ? texteLisible($avant) : $avant;
        try {
            suiviSuspendu(true);
            garderScriptEpisode($db, (int)$id, $t, analyserTexte($t));
            suiviSuspendu(false);
            if ($scenes($avant, true) !== $scenes($t, false)) suivreScenes($db, [(int)$id => $avant], [(int)$id => $t], true);
        } catch (Throwable $e) {
            if (panneBase($e)) throw $e;
            error_log("Script $id non relu : $e");
        } finally {
            suiviSuspendu(false);
        }
    }
    // Un brouillon collé depuis Pages : plusieurs lignes à l'écran, une seule pour l'app
    ensureAnalyseNotes($db);
    $maj = $db->prepare('UPDATE analyse_notes SET valeur = ? WHERE cle = ?');
    foreach ($db->query("SELECT cle, valeur FROM analyse_notes WHERE cle GLOB 'brouillon:*'")->fetchAll(PDO::FETCH_ASSOC) as $n) {
        if (preg_match(SIGNES_ETRANGERS, (string)$n['valeur'])) $maj->execute([texteLisible((string)$n['valeur']), $n['cle']]);
    }
}

/**
 * Un accent peut s'écrire en un signe (« é ») ou en deux (« e » suivi de l'accent), comme dans un texte copié d'un PDF ou un nom de
 * fichier du Mac. À l'écran c'est pareil, mais « ANDRÉ » ne serait plus reconnu : l'app garde toujours la forme en un signe.
 */
function accentsEntiers(string $t): string {
    if (!preg_match('/\xCC[\x80-\xBF]|\xCD[\x80-\xAF]/', $t)) return $t;
    static $table = null;
    if ($table === null) {
        $table = [];
        foreach ([
            0x300 => ['AEIOUNWYaeiounwy', 'ÀÈÌÒÙǸẀỲàèìòùǹẁỳ'], 0x301 => ['AEIOUYCLNRSZaeiouyclnrsz', 'ÁÉÍÓÚÝĆĹŃŔŚŹáéíóúýćĺńŕśź'],
            0x302 => ['AEIOUCGHJSWYaeioucghjswy', 'ÂÊÎÔÛĈĜĤĴŜŴŶâêîôûĉĝĥĵŝŵŷ'], 0x303 => ['ANOIUanoiu', 'ÃÑÕĨŨãñõĩũ'],
            0x304 => ['AEIOUaeiou', 'ĀĒĪŌŪāēīōū'], 0x306 => ['AGUagu', 'ĂĞŬăğŭ'], 0x307 => ['CEGIZcegz', 'ĊĖĠİŻċėġż'],
            0x308 => ['AEIOUYaeiouy', 'ÄËÏÖÜŸäëïöüÿ'], 0x30A => ['AUau', 'ÅŮåů'], 0x30B => ['OUou', 'ŐŰőű'],
            0x30C => ['CDENRSTZcdenrstz', 'ČĎĚŇŘŠŤŽčďěňřšťž'], 0x327 => ['CGKLNRSTcgklnrst', 'ÇĢĶĻŅŖŞŢçģķļņŗşţ'], 0x328 => ['AEIUaeiu', 'ĄĘĮŲąęįų'],
        ] as $signe => [$lettres, $entieres]) {
            foreach (mb_str_split($entieres) as $i => $e) $table[$lettres[$i] . mb_chr($signe)] = $e;
        }
    }
    return preg_replace_callback('/[A-Za-z](?:\xCC[\x80-\xBF]|\xCD[\x80-\xAF])/', fn($m) => $table[$m[0]] ?? $m[0], $t) ?? $t;
}

// Ce que texteLisible retire ou remplace dans un texte en UTF-8, hors fins de ligne de Windows : utile pour ne reprendre que les scripts concernés
const SIGNES_ETRANGERS = '/[\x00\x0B\x0C]|\xC2[\x80-\x9F\xAD]|\xE2\x80[\x8B\xA8\xA9]|\xE2\x81[\xA0\xA3]|\xEF\xAC[\x80-\x86]|\xEF\xBB\xBF/';

/**
 * Un texte venu d'ailleurs, tel que l'app le garde. Toujours en UTF-8 : un seul octet de travers rendrait l'épisode et l'analyse illisibles.
 * Une seule façon d'aller à la ligne (Windows, vieux Mac, Maj+Entrée dans Pages, saut de page d'un PDF converti) : sinon un script semble changé, ou tient sur une ligne.
 * Sans signe invisible (césure, espace nul) ni lettres collées (« ﬁ ») : ils couperaient un mot ou un nom en deux. Même règle que textePropre dans assets/js/api.js
 */
function texteLisible(string $texte): string {
    if (str_starts_with($texte, "\xFF\xFE") || str_starts_with($texte, "\xFE\xFF")) $texte = mb_convert_encoding(substr($texte, 2), 'UTF-8', $texte[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
    elseif (!mb_check_encoding($texte, 'UTF-8')) $texte = reparerUtf8($texte) ?? depuisAncienEncodage($texte);
    $texte = str_replace(["\0", "\u{AD}", "\u{200B}", "\u{2060}", "\u{2063}", "\u{FEFF}"], '', $texte);
    $texte = str_replace(["\r\n", "\r", "\v", "\u{2028}", "\u{2029}", "\n\f", "\f\n", "\f"], "\n", $texte);
    $texte = str_replace(['ﬀ', 'ﬁ', 'ﬂ', 'ﬃ', 'ﬄ', 'ﬅ', 'ﬆ'], ['ff', 'fi', 'fl', 'ffi', 'ffl', 'st', 'st'], $texte);
    // « ’ » ou « … » de Windows recopiés sans conversion : des signes qui ne s'affichent pas
    $texte = preg_replace_callback('/\xC2([\x80-\x9F])/', fn($m) => str_contains("\x81\x8D\x8F\x90\x9D", $m[1]) ? '' : mb_convert_encoding($m[1], 'UTF-8', 'Windows-1252'), $texte) ?? $texte;
    return accentsEntiers($texte);
}

// Un fichier coupé au milieu d'un signe, un octet étranger collé dedans : le reste est de l'UTF-8, et n'a pas à en souffrir
function reparerUtf8(string $o): ?string {
    $signe = '[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';
    $bons = preg_match_all("/$signe/", $o);
    if ($bons <= preg_match_all('/[\x80-\xFF]/', (string)preg_replace("/$signe/", '', $o))) return null;
    // Le dernier signe, s'il est coupé, est perdu ; un octet isolé se lit comme du Windows
    $o = preg_replace('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})$/D', '', $o);
    return preg_replace_callback("/($signe)|[\x80-\xFF]/", fn($m) => isset($m[1]) ? $m[0] : mb_convert_encoding($m[0], 'UTF-8', 'Windows-1252'), $o);
}

// Windows-1252 le plus souvent ; les vieux logiciels Mac écrivaient en MacRoman, où « é » est un autre octet
function depuisAncienEncodage(string $o): string {
    // Des octets que Windows n'emploie pas, ou qui n'auraient pas de sens à cette place (« Ž » au milieu de minuscules)
    $mac = preg_match_all('/[\x81\x88\x8D\x8F\x90\x9D]|[\x8A\x8E\x9F\xD5](?=[a-z])|(?<=[a-z])[\x8A\x8E\x9F]|\x83(?=[A-Z])|(?<=[A-Z])\x83/', $o);
    $win = preg_match_all('/[\xE9\xE8\xE0\xEA\xF9\xE7\xF4\xFB\xEE\xE2\x92]/', $o);
    return $mac > $win ? depuisMacRoman($o) : mb_convert_encoding($o, 'UTF-8', 'Windows-1252');
}

function depuisMacRoman(string $o): string {
    static $table = null;
    $table ??= mb_str_split("ÄÅÇÉÑÖÜáàâäãåçéèêëíìîïñóòôöõúùûü†°¢£§•¶ß®©™´¨≠ÆØ∞±≤≥¥µ∂∑∏π∫ªºΩæø¿¡¬√ƒ≈∆«»…\u{00A0}ÀÃÕŒœ–—“”‘’÷◊ÿŸ⁄€‹›ﬁﬂ‡·‚„‰ÂÊÁËÈÍÎÏÌÓÔ\u{F8FF}ÒÚÛÙıˆ˜¯˘˙˚¸˝˛ˇ");
    return preg_replace_callback('/[\x80-\xFF]/', fn($m) => $table[ord($m[0]) - 128] ?? '', $o);
}

function migrateSchema(PDO $pdo): void {
    // lieux : est_principal + nom_affichage + première apparition
    $cols = array_column($pdo->query("PRAGMA table_info(lieux)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('est_principal', $cols))  $pdo->exec("ALTER TABLE lieux ADD COLUMN est_principal INTEGER DEFAULT 0");
    if (!in_array('nom_affichage', $cols))  $pdo->exec("ALTER TABLE lieux ADD COLUMN nom_affichage TEXT");
    $colsE = array_column($pdo->query("PRAGMA table_info(episodes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    // Colonnes ajoutées à la main sur les premières bases : une base neuve les reçoit aussi
    foreach (['titre_fr' => 'TEXT', 'resume' => 'TEXT'] as $colonne => $type) {
        if (!in_array($colonne, $colsE)) $pdo->exec("ALTER TABLE episodes ADD COLUMN $colonne $type");
    }
    foreach (['etat_episode' => 'TEXT DEFAULT NULL', 'date_debut_ecriture' => 'TEXT DEFAULT NULL', 'date_debut_qual' => "TEXT DEFAULT 'exacte'", 'date_fin_ecriture' => 'TEXT DEFAULT NULL', 'date_fin_qual' => "TEXT DEFAULT 'exacte'"] as $colonne => $type) {
        if (!in_array($colonne, $colsE)) $pdo->exec("ALTER TABLE episodes ADD COLUMN $colonne $type");
    }

    if (!in_array('premiere_apparition_episode_id', $cols))  $pdo->exec("ALTER TABLE lieux ADD COLUMN premiere_apparition_episode_id INTEGER DEFAULT NULL REFERENCES episodes(id) ON DELETE SET NULL");

    // personnages : nom_affichage
    $colsP = array_column($pdo->query("PRAGMA table_info(personnages)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('nom_affichage', $colsP)) $pdo->exec("ALTER TABLE personnages ADD COLUMN nom_affichage TEXT");
    if (!in_array('est_recurrent', $colsP)) $pdo->exec("ALTER TABLE personnages ADD COLUMN est_recurrent INTEGER DEFAULT 0");

    ensureStatsTables($pdo);
    // Les groupes de trois à huit personnages n'ont jamais été lus : ils pouvaient peser plus que tout le reste
    $pdo->exec('DELETE FROM episode_stat_copresences WHERE taille > 2');
    ensureLecteursTables($pdo);
    ensureNomsRegles($pdo);
    ensureAnalyseNotes($pdo);
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS episode_intrigues (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            lettre TEXT NOT NULL,
            texte TEXT NOT NULL,
            PRIMARY KEY (episode_id, lettre)
        )
    ');
    ensureIndexes($pdo);
}

function ensureLecteursTables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS lecteurs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nom TEXT NOT NULL,
            email TEXT,
            telephone TEXT,
            est_prioritaire INTEGER NOT NULL DEFAULT 0,
            priorite TEXT NOT NULL DEFAULT 'À voir',
            ordre INTEGER NOT NULL DEFAULT 0,
            note_generale REAL,
            commentaire_general TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS lecteur_episodes (
            lecteur_id INTEGER NOT NULL REFERENCES lecteurs(id) ON DELETE CASCADE,
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            envoye_le TEXT DEFAULT CURRENT_DATE,
            note REAL,
            commentaire TEXT,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (lecteur_id, episode_id)
        );

        CREATE TABLE IF NOT EXISTS lecteur_episode_critiques (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lecteur_id INTEGER NOT NULL REFERENCES lecteurs(id) ON DELETE CASCADE,
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            critere TEXT NOT NULL,
            tonalite TEXT NOT NULL CHECK(tonalite IN ('positif', 'neutre', 'negatif')),
            commentaire TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS lecteur_critiques_generales (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lecteur_id INTEGER NOT NULL REFERENCES lecteurs(id) ON DELETE CASCADE,
            critere TEXT NOT NULL,
            tonalite TEXT NOT NULL CHECK(tonalite IN ('positif', 'neutre', 'negatif')),
            commentaire TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $cols = array_column($pdo->query("PRAGMA table_info(lecteurs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('telephone', $cols)) $pdo->exec("ALTER TABLE lecteurs ADD COLUMN telephone TEXT");
    if (!in_array('priorite', $cols)) {
        $pdo->exec("ALTER TABLE lecteurs ADD COLUMN priorite TEXT NOT NULL DEFAULT 'À voir'");
        $pdo->exec("UPDATE lecteurs SET priorite = CASE WHEN est_prioritaire = 1 THEN 'Prioritaire' ELSE 'À voir' END");
    }
    if (!in_array('ordre', $cols)) $pdo->exec("ALTER TABLE lecteurs ADD COLUMN ordre INTEGER NOT NULL DEFAULT 0");
    // L'empreinte du script envoyé : pour savoir s'il a changé depuis que le lecteur l'a reçu
    $colsEp = array_column($pdo->query("PRAGMA table_info(lecteur_episodes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('empreinte', $colsEp)) $pdo->exec("ALTER TABLE lecteur_episodes ADD COLUMN empreinte TEXT");
}

function ensureStatsTables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS episode_stat_personnages (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            nom TEXT NOT NULL,
            nb_repliques INTEGER DEFAULT 0,
            nb_mots INTEGER DEFAULT 0,
            type TEXT,
            PRIMARY KEY (episode_id, nom)
        );

        CREATE TABLE IF NOT EXISTS episode_stat_lieux (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            lieu_id INTEGER NOT NULL REFERENCES lieux(id) ON DELETE CASCADE,
            nom TEXT,
            nb_scenes INTEGER DEFAULT 0,
            nb_repliques INTEGER DEFAULT 0,
            nb_mots INTEGER DEFAULT 0,
            duree_min INTEGER DEFAULT 0,
            personnages_json TEXT,
            PRIMARY KEY (episode_id, lieu_id)
        );

        CREATE TABLE IF NOT EXISTS episode_stat_scenes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            scene_index INTEGER NOT NULL,
            lieu_raw TEXT,
            slugline TEXT,
            nb_mots INTEGER DEFAULT 0,
            nb_repliques INTEGER DEFAULT 0,
            persos_json TEXT,
            repliques_json TEXT,
            lieux_detectes_json TEXT,
            UNIQUE (episode_id, scene_index)
        );

        CREATE TABLE IF NOT EXISTS episode_stat_copresences (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            type TEXT NOT NULL DEFAULT 'personnages',
            taille INTEGER NOT NULL,
            cle TEXT NOT NULL,
            membres_json TEXT,
            nb_scenes INTEGER DEFAULT 0,
            nb_repliques INTEGER DEFAULT 0,
            PRIMARY KEY (episode_id, type, taille, cle)
        );
    ");
}

function ensureIndexes(PDO $pdo): void {
    $indexes = [
        'CREATE INDEX IF NOT EXISTS idx_saisons_numero ON saisons(numero)',
        'CREATE INDEX IF NOT EXISTS idx_episodes_saison_numero ON episodes(saison_id, numero_episode)',
        'CREATE INDEX IF NOT EXISTS idx_episode_personnages_personnage ON episode_personnages(personnage_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_personnages_present ON episode_personnages(episode_id, present)',
        'CREATE INDEX IF NOT EXISTS idx_episode_extras_episode ON episode_extras(episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_lieux_lieu ON episode_lieux(lieu_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_lieux_statut ON episode_lieux(statut, lieu_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_themes_theme ON episode_themes(theme_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_relations_personnage ON relations(personnage_id)',
        'CREATE INDEX IF NOT EXISTS idx_relations_autre ON relations(autre_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_stats_analysed ON episode_stats(analysed_at)',
        'CREATE INDEX IF NOT EXISTS idx_episode_stat_personnages_nom ON episode_stat_personnages(nom)',
        'CREATE INDEX IF NOT EXISTS idx_episode_stat_lieux_lieu ON episode_stat_lieux(lieu_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_stat_scenes_episode ON episode_stat_scenes(episode_id, scene_index)',
        'CREATE INDEX IF NOT EXISTS idx_episode_stat_copresences_key ON episode_stat_copresences(type, taille, cle)',
        'CREATE INDEX IF NOT EXISTS idx_lieux_premiere_apparition ON lieux(premiere_apparition_episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_lieux_principal ON lieux(est_principal)',
        'CREATE INDEX IF NOT EXISTS idx_personnages_principal ON personnages(est_principal)',
        'CREATE INDEX IF NOT EXISTS idx_themes_nom ON themes(nom)',
        'CREATE INDEX IF NOT EXISTS idx_episode_plages_episode ON episode_plages(episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_liens_episode ON episode_liens(episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_liens_lie ON episode_liens(episode_lie_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_mentions_episode ON episode_mentions(episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_episode_mentions_mentionne ON episode_mentions(episode_mentionne_id)',
        'CREATE INDEX IF NOT EXISTS idx_personnage_moments_personnage ON personnage_moments_decisifs(personnage_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_personnage_signatures_personnage ON personnage_signatures(personnage_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_bible_notes_saison ON bible_notes(saison_id)',
        'CREATE INDEX IF NOT EXISTS idx_promesses_source ON promesses_narratives(episode_source_id)',
        'CREATE INDEX IF NOT EXISTS idx_promesse_episodes_promesse ON promesse_episodes(promesse_id)',
        'CREATE INDEX IF NOT EXISTS idx_promesse_episodes_episode ON promesse_episodes(episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_journal_created ON journal(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_lecteurs_priorite ON lecteurs(est_prioritaire)',
        'CREATE INDEX IF NOT EXISTS idx_lecteurs_ordre ON lecteurs(ordre)',
        'CREATE INDEX IF NOT EXISTS idx_lecteur_episodes_episode ON lecteur_episodes(episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_lecteur_episode_critiques ON lecteur_episode_critiques(lecteur_id, episode_id)',
        'CREATE INDEX IF NOT EXISTS idx_lecteur_critiques_generales ON lecteur_critiques_generales(lecteur_id)',
    ];

    foreach ($indexes as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            // Certaines tables sont créées à la première utilisation de leur module
            if (!str_contains($e->getMessage(), 'no such table')) error_log("Index non créé : {$e->getMessage()}");
        }
    }
}

// La structure d'une base neuve, créée une seule fois même si plusieurs requêtes arrivent en même temps
function preparerSchema(PDO $pdo): void {
    $existe = fn() => (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'episodes'")->fetchColumn();
    if ($existe()) return;
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if (!$existe()) initSchema($pdo);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function initSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS saisons (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            numero INTEGER NOT NULL,
            nom TEXT,
            couleur TEXT DEFAULT '#e74c3c',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS episodes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            saison_id INTEGER NOT NULL REFERENCES saisons(id) ON DELETE CASCADE,
            numero_episode INTEGER NOT NULL,
            titre TEXT,
            date_diege DATE,
            code TEXT,
            jet TEXT DEFAULT '1er jet',
            avancement INTEGER DEFAULT 0,
            nb_pages INTEGER DEFAULT 0,
            intrigue_a TEXT,
            intrigue_b TEXT,
            intrigue_c TEXT,
            faux_site_web TEXT,
            commentaires TEXT,
            lieux_autres TEXT,
            texte_episode TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS personnages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            prenom TEXT NOT NULL,
            nom TEXT,
            couleur_identite TEXT DEFAULT '#888888',
            est_principal INTEGER DEFAULT 0,
            sexe TEXT,
            age INTEGER,
            date_naissance DATE,
            profession TEXT,
            caracteristiques TEXT,
            nom_affichage TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS relations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            personnage_id INTEGER NOT NULL REFERENCES personnages(id) ON DELETE CASCADE,
            autre_id INTEGER NOT NULL REFERENCES personnages(id) ON DELETE CASCADE,
            type_relation TEXT,
            description TEXT
        );

        CREATE TABLE IF NOT EXISTS lieux (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nom TEXT NOT NULL,
            description TEXT,
            est_principal INTEGER DEFAULT 0,
            nom_affichage TEXT,
            premiere_apparition_episode_id INTEGER DEFAULT NULL REFERENCES episodes(id) ON DELETE SET NULL
        );

        CREATE TABLE IF NOT EXISTS themes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nom TEXT NOT NULL,
            couleur TEXT DEFAULT '#ff6b6b',
            description TEXT
        );

        CREATE TABLE IF NOT EXISTS episode_personnages (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            personnage_id INTEGER NOT NULL REFERENCES personnages(id) ON DELETE CASCADE,
            present INTEGER DEFAULT 0,
            nb_repliques INTEGER DEFAULT 0,
            PRIMARY KEY (episode_id, personnage_id)
        );

        CREATE TABLE IF NOT EXISTS episode_extras (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            nom TEXT NOT NULL,
            nb_repliques INTEGER DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS episode_lieux (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            lieu_id INTEGER NOT NULL REFERENCES lieux(id) ON DELETE CASCADE,
            statut TEXT DEFAULT 'absent',
            PRIMARY KEY (episode_id, lieu_id)
        );

        CREATE TABLE IF NOT EXISTS episode_themes (
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            theme_id INTEGER NOT NULL REFERENCES themes(id) ON DELETE CASCADE,
            intensite TEXT DEFAULT 'mention',
            PRIMARY KEY (episode_id, theme_id)
        );

        CREATE TABLE IF NOT EXISTS episode_stats (
            episode_id INTEGER PRIMARY KEY REFERENCES episodes(id) ON DELETE CASCADE,
            nb_repliques_total INTEGER DEFAULT 0,
            nb_mots INTEGER DEFAULT 0,
            duree_estimee_min INTEGER DEFAULT 0,
            stats_json TEXT,
            analysed_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
    ");
}
