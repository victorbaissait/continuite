<?php
// api/formats.php — Lire un manuscrit ou un script quel que soit son format
// Le texte rendu garde un paragraphe par bloc, séparés par une ligne vide ; un titre devient « # Titre » (« ## » pour le niveau 2)

const FORMATS_TAILLE_MAX = 40 * 1024 * 1024;

function extraireTexte(string $nom, string $octets): string {
    $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
    switch ($ext) {
        case 'docx': case 'docm': case 'dotx': return texteDocx($octets);
        case 'odt': case 'ott': return texteOdt($octets);
        case 'epub': return texteEpub($octets);
        case 'rtf': return texteRtf($octets);
        case 'htm': case 'html': case 'xhtml': return texteHtml(decoderTexte($octets));
        case 'zip': return texteScrivener($octets);
        // Le texte est déjà en UTF-8 : l'encodage annoncé dans la première ligne n'est plus le bon
        case 'fdx': return texteFdx(preg_replace('/^(\s*<\?xml[^>]*?)\s+encoding=(["\'])[^"\']*\2/i', '$1', decoderTexte($octets)) ?? '');
        case 'twee': case 'tw': case 'tw3': return texteTwee(decoderTexte($octets));
        case 'yarn': return texteYarn(decoderTexte($octets));
        case 'ink': return texteInk(decoderTexte($octets));
        case 'json': throw new RuntimeException('Un export JSON (Articy, Ink compilé) ne garde pas assez le texte : exporte en Twine (.twee), Yarn (.yarn) ou Ink (.ink).');
        case 'highland': return texteHighland($octets);
        case 'fadein': return texteFadeIn($octets);
        case 'celtx': return texteCeltx($octets);
        case 'montage': return texteMontage($octets);
        case 'wdz': throw new RuntimeException('WriterDuet garde son texte dans un format fermé : exporte le scénario en Final Draft (.fdx) ou en Fountain.');
        case 'scw': case 'mmsw': throw new RuntimeException('Ce format de Movie Magic n\'est pas lisible : exporte le scénario en Final Draft (.fdx) ou en RTF.');
        case 'pages': throw new RuntimeException('Pages garde son texte dans un format illisible : exporte-le en Word (Fichier → Exporter vers → Word).');
        case 'doc': throw new RuntimeException('L\'ancien format .doc n\'est pas lisible : enregistre le fichier en .docx.');
        case 'gdoc': throw new RuntimeException('Un raccourci Google Docs ne contient pas le texte : passe par Fichier → Télécharger → Microsoft Word.');
        case 'txt': case 'fountain': case 'spmd': case 'md': case 'markdown': case 'text':
            return ressembleATexte($octets) ? decoderTexte($octets) : texteSelonContenu($octets);
        default: return texteSelonContenu($octets);
    }
}

function decoderTexte(string $octets): string {
    return texteLisible($octets);
}

function ouvrirZip(string $octets): ZipArchive {
    // Word enferme un document protégé dans un autre genre de fichier
    if (str_starts_with($octets, "\xD0\xCF\x11\xE0")) throw new RuntimeException('Ce document est protégé par un mot de passe : enlève-le dans Word, puis réessaie.');
    $chemin = tempnam(sys_get_temp_dir(), 'lemenu');
    file_put_contents($chemin, $octets);
    register_shutdown_function(fn() => @unlink($chemin));
    $zip = new ZipArchive();
    if ($zip->open($chemin) !== true) throw new RuntimeException('Fichier abîmé ou qui n\'est pas une archive.');
    return $zip;
}

// Un fichier d'une archive. Une archive piégée tient en quelques Ko et se déplie en plusieurs Go : on s'arrête avant.
function lireDansZip(ZipArchive $zip, string|int $lequel) {
    static $total = 0;
    $infos = is_int($lequel) ? $zip->statIndex($lequel) : $zip->statName($lequel);
    if (!$infos) return false;
    $total += $infos['size'];
    if ($infos['size'] > 80 * 1048576 || $total > 200 * 1048576) throw new RuntimeException('Ce fichier est trop gros une fois déplié : il est abîmé ou piégé.');
    return $zip->getFromIndex($infos['index']);
}

function lireXml(string $xml): DOMDocument {
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) throw new RuntimeException('Contenu XML illisible.');
    return $doc;
}

// Les paragraphes finissent séparés par une ligne vide, sans espaces superflus
function assemblerParagraphes(array $paragraphes): string {
    $propres = [];
    foreach ($paragraphes as [$niveau, $texte]) {
        $texte = trim(preg_replace("/[ \t\x{00A0}]+/u", ' ', $texte));
        if ($texte === '') continue;
        $propres[] = ($niveau ? str_repeat('#', min(3, $niveau)) . ' ' : '') . $texte;
    }
    return implode("\n\n", $propres);
}

// ─── Word ───────────────────────────────────────────────────────────────────

function texteDocx(string $octets): string {
    $zip = ouvrirZip($octets);
    $xml = lireDansZip($zip, 'word/document.xml');
    if ($xml === false) throw new RuntimeException('Ce fichier Word ne contient pas de texte.');
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    // Un style compte comme titre par son nom (Heading 1, Titre 2…) ou par son niveau de plan
    $niveaux = [];
    $styles = lireDansZip($zip, 'word/styles.xml');
    if ($styles !== false) {
        $xp = new DOMXPath(lireXml($styles));
        $xp->registerNamespace('w', $w);
        foreach ($xp->query('//w:style[@w:type="paragraph"]') as $style) {
            $id = $style->getAttributeNS($w, 'styleId');
            $nomStyle = strtolower((string)$xp->evaluate('string(w:name/@w:val)', $style));
            $plan = $xp->evaluate('string(w:pPr/w:outlineLvl/@w:val)', $style);
            if (preg_match('/^(heading|titre|title)\s*(\d)?$/', $nomStyle, $m)) $niveaux[$id] = $m[1] === 'title' ? 1 : (int)($m[2] ?? 1);
            elseif ($plan !== '' && (int)$plan < 3) $niveaux[$id] = (int)$plan + 1;
        }
    }

    $xp = new DOMXPath(lireXml($xml));
    $xp->registerNamespace('w', $w);
    $xp->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');
    $lire = function (DOMNode $p) use ($xp, $w): string {
        $texte = '';
        // Une zone de texte est écrite deux fois (pour les vieux Word), un passage déplacé aussi : on n'en lit qu'un
        foreach ($xp->query('.//*[self::w:t or self::w:tab[not(parent::w:tabs)] or self::w:br or self::w:cr or self::w:noBreakHyphen or self::w:p][not(ancestor::mc:Fallback) and not(ancestor::w:moveFrom)]', $p) as $n) {
            // Le texte des notes de bas de page et des commentaires n'est pas dans le corps
            $texte .= match ($n->localName) { 'p' => $texte === '' ? '' : "\n", 't' => $n->textContent, 'tab' => "\t", 'br' => $n->getAttributeNS($w, 'type') === 'page' ? ' ' : "\n", 'cr' => "\n", default => '-' };
        }
        return $texte;
    };
    $paragraphes = [];
    // Les blocs du corps, y compris ceux rangés dans un contrôle de contenu (modèles, pages de titre) ; la table des matières reste dehors
    $aplatir = function (DOMNode $n) use (&$aplatir, $xp): array {
        $blocs = [];
        foreach ($n->childNodes as $c) {
            if (!$c instanceof DOMElement) continue;
            if (in_array($c->localName, ['p', 'tbl'], true)) $blocs[] = $c;
            elseif ($c->localName === 'sdt' && !str_contains((string)$xp->evaluate('string(w:sdtPr/w:docPartObj/w:docPartGallery/@w:val)', $c), 'Table of Contents')) foreach ($xp->query('w:sdtContent', $c) as $s) array_push($blocs, ...$aplatir($s));
            elseif (in_array($c->localName, ['customXml', 'ins', 'moveTo', 'smartTag'], true)) array_push($blocs, ...$aplatir($c));
        }
        return $blocs;
    };
    $corps = $xp->query('//w:body')->item(0);
    foreach ($corps ? $aplatir($corps) : [] as $bloc) {
        // Un script de pub en tableau : une colonne IMAGE, une colonne SON, une ligne par plan
        if ($bloc->localName === 'tbl') {
            $lignes = [];
            foreach ($xp->query('w:tr', $bloc) as $tr) $lignes[] = array_map(fn($tc) => trim(implode("\n", array_map($lire, iterator_to_array($xp->query('.//w:p[not(ancestor::w:txbxContent)]', $tc))))), iterator_to_array($xp->query('w:tc', $tr)));
            $entete = array_map(fn($c) => mb_strtolower($c, 'UTF-8'), $lignes[0] ?? []);
            $colImage = array_key_first(array_filter($entete, fn($c) => preg_match('/^(image|visuel|vid[ée]o)/u', $c)));
            $colSon = array_key_first(array_filter($entete, fn($c) => preg_match('/^(son|audio|texte|voix)/u', $c)));
            if ($colImage !== null && $colSon !== null) {
                foreach (array_slice($lignes, 1) as $l) {
                    $paragraphes[] = [0, 'IMAGE : ' . str_replace("\n", ' ', $l[$colImage] ?? '')];
                    foreach (array_filter(array_map('trim', explode("\n", $l[$colSon] ?? ''))) as $son) {
                        $paragraphes[] = [0, preg_match('/^[\p{Lu}][\p{Lu}\s\'’-]{1,24}\s*:/u', $son) || preg_match('/^(vo|son|sfx|musique|mention)\s*:/iu', $son) ? $son : "SON : $son"];
                    }
                }
                continue;
            }
            foreach ($xp->query('.//w:p[not(ancestor::w:txbxContent)]', $bloc) as $p) $paragraphes[] = [0, $lire($p)];
            continue;
        }
        if ($bloc->localName !== 'p') continue;
        $p = $bloc;
        $style = (string)$xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
        $plan = (string)$xp->evaluate('string(w:pPr/w:outlineLvl/@w:val)', $p);
        $niveau = $niveaux[$style] ?? (preg_match('/^(Heading|Titre)(\d)$/i', $style, $m) ? (int)$m[2] : ($plan !== '' && (int)$plan < 3 ? (int)$plan + 1 : 0));
        $paragraphes[] = [$niveau, $lire($p)];
    }
    return assemblerParagraphes($paragraphes);
}

// ─── LibreOffice ────────────────────────────────────────────────────────────

function texteOdt(string $octets): string {
    $xml = lireDansZip(ouvrirZip($octets), 'content.xml');
    if ($xml === false) throw new RuntimeException('Ce fichier LibreOffice ne contient pas de texte.');
    $doc = lireXml($xml);
    $t = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    $paragraphes = [];
    $enLigne = function (DOMNode $n) use (&$enLigne, $t): string {
        $s = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMText) { $s .= $c->data; continue; }
            // Les commentaires de LibreOffice et les notes de bas de page ne sont pas dans le corps
            if (!$c instanceof DOMElement || in_array($c->localName, ['note', 'annotation', 'annotation-end'], true)) continue;
            if ($c->namespaceURI !== $t) { $s .= ($s === '' ? '' : "\n") . $c->textContent; continue; }
            $s .= match ($c->localName) {
                's' => str_repeat(' ', min(100, max(1, (int)$c->getAttributeNS($t, 'c')))),
                'tab' => "\t", 'line-break' => "\n",
                'bookmark', 'bookmark-start', 'bookmark-end' => '',
                default => $enLigne($c),
            };
        }
        return $s;
    };
    $parcourir = function (DOMNode $n) use (&$parcourir, &$paragraphes, $enLigne, $t): void {
        foreach ($n->childNodes as $c) {
            if (!$c instanceof DOMElement) continue;
            if ($c->namespaceURI === $t && $c->localName === 'h') $paragraphes[] = [max(1, (int)$c->getAttributeNS($t, 'outline-level') ?: 1), $enLigne($c)];
            elseif ($c->namespaceURI === $t && $c->localName === 'p') $paragraphes[] = [0, $enLigne($c)];
            elseif (!in_array($c->localName, ['tracked-changes', 'sequence-decls', 'note'], true)) $parcourir($c);
        }
    };
    $corps = $doc->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:office:1.0', 'text')->item(0);
    if ($corps) $parcourir($corps);
    return assemblerParagraphes($paragraphes);
}

// ─── HTML et ePub ───────────────────────────────────────────────────────────

function paragraphesHtml(string $html): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_PARSEHUGE);
    $paragraphes = [];
    $blocs = ['p', 'div', 'li', 'ul', 'ol', 'dl', 'blockquote', 'pre', 'section', 'article', 'main', 'table', 'tbody', 'thead', 'tr', 'td', 'th', 'dd', 'dt', 'figure', 'figcaption', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    $ignores = ['script', 'style', 'nav', 'head', 'aside'];
    $aBloc = function (DOMElement $n) use (&$aBloc, $blocs): bool {
        foreach ($n->childNodes as $c) if ($c instanceof DOMElement && (in_array(strtolower($c->localName), $blocs, true) || $aBloc($c))) return true;
        return false;
    };
    // Le texte d'un passage sans bloc : un retour à la ligne du fichier n'en est pas un, seul <br> compte (sauf dans <pre>)
    $enLigne = function (DOMNode $n, bool $brut) use (&$enLigne, $ignores): string {
        if ($n instanceof DOMCharacterData) return $n instanceof DOMText ? ($brut ? $n->data : preg_replace('/\s*\n\s*/', ' ', $n->data)) : '';
        $tag = strtolower((string)$n->localName);
        if ($tag === 'br') return "\n";
        if (in_array($tag, $ignores, true)) return '';
        // Un appel de note ne se lit pas ; « 10e » ou « Mme » gardent leurs lettres
        if ($tag === 'sup') {
            $haut = trim($n->textContent);
            $devant = (string)$n->previousSibling?->textContent;
            if (in_array($haut, ['2', '3'], true) && preg_match('/(?<!\p{L})[cmkdh]?m$/u', $devant)) return $haut === '2' ? '²' : '³';
            if (!preg_match('/^\p{L}{1,4}$/u', $haut) || (mb_strlen($haut) === 1 && preg_match('/\p{Ll}{3}$/u', $devant))) return '';
        }
        $s = '';
        foreach ($n->childNodes as $c) $s .= $enLigne($c, $brut || $tag === 'pre');
        return $s;
    };
    $parcourir = function (DOMNode $n) use (&$parcourir, &$paragraphes, $blocs, $ignores, $aBloc, $enLigne): void {
        // Du texte posé à côté des paragraphes compte aussi : il forme son propre paragraphe
        $nu = '';
        foreach ($n->childNodes as $c) {
            $tag = $c instanceof DOMElement ? strtolower($c->localName) : '';
            if (in_array($tag, $ignores, true)) continue;
            $bloc = in_array($tag, $blocs, true);
            if (!$bloc && !($c instanceof DOMElement && $aBloc($c))) { $nu .= $enLigne($c, false); continue; }
            $paragraphes[] = [0, $nu];
            $nu = '';
            if (preg_match('/^h([1-6])$/', $tag, $m)) $paragraphes[] = [(int)$m[1], preg_replace('/\s+/u', ' ', $enLigne($c, false))];
            elseif ($tag === 'hr') $paragraphes[] = [0, '***'];
            elseif ($aBloc($c)) $parcourir($c);
            else $paragraphes[] = [0, $enLigne($c, false)];
        }
        $paragraphes[] = [0, $nu];
    };
    $corps = $doc->getElementsByTagName('body')->item(0) ?? $doc;
    $parcourir($corps);
    return $paragraphes;
}

function texteHtml(string $html): string {
    return assemblerParagraphes(paragraphesHtml($html));
}

function texteEpub(string $octets): string {
    $zip = ouvrirZip($octets);
    $conteneur = lireDansZip($zip, 'META-INF/container.xml');
    if ($conteneur === false) throw new RuntimeException('Ce fichier ePub n\'a pas de table des matières.');
    $opfChemin = (string)(new DOMXPath(lireXml($conteneur)))->evaluate('string(//*[local-name()="rootfile"]/@full-path)');
    $opf = lireDansZip($zip, $opfChemin);
    if ($opf === false) throw new RuntimeException('Ce fichier ePub est incomplet.');
    $xp = new DOMXPath(lireXml($opf));
    $dossier = str_contains($opfChemin, '/') ? dirname($opfChemin) . '/' : '';
    $fichiers = [];
    foreach ($xp->query('//*[local-name()="manifest"]/*[local-name()="item"]') as $item) {
        if (str_contains((string)$item->getAttribute('properties'), 'nav')) continue;
        $fichiers[$item->getAttribute('id')] = $dossier . rawurldecode($item->getAttribute('href'));
    }
    $parties = [];
    foreach ($xp->query('//*[local-name()="spine"]/*[local-name()="itemref"]') as $ref) {
        $chemin = $fichiers[$ref->getAttribute('idref')] ?? null;
        $html = $chemin ? lireDansZip($zip, $chemin) : false;
        if ($html === false) continue;
        $p = paragraphesHtml($html);
        if (!array_filter($p, fn($x) => trim($x[1]) !== '')) continue;
        $titre = preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m) ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) : '';
        $parties[] = ['p' => $p, 'titre' => $titre];
    }
    // Sans aucun titre dans le livre, chaque fichier du livre devient un chapitre
    $avecTitres = false;
    foreach ($parties as $partie) foreach ($partie['p'] as $x) if ($x[0]) $avecTitres = true;
    $paragraphes = [];
    foreach ($parties as $i => $partie) {
        if (!$avecTitres) $paragraphes[] = [1, $partie['titre'] ?: 'Chapitre ' . ($i + 1)];
        array_push($paragraphes, ...$partie['p']);
    }
    return assemblerParagraphes($paragraphes);
}

// ─── RTF ────────────────────────────────────────────────────────────────────

function texteRtf(string $rtf): string {
    $ignorees = ['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'header', 'headerl', 'headerr', 'headerf', 'footer', 'footerl', 'footerr', 'footerf', 'footnote', 'listtable', 'listoverridetable', 'rsidtbl', 'generator', 'xmlnstbl', 'themedata', 'colorschememapping', 'latentstyles', 'datastore', 'filetbl', 'revtbl', 'object', 'fldinst', 'annotation', 'atnid', 'atnauthor', 'bkmkstart', 'bkmkend'];
    $speciaux = ['emdash' => '—', 'endash' => '–', 'lquote' => '‘', 'rquote' => "'", 'ldblquote' => '“', 'rdblquote' => '”', 'bullet' => '•', 'tab' => "\t", 'line' => "\n"];
    $pile = [];
    $ignorer = false;
    $uc = 1;
    $sauter = 0;
    $paragraphes = [];
    $courant = '';
    $niveau = 0;
    $octets = '';
    $haut = 0;
    // Un fichier peut annoncer un autre alphabet : le cyrillique, le turc, ou celui des vieux Mac
    $page = preg_match('/\\\\ansicpg(\d+)/', substr($rtf, 0, 2000), $m) ? (int)$m[1] : (preg_match('/^\{\\\\rtf\d*\s*\\\\mac\b/', $rtf) ? 10000 : 1252);
    $vider = function () use (&$octets, &$courant, $page) {
        if ($octets === '') return;
        $courant .= $page === 10000 ? depuisMacRoman($octets) : mb_convert_encoding($octets, 'UTF-8', in_array($page, [1251, 1254], true) ? "Windows-$page" : 'Windows-1252');
        $octets = '';
    };
    $n = strlen($rtf);
    for ($i = 0; $i < $n; $i++) {
        $c = $rtf[$i];
        if ($c === '{') { $pile[] = [$ignorer, $uc]; $sauter = 0; continue; }
        if ($c === '}') { $sauter = 0; [$ignorer, $uc] = array_pop($pile) ?? [false, 1]; continue; }
        if ($c === "\r" || $c === "\n") continue;
        if ($c !== '\\') {
            if ($sauter > 0) { $sauter--; continue; }
            if (!$ignorer) $octets .= $c;
            continue;
        }
        $suivant = $rtf[$i + 1] ?? '';
        if ($suivant === "'") {
            $i += 3;
            if ($sauter > 0) { $sauter--; continue; }
            $hexa = substr($rtf, $i - 1, 2);
            if (!$ignorer && strlen($hexa) === 2 && ctype_xdigit($hexa)) $octets .= chr(hexdec($hexa));
            continue;
        }
        if ($suivant === '*') { $ignorer = true; $i++; continue; }
        if (!ctype_alpha($suivant)) {
            $i++;
            if ($ignorer) continue;
            $vider();
            $courant .= match ($suivant) { '~' => ' ', '_' => '-', '-' => '', "\n", "\r" => "\n", default => $suivant };
            continue;
        }
        preg_match('/\G([a-z]+)(-?\d+)? ?/i', $rtf, $m, 0, $i + 1);
        $i += strlen($m[0]);
        [$mot, $param] = [$m[1], isset($m[2]) ? (int)$m[2] : null];
        // Des octets bruts (une image) : une accolade dedans n'en est pas une
        if ($mot === 'bin') { $i += max(0, (int)$param); continue; }
        if (in_array($mot, $ignorees, true)) { $ignorer = true; continue; }
        // Un lien garde son texte ; une table des matières, non : elle répéterait chaque titre
        if ($mot === 'field' && preg_match('/^[^}]*\\\\fldinst[^}]*\bTOC\b/', substr($rtf, $i, 400))) { $ignorer = true; continue; }
        if ($ignorer) continue;
        if ($mot === 'uc') { $uc = $param ?? 1; continue; }
        if ($mot === 'u') {
            $vider();
            $sauter = $uc;
            $code = ($param ?? 0) < 0 ? $param + 65536 : (int)$param;
            // Un emoji s'écrit en deux moitiés qui n'ont de sens qu'ensemble
            if ($code >= 0xD800 && $code <= 0xDBFF) { $haut = $code; continue; }
            if ($code >= 0xDC00 && $code <= 0xDFFF) { $code = $haut ? 0x10000 + (($haut - 0xD800) << 10) + $code - 0xDC00 : 0; $haut = 0; }
            if ($code > 0) $courant .= mb_chr($code, 'UTF-8') ?: '';
            continue;
        }
        if (in_array($mot, ['par', 'sect', 'page', 'cell', 'row', 'nestcell'], true)) {
            $vider();
            $paragraphes[] = [$niveau, $courant];
            $courant = '';
            continue;
        }
        if ($mot === 'pard') { $niveau = 0; continue; }
        if ($mot === 'outlinelevel') { $niveau = min(3, ($param ?? 0) + 1); continue; }
        if (isset($speciaux[$mot])) { $vider(); $courant .= $speciaux[$mot]; }
    }
    $vider();
    $paragraphes[] = [$niveau, $courant];
    return assemblerParagraphes($paragraphes);
}

// ─── Scrivener (dossier .scriv compressé en .zip) ───────────────────────────

function texteScrivener(string $octets): string {
    $zip = ouvrirZip($octets);
    $scrivx = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $nom = $zip->getNameIndex($i);
        if (str_ends_with(strtolower($nom), '.scrivx') && !str_contains($nom, '__MACOSX')) { $scrivx = $nom; break; }
    }
    if ($scrivx === null) throw new RuntimeException('Cette archive ne contient pas de projet Scrivener (.scrivx).');
    $racine = str_contains($scrivx, '/') ? dirname($scrivx) . '/' : '';
    $xp = new DOMXPath(lireXml(lireDansZip($zip, $scrivx)));
    $brouillon = $xp->query('//BinderItem[@Type="DraftFolder"]')->item(0);
    if (!$brouillon) throw new RuntimeException('Le projet Scrivener n\'a pas de dossier Manuscrit.');

    $contenu = function (DOMElement $item) use ($zip, $racine): string {
        foreach ([$racine . 'Files/Data/' . $item->getAttribute('UUID') . '/content.rtf', $racine . 'Files/Docs/' . $item->getAttribute('ID') . '.rtf'] as $chemin) {
            $rtf = lireDansZip($zip, $chemin);
            if ($rtf !== false) return texteRtf($rtf);
        }
        return '';
    };
    // Le modèle Roman de Scrivener : Manuscrit > chapitres (dossiers) > scènes (textes)
    // Un dossier qui contient des dossiers, ou des textes titrés « Chapitre … », est un livre
    $chapitreTitre = fn(string $t) => (bool)preg_match('/^(chapitre|chap\.|prologue|épilogue|epilogue)\b/iu', $t);
    $morceaux = [];
    $parcourir = function (DOMElement $parent, int $profondeur, bool $dansLivre) use (&$parcourir, &$morceaux, $xp, $contenu, $chapitreTitre): void {
        $precedentTexte = false;
        foreach ($xp->query('Children/BinderItem', $parent) as $item) {
            $titre = trim((string)$xp->evaluate('string(Title)', $item)) ?: 'Sans titre';
            $enfants = iterator_to_array($xp->query('Children/BinderItem', $item));
            $dossier = $item->getAttribute('Type') === 'Folder' || $enfants;
            if ($dossier) {
                $livre = !$dansLivre && array_filter($enfants, fn($e) => $e->getAttribute('Type') === 'Folder' || $chapitreTitre(trim((string)$xp->evaluate('string(Title)', $e))));
                $morceaux[] = ($livre || !$dansLivre ? '# ' : '## ') . $titre;
                $texte = $contenu($item);
                if (trim($texte) !== '') $morceaux[] = $texte;
                $parcourir($item, $profondeur + 1, $dansLivre || (bool)$livre);
                $precedentTexte = false;
                continue;
            }
            $texte = $contenu($item);
            if ($profondeur === 1 || $chapitreTitre($titre)) $morceaux[] = ($dansLivre ? '## ' : '# ') . $titre;
            elseif ($precedentTexte) $morceaux[] = '***';
            if (trim($texte) !== '') $morceaux[] = $texte;
            $precedentTexte = !($profondeur === 1 || $chapitreTitre($titre));
        }
    };
    $parcourir($brouillon, 1, false);
    return implode("\n\n", $morceaux);
}

// ─── Jeux : Twine, Yarn, Ink → un lieu par passage ──────────────────────────
// Chaque passage devient « # Nom », ses liens des sorties, ses options des choix de dialogue

function texteTwee(string $t): string {
    $sortie = [];
    foreach (preg_split('/^::\s*/mu', $t) as $passage) {
        if (trim($passage) === '') continue;
        [$tete, $corps] = array_pad(explode("\n", $passage, 2), 2, '');
        $nom = trim(preg_replace('/\s*[\[{].*$/u', '', $tete));
        if ($nom === '' || in_array($nom, ['StoryTitle', 'StoryData', 'StoryInit', 'UserScript', 'UserStylesheet'], true)) continue;
        $lignes = ["# $nom", "LIEU : $nom"];
        $corps = preg_replace_callback('/\[\[([^\]]+)\]\]/u', function ($m) use (&$lignes) {
            $l = $m[1];
            if (str_contains($l, '->')) [$label, $cible] = array_map('trim', explode('->', $l, 2));
            elseif (str_contains($l, '<-')) [$cible, $label] = array_map('trim', explode('<-', $l, 2));
            elseif (str_contains($l, '|')) [$label, $cible] = array_map('trim', explode('|', $l, 2));
            else $label = $cible = trim($l);
            $lignes[] = ">> $label";
            $lignes[] = "SORTIE : $cible";
            return $label;
        }, $corps);
        array_splice($lignes, 2, 0, [trim(preg_replace('/<<[^>]*>>|\(\w+:[^)]*\)/u', '', $corps))]);
        $sortie[] = implode("\n", array_filter($lignes, fn($x) => $x !== ''));
    }
    if (!$sortie) throw new RuntimeException('Aucun passage Twine (« :: Nom ») dans ce fichier.');
    return implode("\n\n", $sortie);
}

function texteYarn(string $t): string {
    $sortie = [];
    foreach (preg_split('/^===\s*$/mu', $t) as $noeud) {
        if (!preg_match('/^title:\s*(.+)$/mu', $noeud, $m)) continue;
        $nom = trim($m[1]);
        $corps = explode("\n---", $noeud, 2)[1] ?? '';
        $lignes = ["# $nom", "LIEU : $nom"];
        foreach (explode("\n", $corps) as $l) {
            $retrait = str_repeat(' ', strlen($l) - strlen(ltrim($l)));
            $l = trim($l);
            if ($l === '') continue;
            if (preg_match('/<<\s*jump\s+([^>]+)>>/u', $l, $j) || preg_match('/^\[\[(?:[^|\]]*\|)?([^\]]+)\]\]$/u', $l, $j)) { $lignes[] = $retrait . 'SORTIE : ' . trim($j[1]); continue; }
            if (preg_match('/^->\s*(.+)$/u', $l, $o)) { $lignes[] = $retrait . '>> ' . trim(preg_replace('/<<[^>]*>>/u', '', $o[1])); continue; }
            if (str_starts_with($l, '<<')) continue;
            if (preg_match('/^([^:]{1,30}):\s*(.+)$/u', $l, $d)) { $lignes[] = $retrait . mb_strtoupper(trim($d[1]), 'UTF-8') . ' : ' . $d[2]; continue; }
            $lignes[] = $retrait . $l;
        }
        $sortie[] = implode("\n", $lignes);
    }
    if (!$sortie) throw new RuntimeException('Aucun nœud Yarn (« title: … ») dans ce fichier.');
    return implode("\n\n", $sortie);
}

function texteInk(string $t): string {
    $sortie = [];
    $courant = null;
    $fermer = function () use (&$courant, &$sortie) { if ($courant) $sortie[] = implode("\n", $courant); };
    foreach (explode("\n", str_replace("\r", '', $t)) as $l) {
        $l = rtrim($l);
        if (preg_match('/^\s*={2,}\s*(\w[\w ]*)\s*=*\s*$/u', $l, $m)) { $fermer(); $nom = trim($m[1]); $courant = ["# $nom", "LIEU : $nom"]; continue; }
        if ($courant === null) $courant = ['# Début', 'LIEU : Début'];
        $t2 = trim($l);
        if ($t2 === '' || str_starts_with($t2, '//') || str_starts_with($t2, 'VAR ') || str_starts_with($t2, '~')) continue;
        if (preg_match('/^([*+]+)\s*(?:\[([^\]]*)\])?\s*([^-]*?)\s*(?:->\s*(\w+))?$/u', $t2, $c)) {
            $retrait = str_repeat('  ', strlen($c[1]) - 1);
            $courant[] = $retrait . '>> ' . trim(($c[2] ?? '') . ' ' . ($c[3] ?? ''));
            if (!empty($c[4]) && $c[4] !== 'END' && $c[4] !== 'DONE') $courant[] = "$retrait  SORTIE : " . $c[4];
            continue;
        }
        if (preg_match('/^->\s*(\w+)/u', $t2, $d)) { if (!in_array($d[1], ['END', 'DONE'], true)) $courant[] = 'SORTIE : ' . $d[1]; continue; }
        $courant[] = $t2;
    }
    $fermer();
    return implode("\n\n", $sortie);
}
