'use strict';
/**
 * Les calculs, sur des textes écrits exprès, sans Electron :  npm run test:calculs
 * En-têtes de scènes, noms, présences, premières apparitions, fusions, secrets, théâtre, pub, jeu, dates et notes
 * partagées entre deux fenêtres : chaque réponse attendue se compte à la main.
 * Texte mis de côté et réglages de Beat : ni comptés, ni imprimés, ni changés. L'écran et le serveur lisent un script pareil.
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const zlib = require('node:zlib');
const { execFileSync } = require('node:child_process');
const { PhpServer, findPhp, devBundledPhp, phpRuntimeArgs } = require('./php-server');

const echecs = [];
const verifier = (nom, ok, detail) => { console.log(`${ok ? 'OK' : 'KO'} ${nom}${ok || detail === undefined ? '' : ` — ${JSON.stringify(detail).slice(0, 500)}`}`); if (!ok) echecs.push(nom); };
const egal = (nom, recu, attendu) => verifier(nom, JSON.stringify(recu) === JSON.stringify(attendu), { recu, attendu });

// ─── Les petites fonctions de l'écran, prises dans assets/js/api.js ───
function fonctionsEcran() {
  const source = fs.readFileSync(path.resolve(__dirname, '../assets/js/api.js'), 'utf8');
  const noms = ['accorder', 'dateLocale', 'ageLe', 'nomsCourts', 'reunirNotes', 'reunirValeurs', 'nomSeul', 'repliqueEnLigne', 'sansAccent', 'motifCherche'];
  const corps = noms.map(n => {
    const i = source.indexOf(`function ${n}(`);
    if (i < 0) throw new Error(`fonction introuvable : ${n}`);
    return source.slice(i, source.indexOf('\n}', i) + 2);
  });
  const contexte = {};
  vm.createContext(contexte);
  const motif = ['NOM_CAPITALES', 'typoSimple', 'LIBELLES', 'PAS_UN_NOM'].map(n => source.match(new RegExp(`^const ${n} = .*$`, 'm'))[0]).join('\n');
  vm.runInContext(`${motif}\n${corps.join('\n')}\nglobalThis.f = { ${noms.join(', ')} };`, contexte);
  return contexte.f;
}

function ecran() {
  const { accorder, dateLocale, ageLe, nomsCourts, reunirNotes, nomSeul, repliqueEnLigne, sansAccent, motifCherche } = fonctionsEcran();
  egal('qui parle, dans le brouillon', ['PAUL (OFF)', 'LÉA ^', '@McDonald', 'M. DUPONT', 'Paul entre.'].map(nomSeul), ['PAUL', 'LÉA', 'McDonald', 'M. DUPONT', null]);
  egal('… et sur la même ligne que sa réplique', ['PAUL : Un.', 'PAUL (off) : Deux : trois.', 'Je précise : rien.', 'FONDU : noir'].map(repliqueEnLigne), [['PAUL', 'Un.'], ['PAUL', 'Deux : trois.'], null, null]);
  egal('accord : 0 et 1 au singulier, le reste au pluriel, l\'adjectif suit', [accorder(0, 'mots'), accorder('1', 'lignes changées'), accorder('1\u202f200', 'mots'), accorder('1,5', 'pages'), accorder(2, 'jours')], ['0 mot', '1 ligne changée', '1\u202f200 mots', '1,5 page', '2 jours']);
  const trouve = (cherche, texte, par = '') => (texte.match(new RegExp(motifCherche(cherche, par), 'gu')) || []).length;
  egal('chercher dans le brouillon : les deux apostrophes et l\'espace insécable comptent pareil', [trouve("l'eau", "l'eau l’eau"), trouve('l’eau', "l'eau l’eau"), trouve('Quoi ?', 'Quoi ? Quoi\u202f? Quoi\u00a0?'), trouve("l'eau (froide)", 'l’eau (froide)')], [2, 2, 3, 1]);
  egal('… sauf quand c\'est justement ce signe qu\'on corrige', [trouve("l'eau", "l'eau l’eau", 'l’eau'), trouve("'", "l'eau l’eau", '’'), trouve(' ', 'a b\u00a0c', '-')], [1, 1, 1]);
  egal('sans accent, sans casse, sans apostrophe courbe ni insécable', sansAccent('L’Œuvre\u00a0: ÉTÉ\u202f!'), "l'oeuvre : ete !");
  const d = dateLocale('2001-03-01');
  egal('un jour du calendrier reste ce jour, quel que soit le fuseau', [d.getFullYear(), d.getMonth(), d.getDate()], [2001, 2, 1]);
  verifier('une heure de la base est en temps universel', dateLocale('2026-01-02 03:04:05').getTime() === Date.UTC(2026, 0, 2, 3, 4, 5));
  egal('âge : la veille et le jour de l\'anniversaire, avant la naissance', [ageLe('2000-05-10', '2020-05-09'), ageLe('2000-05-10', '2020-05-10')], [19, 20]);
  const courts = nomsCourts([{ id: 1, prenom: 'Paul', nom: 'Morel' }, { id: 2, prenom: 'paul', nom: 'Roux' }, { id: 3, prenom: 'Marie', nom: 'Morel' }]);
  egal('deux prénoms identiques : le nom de famille les distingue', [...courts.values()], ['Paul Morel', 'paul Roux', 'Marie']);
  const liste = (...x) => JSON.stringify(x);
  const reuni = reunirNotes(liste({ t: 'un' }), liste({ t: 'un' }, { t: 'deux' }), liste({ t: 'un' }, { t: 'trois' }));
  egal('deux fenêtres ajoutent chacune une ligne : les deux restent', JSON.parse(reuni).map(x => x.t).sort(), ['deux', 'trois', 'un']);
  egal('l\'une retire une ligne, l\'autre en ajoute une', JSON.parse(reunirNotes(liste({ t: 'un' }, { t: 'deux' }), liste({ t: 'deux' }), liste({ t: 'un' }, { t: 'deux' }, { t: 'trois' }))).map(x => x.t), ['deux', 'trois']);
  egal('deux réglages différents du même objet', JSON.parse(reunirNotes('{"a":1,"b":1}', '{"a":2,"b":1}', '{"a":1,"b":3}')), { a: 2, b: 3 });
}

// Les réglages que l'app Beat range à la fin du fichier ; elle y récrit la place du curseur à chaque enregistrement
const reglagesBeat = curseur => `/* If you're seeing this, you can remove the following stuff - BEAT:{"Caret Position":${curseur},"Notes":[{"text":"Parapluie : \\"bleu\\" ; salon [[ x"}],"CharacterData":{"PAUL":{"age":"34","bio":"j'ai 34 ans..."}}} END_BEAT */`;

// Un script qui a tous les signes de Fountain, et ce qui doit s'en imprimer
const FOUNTAIN = '# Acte un\n\n= Paul arrive et tout change.\n\nINT. SALON - JOUR #12A#\n\n@McDonald\nBonjour.\n\nLÉA ^\nSalut.\n\n===\n\n!NOIR COMPLET\n\n> FIN DU PREMIER ACTE <\n\n> Cut to:\n\nEXT. RUE - NUIT\n\nIl marche.\nCOUPE SUR :\n';
const FOUNTAIN_IMPRIME = ['scene:INT. SALON - JOUR', 'perso:McDonald', 'dialogue:Bonjour.', 'perso:LÉA', 'dialogue:Salut.', 'action:NOIR COMPLET', 'action:FIN DU PREMIER ACTE', 'transition:Cut to:', 'scene:EXT. RUE - NUIT', 'action:Il marche.', 'transition:COUPE SUR :'];

// Tous les textes d'un .docx ou d'un .epub
function texteDuZip(b) {
  let texte = '';
  for (let i = 0; i < b.length - 4 && b.readUInt32LE(i) === 0x04034b50;) {
    const debut = i + 30 + b.readUInt16LE(i + 26) + b.readUInt16LE(i + 28);
    const fin = debut + b.readUInt32LE(i + 18);
    texte += (b.readUInt16LE(i + 8) === 8 ? zlib.inflateRawSync(b.subarray(debut, fin)) : b.subarray(debut, fin)).toString('utf8');
    i = fin;
  }
  return texte;
}

// L'éditeur sans sa page : les règles d'api.js et les méthodes d'ecriture.js qui lisent un texte
function editeur(type, personnages = []) {
  const lire = nom => fs.readFileSync(path.resolve(__dirname, '../assets/js', nom), 'utf8');
  const morceau = (t, debut, fin, compris = false) => { const i = t.indexOf(debut); return t.slice(i, t.indexOf(fin, i) + (compris ? fin.length : 0)); };
  const regles = lire('api.js'), ecriture = lire('ecriture.js');
  const contexte = { Roman: { type, actif: type === 'roman', [type]: true }, window: {}, document: { addEventListener() {} }, navigator: {}, location: { search: '' }, localStorage: { getItem: () => null, setItem() {} } };
  vm.createContext(contexte);
  const methodes = ['_nomsFiches() {', 'classerLignes(texte) {', 'lignesImprimees(texte) {', '_repliqueEnTete(', 'attribuer(lignes'].map(m => morceau(ecriture, `\n  ${m}`, '\n  },', true));
  vm.runInContext(`${morceau(regles, 'const NOM_', "// Échappe une valeur avant de l'insérer")}\n${morceau(regles, 'function sansAccent(', '\n}', true)}\n${morceau(ecriture, 'const OUVRE_UNITE', 'const BROUILLON_AIDE')}
    ${morceau(regles, 'const textePropre', ".normalize('NFC');", true)}
    globalThis.f = { sansCote, lignesHorsCote, sansBeat, repliqueEnLigne, textePropre, editeur: { ${methodes.join('')} } };`, contexte);
  contexte.f.editeur.personnages = personnages;
  return contexte.f;
}

// Un PDF n'a pas de paragraphes, seulement des mots posés sur des pages : des textes mis en page de sept façons, puis relus
function lecturePdf() {
  const source = nom => fs.readFileSync(path.resolve(__dirname, '../assets/js', nom), 'utf8');
  const morceau = (t, debut, fin) => { const i = t.indexOf(debut); if (i < 0) throw new Error(`introuvable : ${debut}`); return t.slice(i, t.indexOf(fin, i)); };
  const lecteur = type => {
    const contexte = { Roman: { type, bd: type === 'bd', genre: ['theatre', 'pub', 'jeu'].includes(type) }, window: {}, document: { addEventListener() {} }, navigator: {}, location: { search: '' }, localStorage: { getItem: () => null, setItem() {} } };
    vm.createContext(contexte);
    vm.runInContext(`${morceau(source('api.js'), 'const NOM_', "// Échappe une valeur avant de l'insérer")}\n${morceau(source('ecriture.js'), 'const OUVRE_UNITE', '// Le titre de la liste')}
      Object.assign(Roman, { ${morceau(source('roman.js'), '\n  _titre(ligne) {', '\n  },')}\n  } });
      globalThis.Projets = { ${morceau(source('projets.js'), '\n  _pdfEnTexte(pages) {', '\n  async choisirFichiers(')} };`, contexte);
    return pages => contexte.Projets._pdfEnTexte(JSON.parse(JSON.stringify(pages)));
  };

  // La mise en page : chaque genre de bloc a sa colonne ; un mot est un élément, avec sa place
  const large = (t, h) => [...t].reduce((n, c) => n + (/[iljtfr.,;:!'’ I-]/.test(c) ? 0.31 : /[mwMW—…]/.test(c) ? 0.86 : 0.52), 0) * h;
  const poser = (blocs, { haut = 520, bas = 60, h = 11, pas = 14, page = 595, miroir = 0, bords = () => [], justifie, couper, genres }) => {
    const pages = [];
    let y = 0;
    const mot = (t, x, y, taille = h) => pages[pages.length - 1].mots.push({ t, x, y, l: large(t, taille), h: taille });
    const nouvelle = () => { pages.push({ haut: page, mots: [] }); bords(pages.length).forEach(([t, x, yy]) => mot(t, x, yy, 9)); y = haut; };
    nouvelle();
    for (const [genre, texte] of blocs) {
      const { g = 60, d = 360, retrait = 0, avant = 0, apres = 0, centre, ligne = pas, enPage } = genres[genre];
      if (enPage && pages[pages.length - 1].mots.length > bords(pages.length).length) nouvelle();
      const lignes = [[]];
      const reste = texte.split(' ');
      const place = () => d - g - (lignes.length === 1 ? retrait : 0);
      while (reste.length) {
        const ici = lignes[lignes.length - 1], m = reste.shift();
        if (!ici.length || large([...ici, m].join(' '), h) <= place()) { ici.push(m); continue; }
        // Le mot ne tient pas : il passe dessous, ou se coupe
        const coupe = couper && /^[a-zà-ÿ]{8,}$/.test(m) && [6, 5, 4, 3].find(n => large([...ici, `${m.slice(0, n)}-`].join(' '), h) <= place());
        if (coupe) { ici.push(`${m.slice(0, coupe)}-`); reste.unshift(m.slice(coupe)); } else reste.unshift(m);
        lignes.push([]);
      }
      y -= avant;
      lignes.forEach((mots, i) => {
        if (y < bas) nouvelle();
        const debut = g + (i ? 0 : retrait) + (miroir && pages.length % 2 ? miroir : 0);
        const libre = d - g - (i ? 0 : retrait) - mots.reduce((n, m) => n + large(m, h), 0);
        const blanc = justifie && i < lignes.length - 1 && mots.length > 1 ? libre / (mots.length - 1) : large(' ', h);
        let x = centre ? (g + d - large(mots.join(' '), h)) / 2 : debut;
        mots.forEach(m => { mot(m, x, y); x += large(m, h) + blanc; });
        y -= ligne;
      });
      y -= apres;
    }
    return pages;
  };

  const n = tirage(77), un = l => l[n(l.length)];
  const MOTS = 'le la un une maison rivière lumière cependant toujours entrepôt jardin silence marcher regarder Paul Saint-Denis peut-être après-midi avec sans derrière mur fenêtre ouverte porte lentement couleur chaleur ensemble demain petite route impossible véritablement où déjà encore'.split(' ');
  const phrase = (a = 4, b = 20) => { const p = Array.from({ length: a + n(b) }, () => un(MOTS)).join(' '); return p[0].toUpperCase() + p.slice(1) + un(['.', '.', ' !', ' ?', '…']); };
  const para = () => Array.from({ length: 1 + n(5) }, () => phrase()).join(' ');
  const tableau = (nb, f) => Array.from({ length: nb }, (_, i) => f(i + 1)).flat();
  const roman = ouvre => tableau(4, k => [['titre', ouvre(k)], ...tableau(9 + n(9), () => [['p', n(3) ? para() : `— ${phrase(1, 12)}`]])]);
  const replique = nom => [['nom', nom], ...(n(4) ? [] : [['par', `(${phrase(1, 3).toLowerCase()})`]]), ['rep', Array.from({ length: 1 + n(4) }, () => phrase()).join(' ')]];
  const scenario = () => tableau(8, k => [['scene', `INT. LIEU ${'ABCDEFGH'[k - 1]} - JOUR`], ['action', para()], ...tableau(2 + n(6), () => (n(4) ? replique(un(['PAUL', 'MARIE', 'M. DUPONT'])) : [['action', para()]]))]);
  const FORMATS = {
    'un livre : marges en miroir, titres courants, chapitres numérotés seuls, mots coupés': ['roman', () => roman(k => String(k)), { justifie: true, couper: true, miroir: 14, bords: p => [[p % 2 ? 'LA FUITE' : 'VICTOR MOREL', p % 2 ? 300 : 60, 555], [String(p + 6), 200, 25]], genres: { titre: { avant: 50, apres: 40, g: 200, enPage: true }, p: { retrait: 15 } } }],
    'un manuscrit : une ligne vide entre deux paragraphes, numéro haut placé': ['roman', () => roman(k => `Chapitre ${k}`), { page: 842, haut: 770, bas: 120, pas: 18, bords: p => [[`Page ${p}`, 200, 82]], genres: { titre: { avant: 20, apres: 20 }, p: { apres: 18 } } }],
    'un scénario': ['serie', scenario, { page: 792, haut: 720, bas: 72, h: 12, pas: 12, bords: p => [[`LA FUITE - version du 12/03 ${p}.`, 380, 756]], genres: { scene: { g: 108, d: 540, apres: 12 }, action: { g: 108, d: 540, apres: 12 }, nom: { g: 266, d: 540 }, par: { g: 223, d: 400 }, rep: { g: 180, d: 432, apres: 12 } } }],
    'une sitcom, ses répliques à double interligne': ['serie', scenario, { page: 792, haut: 720, bas: 72, h: 12, pas: 12, bords: p => [[`${p}.`, 500, 756]], genres: { scene: { g: 108, d: 540, apres: 12, enPage: true }, action: { g: 108, d: 540, apres: 12 }, nom: { g: 266, d: 540, ligne: 24 }, par: { g: 223, d: 400, ligne: 24 }, rep: { g: 180, d: 432, ligne: 24, apres: 12 } } }],
    'une pièce au retrait suspendu': ['theatre', () => tableau(5, k => [['titre', `SCÈNE ${k}`], ...tableau(8 + n(8), () => [['p', n(5) ? `${un(['PAUL', 'MARIE', 'LE GARDE'])}. — ${para()}` : `(${phrase()})`]])]), { bords: p => [['La fuite — comédie', 150, 565], [`${p}/12`, 200, 25]], genres: { titre: { avant: 14, apres: 14 }, p: { g: 78, retrait: -18, apres: 7 } } }],
    'une pièce, les noms au milieu, parfois seuls au bas de la page': ['theatre', () => tableau(4, k => [['titre', `SCÈNE ${k}`], ...tableau(8 + n(8), () => [['nom', un(['PAUL', 'MARIE', 'LE GARDE'])], ['rep', para()]])]), { bords: p => [[String(p), 200, 25]], genres: { titre: { avant: 14, apres: 14 }, nom: { centre: true }, rep: { apres: 14 } } }],
    'une BD, chaque planche en haut de sa page': ['bd', () => tableau(6, k => [['titre', `PLANCHE ${k}`], ...tableau(3 + n(4), j => [['p', `CASE ${j}`], ['p', para()], ['p', `${un(['PAUL', 'MARIE'])} : ${phrase()}`]])]), { haut: 560, bas: 40, bords: p => [[`${p}`, 200, 15]], genres: { titre: { apres: 10, enPage: true }, p: { apres: 10 } } }],
  };
  for (const [nom, [type, blocs, format]] of Object.entries(FORMATS)) {
    const lire = lecteur(type);
    let perdu = null, bons = 0, tous = 0;
    for (let i = 0; i < 12 && !perdu; i++) {
      const venu = blocs();
      // Un nom, « (bas) » et leur réplique font un seul paragraphe
      const attendu = venu.reduce((r, [genre, t], j) => { if (j && ['nom', 'par'].includes(venu[j - 1][0])) r[r.length - 1] += `\n${t}`; else r.push(t); return r; }, []);
      const lu = lire(poser(venu, format));
      const mots = t => t.replace(/\s+/g, ' ').trim();
      if (mots(lu) !== mots(attendu.join(' '))) { const [a, b] = [mots(lu).split(' '), mots(attendu.join(' ')).split(' ')]; const k = b.findIndex((m, q) => m !== a[q]); perdu = { lu: a.slice(Math.max(0, k - 4), k + 6).join(' '), attendu: b.slice(Math.max(0, k - 4), k + 6).join(' ') }; }
      const reste = lu.split(/\n\n+/);
      attendu.forEach(p => { tous++; const k = reste.indexOf(p); if (k >= 0) { bons++; reste.splice(k, 1); } });
    }
    verifier(`PDF, ${nom} : pas un mot perdu, ni un numéro de page pris pour du texte`, !perdu, perdu);
    verifier(`… et ${tous} paragraphes rendus entiers`, bons >= tous * 0.97, { bons, tous });
  }

  // Les cas qui se comptent à la main : la lettrine, le faux gras, l'étoile de révision, le numéro de scène à droite, la réplique et la scène coupées par la page, une chanson
  const l = (y, ...mots) => mots.map(([t, x, h = 12, large = t.length * 7.2]) => ({ t, x, y, l: large, h }));
  const plein = 'Une ligne assez longue pour aller jusqu’au bord,';
  const texte = (y, nb, x = 108) => tableau(nb, k => l(y - 12 * (k - 1), [k === nb ? 'puis la dernière.' : plein, x]));
  const page = (...m) => ({ haut: 792, mots: m.flat() });
  const serie = lecteur('serie');
  egal('PDF : numéro de scène répété à droite, faux gras et étoile de révision', serie([page(l(700, ['12', 72], ['INT. SALON - JOUR', 108], ['INT. SALON - JOUR', 108.4], ['12', 520]), texte(676, 4), l(610, ['Paul sort.', 108], ['*', 560]))]),
    `12 INT. SALON - JOUR\n\n${plein} ${plein} ${plein} puis la dernière.\n\nPaul sort.`);
  egal('PDF : une réplique et une scène coupées par la page', serie([page(texte(712, 4), l(652, ['PAUL', 266]), l(640, ['Je commence ici, et', 180]), l(628, ['(MORE)', 266]), l(604, ['(CONTINUED)', 460])), page(l(756, ['2.', 520]), l(712, ['CONTINUED:', 108]), l(688, ["PAUL (CONT'D)", 266]), l(676, ['je finis là.', 180]), l(652, ['Il sort.', 108]))]),
    `${plein} ${plein} ${plein} puis la dernière.\n\nPAUL\nJe commence ici, et je finis là.\n\nIl sort.`);
  egal('PDF : une chanson garde ses vers', serie([page(texte(712, 5), l(640, ['PAUL', 266]), ...['À la claire rivière,', 'Marchant tout doucement,', 'J’ai trouvé la lumière', 'Si belle au firmament.'].map((v, i) => l(628 - 12 * i, [v, 180])), texte(568, 5))]).split('\n\n')[1],
    'PAUL\nÀ la claire rivière,\nMarchant tout doucement,\nJ’ai trouvé la lumière\nSi belle au firmament.');
  egal('PDF : la lettrine rejoint son mot', lecteur('roman')([page(l(676, ['I', 108, 40, 14]), l(700, ['l était une fois une maison au bord de la', 126]), l(688, ['rivière, avec un jardin qui descendait', 126]), l(676, ['jusqu’à l’eau et une barque', 126]), texte(664, 3), texte(616, 5))]).split('\n')[0].slice(0, 90),
    'Il était une fois une maison au bord de la rivière, avec un jardin qui descendait jusqu’à l’eau et une barque'.slice(0, 90));
}

// Ce que le serveur lit dans des textes ($t dans « code ») ; quatre personnes ont une fiche, dont une au nom d'indication de scène
function lecture(php, type, textes, code) {
  const debut = `define('PROJET_TYPE', $argv[2]); define('PROJET_ROMAN', PROJET_TYPE === 'roman');
    require $argv[1] . '/db.php';
    foreach (glob($argv[1] . '/*.php') as $f) if (!in_array(basename($f), ['index.php', 'db.php'], true)) require_once $f;
    $d = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $d->exec("CREATE TABLE personnages (prenom, nom, nom_affichage, sexe); CREATE TABLE lieux (nom); CREATE TABLE noms_regles (nom_normalise, regle, personnage_id);
      INSERT INTO personnages VALUES ('Paul', '', '', ''), ('Léa', '', 'L', ''), ('Jo', '', '', ''), ('Silence', '', '', '')");
    contexteNoms($d);`;
  return JSON.parse(execFileSync(php, [...phpRuntimeArgs(php), '-r', `${debut} echo json_encode(array_map(fn($t) => ${code}, json_decode(stream_get_contents(STDIN), true)), JSON_UNESCAPED_UNICODE);`, path.resolve(__dirname, '../api'), type], { input: JSON.stringify(textes), maxBuffer: 1e9 }));
}
const FICHES = [{ prenom: 'Paul' }, { prenom: 'Léa', nom_affichage: 'L' }, { prenom: 'Jo' }, { prenom: 'Silence' }];

const tirage = graine => { let x = graine; return n => { x = (x * 48271) % 2147483647; return x % n; }; };

// Des scripts tirés au sort (toujours les mêmes), lus par l'éditeur et par le serveur : lignes, noms, répliques, mots et texte de côté doivent être les mêmes
function lectureCroisee(php, type) {
  const hasard = tirage(7 + type.length);
  const scenario = ['serie', 'film'].includes(type);
  const bouts = ['INT. SALON - JOUR', 'EXT. RUE - NUIT', '12. INT. CAVE', '/* ', ' */', '/*', '*/', '/**/', '[[ ', ' ]]', '[[note]]', 'PAUL', 'MARIE (off)', '(bas)', 'Bonjour.', 'OK', '', '', '  ', 'Il sort.', '\n',
    'SILENCE.', 'FONDU AU NOIR.', 'COUPE LE MOTEUR !', 'FIN DE LA DISCUSSION !', 'FIN DE L\'ÉPISODE', 'FIN', '> COUPE À :', 'COUPE SUR :', 'GÉNÉRIQUE', 'PAUL : Salut.', 'GARDE 1 : Halte !', 'DÉPART 12:30', 'é…', reglagesBeat(12),
    '> FIN DU PREMIER ACTE <', '> centré <', '===', '# Acte un', '## ACTE DEUX', '= Tout change.', '.UN LIEU', '!UNE ACTION', '!Boum', '~La la', 'EXT. RUE - NUIT #12A#', '...', '*fort*', '@Paul', '@ZOE (off)', 'LÉA ^', 'LÉA (off) ^', 'L', 'M', 'Paul', 'PAUL & LÉA', 'PAUL/JO (bas)', '« Oui »', '—'];
  const textes = Array.from({ length: 2500 }, (_, i) => {
    let t = '';
    for (let k = 2 + hasard(15); k--;) t += bouts[hasard(bouts.length)] + (hasard(4) ? '\n' : ' ');
    return i % 3 ? t : t.replace(/\n/g, '\r\n');
  });
  const serveur = lecture(php, type, textes, `[sansCote($t), sansCote($t, false), lignesHorsCote($t), sansBeat($t)${scenario ? ', array_map(fn($l) => [$l[\'type\'], $l[\'texte\'], in_array($l[\'type\'], [\'perso\', \'dialogue\'], true) ? $l[\'qui\'] : null], lignesClassees($t)), (fn($lu) => [...$lu[\'noms\'], ...array_values(array_filter(array_column($lu[\'lignes\'], 1)))])(lireLignesEpisode($t))' : ''}]`);
  const f = editeur(type, FICHES);
  // Ligne par ligne, à partir de la première scène : ce que c'est, et qui le dit
  const classer = (t, noms) => {
    const lignes = f.editeur.attribuer(f.editeur.classerLignes(t), Object.fromEntries(noms.map(n => [n, [n.replace(/\s+/g, ' ').replace(/^[ .'-]+|[ .'-]+$/g, '')]]))).filter(l => !['vide', 'note'].includes(l.type));
    return lignes.slice(Math.max(0, lignes.findIndex(l => l.type === 'scene'))).flatMap(l => {
      const texte = l.texte.replace(/\r/g, '');
      if (l.type === 'perso') return [['perso', texte, l.qui[0]]];
      if (['scene', 'parenthese'].includes(l.type) || !l.qui) return [[l.qui || l.type !== 'dialogue' ? l.type : 'action', texte, null]];
      return l.dit === l.texte ? [['dialogue', texte, l.qui[0]]] : [['perso', f.repliqueEnLigne(l.texte)[0], l.qui[0]], ['dialogue', l.dit, l.qui[0]]];
    });
  };
  const ecarts = textes.map((t, i) => [t, [f.sansCote(t), f.sansCote(t, false), [...f.lignesHorsCote(t)], f.sansBeat(t), ...(scenario ? [classer(t, serveur[i][5]), serveur[i][5]] : [])], serveur[i]])
    .filter(([, a, b]) => JSON.stringify(a) !== JSON.stringify(b)).sort((a, b) => a[0].length - b[0].length).map(([t, a, b]) => [t, ...a.flatMap((x, k) => (JSON.stringify(x) === JSON.stringify(b[k]) ? [] : [x, b[k]]))]);
  verifier(`${type} : ${textes.length} scripts tirés au sort, lus pareil par l'écran et par le serveur`, !ecarts.length, ecarts[0]);
  // Fins de ligne, signes invisibles et accents d'un autre logiciel : collé dans la page ou reçu en fichier, le texte gardé est le même
  if (type === 'serie') {
    const signes = ['PAUL', 'Bonjour.', ' ', '\n', '\r\n', '\r', '\v', '\f', '\n\f', '\u2028', '\u2029', '\u00ad', '\u200b', '\u2060', '\u2063', '\ufeff', '\0', 'ﬁn', 'ﬄ', 'ﬆ', 'e\u0301', '\u0301', 'C\u0327a', '’'];
    const venus = Array.from({ length: 3000 }, () => Array.from({ length: 1 + hasard(12) }, () => signes[hasard(signes.length)]).join(''));
    const gardes = lecture(php, type, venus, 'texteLisible($t)');
    const ecart = venus.findIndex((t, i) => f.textePropre(t) !== gardes[i] || /[\0\r\v\f\u00ad\u200b\u2028\u2029\u2060\u2063\ufeff]/.test(gardes[i]));
    verifier(`${venus.length} textes venus d'ailleurs, tirés au sort, nettoyés pareil par l'écran et par le serveur`, ecart < 0, ecart < 0 ? undefined : [venus[ecart], f.textePropre(venus[ecart]), gardes[ecart]]);
  }
  if (type === 'film') egal('export de l\'éditeur : les signes de Fountain font ce qu\'ils disent, aucun ne s\'imprime', f.editeur.lignesImprimees(FOUNTAIN).filter(l => l.type !== 'vide').map(l => `${l.type}:${l.texte}`), FOUNTAIN_IMPRIME);
}

// Qui dit chaque réplique d'un brouillon : l'écran (écoute, prompteur, rôle surligné) et le serveur (chiffres) doivent donner les mêmes noms,
// chaque type de projet ayant sa façon d'écrire un nom devant ou au-dessus de sa réplique
function quiParle(php, type) {
  const hasard = tirage(11 + type.length);
  const un = liste => liste[hasard(liste.length)];
  const nom = () => un(['PAUL', 'MARIE', 'JO', 'LE VOISIN', 'M. JOURDAIN', 'PAUL ET LÉA', 'GARDE 1', 'LA DAME DU TROISIÈME', 'SILENCE']);
  const dit = () => un(['Bonjour.', 'Salut toi !', 'OK', 'NON', 'Oui, « demain ».', 'Il pleut… encore.', 'Paul ?', '12 euros.', 'ATTENTION !', 'COUPE LE MOTEUR !', 'FIN DE LA DISCUSSION !']);
  const decrit = () => un(['Il sort.', 'Une porte claque.', 'RIDEAU.', 'NOIR', 'LE LENDEMAIN', '(bas)', 'Marie regarde Paul.', 'Paul.', 'Marie, seule. Elle attend.', 'UNE PORTE CLAQUE', 'DÉCOR : une cuisine']);
  const scenario = [() => `${nom()}\n${dit()}`, () => `${nom()}\n${dit()}\n${dit()}`, () => `${nom()} (OFF)\n(bas)\n${dit()}`, () => `${nom()} : ${dit()}`, () => `${nom()}\n\n${dit()}`, decrit, () => un(['INT. CUISINE - JOUR', 'FONDU AU NOIR.', '> COUPE À :']), () => `/* ${nom()} */`, () => `@Zoé\n${dit()}`, () => `Paul : ${dit()}`, () => `${nom()} (OFF) ^\n${dit()}`];
  const blocs = {
    serie: scenario, film: scenario,
    theatre: [() => `${nom()}. — ${dit()}`, () => `${nom()}, à part. — ${dit()}\n${dit()}`, () => `${nom()} (souriant) : ${dit()}`, () => `${nom()}\n${dit()}`, () => `${nom()}.\n${dit()}`, decrit, () => '(Il sort.)', () => un(['SCÈNE 2', 'Scène de ménage.', 'PERSONNAGES :\nPAUL : un jeune homme\nMARIE']), () => `${nom()}, ${nom()}.`, () => `${nom()} – ${dit()}`, () => `Paul. — ${dit()}`],
    bd: [() => `${nom()} : ${dit()}`, () => `Paul : ${dit()}`, () => `${nom()} : ${dit()}\n${dit()}`, () => `${nom()} (crie) : ${dit()}`, () => `CASE ${hasard(9) + 1}\nLa cuisine, au matin.`, decrit, () => 'SFX : CLAC', () => `RÉCITATIF : ${dit()}`, () => `**${nom()}** : ${dit()}`, () => `Bulle 2 : ${nom()} : ${dit()}`],
    pub: [() => `${nom()} : ${dit()}`, () => `${un(['Paul', 'Marie'])} : ${dit()}`, () => `${nom()} (off) : ${dit()}`, () => `PLAN ${hasard(9) + 1}\nIMAGE : Une cuisine.`, () => `VO : ${dit()}`, () => `VO FEMME (douce) : ${dit()}`, () => 'SON : Une porte.', () => `SLOGAN : ${dit()}`, decrit, () => `- ${nom()} : ${dit()}`],
    jeu: [() => `${nom()} : ${dit()}`, () => `Paul : ${dit()}`, () => `>> ${dit()}\n  ${nom()} : ${dit()}`, () => 'OBJET : corde', () => 'SORTIE : Le port [si corde]', () => 'INDICE : sous le tapis', decrit, () => `${nom()} : ${dit()}\n  ${dit()}`],
  }[type];
  // Une pièce sur trois a ses noms en minuscules
  const doux = ['Paul', 'Marie', 'Le garde', 'M. Martin', 'La mère de Paul', 'Jean-Luc', 'Elle'];
  const minuscules = [() => `${un(doux)}. — ${dit()}`, () => `${un(doux)}, à part. — ${dit()}\n${dit()}`, () => `${un(doux)} (bas) : ${dit()}`, () => `${un(doux)}\n${dit()}`, () => `${un(doux)}.\n${dit()}`, () => 'Paul. Il entre.', () => 'Il sort. — Silence.', () => 'Paul, Marie.', decrit, () => '(Il sort.)', () => 'PAUL, seul.', () => `Personnages\n${un(['', '\n'])}${un(doux)} : un jeune homme\n${un(doux)}, sa sœur`];
  // Ce qui précède le premier en-tête d'un scénario est la page de garde
  const textes = Array.from({ length: 1200 }, (_, i) => (type === 'theatre' && i % 3 === 0 ? minuscules : blocs)).map(blocs => (blocs === scenario ? 'INT. SALON - JOUR\n\n' : '') + Array.from({ length: 2 + hasard(7) }, () => un(blocs)()).join(hasard(5) ? '\n\n' : '\n') + '\n');
  const serveur = lecture(php, type, textes, '(fn($lu) => [array_values(array_filter(array_column($lu[\'lignes\'], 1))), $lu[\'noms\']])(lireLignesEpisode($t))');
  const { editeur: ed } = editeur(type, FICHES);
  const ecran = (lignes, noms) => ed.attribuer(lignes, Object.fromEntries(noms.map(n => [n, [n]]))).filter(l => l.debut && l.qui).map(l => l.qui[0]).sort();
  const n = serveur.flatMap(s => s[0]).length;
  for (const [ou, lignes] of [['à l\'écran', t => ed.classerLignes(t)], ['au prompteur et dans le PDF du rôle', t => ed.lignesImprimees(t)]]) {
    const ecarts = textes.map((t, i) => [t, ecran(lignes(t), serveur[i].flat()), serveur[i][0].sort()]).filter(([, a, b]) => JSON.stringify(a) !== JSON.stringify(b));
    verifier(`${type} : ${n} répliques tirées au sort reviennent à la même personne ${ou} et sur le serveur`, !ecarts.length && n > 1500, ecarts.sort((a, b) => a[0].length - b[0].length)[0]);
  }
}

// ─── Deux versions face à face : rien ne se perd, et la ligne changée est en face de celle qu'elle remplace ───
function comparateur() {
  const source = nom => fs.readFileSync(path.resolve(__dirname, '../assets/js', nom), 'utf8');
  const api = source('api.js');
  const i = api.indexOf('function comparerSuites(');
  const contexte = {};
  vm.createContext(contexte);
  vm.runInContext(`${api.slice(i, api.indexOf('\n}\n', i) + 3)}\n${api.match(/^const graduations = .*$/m)[0]}\n${source('diff.js')}\nglobalThis.f = { Diff, graduations };`, contexte);
  const { Diff, graduations } = contexte.f;
  const faces = (a, b) => Diff._pairOps(Diff._computeDiff(a, b));
  const court = l => l.map(o => (o.type === 'chg' ? `${o.lineA}~${o.lineB}` : o.type === 'eq' ? '=' : `${o.type === 'del' ? '-' : '+'}${o.lineA || o.lineB}`));
  egal('comparateur : un mot changé, les deux lignes se font face', court(faces(['A', 'Une valise rouge et une clé.', 'B'], ['A', 'Une valise verte et une clé.', 'B'])), ['=', '2~2', '=']);
  egal('… une ligne ajoutée avant ne décale pas la ligne changée', court(faces(['Paul entre dans la cuisine.'], ['Il pleut.', '', 'Paul sort de la cuisine.'])), ['+1', '+2', '1~3']);
  egal('… et seul le mot changé est marqué', { ...Diff._inlineWordDiff('une valise rouge', 'une valise verte') }, { htmlA: 'une valise <mark class="diff-word-del">rouge</mark>', htmlB: 'une valise <mark class="diff-word-ins">verte</mark>' });
  egal('… ce qui part d\'abord, ce qui arrive ensuite', Diff._computeDiff(['x', 'un', 'deux', 'y'], ['x', 'trois', 'y']).map(o => o.type).join(), 'eq,del,del,ins,eq');
  const h = tirage(41), mots = ['Paul', 'Marie', 'entre', 'sort', 'la', 'clé', 'rouge', ''];
  const phrase = () => Array.from({ length: h(5) }, () => mots[h(mots.length)]).join(' ');
  let perdus = 0;
  for (let k = 0; k < 400; k++) {
    const a = Array.from({ length: h(16) }, phrase);
    const b = a.flatMap(l => (h(6) === 0 ? [] : h(5) === 0 ? [phrase(), l] : h(4) === 0 ? [`${l} ${phrase()}`] : [l]));
    const l = faces(a, b);
    const lire = (cote, num) => l.filter(o => o[num] != null).map(o => (o.type === 'chg' ? o[cote] : o.text));
    if (JSON.stringify([lire('textA', 'lineA'), lire('textB', 'lineB')]) !== JSON.stringify([a, b])) perdus++;
  }
  egal('400 textes modifiés au hasard : aucune ligne perdue, ni déplacée', perdus, 0);
  egal('l\'axe d\'un graphique : des entiers, jamais deux fois le même', [1, 2, 3, 7, 200].map(m => [...graduations(m)].join(' ')), ['0 1', '0 1 2', '0 1 2 3', '0 2 4 5 7', '0 50 100 150 200']);
}

// ─── L'habillage : une couleur jamais définie, un interligne à zéro ou un filtre trop large ne se voient pas dans le code ───
function habillage() {
  const lire = (dossier, fin) => fs.readdirSync(path.resolve(__dirname, '..', dossier)).filter(f => f.endsWith(fin)).map(f => fs.readFileSync(path.resolve(__dirname, '..', dossier, f), 'utf8')).join('\n');
  const css = lire('assets/css', '.css'), js = lire('assets/js', '.js');
  const definies = new Set([...`${css}\n${js}`.matchAll(/(--[a-z][a-z0-9-]*)\s*[:'"`]/g)].map(m => m[1]));
  const orphelines = [...new Set([...`${css}\n${js}`.matchAll(/var\((--[a-z][a-z0-9-]*)/g)].map(m => m[1]))].filter(v => !definies.has(v));
  egal('chaque couleur utilisée est définie quelque part', orphelines, []);
  egal('seul le tableau des épisodes a un interligne nul : ailleurs, deux lignes s\'écriraient l\'une sur l\'autre', [...css.matchAll(/([^{}]*)\{[^{}]*line-height:\s*0\s*[;}]/g)].map(m => m[1].replace(/\/\*[^]*?\*\//g, '').trim()), ['.episodes-grid tr']);
  const filtre = css.match(/html\[data-theme="clair"\] \[style\*="color:#"\][^{]*\{[^}]*\}/);
  verifier('thème clair : le filtre qui fonce les textes laisse les cases et les bordures', Boolean(filtre) && filtre[0].includes(':not([style*="-color:"])') && filtre[0].includes(':not([style*="background"])'));
  const page = fs.readFileSync(path.resolve(__dirname, '../index.html'), 'utf8');
  egal('chaque style et chaque script de la page existe', [...page.matchAll(/(?:href|src)="(assets\/[^"?]+)/g)].map(m => m[1]).filter(f => !fs.existsSync(path.resolve(__dirname, '..', f))), []);
  // Noir ou blanc sur n'importe quelle couleur choisie : toujours lisible
  const ecranJs = js.slice(js.indexOf('  _clarte(hex) {'), js.indexOf('\n  },', js.indexOf('  melange(hex, part, fond) {')) + 5);
  const I = vm.runInNewContext(`({${ecranJs}})`);
  const contraste = (a, b) => { const [x, y] = [I._clarte(a), I._clarte(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
  const teintes = ['00', '33', '66', '99', 'cc', 'ff'].flatMap((r, _, l) => l.flatMap(g => l.map(b => `#${r}${g}${b}`)));
  verifier('l\'initiale d\'un personnage se lit sur les 216 couleurs essayées', teintes.every(t => contraste(t, I.lettreSur(t)) >= 4.5), teintes.filter(t => contraste(t, I.lettreSur(t)) < 4.5));
  verifier('… le nom d\'une saison aussi', teintes.every(t => contraste(t, I.texteSur(t)) >= 3), teintes.filter(t => contraste(t, I.texteSur(t)) < 3));
  // La même couleur en texte : sur le fond sombre, puis sur le fond clair (60 % d'encre)
  const k = js.indexOf('  _encre(couleur) {');
  const { _encre } = vm.runInNewContext(`({${js.slice(k, js.indexOf('\n  },', k) + 5)}})`, { Interface: I });
  const part = c => Number(_encre(c).match(/, (\d+)%\)/)?.[1] || 0) / 100;
  // Des mots de l'auteur, pas ceux de la base ; et l'app tutoie partout
  const lu = f => fs.readFileSync(path.resolve(__dirname, '../assets/js', f), 'utf8'), fiches = lu('episodes.js'), outils = lu('api.js');
  const choix = vm.runInNewContext(`${fiches.slice(0, fiches.indexOf('/* ──'))}; ({ JETS, choixAvec, etatDit, ETAT_OPTIONS })`);
  egal('un jet ou un état venu d\'ailleurs reste proposé dans la fiche', [choix.choixAvec(choix.JETS, 'Final')[0], choix.choixAvec(choix.JETS, 'Terminé').length, choix.choixAvec(choix.ETAT_OPTIONS, null).length], ['Final', choix.JETS.length, choix.ETAT_OPTIONS.length]);
  egal('la liste des jets n\'est écrite qu\'à un endroit', [...js.matchAll(/'1er jet', ?'2ème jet'/g)].length, 1);
  const j = outils.indexOf('  CHAMPS: {'), journal = vm.runInNewContext(`({${outils.slice(j, outils.indexOf('\n  },', outils.indexOf('  valeur(champ, v) {')) + 5)}})`, { etatDit: choix.etatDit, fmtDate: d => d.split('-').reverse().join('/'), Frise: { MOMENTS: { 'apres-midi': { label: 'Après-midi' } } } });
  egal('le Journal dit une valeur comme on la dirait', [journal.valeur('est_principal', 1), journal.valeur('Rôle', '2'), journal.valeur('date_fin_qual', 'apres'), journal.valeur('moment_journee', 'apres-midi'), journal.valeur('date_diege', '2001-03-02'), journal.valeur('mentions', '[object Object],[object Object]'), journal.valeur('Titre', '1'), journal.valeur('titre', null)],
    ['Récurrent', 'Principal', 'après', 'Après-midi', '02/03/2001', 'modifié', '1', '']);
  egal('… et connaît le nom de chaque champ que la fiche d\'un épisode enregistre', [...fiches.slice(fiches.indexOf('    const data = {\n      saison_id: fd.get('), fiches.indexOf('plages_temporelles: plagesTemporelles')).matchAll(/^      ([a-z_]+):/gm)].map(m => m[1])
    .filter(c => !journal.CHAMPS[c] && !['saison_id', 'intrigues_sup', 'faux_site_web', 'personnages', 'extras', 'lieux', 'lieux_autres', 'themes'].includes(c)), []);
  egal('… un lieu est un décor principal ou non, un personnage est principal ou récurrent', [journal.champ('est_principal', 'lieux'), journal.champ('est_principal', 'personnages') === 'Décor principal', journal.valeur('Décor principal', '1'), journal.valeur('Décor principal', '0')], ['Décor principal', false, 'oui', 'non']);
  egal('lieux, thèmes, saisons, épisodes et personnages s\'enregistrent par apiLogged : le Journal les voit', fs.readdirSync(path.resolve(__dirname, '../assets/js')).filter(f => f.endsWith('.js') && f !== 'api.js')
    .flatMap(f => [...lu(f).matchAll(/api(?:\.essai)?\.(?:post|put|delete)\(['"`](?:lieux|themes|saisons|episodes|personnages)\b/g)].map(() => f)), ['projets.js']);
  // Une date se lit sans doute : l'année en entier dès qu'elle pourrait tromper (« 89 » pour 1789)
  const fonction = nom => { const i = outils.indexOf(`function ${nom}(`); return outils.slice(i, outils.indexOf('\n}\n', i) + 3); };
  const { fmtDate } = vm.runInNewContext(`${fonction('dateLocale')}${fonction('fmtDate')}; ({ fmtDate })`);
  egal('une date : deux chiffres d\'année seulement quand c\'est sans doute', [fmtDate('1789-07-14'), fmtDate('1944-06-06'), fmtDate('0044-03-15'), fmtDate('2001-03-01', true), fmtDate(''), fmtDate('abc')], ['14/07/1789', '06/06/44', '15/03/0044', '01/03/2001', '—', '—']);
  verifier('les champs du système (calendrier, cases, listes) suivent le thème', /:root\s*\{[^}]*color-scheme:\s*dark/.test(css) && /html\[data-theme="clair"\]\s*\{[^}]*color-scheme:\s*light/.test(css));
  egal('l\'app dit « tu », jamais « vous »', [...js.matchAll(/(?<![\p{L}'’])(\p{Lu}\p{Ll}+ez)(?!\p{L})/gu)].map(m => m[1]).filter(m => !/^(Chez|Assez|Nez)$/.test(m)), []);
  verifier('… et une couleur choisie se lit en texte, sur fond sombre et sur fond clair', teintes.every(t => contraste(I.melange('#e8e8e0', part(t), t), '#141414') >= 4 && contraste(I.melange('#1c1c1a', 0.6, t), '#ffffff') >= 4));
}

// ─── Les mots de chaque type de projet : « 2 planches mises à jour », « Album créé », dans la page et dans les questions du système ───

function vocabulaire() {
  const lu = f => fs.readFileSync(path.resolve(__dirname, '../assets/js', f), 'utf8');
  const ouvrir = (type, plus = {}) => {
    const dits = [];
    const c = { document: { documentElement: { dataset: {} }, body: {}, title: '' }, MutationObserver: class { observe() {} }, ECRITURE_VUES: { serie: [], episode: [] },
      confirm: q => { dits.push(q); return true; }, prompt: (q, defaut) => { dits.push(q); return defaut; }, alert: q => { dits.push(q); } };
    c.window = c;
    vm.createContext(c);
    vm.runInContext(`${lu('roman.js')};globalThis.R = Roman; globalThis.A = VOCAB_ACCORDS;`, c);
    c.R._noeud = () => {};
    c.R.appliquer({ type, ...plus });
    return Object.assign(c, { dits, t: texte => c.R.traduire(texte) });
  };
  const attendus = {
    bd: { '2 épisodes mis à jour': '2 planches mises à jour', 'Épisode supprimé': 'Planche supprimée', 'ÉPISODE SUPPRIMÉ': 'PLANCHE SUPPRIMÉE', 'Aucun épisode sélectionné': 'Aucune planche sélectionnée', '3 épisode(s) classé(s) sur 4': '3 planche(s) classée(s) sur 4',
      'Toutes saisons': 'Tous albums', 'Saison créée': 'Album créé', 'Saison 2 entière': 'Album 2 entier', 'Nombre d\'épisodes': 'Nombre de planches', 'à un autre épisode': 'à une autre planche', 'dans le même épisode': 'dans la même planche',
      'Seuls les épisodes choisis': 'Seules les planches choisies', 'Aucun de ces épisodes': 'Aucune de ces planches', 'cette saison et tous ses épisodes': 'cet album et toutes ses planches', 'Les épisodes suivants existent déjà': 'Les planches suivantes existent déjà',
      'épisodes précédents marqués “Pas encore”': 'planches précédentes marquées “Pas encore”', 'Si un autre épisode est évoqué, cité ou référencé dans celui-ci, indique-le': 'Si une autre planche est évoquée, citée ou référencée dans celle-ci, indique-la',
      'Tous les épisodes existants ont été ajoutés.': 'Toutes les planches existantes ont été ajoutées.', 'l\'épisode a supprimé un mot': 'la planche a supprimé un mot', 'S1E05': 'Pl.05' },
    theatre: { 'Cet épisode n’est pas encore analysé': 'Cette scène n’est pas encore analysée', 'Nouvel épisode': 'Nouvelle scène', 'Saison supprimée': 'Acte supprimé', 'Saison 2 épisode 5': 'Acte 2 scène 5', 'S2E05': 'A2 · Sc05' },
    roman: { 'Aucune saison sélectionnée': 'Aucun livre sélectionné', '2 épisodes ajoutés': '2 chapitres ajoutés', 'Nouvelle saison': 'Nouveau livre', 'Rechercher dans la série': 'Rechercher dans le roman' },
    film: { 'Toutes les saisons': 'Tous les films', 'Épisode précédent': 'Acte précédent' },
    pub: { 'Saison créée': 'Campagne créée', '1 épisode créé': '1 spot créé' },
    jeu: { 'Saison supprimée': 'Chapitre supprimé', '1 épisode mis à jour': '1 lieu mis à jour' },
    serie: { 'Saison créée': 'Saison créée', '2 épisodes mis à jour': '2 épisodes mis à jour' },
  };
  for (const [type, phrases] of Object.entries(attendus)) {
    const { t } = ouvrir(type);
    egal(`${type} : les phrases s'accordent avec les mots du projet`, Object.keys(phrases).map(t), Object.values(phrases));
  }
  egal('… avec les mots choisis dans Config', [ouvrir('serie', { mots: { haut: 'volume', unite: 'chapitre' } }).t('Saison créée'), ouvrir('roman', { mots: { unite: 'partie' } }).t('2 épisodes ajoutés'), ouvrir('bd', { mots: { unite: 'page' } }).t('Épisode supprimé')],
    ['Volume créé', '2 parties ajoutées', 'Page supprimée']);
  // Les vues d'un roman ou d'une BD écrivent « chapitre » ou « planche » : le mot choisi dans Config les remplace aussi, sauf dans un titre de l'auteur
  const tomes = ouvrir('roman', { livres: 'plusieurs', mots: { haut: 'tome', unite: 'partie' } }), piece = ouvrir('theatre', { mots: { haut: 'partie', unite: 'tableau' } });
  tomes.R.retenir({ titre: 'Le livre noir' });
  egal('… y compris dans les vues propres à un type', [tomes.t('Qui raconte chaque chapitre'), tomes.t('Par livre'), tomes.t('Chapitre 3 · Le livre noir'), ouvrir('bd', { mots: { unite: 'page' } }).t('Chaque planche, en cases et en mots'),
    piece.t('Qui est en scène · saison 2'), piece.t('Aucun épisode dans ce choix'), piece.t('Acte précédent'), piece.t('Les acteurs de la pièce'), ouvrir('jeu').t('2 épisode(s) classé(s)')],
    ['Qui raconte chaque partie', 'Par tome', 'Partie 3 · Le livre noir', 'Chaque page, en cases et en mots', 'Qui est en scène · partie 2', 'Aucun tableau dans ce choix', 'Partie précédente', 'Les acteurs de la pièce', '2 lieu(x) classé(s)']);
  // Les questions du système ne sont pas dans la page : elles passent aussi par les mots du projet, jamais la réponse proposée
  const bd = ouvrir('bd');
  egal('une question du système parle comme le projet', [bd.confirm('Supprimer cet épisode ?'), bd.prompt('Titre de l\'épisode', 'Un épisode de trop'), bd.dits], [true, 'Un épisode de trop', ['Supprimer cette planche ?', 'Titre de la planche']]);
  // Toutes les phrases du code, dites dans chaque type : aucun article, aucune élision, aucun participe du mauvais genre
  const phrases = fs.readdirSync(path.resolve(__dirname, '../assets/js')).filter(f => f.endsWith('.js'))
    .flatMap(f => [...lu(f).replace(/^\s*\/\/.*$/gm, '').matchAll(/'((?:[^'\\\n]|\\.)*)'|"((?:[^"\\\n]|\\.)*)"|`((?:[^`\\]|\\.)*)`|>([^<>{}`$]{4,})</g)].map(m => m[1] ?? m[2] ?? m[3] ?? m[4]))
    .flatMap(x => x.replace(/\\(['"`])/g, '$1').split(/\$\{[^{}]*\}|<[^>]*>|\n/)).filter(x => /[ée]pisode|saison/i.test(x) && / /.test(x));
  const FEM = 'planche|page|scène|partie|campagne|saison', MASC = 'album|livre|tome|volume|film|acte|chapitre|spot|lieu|tableau|épisode';
  for (const [type, plus] of [['bd'], ['bd', { mots: { unite: 'page' } }], ['theatre'], ['theatre', { mots: { unite: 'tableau' } }], ['roman', { livres: 'plusieurs' }], ['roman', { mots: { unite: 'partie' } }], ['film'], ['pub'], ['jeu']]) {
    const c = ouvrir(type, plus);
    const formes = [...c.A.values()], masc = [...new Set(formes.flatMap(f => f.m))].filter(x => !formes.some(f => f.f.includes(x))), fem = [...new Set(formes.flatMap(f => f.f))].filter(x => !formes.some(f => f.m.includes(x)));
    // Seulement ce que la traduction a changé : le nom qui vient d'épisode ou de saison
    const [h, u] = [c.R.haut, c.R.unite], noms = g => [h, u].filter(n => Boolean(n.f) === g).flatMap(n => [n.s, n.p]).filter(n => new RegExp(`^(?:${FEM}|${MASC})`).test(n)).join('|') || '(?!)';
    const fautes = [
      new RegExp(`(?<!\\p{L})(?:un|du|au|ce|cet|aucun|tous(?: les| ses| ces)?|seuls?(?: les)?|certains|nouvel|nouveaux|premiers?|derniers?) (?:même |autre )?(?:${noms(true)})(?!\\p{L})`, 'iu'),
      new RegExp(`(?<!\\p{L})(?:une|cette|aucune|toutes(?: les| ses| ces)?|seules?(?: les)?|certaines|nouvelles?|premières?|dernières?|de la) (?:même |autre )?(?:${noms(false)})(?!\\p{L})`, 'iu'),
      new RegExp(`(?<!\\p{L})[dl]['’](?:planche|page|scène|partie|campagne|saison|livre|tome|volume|film|chapitre|spot|lieu|tableau)`, 'iu'),
      new RegExp(`(?<!\\p{L})(?:${noms(true)})(?:\\(s\\))? (?:(?:pas encore|déjà|est|sont|a été|ont été) )?(?:${masc.join('|')})(?!\\p{L})`, 'iu'),
      new RegExp(`(?<!\\p{L})(?:${noms(false)})(?:\\(s\\))? (?:(?:pas encore|déjà|est|sont|a été|ont été) )?(?:${fem.join('|')})(?!\\p{L})`, 'iu'),
    ];
    const rates = phrases.map(x => [x, c.t(x)]).filter(([a, b]) => a !== b && fautes.some(f => f.test(b))).map(([, b]) => { const f = fautes.find(x => x.test(b)); return b.match(f)[0]; });
    egal(`${[type, ...Object.values(plus?.mots || {})].join(' / ')} : ${phrases.length > 300 ? 'aucune faute d\'accord dans les phrases de l\'app' : 'trop peu de phrases lues'}`, phrases.length > 300 ? [...new Set(rates)] : phrases.length, []);
  }
}

(async () => {
  ecran();
  lecturePdf();
  comparateur();
  habillage();
  vocabulaire();
  const php = findPhp([devBundledPhp()]);
  if (!php) throw new Error('PHP introuvable : npm run fetch:php');
  if (process.argv.length < 3 || process.argv.includes('croisee')) {
    for (const type of ['serie', 'film', 'theatre', 'roman', 'bd', 'jeu']) lectureCroisee(php, type);
    for (const type of ['serie', 'film', 'theatre', 'bd', 'pub', 'jeu']) quiParle(php, type);
  }
  const dossier = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-calculs-'));
  const s = new PhpServer({ phpPath: php, appRoot: path.resolve(__dirname, '..'), dataDir: path.join(dossier, 'data'), logFile: path.join(dossier, 'php.log'), pool: 3 });
  await s.start();
  const appel = async (methode, chemin, corps, projet) => {
    const r = await s.request(`/api/index.php?${projet ? `projet=${projet}&` : ''}path=${chemin}`, { method: methode, body: corps === undefined ? undefined : JSON.stringify(corps), headers: { 'content-type': 'application/json' }, timeout: 60000 });
    let json = null;
    try { json = JSON.parse(r.body.toString()); } catch { /* pas du JSON */ }
    return { statut: r.status, json, octets: r.body };
  };
  // Le projet d'un coauteur, exporté puis ouvert ici pour comparer
  const recevoir = async slug => {
    const paquet = await appel('GET', `projets/exporter&slug=${slug}&portee=tout`);
    return JSON.parse((await s.request('/api/index.php?path=projets/apercu_import', { method: 'POST', body: paquet.octets, headers: { 'content-type': 'application/octet-stream' }, timeout: 60000 })).body.toString());
  };
  // Une base lue ou changée sans passer par l'app : $d est la base
  const base = (fichier, code, ...plus) => execFileSync(php, [...phpRuntimeArgs(php), '-r', `$d = new PDO('sqlite:' . $argv[1]); ${code}`, fichier, ...plus]).toString();
  // Un projet neuf par sujet : rien ne déborde de l'un sur l'autre
  const projet = async (nom, type = 'serie', plus = {}) => {
    const slug = (await appel('POST', 'projets/creer', { nom, type, ...plus })).json.slug;
    const p = {
      slug,
      dossier: path.join(dossier, 'data', 'projets', slug),
      base: (code, ...plus) => base(path.join(dossier, 'data', 'projets', slug, 'sitcom.db'), code, ...plus),
      copies: () => { const b = path.join(dossier, 'data', 'projets', slug, 'backups'); return fs.existsSync(b) ? fs.readdirSync(b).length : 0; },
      lire: async chemin => (await appel('GET', chemin, undefined, slug)).json,
      post: (chemin, corps) => appel('POST', chemin, corps, slug),
      put: (chemin, corps) => appel('PUT', chemin, corps, slug),
      retirer: chemin => appel('DELETE', chemin, undefined, slug),
      saison: async (numero, nom2 = `Saison ${numero}`) => Number((await p.post('saisons', { numero, nom: nom2 })).json.id),
      texte: (id, texte) => p.post('upload', { episode_id: id, texte }),
      episode: async (sa, numero, texte, champs = {}) => {
        const id = Number((await p.post('episodes', { saison_id: sa, numero_episode: numero, titre: `N${numero}`, ...champs })).json.id);
        if (texte) await p.texte(id, texte);
        return id;
      },
      perso: async (prenom, nom2 = '', champs = {}) => Number((await p.post('personnages', { prenom, nom: nom2, est_principal: 2, ...champs })).json.id),
      relire: ids => Promise.all(ids.map(id => p.post('reanalyse', { episode_id: id }))),
      fiche: async id => {
        const f = await p.lire(`episodes/${id}`);
        return { lieux: (f.lieux || []).map(l => `${l.lieu_nom}:${l.statut}`), qui: (f.personnages || []).filter(x => Number(x.present)).map(x => `${x.prenom || x.nom_script || x.nom}:${x.nb_repliques}`).sort(), stats: f.stats };
      },
    };
    return p;
  };
  const scene = (lieu, ...repliques) => `INT. ${lieu} - JOUR\n\n${repliques.map(([q, t]) => `${q}\n${t}\n`).join('\n')}\n`;

  const sujets = {
    async entetes() {
      const p = await projet('En-tetes');
      const sa = await p.saison(1);
      const cas = [
        ['INT. BOÎTE DE NUIT - JOUR', 'BOÎTE DE NUIT', 'JOUR', false], ['EXT. RUE - NUIT', 'RUE', 'NUIT', true], ['INT/EXT. VOITURE - NUIT', 'VOITURE', 'NUIT', false],
        ['12. INT. SERVICE DE JOUR - NUIT', 'SERVICE DE JOUR', 'NUIT', false], ['INT. HÔPITAL - COULOIR - NUIT', 'HÔPITAL', 'NUIT', false], ['INT. CAFÉ, MATIN', 'CAFÉ', 'MATIN', false],
        ['EXT. JARDIN – CRÉPUSCULE', 'JARDIN', 'CRÉPUSCULE', true], ['INT. APPARTEMENT 12 - JOUR', 'APPARTEMENT 12', 'JOUR', false],
        ['INT. “LE CHAT NOIR” - NUIT', '“LE CHAT NOIR”', 'NUIT', false], ['INT. GRENIER-SOIR', 'GRENIER', 'SOIR', false],
      ];
      const id = await p.episode(sa, 1, cas.map(([l]) => `${l}\n\nPAUL\nBonjour.\n`).join('\n'));
      const f = await p.fiche(id);
      verifier('en-têtes : autant de scènes que de lignes INT. et EXT.', JSON.parse(f.stats.stats_json).nb_scenes === cas.length, f.stats);
      egal('en-têtes : le décor, sans le moment ni le numéro', JSON.parse(f.stats.stats_json).scenes.map(x => x.lieu_raw), cas.map(([, lieu]) => lieu));
      const faux = await p.episode(sa, 2, 'INT. SALON - JOUR\n\nINTÉRIEUR CALME, elle attend.\n\nPAUL\nInterroger Marie ?\n\nIL Y A 12 PERSONNES\n');
      egal('« INTÉRIEUR CALME » n\'ouvre pas de scène', JSON.parse((await p.fiche(faux)).stats.stats_json).nb_scenes, 1);
    },

    async noms() {
      const p = await projet('Noms');
      const sa = await p.saison(1);
      const [pm, pr] = [await p.perso('Paul', 'Morel'), await p.perso('Paul', 'Roux')];
      const zoe = await p.perso('Zoé');
      const e1 = await p.episode(sa, 1, scene('SALON', ['PAUL MOREL', 'Bonjour.'], ['PAUL ROUX', 'Salut.'], ['PAUL ROUX', 'Encore.'], ['ZOE', 'Oui.']));
      const persos = await p.lire('personnages');
      const de = id => persos.find(x => Number(x.id) === id).stats;
      egal('deux personnages du même prénom ne se mélangent pas, un accent oublié ne crée personne', [de(pm).total_repliques, de(pr).total_repliques, de(zoe).total_repliques], [1, 2, 1]);
      const g = await p.lire('graphe');
      egal('le graphe des relations les distingue aussi', g.personnages.map(x => x.nom).sort(), ['Paul Morel', 'Paul Roux', 'Zoé']);
      // Un surnom relié à sa fiche
      const e2 = await p.episode(sa, 2, scene('SALON', ['ZAZA', 'Le trésor.'], ['PAUL ROUX', 'Bien.']));
      await p.post('noms', { nom: 'ZAZA', regle: 'alias', personnage_id: zoe });
      await p.relire([e1, e2]);
      const apres = (await p.lire('personnages')).find(x => Number(x.id) === zoe).stats;
      egal('un surnom relié à une fiche compte pour elle', [apres.nb_episodes, apres.total_repliques], [2, 2]);
      verifier('… et partout : graphe et échanges', !JSON.stringify([await p.lire('graphe'), await p.lire('ecriture_data')]).includes('Zaza'));
      // Une réplique à deux
      const e3 = await p.episode(sa, 3, scene('SALON', ['ZOÉ ET PAUL MOREL', 'Bonjour !']));
      egal('une réplique dite à deux compte pour les deux, une seule fois au total', [(await p.fiche(e3)).qui, JSON.parse((await p.fiche(e3)).stats.stats_json).nb_repliques_total], [['Paul:1', 'Zoé:1'], 1]);
    },

    async presences() {
      const p = await projet('Presences');
      const sa = await p.saison(1);
      await p.perso('Paul'); await p.perso('Marie');
      for (const nom of ['Salon', 'Cuisine']) await p.post('lieux', { nom });
      const id = await p.episode(sa, 1, scene('SALON', ['MARIE', 'Un.'], ['MARIE', 'Deux.']));
      egal('présences lues dans le texte', await p.fiche(id).then(f => [f.lieux, f.qui]), [['Salon:present'], ['Marie:2']]);
      await p.texte(id, scene('CUISINE', ['PAUL', 'Un.']));
      egal('un nouveau texte remplace les présences de l\'ancien', await p.fiche(id).then(f => [f.lieux, f.qui]), [['Cuisine:present'], ['Paul:1']]);
      await p.texte(id, 'Juste une phrase, sans scène ni réplique.\n');
      egal('un texte sans scène ne garde rien d\'avant', await p.fiche(id).then(f => [f.lieux, f.qui]), [[], []]);
      // Première apparition d'un lieu
      const eps = [];
      for (let n = 2; n <= 6; n++) eps.push(await p.episode(sa, n, scene('GRENIER', ['PAUL', 'Ici.'])));
      const lieu = Number((await p.post('lieux', { nom: 'Grenier', premiere_apparition_episode_id: eps[2] })).json.id);
      await p.relire(eps);
      const vus = async () => Promise.all(eps.map(async e => (await p.fiche(e)).lieux.find(l => l.startsWith('Grenier'))?.split(':')[1]));
      egal('un lieu n\'existe pas avant sa première apparition', await vus(), ['pas encore existant', 'pas encore existant', 'present', 'present', 'present']);
      await p.put(`lieux/${lieu}`, { nom: 'Grenier', est_principal: 0, premiere_apparition_episode_id: null });
      await p.relire(eps);
      egal('… et sans première apparition, il existe partout', new Set(await vus()).size, 1);
      // L'épisode où un lieu apparaît change de numéro, puis disparaît
      const cave = Number((await p.post('lieux', { nom: 'Cave', premiere_apparition_episode_id: eps[4] })).json.id);
      const marques = async () => Promise.all(eps.slice(0, 4).map(async e => (await p.fiche(e)).lieux.includes('Cave:pas encore existant')));
      const [avant, f] = [await marques(), await p.lire(`episodes/${eps[4]}`)];
      await p.put(`episodes/${eps[4]}`, { ...f, numero_episode: 40 });
      await p.put(`episodes/${eps[3]}`, { ...(await p.lire(`episodes/${eps[3]}`)), numero_episode: 41 });
      const deplace = await marques();
      await p.retirer(`episodes/${eps[4]}`);
      egal('le premier épisode d\'un lieu change de numéro, puis disparaît : les autres suivent', [avant, deplace, await marques(), (await p.lire('lieux')).find(l => Number(l.id) === cave).premiere_apparition_episode_id], [[true, true, true, true], [true, true, true, false], [false, false, false, false], null]);
    },

    // Une fiche renommée, que les scripts appellent encore par son ancien nom, garde ses épisodes
    async fiches() {
      const p = await projet('Fiches');
      const sa = await p.saison(1);
      const paul = await p.perso('Paul');
      const id = await p.episode(sa, 1, scene('SALON', ['PAUL', 'Un.'], ['PAUL', 'Deux.'], ['CLÉMENT', 'Trois.'], ['LE SERVEUR', 'Quatre.']));
      const jean = await p.perso('Jean', 'Clément');
      const nb = async qui => (await p.lire(`episodes/${id}`)).personnages.find(x => Number(x.personnage_id) === qui)?.nb_repliques ?? null;
      egal('« CLÉMENT » : Jean Clément, tant que personne ne se prénomme ainsi', await nb(jean), 1);
      await p.put(`personnages/${paul}`, { prenom: 'Pierre', est_principal: 2 });
      const clement = await p.perso('Clément');
      egal('… puis Clément, dès qu\'il a sa fiche', [Number(await nb(jean)), await nb(clement)], [0, 1]);
      await p.post('lieux', { nom: 'Salon' });
      await p.post('noms', { nom: 'LE SERVEUR', regle: 'garder' });
      await p.relire([id]);
      egal('une fiche renommée garde ses répliques quand on ajoute une fiche, un lieu, une règle, ou qu\'on relit', await nb(paul), 2);
      // Un extra noté à la main, puis une fiche à son nom
      await p.put(`episodes/${id}`, { ...(await p.lire(`episodes/${id}`)), extras: [{ nom: 'Le serveur', nb_repliques: 1 }] });
      await p.perso('Le serveur');
      egal('un extra devenu une fiche ne compte pas deux fois', (await p.lire('analyse_data')).eps[0].pr.reduce((n, x) => n + x[1], 0), 4);
    },

    // Deux personnages du même prénom : les notes de l'un ne passent jamais à l'autre
    async homonymes() {
      const p = await projet('Homonymes');
      const sa = await p.saison(1);
      await p.perso('Paul', 'Morel');
      await p.episode(sa, 1, scene('SALON', ['PAUL', 'Le trésor.']));
      await p.post('secrets', { action: 'creer', texte: 'Le trésor', mots: ['trésor'] });
      await p.post('secrets', { action: 'savoir', id: (await p.lire('secrets')).secrets[0].id, nom: 'Paul', quand: 'depart' });
      await p.put('analyse_notes', { cle: 'arc:Paul', valeur: '{"1":"Il ment."}' });
      const etat = async () => [Object.keys((await p.lire('secrets')).secrets[0].savent), Object.keys(await p.lire('analyse_notes')).filter(k => k.startsWith('arc:'))];
      const autre = await p.perso('Paul');
      egal('un second Paul arrive : l\'arc et le secret restent à Paul Morel', await etat(), [['Paul Morel'], ['arc:Paul Morel']]);
      await p.put('analyse_notes', { cle: 'arc:Paul', valeur: '{"1":"L\'autre."}' });
      await p.retirer(`personnages/${autre}`);
      const notes = await p.lire('analyse_notes');
      egal('il repart : Paul Morel retrouve les siens, pas ceux de l\'autre', [(await etat())[0], notes['arc:Paul'], Object.values(notes).includes('{"1":"L\'autre."}')], [['Paul'], '{"1":"Il ment."}', true]);
    },

    // Trente-quatre personnes dans un épisode : l'analyse comptait des millions de groupes et s'arrêtait
    async foule() {
      const p = await projet('Foule');
      const sa = await p.saison(1);
      const noms = [...'AEIOU'].flatMap(v => [...'BDFLMRT'].map(c => `${c}${v}N${v}`)).slice(1);
      for (const n of noms) await p.perso(n);
      // Tous dans la même scène, puis cinq par cinq
      await p.episode(sa, 1, scene('SALLE DES FÊTES', ...noms.map(n => [n, 'Bonsoir.'])));
      await p.episode(sa, 2, noms.flatMap((n, i) => (i % 5 ? [] : [scene(`TABLE ${i / 5 + 1}`, ...noms.slice(i, i + 5).map(x => [x, 'Santé !']))])).join('\n'));
      const debut = Date.now();
      const [a, e] = [await p.lire('analyse_data'), await p.lire('ecriture_data')];
      verifier('trente-quatre personnes dans un épisode : l\'analyse et l\'écriture s\'ouvrent', a?.eps?.length === 2 && a.eps.every(x => x.r === 34 && x.pr.length === 34) && Boolean(e?.eps) && Date.now() - debut < 20000, [a?.error, e?.error, Date.now() - debut]);
      egal('… et la fiche d\'un invité aussi', (await p.lire(`personnages/${(await p.lire('personnages'))[0].id}`))?.episodes?.length, 2);
    },

    // Une scène mise de côté entre /* et */ : ni comptée, ni perdue quand on change l'ordre
    async commentaires() {
      const texte = 'INT. SALON - JOUR\n\nPAUL\nUn.\n\n/*\nINT. CAVE - NUIT\n\nPAUL\nMis de côté.\n*/\n\nEXT. RUE - JOUR\n\nPAUL\nDeux.\n\nINT. GARE - NUIT\n\nPAUL\nTrois.\n';
      for (const type of ['serie', 'film']) {
        const p = await projet(`Commentaires ${type}`, type);
        const id = await p.episode((await p.lire('saisons'))[0]?.id ?? await p.saison(1), 1, texte);
        const ep = id || Number((await p.lire('episodes'))[0].id);
        await p.texte(ep, texte);
        const cartes = await p.lire(`ecriture_liege&ids=${ep}`);
        const liste = Array.isArray(cartes) ? cartes : cartes.cartes;
        egal(`${type} : une scène en commentaire n'est pas une carte`, liste.length, 3);
        const r = (await p.post('ecriture_liege', { ordre: [[ep, 2, ep], [ep, 0, ep], [ep, 1, ep]] })).json;
        const neuf = (await p.lire(`episodes/${ep}`)).texte_episode;
        const ordre = ['GARE', 'SALON', 'CAVE', 'RUE'].map(x => neuf.indexOf(x));
        verifier(`${type} : on change l'ordre, elle suit celle qui la précède et rien ne se perd`, !r.error && ordre.every((x, i) => x >= 0 && (!i || x > ordre[i - 1])) && /\/\*\nINT\. CAVE - NUIT[\s\S]*Mis de côté\.\n\*\//.test(neuf), [r, ordre, neuf]);
      }
    },

    // Ce qui est mis de côté ne se compte et ne s'imprime nulle part, et reste dans le script
    async deCote() {
      const scenario = (o, f) => `INT. SALON - JOUR\n\nPAUL\nBonjour visible.\n\n${o} INT. CAVE SECRETE - NUIT\nPAUL\nPhrase secrete.\n${f}\n\nMARIE\nSalut ${o} mot secret ${f} visible.\n\nEXT. RUE - NUIT\n\nMARIE\nFin visible.\n`;
      const textes = [
        ['serie', scenario('/*', '*/')], ['serie', scenario('[[', ']]')], ['film', scenario('/*', '*/')], ['film', scenario('[[', ']]')],
        ['theatre', '(Le salon.)\n\nPAUL. — Bonjour visible.\n\n/*\nPAUL. — Phrase secrete.\n*/\n\nMARIE. — Salut /* mot secret */ visible.\n'],
        ['roman', 'Le matin visible.\n\n/* Phrase secrete.\n\nEncore secrete. */\n\n— Bonjour visible, dit Paul.\n\n***\n\nLa fin /* mot secret */ visible.\n'],
        ['bd', 'PLANCHE 1\n\nCASE 1\nUn jardin visible.\nPAUL : Bonjour visible.\n\n/* CASE 2\nPhrase secrete.\nPAUL : Encore secrete.\n*/\n\nCASE 3\nLa fin visible.\nMARIE : Salut /* mot secret */ visible.\n'],
        ['pub', 'IMAGE : Une plage visible.\nVO : Bonjour visible.\n\n/* IMAGE : Une cave secrete.\nVO : Phrase secrete. */\n\nIMAGE : La fin visible.\nVO : Salut /* mot secret */ visible.\n'],
        ['jeu', 'LIEU : Le port\nUn quai visible.\nPAUL : Bonjour visible.\n/* PAUL : Phrase secrete.\nOBJET : clef secrete */\nPAUL : Salut /* mot secret */ visible.\n> Partir visible -> La falaise\n'],
      ];
      for (const [n, [type, texte]] of textes.entries()) {
        const p = await projet(`De cote ${n}`, type, { storyboard: true });
        const deja = (await p.lire('episodes'))[0];
        const id = deja ? Number(deja.id) : await p.episode((await p.lire('saisons'))[0]?.id ?? await p.saison(1), 1);
        await p.perso('Paul');
        await p.texte(id, texte);
        const lus = {};
        for (const f of ['pages', 'fdx', 'fountain', 'docx', 'epub', 'md', 'twee', 'ink', 'apercu']) {
          const r = await p.lire(`ecriture_export&format=${f}`);
          lus[`export ${f}`] = typeof r === 'string' ? r : r?.donnees ? texteDuZip(Buffer.from(r.donnees, 'base64')) : r?.texte ?? JSON.stringify(r);
        }
        for (const r of ['analyse_data', 'ecriture_data', 'ecriture_roman', 'ecriture_film', 'ecriture_bd', 'ecriture_depouillement', 'ecriture_continuite', 'roman_sens', 'conduite', 'portraits', 'accroches', 'film_lisibilite', 'genres',
          'objets_oublies', 'aveugle', 'graphe', 'stats', 'diagnostics', 'ecriture_perso&nom=PAUL', `ecriture_sb&episode=${id}`, `ecriture_lignes&episode=${id}`, `voix_ecarts&episode=${id}`, `ecriture_liege&ids=${id}`]) lus[r] = JSON.stringify(await p.lire(r));
        // Fountain a un signe pour les notes : cet export-là les garde
        const fuites = Object.entries(lus).filter(([k, t]) => /secret/i.test(t || '') && !(k === 'export fountain' && texte.includes('[['))).map(([k]) => k);
        egal(`${type} : le texte entre ${texte.includes('[[') ? '[[ et ]]' : '/* et */'} ne ressort dans aucun export ni aucune lecture`, fuites, []);
        verifier('… le reste, si, et le script est intact', /visible/.test(lus['export pages'] + lus['export md'] + lus['export apercu']) && (await p.lire(`episodes/${id}`)).texte_episode.trim() === texte.trim(), lus['export pages']);
      }
    },

    // Un script tenu dans Beat : ses réglages ne comptent nulle part, ne bougent pas, et ne font croire à aucun changement
    async beat() {
      const p = await projet('Beat');
      const sa = await p.saison(1);
      await p.perso('Paul'); await p.perso('Marie');
      const texte = c => `INT. SALON - JOUR\n\nPAUL\nBonjour  Marie, "ca va" ?\n\nEXT. RUE - NUIT\n\nMARIE\nOui.\n\nINT. CAVE - NUIT\n\nPAUL\nVoila la fin...\n\n${reglagesBeat(c)}\n`;
      const importer = async (t, remplacer) => (await p.post('ecriture_import', { saison: 1, numero: 1, titre: 'Un', texte: t, remplacer })).json;
      const id = Number((await importer(texte(12))).id);
      const script = async () => (await p.lire(`episodes/${id}`)).texte_episode;
      const cartes = async () => p.lire(`ecriture_liege&ids=${id}`);
      const lecteur = Number((await p.post('lecteurs', { nom: 'Lou' })).json.id);
      await p.post(`lecteurs/${lecteur}/episodes`, { episode_id: id, envoye_le: '2026-01-02' });
      const change = async () => Object.values((await p.lire('lecteurs/ensemble')).cases)[0].change;
      const avant = await cartes();
      const r = await importer(texte(99), true);
      egal('Beat : enregistrer sans rien écrire n\'est pas un changement', [r.statut, (await p.lire(`ecriture_versions&episode=${id}`)).length, await change(), (await cartes())[2].h === avant[2].h], ['identique', 0, false, true]);
      verifier('… et le script garde ses nouveaux réglages', (await script()).includes('"Caret Position":99'));
      verifier('la dernière carte ne montre pas les réglages', avant.length === 3 && avant[2].mots === 7 && !/BEAT|Caret|bleu/.test(JSON.stringify(avant)), avant[2]);
      await p.post('ecriture_liege', { ordre: [2, 0, 1].map(k => [id, k, id, avant[k].h]) });
      const bouge = await script();
      verifier('la dernière scène passe en tête : les réglages restent à la fin', bouge.startsWith('INT. CAVE') && bouge.trim().endsWith(reglagesBeat(99)) && bouge.split('END_BEAT').length === 2, bouge);
      await p.put('analyse_notes', { cle: 'feuille-style', valeur: JSON.stringify({ typo: { apostrophe: 1, guillemets: 1, points: 1, espaces: 1, doubles: 1 }, graphies: [] }) });
      egal('feuille de style : seuls les écarts du texte', (await p.post('feuille_style', { action: 'verifier' })).json.episodes.map(x => x.comptes), [{ guillemets: 1, points: 1, espaces: 1, doubles: 1 }]);
      await p.post('feuille_style', { action: 'appliquer', ids: [id] });
      egal('remplacer : seul le salon du texte est trouvé', (await p.post('remplacer_serie', { chercher: 'salon', remplacer: 'grenier' })).json.episodes.map(x => x.script), [1]);
      await p.post('remplacer_serie', { action: 'appliquer', chercher: 'salon', remplacer: 'grenier', ids: [id] });
      const fini = await script();
      verifier('corrigé, remplacé : les réglages n\'ont pas bougé d\'un signe', fini.includes('INT. GRENIER') && fini.includes('«\u00a0ca va\u00a0»') && fini.trim().endsWith(reglagesBeat(99)), fini);
      await importer(fini.replace('Oui.', 'Non.'), true);
      egal('une réplique changée se voit', await change(), true);
    },

    // « FONDU AU NOIR. » n'est dit par personne ; « COUPE LE MOTEUR ! » l'est
    async transitions() {
      const p = await projet('Transitions');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1, 'INT. SALON - JOUR\n\nPAUL\nCOUPE LE MOTEUR !\n\nMARIE\nFIN DE LA DISCUSSION !\n\nPAUL\nD\'accord.\nFONDU AU NOIR.\nIl sort.\n\nFIN DE L\'ÉPISODE\nLa salle se vide.\n\nCOUPE SUR :\n\nEXT. RUE - NUIT\n\nMARIE\nEnfin.\nGÉNÉRIQUE DE FIN\n');
      const st = JSON.parse((await p.fiche(id)).stats.stats_json);
      egal('une réplique criée se compte, une transition non', Object.entries(st.repliques_par_perso).map(([n, x]) => `${n}:${x.nb_repliques}:${x.nb_mots}`).sort(), ['MARIE:2:5', 'PAUL:2:5']);
      const f = (await p.lire('ecriture_export&format=fountain')).texte;
      verifier('… et l\'export les distingue aussi', f.includes('PAUL\nCOUPE LE MOTEUR !') && f.includes('MARIE\nFIN DE LA DISCUSSION !') && !/D['’]accord\.\nFONDU/.test(f), f);
    },

    // L'export du serveur imprime la même chose que celui de l'éditeur, et l'export Fountain garde tous les signes
    async signes() {
      const p = await projet('Signes', 'film');
      const sa = (await p.lire('saisons'))[0]?.id ?? await p.saison(1);
      const id = Number((await p.lire('episodes'))[0]?.id ?? await p.episode(sa, 1));
      await p.texte(id, FOUNTAIN);
      const noms = { 'Scene Heading': 'scene', Character: 'perso', Dialogue: 'dialogue', Action: 'action', Transition: 'transition' };
      const fdx = (await p.lire('ecriture_export&format=fdx')).texte.split('<TitlePage>')[0];
      egal('export du serveur : les mêmes lignes', [...fdx.matchAll(/<Paragraph Type="([^"]+)"[^>]*>(?:<Text[^>]*>([^<]*)<\/Text>)+/g)].map(m => `${noms[m[1]] || m[1]}:${m[2]}`), FOUNTAIN_IMPRIME);
      const f = (await p.lire('ecriture_export&format=fountain')).texte;
      verifier('… et l\'export Fountain garde sections, résumé, saut de page et texte centré', ['# Acte un', '= Paul arrive et tout change.', '===', '> FIN DU PREMIER ACTE <', '@McDonald\nBonjour.', 'LÉA ^\nSalut.'].every(x => f.includes(`\n${x}\n`)), f);
    },

    // « LA MÈRE DE PAUL », « JO », « PAUL ET LÉA » ne se lisent comme des noms que grâce à leur fiche : la créer suffit, sans relancer l'analyse
    async fichesTardives() {
      const p = await projet('Fiches tardives');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1, scene('SALON', ['LA MÈRE DE PAUL', 'Bonjour toi.'], ['JO', 'Salut.'], ['PAUL ET LÉA', 'Oui oui.'], ['MARIE', 'Bien.']) + scene('CAVE', ['MARIE', 'Seule.']));
      const autre = await p.episode(sa, 2, 'INT. SALON - JOUR\n\nJOUR DE FÊTE\n\nMARIE\nRien.\n');
      const compte = async () => (await p.fiche(id)).qui;
      await p.perso('Marie');
      egal('avant leurs fiches, seule Marie parle', await compte(), ['Marie:2']);
      const mere = await p.perso('La mère de Paul');
      egal('la fiche créée, ses répliques sont là', await compte(), ['La mère de Paul:1', 'Marie:2']);
      await p.perso('Jo'); await p.perso('Paul');
      const lea = await p.perso('Zoé');
      egal('« Paul et Léa » attend encore Léa', await compte(), ['Jo:1', 'La mère de Paul:1', 'Marie:2']);
      const f = (await p.lire('personnages')).find(x => Number(x.id) === lea);
      await p.put(`personnages/${lea}`, { ...f, prenom: 'Léa' });
      egal('une fiche renommée « Léa » : la réplique dite à deux compte pour chacun', await compte(), ['Jo:1', 'La mère de Paul:1', 'Léa:1', 'Marie:2', 'Paul:1']);
      egal('« JOUR DE FÊTE » n\'est pas Jo', (await p.fiche(autre)).qui, ['Marie:1']);
      await p.retirer(`personnages/${mere}`);
      egal('la fiche supprimée, son nom attend dans les noms à traiter', [await compte(), (await p.lire('noms')).non_reconnus.map(x => x.nom)], [['Jo:1', 'Léa:1', 'Marie:2', 'Paul:1'], ['LA MÈRE DE PAUL']]);
      // Une règle de Config → Noms détectés vaut aussitôt, dans les deux sens
      const marie = Number((await p.lire('personnages')).find(x => x.prenom === 'Marie').id);
      const regle = async (nom, quoi, qui) => { await p.post('noms', { nom, regle: quoi, personnage_id: qui }); return [await compte(), (await p.fiche(id)).stats.nb_repliques_total]; };
      const retirer = async nom => { await p.retirer(`noms/${(await p.lire('noms')).regles.find(x => x.nom === nom).id}`); return [await compte(), (await p.fiche(id)).stats.nb_repliques_total]; };
      egal('un nom rattaché à Marie lui donne sa réplique', await regle('LA MÈRE DE PAUL', 'alias', marie), [['Jo:1', 'Léa:1', 'Marie:3', 'Paul:1'], 5]);
      egal('un nom ignoré ne parle plus', await regle('JO', 'ignorer'), [['Léa:1', 'Marie:3', 'Paul:1'], 4]);
      egal('la règle retirée, il parle à nouveau', await retirer('JO'), [['Jo:1', 'Léa:1', 'Marie:3', 'Paul:1'], 5]);
      // Un décor supprimé : ses scènes redeviennent des scènes sans décor
      const decor = Number((await p.post('lieux', { nom: 'Cave' })).json.id);
      const sans = async () => (await p.lire('maintenance')).fiabilite.decors.scenes;
      const avant = await sans();
      await p.retirer(`lieux/${decor}`);
      egal('un décor supprimé laisse sa scène sans décor', [avant, await sans()], [2, 3]);
    },

    // Dans un roman ou une BD, la lecture s'appuie sur les fiches et les décors connus : les remplir vaut aussitôt
    async proseTardive() {
      const p = await projet('Prose tardive', 'roman');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1, 'Paul marchait dans la cuisine.\n\n— Personne, dit-il.\n\n— Assez ! cria la mère de Paul.\n\n— Je pars, dis-je.\n');
      const etat = async () => { const f = await p.fiche(id); return [f.qui, JSON.parse(f.stats.stats_json).repliques_par_perso.INCONNU?.nb_repliques || 0, f.lieux]; };
      egal('sans fiche ni décor, personne n\'est reconnu', await etat(), [[], 1, []]);
      const paul = await p.perso('Paul');
      egal('la fiche créée, « dit-il » est à Paul, cité juste avant', await etat(), [['Paul:1'], 0, []]);
      await p.perso('La mère de Paul');
      egal('« cria la mère de Paul » : la fiche de ce nom, pas une mère quelconque', await etat(), [['La mère de Paul:1', 'Paul:1'], 0, []]);
      const decor = Number((await p.post('lieux', { nom: 'La cuisine' })).json.id);
      egal('un décor créé retrouve la scène qui le cite', (await etat())[2], ['La cuisine:present']);
      await p.retirer(`lieux/${decor}`);
      egal('supprimé, il la quitte', (await etat())[2], []);
      await p.post('noms', { nom: 'NARRATEUR', regle: 'ignorer' });
      const avec = (await p.fiche(id)).stats.nb_repliques_total;
      await p.retirer(`noms/${(await p.lire('noms')).regles[0].id}`);
      egal('le narrateur ignoré, puis compté à nouveau', [avec, (await p.fiche(id)).stats.nb_repliques_total], [2, 3]);
      // Une réplique dont le nom vient du sexe de la fiche : « dit-elle » n'a personne tant qu'on ne sait pas qui est une femme
      const autre = await p.episode(sa, 2, 'Il croisa Paul et Marie sur le port, puis la foule les sépara longtemps ce soir-là.\n\n— Enfin, dit-elle.\n');
      const marie = await p.perso('Marie');
      const qui = async () => (await p.fiche(autre)).qui;
      const avant = await qui();
      const f = (await p.lire('personnages')).find(x => Number(x.id) === marie);
      await p.put(`personnages/${marie}`, { ...f, sexe: 'F' });
      egal('« dit-elle » trouve Marie dès que sa fiche dit que c\'est une femme', [avant, await qui()], [['Paul:1'], ['Marie:1']]);
      verifier('la fiche de Paul est intacte', (await p.lire('personnages')).some(x => Number(x.id) === paul && x.prenom === 'Paul'));

      // L'apostrophe courbe, celle de Word, dans les fiches comme dans le texte
      for (const [ici, la] of [['’', "'"], ["'", '’'], ['’', '’']]) {
        const w = await projet(`Apostrophes ${ici}${la}`, 'roman');
        await w.perso(`D${ici}Artagnan`);
        await w.post('lieux', { nom: `L${ici}entrepôt` });
        const f = await w.fiche(await w.episode(await w.saison(1), 1, `D${la}Artagnan entra dans l${la}entrepôt.\n\n— Personne, dit-il.\n`));
        egal(`apostrophe ${ici} dans la fiche, ${la} dans le texte : la même personne, le même décor`, [f.qui, f.lieux], [[`D${ici}Artagnan:1`], [`L${ici}entrepôt:present`]]);
      }

      const bd = await projet('Planches tardives', 'bd');
      const al = await bd.saison(1);
      const pl = await bd.episode(al, 1, 'CASE 1\nLe port, au petit matin.\n\nJo : Salut.\n\nCASE 2\nPlus rien.\n\nMARIE : Tiens.\n');
      await bd.perso('Marie');
      await bd.post('lieux', { nom: 'Le port' });
      egal('BD : le décor créé retrouve la case qui le cite', (await bd.fiche(pl)).lieux, ['Le port:present']);
      await bd.perso('Jo');
      egal('BD : la fiche « Jo » créée, sa bulle est là', (await bd.fiche(pl)).qui, ['Jo:1', 'Marie:1']);
    },

    // Les extraits de « Remplacer » : le contexte tient, même coupé juste à côté d'un accent
    async extraits() {
      const p = await projet('Extraits');
      const sa = await p.saison(1);
      const ids = [];
      for (let n = 0; n < 4; n++) ids.push(await p.episode(sa, n + 1, `INT. SALON - JOUR\n\nPAUL\n${'x'.repeat(n)}${'é'.repeat(60)} avant canapé après ${'é'.repeat(60)}\n`));
      const r = (await p.post('remplacer_serie', { chercher: 'canapé', remplacer: 'fauteuil' })).json;
      const e = r.episodes.flatMap(x => x.extraits);
      verifier('un extrait coupé près d\'un accent garde ce qui l\'entoure', e.length === 4 && e.every(x => /é avant ?$/.test(x.avant) && /^ ?après é/.test(x.apres) && !/\ufffd/.test(x.avant + x.apres)), e);
    },

    // Un script mêle souvent l'apostrophe droite et la courbe, l'espace ordinaire et l'insécable : un mot tapé trouve les deux
    async apostrophes() {
      const p = await projet('Apostrophes');
      const sa = await p.saison(1);
      const texte = "INT. SALON - JOUR\n\nPAUL\nJe vais à l'entrepôt. L’ENTREPÔT, oui. Quoi\u202f?\n\nLÉA\nL’entrepôt ? Quoi ?\n";
      const id = await p.episode(sa, 1, texte);
      await p.put('analyse_notes', { cle: `brouillon:${id}`, valeur: 'À l’entrepôt, puis à l\'entrepôt.' });
      const remplacer = (chercher, par, plus = {}) => p.post('remplacer_serie', { chercher, remplacer: par, ...plus }).then(r => r.json);
      const compte = r => r.episodes.map(e => [e.script, e.brouillon])[0] || null;
      for (const a of ["'", '’']) egal(`« l${a}entrepôt » se trouve quelle que soit l'apostrophe du texte`, compte(await remplacer(`l${a}entrepôt`, 'le port')), [3, 2]);
      egal('« Quoi ? » trouve aussi celui de l\'espace insécable', compte(await remplacer('Quoi ?', 'Hein ?')), [2, 0]);
      egal('changer l\'apostrophe elle-même : seulement les droites', compte(await remplacer("l'entrepôt", 'l’entrepôt')), [1, 1]);
      egal('… ou seulement les courbes, même seules', [compte(await remplacer('’', "'")), compte(await remplacer("'", '’'))], [[2, 1], [1, 1]]);
      const fait = await remplacer("l'entrepôt", "l'usine d'eau", { action: 'appliquer', ids: [id] });
      egal('remplacé : l\'apostrophe suit celle du texte, les capitales aussi', [fait.total, (await p.lire(`episodes/${id}`)).texte_episode], [5, texte.replace("l'entrepôt", "l'usine d'eau").replace('L’ENTREPÔT', 'L’USINE D’EAU').replace('L’entrepôt', 'l’usine d’eau')]);

      const s2 = await p.episode(sa, 2, "INT. PORT - JOUR\n\nDARTAGNAN\nBonjour l'ami, dit Dartagnan. L’ami d'hier\u202f!\n");
      const style = graphies => p.put('analyse_notes', { cle: 'feuille-style', valeur: JSON.stringify({ typo: { apostrophe: true }, graphies }) });
      await style([{ bonne: "D'Artagnan", variantes: ['Dartagnan'] }, { bonne: 'le copain', variantes: ["l'ami"] }]);
      await p.post('feuille_style', { action: 'appliquer', ids: [s2] });
      egal('feuille de style : une graphie avec apostrophe suit la règle des apostrophes, et trouve les deux', (await p.lire(`episodes/${s2}`)).texte_episode, 'INT. PORT - JOUR\n\nD’ARTAGNAN\nBonjour le copain, dit D’Artagnan. le copain d’hier\u202f!\n');
      egal('… et une fois passée, elle ne trouve plus rien', (await p.post('feuille_style', { action: 'apercu' })).json.episodes.filter(e => e.id === s2), []);

      await p.perso('Paul');
      await p.perso('Léa');
      const se = await p.episode(sa, 3, "INT. SALON - JOUR\n\nPAUL\nElle garde l'enfant.\n\nLÉA\nQui garde l’enfant ?\n");
      const secret = (await p.post('secrets', { action: 'creer', texte: 'La garde', mots: ['l’enfant'] })).json;
      const lu = (secret.secrets || (await p.lire('secrets')).secrets)[0];
      verifier('un mot de secret tapé avec l\'apostrophe courbe est entendu dans les répliques', JSON.stringify(secret).includes("garde l'enfant") || JSON.stringify(await p.lire('secrets')).includes("garde l'enfant"), { lu, se });
    },

    // Les façons d'écrire qui parle, comptées pareil à la lecture et à l'export
    async parleurs() {
      const p = await projet('Parleurs');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1, 'INT. SALON - JOUR\n\nPAUL\nUn.\n\nLÉA ^\nDeux.\n\n@McDonald\nTrois.\n\nCOUPERIN\nQuatre.\n\nPAUL (off) : Cinq.\n\nJe précise : rien.\n');
      egal('« LÉA ^ », « @McDonald », « COUPERIN » et « PAUL (off) : » parlent', JSON.parse((await p.fiche(id)).stats.stats_json).nb_repliques_total, 5);
      const f = (await p.lire('ecriture_export&format=fountain')).texte;
      verifier('… et l\'export Fountain les garde', ['PAUL\nUn.', 'LÉA ^\nDeux.', '@McDonald\nTrois.', 'COUPERIN\nQuatre.'].every(x => f.includes(`\n${x}\n`)), f);
    },

    // Donner une saison ne donne pas les notes des autres
    async partage() {
      const p = await projet('Partage');
      const [s1, s2] = [await p.saison(1), await p.saison(2)];
      await p.perso('Paul');
      const [a, b] = [await p.episode(s1, 1, scene('SALON', ['PAUL', 'Un.'])), await p.episode(s2, 1, scene('CAVE', ['PAUL', 'Deux.']))];
      await p.put('analyse_notes', { cle: 'arc:Paul', valeur: JSON.stringify({ [a]: 'ouvert', [`${a}:0`]: 'ouverte', [b]: 'PRIVÉ', [`${b}:0`]: 'PRIVÉE' }) });
      const r = await appel('GET', `projets/exporter&slug=${p.slug}&portee=s1`);
      const zip = path.join(dossier, 'partage.zip');
      fs.writeFileSync(zip, r.octets);
      const arc = execFileSync(php, [...phpRuntimeArgs(php), '-r', '$z = new ZipArchive(); $z->open($argv[1]); $b = $argv[1] . ".db"; file_put_contents($b, $z->getFromName("sitcom.db")); echo (new PDO("sqlite:" . $b))->query("SELECT valeur FROM analyse_notes WHERE cle = \'arc:Paul\'")->fetchColumn();', zip]).toString();
      egal('une saison exportée seule n\'emporte pas l\'arc des autres', Object.values(JSON.parse(arc)).sort(), ['ouvert', 'ouverte']);
    },

    // « Prendre l'autre » : ce qu'il n'a pas rempli ne vide pas ce que j'ai écrit
    // Un chapitre reçu d'un coauteur se lit avec ses fiches et ses décors, reçus en même temps
    async fusionRoman() {
      const lui = await projet('Roman de lui', 'roman');
      const sl = await lui.saison(1);
      await lui.episode(sl, 1, 'Un début.\n');
      await lui.episode(sl, 2, 'Paul entra dans la cuisine.\n\n— Personne, dit-il.\n');
      await lui.perso('Paul');
      await lui.post('lieux', { nom: 'La cuisine' });
      const moi = await projet('Roman de moi', 'roman');
      await moi.episode(await moi.saison(1), 1, 'Un début.\n');
      const recu = await recevoir(lui.slug);
      const bilan = (await appel('POST', 'projets/fusionner', { jeton: recu.jeton, slug: moi.slug, choix: { '1:2': 'la' }, personnages: ['Paul'], lieux: ['La cuisine'] }, moi.slug)).json;
      const id = Number((await moi.lire('episodes')).find(e => Number(e.numero_episode) === 2)?.id);
      const f = await moi.fiche(id);
      egal('roman reçu : Paul parle, et la scène est dans la cuisine', [bilan.ajoutes, f.qui, f.lieux], [1, ['Paul:1'], ['La cuisine:present']]);
    },

    async fusion() {
      const lui = await projet('Coauteur'), moi = await projet('Fusion');
      const [sl, sm] = [await lui.saison(1), await moi.saison(1)];
      await lui.perso('Zoé'); await lui.post('lieux', { nom: 'Cave' });
      await lui.episode(sl, 1, scene('SALON', ['ZOÉ', 'La sienne.']), { titre: 'Le sien', date_diege: '2024-03-02' });
      const id = await moi.episode(sm, 1, scene('SALON', ['PAUL', 'La mienne.']), { titre: 'Le mien', resume: 'Mon résumé', date_diege: '2024-01-01' });
      const autre = await moi.episode(sm, 2, scene('CAVE', ['ZOÉ', 'Déjà là.']));
      const recu = await recevoir(lui.slug);
      const bilan = (await appel('POST', 'projets/fusionner', { jeton: recu.jeton, slug: moi.slug, choix: { '1:1': 'la' }, personnages: ['Zoé'], lieux: ['Cave'] }, moi.slug)).json;
      const e = await moi.lire(`episodes/${id}`);
      egal('fusion : son titre et sa date arrivent, mon résumé reste', [bilan.remplaces, e.titre, e.resume, e.date_diege], [1, 'Le sien', 'Mon résumé', '2024-03-02']);
      egal('… la Frise montre la même date', (await moi.lire('frise')).find(x => Number(x.id) === id)?.plages_temporelles?.find(x => x.importance === 'principal')?.date ?? '2024-03-02', '2024-03-02');
      egal('… une copie du projet d\'avant est gardée', moi.copies(), 1);
      egal('… et mes autres épisodes connaissent la fiche et le lieu ajoutés', await moi.fiche(autre).then(f => [f.lieux, f.qui]), [['Cave:present'], ['Zoé:1']]);
    },

    // Un projet écrit avec une version qui ne voyait pas « INT/EXT. » : à la première ouverture, tout suit sa scène
    async miseAJour() {
      const p = await projet('Ancien', 'serie', { storyboard: true });
      const sa = await p.saison(1);
      const pierre = await p.perso('Paul');
      const id = await p.episode(sa, 1, 'INT. SALON - JOUR\n\nPAUL\nLe début.\n\nINT/EXT. VOITURE - NUIT\n\nMARIE\nLe milieu.\n\nINT. CAVE - NUIT\n\nPAUL\nLa fin.\n');
      await p.put(`personnages/${pierre}`, { prenom: 'Pierre', est_principal: 2 });
      // L'ancienne lecture comptait deux scènes : la cave était la deuxième
      await p.post('ecriture_sb', { action: 'enregistrer', episode_id: id, scene: 2, d: { valeur: 'PM', note: 'Dans la cave' } });
      await p.put('analyse_notes', { cle: `intrigue:${id}:1`, valeur: 'B' });
      await p.put('analyse_notes', { cle: 'arc:Pierre', valeur: JSON.stringify({ [`${id}:1`]: 'Il descend' }) });
      p.base("$d->exec(\"DELETE FROM app_meta WHERE key = 'lecture'\");");
      await Promise.all([1, 2, 3].map(() => p.lire('episodes')));
      const notes = await p.lire('analyse_notes');
      egal('mise à jour : le plan, l\'intrigue et l\'arc de la cave restent à la cave', [p.base("echo $d->query('SELECT scene FROM storyboard_plans')->fetchColumn();"), Object.keys(notes).filter(k => k.startsWith('intrigue:')), Object.keys(JSON.parse(notes['arc:Pierre']))], ['3', [`intrigue:${id}:2`], [`${id}:2`]]);
      egal('… une seule copie du projet d\'avant, même pour trois demandes à la fois', p.copies(), 1);
      egal('… et la fiche renommée garde ses répliques', (await p.fiche(id)).qui, ['Pierre:2']);

      // Un script et un brouillon gardés avant avec les fins de ligne d'un autre logiciel : un saut de page devant un en-tête le cachait
      const q = await projet('Autre logiciel', 'serie', { storyboard: true });
      const autre = await q.episode(await q.saison(1), 1, scene('SALON', ['PAUL', 'Un.']) + scene('RUE', ['MARIE', 'Deux.']) + scene('CAVE', ['PAUL', 'Trois.']));
      await q.post('ecriture_sb', { action: 'enregistrer', episode_id: autre, scene: 2, d: { valeur: 'PM', note: 'Dans la cave' } });
      await q.put('analyse_notes', { cle: `brouillon:${autre}`, valeur: 'PAUL\u2028Bonjour.' });
      q.base(`$t = $d->query('SELECT texte_episode FROM episodes')->fetchColumn(); $d->prepare('UPDATE episodes SET texte_episode = ?')->execute([str_replace(['INT. RUE', 'MARIE'], ["\\fINT. RUE", "MARIE\\u{200B}"], $t)]); $d->exec("DELETE FROM app_meta WHERE key = 'lecture'");`);
      const d = await q.lire(`ecriture_sb&episode_id=${autre}`);
      const garde = await q.fiche(autre);
      egal('… un script aux sauts de page d\'un PDF retrouve sa scène cachée, et le plan reste à la cave', [d.scenes.map(x => x.slug), d.plans.map(x => x.scene), JSON.parse(garde.stats.stats_json).nb_repliques_total],
        [['INT. SALON - JOUR', 'INT. RUE - JOUR', 'INT. CAVE - JOUR'], [3], 3]);
      egal('… un brouillon collé depuis Pages retrouve ses lignes', (await q.lire('analyse_notes'))[`brouillon:${autre}`], 'PAUL\nBonjour.');
    },

    async dialogues() {
      const p = await projet('Dialogues');
      const sa = await p.saison(1);
      const cas = {
        'nom et deux-points': ['PAUL: Bonjour toi.\n\nMARIE: Salut.\n', 2, 3],
        'didascalie seule sous le nom': ['PAUL\n(il rit)\nBonjour toi.\n\nMARIE\nSalut.\n', 2, 3],
        'une réplique qui vaut zéro': ['PAUL\n0\n\nMARIE\nSalut.\n', 2, 2],
        'une réplique en capitales': ['PAUL\nNON !\n', 1, 1],
        'une réplique coupée par « suite »': ['PAUL\nBonjour toi.\n\nMARIE\nSalut.\n\nPAUL (SUITE)\nEncore.\n', 3, 4],
        'sans aucun en-tête de scène': ['PAUL\nBonjour toi.\n\nMARIE\nSalut.\n', 2, 3],
      };
      let n = 0;
      for (const [nom, [texte, repliques, mots]] of Object.entries(cas)) {
        const st = JSON.parse((await p.fiche(await p.episode(sa, ++n, (nom.startsWith('sans') ? '' : 'INT. SALON - JOUR\n\n') + texte))).stats.stats_json);
        egal(`dialogue, ${nom} : répliques et mots`, [st.nb_repliques_total, st.nb_mots], [repliques, mots]);
      }
    },

    async renommages() {
      const p = await projet('Renommages');
      const sa = await p.saison(1);
      const nina = await p.perso('Nina');
      await p.perso('Paul');
      const e1 = await p.episode(sa, 1, scene('SALON', ['NINA', 'Le trésor est là.'], ['PAUL', 'Ah.']));
      const e2 = await p.episode(sa, 2, scene('SALON', ['NINA', 'Oui.'], ['PAUL', 'Bon.']));
      await p.post('secrets', { action: 'creer', texte: 'Le trésor', mots: ['trésor'] });
      const secret = (await p.lire('secrets')).secrets[0].id;
      await p.post('secrets', { action: 'savoir', id: secret, nom: 'Nina', quand: 'depart' });
      await p.put(`personnages/${nina}`, { prenom: 'Clara', est_principal: 2 });
      egal('une fiche renommée garde ce que le personnage sait', Object.keys((await p.lire('secrets')).secrets[0].savent), ['Clara']);
      // La saison change de numéro : tout suit
      await p.put(`saisons/${sa}`, { numero: 4 });
      const saisons = await p.lire('saisons');
      egal('changer seulement le numéro d\'une saison garde son nom et sa couleur', [saisons[0].numero, saisons[0].nom], [4, 'Saison 1']);
      egal('… et l\'analyse la suit', (await p.lire('analyse_data')).eps.map(e => e.sa), [4, 4]);
      // Un thème renommé
      const theme = Number((await p.post('themes', { nom: 'Amour', couleur: '#ff0000' })).json.id);
      await p.put(`episodes/${e1}`, { ...(await p.lire(`episodes/${e1}`)), themes: [{ theme_id: theme, intensite: 3 }] });
      await p.put(`themes/${theme}`, { nom: 'Haine', couleur: '#00ff00' });
      egal('un thème renommé l\'est aussi dans l\'analyse', (await p.lire('analyse_data')).themes.map(t => t.n), ['Haine']);
      // Un épisode supprimé : le reste tient debout
      await p.retirer(`episodes/${e2}`);
      egal('un épisode supprimé disparaît des comptes', [(await p.lire('analyse_data')).eps.length, (await p.lire('graphe')).episodes.length], [1, 1]);
    },

    // Une fiche enregistrée ne décide que de ce qu'elle dit
    async fiche() {
      const p = await projet('Fiche');
      const sa = await p.saison(1);
      const paul = await p.perso('Paul'), marie = await p.perso('Marie');
      await p.post('lieux', { nom: 'Salon' });
      const id = await p.episode(sa, 1, scene('SALON', ['PAUL', 'Un.'], ['PAUL', 'Deux.']));
      const f = await p.lire(`episodes/${id}`);
      await p.put(`episodes/${id}`, { ...f, titre: 'Neuf', personnages: [{ personnage_id: paul, present: 1 }, { personnage_id: marie, present: 1 }] });
      egal('ajouter un personnage muet garde les répliques comptées des autres', (await p.fiche(id)).qui, ['Marie:0', 'Paul:2']);
      // Ce que la fiche donne à lire se renvoie tel quel
      await p.put(`episodes/${id}`, { ...(await p.lire(`episodes/${id}`)), lieux_autres: 'La plage, Le port' });
      await p.put(`episodes/${id}`, await p.lire(`episodes/${id}`));
      egal('les autres lieux, lus puis renvoyés, ne changent pas', (await p.lire(`episodes/${id}`)).lieux_autres.map(l => l.description), ['La plage', 'Le port']);
      const sans = { ...(await p.lire(`episodes/${id}`)) };
      for (const k of ['personnages', 'lieux', 'themes']) delete sans[k];
      await p.put(`episodes/${id}`, { ...sans, titre: 'Encore' });
      egal('une fiche qui ne parle ni des personnages ni des lieux les laisse', await p.fiche(id).then(x => [x.lieux, x.qui]), [['Salon:present'], ['Marie:0', 'Paul:2']]);
    },

    // Les notes de l'écriture, écrites depuis deux fenêtres
    async notes() {
      const p = await projet('Notes');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1);
      const note = (cle, valeur, avant) => p.put('analyse_notes', avant === undefined ? { cle, valeur } : { cle, valeur, avant }).then(r => r.json);
      await note('checklist:1', '["a"]');
      const refus = await note('checklist:1', '["b"]', '');
      egal('une note changée ailleurs n\'est pas écrasée : l\'app reçoit l\'autre', [refus.ok, refus.ailleurs, (await p.lire('analyse_notes'))['checklist:1']], [false, '["a"]', '["a"]']);
      egal('… et passe quand le point de départ est le bon', (await note('checklist:1', '["b"]', '["a"]')).ok, true);
      egal('une note qui vaut « 0 » n\'est pas une note vide', [(await note('budget:jours', '0')).ok, (await note('budget:jours', '3', '')).ailleurs], [true, '0']);
      const cle = `brouillon:${id}`;
      await note(cle, 'Le texte de l\'autre fenêtre.');
      const b = await note(cle, 'Le mien.', '');
      const versions = await p.lire(`ecriture_versions&episode=${id}`);
      verifier('un brouillon écrit dans deux fenêtres : le mien passe, l\'autre reste dans les Versions', b.ok !== false && b.version === true && (await p.lire('analyse_notes'))[cle] === 'Le mien.' && versions.some(v => /autre fenêtre/.test(v.motif)), [b, versions]);
    },

    async theatre() {
      const p = await projet('Piece', 'theatre');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1, 'LOU. — Hélas.\nPersonne ne vient.\n\nMARIE, à part. — Tant mieux.\n\n(Lou sort.)\n');
      const st = JSON.parse((await p.fiche(id)).stats.stats_json);
      egal('théâtre : deux répliques, la didascalie du nom n\'est pas un nom', Object.keys(st.repliques_par_perso).sort(), ['LOU', 'MARIE']);
      const id2 = await p.episode(sa, 2, 'LÉA (souriant) : Entrez.\nM. JOURDAIN. — Merci.\nGARDE 1 : Halte !\n/*\nPAUL. — Coupé.\n*/\nLÉA. — Il est tard : partons.\n');
      egal('théâtre : « LÉA (souriant) : », « M. JOURDAIN. — », « GARDE 1 : », et une réplique mise de côté', Object.entries(JSON.parse((await p.fiche(id2)).stats.stats_json).repliques_par_perso).map(([n, x]) => `${n}:${x.nb_repliques}`).sort(), ['GARDE 1:1', 'LÉA:2', 'M. JOURDAIN:1']);
    },

    async pub() {
      const p = await projet('Campagne', 'pub');
      const sa = await p.saison(1);
      const id = await p.episode(sa, 1, 'IMAGE : Une rue au matin (3 s)\nVO : Un deux trois.\n\nIMAGE : Un café. (5 s)\nSON : klaxon\n');
      const st = JSON.parse((await p.fiche(id)).stats.stats_json);
      verifier('pub : « IMAGE » et « SON » ne sont pas des personnages', !Object.keys(st.repliques_par_perso).some(n => /IMAGE|SON$/.test(n)), st);
    },

    // Un brouillon lu pendant la frappe donne les chiffres du script validé, et toutes les vues comptent les mêmes répliques
    async brouillon() {
      const exemples = JSON.parse(JSON.stringify(vm.runInNewContext(`${fs.readFileSync(path.resolve(__dirname, '../assets/js/ecriture.js'), 'utf8').match(/^const BROUILLON_EXEMPLE = \{[\s\S]*?^\};/m)[0]}\nBROUILLON_EXEMPLE`)));
      const textes = {
        serie: 'INT. SALON - JOUR\n\nPAUL\n\nBonjour toi.\n\nLA DAME DU TROISIÈME\nIl est tard, non ?\n\nLE LENDEMAIN\n\nPAUL ET LÉA (OFF) ^\nOn arrive !\n\nGARDE 1 : Halte !\n\nFONDU AU NOIR.\n',
        theatre: 'PAUL, LÉA\n\nPAUL. — Bonjour toi.\nNON\nJe reste.\n\nNOIR.\n\nLÉA, à part. — Il est tard.\n\nLE COMTE DE LA TOUR\nEntrez donc !\n',
        roman: 'Paul entra.\n\n— Bonjour toi, dit Paul.\n\n— Il est tard, répondit Léa.\n\n« Entrez donc ! » cria la concierge.\n',
        bd: 'CASE 1\nLa cuisine.\nPAUL (off) : NON !\nLÉA : Il est tard.\nSFX : CLAC\n\nCASE 2\nDÉCOR : un salon.\nGARDE 1 : Halte !\nPAUL ET LÉA : On arrive !\n',
        pub: 'PLAN 1\nIMAGE : Une cuisine\nPAUL : ATTENTION !\nVO FEMME (douce) : Il est tard.\n\nPLAN 2\nPACKSHOT : le produit\nSLOGAN : Le goût du vrai.\nLE GARDE : Halte !\n',
        jeu: 'LIEU : La cuisine\nCe que le joueur découvre.\nPAUL (inquiet) : FIN de partie !\n>> Bonjour\nGarde 1 : Halte !\nINDICE : sous le tapis\nLÉA : Il est tard.\n',
      };
      const attendus = { serie: { PAUL: 2, 'LA DAME DU TROISIÈME': 1, LÉA: 1, 'GARDE 1': 1 }, theatre: { PAUL: 1, LÉA: 1, 'LE COMTE DE LA TOUR': 1 }, roman: { PAUL: 1, LÉA: 1, CONCIERGE: 1 }, bd: { PAUL: 2, LÉA: 2, 'GARDE 1': 1 }, pub: { PAUL: 1, 'VOIX OFF FEMME': 1, 'LE GARDE': 1 }, jeu: { PAUL: 1, JOUEUR: 1, 'GARDE 1': 1, LÉA: 1 } };
      const trier = o => Object.fromEntries(Object.entries(o).sort(([a], [b]) => (a < b ? -1 : 1)));
      for (const [type, texte] of Object.entries(textes)) {
        const p = await projet(`Brouillon ${type}`, type);
        await p.perso('Paul'); await p.perso('Léa');
        const lu = (await p.post('ecriture_lire', { texte })).json;
        const id = await p.episode(await p.saison(1), 1, texte);
        const st = JSON.parse((await p.fiche(id)).stats.stats_json);
        const qui = l => trier(l.reduce((o, [n, k]) => ({ ...o, [n.toUpperCase().replace(/^LA CONCIERGE$/, 'CONCIERGE')]: k }), {}));
        egal(`${type} : qui parle dans le brouillon`, qui(lu.parleurs.map(x => [x.n, x.repliques])), trier(attendus[type]));
        egal(`${type} : … et dans le script validé, avec les mêmes totaux`, [qui(Object.entries(st.repliques_par_perso).map(([n, x]) => [n, x.nb_repliques])), st.nb_mots, st.nb_repliques_total], [trier(attendus[type]), lu.mots, lu.repliques]);
        const e = (await p.lire('analyse_data')).eps[0];
        egal(`${type} : … et dans « Voix »`, qui(Object.entries(e.vr).map(([n, x]) => [n, x[0]])), trier(Object.fromEntries(Object.entries(attendus[type]).filter(([n]) => ['PAUL', 'LÉA'].includes(n)))));
        const exemple = (await p.post('ecriture_lire', { texte: exemples[type] })).json;
        verifier(`${type} : l'exemple montré dans un brouillon vide se lit comme il est écrit`, type === 'roman' ? exemple.repliques === 1 : exemple.parleurs.some(x => /^paul/i.test(x.n)), exemple.parleurs);
      }
      const f = await projet('Longs noms');
      const sa = await f.saison(1);
      const id = await f.episode(sa, 1, 'INT. RUE - NUIT\n\nLA NUIT TOMBE SUR LA VILLE\n\nPersonne ne bouge.\n\nLÉA\nLA DAME DU TROISIÈME\nParle plus fort.\n');
      egal('série : une didascalie en capitales n\'est pas un nom, et ce qui se dit en capitales reste dit', Object.entries(JSON.parse((await f.fiche(id)).stats.stats_json).repliques_par_perso).map(([n, x]) => [n, x.nb_repliques]), [['LÉA', 1]]);
      const r = await f.perso('Nina', '', { nom_affichage: 'La vieille dame' });
      egal('une fiche qui n\'a pas encore parlé, ou un nom gardé, n\'est pas un nom inconnu', (await f.post('ecriture_lire', { texte: 'INT. RUE - NUIT\n\nNINA\nOui.\n\nLA VIEILLE DAME\nNon.\n\nZOÉ\nBien.\n' })).json.parleurs.map(x => [x.n, x.connu, x.repliques]).sort(), [['Nina', true, 2], ['Zoé', false, 1]]);
      verifier('… et la fiche existe', r > 0);
    },

    // Config → Noms détectés, dans chaque type : un nom rattaché à une fiche parle pour elle, un nom écarté ne parle plus, un nom gardé parle
    async regles() {
      const deux = (a, b) => [a('LA VIEILLE', 'Un.'), b('LA VIEILLE', 'Deux.'), a('LE CORBEAU', 'Trois.'), a('DÉCOR', 'Quatre.'), a('MARIE', 'Cinq.')].join('\n\n');
      const colle = (n, t) => `${n}\n${t}`, devant = (n, t) => `${n} : ${t}`, tiret = (n, t) => `${n}. — ${t}`;
      const textes = { serie: `INT. SALON - JOUR\n\n${deux(colle, devant)}\n`, film: `INT. SALON - JOUR\n\n${deux(colle, devant)}\n`, theatre: `${deux(colle, tiret)}\n`, bd: `CASE 1\nUn salon.\n${deux(devant, devant)}\n`, pub: `PLAN 1\nIMAGE : Un salon\n${deux(devant, devant)}\n`, jeu: `LIEU : Le salon\nUne pièce.\n${deux(devant, devant)}\n` };
      for (const [type, texte] of Object.entries(textes)) {
        const p = await projet(`Regles ${type}`, type);
        const marie = await p.perso('Marie');
        const id = await p.episode(await p.saison(1), 1, texte);
        const qui = async () => Object.entries(JSON.parse((await p.fiche(id)).stats.stats_json).repliques_par_perso).map(([n, x]) => [n.toUpperCase(), x.nb_repliques]).sort();
        const avant = Object.fromEntries(await qui());
        await p.post('noms', { nom: 'LA VIEILLE', regle: 'alias', personnage_id: marie });
        await p.post('noms', { nom: 'LE CORBEAU', regle: 'ignorer' });
        await p.post('noms', { nom: 'DÉCOR', regle: 'garder' });
        const apres = Object.fromEntries(await qui());
        egal(`${type} : un nom rattaché, un nom écarté, un nom gardé`, [avant['LA VIEILLE'], avant['LE CORBEAU'], apres['LE CORBEAU'], apres.DÉCOR], [2, 1, undefined, 1]);
        egal(`${type} : … et sa fiche compte les répliques de ses deux noms`, Object.entries((await p.lire('analyse_data')).eps[0].vr).map(([n, x]) => [n, x[0]]), [['Marie', 3]]);
      }
    },

    // Une pièce tapée avec ses noms en minuscules se lit comme en capitales
    async minuscules() {
      const p = await projet('Minuscules', 'theatre');
      await p.perso('Paul');
      const sa = await p.saison(1);
      const qui = async t => (await p.post('ecriture_lire', { texte: t })).json.parleurs.map(x => [x.n.replace('Garde', 'garde'), x.repliques, x.connu]).sort();
      const attendu = [['Le garde', 2, false], ['Marie', 1, false], ['Paul', 2, true]];
      const texte = 'Paul, Marie, Le garde.\n\nPaul. — Bonjour toi.\nJAMAIS\nPlus jamais.\n\nMarie, à part. — Il est tard.\n\nLe garde : Halte !\n\nPaul (bas) : Il sort.\n\nIl sort. — Silence.\n\nPaul. Il entre.\n\nLe garde\nHalte !\n';
      egal('« Paul. — », « Marie, à part. — », « Le garde : », et « Le garde » au-dessus de sa réplique', await qui(texte), attendu);
      const id = await p.episode(sa, 1, texte);
      egal('… les mêmes dans la pièce enregistrée', Object.entries(JSON.parse((await p.fiche(id)).stats.stats_json).repliques_par_perso).map(([n, x]) => [n, x.nb_repliques]).sort(), attendu.map(x => x.slice(0, 2)));
      egal('… et le Séquencier, les entrées et sorties les ont en scène', (await p.lire('ecriture_theatre')).actes?.[0]?.scenes?.[0]?.presents?.sort(), ['Le garde', 'Marie', 'Paul']);
      egal('la liste des personnages décrit : personne n\'y parle, et ses noms sont connus', await qui('Personnages\n\nPaul : un jeune homme\nLa voisine, veuve\n\nPaul : Bonjour.\n\nLa voisine : Salut.\n').then(l => l.map(x => x.slice(0, 2))), [['La Voisine', 1], ['Paul', 1]]);
      egal('… en capitales aussi', await qui('PERSONNAGES\nPAUL : un jeune homme\nMARIE : sa sœur\n\nPAUL. — Bonjour.\n').then(l => l.map(x => x.slice(0, 2))), [['Paul', 1]]);
      egal('dans une pièce aux noms en capitales, « Paul : un jeune homme » reste une description', await qui('Paul : un jeune homme\nMarie : sa sœur\n\nPAUL. — Bonjour.\n\nMARIE. — Salut.\n\nPAUL. — Oui.\n').then(l => l.map(x => x.slice(0, 2))), [['Marie', 1], ['Paul', 2]]);
    },

    // « Qui parle ? », les registres, les objets oubliés et les absences, dans chaque type de projet
    async vues() {
      const dit = ['Je ne sais pas encore si tu viendras avec nous demain matin.', 'Tu as pris la clé du grenier sans me le dire hier soir.', 'Il faut que tu parles à ta tante avant la fin de la semaine.', 'On ne peut pas laisser le chien tout seul dans la maison.'];
      const repond = ['Vous devriez lui écrire une lettre, elle attend votre réponse depuis longtemps.', 'Vous savez bien que je ne supporte pas ce bruit le soir.', 'Prenez la voiture, vous arriverez avant la nuit si vous partez maintenant.', 'Vous avez tout compris à cette histoire, et moi non plus.'];
      const paires = k => [...dit, ...dit].map((a, i) => [dit[(i + k) % 4], repond[(i + k) % 4]]);
      const objet = k => (k === 1 ? 'BOUSSOLE' : 'nappe');
      const textes = {
        serie: k => `INT. SALON - JOUR\n\nUne ${objet(k)} sur la table du salon.\n\n${paires(k).map(([a, b]) => `PAUL\n${a}\n\nMARIE\n${b}`).join('\n\n')}\n`,
        theatre: k => `(Une ${objet(k)} sur la table du salon.)\n\n${paires(k).map(([a, b]) => `PAUL. — ${a}\n\nMARIE, à part. — ${b}`).join('\n\n')}\n`,
        roman: k => `Une boussole brille.\n\n${paires(k).map(([a, b]) => `— ${a.replace('.', ',')} dit Paul.\n\n— ${b.replace(/\.$/, ',')} répondit Marie.`).join('\n\n')}\n`,
        bd: k => `${paires(k).map(([a, b], i) => `CASE ${i + 1}\nUne ${objet(k)} sur la table du salon.\nPAUL : ${a}\nMARIE : ${b}`).join('\n\n')}\n`,
        pub: k => `${paires(k).map(([a, b], i) => `PLAN ${i + 1}\nIMAGE : Une ${objet(k)} sur la table du salon.\nPAUL : ${a}\nMARIE : ${b}`).join('\n\n')}\n`,
        jeu: k => `LIEU : Le salon\nUne ${objet(k)} sur la table du salon.\n${paires(k).map(([a, b]) => `PAUL : ${a}\nMARIE : ${b}`).join('\n')}\n`,
      };
      for (const [type, texte] of Object.entries(textes)) {
        const p = await projet(`Vues ${type}`, type);
        await p.perso('Paul'); await p.perso('Marie');
        const sa = await p.saison(1);
        for (const k of [1, 2, 3, 4]) await p.episode(sa, k, texte(k));
        const [aveugle, registres, objets] = [await p.lire('aveugle&n=5'), await p.lire('registres'), await p.lire('objets_oublies')];
        egal(`${type} : « Qui parle ? » a les trente-deux répliques de chacun`, aveugle.disponibles.map(x => [x.nom, x.repliques]).sort(), [['Marie', 32], ['Paul', 32]]);
        egal(`${type} : l'un tutoie, l'autre vouvoie`, registres.personnages.map(x => [x.nom, x.tu > x.vous]).sort(), [['Marie', false], ['Paul', true]]);
        if (type !== 'roman') verifier(`${type} : la boussole du début est un objet oublié`, objets.objets.some(o => /boussole/i.test(o.mot || o.nom || o.objet || '')), objets.objets);
      }
    },

    // Les expressions qui reviennent d'un épisode à l'autre : la recherche rapide trouve ce que trouverait un décompte complet, et tient en peu de mémoire
    async expressions() {
      const debut = `define('PROJET_TYPE', 'serie'); define('PROJET_ROMAN', false); require $argv[1] . '/db.php'; foreach (glob($argv[1] . '/*.php') as $f) if (!in_array(basename($f), ['index.php', 'db.php'], true)) require_once $f; mt_srand(7);
        $texte = function (int $episodes, int $lignes, int $mots) { $l = []; for ($e = 1; $e <= $episodes; $e++) for ($k = 0; $k < $lignes; $k++) { $t = []; for ($m = 0, $n = mt_rand(1, 16); $m < $n; $m++) { $x = mt_rand(0, $mots); $t[] = ['on', 'argile', 'umeur', 'er'][$x % 4] . chr(97 + $x % 26) . chr(97 + intdiv($x, 26) % 26) . chr(97 + intdiv($x, 676)); } $l[] = [$e, 'Paul', count($t), implode(' ', $t)]; } return $l; };`;
      const lancer = (memoire, code) => execFileSync(php, [...phpRuntimeArgs(php), '-d', `memory_limit=${memoire}`, '-r', debut + code, path.resolve(__dirname, '../api')], { maxBuffer: 1e8 }).toString();
      const [rapide, complet] = JSON.parse(lancer('1024M', `$l = $texte(14, 60, 9); $stop = array_flip(explode(' ', ANALYSE_VOIX_STOP)); $eps = [];
        foreach ($l as [$e, , , $p]) { $m = explode(' ', $p); for ($t = 3; $t <= 6; $t++) for ($i = 0; $i + $t <= count($m); $i++) $eps[implode(' ', array_slice($m, $i, $t))][$e] = true; }
        $s = []; foreach ($eps as $x => $e) if (count($e) >= ANALYSE_EXPRESSIONS_EPISODES_MIN && array_filter(explode(' ', $x), fn($m) => mb_strlen($m) >= 4 && !isset($stop[$m]))) $s[$x] = count($e) * count(explode(' ', $x)); arsort($s);
        $r = []; foreach (array_keys($s) as $x) { foreach ($r as $a) if (str_contains(" $a ", " $x ") || str_contains(" $x ", " $a ")) continue 2; $r[] = $x; if (count($r) >= ANALYSE_EXPRESSIONS_MAX) break; }
        echo json_encode([detecterExpressions($l), $r]);`));
      egal('expressions : les mêmes, dans le même ordre', rapide, complet);
      verifier('… et il y en a', rapide.length > 5, rapide.length);
      verifier('un million de mots tient en 512 Mo', /^\d+$/.test(lancer('512M', 'echo count(detecterExpressions($texte(300, 400, 9000)));')));
    },

    // Le tableau de liège d'un spot : ses plans sont des cartes ; déplacés, ils se renumérotent et leurs notes suivent
    async liege() {
      const p = await projet('Liege', 'pub');
      const id = await p.episode(await p.saison(1), 1, 'PLAN 1\nIMAGE : La cuisine\nPAUL : Un.\n\nPLAN 2\nIMAGE : La rue\nVO : Deux.\n\nPLAN 3\nIMAGE : Le produit\nVO : Trois.\n');
      const cartes = await p.lire(`ecriture_liege&ids=${id}`);
      egal('un spot : une carte par plan', cartes.length, 3);
      await p.put('analyse_notes', { cle: `liege:${cartes[2].h}`, valeur: '{"c":"rouge"}' });
      const [a, b, c] = cartes;
      const r = (await p.post('ecriture_liege', { ordre: [c, a, b].map(x => [id, x.k, x.e, x.h]) })).json;
      const texte = (await p.lire(`episodes/${id}`)).texte_episode;
      verifier('le dernier plan passe en tête, et les plans se renumérotent', r.ok !== false && !r.error && /^PLAN 1\nIMAGE : Le produit[\s\S]*PLAN 2\nIMAGE : La cuisine[\s\S]*PLAN 3\nIMAGE : La rue/.test(texte), [r, texte]);
      const apres = await p.lire(`ecriture_liege&ids=${id}`);
      const notes = await p.lire('analyse_notes');
      egal('la note de la carte a suivi son plan', apres.map(x => (notes[`liege:${x.h}`] || notes[`liege:${x.h0}`] ? 1 : 0)), [1, 0, 0]);
    },

    // Une action groupée se raconte avec les mots de l'auteur : jamais une colonne ni un numéro interne
    async lots() {
      const p = await projet('Lots');
      const sa = await p.saison(2), a = await p.episode(sa, 1, '', { titre: 'Le départ' }), b = await p.episode(sa, 2, '', { titre: '' }), qui = await p.perso('Paul', 'Martin');
      const lot = async (...operations) => (await p.post('batch', { episode_ids: [a, b], operations })).json;
      const r = await lot({ type: 'champ_simple', champ: 'jet', valeur: 'Terminé' }, { type: 'ajouter_personnage', personnage_id: qui }, { type: 'champ_simple', champ: 'date_diege', valeur: '2001-02-31' },
        { type: 'creer_episodes', saison_id: sa, ep_debut: 2, ep_fin: 4 }, { type: 'pages_individuelles', valeurs: [{ episode_id: a, nb_pages: 12 }, { episode_id: b, nb_pages: 0 }] });
      egal('lots : le bandeau nomme le champ et la fiche', r.resultats, ['Jet : 2 épisodes mis à jour', 'Personnage « Paul Martin » ajouté à 2 épisodes', '2 épisodes créés (1 existait déjà)', 'Pages : 1 épisode mis à jour']);
      egal('lots : ce qui est refusé est dit', r.erreurs, ["Cette date n'existe pas."]);
      const journal = async champ => (await p.lire('journal')).filter(l => l.champ === champ).map(l => l.entite_label).sort();
      egal('lots : le Journal cite le titre, ou le code d\'un épisode sans titre', await journal('Jet'), ['Le départ', 'S2E02']);
      p.base(`foreach ([${a}, 99999] as $id) $d->exec("INSERT INTO journal (action, categorie, entite_label, champ, description) VALUES ('update', 'episodes', 'Épisode #$id', 'etat_episode', 'Batch')");`);
      egal('lots : une ligne d\'avant la 0.1.2 dit aussi de quel épisode elle parle', await journal('etat_episode'), ['Le départ', 'Épisode supprimé depuis']);
      // Deux fenêtres ouvertes : ce qu'une demande ne cite pas ne bouge pas
      const lieu = Number((await p.post('lieux', { nom: 'Cuisine', description: 'Carrelage vert' })).json.id), theme = Number((await p.post('themes', { nom: 'Deuil', description: 'Au long cours', couleur: '#aa3300' })).json.id);
      await p.put(`lieux/${lieu}`, { est_principal: 1 });
      await p.put(`lieux/${lieu}`, { premiere_apparition_episode_id: a });
      await p.put(`themes/${theme}`, { description: 'Tout le livre' });
      const [l, t] = [await p.lire(`lieux/${lieu}`), await p.lire(`themes/${theme}`)];
      egal('lieux et thèmes : une demande partielle garde le reste', [l.nom, l.description, Number(l.est_principal), Number(l.premiere_apparition_episode_id), t.nom, t.description, t.couleur], ['Cuisine', 'Carrelage vert', 1, a, 'Deuil', 'Tout le livre', '#aa3300']);
      p.base(`foreach ([${a}, 99999] as $id) $d->exec("INSERT INTO journal (action, categorie, entite_label, champ, valeur_avant, valeur_apres, description) VALUES ('update', 'lieux', 'Cuisine $id', 'Première apparition', '', '$id', 'Lieu')");`);
      egal('lieux : le Journal dit de quel épisode il s\'agit, pas son numéro interne', (await p.lire('journal')).filter(x => x.champ === 'Première apparition').map(x => x.valeur_apres).sort(), ['Le départ', 'Épisode supprimé depuis']);
      const finis = async () => (await p.lire('analyse_data')).eps.map(e => e.fin);
      egal('lots : un épisode « Terminé » compte parmi les finis', await finis(), [1, 1, 0, 0]);
      await lot({ type: 'champ_simple', champ: 'jet', valeur: 'Final' });
      egal('… un ancien « Final » aussi', await finis(), [1, 1, 0, 0]);
    },
    async roman() {
      const p = await projet('Roman', 'roman');
      const sa = await p.saison(1);
      await p.perso('Paul'); await p.perso('Lou');
      await p.episode(sa, 1, 'La voiture du voisin vert gara le long du sentier. Ils aiment, ils dorment, ils ferment.\n\nPaul se perdit dans les yeux bleus de Lou.\n');
      const ch = (await p.lire('roman_sens')).chapitres[0];
      egal('roman : « aiment » et « ferment » ne sont pas des adverbes', ch.adverbes, 0);
      // Dix mots, dont « rouge » deux fois, « bruits », « odeur » et « lentement » : un même mot compte à chaque fois, dans chaque chapitre
      for (const n of [2, 3]) await p.episode(sa, n, 'La porte rouge. Un mur rouge. Bruits, odeur, lentement ici.\n');
      egal('roman : les cinq sens et les adverbes, pour mille mots', (await p.lire('roman_sens')).chapitres.slice(1).map(c => [c.mots, ...Object.values(c.sens), c.adverbes]), [[10, 200, 100, 100, 0, 0, 100], [10, 200, 100, 100, 0, 0, 100]]);
      verifier('roman : les yeux de l\'une ne sont pas ceux de l\'autre', !(await p.lire('portraits')).personnages.some(x => x.contradictions.length));
    },
  };

  try {
    // Trois sujets à la fois : trois serveurs PHP. « node electron/test-calculs.js foule » n'en lance qu'un
    const seuls = process.argv.slice(2);
    const file = Object.entries(sujets).filter(([nom]) => !seuls.length || seuls.includes(nom));
    await Promise.all([1, 2, 3].map(async () => {
      for (let x = file.shift(); x; x = file.shift()) await x[1]().catch(e => verifier(`${x[0]} : le test va au bout`, false, e.message));
    }));
    const journal = fs.existsSync(path.join(dossier, 'php.log')) ? fs.readFileSync(path.join(dossier, 'php.log'), 'utf8') : '';
    const alertes = journal.split('\n').filter(l => /PHP (Warning|Notice|Deprecated|Fatal)|Uncaught/.test(l));
    verifier('aucune alerte PHP', alertes.length === 0, alertes.slice(0, 3));
  } finally {
    await s.stop();
    fs.rmSync(dossier, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
  if (echecs.length) { console.error(`\n${echecs.length} vérification(s) en échec`); process.exit(1); }
  console.log('\nCalculs : tout est bon.');
})().catch(e => { console.error(e); process.exit(1); });
