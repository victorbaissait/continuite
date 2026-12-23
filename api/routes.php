<?php
// api/routes.php — Toutes les routes de l'API

function route(PDO $db, string $method, string $path, array $body): void {
    $parts = explode('/', trim($path, '/'));
    $resource = $parts[0] ?? '';
    $id = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : null;
    contexteNoms($db);

    if (str_starts_with($resource, 'ecriture_')) {
        handleEcriture($db, $resource, $method, $body);
        return;
    }

    if ($resource === 'cartes') {
        handleCartes($db, $method, $parts, $body);
        return;
    }
    if ($resource === 'calendrier') {
        handleCalendrier($db, $method, $body);
        return;
    }
    if ($resource === 'fils_mentions') {
        handleFilsMentions($db, $method, $body);
        return;
    }
    if (in_array($resource, ['aveugle', 'objets_oublies', 'annee_ecriture', 'roman_sens', 'film_lisibilite', 'portraits', 'conduite', 'accroches', 'chutier', 'registres'], true)) {
        handleCreatif($db, $resource, $method);
        return;
    }
    if ($resource === 'parcours') {
        handleParcours($db, $method);
        return;
    }
    if ($resource === 'feuille_style') {
        handleFeuilleStyle($db, $method, $body);
        return;
    }
    if ($resource === 'remplacer_serie') {
        handleRemplacerSerie($db, $method, $body);
        return;
    }
    if ($resource === 'etats') {
        handleEtats($db, $method, $body);
        return;
    }
    if ($resource === 'voix_ecarts' && $method === 'GET') {
        handleVoixEcarts($db);
        return;
    }
    if ($resource === 'secrets') {
        handleSecrets($db, $method, $body);
        return;
    }
    if ($resource === 'graphe' && $method === 'GET') {
        echo json_encode(grapheRelations($db), JSON_UNESCAPED_UNICODE);
        return;
    }

    // Upload / analyse de texte
    if ($resource === 'upload') {
        handleUpload($db, $body);
        return;
    }

    // Batch — édition en masse
    if ($resource === 'batch' && $method === 'POST') {
        handleBatch($db, $body);
        return;
    }

    // Réanalyse d'un épisode (texte déjà stocké)
    if ($resource === 'reanalyse' && $method === 'POST') {
        handleReanalyse($db, $body);
        return;
    }

    // Analyse multi-épisodes
    if ($resource === 'analyse' && $method === 'POST') {
        handleAnalyse($db, $body);
        return;
    }

    // Auto-détection des décors depuis les textes uploadés
    if ($resource === 'decors_auto' && $method === 'POST') {
        handleDecorsAuto($db);
        return;
    }

    if ($resource === 'stats') {
        handleStats($db, $method, $parts);
        return;
    }

    if ($resource === 'maintenance' && $method === 'GET') {
        handleMaintenance($db);
        return;
    }

    if ($resource === 'analyse_data' && $method === 'GET') {
        handleAnalyseData($db);
        return;
    }

    if ($resource === 'analyse_notes') {
        handleAnalyseNotes($db, $method, $body);
        return;
    }

    if ($resource === 'sauvegardes') {
        handleSauvegardes($db, $method, $parts);
        return;
    }

    if ($resource === 'comparateur') {
        handleComparateur($db, $method, $body);
        return;
    }

    // Enregistrer un élément supprimé entre-temps (dans l'autre fenêtre) ne doit pas répondre « enregistré »
    $tables = ['saisons' => 'saisons', 'episodes' => 'episodes', 'personnages' => 'personnages', 'personnage_moments' => 'personnage_moments_decisifs',
        'personnage_signatures' => 'personnage_signatures', 'lieux' => 'lieux', 'themes' => 'themes', 'bible_notes' => 'bible_notes', 'promesses' => 'promesses_narratives', 'frise' => 'episodes', 'lecteurs' => 'lecteurs'];
    if ($method === 'PUT' && isset($tables[$resource]) && ($parts[1] ?? '') !== 'ordre') {
        $st = $db->prepare("SELECT 1 FROM {$tables[$resource]} WHERE id = ?");
        $st->execute([(int)$id]);
        if (!$st->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['error' => 'Cet élément n\'existe plus : il a été supprimé, peut-être dans une autre fenêtre. Rien n\'a été enregistré.']);
            return;
        }
    }

    switch ($resource) {
        case 'saisons':    handleSaisons($db, $method, $id, $body); break;
        case 'episodes':   handleEpisodes($db, $method, $id, $body); break;
        case 'frise':      handleFrise($db, $method, $id, $body); break;
        case 'personnages': handlePersonnages($db, $method, $id, $body); break;
        case 'personnage_moments': handlePersonnageMoments($db, $method, $id, $body); break;
        case 'personnage_signatures': handlePersonnageSignatures($db, $method, $id, $body); break;
        case 'noms':       handleNoms($db, $method, $id, $body); break;
        case 'roles_fiches': echo json_encode($method === 'POST' ? handleRolesFiches($db, $body) : ['error' => 'POST attendu'], JSON_UNESCAPED_UNICODE); break;
        case 'lieux':      handleLieux($db, $method, $id, $body); break;
        case 'themes':     handleThemes($db, $method, $id, $body); break;
        case 'bible_notes': handleBibleNotes($db, $method, $id, $body); break;
        case 'promesses':   handlePromessesNarratives($db, $method, $id, $body); break;
        case 'journal':    handleJournal($db, $method, $id, $body); break;
        case 'lecteurs':   handleLecteurs($db, $method, $parts, $body); break;
        default:
            http_response_code(404);
            echo json_encode(['error' => 'Route non trouvée: ' . $path]);
    }
}

// ===================== SAISONS =====================

function handleSaisons(PDO $db, string $method, ?int $id, array $body): void {
    switch ($method) {
        case 'GET':
            if ($id) {
                $s = $db->prepare('SELECT * FROM saisons WHERE id = ?');
                $s->execute([$id]);
                echo json_encode($s->fetch());
            } else {
                $rows = $db->query('SELECT s.*, COUNT(e.id) as nb_episodes FROM saisons s LEFT JOIN episodes e ON e.saison_id = s.id GROUP BY s.id ORDER BY s.numero')->fetchAll();
                echo json_encode($rows);
            }
            break;
        case 'POST':
            $la = $db->prepare('SELECT 1 FROM saisons WHERE numero = ?');
            $la->execute([(int)($body['numero'] ?? 1)]);
            if ($la->fetchColumn()) throw new RequeteInvalide('Le numéro ' . (int)($body['numero'] ?? 1) . ' existe déjà.');
            $st = $db->prepare('INSERT INTO saisons (numero, nom, couleur) VALUES (?, ?, ?)');
            $st->execute([$body['numero'] ?? 1, $body['nom'] ?? null, $body['couleur'] ?? '#e74c3c']);
            echo json_encode(['id' => $db->lastInsertId()]);
            break;
        case 'PUT':
            // Ce que la demande ne cite pas ne bouge pas : la couleur et le nom se changent chacun de son côté
            $st = $db->prepare('SELECT numero, nom, couleur FROM saisons WHERE id = ?');
            $st->execute([$id]);
            $s = array_merge($st->fetch() ?: [], array_intersect_key($body, ['numero' => 1, 'nom' => 1, 'couleur' => 1]));
            $db->prepare('UPDATE saisons SET numero=?, nom=?, couleur=? WHERE id=?')->execute([$s['numero'] ?? 1, $s['nom'] ?? null, $s['couleur'] ?? '#888', $id]);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            if (aDesScripts($db, 'saison_id', $id)) copieAvantSuppression($db);
            toutOuRien($db, function () use ($db, $id) {
                $st = $db->prepare('SELECT id FROM episodes WHERE saison_id = ?');
                $st->execute([$id]);
                $eps = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                deplacerBornesEtats($db, $eps);
                $nes = decorsNesDans($db, $eps);
                $db->prepare('DELETE FROM saisons WHERE id = ?')->execute([$id]);
                foreach ($nes as $lieu) syncPasEncoreAvantPremiereApparition($db, $lieu, null, -1);
            });
            echo json_encode(['ok' => true]);
            break;
    }
}

// ===================== ÉPISODES =====================

// La structure propre aux épisodes : appelée une fois par version, sous verrou (voir mettreAJourSchema)
function ensureEpisodesSchema(PDO $db): void {
    // Migration : ajout colonne etat_episode si absente
    try { $db->exec("ALTER TABLE episodes ADD COLUMN etat_episode TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN source TEXT DEFAULT NULL"); } catch (Exception $e) {}
    // Migration : ajout colonnes dates d'écriture 1er jet
    try { $db->exec("ALTER TABLE episodes ADD COLUMN date_debut_ecriture TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN date_debut_qual TEXT DEFAULT 'exacte'"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN date_fin_ecriture TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN date_fin_qual TEXT DEFAULT 'exacte'"); } catch (Exception $e) {}
    // Migration : chronologie & structure narrative
    try { $db->exec("ALTER TABLE episodes ADD COLUMN moment_journee TEXT DEFAULT 'inconnu'"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN est_flashback INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN date_flashback_origine TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN arc_nom TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN arc_partie INTEGER DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN arc_total INTEGER DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episode_plages ADD COLUMN importance TEXT DEFAULT 'principal'"); } catch (Exception $e) {}
    try { $db->exec("
        CREATE TABLE IF NOT EXISTS episode_plages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL,
            date_plage TEXT DEFAULT NULL,
            moment TEXT DEFAULT 'inconnu',
            importance TEXT DEFAULT 'principal',
            est_flashback INTEGER DEFAULT 0,
            date_flashback_origine TEXT DEFAULT NULL,
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE
        )
    "); } catch (Exception $e) {}
    try { $db->exec("
        CREATE TABLE IF NOT EXISTS episode_liens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL,
            episode_lie_id INTEGER NOT NULL,
            type_lien TEXT NOT NULL DEFAULT 'flashback',
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE,
            FOREIGN KEY (episode_lie_id) REFERENCES episodes(id) ON DELETE CASCADE
        )
    "); } catch (Exception $e) {}
    try { $db->exec("
        CREATE TABLE IF NOT EXISTS episode_mentions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL,
            episode_mentionne_id INTEGER NOT NULL,
            niveau TEXT NOT NULL DEFAULT 'mineure',
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE,
            FOREIGN KEY (episode_mentionne_id) REFERENCES episodes(id) ON DELETE CASCADE
        )
    "); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episode_stats ADD COLUMN nb_scenes INTEGER DEFAULT NULL"); } catch (Exception $e) {}
}

// Un script ou un brouillon : de quoi mériter une copie avant de supprimer
function aDesScripts(PDO $db, string $colonne, ?int $id): bool {
    $st = $db->prepare("SELECT 1 FROM episodes e WHERE e.$colonne = ? AND (COALESCE(TRIM(e.texte_episode), '') != '' OR EXISTS (SELECT 1 FROM analyse_notes n WHERE n.cle = 'brouillon:' || e.id AND TRIM(n.valeur) != '')) LIMIT 1");
    try { $st->execute([(int)$id]); } catch (PDOException $e) { return true; }
    return (bool)$st->fetchColumn();
}

function handleEpisodes(PDO $db, string $method, ?int $id, array $body): void {
    switch ($method) {
        case 'GET':
            if ($id) {
                echo json_encode(getEpisodeDetail($db, $id));
            } else {
                echo json_encode(getAllEpisodes($db, !empty($_GET['include_text']), !empty($_GET['include_stats'])));
            }
            break;
        case 'POST':
            $epId = toutOuRien($db, fn() => createEpisode($db, $body));
            echo json_encode(['id' => $epId]);
            break;
        case 'PUT':
            // Changer l'état depuis la liste ne touche à rien d'autre : la liste affichée peut dater
            if (array_keys($body) === ['etat_episode']) $db->prepare('UPDATE episodes SET etat_episode = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([texteCorps($body['etat_episode'] ?? '') ?: null, $id]);
            else toutOuRien($db, fn() => updateEpisode($db, $id, $body));
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            if (aDesScripts($db, 'id', $id)) copieAvantSuppression($db);
            toutOuRien($db, function () use ($db, $id) {
                deplacerBornesEtats($db, [(int)$id]);
                $nes = decorsNesDans($db, [(int)$id]);
                $db->prepare('DELETE FROM episodes WHERE id = ?')->execute([$id]);
                foreach ($nes as $lieu) syncPasEncoreAvantPremiereApparition($db, $lieu, null, -1);
            });
            echo json_encode(['ok' => true]);
            break;
    }
}

function episodeListSelectFields(PDO $db, bool $includeText = false): string {
    $cols = array_column($db->query("PRAGMA table_info(episodes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!$includeText) {
        $cols = array_values(array_filter($cols, fn($col) => $col !== 'texte_episode'));
    }
    return implode(",\n               ", array_map(fn($col) => 'e."' . str_replace('"', '""', $col) . '"', $cols));
}

function getAllEpisodes(PDO $db, bool $includeText = false, bool $includeStats = false): array {
    $episodeFields = episodeListSelectFields($db, $includeText);
    $statsJsonField = $includeStats ? 'es.stats_json as stats_json' : 'NULL as stats_json';
    $episodes = $db->query("
        SELECT $episodeFields,
               s.numero as saison_numero, s.couleur as saison_couleur, s.nom as saison_nom,
               es.duree_estimee_min as duree_estimee_min,
               es.nb_mots as nb_mots,
               es.nb_scenes as nb_scenes,
               CASE WHEN es.episode_id IS NULL THEN 0 ELSE 1 END as has_texte,
               $statsJsonField
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        LEFT JOIN episode_stats es ON es.episode_id = e.id
        ORDER BY s.numero, e.numero_episode
    ")->fetchAll();

    attachEpisodeListRelations($db, $episodes, ['personnages', 'lieux', 'extras', 'themes', 'chronology']);

    $intrigues = fetchIntriguesSup($db);
    foreach ($episodes as &$episode) $episode['intrigues_sup'] = (object)($intrigues[(int)$episode['id']] ?? []);
    unset($episode);

    return $episodes;
}

function attachEpisodeListRelations(PDO $db, array &$episodes, array $relations): void {
    if (!$episodes) return;

    $ids = array_values(array_unique(array_map(fn($ep) => (int)$ep['id'], $episodes)));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $byId = [];

    foreach ($episodes as $idx => &$ep) {
        $epId = (int)$ep['id'];
        $byId[$epId] = $idx;
        $ep['has_texte'] = !empty($ep['has_texte']);
        if (in_array('personnages', $relations, true)) $ep['personnages_principaux'] = [];
        if (in_array('lieux', $relations, true)) $ep['lieux'] = [];
        if (in_array('extras', $relations, true)) $ep['extras'] = [];
        if (in_array('themes', $relations, true)) $ep['themes'] = [];
        if (in_array('chronology', $relations, true)) {
            $ep['plages_temporelles'] = [];
            $ep['liens'] = [];
            $ep['mentions'] = [];
        }
    }
    unset($ep);

    $pushRows = function(string $key, array $rows, string $episodeIdField = 'episode_id') use (&$episodes, $byId): void {
        foreach ($rows as $row) {
            $epId = (int)($row[$episodeIdField] ?? 0);
            if (!isset($byId[$epId])) continue;
            $episodes[$byId[$epId]][$key][] = $row;
        }
    };

    if (in_array('personnages', $relations, true)) {
        $stmt = $db->prepare("
            SELECT ep.*, p.prenom, p.couleur_identite
            FROM episode_personnages ep
            JOIN personnages p ON p.id = ep.personnage_id
            WHERE ep.episode_id IN ($placeholders)
            ORDER BY ep.episode_id, p.est_principal DESC, p.prenom
        ");
        $stmt->execute($ids);
        $pushRows('personnages_principaux', $stmt->fetchAll());
    }

    if (in_array('lieux', $relations, true)) {
        $stmt = $db->prepare("
            SELECT el.*, l.nom as lieu_nom
            FROM episode_lieux el
            JOIN lieux l ON l.id = el.lieu_id
            WHERE el.episode_id IN ($placeholders)
            ORDER BY el.episode_id, l.est_principal DESC, l.nom
        ");
        $stmt->execute($ids);
        $pushRows('lieux', $stmt->fetchAll());
    }

    if (in_array('extras', $relations, true)) {
        $stmt = $db->prepare("SELECT * FROM episode_extras WHERE episode_id IN ($placeholders) ORDER BY episode_id, id");
        $stmt->execute($ids);
        $pushRows('extras', $stmt->fetchAll());
    }

    if (in_array('themes', $relations, true)) {
        $stmt = $db->prepare("
            SELECT et.*, t.nom as theme_nom, t.couleur
            FROM episode_themes et
            JOIN themes t ON t.id = et.theme_id
            WHERE et.episode_id IN ($placeholders)
            ORDER BY et.episode_id, t.nom
        ");
        $stmt->execute($ids);
        $pushRows('themes', $stmt->fetchAll());
    }

    if (in_array('chronology', $relations, true)) {
        $stmt = $db->prepare("
            SELECT episode_id, id, date_plage as date, moment, COALESCE(importance, 'principal') as importance,
                   est_flashback, date_flashback_origine
            FROM episode_plages
            WHERE episode_id IN ($placeholders)
            ORDER BY episode_id, id
        ");
        $stmt->execute($ids);
        $pushRows('plages_temporelles', $stmt->fetchAll());

        $stmt = $db->prepare("
            SELECT el.episode_id, el.id, el.episode_lie_id, el.type_lien,
                   e.titre as ep_titre, e.numero_episode as ep_num, s.numero as ep_saison
            FROM episode_liens el
            JOIN episodes e ON e.id = el.episode_lie_id
            JOIN saisons s ON s.id = e.saison_id
            WHERE el.episode_id IN ($placeholders)
            ORDER BY el.episode_id, el.id
        ");
        $stmt->execute($ids);
        $pushRows('liens', $stmt->fetchAll());

        $stmt = $db->prepare("
            SELECT em.episode_id, em.id, em.episode_mentionne_id, em.niveau,
                   e.titre as ep_titre, e.numero_episode as ep_num, s.numero as ep_saison
            FROM episode_mentions em
            JOIN episodes e ON e.id = em.episode_mentionne_id
            JOIN saisons s ON s.id = e.saison_id
            WHERE em.episode_id IN ($placeholders)
            ORDER BY em.episode_id, em.id
        ");
        $stmt->execute($ids);
        $pushRows('mentions', $stmt->fetchAll());
    }
}

function encodeStatsJson($value): string {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function combinaisonsValeurs(array $items, int $taille): array {
    $items = array_values($items);
    if ($taille <= 0) return [[]];
    if ($taille > count($items)) return [];

    $out = [];
    $walk = function(int $start, array $current) use (&$walk, &$out, $items, $taille): void {
        if (count($current) === $taille) {
            $out[] = $current;
            return;
        }

        $remaining = $taille - count($current);
        for ($i = $start; $i <= count($items) - $remaining; $i++) {
            $next = $current;
            $next[] = $items[$i];
            $walk($i + 1, $next);
        }
    };

    $walk(0, []);
    return $out;
}

function syncEpisodeStatsTables(PDO $db, int $episodeId, array $stats): void {
    $db->prepare('DELETE FROM episode_stat_personnages WHERE episode_id = ?')->execute([$episodeId]);
    $db->prepare('DELETE FROM episode_stat_lieux WHERE episode_id = ?')->execute([$episodeId]);
    $db->prepare('DELETE FROM episode_stat_scenes WHERE episode_id = ?')->execute([$episodeId]);
    $db->prepare('DELETE FROM episode_stat_copresences WHERE episode_id = ?')->execute([$episodeId]);

    $stPerso = $db->prepare('
        INSERT INTO episode_stat_personnages (episode_id, nom, nb_repliques, nb_mots, type)
        VALUES (?, ?, ?, ?, ?)
    ');
    foreach (($stats['repliques_par_perso'] ?? []) as $nom => $data) {
        $nom = trim((string)$nom);
        if ($nom === '') continue;
        $stPerso->execute([
            $episodeId,
            $nom,
            (int)($data['nb_repliques'] ?? 0),
            (int)($data['nb_mots'] ?? 0),
            $data['type'] ?? null,
        ]);
    }

    $stLieu = $db->prepare('
        INSERT INTO episode_stat_lieux
            (episode_id, lieu_id, nom, nb_scenes, nb_repliques, nb_mots, duree_min, personnages_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ');
    foreach (($stats['repliques_par_lieu'] ?? []) as $row) {
        $lieuId = (int)($row['lieu_id'] ?? 0);
        if (!$lieuId) continue;
        $stLieu->execute([
            $episodeId,
            $lieuId,
            $row['nom'] ?? null,
            (int)($row['nb_scenes'] ?? 0),
            (int)($row['nb_repliques'] ?? 0),
            (int)($row['nb_mots'] ?? 0),
            (float)($row['duree_min'] ?? 0),
            encodeStatsJson($row['personnages'] ?? []),
        ]);
    }

    $stScene = $db->prepare('
        INSERT INTO episode_stat_scenes
            (episode_id, scene_index, lieu_raw, slugline, nb_mots, nb_repliques, persos_json, repliques_json, lieux_detectes_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $coPresenceAgg = [];
    foreach (array_values($stats['scenes'] ?? []) as $idx => $scene) {
        $repliques = is_array($scene['repliques'] ?? null) ? $scene['repliques'] : [];
        $persos = array_values(array_filter(array_unique(array_map('strval', array_merge(
            $scene['persos'] ?? [],
            array_keys($repliques)
        ))), fn($p) => trim($p) !== ''));
        $nbRepliques = array_sum(array_map('intval', $repliques));

        $stScene->execute([
            $episodeId,
            $idx,
            $scene['lieu_raw'] ?? null,
            $scene['slugline'] ?? null,
            (int)($scene['mots'] ?? 0),
            (int)$nbRepliques,
            encodeStatsJson($persos),
            encodeStatsJson($repliques),
            encodeStatsJson($scene['lieux_detectes'] ?? []),
        ]);

        sort($persos, SORT_NATURAL | SORT_FLAG_CASE);
        // Les paires seulement : une foule de 30 personnes ferait des millions de groupes, et l'enregistrement échouerait
        foreach (count($persos) > 1 ? [2] : [] as $size) {
            foreach (combinaisonsValeurs($persos, $size) as $combo) {
                $key = implode('||', $combo);
                if (!isset($coPresenceAgg[$size][$key])) {
                    $coPresenceAgg[$size][$key] = [
                        'membres' => $combo,
                        'nb_scenes' => 0,
                        'nb_repliques' => 0,
                    ];
                }
                $coPresenceAgg[$size][$key]['nb_scenes']++;
                foreach ($combo as $nom) {
                    $coPresenceAgg[$size][$key]['nb_repliques'] += (int)($repliques[$nom] ?? 0);
                }
            }
        }
    }

    $stCo = $db->prepare('
        INSERT INTO episode_stat_copresences
            (episode_id, type, taille, cle, membres_json, nb_scenes, nb_repliques)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    foreach ($coPresenceAgg as $size => $rows) {
        foreach ($rows as $key => $row) {
            $stCo->execute([
                $episodeId,
                'personnages',
                (int)$size,
                $key,
                encodeStatsJson($row['membres']),
                (int)$row['nb_scenes'],
                (int)$row['nb_repliques'],
            ]);
        }
    }
}

function ensureStatsTablesBackfilled(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;

    // Déjà fait (le cas courant) : une simple lecture, sans rien écrire. Plusieurs requêtes simultanées
    // qui écrivaient ici, même pour rien, se bloquaient entre elles (« database is locked »).
    try {
        if ($db->query("SELECT value FROM app_meta WHERE key = 'stats_tables_backfilled_v1'")->fetchColumn() === '1') return;
    } catch (Throwable $e) { /* table app_meta absente : on continue */ }

    if (function_exists('ensureStatsTables')) ensureStatsTables($db);

    $db->exec('CREATE TABLE IF NOT EXISTS app_meta (key TEXT PRIMARY KEY, value TEXT)');
    $current = $db->prepare("SELECT value FROM app_meta WHERE key = 'stats_tables_backfilled_v1'");
    $current->execute();
    if ($current->fetchColumn() === '1') return;

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) debuterEcriture($db);

    try {
        // Plusieurs scripts déposés ensemble dans un projet neuf : un autre a pu le faire pendant l'attente
        $current->execute();
        if ($current->fetchColumn() === '1') { if ($ownTransaction) $db->rollBack(); return; }
        $rows = $db->query('SELECT episode_id, stats_json FROM episode_stats WHERE stats_json IS NOT NULL')->fetchAll();
        foreach ($rows as $row) {
            $stats = json_decode($row['stats_json'] ?? '', true);
            if (!is_array($stats)) continue;
            syncEpisodeStatsTables($db, (int)$row['episode_id'], $stats);
        }

        $db->prepare("INSERT OR REPLACE INTO app_meta (key, value) VALUES ('stats_tables_backfilled_v1', '1')")->execute();
        if ($ownTransaction) $db->commit();
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function fetchStatsPersonnagesByEpisode(PDO $db, array $ids = []): array {
    ensureStatsTablesBackfilled($db);
    $params = [];
    $where = '';
    if ($ids) {
        $params = array_values(array_map('intval', $ids));
        $where = 'WHERE episode_id IN (' . implode(',', array_fill(0, count($params), '?')) . ')';
    }

    $stmt = $db->prepare("
        SELECT episode_id, nom, nb_repliques, nb_mots, type
        FROM episode_stat_personnages
        $where
        ORDER BY episode_id, nb_repliques DESC, nom
    ");
    $stmt->execute($params);

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $epId = (int)$row['episode_id'];
        if (!isset($out[$epId])) $out[$epId] = [];
        $out[$epId][$row['nom']] = [
            'nb_repliques' => (int)$row['nb_repliques'],
            'nb_mots' => (int)$row['nb_mots'],
            'type' => $row['type'] ?: 'autre',
        ];
    }
    return $out;
}

function fetchStatsLieuxByEpisode(PDO $db, array $ids = []): array {
    ensureStatsTablesBackfilled($db);
    $params = [];
    $where = '';
    if ($ids) {
        $params = array_values(array_map('intval', $ids));
        $where = 'WHERE episode_id IN (' . implode(',', array_fill(0, count($params), '?')) . ')';
    }

    $stmt = $db->prepare("
        SELECT episode_id, lieu_id, nom, nb_scenes, nb_repliques, nb_mots, duree_min, personnages_json
        FROM episode_stat_lieux
        $where
        ORDER BY episode_id, nb_scenes DESC, nb_repliques DESC
    ");
    $stmt->execute($params);

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $epId = (int)$row['episode_id'];
        if (!isset($out[$epId])) $out[$epId] = [];
        $out[$epId][] = [
            'lieu_id' => (int)$row['lieu_id'],
            'nom' => $row['nom'] ?? '',
            'nb_scenes' => (int)$row['nb_scenes'],
            'nb_repliques' => (int)$row['nb_repliques'],
            'nb_mots' => (int)$row['nb_mots'],
            'duree_min' => (float)$row['duree_min'],
            'personnages' => json_decode($row['personnages_json'] ?? '[]', true) ?: [],
        ];
    }
    return $out;
}

function fetchStatsScenesByEpisode(PDO $db, array $ids = []): array {
    ensureStatsTablesBackfilled($db);
    $params = [];
    $where = '';
    if ($ids) {
        $params = array_values(array_map('intval', $ids));
        $where = 'WHERE episode_id IN (' . implode(',', array_fill(0, count($params), '?')) . ')';
    }

    $stmt = $db->prepare("
        SELECT episode_id, lieu_raw, slugline, nb_mots, nb_repliques, persos_json, repliques_json, lieux_detectes_json
        FROM episode_stat_scenes
        $where
        ORDER BY episode_id, scene_index
    ");
    $stmt->execute($params);

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $epId = (int)$row['episode_id'];
        if (!isset($out[$epId])) $out[$epId] = [];
        $out[$epId][] = [
            'persos' => json_decode($row['persos_json'] ?? '[]', true) ?: [],
            'repliques' => json_decode($row['repliques_json'] ?? '[]', true) ?: [],
            'mots' => (int)$row['nb_mots'],
            'lieu_raw' => $row['lieu_raw'] ?? null,
            'slugline' => $row['slugline'] ?? null,
            'lieux_detectes' => json_decode($row['lieux_detectes_json'] ?? '[]', true) ?: [],
        ];
    }
    return $out;
}

function getEpisodeStatsSlices(PDO $db, array $keys): array {
    $allowed = ['repliques_par_lieu', 'repliques_par_perso', 'scenes'];
    $keys = array_values(array_intersect($allowed, $keys));
    if (!$keys) return [];

    $slices = [];

    if (in_array('repliques_par_perso', $keys, true)) {
        foreach (fetchStatsPersonnagesByEpisode($db) as $epId => $rows) {
            $slices[$epId]['repliques_par_perso'] = $rows;
        }
    }

    if (in_array('repliques_par_lieu', $keys, true)) {
        foreach (fetchStatsLieuxByEpisode($db) as $epId => $rows) {
            $slices[$epId]['repliques_par_lieu'] = $rows;
        }
    }

    if (in_array('scenes', $keys, true)) {
        foreach (fetchStatsScenesByEpisode($db) as $epId => $rows) {
            $slices[$epId]['scenes'] = $rows;
        }
    }

    return $slices;
}

function getEpisodesStatsBase(PDO $db): array {
    $episodeFields = episodeListSelectFields($db, false);
    $episodes = $db->query("
        SELECT $episodeFields,
               s.numero as saison_numero, s.couleur as saison_couleur, s.nom as saison_nom,
               es.duree_estimee_min as duree_estimee_min,
               es.nb_mots as nb_mots,
               es.nb_scenes as nb_scenes,
               CASE WHEN es.episode_id IS NULL THEN 0 ELSE 1 END as has_texte,
               NULL as stats_json
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        LEFT JOIN episode_stats es ON es.episode_id = e.id
        ORDER BY s.numero, e.numero_episode
    ")->fetchAll();

    attachEpisodeListRelations($db, $episodes, ['personnages', 'lieux']);

    return $episodes;
}

function getEpisodesWithStatsSlice(PDO $db, array $keys): array {
    $episodes = getEpisodesStatsBase($db);
    $statsSlices = getEpisodeStatsSlices($db, $keys);

    foreach ($episodes as &$ep) {
        $ep['stats_json'] = $statsSlices[(int)$ep['id']] ?? null;
    }
    unset($ep);

    return $episodes;
}

function handleStats(PDO $db, string $method, array $parts): void {
    if ($method !== 'GET') {
        http_response_code(405);
        echo json_encode(['error' => 'Méthode non autorisée']);
        return;
    }

    $scope = $parts[1] ?? '';
    switch ($scope) {
        case 'decors':
            echo json_encode(getEpisodesWithStatsSlice($db, ['repliques_par_lieu']));
            break;
        case 'batch':
        case 'diagnostics':
            echo json_encode(getEpisodesWithStatsSlice($db, ['repliques_par_perso', 'repliques_par_lieu']));
            break;
        case 'personnages':
            echo json_encode(getEpisodesWithStatsSlice($db, ['repliques_par_perso', 'scenes']));
            break;
        default:
            http_response_code(404);
            echo json_encode(['error' => 'Stats non trouvées: ' . $scope]);
    }
}

function handleMaintenance(PDO $db): void {
    ensureStatsTablesBackfilled($db);

    $scalar = function(string $sql, array $params = []) use ($db): int {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };

    $episodesTotal = $scalar('SELECT COUNT(*) FROM episodes');
    $episodesAvecTexte = $scalar("SELECT COUNT(*) FROM episodes WHERE texte_episode IS NOT NULL AND TRIM(texte_episode) <> ''");
    $episodesSansTexte = max(0, $episodesTotal - $episodesAvecTexte);
    $episodesAnalyses = $scalar('SELECT COUNT(*) FROM episode_stats');
    $statsManquantes = $scalar("
        SELECT COUNT(*)
        FROM episodes e
        LEFT JOIN episode_stats es ON es.episode_id = e.id
        WHERE e.texte_episode IS NOT NULL
          AND TRIM(e.texte_episode) <> ''
          AND es.episode_id IS NULL
    ");
    $statsScenesMismatch = $scalar("
        SELECT COUNT(*)
        FROM episode_stats es
        LEFT JOIN (
            SELECT episode_id, COUNT(*) as nb_scenes_table
            FROM episode_stat_scenes
            GROUP BY episode_id
        ) sc ON sc.episode_id = es.episode_id
        WHERE COALESCE(es.nb_scenes, 0) <> COALESCE(sc.nb_scenes_table, 0)
    ");

    $personnages = $db->query('SELECT id, prenom, nom, nom_affichage, couleur_identite FROM personnages')->fetchAll();
    $presentPersos = [];
    $rows = $db->query('SELECT episode_id, personnage_id FROM episode_personnages WHERE present = 1')->fetchAll();
    foreach ($rows as $row) $presentPersos[(int)$row['episode_id']][(int)$row['personnage_id']] = true;

    $detectedPersos = [];
    $personDetectedMissing = 0;
    $rows = $db->query('
        SELECT episode_id, nom, nb_repliques
        FROM episode_stat_personnages
        WHERE nb_repliques > 0
    ')->fetchAll();
    foreach ($rows as $row) {
        $matched = matcherPersonnageDepuisNom((string)$row['nom'], $personnages);
        if (!$matched) continue;
        $episodeId = (int)$row['episode_id'];
        $personnageId = (int)$matched['id'];
        $detectedPersos[$episodeId][$personnageId] = true;
        if (empty($presentPersos[$episodeId][$personnageId])) $personDetectedMissing++;
    }

    $personPresentNotDetected = 0;
    foreach ($presentPersos as $episodeId => $personRows) {
        foreach ($personRows as $personnageId => $_) {
            if (empty($detectedPersos[$episodeId][$personnageId])) $personPresentNotDetected++;
        }
    }

    $lieuDetectedMissing = $scalar("
        SELECT COUNT(*)
        FROM episode_stat_lieux esl
        LEFT JOIN episode_lieux el ON el.episode_id = esl.episode_id
            AND el.lieu_id = esl.lieu_id
            AND el.statut = 'present'
        WHERE (esl.nb_scenes > 0 OR esl.nb_repliques > 0)
          AND el.episode_id IS NULL
    ");
    $lieuPresentNotDetected = $scalar("
        SELECT COUNT(*)
        FROM episode_lieux el
        LEFT JOIN episode_stat_lieux esl ON esl.episode_id = el.episode_id
            AND esl.lieu_id = el.lieu_id
        WHERE el.statut = 'present'
          AND esl.episode_id IS NULL
    ");

    $dbSize = defined('DB_PATH') && file_exists(DB_PATH) ? filesize(DB_PATH) : null;
    $indexCount = $scalar("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_autoindex_%'");
    $statsRows = [
        'personnages' => $scalar('SELECT COUNT(*) FROM episode_stat_personnages'),
        'lieux' => $scalar('SELECT COUNT(*) FROM episode_stat_lieux'),
        'scenes' => $scalar('SELECT COUNT(*) FROM episode_stat_scenes'),
        'copresences' => $scalar('SELECT COUNT(*) FROM episode_stat_copresences'),
    ];
    $statsARecalculer = $statsManquantes + $statsScenesMismatch;
    $incoherences = $personDetectedMissing + $personPresentNotDetected + $lieuDetectedMissing + $lieuPresentNotDetected;

    echo json_encode([
        'generated_at' => date('c'),
        'database' => [
            'ok' => true,
            'sqlite_version' => $db->query('SELECT sqlite_version()')->fetchColumn(),
            'size_bytes' => $dbSize,
            'indexes' => $indexCount,
        ],
        'counts' => [
            'saisons' => $scalar('SELECT COUNT(*) FROM saisons'),
            'episodes' => $episodesTotal,
            'personnages' => $scalar('SELECT COUNT(*) FROM personnages'),
            'lieux' => $scalar('SELECT COUNT(*) FROM lieux'),
            'themes' => $scalar('SELECT COUNT(*) FROM themes'),
        ],
        'texts' => [
            'episodes_avec_texte' => $episodesAvecTexte,
            'episodes_sans_texte' => $episodesSansTexte,
        ],
        'stats' => [
            'episodes_analyses' => $episodesAnalyses,
            'stats_manquantes' => $statsManquantes,
            'stats_scenes_mismatch' => $statsScenesMismatch,
            'stats_a_recalculer' => $statsARecalculer,
            'tables' => $statsRows,
        ],
        'incoherences' => [
            'total' => $incoherences,
            'personnages_detectes_absents' => $personDetectedMissing,
            'personnages_presents_non_detectes' => $personPresentNotDetected,
            'lieux_detectes_absents' => $lieuDetectedMissing,
            'lieux_presents_non_detectes' => $lieuPresentNotDetected,
        ],
        'fiabilite' => fiabiliteDonnees($db),
        'status' => [
            'level' => ($statsARecalculer === 0 && $incoherences === 0) ? 'ok' : 'warning',
            'message' => ($statsARecalculer === 0 && $incoherences === 0)
                ? 'Tout semble cohérent.'
                : 'Quelques points méritent une vérification.',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// Ce qui fausse encore les chiffres : chaque point dit quoi faire, rien n'est corrigé seul
function fiabiliteDonnees(PDO $db): array {
    $personnages = $db->query('SELECT * FROM personnages')->fetchAll();
    $attendu = [];
    foreach ($db->query('SELECT episode_id, nom, nb_repliques FROM episode_stat_personnages')->fetchAll() as $r) {
        $p = matcherPersonnageDepuisNom((string)$r['nom'], $personnages);
        if ($p) {
            $cle = $r['episode_id'] . ':' . $p['id'];
            $attendu[$cle] = ($attendu[$cle] ?? 0) + (int)$r['nb_repliques'];
        }
    }
    $analyses = array_flip($db->query('SELECT episode_id FROM episode_stats')->fetchAll(PDO::FETCH_COLUMN));
    $perimees = 0;
    $enTrop = 0;
    foreach ($db->query('SELECT episode_id, personnage_id, nb_repliques FROM episode_personnages WHERE nb_repliques > 0')->fetchAll() as $r) {
        if (!isset($analyses[$r['episode_id']])) continue;
        $ecart = (int)$r['nb_repliques'] - ($attendu[$r['episode_id'] . ':' . $r['personnage_id']] ?? 0);
        if ($ecart !== 0) {
            $perimees++;
            $enTrop += max(0, $ecart);
        }
    }

    $inconnus = getNomsNonReconnus($db, $personnages);
    $sansDecor = $db->query("SELECT lieu_raw, COUNT(*) AS nb FROM episode_stat_scenes WHERE COALESCE(lieux_detectes_json, '[]') = '[]' GROUP BY lieu_raw ORDER BY nb DESC")->fetchAll();

    return [
        'presences' => ['lignes' => $perimees, 'repliques' => $enTrop],
        'noms' => ['nb' => count($inconnus), 'repliques' => array_sum(array_column($inconnus, 'nb_repliques')), 'exemples' => array_column(array_slice($inconnus, 0, 3), 'nom')],
        'decors' => ['scenes' => (int)array_sum(array_column($sansDecor, 'nb')), 'total' => (int)$db->query('SELECT COUNT(*) FROM episode_stat_scenes')->fetchColumn(), 'exemples' => array_values(array_filter(array_column(array_slice($sansDecor, 0, 4), 'lieu_raw')))],
        'pages' => (int)$db->query('SELECT COUNT(*) FROM episodes WHERE COALESCE(nb_pages, 0) = 0')->fetchColumn(),
        'titres' => (int)$db->query("SELECT COUNT(*) FROM episodes WHERE TRIM(COALESCE(titre, '')) = ''")->fetchColumn(),
    ];
}

function normaliserComparaisonTexte(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(
        ['é','è','ê','ë','à','â','ä','î','ï','ô','ö','ù','û','ü','ç','œ','æ','’', "'"],
        ['e','e','e','e','a','a','a','i','i','o','o','u','u','u','c','oe','ae',' ', ' '],
        $s
    );
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function codeEpisode(array $ep): string {
    return 'S' . ($ep['saison_numero'] ?? '?') . 'E' . str_pad((string)($ep['numero_episode'] ?? 0), 2, '0', STR_PAD_LEFT);
}

function getEpisodeCompareBundle(PDO $db, int $episodeId): array {
    ensurePromessesNarratives($db);
    ensureStatsTablesBackfilled($db);

    $stmt = $db->prepare("
        SELECT e.*, s.numero as saison_numero, s.nom as saison_nom, s.couleur as saison_couleur,
               es.nb_repliques_total, es.nb_mots, es.nb_scenes, es.duree_estimee_min
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        LEFT JOIN episode_stats es ON es.episode_id = e.id
        WHERE e.id = ?
    ");
    $stmt->execute([$episodeId]);
    $episode = $stmt->fetch();
    if (!$episode) return [];

    $stmt = $db->prepare("
        SELECT p.id, p.prenom, p.nom, p.nom_affichage, p.couleur_identite, ep.nb_repliques
        FROM episode_personnages ep
        JOIN personnages p ON p.id = ep.personnage_id
        WHERE ep.episode_id = ? AND ep.present = 1
        ORDER BY ep.nb_repliques DESC, p.prenom
    ");
    $stmt->execute([$episodeId]);
    $personnages = array_map(function($p) {
        $p['label'] = personnageLabel($p);
        return $p;
    }, $stmt->fetchAll());

    $stmt = $db->prepare("
        SELECT l.id, l.nom, l.nom_affichage, l.est_principal, el.statut
        FROM episode_lieux el
        JOIN lieux l ON l.id = el.lieu_id
        WHERE el.episode_id = ? AND el.statut = 'present'
        ORDER BY l.est_principal DESC, l.nom
    ");
    $stmt->execute([$episodeId]);
    $lieux = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT t.id, t.nom, t.couleur, et.intensite
        FROM episode_themes et
        JOIN themes t ON t.id = et.theme_id
        WHERE et.episode_id = ?
        ORDER BY t.nom
    ");
    $stmt->execute([$episodeId]);
    $themes = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT id, date_plage as date, moment, COALESCE(importance, 'principal') as importance,
               est_flashback, date_flashback_origine
        FROM episode_plages
        WHERE episode_id = ?
        ORDER BY id
    ");
    $stmt->execute([$episodeId]);
    $plages = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT episode_id, nom, nb_repliques, nb_mots, type
        FROM episode_stat_personnages
        WHERE episode_id = ?
        ORDER BY nb_repliques DESC, nom
    ");
    $stmt->execute([$episodeId]);
    $statsPersos = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT episode_id, lieu_id, nom, nb_scenes, nb_repliques, nb_mots, duree_min, personnages_json
        FROM episode_stat_lieux
        WHERE episode_id = ?
        ORDER BY nb_scenes DESC, nb_repliques DESC
    ");
    $stmt->execute([$episodeId]);
    $statsLieux = array_map(function($row) {
        $row['personnages'] = json_decode($row['personnages_json'] ?? '[]', true) ?: [];
        unset($row['personnages_json']);
        return $row;
    }, $stmt->fetchAll());

    $stmt = $db->prepare("
        SELECT scene_index, lieu_raw, slugline, nb_mots, nb_repliques,
               persos_json, repliques_json, lieux_detectes_json
        FROM episode_stat_scenes
        WHERE episode_id = ?
        ORDER BY scene_index
    ");
    $stmt->execute([$episodeId]);
    $scenes = array_map(function($row) {
        $row['persos'] = json_decode($row['persos_json'] ?? '[]', true) ?: [];
        $row['repliques'] = json_decode($row['repliques_json'] ?? '[]', true) ?: [];
        $row['lieux_detectes'] = json_decode($row['lieux_detectes_json'] ?? '[]', true) ?: [];
        unset($row['persos_json'], $row['repliques_json'], $row['lieux_detectes_json']);
        return $row;
    }, $stmt->fetchAll());

    return [
        'episode' => $episode,
        'personnages' => $personnages,
        'lieux' => $lieux,
        'themes' => $themes,
        'plages' => $plages,
        'stats_personnages' => $statsPersos,
        'stats_lieux' => $statsLieux,
        'scenes' => $scenes,
        'mots' => getEpisodeTopWords($db, $episode['texte_episode'] ?? ''),
    ];
}

function getEpisodeTopWords(PDO $db, string $texte, ?int $combien = 80): array {
    if (trim($texte) === '') return [];

    $stop = array_flip([
        'le','la','les','un','une','des','du','de','d','l','a','au','aux','en','et','ou',
        'mais','donc','or','ni','car','que','qui','quoi','dont','se','si','je','tu','il','elle',
        'nous','vous','ils','elles','me','te','lui','y','on','mon','ma','mes','ton','ta','tes',
        'son','sa','ses','notre','votre','leur','leurs','ce','cet','cette','ces','ca','c','j',
        'n','m','s','qu','ne','pas','plus','tres','bien','tout','tous','toute','toutes',
        'par','pour','sur','sous','dans','avec','sans','entre','vers','chez','apres','avant','contre',
        'meme','aussi','alors','encore','puis','deja','non','oui','ah','oh','eh','hm','bon','ben',
        'ici','ainsi','peu','trop','moins','comme','quand','comment','pourquoi','parce',
        'voila','va','allons','allez',
        'moi','toi','soi','eux','maintenant','jamais','toujours','souvent','parfois',
        'quelque','quelques','plusieurs','chaque','quel','quelle',
        'tant','autant','assez','environ','bah','euh','hein',
        'pause','string','uuid','window','name','type','gender','revision',
        'int','ext','jour','nuit','you','the','and','for','this','that','with',
    ]);

    $stopVerbes = array_flip([
        'etre','avoir','est','sont','etait','etaient','sera','serait','serais','serons','seront',
        'ai','as','avons','avez','ont','avait','avaient','aura','aurait','aurais','aurons','auront',
        'eu','eue','ete',
        'fait','fais','faire','dit','dis','dire',
        'vois','voit','voyons','voyez','voient','voir',
        'veux','veut','vouloir','voulais','voulait','voulez','voulons','veulent',
        'suis','sais','sait','savoir','savais','savait',
        'peux','peut','pouvoir','pouvais','pouvait','pouvez','peuvent',
        'dois','doit','devoir','devais','devait','devez','doivent',
        'vais','vas','vont','allais','allait',
        'faut','falloir',
        'crois','croit','croire','croyais','croyait',
        'viens','vient','venir','venais','venait',
        'suit','suivre',
        'avais','aurai','aurez',
        'etais','etiez','etions',
        'faisais','faisait','faisiez','faisions',
        'disais','disait','disiez','disions',
    ]);

    $personnages = $db->query('SELECT prenom, nom, nom_affichage FROM personnages')->fetchAll();
    $nomsPersoExclus = [];
    foreach ($personnages as $p) {
        foreach (['prenom', 'nom', 'nom_affichage'] as $champ) {
            $tokens = preg_split('/\s+/', normaliserComparaisonTexte($p[$champ] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($tokens as $token) {
                if (strlen($token) >= 3) $nomsPersoExclus[$token] = true;
            }
        }
    }

    $texte = mb_strtolower(texteDesRepliques($texte), 'UTF-8');
    $texte = str_replace(
        ['é','è','ê','ë','à','â','ä','î','ï','ô','ö','ù','û','ü','ç','œ','æ','’'],
        ['e','e','e','e','a','a','a','i','i','o','o','u','u','u','c','oe','ae', "'"],
        $texte
    );
    $texte = preg_replace('/[^a-z\s\-\']/u', ' ', $texte);

    $freq = [];
    foreach (preg_split('/[\s\-\']+/', $texte, -1, PREG_SPLIT_NO_EMPTY) as $mot) {
        $mot = preg_replace('/[^a-z0-9]+/u', '', trim($mot, "-'"));
        if (strlen($mot) < 3 || isset($stop[$mot])) continue;
        if (isset($stopVerbes[$mot])) continue;
        if (isset($nomsPersoExclus[$mot])) continue;
        if (isset($formesMajuscules[$mot])) continue;
        $freq[$mot] = ($freq[$mot] ?? 0) + 1;
    }
    arsort($freq);

    $out = [];
    foreach (array_slice($freq, 0, $combien, true) as $mot => $nb) {
        $out[] = ['mot' => $mot, 'nb' => $nb];
    }
    return $out;
}

function getPromessesForEpisodes(PDO $db, array $episodeIds): array {
    ensurePromessesNarratives($db);
    $ids = array_values(array_unique(array_map('intval', $episodeIds)));
    if (!$ids) return [];

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare(promessesNarrativesSelectSql() . "
        LEFT JOIN promesse_episodes pe_filter ON pe_filter.promesse_id = p.id
        WHERE p.episode_source_id IN ($ph)
           OR p.episode_resolution_id IN ($ph)
           OR pe_filter.episode_id IN ($ph)
        GROUP BY p.id
        ORDER BY ss.numero, es.numero_episode, p.id
    ");
    $stmt->execute(array_merge($ids, $ids, $ids));
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        attachPromesseJalons($db, $row);
        $row['episode_roles'] = [];
        foreach ($ids as $episodeId) {
            $roles = [];
            if ((int)$row['episode_source_id'] === $episodeId) $roles[] = 'lance';
            if ((int)($row['episode_resolution_id'] ?? 0) === $episodeId) $roles[] = 'paie';
            foreach ($row['episodes_jalons'] ?? [] as $jalon) {
                if ((int)$jalon['episode_id'] === $episodeId) {
                    $roles[] = !empty($jalon['est_decisif']) ? 'decisif' : 'jalon';
                }
            }
            if ($roles) $row['episode_roles'][$episodeId] = array_values(array_unique($roles));
        }
    }
    unset($row);

    return $rows;
}

function compareById(array $left, array $right, string $idKey = 'id'): array {
    $a = [];
    $b = [];
    foreach ($left as $row) $a[(int)$row[$idKey]] = $row;
    foreach ($right as $row) $b[(int)$row[$idKey]] = $row;

    $shared = [];
    foreach ($a as $id => $row) {
        if (isset($b[$id])) $shared[] = ['a' => $row, 'b' => $b[$id]];
    }

    return [
        'shared' => $shared,
        'only_a' => array_values(array_diff_key($a, $b)),
        'only_b' => array_values(array_diff_key($b, $a)),
    ];
}

function compareWords(array $wordsA, array $wordsB, array $tousA = [], array $tousB = []): array {
    $a = [];
    $b = [];
    foreach ($wordsA as $row) $a[$row['mot']] = (int)$row['nb'];
    foreach ($wordsB as $row) $b[$row['mot']] = (int)$row['nb'];

    $shared = [];
    foreach ($a as $mot => $nbA) {
        if (isset($b[$mot])) $shared[] = ['mot' => $mot, 'a' => $nbA, 'b' => $b[$mot], 'total' => $nbA + $b[$mot]];
    }
    usort($shared, fn($x, $y) => $y['total'] <=> $x['total']);

    // Les listes ne gardent que les mots les plus fréquents : un mot plus rare de l'autre côté n'y est pas « absent »
    $absents = fn(array $x, array $y, array $tous) => array_diff_key($x, $y, array_flip($tous));
    return [
        'shared' => array_slice($shared, 0, 30),
        'only_a' => array_slice(array_map(fn($mot, $nb) => ['mot' => $mot, 'nb' => $nb], array_keys($x = $absents($a, $b, $tousB)), array_values($x)), 0, 20),
        'only_b' => array_slice(array_map(fn($mot, $nb) => ['mot' => $mot, 'nb' => $nb], array_keys($x = $absents($b, $a, $tousA)), array_values($x)), 0, 20),
    ];
}

function compareStructure(array $a, array $b): array {
    $ea = $a['episode'];
    $eb = $b['episode'];
    $fields = [
        ['label' => 'Jet', 'key' => 'jet'],
        ['label' => 'État', 'key' => 'etat_episode'],
        ['label' => 'Arc', 'key' => 'arc_nom'],
        ['label' => 'Moment journée', 'key' => 'moment_journee'],
        ['label' => 'Flashback', 'key' => 'est_flashback'],
        ['label' => 'Pages', 'key' => 'nb_pages'],
        ['label' => 'Scènes détectées', 'key' => 'nb_scenes'],
        ['label' => 'Durée estimée', 'key' => 'duree_estimee_min'],
    ];

    $rows = [];
    foreach ($fields as $field) {
        $key = $field['key'];
        $va = $ea[$key] ?? null;
        $vb = $eb[$key] ?? null;
        $rows[] = [
            'label' => $field['label'],
            'cle' => $key,
            'a' => $va,
            'b' => $vb,
            'same' => $va !== null && $va !== '' && (string)$va === (string)$vb,
        ];
    }

    return [
        'rows' => $rows,
        'plages_a' => $a['plages'],
        'plages_b' => $b['plages'],
    ];
}

function compareScenes(array $a, array $b): array {
    $out = [];

    foreach ($a['scenes'] as $sceneA) {
        $persosA = array_values(array_unique(array_map('strval', $sceneA['persos'] ?? [])));
        $lieuxA = array_values(array_unique(array_map('intval', $sceneA['lieux_detectes'] ?? [])));
        $lieuRawA = normaliserComparaisonTexte($sceneA['lieu_raw'] ?? '');

        foreach ($b['scenes'] as $sceneB) {
            $persosB = array_values(array_unique(array_map('strval', $sceneB['persos'] ?? [])));
            $lieuxB = array_values(array_unique(array_map('intval', $sceneB['lieux_detectes'] ?? [])));
            $lieuRawB = normaliserComparaisonTexte($sceneB['lieu_raw'] ?? '');

            $sharedPersos = array_values(array_intersect($persosA, $persosB));
            $sharedLieux = array_values(array_intersect($lieuxA, $lieuxB));
            $score = count($sharedPersos) * 2 + count($sharedLieux) * 4;
            if ($lieuRawA && $lieuRawA === $lieuRawB) $score += 3;

            $motsA = (int)($sceneA['nb_mots'] ?? 0);
            $motsB = (int)($sceneB['nb_mots'] ?? 0);
            if ($motsA > 0 && $motsB > 0 && abs($motsA - $motsB) <= max(30, min($motsA, $motsB) * 0.3)) $score += 1;

            if ($score < 4) continue;
            $out[] = [
                'score' => $score,
                'scene_a' => [
                    'index' => (int)$sceneA['scene_index'] + 1,
                    'lieu_raw' => $sceneA['lieu_raw'] ?? '',
                    'slugline' => $sceneA['slugline'] ?? '',
                    'nb_mots' => $motsA,
                    'nb_repliques' => (int)($sceneA['nb_repliques'] ?? 0),
                ],
                'scene_b' => [
                    'index' => (int)$sceneB['scene_index'] + 1,
                    'lieu_raw' => $sceneB['lieu_raw'] ?? '',
                    'slugline' => $sceneB['slugline'] ?? '',
                    'nb_mots' => $motsB,
                    'nb_repliques' => (int)($sceneB['nb_repliques'] ?? 0),
                ],
                'shared_personnages' => $sharedPersos,
                'shared_lieux' => $sharedLieux,
                'same_lieu_raw' => $lieuRawA && $lieuRawA === $lieuRawB,
            ];
        }
    }

    usort($out, fn($x, $y) => $y['score'] <=> $x['score']);
    return array_slice($out, 0, 12);
}

function handleComparateur(PDO $db, string $method, array $body): void {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Méthode non autorisée']);
        return;
    }

    $idA = (int)($body['episode_a_id'] ?? 0);
    $idB = (int)($body['episode_b_id'] ?? 0);
    if (!$idA || !$idB || $idA === $idB) {
        http_response_code(400);
        echo json_encode(['error' => 'Choisis deux épisodes différents']);
        return;
    }

    $a = getEpisodeCompareBundle($db, $idA);
    $b = getEpisodeCompareBundle($db, $idB);
    if (!$a || !$b) {
        http_response_code(404);
        echo json_encode(['error' => 'Épisode introuvable']);
        return;
    }

    $promesses = getPromessesForEpisodes($db, [$idA, $idB]);
    $promessesA = array_values(array_filter($promesses, fn($p) => !empty($p['episode_roles'][$idA])));
    $promessesB = array_values(array_filter($promesses, fn($p) => !empty($p['episode_roles'][$idB])));
    $promessesShared = array_values(array_filter($promesses, fn($p) => !empty($p['episode_roles'][$idA]) && !empty($p['episode_roles'][$idB])));

    $personnages = compareById($a['personnages'], $b['personnages']);
    $lieux = compareById($a['lieux'], $b['lieux']);
    $themes = compareById($a['themes'], $b['themes']);
    $tous = fn(array $x) => array_column(getEpisodeTopWords($db, (string)($x['episode']['texte_episode'] ?? ''), null), 'mot');
    $mots = compareWords($a['mots'], $b['mots'], $tous($a), $tous($b));
    $scenes = compareScenes($a, $b);

    $score = min(100,
        count($personnages['shared']) * 8
        + count($lieux['shared']) * 10
        + count($themes['shared']) * 10
        + count($promessesShared) * 12
        + min(20, count($mots['shared']))
        + min(20, count($scenes) * 3)
    );

    echo json_encode([
        'episode_a' => [
            'id' => (int)$a['episode']['id'],
            'code' => codeEpisode($a['episode']),
            'titre' => $a['episode']['titre'] ?? '',
            'saison_couleur' => $a['episode']['saison_couleur'] ?? null,
            'resume' => $a['episode']['resume'] ?? null,
            'stats' => [
                'nb_repliques_total' => (int)($a['episode']['nb_repliques_total'] ?? 0),
                'nb_mots' => (int)($a['episode']['nb_mots'] ?? 0),
                'nb_scenes' => (int)($a['episode']['nb_scenes'] ?? 0),
                'duree_estimee_min' => (int)($a['episode']['duree_estimee_min'] ?? 0),
            ],
        ],
        'episode_b' => [
            'id' => (int)$b['episode']['id'],
            'code' => codeEpisode($b['episode']),
            'titre' => $b['episode']['titre'] ?? '',
            'saison_couleur' => $b['episode']['saison_couleur'] ?? null,
            'resume' => $b['episode']['resume'] ?? null,
            'stats' => [
                'nb_repliques_total' => (int)($b['episode']['nb_repliques_total'] ?? 0),
                'nb_mots' => (int)($b['episode']['nb_mots'] ?? 0),
                'nb_scenes' => (int)($b['episode']['nb_scenes'] ?? 0),
                'duree_estimee_min' => (int)($b['episode']['duree_estimee_min'] ?? 0),
            ],
        ],
        'score_miroir' => $score,
        'personnages' => $personnages,
        'lieux' => $lieux,
        'themes' => $themes,
        'mots' => $mots,
        'promesses' => [
            'shared' => $promessesShared,
            'episode_a' => $promessesA,
            'episode_b' => $promessesB,
        ],
        'structure' => compareStructure($a, $b),
        'scenes_similaires' => $scenes,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function getEpisodeDetail(PDO $db, int $id): array {
    $stmt = $db->prepare("
        SELECT e.*, s.numero as saison_numero, s.couleur as saison_couleur, s.nom as saison_nom
        FROM episodes e JOIN saisons s ON s.id = e.saison_id WHERE e.id = ?
    ");
    $stmt->execute([$id]);
    $ep = $stmt->fetch();
    if (!$ep) return [];

    // Personnages
    $stmt = $db->prepare("
        SELECT ep.*, p.prenom, p.couleur_identite, p.est_principal, p.id as personnage_id
        FROM episode_personnages ep
        JOIN personnages p ON p.id = ep.personnage_id
        WHERE ep.episode_id = ?
        ORDER BY p.est_principal DESC, p.prenom
    ");
    $stmt->execute([$id]);
    $ep['personnages'] = $stmt->fetchAll();

    // Extras
    $stmt = $db->prepare('SELECT * FROM episode_extras WHERE episode_id = ?');
    $stmt->execute([$id]);
    $ep['extras'] = $stmt->fetchAll();

    // Lieux
    $stmt = $db->prepare("
        SELECT el.*, l.nom as lieu_nom
        FROM episode_lieux el
        JOIN lieux l ON l.id = el.lieu_id
        WHERE el.episode_id = ?
    ");
    $stmt->execute([$id]);
    $ep['lieux'] = $stmt->fetchAll();

    // Lieux autres
    if ($ep['lieux_autres']) {
        $items = array_filter(array_map('trim', explode(',', $ep['lieux_autres'])));
        $ep['lieux_autres'] = array_values(array_map(fn($x) => ['description' => $x], $items));
    } else {
        $ep['lieux_autres'] = [];
    }

    // Thèmes
    $stmt = $db->prepare("
        SELECT et.*, t.nom as theme_nom, t.couleur
        FROM episode_themes et
        JOIN themes t ON t.id = et.theme_id
        WHERE et.episode_id = ?
    ");
    $stmt->execute([$id]);
    $ep['themes'] = $stmt->fetchAll();

    // Stats texte
    $stmt = $db->prepare('SELECT * FROM episode_stats WHERE episode_id = ?');
    $stmt->execute([$id]);
    $ep['stats'] = $stmt->fetch() ?: null;

    attachEpisodeChronology($db, $ep);
    $ep['intrigues_sup'] = (object)(fetchIntriguesSup($db)[$id] ?? []);

    return $ep;
}

function createEpisode(PDO $db, array $body): int {
    $chron = normalizeEpisodeChronology($body);
    $la = $db->prepare("SELECT 1 FROM episodes WHERE saison_id = ? AND numero_episode = ? AND COALESCE(titre, '') = ?");
    $la->execute([(int)exigerTexte($body, 'saison_id'), (int)exigerTexte($body, 'numero_episode'), texteCorps($body['titre'] ?? '')]);
    if ($la->fetchColumn()) throw new RequeteInvalide('Cet épisode existe déjà : même saison, même numéro, même titre.');

    $st = $db->prepare("
        INSERT INTO episodes (saison_id, numero_episode, titre, titre_fr, date_diege, code, jet, avancement, nb_pages,
            intrigue_a, intrigue_b, intrigue_c, resume, faux_site_web, commentaires, lieux_autres, etat_episode,
            date_debut_ecriture, date_debut_qual, date_fin_ecriture, date_fin_qual,
            moment_journee, est_flashback, date_flashback_origine, arc_nom, arc_partie, arc_total)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ");
    $st->execute([
        (int)exigerTexte($body, 'saison_id'), (int)exigerTexte($body, 'numero_episode'), $body['titre'] ?? null,
        $body['titre_fr'] ?? null,
        $chron['date_diege'], $body['code'] ?? null, $body['jet'] ?? '1er jet',
        nombreEntre($body['avancement'] ?? 0, 0, 100), nombreEntre($body['nb_pages'] ?? 0, 0, 100000),
        $body['intrigue_a'] ?? null, $body['intrigue_b'] ?? null, $body['intrigue_c'] ?? null,
        $body['resume'] ?? null,
        $body['faux_site_web'] ?? null, $body['commentaires'] ?? null,
        lieuxAutresEnTexte($body['lieux_autres'] ?? null),
        $body['etat_episode'] ?? null,
        $body['date_debut_ecriture'] ?? null, $body['date_debut_qual'] ?? 'exacte',
        $body['date_fin_ecriture'] ?? null,   $body['date_fin_qual'] ?? 'exacte',
        $chron['moment_journee'], $chron['est_flashback'], $chron['date_flashback_origine'],
        $chron['arc_nom'], $chron['arc_partie'], $chron['arc_total'],
    ]);
    $epId = (int)$db->lastInsertId();
    saveEpisodeRelations($db, $epId, $body);
    return $epId;
}

// La fiche lue donne une liste, le formulaire un texte : les deux s'enregistrent pareil
function lieuxAutresEnTexte($v): ?string {
    if (is_array($v)) $v = implode(', ', array_filter(array_map(fn($x) => trim((string)(is_array($x) ? ($x['description'] ?? '') : $x)), $v)));
    return $v === null ? null : (string)$v;
}

function updateEpisode(PDO $db, int $id, array $body): void {
    $chron = normalizeEpisodeChronology($body);
    $place = getEpisodeOrder($db, $id);

    $st = $db->prepare("
        UPDATE episodes SET saison_id=?, numero_episode=?, titre=?, titre_fr=?, date_diege=?, code=?, jet=?,
            avancement=?, nb_pages=?, intrigue_a=?, intrigue_b=?, intrigue_c=?, resume=?,
            faux_site_web=?, commentaires=?, lieux_autres=?, etat_episode=?,
            date_debut_ecriture=?, date_debut_qual=?, date_fin_ecriture=?, date_fin_qual=?,
            moment_journee=?, est_flashback=?, date_flashback_origine=?, arc_nom=?, arc_partie=?, arc_total=?,
            updated_at=CURRENT_TIMESTAMP
        WHERE id=?
    ");
    $st->execute([
        (int)exigerTexte($body, 'saison_id'), (int)exigerTexte($body, 'numero_episode'), $body['titre'] ?? null,
        $body['titre_fr'] ?? null,
        $chron['date_diege'], $body['code'] ?? null, $body['jet'] ?? '1er jet',
        nombreEntre($body['avancement'] ?? 0, 0, 100), nombreEntre($body['nb_pages'] ?? 0, 0, 100000),
        $body['intrigue_a'] ?? null, $body['intrigue_b'] ?? null, $body['intrigue_c'] ?? null,
        $body['resume'] ?? null,
        $body['faux_site_web'] ?? null, $body['commentaires'] ?? null,
        lieuxAutresEnTexte($body['lieux_autres'] ?? null),
        $body['etat_episode'] ?? null,
        $body['date_debut_ecriture'] ?? null, $body['date_debut_qual'] ?? 'exacte',
        $body['date_fin_ecriture'] ?? null,   $body['date_fin_qual'] ?? 'exacte',
        $chron['moment_journee'], $chron['est_flashback'], $chron['date_flashback_origine'],
        $chron['arc_nom'], $chron['arc_partie'], $chron['arc_total'],
        $id
    ]);
    saveEpisodeRelations($db, $id, $body);
    if ($place && $place != getEpisodeOrder($db, $id)) revoirPasEncore($db, $id);
}

// Intrigues au-delà de A, B et C. Absentes du corps : celles déjà enregistrées ne bougent pas.
function saveEpisodeIntrigues(PDO $db, int $epId, array $intrigues): void {
    foreach ($intrigues as $lettre => $texte) {
        $texte = trim((string)$texte);
        if ($texte === '') {
            $db->prepare('DELETE FROM episode_intrigues WHERE episode_id = ? AND lettre = ?')->execute([$epId, $lettre]);
        } else {
            $db->prepare('
                INSERT INTO episode_intrigues (episode_id, lettre, texte) VALUES (?, ?, ?)
                ON CONFLICT(episode_id, lettre) DO UPDATE SET texte = excluded.texte
            ')->execute([$epId, $lettre, $texte]);
        }
    }
}

function fetchIntriguesSup(PDO $db): array {
    $parEpisode = [];
    foreach ($db->query('SELECT episode_id, lettre, texte FROM episode_intrigues ORDER BY lettre')->fetchAll() as $r) {
        $parEpisode[(int)$r['episode_id']][$r['lettre']] = $r['texte'];
    }
    return $parEpisode;
}

function saveEpisodeRelations(PDO $db, int $epId, array $body): void {
    if (isset($body['intrigues_sup']) && is_array($body['intrigues_sup'])) saveEpisodeIntrigues($db, $epId, $body['intrigues_sup']);
    if (array_key_exists('source', $body)) $db->prepare('UPDATE episodes SET source = ? WHERE id = ?')->execute([texteCorps($body['source'] ?? '') ?: null, $epId]);

    // Une fiche restée ouverte peut citer un personnage, un décor ou un thème supprimé depuis : on le laisse de côté, le reste est gardé
    $existe = function (string $table, $id) use ($db): bool {
        $st = $db->prepare("SELECT 1 FROM $table WHERE id = ?");
        $st->execute([(int)$id]);
        return (bool)$st->fetchColumn();
    };

    // Un personnage, un décor ou un thème que la fiche ne cite pas ne bouge pas : elle a pu s'ouvrir avant qu'il existe.
    // Pour les répliques comptées dans le script, celles de la fiche passent seulement si elle en donne
    $st = $db->prepare('SELECT personnage_id, nb_repliques FROM episode_personnages WHERE episode_id = ?');
    $st->execute([$epId]);
    $repliques = array_column($st->fetchAll(), 'nb_repliques', 'personnage_id');
    foreach ($body['personnages'] ?? [] as $p) {
        $db->prepare('DELETE FROM episode_personnages WHERE episode_id = ? AND personnage_id = ?')->execute([$epId, (int)($p['personnage_id'] ?? 0)]);
        if (!$existe('personnages', $p['personnage_id'] ?? 0)) continue;
        $db->prepare('INSERT INTO episode_personnages (episode_id, personnage_id, present, nb_repliques) VALUES (?,?,?,?)')
           ->execute([$epId, $p['personnage_id'], $p['present'] ?? 0, $p['nb_repliques'] ?? $repliques[(int)$p['personnage_id']] ?? 0]);
    }

    // Extras
    $db->prepare('DELETE FROM episode_extras WHERE episode_id = ?')->execute([$epId]);
    foreach ($body['extras'] ?? [] as $x) {
        if (!empty($x['nom'])) {
            $db->prepare('INSERT INTO episode_extras (episode_id, nom, nb_repliques) VALUES (?,?,?)')
               ->execute([$epId, $x['nom'], $x['nb_repliques'] ?? 0]);
        }
    }

    // Lieux
    foreach ($body['lieux'] ?? [] as $l) {
        $db->prepare('DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?')->execute([$epId, (int)($l['lieu_id'] ?? 0)]);
        if (!$existe('lieux', $l['lieu_id'] ?? 0)) continue;
        $db->prepare('INSERT INTO episode_lieux (episode_id, lieu_id, statut) VALUES (?,?,?)')
           ->execute([$epId, $l['lieu_id'], $l['statut'] ?? 'absent']);
    }

    // Thèmes : une intensité vide retire le thème
    foreach ($body['themes'] ?? [] as $t) {
        $db->prepare('DELETE FROM episode_themes WHERE episode_id = ? AND theme_id = ?')->execute([$epId, (int)($t['theme_id'] ?? 0)]);
        if (!empty($t['intensite']) && $existe('themes', $t['theme_id'] ?? 0)) {
            $db->prepare('INSERT INTO episode_themes (episode_id, theme_id, intensite) VALUES (?,?,?)')
               ->execute([$epId, $t['theme_id'], $t['intensite']]);
        }
    }

    // Chronologie : plages temporelles
    $chron = normalizeEpisodeChronology($body);
    $db->prepare('DELETE FROM episode_plages WHERE episode_id = ?')->execute([$epId]);
    foreach ($chron['plages_temporelles'] as $plage) {
        $db->prepare('
            INSERT INTO episode_plages (episode_id, date_plage, moment, importance, est_flashback, date_flashback_origine)
            VALUES (?,?,?,?,?,?)
        ')->execute([
            $epId,
            $plage['date'],
            $plage['moment'],
            $plage['importance'],
            $plage['est_flashback'],
            $plage['date_flashback_origine'],
        ]);
    }

    // Chronologie : liens flashbacks / flashforwards / références
    $db->prepare('DELETE FROM episode_liens WHERE episode_id = ?')->execute([$epId]);
    foreach ($body['liens'] ?? [] as $lien) {
        $episodeLieId = (int)($lien['episode_lie_id'] ?? 0);
        if ($episodeLieId <= 0 || $episodeLieId === $epId || !$existe('episodes', $episodeLieId)) continue;
        $db->prepare('INSERT INTO episode_liens (episode_id, episode_lie_id, type_lien) VALUES (?,?,?)')
           ->execute([$epId, $episodeLieId, $lien['type_lien'] ?? 'flashback']);
    }

    // Mentions d'autres épisodes
    $db->prepare('DELETE FROM episode_mentions WHERE episode_id = ?')->execute([$epId]);
    foreach ($body['mentions'] ?? [] as $mention) {
        $episodeMentionneId = (int)($mention['episode_mentionne_id'] ?? 0);
        if ($episodeMentionneId <= 0 || $episodeMentionneId === $epId || !$existe('episodes', $episodeMentionneId)) continue;
        $db->prepare('INSERT INTO episode_mentions (episode_id, episode_mentionne_id, niveau) VALUES (?,?,?)')
           ->execute([$epId, $episodeMentionneId, $mention['niveau'] ?? 'mineure']);
    }
}

function attachEpisodeChronology(PDO $db, array &$ep): void {
    $stmt = $db->prepare("
        SELECT id, date_plage as date, moment, COALESCE(importance, 'principal') as importance,
               est_flashback, date_flashback_origine
        FROM episode_plages
        WHERE episode_id = ?
        ORDER BY id
    ");
    $stmt->execute([$ep['id']]);
    $ep['plages_temporelles'] = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT el.id, el.episode_lie_id, el.type_lien,
               e.titre as ep_titre, e.numero_episode as ep_num, s.numero as ep_saison
        FROM episode_liens el
        JOIN episodes e ON e.id = el.episode_lie_id
        JOIN saisons s ON s.id = e.saison_id
        WHERE el.episode_id = ?
        ORDER BY el.id
    ");
    $stmt->execute([$ep['id']]);
    $ep['liens'] = $stmt->fetchAll();

    $stmt = $db->prepare("
        SELECT em.id, em.episode_mentionne_id, em.niveau,
               e.titre as ep_titre, e.numero_episode as ep_num, s.numero as ep_saison
        FROM episode_mentions em
        JOIN episodes e ON e.id = em.episode_mentionne_id
        JOIN saisons s ON s.id = e.saison_id
        WHERE em.episode_id = ?
        ORDER BY em.id
    ");
    $stmt->execute([$ep['id']]);
    $ep['mentions'] = $stmt->fetchAll();
}

function normalizeEpisodeChronology(array $body): array {
    $plages = normalizeEpisodePlages($body['plages_temporelles'] ?? []);
    $firstPlage = $plages[0] ?? null;
    $firstFlashbackPlage = null;
    foreach ($plages as $plage) {
        if (!empty($plage['est_flashback'])) {
            $firstFlashbackPlage = $plage;
            break;
        }
    }

    $dateDiege = $body['date_diege'] ?? null;
    if (!$dateDiege && $firstPlage) {
        $dateDiege = $firstPlage['date'];
    }

    $momentJournee = $body['moment_journee'] ?? null;
    if (!$momentJournee || $momentJournee === 'inconnu') {
        $momentJournee = $firstPlage['moment'] ?? 'inconnu';
    }

    $estFlashback = (int)($body['est_flashback'] ?? 0);
    if (!$estFlashback && $firstFlashbackPlage) {
        $estFlashback = 1;
    }

    $dateFlashbackOrigine = $body['date_flashback_origine'] ?? null;
    if (!$dateFlashbackOrigine && $firstFlashbackPlage) {
        $dateFlashbackOrigine = $firstFlashbackPlage['date_flashback_origine'];
    }

    return [
        'date_diege' => $dateDiege ?: null,
        'moment_journee' => $momentJournee ?: 'inconnu',
        'est_flashback' => $estFlashback ? 1 : 0,
        'date_flashback_origine' => $dateFlashbackOrigine ?: null,
        'arc_nom' => !empty($body['arc_nom']) ? $body['arc_nom'] : null,
        'arc_partie' => isset($body['arc_partie']) && $body['arc_partie'] !== '' ? (int)$body['arc_partie'] : null,
        'arc_total' => isset($body['arc_total']) && $body['arc_total'] !== '' ? (int)$body['arc_total'] : null,
        'plages_temporelles' => $plages,
    ];
}

function normalizeEpisodePlages(array $plages): array {
    $result = [];
    foreach ($plages as $plage) {
        $date = $plage['date'] ?? null;
        $moment = $plage['moment'] ?? 'inconnu';
        $importance = normalizePlageImportance($plage['importance'] ?? 'principal');
        $estFlashback = (int)($plage['est_flashback'] ?? 0);
        $dateFlashbackOrigine = $plage['date_flashback_origine'] ?? null;

        if (!$date && $moment === 'inconnu' && !$estFlashback && !$dateFlashbackOrigine) {
            continue;
        }

        $result[] = [
            'date' => $date ?: null,
            'moment' => $moment ?: 'inconnu',
            'importance' => $importance,
            'est_flashback' => $estFlashback ? 1 : 0,
            'date_flashback_origine' => $dateFlashbackOrigine ?: null,
        ];
    }
    return $result;
}

function normalizePlageImportance(?string $importance): string {
    $importance = $importance ?: 'principal';
    if ($importance === 'na' || $importance === 'n/a' || $importance === 'non-applicable') {
        return 'non_applicable';
    }
    return in_array($importance, ['principal', 'secondaire', 'non_applicable'], true)
        ? $importance
        : 'principal';
}

// ===================== FRISE =====================

function handleFrise(PDO $db, string $method, ?int $id, array $body): void {
    ensureFriseSchema($db);

    switch ($method) {
        case 'GET':
            if ($id) {
                echo json_encode(getFriseEpisode($db, $id) ?: []);
            } else {
                echo json_encode(getFriseEpisodes($db));
            }
            break;
        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['error' => 'ID épisode manquant']);
                return;
            }
            updateFriseEpisode($db, $id, $body);
            echo json_encode(['ok' => true]);
            break;
        default:
            http_response_code(405);
            echo json_encode(['error' => 'Méthode non autorisée']);
    }
}

function ensureFriseSchema(PDO $db): void {
    try { $db->exec("ALTER TABLE episodes ADD COLUMN moment_journee TEXT DEFAULT 'inconnu'"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN est_flashback INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episodes ADD COLUMN date_flashback_origine TEXT DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE episode_plages ADD COLUMN importance TEXT DEFAULT 'principal'"); } catch (Exception $e) {}
    try { $db->exec("
        CREATE TABLE IF NOT EXISTS episode_plages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL,
            date_plage TEXT DEFAULT NULL,
            moment TEXT DEFAULT 'inconnu',
            importance TEXT DEFAULT 'principal',
            est_flashback INTEGER DEFAULT 0,
            date_flashback_origine TEXT DEFAULT NULL,
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE
        )
    "); } catch (Exception $e) {}
}

function getFriseEpisodes(PDO $db): array {
    $rows = $db->query("
        SELECT e.id, e.saison_id, e.numero_episode, e.titre, e.date_diege,
               e.moment_journee, e.est_flashback, e.date_flashback_origine,
               e.arc_nom, e.arc_partie, e.arc_total,
               s.numero as saison_numero, s.couleur as saison_couleur, s.nom as saison_nom
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        ORDER BY s.numero, e.numero_episode
    ")->fetchAll();

    foreach ($rows as &$row) {
        attachEpisodeChronology($db, $row);
    }

    return $rows;
}

function getFriseEpisode(PDO $db, int $id): ?array {
    $stmt = $db->prepare("
        SELECT e.id, e.saison_id, e.numero_episode, e.titre, e.date_diege,
               e.moment_journee, e.est_flashback, e.date_flashback_origine,
               e.arc_nom, e.arc_partie, e.arc_total,
               s.numero as saison_numero, s.couleur as saison_couleur, s.nom as saison_nom
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        WHERE e.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) return null;

    attachEpisodeChronology($db, $row);
    return $row;
}

function updateFriseEpisode(PDO $db, int $id, array $body): void {
    $dateDiege = !empty($body['date_diege']) ? $body['date_diege'] : null;
    $moment = !empty($body['moment_journee']) ? $body['moment_journee'] : 'inconnu';
    $estFlashback = !empty($body['est_flashback']) ? 1 : 0;
    $dateFlashback = $estFlashback && !empty($body['date_flashback_origine'])
        ? $body['date_flashback_origine']
        : null;

    $stmt = $db->prepare("
        UPDATE episodes
        SET date_diege = ?,
            moment_journee = ?,
            est_flashback = ?,
            date_flashback_origine = ?,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ");
    $stmt->execute([$dateDiege, $moment, $estFlashback, $dateFlashback, $id]);

    // Le jour principal, même s'il n'est pas noté en premier : un jour secondaire ne prend pas sa place
    $stmt = $db->prepare("SELECT id FROM episode_plages WHERE episode_id = ? ORDER BY (COALESCE(importance, 'principal') = 'principal') DESC, id LIMIT 1");
    $stmt->execute([$id]);
    $plageId = $stmt->fetchColumn();

    if ($plageId) {
        $db->prepare("
            UPDATE episode_plages
            SET date_plage = ?, moment = ?, importance = 'principal', est_flashback = ?, date_flashback_origine = ?
            WHERE id = ?
        ")->execute([$dateDiege, $moment, $estFlashback, $dateFlashback, $plageId]);
    } elseif ($dateDiege || $moment !== 'inconnu' || $estFlashback || $dateFlashback) {
        $db->prepare("
            INSERT INTO episode_plages (episode_id, date_plage, moment, importance, est_flashback, date_flashback_origine)
            VALUES (?,?,?,?,?,?)
        ")->execute([$id, $dateDiege, $moment, 'principal', $estFlashback, $dateFlashback]);
    }
}

// ===================== PERSONNAGES =====================

function ensurePersonnageEditorialSchema(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS personnage_moments_decisifs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            personnage_id INTEGER NOT NULL,
            episode_id INTEGER DEFAULT NULL,
            titre TEXT,
            type_moment TEXT DEFAULT 'Décision',
            description TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (personnage_id) REFERENCES personnages(id) ON DELETE CASCADE,
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE SET NULL
        )
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS personnage_signatures (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            personnage_id INTEGER NOT NULL,
            episode_id INTEGER DEFAULT NULL,
            expression TEXT NOT NULL,
            note TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (personnage_id) REFERENCES personnages(id) ON DELETE CASCADE,
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE SET NULL
        )
    ");
}

function normaliserNomPersoPourMatch(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(['é','è','ê','ë'], 'e', $s);
    $s = str_replace(['à','â','ä'], 'a', $s);
    $s = str_replace(['î','ï'], 'i', $s);
    $s = str_replace(['ô','ö'], 'o', $s);
    $s = str_replace(['ù','û','ü'], 'u', $s);
    $s = str_replace(['ç'], 'c', $s);
    $s = str_replace(['-', '_', '.', '’', "'"], ' ', $s);
    return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
}

function personnageLabel(array $p): string {
    return trim(($p['prenom'] ?? '') . ' ' . ($p['nom'] ?? '')) ?: ($p['nom_affichage'] ?? ('Personnage #' . ($p['id'] ?? '?')));
}

// À appeler avant toute lecture de script : les règles de Config → Noms détectés, et les noms des fiches
function contexteNoms(PDO $db): void {
    reglesNoms($db);
    nomsDesFiches($db);
}

// Les noms des fiches tels qu'on les compare. Chargés par contexteNoms(), comme les règles
function nomsDesFiches(?PDO $db = null): array {
    static $noms = [];
    if ($db) $noms = nomsDeCesFiches($db->query('SELECT prenom, nom, nom_affichage FROM personnages')->fetchAll());
    return $noms;
}

function nomsDeCesFiches(array $personnages): array {
    $noms = [];
    foreach ($personnages as $p) {
        // Une abréviation d'une lettre ne suffit pas : « M », « U », « R », « S » épelés l'un sous l'autre ne sont pas des personnages
        foreach ([$p['prenom'], mb_strlen(trim((string)$p['nom_affichage'])) > 1 ? $p['nom_affichage'] : '', trim($p['prenom'] . ' ' . $p['nom'])] as $x) if (($n = normaliserNomPersoPourMatch((string)$x)) !== '') $noms[$n] = $x;
    }
    return $noms;
}

// « PAUL ET LÉA », « PAUL / LÉA » : une réplique dite à plusieurs, si chacun a sa fiche. Sinon, une liste vide
function nomsReunis(string $nom): array {
    $parts = array_map('trim', preg_split('/\s+(?:ET|&)\s+|\s*\/\s*/iu', $nom) ?: []);
    if (count($parts) < 2) return [];
    foreach ($parts as $p) if (!isset(nomsDesFiches()[normaliserNomPersoPourMatch($p)])) return [];
    return $parts;
}

// Correspondance exacte ou par alias : les noms ambigus passent par Config → Noms détectés
function matcherPersonnageDepuisNom(string $nom, array $personnages): ?array {
    $nomN = normaliserNomPersoPourMatch($nom);
    if (!$nomN) return null;

    $regle = reglesNoms()[$nomN] ?? null;
    if ($regle && $regle['regle'] === 'alias') {
        foreach ($personnages as $p) {
            if ((int)$p['id'] === (int)$regle['personnage_id']) return $p;
        }
    }

    // Rangées par nom une fois pour toutes : la même liste sert à relire des centaines d'épisodes
    static $liste = null;
    static $index = [];
    if ($liste !== $personnages) {
        $liste = $personnages;
        $index = $familles = [];
        foreach ($personnages as $k => $p) {
            $prenomN = normaliserNomPersoPourMatch($p['prenom'] ?? '');
            $nomFamN = normaliserNomPersoPourMatch($p['nom'] ?? '');
            foreach ([$prenomN, normaliserNomPersoPourMatch($p['nom_affichage'] ?? ''), trim($prenomN . ' ' . $nomFamN)] as $n) if ($n !== '') $index[$n] ??= $k;
            if ($nomFamN !== '') $familles[$nomFamN] ??= $k;
        }
        // « CLÉMENT » : le personnage qui se prénomme Clément d'abord, puis celui dont c'est le nom de famille
        $index += $familles;
    }
    return isset($index[$nomN]) ? $personnages[$index[$nomN]] : null;
}

// Un nom seul sur sa ligne : « PAUL », « M. DUPONT (OFF) », et « PAUL / LÉA » si les deux ont leur fiche
function nomEnTeteDeReplique(string $ligne): ?string {
    if (ancienneLecture()) return preg_match('/^([' . ANCIEN_NOM . '][' . ANCIEN_NOM . '\s\'\-\d]{0,35})(\s*\(.*\))?$/u', $ligne, $m) ? trim($m[1]) : null;
    if (str_starts_with($ligne, NOM_LU)) return trim(substr($ligne, strlen(NOM_LU)));
    // En Fountain, « PAUL ^ » parle en même temps que le précédent, et « @McDonald » est un nom malgré ses minuscules
    $ligne = (string)preg_replace('/\s*\^$/u', '', $ligne);
    if (preg_match('/^@(\p{Lu}[^()]{0,35}?)(\s*\(.*\))?$/u', $ligne, $m)) return trim($m[1]);
    if (preg_match('/^(' . NOM_CAPITALES . ')(\s*\(.*\))?$/u', $ligne, $m)) return trim($m[1]);
    if (!preg_match('/^(\p{Lu}[^()a-z]*[\/&][^()a-z]*?)\s*(?:\(.*\))?$/u', $ligne, $m)) return null;
    return nomsReunis($m[1]) ? trim($m[1]) : null;
}

// « PAUL : Bonjour. », « GARDE 1 (off) : Bonjour. » : [le nom, sa réplique]. « Je précise : … » est une phrase, « DÉPART 12:30 » une heure
function repliqueEnLigne(string $ligne): ?array {
    $motif = ancienneLecture() ? '/^([' . ANCIEN_NOM . '][A-Za-zÀ-ÿ\s\-\']{0,25})\s*:\s*(.+)/u' : '/^(' . NOM_EN_LIGNE . ')\s*(?:\([^()]{1,60}\)\s*)?(?!(?<=\d):\d):\s*(.+)/u';
    return preg_match($motif, $ligne, $m) && estNomEnLigne(trim($m[1])) ? [trim($m[1]), trim($m[2])] : null;
}

// Le nom affiché dans les graphiques, par identifiant : le prénom, avec le nom de famille si deux personnages ont le même prénom
function nomsCourts(array $personnages): array {
    $cle = fn($p) => normaliserNomPersoPourMatch((string)$p['prenom']);
    $memes = array_count_values(array_map($cle, $personnages));
    $courts = [];
    foreach ($personnages as $p) {
        $prenom = trim((string)$p['prenom']);
        $courts[(int)$p['id']] = $prenom === '' || $memes[$cle($p)] > 1 ? personnageLabel($p) : $prenom;
    }
    return $courts;
}

/**
 * Une fiche renommée, ou un second « Paul » qui fait passer le premier à « Paul Morel » :
 * ses états, ce qu'il sait des secrets et ses notes d'arc suivent le nouveau nom.
 */
function suivreNoms(PDO $db, array $avant): void {
    $avant = nomsCourts($avant);
    $apres = nomsCourts($db->query('SELECT id, prenom, nom, nom_affichage FROM personnages')->fetchAll());
    $change = [];
    // Une fiche toute neuve peut prendre le nom (« Paul », à côté de Paul Martin) : les notes restent à celui qui les avait
    foreach ($apres as $id => $n) if (isset($avant[$id]) && $avant[$id] !== $n && !in_array($avant[$id], array_intersect_key($apres, $avant), true)) $change[$avant[$id]] ??= $n;
    if (!$change) return;
    // Une fiche supprimée laisse son nom à un autre : ses notes ne deviennent pas les siennes
    foreach (array_diff_key($avant, $apres) as $n) if (in_array($n, $change, true) && !in_array($n, array_intersect_key($avant, $apres), true)) $change = [$n => "$n (fiche supprimée)"] + $change;
    $neuf = fn($n) => is_string($n) ? $change[$n] ?? $n : $n;
    $etats = lireNoteJson($db, 'etats');
    if (is_array($etats['etats'] ?? null)) {
        foreach ($etats['etats'] as &$e) if (is_array($e)) foreach (['nom', 'avec'] as $c) if (isset($e[$c])) $e[$c] = $neuf($e[$c]);
        unset($e);
        ecrireNoteJson($db, 'etats', $etats);
    }
    $secrets = lireNoteJson($db, 'secrets');
    if (is_array($secrets['secrets'] ?? null)) {
        foreach ($secrets['secrets'] as &$s) {
            if (!is_array($s) || !is_array($s['savent'] ?? null)) continue;
            $savent = [];
            foreach ($s['savent'] as $n => $q) $savent[$neuf((string)$n)] ??= $q;
            $s['savent'] = (object)$savent;
        }
        unset($s);
        ecrireNoteJson($db, 'secrets', $secrets);
    }
    $casting = lireNoteJson($db, 'casting');
    if (is_array($casting) && array_intersect_key($casting, $change)) {
        $x = [];
        foreach ($casting as $n => $c) $x[$neuf((string)$n)] ??= $c;
        ecrireNoteJson($db, 'casting', $x);
    }
    foreach ($change as $de => $vers) foreach (['arc:', 'sb-couleurs:'] as $cle) $db->prepare('UPDATE OR IGNORE analyse_notes SET cle = ? WHERE cle = ?')->execute([$cle . $vers, $cle . $de]);
}

// Reporte les répliques détectées sur episode_personnages. $relu : ce que la lecture d'avant avait compté, quand le texte est le même
function syncPresencePersonnages(PDO $db, int $epId, array $stats, ?array $relu = null): void {
    $personnages = $db->query('SELECT * FROM personnages')->fetchAll();
    // Plusieurs graphies d'un même personnage peuvent coexister dans un épisode
    $parFiche = function (array $noms) use ($personnages): array {
        [$parId, $sansFiche] = [[], 0];
        foreach ($noms as $nom => $data) {
            $nb = (int)($data['nb_repliques'] ?? 0);
            if ($p = matcherPersonnageDepuisNom((string)$nom, $personnages)) $parId[(int)$p['id']] = ($parId[(int)$p['id']] ?? 0) + $nb;
            else $sansFiche += $nb;
        }
        return [$parId, $sansFiche];
    };
    [$repliquesParId] = $parFiche($stats['repliques_par_perso']);

    // Le script fait foi : qui n'y parle plus perd ses répliques. Une présence notée à la main, sans réplique, reste.
    // Le même texte relu ne retire rien à une fiche renommée, que le script appelle encore par son ancien nom.
    [$luAvant, $sansFiche] = $parFiche($relu ?? []);
    $la = $db->prepare('SELECT personnage_id, nb_repliques FROM episode_personnages WHERE episode_id = ? AND nb_repliques > 0');
    $la->execute([$epId]);
    $vider = $db->prepare('UPDATE episode_personnages SET present = 0, nb_repliques = 0 WHERE episode_id = ? AND personnage_id = ?');
    foreach ($la->fetchAll() as $r) {
        if ($relu !== null && !isset($luAvant[(int)$r['personnage_id']]) && (int)$r['nb_repliques'] <= $sansFiche) continue;
        $vider->execute([$epId, $r['personnage_id']]);
    }

    $sync = $db->prepare('
        INSERT INTO episode_personnages (episode_id, personnage_id, present, nb_repliques) VALUES (?, ?, 1, ?)
        ON CONFLICT(episode_id, personnage_id) DO UPDATE SET present = 1, nb_repliques = excluded.nb_repliques
    ');
    foreach ($repliquesParId as $pid => $nb) $sync->execute([$epId, $pid, $nb]);
}

function addPersonnageSceneGroup(array &$bucket, string $type, array $ids, array $sceneRepliques, array $episode, array $personnagesById): void {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);
    $key = implode('-', $ids);
    if (!isset($bucket[$type][$key])) {
        $bucket[$type][$key] = [
            'type' => $type,
            'personnages' => array_map(fn($pid) => [
                'id' => $pid,
                'nom' => isset($personnagesById[$pid]) ? personnageLabel($personnagesById[$pid]) : ('Personnage #' . $pid),
                'couleur' => $personnagesById[$pid]['couleur_identite'] ?? '#888888',
            ], $ids),
            'nb_scenes' => 0,
            'nb_repliques' => 0,
            'episodes' => [],
        ];
    }

    $bucket[$type][$key]['nb_scenes']++;
    foreach ($ids as $pid) {
        $bucket[$type][$key]['nb_repliques'] += (int)($sceneRepliques[$pid] ?? 0);
    }
    $epKey = $episode['saison_numero'] . '-' . $episode['numero_episode'];
    $bucket[$type][$key]['episodes'][$epKey] = [
        'episode_id' => (int)$episode['episode_id'],
        'saison_numero' => (int)$episode['saison_numero'],
        'numero_episode' => (int)$episode['numero_episode'],
        'titre' => $episode['titre'] ?? '',
    ];
}

function personnageSceneGroupTypes(): array {
    return [
        2 => 'duos',
        3 => 'trios',
        4 => 'quatuors',
        5 => 'quintettes',
        6 => 'sextuors',
        7 => 'septuors',
        8 => 'octuors',
    ];
}

function initPersonnageSceneGroups(): array {
    $groups = [];
    foreach (personnageSceneGroupTypes() as $type) {
        $groups[$type] = [];
    }
    return $groups;
}

function combinaisonsPersonnageIds(array $ids, int $taille): array {
    $ids = array_values($ids);
    if ($taille <= 0) return [[]];
    if ($taille > count($ids)) return [];

    $out = [];
    $walk = function(int $start, array $current) use (&$walk, &$out, $ids, $taille) {
        if (count($current) === $taille) {
            $out[] = $current;
            return;
        }

        $remaining = $taille - count($current);
        for ($i = $start; $i <= count($ids) - $remaining; $i++) {
            $next = $current;
            $next[] = $ids[$i];
            $walk($i + 1, $next);
        }
    };
    $walk(0, []);
    return $out;
}

function finaliserGroupesScenes(array $groups): array {
    $out = initPersonnageSceneGroups();
    foreach (personnageSceneGroupTypes() as $type) {
        $rows = array_values($groups[$type] ?? []);
        foreach ($rows as &$row) {
            $row['nb_episodes'] = count($row['episodes']);
            $row['episodes'] = array_values($row['episodes']);
        }
        unset($row);
        usort($rows, fn($a, $b) =>
            ($b['nb_scenes'] <=> $a['nb_scenes'])
            ?: ($b['nb_repliques'] <=> $a['nb_repliques'])
            ?: ($b['nb_episodes'] <=> $a['nb_episodes'])
        );
        $out[$type] = array_slice($rows, 0, 12);
    }
    return $out;
}

function calculerGroupesScenesPersonnage(PDO $db, int $personnageId): array {
    ensureStatsTablesBackfilled($db);
    $personnages = $db->query('SELECT id, prenom, nom, nom_affichage, couleur_identite FROM personnages')->fetchAll();
    $personnagesById = [];
    foreach ($personnages as $p) $personnagesById[(int)$p['id']] = $p;

    $global = initPersonnageSceneGroups();
    $parSaison = [];

    $rows = $db->query("
        SELECT e.id as episode_id, e.titre, e.numero_episode, s.numero as saison_numero,
               ess.persos_json, ess.repliques_json
        FROM episode_stat_scenes ess
        JOIN episodes e ON e.id = ess.episode_id
        JOIN saisons s ON s.id = e.saison_id
        WHERE ess.episode_id = e.id
        ORDER BY s.numero, e.numero_episode, ess.scene_index
    ")->fetchAll();

    foreach ($rows as $sceneRow) {
        $saisonNum = (int)$sceneRow['saison_numero'];
        if (!isset($parSaison[$saisonNum])) $parSaison[$saisonNum] = initPersonnageSceneGroups();

        $repliques = json_decode($sceneRow['repliques_json'] ?? '[]', true) ?: [];
        $persos = json_decode($sceneRow['persos_json'] ?? '[]', true) ?: [];
        $sceneRepliques = [];
        $rawNames = array_unique(array_merge(array_keys($repliques), $persos));

        foreach ($rawNames as $rawName) {
            $matched = matcherPersonnageDepuisNom((string)$rawName, $personnages);
            if (!$matched) continue;
            $pid = (int)$matched['id'];
            $sceneRepliques[$pid] = ($sceneRepliques[$pid] ?? 0) + (int)($repliques[$rawName] ?? 0);
        }

        if (!isset($sceneRepliques[$personnageId])) continue;
        $others = array_values(array_filter(array_keys($sceneRepliques), fn($pid) => (int)$pid !== $personnageId));
        usort($others, fn($a, $b) => ($sceneRepliques[$b] ?? 0) <=> ($sceneRepliques[$a] ?? 0));
        $others = array_slice($others, 0, 8);
        sort($others);

        foreach (personnageSceneGroupTypes() as $size => $type) {
            $othersNeeded = $size - 1;
            if (count($others) < $othersNeeded) continue;

            foreach (combinaisonsPersonnageIds($others, $othersNeeded) as $combo) {
                $ids = array_merge([$personnageId], array_map('intval', $combo));
                addPersonnageSceneGroup($global, $type, $ids, $sceneRepliques, $sceneRow, $personnagesById);
                addPersonnageSceneGroup($parSaison[$saisonNum], $type, $ids, $sceneRepliques, $sceneRow, $personnagesById);
            }
        }
    }

    $parSaisonFinal = [];
    foreach ($parSaison as $saisonNum => $groups) {
        $parSaisonFinal[(string)$saisonNum] = finaliserGroupesScenes($groups);
    }

    return [
        'global' => finaliserGroupesScenes($global),
        'par_saison' => $parSaisonFinal,
    ];
}

function handlePersonnages(PDO $db, string $method, ?int $id, array $body): void {
    switch ($method) {
        case 'GET':
            if ($id) {
                echo json_encode(getPersonnageDetail($db, $id));
            } else {
                $totalEpisodes = (int)$db->query('SELECT COUNT(*) FROM episodes')->fetchColumn();
                $rows = $db->query("
                    SELECT p.*,
                        COUNT(DISTINCT ep.episode_id) as nb_episodes_count,
                        SUM(ep.nb_repliques) as total_repliques_sum
                    FROM personnages p
                    LEFT JOIN episode_personnages ep ON ep.personnage_id = p.id AND ep.present = 1
                    GROUP BY p.id
                    ORDER BY p.est_principal DESC, p.prenom
                ")->fetchAll();
                // Total répliques toutes séries confondues pour le %
                $totalRepliquesGlobal = (int)$db->query('SELECT SUM(nb_repliques) FROM episode_personnages WHERE present = 1')->fetchColumn();
                foreach ($rows as &$r) {
                    // Durée proportionnelle aux répliques : (répliques perso / répliques totales épisode) * durée épisode
                    $durStmt = $db->prepare("
                        SELECT COALESCE(SUM(
                            CASE WHEN es.nb_repliques_total > 0
                                THEN es.duree_estimee_min * 1.0 * ep.nb_repliques / es.nb_repliques_total
                                ELSE 0
                            END
                        ), 0)
                        FROM episode_personnages ep
                        JOIN episode_stats es ON es.episode_id = ep.episode_id
                        WHERE ep.personnage_id = ? AND ep.present = 1
                    ");
                    $durStmt->execute([$r['id']]);
                    $duree = (int)round($durStmt->fetchColumn());
                    $nbEp = (int)$r['nb_episodes_count'];
                    $pctPresence = $totalEpisodes > 0 ? round($nbEp / $totalEpisodes * 100) : 0;
                    $pctRepliques = $totalRepliquesGlobal > 0 ? round((int)$r['total_repliques_sum'] / $totalRepliquesGlobal * 100) : 0;
                    $r['stats'] = [
                        'nb_episodes'        => $nbEp,
                        'total_repliques'    => (int)$r['total_repliques_sum'],
                        'duree_totale_min'   => $duree,
                        'pct_presence'       => $pctPresence,
                        'pct_repliques'      => $pctRepliques,
                        'total_episodes_serie' => $totalEpisodes
                    ];
                }
                echo json_encode($rows);
            }
            break;
        case 'POST':
            $avant = $db->query('SELECT id, prenom, nom, nom_affichage FROM personnages')->fetchAll();
            $lues = presencesLues($db);
            $st = $db->prepare("INSERT INTO personnages (prenom, nom, couleur_identite, est_principal, sexe, age, date_naissance, profession, caracteristiques, nom_affichage) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $st->execute([exigerTexte($body, 'prenom'), $body['nom'] ?? null, $body['couleur_identite'] ?? '#888', $body['est_principal'] ?? 0, $body['sexe'] ?? null, $body['age'] ?? null, $body['date_naissance'] ?? null, $body['profession'] ?? null, $body['caracteristiques'] ?? null, $body['nom_affichage'] ?? null]);
            $nouveau = $db->lastInsertId();
            suivreFiches($db, $avant, $lues);
            echo json_encode(['id' => $nouveau]);
            break;
        case 'PUT':
            $avant = $db->query('SELECT id, prenom, nom, nom_affichage FROM personnages')->fetchAll();
            $st = $db->prepare("UPDATE personnages SET prenom=?, nom=?, couleur_identite=?, est_principal=?, sexe=?, age=?, date_naissance=?, profession=?, caracteristiques=?, nom_affichage=? WHERE id=?");
            $st->execute([exigerTexte($body, 'prenom'), $body['nom'] ?? null, $body['couleur_identite'] ?? '#888', $body['est_principal'] ?? 0, $body['sexe'] ?? null, $body['age'] ?? null, $body['date_naissance'] ?? null, $body['profession'] ?? null, $body['caracteristiques'] ?? null, $body['nom_affichage'] ?? null, $id]);
            suivreFiches($db, $avant);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            $avant = $db->query('SELECT id, prenom, nom, nom_affichage FROM personnages')->fetchAll();
            $lues = presencesLues($db);
            $db->prepare('DELETE FROM personnages WHERE id = ?')->execute([$id]);
            suivreFiches($db, $avant, $lues);
            echo json_encode(['ok' => true]);
            break;
    }
}

function handlePersonnageMoments(PDO $db, string $method, ?int $id, array $body): void {
    ensurePersonnageEditorialSchema($db);
    switch ($method) {
        case 'POST':
            $st = $db->prepare("
                INSERT INTO personnage_moments_decisifs (personnage_id, episode_id, titre, type_moment, description)
                VALUES (?, ?, ?, ?, ?)
            ");
            $st->execute([
                (int)($body['personnage_id'] ?? 0),
                !empty($body['episode_id']) ? (int)$body['episode_id'] : null,
                trim(texteCorps($body['titre'] ?? '')),
                trim(texteCorps($body['type_moment'] ?? 'Décision')),
                trim(texteCorps($body['description'] ?? '')),
            ]);
            echo json_encode(['id' => $db->lastInsertId()]);
            break;
        case 'PUT':
            $st = $db->prepare("
                UPDATE personnage_moments_decisifs
                SET episode_id = ?, titre = ?, type_moment = ?, description = ?, updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $st->execute([
                !empty($body['episode_id']) ? (int)$body['episode_id'] : null,
                trim(texteCorps($body['titre'] ?? '')),
                trim(texteCorps($body['type_moment'] ?? 'Décision')),
                trim(texteCorps($body['description'] ?? '')),
                $id,
            ]);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            $db->prepare('DELETE FROM personnage_moments_decisifs WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            break;
        default:
            echo json_encode(['ok' => true]);
    }
}

function handlePersonnageSignatures(PDO $db, string $method, ?int $id, array $body): void {
    ensurePersonnageEditorialSchema($db);
    switch ($method) {
        case 'POST':
            $st = $db->prepare("
                INSERT INTO personnage_signatures (personnage_id, episode_id, expression, note)
                VALUES (?, ?, ?, ?)
            ");
            $st->execute([
                (int)($body['personnage_id'] ?? 0),
                !empty($body['episode_id']) ? (int)$body['episode_id'] : null,
                trim(texteCorps($body['expression'] ?? '')),
                trim(texteCorps($body['note'] ?? '')),
            ]);
            echo json_encode(['id' => $db->lastInsertId()]);
            break;
        case 'PUT':
            $st = $db->prepare("
                UPDATE personnage_signatures
                SET episode_id = ?, expression = ?, note = ?, updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $st->execute([
                !empty($body['episode_id']) ? (int)$body['episode_id'] : null,
                trim(texteCorps($body['expression'] ?? '')),
                trim(texteCorps($body['note'] ?? '')),
                $id,
            ]);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            $db->prepare('DELETE FROM personnage_signatures WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            break;
        default:
            echo json_encode(['ok' => true]);
    }
}

function getPersonnageDetail(PDO $db, int $id): array {
    ensurePersonnageEditorialSchema($db);
    $stmt = $db->prepare('SELECT * FROM personnages WHERE id = ?');
    $stmt->execute([$id]);
    $p = $stmt->fetch();
    if (!$p) return [];

    // Relations
    $stmt = $db->prepare("
        SELECT r.*, p2.prenom as autre_prenom
        FROM relations r JOIN personnages p2 ON p2.id = r.autre_id
        WHERE r.personnage_id = ?
    ");
    $stmt->execute([$id]);
    $p['relations'] = $stmt->fetchAll();

    // Épisodes
    $stmt = $db->prepare("
        SELECT e.id, e.titre, e.numero_episode, s.numero as saison_numero, s.couleur as saison_couleur,
               ep.nb_repliques,
               CASE WHEN es.nb_repliques_total > 0
                    THEN es.duree_estimee_min * 1.0 * ep.nb_repliques / es.nb_repliques_total
                    ELSE 0
               END as duree_estimee_min
        FROM episode_personnages ep
        JOIN episodes e ON e.id = ep.episode_id
        JOIN saisons s ON s.id = e.saison_id
        LEFT JOIN episode_stats es ON es.episode_id = e.id
        WHERE ep.personnage_id = ? AND ep.present = 1
        ORDER BY s.numero, e.numero_episode
    ");
    $stmt->execute([$id]);
    $p['episodes'] = $stmt->fetchAll();

    // Stats enrichies
    $stmt = $db->prepare("
        SELECT COUNT(ep.episode_id) as nb_episodes, SUM(ep.nb_repliques) as total_repliques
        FROM episode_personnages ep WHERE ep.personnage_id = ? AND ep.present = 1
    ");
    $stmt->execute([$id]);
    $stats = $stmt->fetch();

    $totalEpisodes        = (int)$db->query('SELECT COUNT(*) FROM episodes')->fetchColumn();
    $totalRepliquesGlobal = (int)$db->query('SELECT SUM(nb_repliques) FROM episode_personnages WHERE present = 1')->fetchColumn();

    $totauxSaisons = $db->query("
        SELECT s.numero as saison_numero,
               COUNT(DISTINCT e.id) as total_episodes,
               COALESCE(SUM(ep.nb_repliques), 0) as total_repliques
        FROM saisons s
        LEFT JOIN episodes e ON e.saison_id = s.id
        LEFT JOIN episode_personnages ep ON ep.episode_id = e.id AND ep.present = 1
        GROUP BY s.id
        ORDER BY s.numero
    ")->fetchAll();

    $durStmt = $db->prepare("
        SELECT COALESCE(SUM(
            CASE WHEN es.nb_repliques_total > 0
                THEN es.duree_estimee_min * 1.0 * ep.nb_repliques / es.nb_repliques_total
                ELSE 0
            END
        ), 0)
        FROM episode_personnages ep
        JOIN episode_stats es ON es.episode_id = ep.episode_id
        WHERE ep.personnage_id = ? AND ep.present = 1
    ");
    $durStmt->execute([$id]);
    $duree   = (int)round($durStmt->fetchColumn());
    $nbEp    = (int)$stats['nb_episodes'];
    $totRepl = (int)$stats['total_repliques'];

    $stats['duree_totale_min']     = $duree;
    $stats['pct_presence']         = $totalEpisodes > 0 ? round($nbEp / $totalEpisodes * 100) : 0;
    $stats['pct_repliques']        = $totalRepliquesGlobal > 0 ? round($totRepl / $totalRepliquesGlobal * 100) : 0;
    $stats['total_episodes_serie'] = $totalEpisodes;

    $p['stats_episodes'] = $stats;
    $p['stats_totaux_saisons'] = $totauxSaisons;

    // Co-présence : personnages qui apparaissent le plus souvent dans les mêmes épisodes
    $coStmt = $db->prepare("
        SELECT p2.id, p2.prenom, p2.nom, p2.couleur_identite as couleur,
               COUNT(DISTINCT ep2.episode_id) as nb_episodes_ensemble,
               SUM(ep2.nb_repliques) as nb_repliques_ensemble
        FROM episode_personnages ep1
        JOIN episode_personnages ep2 ON ep2.episode_id = ep1.episode_id
            AND ep2.personnage_id != ep1.personnage_id
            AND ep2.present = 1
        JOIN personnages p2 ON p2.id = ep2.personnage_id
        WHERE ep1.personnage_id = ? AND ep1.present = 1
        GROUP BY p2.id
        ORDER BY nb_repliques_ensemble DESC
        LIMIT 10
    ");
    $coStmt->execute([$id]);
    $p['coPresence'] = $coStmt->fetchAll();

    $coSaisonStmt = $db->prepare("
        SELECT p2.id, p2.prenom, p2.nom, p2.couleur_identite as couleur,
               s.numero as saison_numero,
               COUNT(DISTINCT ep2.episode_id) as nb_episodes_ensemble,
               SUM(ep2.nb_repliques) as nb_repliques_ensemble
        FROM episode_personnages ep1
        JOIN episodes e ON e.id = ep1.episode_id
        JOIN saisons s ON s.id = e.saison_id
        JOIN episode_personnages ep2 ON ep2.episode_id = ep1.episode_id
            AND ep2.personnage_id != ep1.personnage_id
            AND ep2.present = 1
        JOIN personnages p2 ON p2.id = ep2.personnage_id
        WHERE ep1.personnage_id = ? AND ep1.present = 1
        GROUP BY p2.id, s.numero
        ORDER BY s.numero, nb_repliques_ensemble DESC
    ");
    $coSaisonStmt->execute([$id]);
    $p['coPresence_par_saison'] = $coSaisonStmt->fetchAll();

    // Toutes les saisons de la série (pour afficher les saisons absentes avec couleur)
    $saisonsStmt = $db->query("SELECT id, numero, nom, couleur FROM saisons ORDER BY numero");
    $p['saisons_info'] = $saisonsStmt->fetchAll();

    // Tous les épisodes de la série (pour le mode espacé du graphique répliques)
    $tousEpStmt = $db->query("
        SELECT e.numero_episode, s.numero as saison_numero
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        ORDER BY s.numero, e.numero_episode
    ");
    $p['tous_episodes'] = $tousEpStmt->fetchAll();

    $momentsStmt = $db->prepare("
        SELECT m.*, e.titre as episode_titre, e.numero_episode, s.numero as saison_numero, s.couleur as saison_couleur
        FROM personnage_moments_decisifs m
        LEFT JOIN episodes e ON e.id = m.episode_id
        LEFT JOIN saisons s ON s.id = e.saison_id
        WHERE m.personnage_id = ?
        ORDER BY COALESCE(s.numero, 999), COALESCE(e.numero_episode, 999), m.id
    ");
    $momentsStmt->execute([$id]);
    $p['moments_decisifs'] = $momentsStmt->fetchAll();

    $signaturesStmt = $db->prepare("
        SELECT sig.*, e.titre as episode_titre, e.numero_episode, s.numero as saison_numero, s.couleur as saison_couleur
        FROM personnage_signatures sig
        LEFT JOIN episodes e ON e.id = sig.episode_id
        LEFT JOIN saisons s ON s.id = e.saison_id
        WHERE sig.personnage_id = ?
        ORDER BY sig.id DESC
    ");
    $signaturesStmt->execute([$id]);
    $p['repliques_signature'] = $signaturesStmt->fetchAll();
    $p['scene_groupes'] = calculerGroupesScenesPersonnage($db, $id);

    return $p;
}

// ===================== LIEUX =====================

function getEpisodeOrder(PDO $db, int $episodeId): ?array {
    $st = $db->prepare("
        SELECT e.id, e.numero_episode, s.numero as saison_numero
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        WHERE e.id = ?
    ");
    $st->execute([$episodeId]);
    $row = $st->fetch();
    return $row ? ['saison' => (int)$row['saison_numero'], 'episode' => (int)$row['numero_episode']] : null;
}

function chargerEpisodeOrders(PDO $db, array $episodeIds): array {
    $episodeIds = array_values(array_unique(array_filter(array_map('intval', $episodeIds))));
    if (!$episodeIds) return [];

    $placeholders = implode(',', array_fill(0, count($episodeIds), '?'));
    $st = $db->prepare("
        SELECT e.id, e.numero_episode, s.numero as saison_numero
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        WHERE e.id IN ($placeholders)
    ");
    $st->execute($episodeIds);

    $orders = [];
    foreach ($st->fetchAll() as $row) {
        $orders[(int)$row['id']] = ['saison' => (int)$row['saison_numero'], 'episode' => (int)$row['numero_episode']];
    }
    return $orders;
}

function episodeOrderBefore(?array $current, ?array $target): bool {
    if (!$current || !$target) return false;
    return ($current['saison'] < $target['saison'])
        || ($current['saison'] === $target['saison'] && $current['episode'] < $target['episode']);
}

// Les décors dont la première apparition est dans l'un de ces épisodes
function decorsNesDans(PDO $db, array $episodes): array {
    $la = $db->query('SELECT id, premiere_apparition_episode_id p FROM lieux WHERE premiere_apparition_episode_id IS NOT NULL')->fetchAll();
    return array_map(fn($l) => (int)$l['id'], array_values(array_filter($la, fn($l) => in_array((int)$l['p'], $episodes, true))));
}

// Un épisode a changé de numéro ou de saison : les décors qui n'existent « pas encore » suivent
function revoirPasEncore(PDO $db, int $id): void {
    foreach (decorsNesDans($db, [$id]) as $lieu) syncPasEncoreAvantPremiereApparition($db, $lieu, $id, -1);
    $ici = getEpisodeOrder($db, $id);
    $statut = $db->prepare('SELECT statut FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?');
    $change = false;
    foreach ($db->query("SELECT id, premiere_apparition_episode_id p FROM lieux WHERE premiere_apparition_episode_id IS NOT NULL AND premiere_apparition_episode_id <> $id")->fetchAll() as $l) {
        $statut->execute([$id, $l['id']]);
        $pasEncore = episodeOrderBefore($ici, getEpisodeOrder($db, (int)$l['p']));
        if (($statut->fetchColumn() === 'pas encore existant') === $pasEncore) continue;
        $db->prepare('DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?')->execute([$id, $l['id']]);
        if ($pasEncore) $db->prepare("INSERT INTO episode_lieux (episode_id, lieu_id, statut) VALUES (?, ?, 'pas encore existant')")->execute([$id, $l['id']]);
        $change = true;
    }
    if ($change) relireLieux($db, [$id]);
}

// $ancien : la première apparition d'avant (-1 : l'épisode a été supprimé, ou a changé de numéro)
function syncPasEncoreAvantPremiereApparition(PDO $db, int $lieuId, ?int $episodeId, ?int $ancien = null): void {
    // La première apparition a été avancée ou effacée : les épisodes marqués « pas encore existant » à cause d'elle sont rendus
    if ($ancien && $ancien !== $episodeId) {
        $rendus = $db->prepare("SELECT episode_id FROM episode_lieux WHERE lieu_id = ? AND statut = 'pas encore existant'");
        $rendus->execute([$lieuId]);
        $rendus = $rendus->fetchAll(PDO::FETCH_COLUMN);
        $db->prepare("DELETE FROM episode_lieux WHERE lieu_id = ? AND statut = 'pas encore existant'")->execute([$lieuId]);
    }
    if (!$episodeId) { relireLieux($db, $rendus ?? []); return; }

    $target = getEpisodeOrder($db, $episodeId);
    if (!$target) return;

    $rows = $db->prepare("
        SELECT e.id
        FROM episodes e
        JOIN saisons s ON s.id = e.saison_id
        WHERE s.numero < ?
           OR (s.numero = ? AND e.numero_episode < ?)
    ");
    $rows->execute([$target['saison'], $target['saison'], $target['episode']]);

    foreach ($rows->fetchAll() as $row) {
        $epId = (int)$row['id'];
        $db->prepare('DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?')->execute([$epId, $lieuId]);
        $db->prepare('INSERT INTO episode_lieux (episode_id, lieu_id, statut) VALUES (?, ?, ?)')->execute([$epId, $lieuId, 'pas encore existant']);
    }

    $db->prepare('DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?')->execute([$episodeId, $lieuId]);
    $db->prepare('INSERT INTO episode_lieux (episode_id, lieu_id, statut) VALUES (?, ?, ?)')->execute([$episodeId, $lieuId, 'present']);
    relireLieux($db, $rendus ?? []);
}

// Qui parle dans quel épisode, d'après les répliques déjà comptées, les fiches et les règles de noms du moment
function presencesLues(PDO $db): array {
    contexteNoms($db);
    $personnages = $db->query('SELECT * FROM personnages')->fetchAll();
    $lues = [];
    foreach ($db->query('SELECT episode_id, nom, nb_repliques FROM episode_stat_personnages WHERE nb_repliques > 0')->fetchAll() as $r) {
        $p = matcherPersonnageDepuisNom((string)$r['nom'], $personnages);
        if ($p) $lues[(int)$r['episode_id']][(int)$p['id']] = ($lues[(int)$r['episode_id']][(int)$p['id']] ?? 0) + (int)$r['nb_repliques'];
    }
    return $lues;
}

/**
 * Une fiche créée, renommée ou supprimée, ou une règle de noms : qui parle dans quel épisode se remet à jour tout de suite.
 * Les présences notées à la main, sans réplique, ne bougent pas. $avant : presencesLues() d'avant le changement. Seul ce qu'elle
 * donnait se retire : une fiche renommée garde ses épisodes, car le script porte peut-être encore son ancien nom.
 */
function relirePresences(PDO $db, array $avant): void {
    $voulu = presencesLues($db);
    $ecrire = $db->prepare('INSERT INTO episode_personnages (episode_id, personnage_id, present, nb_repliques) VALUES (?, ?, ?, ?)
        ON CONFLICT(episode_id, personnage_id) DO UPDATE SET present = excluded.present, nb_repliques = excluded.nb_repliques');
    // Seuls les épisodes dont le script a été lu : ailleurs, les chiffres sont ceux de l'auteur
    foreach ($db->query("SELECT ep.episode_id, ep.personnage_id, ep.nb_repliques FROM episode_personnages ep JOIN episode_stats es ON es.episode_id = ep.episode_id JOIN episodes e ON e.id = ep.episode_id
        WHERE ep.nb_repliques > 0 AND TRIM(COALESCE(e.texte_episode, '')) <> ''")->fetchAll() as $r) {
        [$ep, $p] = [(int)$r['episode_id'], (int)$r['personnage_id']];
        $n = $voulu[$ep][$p] ?? 0;
        if ($n !== (int)$r['nb_repliques'] && ($n > 0 || isset($avant[$ep][$p]))) $ecrire->execute([$ep, $p, $n > 0 ? 1 : 0, $n]);
        unset($voulu[$ep][$p]);
    }
    foreach ($voulu as $ep => $persos) foreach ($persos as $p => $n) $ecrire->execute([$ep, $p, 1, $n]);
}

/**
 * Une fiche créée, renommée ou supprimée : ses notes et ses épisodes suivent. $avant : les fiches d'avant ; $lues : presencesLues() d'avant.
 * « LA MÈRE DE PAUL », « JO », « PAUL ET LÉA » ne se lisent comme des noms que si la fiche existe : les scripts qui les citent sont relus.
 */
function suivreFiches(PDO $db, array $avant, array $lues = []): void {
    suivreNoms($db, $avant);
    $apres = $db->query('SELECT id, prenom, nom, nom_affichage FROM personnages')->fetchAll();
    if ($avant !== $apres) relirePresences($db, $lues);
    $noms = array_diff_key(nomsDeCesFiches($apres), nomsDeCesFiches($avant));
    // Dans un roman, tout nom connu aide à savoir qui parle, et « dit-il » suit le sexe indiqué sur la fiche
    if (estRoman()) {
        $connus = contexteProse()['persos'];
        $noms = array_keys(array_filter(contexteProse($db)['persos'], fn($p, $n) => ($connus[$n] ?? null) !== $p, ARRAY_FILTER_USE_BOTH));
    }
    relireScriptsCitant($db, $noms);
}

// Relit les scripts qui citent ces noms. Dans un scénario, un nom ordinaire est déjà lu, fiche ou pas : il ne manque que ses répliques
// dites à plusieurs, sauf si $tous (une règle vient de changer ce qu'on en fait)
function relireScriptsCitant(PDO $db, array $noms, bool $tous = false): void {
    // « NARRATEUR », « INCONNU » ne sont écrits nulle part dans un roman : une règle le relit en entier
    if ($tous && estRoman()) {
        relireLieux($db, episodesCitant($db, ['/^/']));
        return;
    }
    // Un scénario met ses noms en capitales, ou derrière le « @ » de Fountain ; ailleurs, on les écrit comme on veut
    $capitales = estScenario();
    $motifs = [];
    foreach ($noms as $nom) {
        $ecrit = trim(typoSimple((string)$nom));
        if ($ecrit === '') continue;
        $nom = mb_strtoupper($ecrit, 'UTF-8');
        foreach (array_filter([$nom, normaliserNomPersoPourMatch($nom), $capitales ? "@$ecrit" : '']) as $n) {
            $mot = preg_quote((string)$n, '/');
            $motifs[$n] = ($tous || estRoman() || estFauxPersonnage($nom, false) ? "/(?<!\\p{L})$mot(?!\\p{L})/u" : "/(?<!\\p{L})$mot\\s*(?:ET(?!\\p{L})|[&\\/])|(?:(?<!\\p{L})ET\\s+|[&\\/]\\s*)$mot(?!\\p{L})/u") . ($capitales ? '' : 'i');
        }
    }
    relireLieux($db, episodesCitant($db, $motifs, $capitales));
}

// Les épisodes dont le texte répond à l'un de ces motifs. $exacts : la clé du motif s'y trouve telle quelle, ce qui se cherche bien plus vite
function episodesCitant(PDO $db, array $motifs, bool $exacts = false): array {
    $ids = [];
    if ($motifs) foreach ($db->query("SELECT id, texte_episode FROM episodes WHERE TRIM(COALESCE(texte_episode, '')) <> ''") as $e) {
        $texte = typoSimple($e['texte_episode']);
        foreach ($motifs as $n => $m) if ((!$exacts || str_contains($texte, (string)$n)) && preg_match($m, $texte)) { $ids[] = (int)$e['id']; break; }
    }
    return $ids;
}

// Un décor créé ou renommé : les épisodes qui ont une scène à ce nom sont relus (ceux de l'ancien nom lui restent)
function relireDecor(PDO $db, array $lieu): void {
    $ids = [];
    $reconnu = [];
    foreach ($db->query("SELECT DISTINCT episode_id, lieu_raw FROM episode_stat_scenes WHERE COALESCE(lieu_raw, '') <> ''")->fetchAll() as $r) {
        if ($reconnu[$r['lieu_raw']] ??= (bool)matcherSceneDecors((string)$r['lieu_raw'], [$lieu])) $ids[(int)$r['episode_id']] = true;
    }
    // Un roman ou une BD n'a pas d'en-têtes : une scène a pour décor le premier décor connu que son texte cite
    if (estRoman() || estBD()) {
        contexteProse($db);
        if (($cite = lieuProse((string)$lieu['nom'])) !== '') $ids += array_flip(episodesCitant($db, [regexNoms([$cite => true])]));
    }
    relireLieux($db, array_keys($ids));
}

// Un épisode qui n'a plus de script : ni chiffres, ni personnages, ni décors lus dans l'ancien
function viderPresences(PDO $db, int $id): void {
    $rien = ['repliques_par_perso' => [], 'scenes' => []];
    syncPresencePersonnages($db, $id, $rien);
    enrichirStatsLieuxEpisode($db, $id, $rien);
    $db->prepare('DELETE FROM episode_stats WHERE episode_id = ?')->execute([$id]);
    syncEpisodeStatsTables($db, $id, []);
}

// Relit les décors de ces épisodes dans leur script
function relireLieux(PDO $db, array $ids): void {
    if (!$ids) return;
    if (estRoman() || estBD()) contexteProse($db);
    $st = $db->prepare("SELECT texte_episode FROM episodes WHERE id = ? AND TRIM(COALESCE(texte_episode, '')) <> ''");
    foreach ($ids as $id) {
        $st->execute([$id]);
        if (($texte = $st->fetchColumn()) !== false) garderScriptEpisode($db, (int)$id, (string)$texte, analyserTexte((string)$texte));
    }
}

function getLieuListStats(PDO $db): array {
    ensureStatsTablesBackfilled($db);
    $stats = [];

    $presenceRows = $db->query("
        SELECT lieu_id, COUNT(DISTINCT episode_id) as nb_episodes
        FROM episode_lieux
        WHERE statut = 'present'
        GROUP BY lieu_id
    ")->fetchAll();

    foreach ($presenceRows as $row) {
        $lieuId = (int)$row['lieu_id'];
        $stats[$lieuId] = [
            'nb_episodes' => (int)$row['nb_episodes'],
            'nb_repliques_total' => 0,
            'nb_scenes_total' => 0,
            'duree_totale_min' => 0.0,
        ];
    }

    $statsRows = $db->query("
        SELECT esl.lieu_id,
               SUM(esl.nb_repliques) as nb_repliques_total,
               SUM(esl.nb_scenes) as nb_scenes_total,
               SUM(esl.duree_min) as duree_totale_min
        FROM episode_stat_lieux esl
        JOIN episode_lieux el ON el.episode_id = esl.episode_id
            AND el.lieu_id = esl.lieu_id
            AND el.statut = 'present'
        GROUP BY esl.lieu_id
    ")->fetchAll();
    foreach ($statsRows as $row) {
        $lieuId = (int)$row['lieu_id'];
        if (!isset($stats[$lieuId])) {
            $stats[$lieuId] = [
                'nb_episodes' => 0,
                'nb_repliques_total' => 0,
                'nb_scenes_total' => 0,
                'duree_totale_min' => 0.0,
            ];
        }
        $stats[$lieuId]['nb_repliques_total'] = (int)($row['nb_repliques_total'] ?? 0);
        $stats[$lieuId]['nb_scenes_total'] = (int)($row['nb_scenes_total'] ?? 0);
        $stats[$lieuId]['duree_totale_min'] = (float)($row['duree_totale_min'] ?? 0);
    }

    foreach ($stats as &$row) {
        $row['nb_repliques_total'] = $row['nb_repliques_total'] ?: null;
        $row['nb_scenes_total'] = $row['nb_scenes_total'] ?: null;
        $row['duree_totale_min'] = (int)round($row['duree_totale_min']) ?: null;
    }
    unset($row);

    return $stats;
}

function handleLieux(PDO $db, string $method, ?int $id, array $body): void {
    switch ($method) {
        case 'GET':
            if ($id) {
                $st = $db->prepare('SELECT * FROM lieux WHERE id = ?');
                $st->execute([$id]);
                echo json_encode($st->fetch());
                break;
            }
            $lieux = $db->query('SELECT * FROM lieux ORDER BY est_principal DESC, nom')->fetchAll();
            $statsByLieu = getLieuListStats($db);
            foreach ($lieux as &$l) {
                $lieuStats = $statsByLieu[(int)$l['id']] ?? [];
                $l['nb_episodes'] = (int)($lieuStats['nb_episodes'] ?? 0);
                $l['nb_repliques_total'] = $lieuStats['nb_repliques_total'] ?? null;
                $l['nb_scenes_total'] = $lieuStats['nb_scenes_total'] ?? null;
                $l['duree_totale_min'] = $lieuStats['duree_totale_min'] ?? null;
            }
            unset($l);
            echo json_encode($lieux);
            break;
        case 'POST':
            $premiereApparitionId = !empty($body['premiere_apparition_episode_id']) ? (int)$body['premiere_apparition_episode_id'] : null;
            $st = $db->prepare('INSERT INTO lieux (nom, description, est_principal, nom_affichage, premiere_apparition_episode_id) VALUES (?, ?, ?, ?, ?)');
            $st->execute([exigerTexte($body, 'nom'), $body['description'] ?? null, isset($body['est_principal']) ? (int)$body['est_principal'] : 0, $body['nom_affichage'] ?? null, $premiereApparitionId]);
            $newId = (int)$db->lastInsertId();
            syncPasEncoreAvantPremiereApparition($db, $newId, $premiereApparitionId);
            relireDecor($db, ['id' => $newId, 'nom' => $body['nom'], 'nom_affichage' => $body['nom_affichage'] ?? null]);
            echo json_encode(['id' => $newId]);
            break;
        case 'PUT':
            $st = $db->prepare('SELECT nom, description, est_principal, nom_affichage, premiere_apparition_episode_id FROM lieux WHERE id = ?');
            $st->execute([$id]);
            $lieuAvant = $st->fetch() ?: ['nom' => '', 'description' => null, 'est_principal' => 0, 'nom_affichage' => null, 'premiere_apparition_episode_id' => null];
            // Ce que la demande ne cite pas ne bouge pas : cocher « principal » ne ramène pas la description d'avant
            $body = array_merge($lieuAvant, array_intersect_key($body, $lieuAvant));
            $premiereApparitionId = !empty($body['premiere_apparition_episode_id']) ? (int)$body['premiere_apparition_episode_id'] : null;
            $ancien = (int)$lieuAvant['premiere_apparition_episode_id'] ?: null;
            $st = $db->prepare('UPDATE lieux SET nom=?, description=?, est_principal=?, nom_affichage=?, premiere_apparition_episode_id=? WHERE id=?');
            $st->execute([exigerTexte($body, 'nom'), $body['description'] ?? null, isset($body['est_principal']) ? (int)$body['est_principal'] : 0, $body['nom_affichage'] ?? null, $premiereApparitionId, $id]);
            syncPasEncoreAvantPremiereApparition($db, (int)$id, $premiereApparitionId, $ancien);
            $lieuApres = ['id' => $id, 'nom' => $body['nom'], 'nom_affichage' => $body['nom_affichage'] ?? null];
            if ([$lieuAvant['nom'], (string)$lieuAvant['nom_affichage']] !== [$lieuApres['nom'], (string)$lieuApres['nom_affichage']]) relireDecor($db, $lieuApres);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            // Ses scènes n'ont plus de décor, ou en retrouvent un autre : leurs épisodes sont relus
            $st = $db->prepare("SELECT DISTINCT episode_id FROM episode_stat_scenes WHERE lieux_detectes_json GLOB '*[[,]' || ? || '[],]*'");
            $st->execute([(int)$id]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            $db->prepare('DELETE FROM lieux WHERE id = ?')->execute([$id]);
            relireLieux($db, $ids);
            echo json_encode(['ok' => true]);
            break;
    }
}

// ===================== THÈMES =====================

function handleThemes(PDO $db, string $method, ?int $id, array $body): void {
    switch ($method) {
        case 'GET':
            if ($id) {
                $st = $db->prepare('SELECT * FROM themes WHERE id = ?');
                $st->execute([$id]);
                echo json_encode($st->fetch());
                break;
            }
            $rows = $db->query("
                SELECT t.*, COUNT(DISTINCT et.episode_id) as nb_episodes
                FROM themes t
                LEFT JOIN episode_themes et ON et.theme_id = t.id
                GROUP BY t.id ORDER BY t.nom
            ")->fetchAll();
            echo json_encode($rows);
            break;
        case 'POST':
            $st = $db->prepare('INSERT INTO themes (nom, couleur, description) VALUES (?, ?, ?)');
            $st->execute([exigerTexte($body, 'nom'), $body['couleur'] ?? '#ff6b6b', $body['description'] ?? null]);
            echo json_encode(['id' => $db->lastInsertId()]);
            break;
        case 'PUT':
            $st = $db->prepare('SELECT nom, couleur, description FROM themes WHERE id = ?');
            $st->execute([$id]);
            $body = array_merge($st->fetch() ?: [], array_intersect_key($body, ['nom' => 1, 'couleur' => 1, 'description' => 1]));
            $st = $db->prepare('UPDATE themes SET nom=?, couleur=?, description=? WHERE id=?');
            $st->execute([exigerTexte($body, 'nom'), $body['couleur'] ?? '#ff6b6b', $body['description'] ?? null, $id]);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            $db->prepare('DELETE FROM themes WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            break;
    }
}

// ===================== NOTES BIBLE =====================

function ensureBibleNotes(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS bible_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            saison_id INTEGER NOT NULL,
            section TEXT NOT NULL DEFAULT 'arcs_continuite',
            titre TEXT DEFAULT NULL,
            contenu TEXT NOT NULL,
            position INTEGER DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (saison_id) REFERENCES saisons(id) ON DELETE CASCADE
        )
    ");
}

function handleBibleNotes(PDO $db, string $method, ?int $id, array $body): void {
    ensureBibleNotes($db);

    switch ($method) {
        case 'GET':
            if ($id) {
                $st = $db->prepare('SELECT * FROM bible_notes WHERE id = ?');
                $st->execute([$id]);
                echo json_encode($st->fetch() ?: []);
            } else {
                $rows = $db->query('SELECT * FROM bible_notes ORDER BY saison_id, section, position, id')->fetchAll();
                echo json_encode($rows);
            }
            break;
        case 'POST':
            $section = texteCorps($body['section'] ?? '') ?: 'arcs_continuite';
            $saisonId = (int)($body['saison_id'] ?? 0);
            $posSt = $db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM bible_notes WHERE saison_id = ? AND section = ?');
            $posSt->execute([$saisonId, $section]);
            $position = (int)$posSt->fetchColumn();
            $st = $db->prepare('INSERT INTO bible_notes (saison_id, section, titre, contenu, position) VALUES (?, ?, ?, ?, ?)');
            $st->execute([
                $saisonId,
                $section,
                isset($body['titre']) ? texteCorps($body['titre']) : null,
                trim(texteCorps($body['contenu'] ?? '')),
                $position,
            ]);
            echo json_encode(['id' => $db->lastInsertId()]);
            break;
        case 'PUT':
            $st = $db->prepare('UPDATE bible_notes SET saison_id = ?, section = ?, titre = ?, contenu = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $st->execute([
                (int)($body['saison_id'] ?? 0),
                texteCorps($body['section'] ?? '') ?: 'arcs_continuite',
                isset($body['titre']) ? texteCorps($body['titre']) : null,
                trim(texteCorps($body['contenu'] ?? '')),
                $id,
            ]);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            $db->prepare('DELETE FROM bible_notes WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            break;
    }
}

// ===================== PROMESSES NARRATIVES =====================

function ensurePromessesNarratives(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS promesses_narratives (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_source_id INTEGER NOT NULL,
            episode_resolution_id INTEGER DEFAULT NULL,
            theme_id INTEGER DEFAULT NULL,
            theme_lien_type TEXT DEFAULT 'lie',
            titre TEXT NOT NULL,
            type_promesse TEXT DEFAULT 'objet',
            statut TEXT DEFAULT 'ouverte',
            description TEXT DEFAULT NULL,
            resolution TEXT DEFAULT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (episode_source_id) REFERENCES episodes(id) ON DELETE CASCADE,
            FOREIGN KEY (episode_resolution_id) REFERENCES episodes(id) ON DELETE SET NULL,
            FOREIGN KEY (theme_id) REFERENCES themes(id) ON DELETE SET NULL
        )
    ");
    try { $db->exec("ALTER TABLE promesses_narratives ADD COLUMN theme_id INTEGER DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE promesses_narratives ADD COLUMN theme_lien_type TEXT DEFAULT 'lie'"); } catch (Exception $e) {}
    $db->exec("
        CREATE TABLE IF NOT EXISTS promesse_episodes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            promesse_id INTEGER NOT NULL,
            episode_id INTEGER NOT NULL,
            explication TEXT DEFAULT NULL,
            est_decisif INTEGER DEFAULT 0,
            FOREIGN KEY (promesse_id) REFERENCES promesses_narratives(id) ON DELETE CASCADE,
            FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE
        )
    ");
    try { $db->exec("ALTER TABLE promesse_episodes ADD COLUMN est_decisif INTEGER DEFAULT 0"); } catch (Exception $e) {}
}

function normalizePromesseStatut(?string $statut): string {
    $allowed = ['ouverte', 'veille', 'payee', 'oubliee'];
    return in_array($statut, $allowed, true) ? $statut : 'ouverte';
}

function normalizePromesseType(?string $type): string {
    $allowed = ['objet', 'conflit', 'info', 'relation', 'theme', 'gag', 'autre'];
    return in_array($type, $allowed, true) ? $type : 'autre';
}

function normalizePromesseThemeLien(?string $type): string {
    $allowed = ['lie', 'theme_meme'];
    return in_array($type, $allowed, true) ? $type : 'lie';
}

function promessesNarrativesSelectSql(): string {
    return "
        SELECT p.*,
               es.titre as source_titre,
               es.numero_episode as source_numero_episode,
               es.saison_id as source_saison_id,
               ss.numero as source_saison_numero,
               ss.couleur as source_saison_couleur,
               er.titre as resolution_titre,
               er.numero_episode as resolution_numero_episode,
               er.saison_id as resolution_saison_id,
               sr.numero as resolution_saison_numero,
               sr.couleur as resolution_saison_couleur,
               t.nom as theme_nom,
               t.couleur as theme_couleur
        FROM promesses_narratives p
        JOIN episodes es ON es.id = p.episode_source_id
        JOIN saisons ss ON ss.id = es.saison_id
        LEFT JOIN episodes er ON er.id = p.episode_resolution_id
        LEFT JOIN saisons sr ON sr.id = er.saison_id
        LEFT JOIN themes t ON t.id = p.theme_id
    ";
}

function attachPromesseJalons(PDO $db, array &$row): void {
    $st = $db->prepare("
        SELECT pe.*, e.titre, e.numero_episode, s.numero as saison_numero, s.couleur as saison_couleur
        FROM promesse_episodes pe
        JOIN episodes e ON e.id = pe.episode_id
        JOIN saisons s ON s.id = e.saison_id
        WHERE pe.promesse_id = ?
        ORDER BY s.numero, e.numero_episode, pe.id
    ");
    $st->execute([(int)$row['id']]);
    $row['episodes_jalons'] = $st->fetchAll();
}

function savePromesseJalons(PDO $db, int $promesseId, array $jalons): void {
    $db->prepare('DELETE FROM promesse_episodes WHERE promesse_id = ?')->execute([$promesseId]);
    $st = $db->prepare('INSERT INTO promesse_episodes (promesse_id, episode_id, explication, est_decisif) VALUES (?, ?, ?, ?)');
    foreach ($jalons as $jalon) {
        $episodeId = (int)($jalon['episode_id'] ?? 0);
        if ($episodeId <= 0) continue;
        $st->execute([
            $promesseId,
            $episodeId,
            trim($jalon['explication'] ?? ''),
            !empty($jalon['est_decisif']) ? 1 : 0,
        ]);
    }
}

function handlePromessesNarratives(PDO $db, string $method, ?int $id, array $body): void {
    ensurePromessesNarratives($db);

    switch ($method) {
        case 'GET':
            if ($id) {
                $st = $db->prepare(promessesNarrativesSelectSql() . ' WHERE p.id = ?');
                $st->execute([$id]);
                $row = $st->fetch() ?: [];
                if ($row) attachPromesseJalons($db, $row);
                echo json_encode($row);
            } else {
                $rows = $db->query(promessesNarrativesSelectSql() . "
                    ORDER BY CASE p.statut
                        WHEN 'ouverte' THEN 0
                        WHEN 'veille' THEN 1
                        WHEN 'payee' THEN 2
                        WHEN 'oubliee' THEN 3
                        ELSE 4
                    END, ss.numero, es.numero_episode, p.id
                ")->fetchAll();
                foreach ($rows as &$row) attachPromesseJalons($db, $row);
                echo json_encode($rows);
            }
            break;
        case 'POST':
            $st = $db->prepare("
                INSERT INTO promesses_narratives
                    (episode_source_id, episode_resolution_id, theme_id, theme_lien_type, titre, type_promesse, statut, description, resolution)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $st->execute([
                (int)($body['episode_source_id'] ?? 0),
                !empty($body['episode_resolution_id']) ? (int)$body['episode_resolution_id'] : null,
                !empty($body['theme_id']) ? (int)$body['theme_id'] : null,
                normalizePromesseThemeLien($body['theme_lien_type'] ?? null),
                trim(texteCorps($body['titre'] ?? '')),
                normalizePromesseType($body['type_promesse'] ?? null),
                normalizePromesseStatut($body['statut'] ?? null),
                $body['description'] ?? null,
                $body['resolution'] ?? null,
            ]);
            $newId = (int)$db->lastInsertId();
            savePromesseJalons($db, $newId, $body['episodes_jalons'] ?? []);
            echo json_encode(['id' => $newId]);
            break;
        case 'PUT':
            $st = $db->prepare("
                UPDATE promesses_narratives
                SET episode_source_id = ?, episode_resolution_id = ?, theme_id = ?, theme_lien_type = ?, titre = ?, type_promesse = ?,
                    statut = ?, description = ?, resolution = ?, updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $st->execute([
                (int)($body['episode_source_id'] ?? 0),
                !empty($body['episode_resolution_id']) ? (int)$body['episode_resolution_id'] : null,
                !empty($body['theme_id']) ? (int)$body['theme_id'] : null,
                normalizePromesseThemeLien($body['theme_lien_type'] ?? null),
                trim(texteCorps($body['titre'] ?? '')),
                normalizePromesseType($body['type_promesse'] ?? null),
                normalizePromesseStatut($body['statut'] ?? null),
                $body['description'] ?? null,
                $body['resolution'] ?? null,
                $id,
            ]);
            savePromesseJalons($db, (int)$id, $body['episodes_jalons'] ?? []);
            echo json_encode(['ok' => true]);
            break;
        case 'DELETE':
            $db->prepare('DELETE FROM promesses_narratives WHERE id = ?')->execute([$id]);
            echo json_encode(['ok' => true]);
            break;
    }
}

// ===================== UPLOAD / ANALYSE TEXTE =====================

function handleUpload(PDO $db, array $body): void {
    $epId = (int)($body['episode_id'] ?? $_POST['episode_id'] ?? 0);
    $texte = '';

    // Fichier uploadé
    if (!empty($_FILES['fichier'])) {
        $octets = is_string($_FILES['fichier']['tmp_name'] ?? null) ? (string)@file_get_contents($_FILES['fichier']['tmp_name']) : '';
        // Un fichier qui n'est pas du texte (image, son…) remplacerait le script par des signes sans queue ni tête
        $format = formatReconnu($octets);
        if ($format !== 'utf16' && ($format === 'pdf' || !ressembleATexte($octets))) throw new RequeteInvalide('Ce fichier n\'est pas du texte. Passe par l\'import pour un document Word, Final Draft, PDF…');
        $texte = texteLisible($octets);
    } elseif (!empty($body['texte'])) {
        $texte = texteCorps($body['texte']);
    }

    if (trim($texte) === '' || !$epId) {
        http_response_code(400);
        echo json_encode(['error' => 'Texte ou épisode manquant']);
        return;
    }
    $la = $db->prepare('SELECT 1 FROM episodes WHERE id = ?');
    $la->execute([$epId]);
    if (!$la->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['error' => 'Cet épisode n\'existe plus : rien n\'a été enregistré.']);
        return;
    }

    echo json_encode(enregistrerScriptEpisode($db, $epId, $texte));
}

// Enregistre le script d'un épisode et tout ce qui en découle : statistiques, scènes, décors, présence des personnages
function enregistrerScriptEpisode(PDO $db, int $epId, string $texte): array {
    $texte = texteLisible($texte);
    contexteNoms($db);
    $stats = analyserTexte($texte);
    return toutOuRien($db, fn() => garderScriptEpisode($db, $epId, $texte, $stats));
}

// Les noms et leurs répliques à la dernière lecture du script
function repliquesComptees(PDO $db, int $epId): array {
    $st = $db->prepare('SELECT stats_json FROM episode_stats WHERE episode_id = ?');
    $st->execute([$epId]);
    return array_filter((array)(json_decode((string)$st->fetchColumn(), true)['repliques_par_perso'] ?? []), 'is_array');
}

function garderScriptEpisode(PDO $db, int $epId, string $texte, array $stats): array {
    enrichirStatsLieuxEpisode($db, $epId, $stats, true);

    // Un script remplacé (mauvais fichier déposé, par exemple) reste dans les Versions de l'épisode
    $st = $db->prepare('SELECT texte_episode FROM episodes WHERE id = ?');
    $st->execute([$epId]);
    $ancien = (string)$st->fetchColumn();
    $change = trim($ancien) === '' || !memeTexte($ancien, $texte);
    if ($change && trim($ancien) !== '') garderVersion($db, $epId, $ancien, 'Script avant remplacement');
    $relu = $change ? null : repliquesComptees($db, $epId);

    // Sauvegarder le texte dans l'épisode
    $db->prepare('UPDATE episodes SET texte_episode = ? WHERE id = ?')->execute([$texte, $epId]);

    // Sauvegarder les stats
    $db->prepare("
        INSERT OR REPLACE INTO episode_stats (episode_id, nb_repliques_total, nb_mots, nb_scenes, duree_estimee_min, stats_json, analysed_at)
        VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
    ")->execute([
        $epId,
        $stats['nb_repliques_total'],
        $stats['nb_mots'],
        $stats['nb_scenes'],
        $stats['duree_estimee_min'],
        json_encode($stats)
    ]);
    syncEpisodeStatsTables($db, $epId, $stats);

    syncPresencePersonnages($db, $epId, $stats, $relu);
    if (!suiviSuspendu()) suivreScenes($db, [$epId => $ancien], [$epId => $texte]);

    return $stats;
}

/**
 * Réanalyse le texte déjà stocké d'un épisode.
 * Appelé en boucle depuis le batch JS pour chaque épisode sélectionné.
 */
function handleReanalyse(PDO $db, array $body): void {
    $epId = (int)($body['episode_id'] ?? 0);
    if (!$epId) {
        http_response_code(400);
        echo json_encode(['error' => 'episode_id manquant']);
        return;
    }

    // Récupérer le texte déjà stocké
    $stmt = $db->prepare('SELECT texte_episode FROM episodes WHERE id = ?');
    $stmt->execute([$epId]);
    $row = $stmt->fetch();

    if (!$row || empty($row['texte_episode'])) {
        echo json_encode(['ok' => false, 'skipped' => true, 'reason' => 'Pas de texte stocké']);
        return;
    }

    $stats = analyserTexte($row['texte_episode']);
    $relu = repliquesComptees($db, $epId);
    enrichirStatsLieuxEpisode($db, $epId, $stats, true);

    $db->prepare("
        INSERT OR REPLACE INTO episode_stats
            (episode_id, nb_repliques_total, nb_mots, nb_scenes, duree_estimee_min, stats_json, analysed_at)
        VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
    ")->execute([
        $epId,
        $stats['nb_repliques_total'],
        $stats['nb_mots'],
        $stats['nb_scenes'],
        $stats['duree_estimee_min'],
        json_encode($stats),
    ]);
    syncEpisodeStatsTables($db, $epId, $stats);

    syncPresencePersonnages($db, $epId, $stats, $relu);

    echo json_encode(['ok' => true, 'stats' => $stats]);
}

/**
 * Mots-clés qui NE sont pas des noms de personnages dans un script BEAT/Fountain.
 * On filtre : sluglines INT/EXT, transitions, directives scéniques, et toute
 * "phrase" en majuscules qui contient un verbe ou préposition (≥ 3 mots distincts
 * avec des mots courants).
 */
function estFauxPersonnage(string $nom, bool $fiches = true): bool {
    // Règles saisies dans Config → Noms détectés : priment sur les heuristiques ci-dessous
    $nomN = normaliserNomPersoPourMatch($nom);
    $regle = reglesNoms()[$nomN] ?? null;
    if ($regle) return $regle['regle'] === 'ignorer';
    // Un nom qui a sa fiche (« Jo », « La mère de Marc ») n'est jamais une didascalie ; « PAUL ET LÉA » non plus si les deux en ont une
    if ($fiches && !ancienneLecture() && (isset(nomsDesFiches()[$nomN]) || count(nomsReunis($nom)) > 1)) return false;

    // Contient des chiffres → pas un personnage, SAUF si c'est un nom court type "P1", "VISITEUR 1", "GARDE 2", "INFIRMIÈRE DE NUIT 1"
    // On accepte les noms d'1-4 mots où le chiffre est à la fin (ex: "P1", "VISITEUR 3", "INFIRMIÈRE DE NUIT 2")
    if (preg_match('/\d/', $nom)) {
        $mots = preg_split('/\s+/', trim($nom));
        $dernierMot = end($mots);
        $premierMot = $mots[0];
        $nomCourt = count($mots) <= 4
            && (preg_match('/^\p{Lu}+\d+$/u', $premierMot)   // P1, P12
             || preg_match('/^\d+$/', $dernierMot));                      // GARDE 2, INFIRMIÈRE DE NUIT 1
        if (!$nomCourt) return true;
    }

    // Une transition n'est jamais un nom, même si elle ne figure pas dans les règles
    if (preg_match('/^(FONDU|COUPE|G[ÉE]N[ÉE]RIQUE)\b/u', $nom) || (!ancienneLecture() && preg_match('/^FIN\b/u', $nom))) return true;

    // Trop long (> 5 mots) → probablement une didascalie
    $mots = preg_split('/\s+/', trim($nom));
    if (count($mots) > 5) return true;

    // Commence par un article/préposition indiscutablement non-personnage
    // Note : on exclut LE/LA/LES car des personnages peuvent s'appeler "LE NOTAIRE", "LA VOISINE", etc.
    $premiers = ['DE','DU','DES','AU','AUX','EN','DANS','PAR','SUR','SOUS','AVEC'];
    if (in_array(strtoupper($mots[0]), $premiers)) return true;

    // Si commence par LE/LA/LES : n'accepter que si le reste est un nom propre court (1 mot)
    // Ex: "LE NOTAIRE" (2 mots) → ok | "LE NOTAIRE EST AFFOLÉ" (> 2 mots) → filtré par > 4 mots
    // "LA LUMIÈRE S'ALLUME" → 3 mots, filtré par > 4 mots (ici on n'a rien à faire de plus)
    // Le filtre > 4 mots suffit dans la majorité des cas.

    // Contient des mots courants qui ne sont pas des prénoms
    $motsCourants = [
        'EST','SONT','ÉTAIT','DANS','AVEC','POUR','PAR','QUE','QUI','MAIS','OU','ET','CAR','OR','NI','DONC','PLUS','TRÈS','PUIS',
        // Verbes d'action courants dans les didascalies
        'REGARDE','REGARDENT','ENTRE','ENTRENT','SORT','SORTENT','VIENT','VIENNENT','VA','VONT',
        'FAIT','FONT','PREND','PRENNENT','MET','METTENT','SE','S\'EN','OUVRE','FERME',
        'COURT','COURENT','TOMBE','TOMBENT','ARRIVE','ARRIVENT','PART','PARTENT',
        'LIT','LISENT','ÉCRIT','ÉCRIVENT','MANGE','MANGENT','RIT','RIENT',
        'ALLUME','ÉTEINT','POSE','LÈVE','ASSIS','DEBOUT','COUCHÉ',
    ];
    foreach ($mots as $m) {
        if (in_array(strtoupper($m), $motsCourants)) return true;
    }

    // Contient de la ponctuation (sauf tiret) → pas un nom ; « M. DUPONT » et « DR. HOUSE » en sont
    $sansTitre = ancienneLecture() ? $nom : preg_replace('/^((?:LE |LA |L\')?(?:MM|MR|MMES|MME|MLLE|MRS|MS|DR|PR|ME|STE|ST|M))\.\s*(?=\p{L}{2})/u', '$1 ', $nom);
    if (preg_match('/[,.;:!?()\[\]\/]/', $sansTitre)) return true;

    // Un seul mot entièrement en majuscules de plus de 12 caractères → probablement une didascalie
    // Exception : les pseudos/noms avec chiffres (ex: ROBOT3000) sont acceptés
    if (count($mots) === 1 && mb_strlen($nom, 'UTF-8') > 15 && strtoupper($nom) === $nom && !preg_match('/\d/', $nom)) return true;

    // Un seul mot très court (≤ 2 lettres) → abréviation/directive
    // SAUF si c'est un nom de type P1/P2 (déjà validé avant)
    if (count($mots) === 1 && mb_strlen(trim($nom), 'UTF-8') <= 2 && !preg_match('/\d/', $nom)) return true;

    // Expressions de 4+ mots entièrement en majuscules → probablement une didascalie
    // (3 mots peut être un nom à particule : "LE VIEUX MONSIEUR", "LA PERSONNE DE...")
    // SAUF si le dernier mot est un chiffre (ex: "LE GARDE 2", "VISITEUR 1") — déjà validé avant
    $dernierMotFinal = strtoupper(end($mots));
    $estNomNumerote = preg_match('/^\d+$/', $dernierMotFinal);
    if (count($mots) >= 4 && strtoupper($nom) === $nom && !$estNomNumerote) return true;

    return false;
}

/**
 * Compte les mots en UTF-8 correctement pour le français.
 * str_word_count() de PHP est limité aux caractères ASCII — il rate les accents
 * et coupe mal sur les apostrophes ("n'ai" → 1 mot, pas 2).
 * On sépare sur tout ce qui n'est pas une lettre unicode ou un chiffre.
 */
function compterMots(string $texte): int {
    // Remplacer les apostrophes typographiques et droites par un espace
    $texte = str_replace(["\u{2019}", "\u{2018}", "'", "'"], ' ', $texte);
    // Séparer sur tout caractère non-lettre/non-chiffre
    $mots = preg_split('/[^\p{L}\p{N}]+/u', trim($texte), -1, PREG_SPLIT_NO_EMPTY);
    return count($mots);
}

function normaliserTexteDecor(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(['é','è','ê','ë'], 'e', $s);
    $s = str_replace(['à','â','ä'], 'a', $s);
    $s = str_replace(['î','ï'], 'i', $s);
    $s = str_replace(['ô','ö'], 'o', $s);
    $s = str_replace(['ù','û','ü'], 'u', $s);
    $s = str_replace(['ç'], 'c', $s);
    $s = preg_replace('/\b(d|de|du|des|la|le|les|l)\b/u', ' ', $s);
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

// Le numéro qu'un logiciel pose devant et derrière un en-tête : « 12. INT. SALON - JOUR 12 », « INT. SALON #12# »
function sansNumeroScene(string $ligne): string {
    $l = trim((string)preg_replace('/\s*#[\w.-]+#\s*$/u', '', $ligne));
    if (!preg_match('/^' . NUMERO_SCENE . '(?=' . INT_EXT . ')/iu', $l, $m)) return $l;
    $l = mb_substr($l, mb_strlen($m[0]));
    return preg_match('/\d+[A-Z]?/iu', $m[0], $n) ? (string)preg_replace('/\s+' . $n[0] . '\.?$/iu', '', $l) : $l;
}

/**
 * Le décor, le moment et INT ou EXT d'un en-tête. Le moment se lit après le tiret (« BOÎTE DE NUIT - JOUR » se passe le jour),
 * ou au bout du décor quand rien ne les sépare (« SALON NUIT », « SALON, NUIT ») ; « BOÎTE DE NUIT » tout court est un décor.
 */
function lireEnTete(string $ligne): array {
    $moments = 'JOUR|NUIT|MATIN|SOIR|AUBE|CR[ÉE]PUSCULE|PLUS TARD|CONTINU';
    $l = sansNumeroScene($ligne);
    $ext = (bool)preg_match('/^EXT/iu', $l);
    $l = (string)preg_replace('/^[\s\/:\-–—]+/u', '', (string)preg_replace('/^' . INT_EXT . '/iu', '', $l));
    // « SALON-JOUR » : le moment, même collé
    $l = (string)preg_replace('/(?<=\p{L}|\d)(?<!DE)(?<!DEMI)(?<!MI)[-–—](?=(?:' . $moments . ')\s*\d*$)/iu', ' - ', $l);
    $l = trim((string)preg_replace('/(?<!\p{L})FLASH-?BACK(?!\p{L})/iu', '', $l));
    $parts = array_values(array_filter(array_map(fn($p) => trim($p, " \t.,;:()"), preg_split('/\s+[-–—]\s*|[-–—]\s+|\s+\/\s+|\s+\|\s+|\s*\(/u', $l) ?: []), fn($p) => $p !== ''));
    $moment = '';
    $noter = function (string $m) use (&$moment): void { if ($moment === '') $moment = str_replace('CREPUSCULE', 'CRÉPUSCULE', mb_strtoupper($m, 'UTF-8')); };
    $lieu = '';
    foreach ($parts as $k => $p) {
        if ($lieu !== '') {
            if (preg_match('/(?<!\p{L})(?<!DE )(?<!D\')(' . $moments . ')(?!\p{L})/iu', $p, $m)) $noter($m[1]);
            continue;
        }
        $av = '';
        while (preg_match('/^(.*?)(?:^|[\s.,\/])\s*(' . $moments . ')\s*\d*$/iu', $p, $m) && !preg_match('/(?:^|[\s\'’])(?:DE|DU|D|LA|LE|L|AU|[ÀA])[\s\'’]*$/iu', $m[1])) {
            $av = $m[2];
            $p = rtrim($m[1], " \t.,;:/");
        }
        if ($av !== '') $noter($av);
        if (preg_match('/^(JOUR|NUIT)[\s.,:]+(?=\S)/iu', $p, $m)) { $noter($m[1]); $p = substr($p, strlen($m[0])); }
        $lieu = $p;
    }
    return ['lieu' => trim((string)preg_replace('/\s+/u', ' ', $lieu)), 'moment' => $moment, 'ext' => $ext];
}

function extraireLieuSlugline(string $line): string {
    if (!ancienneLecture()) return lireEnTete($line)['lieu'];
    $raw = (string)preg_replace('/^(INT\.?|EXT\.?|INT\/EXT\.?|I\/E\.?)\s*/iu', '', trim($line));
    $lieu = preg_replace('/\b(JOUR|NUIT|MATIN|SOIR|AUBE|CRÉPUSCULE|CREPUSCULE|PLUS TARD|CONTINU|FLASHBACK)\b/iu', '', trim((preg_split('/\s+[-–—](?:\s+|$)|\s+\/\s+|\s+\|\s+|\s+\(/u', $raw) ?: [$raw])[0]));
    return trim(preg_replace('/\s+/', ' ', $lieu));
}

// Les capitales qu'un nom pouvait porter avant la version 0.1.2
const ANCIEN_NOM = 'A-ZÀÂÉÈÊËÎÏÔÙÛÜÇ';

// Lire comme avant la version 0.1.2 : sert une fois par projet, pour savoir quelle scène d'avant est devenue laquelle (relireScripts)
function ancienneLecture(?bool $etat = null): bool {
    static $ancienne = false;
    if ($etat !== null) $ancienne = $etat;
    return $ancienne;
}

function ouvreScene(string $ligne): bool {
    return ancienneLecture() ? (bool)preg_match('/^(INT\.|EXT\.|INT |EXT |INT$|EXT$)/iu', $ligne) : estSlugline($ligne);
}

// Les réglages que le logiciel Beat range à la fin d'un script : ils ne sont pas du texte, et n'ont de sens qu'entiers et à leur place
const BLOC_BEAT = '\/\*[^*{]{0,200}?BEAT:[\s\S]*?END_BEAT\s*\*\/';

// Un script de série ou de film, le seul où les signes de Fountain ont un sens
function estScenario(): bool { return !genreTexte() && !estRoman() && !estBD(); }

// Ce que l'auteur met de côté : un passage entre /* et */ ; en Fountain (série, film), aussi une note entre [[ et ]], qui ne saute pas de ligne vide
function motifCote(bool $notes = true): string {
    return BLOC_BEAT . '|\/\*[^*]*+(?:\*(?!\/)[^*]*+)*+\*\/'
        . ($notes && estScenario() ? '|\[\[(?:(?!\]\]|\n[ \t\r]*\n)[\s\S])*+\]\]' : '');
}

// Le texte où chaque ligne d'un passage mis de côté est remplacée par un signe : il reste autant de lignes
function marquerCote(string $texte, bool $notes = true): string {
    if (ancienneLecture() || (!str_contains($texte, '/*') && !str_contains($texte, '[['))) return $texte;
    return preg_replace_callback('/' . motifCote($notes) . '/', fn($m) => "\0" . str_repeat("\n\0", substr_count($m[0], "\n")), str_replace("\0", '', $texte)) ?? $texte;
}

// Les lignes du texte, sans ce qui est mis de côté : il en reste autant, pour savoir laquelle ouvre une scène
function lignesHorsCote(string $texte): array {
    return explode("\n", str_replace("\0", '', marquerCote($texte)));
}

// Le texte à lire, à compter, à imprimer. Une ligne qui n'était que de côté disparaît : elle ne coupe pas une réplique en deux
function sansCote(string $texte, bool $notes = true): string {
    $marque = marquerCote($texte, $notes);
    if (!str_contains($marque, "\0")) return $texte;
    return preg_replace(['/^[ \t]*\0[ \t\r\0]*(?:\n|\z)/m', '/^\0+[ \t]*/m', '/[ \t]+\0+(?=[ \t\r.,)]|$)/m', '/\0/'], '', $marque) ?? $texte;
}

function sansBeat(string $texte): string {
    return preg_replace('/' . BLOC_BEAT . '/', '', $texte) ?? $texte;
}

// Beat y note la place du curseur : à chaque enregistrement le fichier change, pas le texte
function memeTexte(string $a, string $b): bool {
    return trim(sansBeat(texteLisible($a))) === trim(sansBeat(texteLisible($b)));
}

// L'ancienne lecture retirait déjà les commentaires d'un script, en laissant leur ligne vide
function scriptSansCote(string $texte): string {
    return ancienneLecture() ? preg_replace('/\/\*.*?\*\//s', '', $texte) ?? $texte : sansCote($texte);
}

// Ce qui précède le premier en-tête (page de titre, « Une histoire écrite par… ») ne se compte pas
function depuisPremiereScene(string $texte): string {
    $place = 0;
    foreach (explode("\n", $texte) as $l) {
        if (ancienneLecture() ? preg_match('/^(INT|EXT)[. ]/i', $l) : estSlugline(trim($l))) return substr($texte, $place);
        $place += strlen($l) + 1;
    }
    return $texte;
}

function decorTokensSignificatifs(string $s): array {
    $stop = ['d','de','du','des','la','le','les','l','un','une','et','a','au','aux'];
    return array_values(array_filter(explode(' ', normaliserTexteDecor($s)), fn($t) => strlen($t) >= 3 && !in_array($t, $stop, true)));
}

function matcherSceneDecors(string $sceneLieu, array $lieux): array {
    $sceneN = normaliserTexteDecor($sceneLieu);
    if (!$sceneN) return [];
    $sceneTokens = decorTokensSignificatifs($sceneLieu);

    $scores = [];
    foreach ($lieux as $lieu) {
        $candidates = array_filter([$lieu['nom'] ?? '', $lieu['nom_affichage'] ?? '']);
        $best = 0;
        foreach ($candidates as $candidate) {
            $candN = normaliserTexteDecor($candidate);
            if (!$candN || strlen(str_replace(' ', '', $candN)) < 3) continue;
            if ($sceneN === $candN) {
                $best = max($best, 100);
                continue;
            }
            if (strlen($candN) >= 4 && preg_match('/(?:^| )' . preg_quote($candN, '/') . '(?: |$)/u', $sceneN)) {
                $best = max($best, min(96, 62 + strlen($candN)));
                continue;
            }

            $tokens = decorTokensSignificatifs($candidate);
            if ($tokens) {
                $ok = true;
                foreach ($tokens as $token) {
                    if (!in_array($token, $sceneTokens, true)) { $ok = false; break; }
                }
                if ($ok) $best = max($best, 50 + count($tokens) * 8);
            }
        }
        if ($best >= 58) $scores[] = ['lieu' => $lieu, 'score' => $best];
    }

    if (!$scores) return [];
    usort($scores, fn($a, $b) => $b['score'] <=> $a['score']);
    $top = $scores[0]['score'];
    return array_values(array_map(fn($x) => $x['lieu'], array_filter($scores, fn($x) => $x['score'] >= $top - 4)));
}

function enrichirStatsLieuxEpisode(PDO $db, int $episodeId, array &$stats, bool $syncEpisodeLieux = true): array {
    ensureStatsTablesBackfilled($db);
    $lieux = $db->query('SELECT * FROM lieux')->fetchAll();
    if (!$lieux) {
        $stats['repliques_par_lieu'] = [];
        return [];
    }
    $stats['scenes'] ??= [];

    $firstAppearanceIds = array_values(array_filter(array_map(fn($l) => (int)($l['premiere_apparition_episode_id'] ?? 0), $lieux)));
    $episodeOrders = chargerEpisodeOrders($db, array_merge([$episodeId], $firstAppearanceIds));
    $currentOrder = $episodeOrders[$episodeId] ?? null;

    $statutsEpisode = [];
    $stStatuts = $db->prepare('SELECT lieu_id, statut FROM episode_lieux WHERE episode_id = ?');
    $stStatuts->execute([$episodeId]);
    foreach ($stStatuts->fetchAll() as $row) {
        $statutsEpisode[(int)$row['lieu_id']] = $row['statut'];
    }

    $oldAutoLieuIds = [];
    $stOldLieux = $db->prepare('SELECT lieu_id FROM episode_stat_lieux WHERE episode_id = ?');
    $stOldLieux->execute([$episodeId]);
    foreach ($stOldLieux->fetchAll() as $oldLieu) $oldAutoLieuIds[] = (int)$oldLieu['lieu_id'];
    $oldAutoLieuIds = array_values(array_unique($oldAutoLieuIds));

    $totalMots = max(1, (int)($stats['nb_mots'] ?? 0));
    $dureeEp = max(0, (int)($stats['duree_estimee_min'] ?? 0));
    $agg = [];

    foreach ($stats['scenes'] as $idx => &$scene) {
        $sceneLieu = $scene['lieu_raw'] ?? '';
        $matched = array_values(array_filter(matcherSceneDecors($sceneLieu, $lieux), function($lieu) use ($currentOrder, $episodeOrders, $statutsEpisode) {
            $lieuId = (int)($lieu['id'] ?? 0);
            if (($statutsEpisode[$lieuId] ?? '') === 'pas encore existant') return false;

            $firstId = (int)($lieu['premiere_apparition_episode_id'] ?? 0);
            if ($firstId && episodeOrderBefore($currentOrder, $episodeOrders[$firstId] ?? null)) return false;

            return true;
        }));
        $scene['lieux_detectes'] = array_map(fn($l) => (int)$l['id'], $matched);
        if (!$matched) continue;

        $nbReplScene = array_sum(array_map('intval', $scene['repliques'] ?? []));
        $motsScene = (int)($scene['mots'] ?? 0);
        $dureeScene = $dureeEp > 0 ? $dureeEp * ($motsScene / $totalMots) : 0;

        foreach ($matched as $lieu) {
            $id = (int)$lieu['id'];
            if (!isset($agg[$id])) {
                $agg[$id] = [
                    'lieu_id'      => $id,
                    'nom'          => $lieu['nom'] ?? '',
                    'nb_scenes'    => 0,
                    'nb_repliques' => 0,
                    'nb_mots'      => 0,
                    'duree_min'    => 0.0,
                    'personnages'  => [],
                ];
            }
            $agg[$id]['nb_scenes']++;
            $agg[$id]['nb_repliques'] += $nbReplScene;
            $agg[$id]['nb_mots'] += $motsScene;
            $agg[$id]['duree_min'] += $dureeScene;

            foreach (($scene['repliques'] ?? []) as $nom => $nb) {
                if (!isset($agg[$id]['personnages'][$nom])) $agg[$id]['personnages'][$nom] = 0;
                $agg[$id]['personnages'][$nom] += (int)$nb;
            }
        }
    }
    unset($scene);

    foreach ($agg as &$row) {
        // Arrondi au moment d'afficher : dix scènes de 25 secondes font 4 minutes, pas zéro
        $row['duree_min'] = round($row['duree_min'], 2);
        $persos = [];
        foreach ($row['personnages'] as $nom => $nb) $persos[] = ['nom' => $nom, 'nb_repliques' => $nb];
        usort($persos, fn($a, $b) => $b['nb_repliques'] <=> $a['nb_repliques']);
        $row['personnages'] = $persos;
    }
    unset($row);

    $stats['repliques_par_lieu'] = array_values($agg);

    if ($syncEpisodeLieux) {
        $newAutoLieuIds = array_map('intval', array_keys($agg));
        foreach ($oldAutoLieuIds as $oldLieuId) {
            if (in_array($oldLieuId, $newAutoLieuIds, true)) continue;
            if (($statutsEpisode[$oldLieuId] ?? '') !== 'present') continue;
            $db->prepare('DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?')->execute([$episodeId, $oldLieuId]);
        }

        foreach (array_keys($agg) as $lieuId) {
            $db->prepare('DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?')->execute([$episodeId, $lieuId]);
            $db->prepare('INSERT INTO episode_lieux (episode_id, lieu_id, statut) VALUES (?, ?, ?)')->execute([$episodeId, $lieuId, 'present']);
        }
    }

    return $stats['repliques_par_lieu'];
}

function handleDecorsAuto(PDO $db): void {
    $rows = $db->query("SELECT id, texte_episode FROM episodes WHERE texte_episode IS NOT NULL AND TRIM(texte_episode) <> ''")->fetchAll();
    $episodesAnalyses = 0;
    $presences = 0;

    foreach ($rows as $row) {
        $epId = (int)$row['id'];
        $stats = analyserTexte($row['texte_episode']);
        $lieux = enrichirStatsLieuxEpisode($db, $epId, $stats, true);
        $presences += count($lieux);

        $db->prepare("
            INSERT OR REPLACE INTO episode_stats
                (episode_id, nb_repliques_total, nb_mots, nb_scenes, duree_estimee_min, stats_json, analysed_at)
            VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
        ")->execute([
            $epId,
            $stats['nb_repliques_total'],
            $stats['nb_mots'],
            $stats['nb_scenes'],
            $stats['duree_estimee_min'],
            json_encode($stats),
        ]);
        syncEpisodeStatsTables($db, $epId, $stats);

        $episodesAnalyses++;
    }

    echo json_encode([
        'ok' => true,
        'episodes_analyses' => $episodesAnalyses,
        'presences_detectees' => $presences,
    ]);
}

// On lit et on compare avec des apostrophes droites et des espaces ordinaires : « L’HOMME », « VISITEUR 1 » avec une insécable, la fiche « D’Artagnan »
function typoSimple(?string $t): string {
    return str_replace(["\u{2019}", "\u{00A0}", "\u{202F}"], ["'", ' ', ' '], (string)$t);
}

// Une pièce, un roman, une BD, un spot ou un jeu sont réécrits en script. Deux marques invisibles y gardent ce que le genre a reconnu : un nom
// qui parle, et un texte dit ou raconté. « NON ! » en capitales dans une bulle n'y est donc pas un nom, ni « FIN » une transition
const NOM_LU = "\u{2063}";
const TEXTE_LU = "\u{2060}";

function texteLu(string $t): string {
    return ancienneLecture() ? $t : TEXTE_LU . str_replace(["\n", NOM_LU, TEXTE_LU], [' ', '', ''], $t);
}

// Avant la version 0.1.2, une description en capitales, lue comme un nom, passait en minuscules
function recitLu(string $t): string {
    if (!ancienneLecture()) return texteLu($t);
    return mb_strtoupper($t, 'UTF-8') === $t ? mb_convert_case($t, MB_CASE_TITLE, 'UTF-8') : $t;
}

function repliqueLue(string $qui, string $t): string {
    if (ancienneLecture()) return "$qui\n" . texteLu($t);
    return nomIgnore($qui) ? texteLu("$qui — $t") : NOM_LU . $qui . "\n" . texteLu($t);
}

// Un nom écarté dans Config → Noms détectés
function nomIgnore(string $nom): bool {
    return (reglesNoms()[normaliserNomPersoPourMatch($nom)]['regle'] ?? '') === 'ignorer';
}

// Dans un scénario, les didascalies aussi s'écrivent en capitales : un nom qui n'y ressemble pas est écarté, sauf si le texte le met au moins une fois
// à la place d'un nom : devant « : » ou, comme en Fountain, une ligne vide au-dessus et la réplique collée dessous (« L'APPRENTI-BOULANGER »)
function nomsEcartes(array $lignes): Closure {
    $aSaPlace = null;
    return function (string $nom) use ($lignes, &$aSaPlace): bool {
        if (ancienneLecture()) return estFauxPersonnage($nom);
        if (!estScenario()) return nomIgnore($nom);
        if (!estFauxPersonnage($nom)) return false;
        if (!estNomDevant($nom)) return true;
        if ($aSaPlace === null) {
            $aSaPlace = [];
            foreach ($lignes as $i => $l) {
                $l = trim($l);
                if (str_contains($l, ':') && ($r = repliqueEnLigne($l))) { $aSaPlace[$r[0]] = true; continue; }
                $avant = trim($lignes[$i - 1] ?? '');
                $dessous = trim($lignes[$i + 1] ?? '');
                if ($dessous === '' || ($avant !== '' && !ouvreScene($avant)) || ($n = nomEnTeteDeReplique($l)) === null) continue;
                if (preg_match('/\p{Ll}|^\(/u', $dessous) && !ouvreScene($dessous) && nomEnTeteDeReplique($dessous) === null) $aSaPlace[$n] = true;
            }
        }
        return !isset($aSaPlace[$nom]);
    };
}

function normaliserScript(string $texte): string {
    if (estRoman()) return proseVersScript($texte);
    if (estBD()) return bdVersScript($texte);
    if (genreTexte()) return genreVersScript($texte);
    return typoSimple($texte);
}

// Une transition collée à une réplique n'en fait pas partie
function estTransition(string $ligne): bool {
    // Fountain force une transition avec « > ». « COUPERIN », « COUPEZ ! » n'en sont pas
    return preg_match('/^(?:>\s*)?(?:FONDU|COUPE|G[ÉE]N[ÉE]RIQUE|FIN)\b/u', $ligne) && mb_strtoupper($ligne, 'UTF-8') === $ligne;
}

// Collées sous une réplique, « FONDU AU NOIR. », « COUPE SUR : », « FIN DU TEASER » ne sont dites par personne ; « COUPE LE MOTEUR », « FIN DE LA DISCUSSION ! » le sont
function transitionSousReplique(string $ligne): bool {
    return estTransition($ligne) && (ancienneLecture() || !preg_match('/[!?]\s*[»"]?$|^COUPE (?:(?:LE|LA|LES|LUI|MOI|TOUT|TON|TA|TES|[ÇC]A|VITE|DONC)\b|L\')/u', $ligne));
}

// « Je précise : … » est une phrase ; seul un nom en capitales ouvre une réplique en ligne
function estNomEnLigne(string $nom): bool {
    return mb_strtoupper($nom, 'UTF-8') === $nom && (ancienneLecture() ? !estFauxPersonnage($nom) : estNomDevant($nom));
}

// $dejaScript : texte déjà réécrit depuis la prose d'un roman
function analyserTexte(string $texte, bool $dejaScript = false): array {
    if (estRoman() && !$dejaScript) {
        // Dans un roman, les mots comptent toute la prose et la durée devient un temps de lecture
        $stats = analyserTexte(proseVersScript($texte), true);
        $stats['nb_mots_dialogue'] = $stats['nb_mots'];
        $stats['nb_mots'] = compterMotsProse($texte);
        $stats['duree_estimee_min'] = max(1, (int)round($stats['nb_mots'] / 250));
        return $stats;
    }
    // Théâtre, pub, jeu : le texte est relu en script, et chaque unité garde ses scènes même muettes
    if (genreTexte() && !$dejaScript) {
        $stats = analyserTexte(genreVersScript($texte), true);
        $stats['duree_estimee_min'] = dureeGenre($texte);
        return $stats;
    }
    if (estBD() && !$dejaScript) {
        // Une case est une scène, une bulle une réplique ; une case sans bulle compte quand même
        return analyserTexte(bdVersScript($texte), true);
    }
    if (estFilm() && !$dejaScript) {
        // Une séquence sans dialogue reste une séquence ; la durée se lit à la page
        $stats = analyserTexte(typoSimple($texte), true);
        $stats['duree_estimee_min'] = max(1, (int)round(array_sum(paginerScenario(blocsScenario($texte), miseEnPageCourante())['sequences'])));
        return $stats;
    }
    if (!$dejaScript) $texte = normaliserScript($texte);
    // Sans les passages mis de côté ni les réglages de Beat
    $texte = scriptSansCote($texte);
    $texte = depuisPremiereScene($texte);

    $lines = explode("\n", $texte);
    $repliques = [];
    $mots = 0;          // Compte uniquement les mots des dialogues (répliques)
    $currentPerso = null;
    $dialogueOuvert = false; // true = on est dans le bloc dialogue d'un personnage

    // ── Découpage en scènes ──────────────────────────────────────────────────
    $scenes = [];
    $currentScene = ['persos' => [], 'repliques' => [], 'mots' => 0, 'lieu_raw' => null, 'slugline' => null];
    $isSlugline = function(string $line): bool {
        if (ouvreScene($line)) return true;
        if (preg_match('/^[-=]{3,}\s*$/', $line)) return true;
        return false;
    };
    $scenePerso = null;

    $ecarte = nomsEcartes($lines);
    foreach ($lines as $line) {
        $line = trim($line);

        // Ligne vide → ferme le bloc dialogue en cours
        if ($line === '') {
            // Le bloc de dialogue est fini : ce qui suit est une didascalie, sauf nouveau nom
            if ($dialogueOuvert) $currentPerso = null;
            $dialogueOuvert = false;
            continue;
        }

        // Nouvelle scène ?
        if ($isSlugline($line)) {
            if (!empty($currentScene['persos']) || !empty($currentScene['repliques']) || ($dejaScript && $currentScene['slugline'] !== null)) {
                $scenes[] = $currentScene;
            }
            $currentScene = [
                'persos'    => [],
                'repliques' => [],
                'mots'      => 0,
                'lieu_raw'  => extraireLieuSlugline($line),
                'slugline'  => $line,
            ];
            $scenePerso = null;
            $currentPerso = null;
            $dialogueOuvert = false;
            // Sluglines ne comptent pas dans les mots de dialogue
            continue;
        }

        // Parenthetical Fountain : (entre parenthèses) → ignorer, garder le perso courant
        if (preg_match('/^\(.*\)$/', $line)) {
            // On reste dans le bloc dialogue du personnage courant
            continue;
        }

        // Détection format screenplay BEAT/Fountain : NOM EN MAJUSCULES seul sur une ligne
        // (avec éventuellement un parenthetical sur la même ligne : "MARIE (V.O.)")
        if (($nom = nomEnTeteDeReplique($line)) !== null) {
            if (!$ecarte($nom)) {
                $currentPerso   = $nom;
                $scenePerso     = $nom;
                $dialogueOuvert = false; // Le bloc dialogue commence à la prochaine ligne de texte
                continue;
            } elseif (!$currentPerso || transitionSousReplique($line)) {
                // Didascalie en majuscules : fin du bloc dialogue
                $currentPerso   = null;
                $scenePerso     = null;
                $dialogueOuvert = false;
                continue;
            }
            // Sinon « OK » ou un mot crié : la réplique continue
        }

        // Détection format "NOM: réplique" (scripts non-Fountain)
        if ($enLigne = repliqueEnLigne($line)) {
            [$nom, $replique] = $enLigne;
            if (!isset($repliques[$nom])) $repliques[$nom] = ['nb_repliques' => 0, 'nb_mots' => 0, 'type' => 'autre'];
            $repliques[$nom]['nb_repliques']++;
            $nMots = compterMots($replique);
            $repliques[$nom]['nb_mots'] += $nMots;
            $mots += $nMots;
            if (!isset($currentScene['repliques'][$nom])) $currentScene['repliques'][$nom] = 0;
            $currentScene['repliques'][$nom]++;
            if (!in_array($nom, $currentScene['persos'])) $currentScene['persos'][] = $nom;
            $currentScene['mots'] += $nMots;
            $currentPerso   = null;
            $scenePerso     = null;
            $dialogueOuvert = false;
            continue;
        }

        // « FONDU AU NOIR. » collé sous une réplique n'est pas dit par le personnage
        if ($currentPerso !== null && !ancienneLecture() && transitionSousReplique($line)) {
            $currentPerso = null;
            $dialogueOuvert = false;
            continue;
        }

        // Ligne de dialogue après un nom détecté (format screenplay Fountain)
        if ($currentPerso !== null) {
            // C'est une ligne de dialogue : on l'accumule
            if (!isset($repliques[$currentPerso])) $repliques[$currentPerso] = ['nb_repliques' => 0, 'nb_mots' => 0, 'type' => 'autre'];

            // On n'incrémente nb_repliques qu'à la première ligne du bloc dialogue
            if (!$dialogueOuvert) {
                $repliques[$currentPerso]['nb_repliques']++;
                if (!isset($currentScene['repliques'][$currentPerso])) $currentScene['repliques'][$currentPerso] = 0;
                $currentScene['repliques'][$currentPerso]++;
                // Un nom seul n'est pas une présence : le personnage entre en scène à sa première réplique
                if (!in_array($currentPerso, $currentScene['persos'])) $currentScene['persos'][] = $currentPerso;
                $dialogueOuvert = true;
            }

            $nMots = compterMots($line);
            $repliques[$currentPerso]['nb_mots'] += $nMots;
            $mots += $nMots;
            $currentScene['mots'] += $nMots;
            continue;
        }

        // Ligne d'action / didascalie ordinaire → on ne compte pas les mots
        $dialogueOuvert = false;
    }

    // Clore la dernière scène
    if (!empty($currentScene['persos']) || !empty($currentScene['repliques']) || ($dejaScript && $currentScene['slugline'] !== null)) {
        $scenes[] = $currentScene;
    }

    // Aucune réplique : tous les mots du texte, sans les en-têtes
    if (empty($repliques)) $mots = compterMots(implode("\n", array_filter($lines, fn($l) => !$isSlugline(trim($l)))));

    // Trier par nombre de répliques
    arsort($repliques);

    $totalRepliques = array_sum(array_column($repliques, 'nb_repliques'));
    // Estimation : ~2 minutes par page, ~175 mots/min
    $duree = max(1, (int)round($mots / 175));

    // « PAUL ET LÉA » : une seule réplique dans le total, mais dite par chacun des deux
    foreach (array_keys($repliques) as $nom) {
        if (ancienneLecture() || isset(nomsDesFiches()[normaliserNomPersoPourMatch((string)$nom)]) || !($reunis = nomsReunis((string)$nom))) continue;
        foreach ($reunis as $r) {
            $repliques[$r] ??= ['nb_repliques' => 0, 'nb_mots' => 0, 'type' => 'autre'];
            foreach (['nb_repliques', 'nb_mots'] as $c) $repliques[$r][$c] += $repliques[$nom][$c];
        }
        unset($repliques[$nom]);
        foreach ($scenes as &$sc) {
            if (!isset($sc['repliques'][$nom])) continue;
            foreach ($reunis as $r) $sc['repliques'][$r] = ($sc['repliques'][$r] ?? 0) + $sc['repliques'][$nom];
            unset($sc['repliques'][$nom]);
            $sc['persos'] = array_values(array_unique(array_merge(array_diff($sc['persos'], [$nom]), $reunis)));
        }
        unset($sc);
        arsort($repliques);
    }

    // ── Sérialiser les scènes (format allégé pour stats_json) ───────────────
    $scenesOut = [];
    foreach ($scenes as $sc) {
        // Dans un roman, un film ou une BD, une scène sans dialogue reste une scène
        if (empty($sc['persos']) && !($dejaScript && $sc['slugline'] !== null)) continue;
        $scenesOut[] = [
            'persos'    => array_values($sc['persos']),
            'repliques' => $sc['repliques'],   // [nom => nb]
            'mots'      => $sc['mots'],
            'lieu_raw'  => $sc['lieu_raw'] ?? null,
            'slugline'  => $sc['slugline'] ?? null,
        ];
    }

    return [
        'nb_repliques_total' => $totalRepliques,
        'nb_mots'            => $mots,
        'nb_scenes'          => count($scenesOut),
        'duree_estimee_min'  => $duree,
        'repliques_par_perso'=> $repliques,
        'scenes'             => $scenesOut,
    ];
}

// ===================== ANALYSE MULTI-ÉPISODES =====================

function handleAnalyse(PDO $db, array $body): void {
    $ids = array_filter(array_map('intval', $body['episode_ids'] ?? []));
    if (empty($ids)) {
        echo json_encode(['error' => 'Aucun épisode sélectionné']);
        return;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    // Données épisodes
    $stmt = $db->prepare("
        SELECT e.*, s.numero as saison_numero, s.nom as saison_nom
        FROM episodes e JOIN saisons s ON s.id = e.saison_id
        WHERE e.id IN ($placeholders)
        ORDER BY s.numero, e.numero_episode
    ");
    $stmt->execute($ids);
    $episodes = $stmt->fetchAll();

    // Stats texte
    $stmt = $db->prepare("SELECT * FROM episode_stats WHERE episode_id IN ($placeholders)");
    $stmt->execute($ids);
    $statsRows = $stmt->fetchAll();
    $statsMap = array_column($statsRows, null, 'episode_id');
    $statsPersosByEpisode = fetchStatsPersonnagesByEpisode($db, $ids);
    $statsScenesByEpisode = fetchStatsScenesByEpisode($db, $ids);

    // Répliques par personnage (depuis episode_personnages + extras)
    $stmt = $db->prepare("
        SELECT p.id as personnage_id, p.est_principal,
               ep.nb_repliques, ep.present, ep.episode_id
        FROM episode_personnages ep
        JOIN personnages p ON p.id = ep.personnage_id
        WHERE ep.episode_id IN ($placeholders)
    ");
    $stmt->execute($ids);
    $tousPersonnages = $db->query('SELECT * FROM personnages')->fetchAll();
    $courts = nomsCourts($tousPersonnages);
    $presences = array_map(fn($pr) => ['nom' => $courts[(int)$pr['personnage_id']]] + $pr, $stmt->fetchAll());

    // Extras
    $stmt = $db->prepare("SELECT * FROM episode_extras WHERE episode_id IN ($placeholders)");
    $stmt->execute($ids);
    $extras = $stmt->fetchAll();

    // Thèmes
    $stmt = $db->prepare("
        SELECT et.episode_id, t.id, t.nom, t.couleur, et.intensite
        FROM episode_themes et JOIN themes t ON t.id = et.theme_id
        WHERE et.episode_id IN ($placeholders)
    ");
    $stmt->execute($ids);
    $themeRows = $stmt->fetchAll();

    // Agréger par personnage
    $parPersonnage = [];
    $comptees = [];
    foreach ($presences as $pr) {
        $nom = $pr['nom'];
        $comptees[$nom][(int)$pr['episode_id']] = (int)$pr['nb_repliques'];
        if (!isset($parPersonnage[$nom])) {
            $parPersonnage[$nom] = [
                'personnage_id'  => $pr['personnage_id'],
                'nom'            => $nom,
                'total_repliques'=> 0,
                'nb_presences'   => 0,
                'est_principal'  => (int)($pr['est_principal'] ?? 0) >= 2 ? 1 : 0,
                'est_recurrent'  => (int)($pr['est_principal'] ?? 0) == 1 ? 1 : 0,
                'episodes_details' => []
            ];
        }
        if ($pr['present']) {
            $parPersonnage[$nom]['nb_presences']++;
        }
        if ($pr['nb_repliques'] > 0) {
            $parPersonnage[$nom]['total_repliques'] += (int)$pr['nb_repliques'];
            $ep = array_values(array_filter($episodes, fn($e) => $e['id'] == $pr['episode_id']))[0] ?? null;
            if ($ep) {
                $parPersonnage[$nom]['episodes_details'][] = [
                    'code' => 'S' . $ep['saison_numero'] . 'E' . str_pad($ep['numero_episode'], 2, '0', STR_PAD_LEFT),
                    'nb_repliques' => (int)$pr['nb_repliques']
                ];
            }
        }
    }

    // Le nom affiché de la fiche qui correspond au nom lu dans le script, null sans fiche
    $resolus = [];
    $resolveNomParse = function(string $nomParse) use ($tousPersonnages, $courts, &$resolus): ?string {
        if (!array_key_exists($nomParse, $resolus)) $resolus[$nomParse] = $courts[(int)(matcherPersonnageDepuisNom($nomParse, $tousPersonnages)['id'] ?? 0)] ?? null;
        return $resolus[$nomParse];
    };

    // Extras dans les répliques — passent par le resolver pour éviter les doublons
    $saisis = [];
    // Un extra saisi à la main (« Le serveur ») est aussi lu dans le script (« LE SERVEUR ») : un seul compte, le plus grand
    $extrasParNom = [];
    foreach ($extras as $x) {
        $cleDB = $resolveNomParse($x['nom']);
        $key = $cleDB ?? $x['nom'];
        if (!$cleDB) $extrasParNom[normaliserNomPersoPourMatch($key)] ??= $key;
        $key = $cleDB ?? $extrasParNom[normaliserNomPersoPourMatch($key)];
        if (!isset($parPersonnage[$key])) {
            $parPersonnage[$key] = ['personnage_id' => null, 'nom' => $key, 'total_repliques' => 0, 'nb_presences' => 0, 'episodes_details' => []];
        }
        // Devenu une fiche, ses répliques sont peut-être déjà comptées dans cet épisode
        if ($cleDB) $parPersonnage[$key]['total_repliques'] += max(0, (int)$x['nb_repliques'] - ($comptees[$key][(int)$x['episode_id']] ?? 0));
        else $saisis[$key][(int)$x['episode_id']] = ($saisis[$key][(int)$x['episode_id']] ?? 0) + (int)$x['nb_repliques'];
    }

    // Stats des textes analysés
    $totalRepliquesTexte = 0;
    $totalMots = 0;
    $duree = 0;
    foreach ($statsMap as $epId => $st) {
        $totalRepliquesTexte += (int)$st['nb_repliques_total'];
        $totalMots           += (int)$st['nb_mots'];
        $duree               += (int)$st['duree_estimee_min'];

        $ep = array_values(array_filter($episodes, fn($e) => $e['id'] == $epId))[0] ?? null;
        $epCode = $ep ? ('S' . $ep['saison_numero'] . 'E' . str_pad($ep['numero_episode'], 2, '0', STR_PAD_LEFT)) : '?';

        // Une fiche renommée garde les répliques que le script donne encore à son ancien nom : elles ne se comptent qu'une fois
        $gardees = array_filter(array_map(fn($parEp) => $parEp[(int)$epId] ?? 0, $comptees));
        foreach ($statsPersosByEpisode[(int)$epId] ?? [] as $nomParse => $data) unset($gardees[$resolveNomParse((string)$nomParse) ?? '']);

        foreach ($statsPersosByEpisode[(int)$epId] ?? [] as $nomParse => $data) {
            $nbRepl = (int)($data['nb_repliques'] ?? 0);
            if ($nbRepl === 0) continue;

            // Résoudre vers un personnage DB existant
            $cleDB = $resolveNomParse($nomParse);

            if ($cleDB && isset($parPersonnage[$cleDB])) {
                // Fusionner dans l'entrée DB existante — prendre la valeur parsée (source de vérité)
                if ($parPersonnage[$cleDB]['total_repliques'] === 0) {
                    $parPersonnage[$cleDB]['total_repliques'] = $nbRepl;
                } else {
                    $parPersonnage[$cleDB]['total_repliques'] = max($parPersonnage[$cleDB]['total_repliques'], $nbRepl);
                }
                // Ajouter le détail épisode si pas déjà présent
                $hasDetail = false;
                foreach ($parPersonnage[$cleDB]['episodes_details'] as $ed) {
                    if ($ed['code'] === $epCode) { $hasDetail = true; break; }
                }
                if (!$hasDetail) {
                    $parPersonnage[$cleDB]['episodes_details'][] = ['code' => $epCode, 'nb_repliques' => $nbRepl];
                }
            } else {
                // Non reconnu dans la DB → filtrer les faux personnages
                if (nomIgnore((string)$nomParse)) continue;
                if (($renommee = array_search($nbRepl, $gardees, true)) !== false) { unset($gardees[$renommee]); continue; }
                $nomParse = $extrasParNom[normaliserNomPersoPourMatch($nomParse)] ?? $nomParse;
                if (isset($saisis[$nomParse][(int)$epId])) $saisis[$nomParse][(int)$epId] = max(0, $saisis[$nomParse][(int)$epId] - $nbRepl);
                if (!isset($parPersonnage[$nomParse])) {
                    $parPersonnage[$nomParse] = [
                        'personnage_id'    => null,
                        'nom'              => $nomParse,
                        'total_repliques'  => 0,
                        'nb_presences'     => 0,
                        'episodes_details' => []
                    ];
                }
                $parPersonnage[$nomParse]['total_repliques'] += $nbRepl;
                $parPersonnage[$nomParse]['episodes_details'][] = ['code' => $epCode, 'nb_repliques' => $nbRepl];
            }
        }
    }

    foreach ($saisis as $nom => $reste) $parPersonnage[$nom]['total_repliques'] += array_sum($reste);

    // Nb épisodes uploadés par saison
    $nbUploadedBySaison = [];
    foreach ($episodes as $ep) {
        $sid = $ep['saison_id'] ?? $ep['saison_numero'];
        if (!isset($nbUploadedBySaison[$ep['saison_id']])) $nbUploadedBySaison[$ep['saison_id']] = 0;
        if (isset($statsMap[$ep['id']])) $nbUploadedBySaison[$ep['saison_id']]++;
    }

    // Total répliques (combiner texte analysé et manuel) — doit être calculé AVANT les % par perso
    $totalRepliques = $totalRepliquesTexte ?: array_sum(array_column($parPersonnage, 'total_repliques'));

    // Durée totale + % présence/répliques par personnage
    $totalEpisodesSerie = (int)$db->query('SELECT COUNT(*) FROM episodes')->fetchColumn();
    foreach ($parPersonnage as &$pp) {
        if ($pp['personnage_id']) {
            $durStmt = $db->prepare("
                SELECT COALESCE(SUM(
                    CASE WHEN es.nb_repliques_total > 0
                        THEN es.duree_estimee_min * 1.0 * ep.nb_repliques / es.nb_repliques_total
                        ELSE 0
                    END
                ), 0)
                FROM episode_personnages ep
                JOIN episode_stats es ON es.episode_id = ep.episode_id
                WHERE ep.personnage_id = ? AND ep.episode_id IN ($placeholders) AND ep.present = 1
            ");
            $durStmt->execute(array_merge([$pp['personnage_id']], $ids));
            $pp['duree_totale_min'] = (int)round($durStmt->fetchColumn());
        } else {
            $pp['duree_totale_min'] = 0;
        }
        $pp['pct_presence']  = count($ids) > 0 ? round(($pp['nb_presences']    / count($ids))       * 100) : 0;
        $pp['pct_repliques'] = $totalRepliques  > 0 ? round(($pp['total_repliques'] / $totalRepliques) * 100) : 0;
    }
    unset($pp);

    // Trier par répliques
    usort($parPersonnage, fn($a, $b) => $b['total_repliques'] - $a['total_repliques']);

    // Thèmes agrégés
    $themeAgg = [];
    foreach ($themeRows as $t) {
        $key = $t['nom'];
        if (!isset($themeAgg[$key])) $themeAgg[$key] = ['nom' => $key, 'couleur' => $t['couleur'], 'nb_episodes' => 0];
        $themeAgg[$key]['nb_episodes']++;
    }
    usort($themeAgg, fn($a,$b) => $b['nb_episodes'] - $a['nb_episodes']);

    // Stats avancement
    $avgAvancement = count($episodes) ? (int)round(array_sum(array_column($episodes, 'avancement')) / count($episodes)) : 0;
    $totalPages = array_sum(array_column($episodes, 'nb_pages'));
    $nbFinals = count(array_filter($episodes, fn($e) => in_array($e['jet'], JETS_FINIS, true)));

    // ── par_episode_scenes : détail des scènes par épisode (pour Densité et Timeline) ──
    // On extrait les scènes depuis stats_json déjà stocké par analyserTexte().
    // Chaque entrée : { episode_id, label, titre, scenes: [{ persos[], repliques, mots }] }
    $parEpisodeScenes = [];
    foreach ($episodes as $ep) {
        $epId  = $ep['id'];
        $st    = $statsMap[$epId] ?? null;
        if (!$st) continue;

        $storedScenes = $statsScenesByEpisode[(int)$epId] ?? [];
        if (empty($storedScenes)) continue;

        $scenes = [];
        foreach ($storedScenes as $sc) {
            // Résoudre les noms parsés vers les noms DB
            $persosDB = [];
            foreach ($sc['persos'] ?? [] as $nomParse) {
                $resolved = $resolveNomParse($nomParse);
                $persosDB[] = $resolved ?? $nomParse;
            }
            // sc['repliques'] est stocké comme [nom => nb] — on somme pour obtenir un total entier
            $nbRepliques = is_array($sc['repliques'] ?? null)
                ? (int)array_sum($sc['repliques'])
                : (int)($sc['repliques'] ?? 0);
            $scenes[] = [
                'persos'    => array_values(array_unique($persosDB)),
                'repliques' => $nbRepliques,
                'mots'      => (int)($sc['mots'] ?? 0),
            ];
        }

        if (empty($scenes)) continue;

        $epCode = 'S' . $ep['saison_numero'] . 'E' . str_pad($ep['numero_episode'], 2, '0', STR_PAD_LEFT);
        $parEpisodeScenes[] = [
            'episode_id' => $epId,
            'label'      => $epCode . ($ep['titre'] ? ' — ' . $ep['titre'] : ''),
            'titre'      => $ep['titre'] ?? null,
            'scenes'     => $scenes,
        ];
    }

    // ── top_mots : fréquence des mots dans les textes uploadés des épisodes sélectionnés ──
    // On lit texte_episode directement depuis la table episodes (stocké par handleUpload).
    $stopwords = array_flip([
        // Articles, pronoms, prépositions
        'le','la','les','un','une','des','du','de','d','l','a','au','aux','en','et','ou',
        'mais','donc','or','ni','car','que','qui','quoi','dont','se','si','je','tu','il','elle',
        'nous','vous','ils','elles','me','te','lui','y','on','mon','ma','mes','ton','ta','tes',
        'son','sa','ses','notre','votre','leur','leurs','ce','cet','cette','ces','ca','c','j',
        'n','m','s','qu','ne','pas','plus','tres','bien','tout','tous','toute','toutes',
        'par','pour','sur','sous','dans','avec','sans','entre','vers','chez','apres','avant','contre',
        'meme','aussi','alors','encore','puis','deja','non','oui','ah','oh','eh','hm','bon','ben',
        'la','ici','ainsi','peu','trop','moins','comme','quand','comment','pourquoi','parce',
        'voila','va','allons','allez',
        // Pronoms et mots grammaticaux supplémentaires
        'moi','toi','soi','eux','maintenant','jamais','toujours','souvent','parfois',
        'quelque','quelques','plusieurs','chaque','quel','quelle',
        'tant','autant','assez','environ',
        'non','oui','bah','euh','hein',
        // Mots parasites de script (indications techniques et anglicismes formatage)
        'pause','string','uuid','window','name','type','gender','revision',
        'int','ext','you','the','and','for','this','that','with',
    ]);

    // Construire la liste normalisée de tous les noms/prénoms/noms d'affichage de personnages à exclure
    $nomsPersoExclus = [];
    foreach ($tousPersonnages as $p) {
        foreach (['prenom','nom','nom_affichage'] as $champ) {
            if (!empty($p[$champ])) {
                $nomsPersoExclus[] = normaliserNomPersoPourMatch($p[$champ]);
            }
        }
    }
    $nomsPersoExclus = array_flip(array_filter($nomsPersoExclus));

    // Seul ce que disent les personnages compte : ni didascalies, ni noms, ni métadonnées
    $freqMots = [];
    $texteStmt = $db->prepare("SELECT texte_episode FROM episodes WHERE id = ? AND texte_episode IS NOT NULL");
    foreach ($ids as $epId) {
        $texteStmt->execute([$epId]);
        $row = $texteStmt->fetch();
        if (!$row || !$row['texte_episode']) continue;

        $texte = mb_strtolower(texteDesRepliques($row['texte_episode']), 'UTF-8');
        $texte = str_replace(
            ['é','è','ê','ë','à','â','ä','î','ï','ô','ö','ù','û','ü','ç','œ','æ'],
            ['e','e','e','e','a','a','a','i','i','o','o','u','u','u','c','oe','ae'],
            $texte
        );
        $texte = preg_replace('/[^a-z\s\-\']/u', ' ', $texte);
        $mots  = preg_split('/[\s\-\']+/u', $texte, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($mots as $mot) {
            $mot = trim($mot, "-'");
            if (mb_strlen($mot) < 3) continue;
            if (isset($stopwords[$mot])) continue;
            // Exclure les noms de personnages (prénoms, noms, noms d'affichage)
            if (isset($nomsPersoExclus[$mot])) continue;
            $freqMots[$mot] = ($freqMots[$mot] ?? 0) + 1;
        }
    }

    // Verbes conjugués — stopwords optionnels (toggle côté JS)
    $stopwordsVerbes = array_flip([
        'etre','avoir','est','sont','etait','etaient','sera','serait','serais','serons','seront',
        'ai','as','avons','avez','ont','avait','avaient','aura','aurait','aurais','aurons','auront',
        'eu','eue','ete',
        'fait','fais','faire','dit','dis','dire',
        'vois','voit','voyons','voyez','voient','voir',
        'veux','veut','vouloir','voulais','voulait','voulez','voulons','veulent',
        'suis','sais','sait','savoir','savais','savait',
        'peux','peut','pouvoir','pouvais','pouvait','pouvez','peuvent',
        'dois','doit','devoir','devais','devait','devez','doivent',
        'vais','vas','vont','allais','allait',
        'faut','falloir',
        'crois','croit','croire','croyais','croyait',
        'viens','vient','venir','venais','venait',
        'suis','suit','suivre',
        'avais','avait','avez','avons','aurai','aurez',
        'etais','etait','etiez','etions',
        'faisais','faisait','faisiez','faisions',
        'disais','disait','disiez','disions',
    ]);

    // Trier tous les mots par fréquence décroissante
    arsort($freqMots);

    // Top 300 pour le nuage et les barres (sans/avec verbes)
    $topMotsSansVerbes = [];
    $topMotsAvecVerbes = [];
    $iSans = 0;
    $iAvec = 0;
    foreach ($freqMots as $mot => $nb) {
        if ($iSans < 300 && !isset($stopwordsVerbes[$mot])) {
            $topMotsSansVerbes[] = ['mot' => $mot, 'nb' => $nb];
            $iSans++;
        }
        if ($iAvec < 300) {
            $topMotsAvecVerbes[] = ['mot' => $mot, 'nb' => $nb];
            $iAvec++;
        }
        if ($iSans >= 300 && $iAvec >= 300) break;
    }

    // Listes complètes pour la recherche (tous les mots, sans limite)
    $allMotsSansVerbes = [];
    $allMotsAvecVerbes = [];
    foreach ($freqMots as $mot => $nb) {
        $allMotsAvecVerbes[] = ['mot' => $mot, 'nb' => $nb];
        if (!isset($stopwordsVerbes[$mot])) {
            $allMotsSansVerbes[] = ['mot' => $mot, 'nb' => $nb];
        }
    }

    echo json_encode([
        'nb_episodes'            => count($episodes),
        'total_repliques'        => $totalRepliques,
        'total_mots'             => $totalMots,
        'duree_totale'           => $duree,
        'par_personnage'         => array_values($parPersonnage),
        'par_theme'              => array_values($themeAgg),
        'avancement_moyen'       => $avgAvancement,
        'nb_pages_total'         => $totalPages,
        'nb_finals'              => $nbFinals,
        'nb_uploaded_by_saison'  => $nbUploadedBySaison,
        'total_episodes_serie'   => $totalEpisodesSerie,
        'par_episode_scenes'     => $parEpisodeScenes,
        'top_mots'               => $topMotsSansVerbes,
        'top_mots_avec_verbes'   => $topMotsAvecVerbes,
        'all_mots'               => $allMotsSansVerbes,
        'all_mots_avec_verbes'   => $allMotsAvecVerbes,
    ]);
}
// Un nombre tapé, collé ou importé : jamais du texte, jamais hors des bornes
function nombreEntre($v, int $min, int $max): int|float {
    return is_scalar($v) && is_numeric($v) ? max($min, min($max, $v + 0)) : $min;
}

// ===================== BATCH =====================

function handleBatch(PDO $db, array $body): void {
    initJournalTable($db);

    $episodeIds = array_map('intval', $body['episode_ids'] ?? []);
    $operations = $body['operations'] ?? [];

    if (empty($operations)) {
        http_response_code(400);
        echo json_encode(['error' => 'Aucune opération définie']);
        return;
    }

    // episode_ids peut être vide uniquement si toutes les opérations sont des créations
    $toutesCreations = !empty($operations) && count(array_filter($operations, fn($o) => ($o['type'] ?? '') !== 'creer_episodes')) === 0;
    // Un épisode supprimé entre-temps ne fait pas échouer tous les autres
    $la = array_flip($db->query('SELECT id FROM episodes')->fetchAll(PDO::FETCH_COLUMN));
    $episodeIds = array_values(array_filter($episodeIds, fn($i) => is_scalar($i) && isset($la[(int)$i])));
    if (empty($episodeIds) && !$toutesCreations) {
        http_response_code(400);
        echo json_encode(['error' => 'Aucun épisode sélectionné']);
        return;
    }

    $resultats = [];
    $erreurs   = [];

    // Ce que lit l'auteur, dans le bandeau et le Journal : le nom d'un champ, d'une fiche ou d'un épisode, jamais une colonne ni un numéro interne
    $champDit = ['jet' => 'Jet', 'etat_episode' => 'État', 'avancement' => 'Avancement', 'nb_pages' => 'Pages', 'code' => 'Code', 'date_diege' => 'Date diégétique',
        'date_debut_ecriture' => "Début d'écriture", 'date_fin_ecriture' => "Fin d'écriture", 'intrigue_a' => 'Intrigue A', 'intrigue_b' => 'Intrigue B', 'intrigue_c' => 'Intrigue C',
        'resume' => 'Résumé', 'commentaires' => 'Commentaires'];
    $combien = fn(int $n) => $n . ($n > 1 ? ' épisodes' : ' épisode');
    $surTous = $combien(count($episodeIds));
    $nomsEpisodes = nomsEpisodesJournal($db);
    $fiche = function (string $quoi, string $table, int $id) use ($db): string {
        $st = $db->prepare('SELECT ' . ($table === 'personnages' ? "TRIM(COALESCE(prenom, '') || ' ' || COALESCE(nom, ''))" : 'nom') . " FROM $table WHERE id = ?");
        $st->execute([$id]);
        $nom = trim((string)$st->fetchColumn());
        return $nom === '' ? $quoi : "$quoi « $nom »";
    };

    debuterEcriture($db);
    try {
        foreach ($operations as $op) {
            $type = is_array($op) ? texteCorps($op['type'] ?? '') : '';

            switch ($type) {

                // ── Champ simple ────────────────────────────────────────────
                case 'champ_simple': {
                    $champ  = $op['champ'] ?? '';
                    $valeur = $op['valeur'] ?? null;
                    $champsAutorisés = [
                        'jet', 'etat_episode', 'avancement', 'nb_pages',
                        'code', 'date_diege', 'date_debut_ecriture', 'date_fin_ecriture',
                        'intrigue_a', 'intrigue_b', 'intrigue_c', 'resume', 'commentaires',
                    ];
                    if (!in_array($champ, $champsAutorisés)) {
                        $erreurs[] = "Champ non autorisé : $champ";
                        break;
                    }
                    $valeur = match (true) {
                        $valeur === null => null,
                        $champ === 'avancement' => nombreEntre($valeur, 0, 100),
                        $champ === 'nb_pages' => nombreEntre($valeur, 0, 100000),
                        default => texteCorps($valeur),
                    };
                    if (str_starts_with($champ, 'date_') && $valeur !== null && $valeur !== '' && !dateReelle($valeur)) {
                        $erreurs[] = 'Cette date n\'existe pas.';
                        break;
                    }
                    foreach ($episodeIds as $epId) {
                        // Récupérer valeur avant pour le journal
                        $avStmt = $db->prepare("SELECT $champ FROM episodes WHERE id = ?");
                        $avStmt->execute([$epId]);
                        $av = $avStmt->fetchColumn();

                        $db->prepare("UPDATE episodes SET $champ = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                           ->execute([$valeur, $epId]);

                        // Journal
                        $db->prepare("INSERT INTO journal (action, categorie, entite_label, champ, valeur_avant, valeur_apres, description) VALUES (?,?,?,?,?,?,?)")
                           ->execute(['update', 'episodes', $nomsEpisodes[$epId] ?? '', $champDit[$champ], $av, $valeur, "Batch — {$champDit[$champ]}"]);
                    }
                    $resultats[] = "{$champDit[$champ]} : $surTous mis à jour";
                    break;
                }

                // ── Dates séquentielles ─────────────────────────────────────
                case 'dates_sequentielles': {
                    $champ     = $op['champ'] ?? 'date_diege'; // date_diege | date_debut_ecriture | date_fin_ecriture
                    $dateDebut = $op['date_debut'] ?? null;
                    $pas       = (int)nombreEntre($op['pas_jours'] ?? 7, 1, 36500);
                    $champsOk  = ['date_diege', 'date_debut_ecriture', 'date_fin_ecriture'];
                    if (!in_array($champ, $champsOk) || !$dateDebut) {
                        $erreurs[] = 'Choisis la date de départ.';
                        break;
                    }
                    $dt = dateReelle($dateDebut);
                    if (!$dt) {
                        $erreurs[] = "Cette date n'existe pas.";
                        break;
                    }
                    $avant = $db->prepare("SELECT $champ FROM episodes WHERE id = ?");
                    foreach ($episodeIds as $epId) {
                        $avant->execute([$epId]);
                        $av = $avant->fetchColumn();
                        $valeur = $dt->format('Y-m-d');
                        $db->prepare("UPDATE episodes SET $champ = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                           ->execute([$valeur, $epId]);
                        $db->prepare("INSERT INTO journal (action, categorie, entite_label, champ, valeur_avant, valeur_apres, description) VALUES (?,?,?,?,?,?,?)")
                           ->execute(['update', 'episodes', $nomsEpisodes[$epId] ?? '', $champDit[$champ], $av ?: null, $valeur, 'Batch — dates à la suite']);
                        $dt->modify("+$pas days");
                    }
                    $resultats[] = "{$champDit[$champ]}, à la suite : $surTous mis à jour";
                    break;
                }

                // ── Pages individuelles ─────────────────────────────────────
                case 'pages_individuelles': {
                    // $op['valeurs'] = [ [episode_id => N, nb_pages => N], ... ]
                    $valeurs = $op['valeurs'] ?? [];
                    $count = 0;
                    foreach ($valeurs as $v) {
                        $epId   = (int)($v['episode_id'] ?? 0);
                        $pages  = (int)nombreEntre($v['nb_pages'] ?? 0, 0, 100000);
                        if (!in_array($epId, $episodeIds)) continue;
                        $avant = $db->query("SELECT nb_pages FROM episodes WHERE id = $epId")->fetchColumn();
                        if ((int)$avant === $pages) continue;
                        $db->prepare("UPDATE episodes SET nb_pages = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                           ->execute([$pages, $epId]);
                        $db->prepare("INSERT INTO journal (action, categorie, entite_label, champ, valeur_avant, valeur_apres, description) VALUES (?,?,?,?,?,?,?)")
                           ->execute(['update', 'episodes', $nomsEpisodes[$epId] ?? '', $champDit['nb_pages'], $avant, $pages, 'Batch — pages de chaque épisode']);
                        $count++;
                    }
                    $resultats[] = 'Pages : ' . ($count ? $combien($count) . ' mis à jour' : 'rien à changer');
                    break;
                }

                // ── Ajouter personnage ──────────────────────────────────────
                case 'ajouter_personnage': {
                    $pId      = (int)($op['personnage_id'] ?? 0);
                    $present  = (int)($op['present'] ?? 1);
                    $repliques = isset($op['nb_repliques']) ? (int)$op['nb_repliques'] : null;
                    $deja = $db->prepare('SELECT nb_repliques FROM episode_personnages WHERE episode_id = ? AND personnage_id = ?');
                    if (!$pId) { $erreurs[] = 'Choisis un personnage.'; break; }
                    foreach ($episodeIds as $epId) {
                        // Upsert : supprimer l'existant puis réinsérer
                        $deja->execute([$epId, $pId]);
                        $compte = $repliques ?? (int)$deja->fetchColumn();
                        $db->prepare("DELETE FROM episode_personnages WHERE episode_id = ? AND personnage_id = ?")
                           ->execute([$epId, $pId]);
                        $db->prepare("INSERT INTO episode_personnages (episode_id, personnage_id, present, nb_repliques) VALUES (?,?,?,?)")
                           ->execute([$epId, $pId, $present, $compte]);
                    }
                    $resultats[] = $fiche('Personnage', 'personnages', $pId) . " ajouté à $surTous";
                    break;
                }

                // ── Retirer personnage ──────────────────────────────────────
                case 'retirer_personnage': {
                    $pId = (int)($op['personnage_id'] ?? 0);
                    if (!$pId) { $erreurs[] = 'Choisis un personnage.'; break; }
                    $placeholders = implode(',', array_fill(0, count($episodeIds), '?'));
                    $params = array_merge([$pId], $episodeIds);
                    $db->prepare("DELETE FROM episode_personnages WHERE personnage_id = ? AND episode_id IN ($placeholders)")
                       ->execute($params);
                    $resultats[] = $fiche('Personnage', 'personnages', $pId) . " retiré de $surTous";
                    break;
                }

                // ── Ajouter lieu ────────────────────────────────────────────
                case 'ajouter_lieu': {
                    $lId    = (int)($op['lieu_id'] ?? 0);
                    $statut = $op['statut'] ?? 'present';
                    if (!$lId) { $erreurs[] = 'Choisis un lieu.'; break; }
                    foreach ($episodeIds as $epId) {
                        $db->prepare("DELETE FROM episode_lieux WHERE episode_id = ? AND lieu_id = ?")
                           ->execute([$epId, $lId]);
                        $db->prepare("INSERT INTO episode_lieux (episode_id, lieu_id, statut) VALUES (?,?,?)")
                           ->execute([$epId, $lId, $statut]);
                    }
                    $resultats[] = $fiche('Lieu', 'lieux', $lId) . " ajouté à $surTous";
                    break;
                }

                // ── Retirer lieu ────────────────────────────────────────────
                case 'retirer_lieu': {
                    $lId = (int)($op['lieu_id'] ?? 0);
                    if (!$lId) { $erreurs[] = 'Choisis un lieu.'; break; }
                    $placeholders = implode(',', array_fill(0, count($episodeIds), '?'));
                    $params = array_merge([$lId], $episodeIds);
                    $db->prepare("DELETE FROM episode_lieux WHERE lieu_id = ? AND episode_id IN ($placeholders)")
                       ->execute($params);
                    $resultats[] = $fiche('Lieu', 'lieux', $lId) . " retiré de $surTous";
                    break;
                }

                // ── Ajouter thème ───────────────────────────────────────────
                case 'ajouter_theme': {
                    $tId      = (int)($op['theme_id'] ?? 0);
                    $intensite = $op['intensite'] ?? 'mention';
                    if (!$tId) { $erreurs[] = 'Choisis un thème.'; break; }
                    foreach ($episodeIds as $epId) {
                        $db->prepare("DELETE FROM episode_themes WHERE episode_id = ? AND theme_id = ?")
                           ->execute([$epId, $tId]);
                        $db->prepare("INSERT INTO episode_themes (episode_id, theme_id, intensite) VALUES (?,?,?)")
                           ->execute([$epId, $tId, $intensite]);
                    }
                    $resultats[] = $fiche('Thème', 'themes', $tId) . " ajouté à $surTous";
                    break;
                }

                // ── Retirer thème ───────────────────────────────────────────
                case 'retirer_theme': {
                    $tId = (int)($op['theme_id'] ?? 0);
                    if (!$tId) { $erreurs[] = 'Choisis un thème.'; break; }
                    $placeholders = implode(',', array_fill(0, count($episodeIds), '?'));
                    $params = array_merge([$tId], $episodeIds);
                    $db->prepare("DELETE FROM episode_themes WHERE theme_id = ? AND episode_id IN ($placeholders)")
                       ->execute($params);
                    $resultats[] = $fiche('Thème', 'themes', $tId) . " retiré de $surTous";
                    break;
                }

                // ── Créer épisodes ─────────────────────────────────────
                case 'creer_episodes': {
                    $saisonId = (int)($op['saison_id'] ?? 0);
                    $epDebut  = (int)($op['ep_debut']  ?? 0);
                    $epFin    = (int)($op['ep_fin']    ?? 0);
                    if (!$saisonId || $epDebut < 1 || $epDebut > $epFin || $epFin - $epDebut > 200) {
                        $erreurs[] = 'Choisis une saison, un premier et un dernier numéro (201 épisodes au plus à la fois).';
                        break;
                    }
                    $stNumero = $db->prepare('SELECT numero FROM saisons WHERE id = ?');
                    $stNumero->execute([$saisonId]);
                    $numeroSaison = (int)$stNumero->fetchColumn();
                    $created = 0;
                    $skipped = 0;
                    for ($num = $epDebut; $num <= $epFin; $num++) {
                        // Vérifier doublon
                        $stCheck = $db->prepare("SELECT COUNT(*) FROM episodes WHERE saison_id = ? AND numero_episode = ?");
                        $stCheck->execute([$saisonId, $num]);
                        if ((int)$stCheck->fetchColumn() > 0) { $skipped++; continue; }
                        $stIns = $db->prepare("
                            INSERT INTO episodes (saison_id, numero_episode, jet, avancement, nb_pages)
                            VALUES (?, ?, '1er jet', 0, 0)
                        ");
                        $stIns->execute([$saisonId, $num]);
                        $newId = (int)$db->lastInsertId();
                        $db->prepare("INSERT INTO journal (action, categorie, entite_label, champ, valeur_avant, valeur_apres, description) VALUES (?,?,?,?,?,?,?)")
                           ->execute(['create', 'episodes', codeEpisode(['saison_numero' => $numeroSaison, 'numero_episode' => $num]), null, null, null, 'Batch — épisodes numérotés']);
                        $created++;
                    }
                    $msg = $combien($created) . ($created > 1 ? ' créés' : ' créé');
                    if ($skipped) $msg .= $skipped > 1 ? " ($skipped existaient déjà)" : ' (1 existait déjà)';
                    $resultats[] = $msg;
                    break;
                }

                default:
                    $erreurs[] = 'Opération inconnue.';
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        // Un personnage supprimé entre-temps, un disque plein : index.php sait le dire en clair
        throw $e;
    }

    echo json_encode([
        'ok'        => empty($erreurs),
        'resultats' => $resultats,
        'erreurs'   => $erreurs,
        'nb_episodes' => count($episodeIds),
    ]);
}



function initJournalTable(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS journal (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            action TEXT NOT NULL,
            categorie TEXT NOT NULL,
            entite_label TEXT,
            champ TEXT,
            valeur_avant TEXT,
            valeur_apres TEXT,
            description TEXT NOT NULL
        )
    ");
}

// Un épisode dans le Journal : son titre, ou son code s'il n'en a pas
function nomsEpisodesJournal(PDO $db): array {
    $noms = [];
    foreach ($db->query('SELECT e.id, e.titre, e.numero_episode, s.numero AS saison_numero FROM episodes e JOIN saisons s ON s.id = e.saison_id') as $e) {
        $noms[(int)$e['id']] = trim((string)$e['titre']) ?: codeEpisode($e);
    }
    return $noms;
}

function handleJournal(PDO $db, string $method, ?int $id, array $body): void {
    initJournalTable($db);

    switch ($method) {
        case 'GET':
            $lignes = $db->query('SELECT * FROM journal ORDER BY created_at DESC, id DESC')->fetchAll();
            // Un épisode noté par son numéro interne : on dit lequel c'est. Avant la version 0.1.2, l'édition groupée
            // écrivait « Épisode #57 » ; la première apparition d'un décor garde le numéro, et suit donc un nouveau titre
            $noms = null;
            $lequel = function (string $n) use ($db, &$noms): string {
                $noms ??= nomsEpisodesJournal($db);
                return $noms[(int)$n] ?? 'Épisode supprimé depuis';
            };
            foreach ($lignes as &$l) {
                if (preg_match('/^Épisode #(\d+)$/u', (string)$l['entite_label'], $m)) $l['entite_label'] = $lequel($m[1]);
                if ($l['champ'] === 'Première apparition') foreach (['valeur_avant', 'valeur_apres'] as $k) if (ctype_digit((string)$l[$k])) $l[$k] = $lequel($l[$k]);
            }
            unset($l);
            echo json_encode($lignes);
            break;

        case 'POST':
            $st = $db->prepare("
                INSERT INTO journal (action, categorie, entite_label, champ, valeur_avant, valeur_apres, description)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $st->execute([
                $body['action']        ?? 'update',
                $body['categorie']     ?? 'inconnu',
                $body['entite_label']  ?? null,
                $body['champ']         ?? null,
                $body['valeur_avant']  ?? null,
                $body['valeur_apres']  ?? null,
                $body['description']   ?? '',
            ]);
            echo json_encode(['id' => $db->lastInsertId()]);
            break;

        case 'DELETE':
            $db->exec('DELETE FROM journal');
            echo json_encode(['ok' => true]);
            break;
    }
}

// ===================== LECTEURS & RETOURS =====================

function lecteurTonalite(array $body): string {
    $tonalite = $body['tonalite'] ?? 'neutre';
    return in_array($tonalite, ['positif', 'neutre', 'negatif'], true) ? $tonalite : 'neutre';
}

function lecteurPriorite(array $body): string {
    $priorites = ['Très prioritaire', 'Prioritaire', 'Peu prioritaire', 'Pas prioritaire', 'Peut-être', 'À voir', 'Non'];
    $priorite = trim(texteCorps($body['priorite'] ?? 'À voir'));
    return in_array($priorite, $priorites, true) ? $priorite : 'À voir';
}

function getLecteurDetail(PDO $db, int $lecteurId): ?array {
    $st = $db->prepare('SELECT * FROM lecteurs WHERE id = ?');
    $st->execute([$lecteurId]);
    $lecteur = $st->fetch();
    if (!$lecteur) return null;

    $eps = $db->prepare("SELECT le.*, e.titre, e.numero_episode, s.numero AS saison_numero
        FROM lecteur_episodes le
        JOIN episodes e ON e.id = le.episode_id
        JOIN saisons s ON s.id = e.saison_id
        WHERE le.lecteur_id = ?
        ORDER BY s.numero, e.numero_episode");
    $eps->execute([$lecteurId]);
    $lecteur['episodes'] = $eps->fetchAll();
    foreach ($lecteur['episodes'] as &$episode) {
        $critiques = $db->prepare('SELECT * FROM lecteur_episode_critiques WHERE lecteur_id = ? AND episode_id = ? ORDER BY id DESC');
        $critiques->execute([$lecteurId, $episode['episode_id']]);
        $episode['critiques'] = $critiques->fetchAll();
    }
    unset($episode);

    $critiques = $db->prepare('SELECT * FROM lecteur_critiques_generales WHERE lecteur_id = ? ORDER BY id DESC');
    $critiques->execute([$lecteurId]);
    $lecteur['critiques_generales'] = $critiques->fetchAll();
    return $lecteur;
}

// Tous les lecteurs d'un coup d'œil : qui a reçu quoi, qui a répondu, la moyenne de chaque épisode,
// les relances (envoyé il y a plus de deux semaines, sans retour) et les épisodes changés depuis l'envoi
function lecteursEnsemble(PDO $db): array {
    $lecteurs = $db->query('SELECT id, nom, priorite FROM lecteurs ORDER BY ordre, nom COLLATE NOCASE')->fetchAll();
    $episodes = $db->query('SELECT e.id, e.numero_episode, e.titre, e.texte_episode, s.numero AS saison FROM episodes e JOIN saisons s ON s.id = e.saison_id
        WHERE e.id IN (SELECT episode_id FROM lecteur_episodes) ORDER BY s.numero, e.numero_episode, e.id')->fetchAll();
    $critiques = [];
    foreach ($db->query('SELECT lecteur_id, episode_id, COUNT(*) AS n FROM lecteur_episode_critiques GROUP BY lecteur_id, episode_id')->fetchAll() as $c) $critiques["{$c['lecteur_id']}:{$c['episode_id']}"] = (int)$c['n'];
    $script = [];
    // La seconde empreinte est celle des envois notés avant la version 0.1.2, réglages de Beat compris
    foreach ($episodes as $e) $script[(int)$e['id']] = trim((string)$e['texte_episode']) !== '' ? [md5(trim(sansBeat((string)$e['texte_episode']))), md5(trim((string)$e['texte_episode']))] : null;
    $cases = [];
    $relances = [];
    $aujourdhui = new DateTime(aujourdhui());
    foreach ($db->query('SELECT lecteur_id, episode_id, envoye_le, note, commentaire, empreinte FROM lecteur_episodes')->fetchAll() as $r) {
        $cle = "{$r['lecteur_id']}:{$r['episode_id']}";
        $repondu = $r['note'] !== null || trim((string)$r['commentaire']) !== '' || isset($critiques[$cle]);
        $envoi = dateReelle(substr((string)$r['envoye_le'], 0, 10));
        // Un envoi noté dans le futur n'attend pas encore de réponse
        $jours = $envoi ? max(0, (int)$envoi->diff($aujourdhui)->format('%r%a')) : null;
        $change = $r['empreinte'] !== null && ($script[(int)$r['episode_id']] ?? null) !== null && !in_array($r['empreinte'], $script[(int)$r['episode_id']], true);
        $cases[$cle] = ['envoye' => (string)$r['envoye_le'], 'note' => $r['note'] === null ? null : (float)$r['note'], 'repondu' => $repondu, 'jours' => $jours, 'change' => $change];
        if (!$repondu && $jours !== null && $jours >= 14) $relances[] = ['lecteur' => (int)$r['lecteur_id'], 'episode' => (int)$r['episode_id'], 'jours' => $jours];
    }
    usort($relances, fn($a, $b) => $b['jours'] <=> $a['jours']);
    $moyennes = [];
    foreach ($episodes as $e) {
        $notes = array_values(array_filter(array_map(fn($l) => $cases["{$l['id']}:{$e['id']}"]['note'] ?? null, $lecteurs), fn($n) => $n !== null));
        $moyennes[(int)$e['id']] = $notes ? ['moyenne' => round(array_sum($notes) / count($notes), 1), 'n' => count($notes), 'ecart' => round(max($notes) - min($notes), 1)] : null;
    }
    return [
        'lecteurs' => array_map(fn($l) => ['id' => (int)$l['id'], 'nom' => (string)$l['nom'], 'priorite' => (string)$l['priorite']], $lecteurs),
        'episodes' => array_map(fn($e) => ['id' => (int)$e['id'], 'code' => sprintf('S%dE%02d', $e['saison'], $e['numero_episode']), 'titre' => (string)$e['titre']], $episodes),
        'cases' => $cases, 'moyennes' => $moyennes, 'relances' => array_slice($relances, 0, 100),
    ];
}

function handleLecteurs(PDO $db, string $method, array $parts, array $body): void {
    if (($parts[1] ?? null) === 'ensemble' && $method === 'GET') {
        echo json_encode(lecteursEnsemble($db), JSON_UNESCAPED_UNICODE);
        return;
    }
    if (($parts[1] ?? null) === 'ordre' && $method === 'PUT') {
        $ids = $body['ids'] ?? [];
        if (!is_array($ids)) { http_response_code(422); echo json_encode(['error' => 'Ordre invalide']); return; }
        $update = $db->prepare('UPDATE lecteurs SET ordre = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        debuterEcriture($db);
        try {
            foreach (array_values($ids) as $ordre => $id) {
                if (!is_numeric($id)) continue;
                $update->execute([$ordre + 1, (int)$id]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        echo json_encode(['ok' => true]);
        return;
    }

    $lecteurId = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : null;
    $section = $parts[2] ?? null;

    if (!$lecteurId) {
        if ($method === 'GET') {
            echo json_encode($db->query("SELECT l.*, COUNT(le.episode_id) AS nb_episodes, ROUND(AVG(le.note), 1) AS note_moyenne, MAX(le.envoye_le) AS dernier_envoi
                FROM lecteurs l LEFT JOIN lecteur_episodes le ON le.lecteur_id = l.id
                GROUP BY l.id ORDER BY l.ordre ASC, l.nom COLLATE NOCASE")->fetchAll());
            return;
        }
        if ($method === 'POST') {
            $nom = trim(texteCorps($body['nom'] ?? ''));
            if ($nom === '') { http_response_code(422); echo json_encode(['error' => 'Le nom est obligatoire']); return; }
            $priorite = lecteurPriorite($body);
            $ordre = (int)$db->query('SELECT COALESCE(MAX(ordre), 0) + 1 FROM lecteurs')->fetchColumn();
            $st = $db->prepare('INSERT INTO lecteurs (nom, email, telephone, est_prioritaire, priorite, ordre) VALUES (?, ?, ?, ?, ?, ?)');
            $st->execute([$nom, trim(texteCorps($body['email'] ?? '')) ?: null, trim(texteCorps($body['telephone'] ?? '')) ?: null, in_array($priorite, ['Très prioritaire', 'Prioritaire'], true) ? 1 : 0, $priorite, $ordre]);
            echo json_encode(['id' => $db->lastInsertId()]);
            return;
        }
    }

    if (!$lecteurId) { http_response_code(404); echo json_encode(['error' => 'Lecteur introuvable']); return; }

    if ($section === null) {
        if ($method === 'GET') {
            $lecteur = getLecteurDetail($db, $lecteurId);
            if (!$lecteur) { http_response_code(404); echo json_encode(['error' => 'Lecteur introuvable']); return; }
            echo json_encode($lecteur);
        } elseif ($method === 'PUT') {
            $priorite = lecteurPriorite($body);
            $st = $db->prepare('UPDATE lecteurs SET nom = ?, email = ?, telephone = ?, est_prioritaire = ?, priorite = ?, note_generale = ?, commentaire_general = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $st->execute([
                trim(texteCorps($body['nom'] ?? '')),
                trim(texteCorps($body['email'] ?? '')) ?: null,
                trim(texteCorps($body['telephone'] ?? '')) ?: null,
                in_array($priorite, ['Très prioritaire', 'Prioritaire'], true) ? 1 : 0,
                $priorite,
                ($body['note_generale'] ?? '') !== '' ? (float)$body['note_generale'] : null,
                $body['commentaire_general'] ?? null,
                $lecteurId,
            ]);
            echo json_encode(['ok' => true]);
        } elseif ($method === 'DELETE') {
            $db->prepare('DELETE FROM lecteurs WHERE id = ?')->execute([$lecteurId]);
            echo json_encode(['ok' => true]);
        }
        return;
    }

    if ($section === 'critiques') {
        $critiqueId = isset($parts[3]) && is_numeric($parts[3]) ? (int)$parts[3] : null;
        if ($method === 'POST') {
            $st = $db->prepare('INSERT INTO lecteur_critiques_generales (lecteur_id, critere, tonalite, commentaire) VALUES (?, ?, ?, ?)');
            $st->execute([$lecteurId, trim(texteCorps($body['critere'] ?? 'Général')) ?: 'Général', lecteurTonalite($body), trim(texteCorps($body['commentaire'] ?? '')) ?: null]);
            echo json_encode(['id' => $db->lastInsertId()]);
        } elseif ($method === 'DELETE' && $critiqueId) {
            $db->prepare('DELETE FROM lecteur_critiques_generales WHERE id = ? AND lecteur_id = ?')->execute([$critiqueId, $lecteurId]);
            echo json_encode(['ok' => true]);
        }
        return;
    }

    if ($section !== 'episodes') { http_response_code(404); echo json_encode(['error' => 'Section inconnue']); return; }
    $episodeId = isset($parts[3]) && is_numeric($parts[3]) ? (int)$parts[3] : null;
    $nested = $parts[4] ?? null;

    if ($nested === 'critiques' && $episodeId) {
        $critiqueId = isset($parts[5]) && is_numeric($parts[5]) ? (int)$parts[5] : null;
        if ($method === 'POST') {
            $st = $db->prepare('INSERT INTO lecteur_episode_critiques (lecteur_id, episode_id, critere, tonalite, commentaire) VALUES (?, ?, ?, ?, ?)');
            $st->execute([$lecteurId, $episodeId, trim(texteCorps($body['critere'] ?? 'Général')) ?: 'Général', lecteurTonalite($body), trim(texteCorps($body['commentaire'] ?? '')) ?: null]);
            echo json_encode(['id' => $db->lastInsertId()]);
        } elseif ($method === 'DELETE' && $critiqueId) {
            $db->prepare('DELETE FROM lecteur_episode_critiques WHERE id = ? AND lecteur_id = ? AND episode_id = ?')->execute([$critiqueId, $lecteurId, $episodeId]);
            echo json_encode(['ok' => true]);
        }
        return;
    }

    if ($method === 'POST' && !$episodeId) {
        $episodeId = (int)($body['episode_id'] ?? 0);
        if (!$episodeId) { http_response_code(422); echo json_encode(['error' => 'Épisode obligatoire']); return; }
        $txt = $db->prepare('SELECT texte_episode FROM episodes WHERE id = ?');
        $txt->execute([$episodeId]);
        $script = (string)$txt->fetchColumn();
        $st = $db->prepare('INSERT INTO lecteur_episodes (lecteur_id, episode_id, envoye_le, note, commentaire, empreinte) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(lecteur_id, episode_id) DO UPDATE SET envoye_le=excluded.envoye_le, note=excluded.note, commentaire=excluded.commentaire, empreinte=excluded.empreinte, updated_at=CURRENT_TIMESTAMP');
        $st->execute([$lecteurId, $episodeId, $body['envoye_le'] ?? aujourdhui(), ($body['note'] ?? '') !== '' ? (float)$body['note'] : null, trim(texteCorps($body['commentaire'] ?? '')) ?: null, trim($script) !== '' ? md5(trim(sansBeat($script))) : null]);
        echo json_encode(['ok' => true]);
    } elseif ($method === 'PUT' && $episodeId) {
        $st = $db->prepare('UPDATE lecteur_episodes SET envoye_le = ?, note = ?, commentaire = ?, updated_at = CURRENT_TIMESTAMP WHERE lecteur_id = ? AND episode_id = ?');
        $st->execute([$body['envoye_le'] ?? null, ($body['note'] ?? '') !== '' ? (float)$body['note'] : null, trim(texteCorps($body['commentaire'] ?? '')) ?: null, $lecteurId, $episodeId]);
        echo json_encode(['ok' => true]);
    } elseif ($method === 'DELETE' && $episodeId) {
        $db->prepare('DELETE FROM lecteur_episodes WHERE lecteur_id = ? AND episode_id = ?')->execute([$lecteurId, $episodeId]);
        echo json_encode(['ok' => true]);
    }
}
