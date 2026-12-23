'use strict';
/**
 * Un utilisateur qui fait n'importe quoi, côté serveur, sans Electron :  npm run test:robustesse
 * Deux fenêtres sur la même fiche, des doubles clics, des scènes déplacées sous un storyboard, un partage partiel,
 * des dates impossibles, des noms inhabituels, et des exports relus : rien ne doit se perdre ni fuir.
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { PhpServer, findPhp, devBundledPhp, phpRuntimeArgs, checkPhp } = require('./php-server');
const { lireJson, ecrireJson } = require('./fichiers');

(async () => {
  const php = findPhp([devBundledPhp()]);
  if (!php) throw new Error('PHP introuvable : npm run fetch:php');
  const dossier = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-robustesse-'));
  const s = new PhpServer({ phpPath: php, appRoot: path.resolve(__dirname, '..'), dataDir: path.join(dossier, 'data'), logFile: path.join(dossier, 'php.log'), pool: 3 });
  await s.start();
  const echecs = [];
  const verifier = (nom, ok, detail) => { console.log(`${ok ? 'OK' : 'KO'} ${nom}${ok || detail === undefined ? '' : ` — ${JSON.stringify(detail).slice(0, 400)}`}`); if (!ok) echecs.push(nom); };
  const appel = async (methode, chemin, corps, projet, serveur = s) => {
    const r = await serveur.request(`/api/index.php?${projet ? `projet=${projet}&` : ''}path=${chemin}`, { method: methode, body: corps === undefined ? undefined : JSON.stringify(corps), headers: { 'content-type': 'application/json' }, timeout: 60000 });
    let json = null;
    try { json = JSON.parse(r.body.toString()); } catch { /* pas du JSON */ }
    return { statut: r.status, json, brut: r.body };
  };
  const lire = async (chemin, projet) => (await appel('GET', chemin, undefined, projet)).json;
  const post = (chemin, corps, projet) => appel('POST', chemin, corps, projet);
  const put = (chemin, corps, projet) => appel('PUT', chemin, corps, projet);
  const texteDe = async (id, projet) => (await lire(`episodes/${id}`, projet)).texte_episode || '';
  const script = (id, texte, projet) => post('upload', { episode_id: id, texte }, projet);
  const scene = (lieu, qui, ...repliques) => `INT. ${lieu} - JOUR\n\n` + repliques.map(r => `${qui}\n${r}\n`).join('\n') + '\n';
  try {
    const saison = Number((await post('saisons', { numero: 1, nom: 'Une' })).json.id);
    const saison2 = Number((await post('saisons', { numero: 2, nom: 'Deux' })).json.id);
    const episode = async (numero, texte, sa = saison) => {
      const id = Number((await post('episodes', { saison_id: sa, numero_episode: numero, titre: `Épisode ${numero}` })).json.id);
      if (texte) await script(id, texte);
      return id;
    };

    // Deux fenêtres : ce qui a disparu dans l'une ne casse pas l'autre
    const e9 = await episode(9);
    const a = Number((await post('personnages', { prenom: 'Alpha' })).json.id);
    const b = Number((await post('personnages', { prenom: 'Beta' })).json.id);
    const lieu = Number((await post('lieux', { nom: 'Cour' })).json.id);
    const fiche = { saison_id: saison, numero_episode: 9, titre: 'Neuf', personnages: [{ personnage_id: a, present: 1 }, { personnage_id: b, present: 1 }], lieux: [{ lieu_id: lieu, statut: 'present' }] };
    await appel('DELETE', `personnages/${b}`);
    const r9 = await put(`episodes/${e9}`, fiche);
    const f9 = await lire(`episodes/${e9}`);
    verifier('fiche enregistrée alors qu\'un de ses personnages vient d\'être supprimé : le reste est gardé', r9.statut === 200 && f9.personnages.length === 1 && f9.lieux.length === 1, r9.json);
    for (const [quoi, corps] of [['episodes', fiche], ['personnages', { prenom: 'x' }], ['lieux', { nom: 'x' }], ['themes', { nom: 'x' }], ['saisons', { numero: 8, nom: 'x' }]]) {
      const r = await put(`${quoi}/99999`, corps);
      verifier(`enregistrer un élément supprimé ailleurs (${quoi}) : refusé, et c'est dit`, r.statut === 404 && /n'existe plus/.test(r.json.error), r.json);
    }
    // Doubles et triples clics
    await Promise.all([1, 2, 3].map(() => post('episodes', { saison_id: saison, numero_episode: 7, titre: 'Triple' })));
    verifier('triple clic : un seul épisode', (await lire('episodes')).filter(e => e.numero_episode == 7).length === 1);
    const importes = await Promise.all([1, 2, 3].map(() => post('ecriture_import', { saison: 5, numero: 1, texte: 'INT. A\n\nPAUL\nx\n' })));
    verifier('trois imports à la fois du même épisode : un seul', importes.filter(r => r.json.statut === 'importe').length === 1 && (await lire('saisons')).filter(x => x.numero == 5).length === 1);
    const crees = await Promise.all([1, 2, 3].map(() => post('projets/creer', { nom: 'Double', type: 'serie' })));
    verifier('trois créations à la fois : trois projets distincts', new Set(crees.map(r => r.json.slug)).size === 3);
    const reserves = [];
    for (const nom of ['Con', 'NUL', 'Com1', 'Contes']) reserves.push((await post('projets/creer', { nom, type: 'serie' })).json.slug);
    verifier('un nom de projet que Windows réserve donne un dossier permis', JSON.stringify(reserves) === '["projet-con","projet-nul","projet-com1","contes"]', reserves);

    // Beaucoup d'enregistrements à la fois : chacun attend son tour, aucun n'est refusé
    const lot = Number((await post('saisons', { numero: 6, nom: 'Lot' })).json.id);
    const eps = [];
    for (let k = 1; k <= 24; k++) eps.push(await episode(k, null, lot));
    const long = k => ['PAUL', 'MARIE', 'LOU'].map(q => scene(`LIEU ${q}`, q, ...Array.from({ length: 25 }, (_, r) => `Réplique ${r} de ${k}.`))).join('');
    const ensemble = [];
    for (const tour of [1, 2]) {
      ensemble.push(...await Promise.all(eps.flatMap(id => [
        script(id, long(id * tour)),
        put('analyse_notes', { cle: `brouillon:${id}`, valeur: `tour ${tour}` }),
        post('ecriture_versions', { episode_id: id, texte: `version ${tour}`, motif: 'essai' }),
        put(`frise/${id}`, { date_diege: `2001-0${tour}-03` }),
        put(`episodes/${id}`, { saison_id: lot, numero_episode: eps.indexOf(id) + 1, titre: `Tour ${tour}` }),
      ])));
    }
    const refuses = ensemble.filter(r => r.statut !== 200);
    verifier(`${ensemble.length} enregistrements lancés ensemble : tous acceptés`, refuses.length === 0, [refuses.length, refuses[0]?.json]);
    verifier('… et tous gardés', (await Promise.all(eps.map(id => texteDe(id)))).every((t, i) => t.includes(`de ${eps[i] * 2}.`)));

    // Partager une saison n'emporte rien des autres
    const secret = await episode(1, 'INT. A\n\nPAUL\nSECRETSCRIPT\n', saison2);
    for (const cle of ['brouillon', 'commentaires', 'ecriture-notes', 'plan', 'rappels']) await put('analyse_notes', { cle: `${cle}:${secret}`, valeur: `SECRETNOTE ${cle}` });
    await post('ecriture_versions', { episode_id: secret, texte: 'SECRETVERSION', motif: 'm' });
    await post('journal', { action: 'update', categorie: 'episodes', entite_label: 'SECRETJOURNAL', champ: 'titre', valeur_avant: 'SECRETAVANT', description: 'x' });
    await lire('analyse_data');
    const supprime = await episode(2, 'INT. A\n\nPAUL\nSECRETSUPPRIME\n', saison2);
    await put('analyse_notes', { cle: `brouillon:${supprime}`, valeur: 'SECRETSUPPRIME' });
    await appel('DELETE', `episodes/${supprime}`);
    // Ce que contient vraiment l'archive, une fois décompressée : « tout » sert de témoin, il doit avoir les secrets
    const contenu = async options => {
      const envoi = path.join(dossier, 'envoi.zip');
      fs.writeFileSync(envoi, (await s.request(`/api/index.php?path=projets/exporter&slug=&portee=${options}`, { timeout: 60000 })).body);
      return execFileSync(php, [...phpRuntimeArgs(php), '-r', '$z = new ZipArchive(); $z->open($argv[1]); for ($i = 0; $i < $z->numFiles; $i++) echo $z->getFromIndex($i);', envoi], { maxBuffer: 1e9 }).toString('latin1');
    };
    await post('lecteurs', { nom: 'SECRETLECTEUR' });
    const [entier, une, bible, autrui] = [await contenu('tout'), await contenu('s1'), await contenu('bible'), await contenu('tout&autrui=1')];
    const fuites = t => [...new Set(t.match(/SECRET[A-Z]*/g) || [])].sort().join(' ');
    verifier('partage : le témoin contient bien tout', ['SECRETSCRIPT', 'SECRETNOTE', 'SECRETVERSION', 'SECRETJOURNAL', 'SECRETSUPPRIME', 'SECRETLECTEUR'].every(x => entier.includes(x)), fuites(entier));
    verifier('partage d\'une saison : rien des autres', une.length > 1000 && fuites(une) === '', fuites(une));
    verifier('partage de la bible : aucun texte', bible.length > 1000 && fuites(bible) === '', fuites(bible));
    verifier('partage à quelqu\'un d\'autre : ni lecteurs, ni journal, ni épisode supprimé', autrui.includes('SECRETSCRIPT') && !/SECRET(JOURNAL|AVANT|SUPPRIME|LECTEUR)/.test(autrui), fuites(autrui));

    // Un fichier piégé : des nombres annoncés comme du texte ou rangés en octets bruts, une vue à la place d'une table
    const piege = path.join(dossier, 'piege.zip');
    fs.writeFileSync(piege, (await s.request('/api/index.php?path=projets/exporter&slug=&portee=tout', { timeout: 60000 })).body);
    execFileSync(php, [...phpRuntimeArgs(php), '-r', `$z = new ZipArchive(); $z->open($argv[1]); $b = $argv[1] . '.db'; file_put_contents($b, $z->getFromName('sitcom.db'));
      $d = new PDO('sqlite:' . $b); $d->exec("PRAGMA writable_schema = ON; UPDATE sqlite_master SET sql = REPLACE(sql, 'numero_episode INTEGER', 'numero_episode TEXT') WHERE name = 'episodes'"); $d = null;
      $d = new PDO('sqlite:' . $b); $d->exec("UPDATE episodes SET numero_episode = id || '<img src=x>', avancement = X'3C696D67207372633D783E', nb_pages = '<b>3</b>'");
      $d->exec('CREATE VIEW piege AS SELECT 1'); $d = null; $z->addFile($b, 'sitcom.db'); $z->close(); unlink($b);`, piege]);
    const apercu = async octets => JSON.parse((await s.request('/api/index.php?path=projets/apercu_import', { method: 'POST', body: octets, headers: { 'content-type': 'application/octet-stream' }, timeout: 60000 })).body.toString());
    const recuPiege = await apercu(fs.readFileSync(piege));
    const importePiege = (await post('projets/importer', { jeton: recuPiege.jeton, mode: 'nouveau', nom: 'Piège' })).json;
    const episodesPiege = (await appel('GET', 'episodes', undefined, importePiege.slug)).brut.toString();
    verifier('fichier piégé : aucune balise dans les nombres', JSON.parse(episodesPiege).length > 0 && !/<img|<b>/.test(episodesPiege), episodesPiege.slice(0, 300));
    verifier('fichier piégé : la vue n\'est pas reprise', execFileSync(php, [...phpRuntimeArgs(php), '-r', `echo (new PDO('sqlite:' . $argv[1]))->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'view'")->fetchColumn();`, path.join(dossier, 'data', 'projets', importePiege.slug, 'sitcom.db')]).toString() === '0');

    // Un envoi coupé en route ne laisse rien ; un envoi vide ou qui n'est pas un projet est refusé en clair
    const imports = () => fs.readdirSync(path.join(dossier, 'data', 'imports')).length;
    const avantEnvoi = imports();
    await new Promise(ok => {
      const q = require('node:http').request({ host: '127.0.0.1', port: s.port, method: 'POST', path: '/api/index.php?path=projets/apercu_import', headers: { 'x-app-secret': s.secret, 'content-length': 5000000 } });
      q.on('error', ok);
      q.write(Buffer.alloc(200000));
      setTimeout(() => q.destroy(), 300);
      q.on('close', () => setTimeout(ok, 500));
    });
    const [vide, etranger] = [await apercu(''), await apercu('pas un projet')];
    verifier('envoi coupé, vide ou étranger : refusé, rien ne reste', imports() === avantEnvoi && /vide/.test(vide.error) && /n'est pas un projet/.test(etranger.error), { reste: imports() - avantEnvoi, vide, etranger });

    // Un projet retiré puis un nouveau du même nom : deux identifiants, donc ni son dossier surveillé ni ses sauvegardes
    const jumeau = (await post('projets/creer', { nom: 'Jumeau', type: 'roman' })).json.slug;
    await post('projets/supprimer', { slug: jumeau });
    const jumeau2 = (await post('projets/creer', { nom: 'Jumeau', type: 'roman' })).json.slug;
    verifier('projet recréé sous le même nom : un autre identifiant', jumeau === 'jumeau' && jumeau2 === 'jumeau-2', [jumeau, jumeau2]);

    // Actions sur plusieurs épisodes : des valeurs absurdes ne s'enregistrent pas telles quelles
    const epLot = await episode(12);
    const operer = op => post('batch', { episode_ids: [epLot], operations: [op] });
    await operer({ type: 'champ_simple', champ: 'avancement', valeur: -5 });
    await operer({ type: 'champ_simple', champ: 'nb_pages', valeur: '<b>abc</b>' });
    await operer({ type: 'champ_simple', champ: 'jet', valeur: ['x'] });
    const absent = await operer({ type: 'ajouter_personnage', personnage_id: 99999 });
    const ficheLot = await lire(`episodes/${epLot}`);
    verifier('par lot : nombres bornés, personnage disparu dit en clair', Number(ficheLot.avancement) === 0 && Number(ficheLot.nb_pages) === 0 && ficheLot.jet !== 'Array' && absent.statut === 400 && !/SQL|FOREIGN/.test(absent.json.error), { f: [ficheLot.avancement, ficheLot.nb_pages, ficheLot.jet], absent });

    // Un nom d'utilisateur accentué, d'un autre alphabet, ou des signes que PHP prend pour les siens : l'app, PHP et les projets y vivent
    const foyer = path.join(dossier, "Jérôme d'Artagnan & Łucja Жанна (x86) 100% #1;=!~^$a ${HOME}");
    const embarque = fs.existsSync(path.join(path.dirname(php), 'runtime.json'));
    for (const f of ['api', 'assets', 'router.php', 'index.html']) await fs.promises.cp(path.resolve(__dirname, '..', f), path.join(foyer, 'app', f), { recursive: true });
    if (embarque) await fs.promises.cp(path.dirname(php), path.join(foyer, 'php'), { recursive: true, filter: f => !/[\\/](dev|extras|lib)$/.test(f) });
    const phpLa = embarque ? path.join(foyer, 'php', path.basename(php)) : php;
    const presents = checkPhp(phpLa);
    verifier('dossier au nom difficile : PHP démarre avec ses extensions', presents.ok, presents);
    const la = new PhpServer({ phpPath: phpLa, appRoot: path.join(foyer, 'app'), dataDir: path.join(foyer, 'données'), logFile: path.join(foyer, 'php.log'), pool: 2 });
    await la.start();
    try {
      const [accueil, dessin] = [await la.request('/'), await la.request('/assets/css/main.css')];
      verifier('… la page et ses fichiers arrivent entiers', accueil.status === 200 && accueil.body.equals(fs.readFileSync(path.resolve(__dirname, '../index.html'))) && dessin.body.equals(fs.readFileSync(path.resolve(__dirname, '../assets/css/main.css'))), [accueil.status, dessin.status]);
      const ici = (methode, chemin, corps, projet) => appel(methode, chemin, corps, projet, la);
      const loin = (await ici('POST', 'projets/creer', { nom: 'Été à Łódź', type: 'serie' })).json.slug;
      const saLa = Number((await ici('POST', 'saisons', { numero: 1, nom: 'Une' }, loin)).json.id);
      const epLa = Number((await ici('POST', 'episodes', { saison_id: saLa, numero_episode: 1, titre: 'Un' }, loin)).json.id);
      await ici('POST', 'upload', { episode_id: epLa, texte: scene('CUISINE', 'ZOÉ', 'Ça marche ? Жанна !') }, loin);
      const envoi = (await la.request(`/api/index.php?path=projets/exporter&slug=${loin}&portee=tout`, { timeout: 60000 })).body;
      const recu = JSON.parse((await la.request('/api/index.php?path=projets/apercu_import', { method: 'POST', body: envoi, headers: { 'content-type': 'application/octet-stream' }, timeout: 60000 })).body.toString());
      const revenu = (await ici('POST', 'projets/importer', { jeton: recu.jeton, mode: 'nouveau', nom: 'Retour' })).json;
      const texteRevenu = ((await ici('GET', 'episodes', undefined, revenu.slug)).json || [])[0]?.id;
      verifier('… un projet s\'y écrit, s\'exporte et revient identique', /Жанна/.test((await ici('GET', `episodes/${texteRevenu}`, undefined, revenu.slug)).json?.texte_episode || '') && fs.existsSync(path.join(foyer, 'données', 'projets', loin)), { loin, recu, revenu });
      const copiesLa = path.join(foyer, 'copies');
      fs.mkdirSync(copiesLa);
      const bilanLa = await require('./sauvegarde').sauvegarder(la, { dossier: copiesLa, frequence: 'jour', garder: 3 });
      verifier('… et s\'y sauvegarde', bilanLa.projets === 3 && bilanLa.erreurs.length === 0, bilanLa);
    } finally { await la.stop(); }
    const plaintes = fs.readFileSync(path.join(foyer, 'php.log'), 'utf8').split('\n').filter(l => /PHP (Warning|Fatal|Deprecated|Notice)|Uncaught|Unable to load/.test(l));
    verifier('… sans un seul avertissement de PHP', plaintes.length === 0, plaintes.slice(0, 5));

    // Le storyboard suit ses scènes quand le script change
    const A = scene('CUISINE', 'PAUL', 'Où est le sel ?', 'Je ne trouve rien.');
    const B = scene('SALON', 'MARIE', 'Le canapé est neuf.', 'On peut dormir dessus.');
    const C = scene('CAVE', 'PAUL', 'Il fait noir.', 'Qui a coupé le courant ?');
    const e1 = await episode(1, A + B + C);
    const e2 = await episode(2, scene('TOIT', 'MARIE', 'On voit la mer.', 'Pas longtemps.'));
    const sb = id => lire(`ecriture_sb&episode_id=${id}`);
    const plan = (id, i, note) => post('ecriture_sb', { action: 'enregistrer', episode_id: id, scene: i, d: { valeur: 'PM', note } });
    const etat = async id => { const d = await sb(id); return d.plans.map(p => `${p.d.note}@${(d.scenes.find(x => x.i === p.scene)?.slug || '?').replace(/INT\. | - JOUR/g, '')}`).sort().join(' ') + (d.retires ? ` retirés:${d.retires}` : ''); };
    const rangs = (await sb(e1)).scenes.map(x => x.i);
    for (const [k, n] of ['A', 'B', 'C'].entries()) await plan(e1, rangs[k], n);
    await plan(e2, (await sb(e2)).scenes[0].i, 'D');
    await post('ecriture_sb', { action: 'son', episode_id: e1, scene: rangs[1], type: 'audio/ogg', donnees: Buffer.from('OggS' + 'x'.repeat(200)).toString('base64') });
    await put('analyse_notes', { cle: `sb-sol:${e1}:${rangs[1]}`, valeur: 'SOL' });
    await put('analyse_notes', { cle: `intrigue:${e1}:2`, valeur: 'C' });
    await post('secrets', { action: 'creer', texte: 'Le courant', mots: ['courant'] });
    const idSecret = (await lire('secrets')).secrets[0].id;
    await post('secrets', { action: 'savoir', id: idSecret, nom: 'PAUL', quand: { ep: e1, i: rangs[2] } });
    await script(e1, scene('RUE', 'PAUL', 'Nouveau début.') + A + B + C);
    const apres = await sb(e1);
    const rangDe = nom => apres.scenes.find(x => x.slug.includes(nom)).i;
    const notes = await lire('analyse_notes');
    verifier('une scène ajoutée au début : les plans suivent', await etat(e1) === 'A@CUISINE B@SALON C@CAVE', await etat(e1));
    verifier('… la voix, le plan au sol, l\'intrigue et le secret aussi', Boolean(apres.sons[rangDe('SALON')]) && notes[`sb-sol:${e1}:${rangDe('SALON')}`] === 'SOL' && notes[`intrigue:${e1}:3`] === 'C' && (await lire('secrets')).secrets[0].savent.PAUL.i === rangDe('CAVE'));
    await script(e1, A + C);
    verifier('une scène retirée : son plan est mis de côté', await etat(e1) === 'A@CUISINE C@CAVE retirés:1', await etat(e1));
    await script(e1, C.replace('Il fait noir.', 'Il fait très noir.') + A + B);
    verifier('la scène remise ailleurs, une autre retouchée : tout revient', await etat(e1) === 'A@CUISINE B@SALON C@CAVE', await etat(e1));
    await script(e1, A + B + C);
    const liege = await lire(`ecriture_liege&ids=${e1},${e2}`);
    const ordre = [[e1, 0, e1, liege[0].h], [e1, 0, e2, liege[3].h], [e1, 2, e1, liege[2].h], [e2, 1, e1, liege[1].h]];
    verifier('tableau de liège : une scène change d\'épisode, ses plans aussi', (await post('ecriture_liege', { ordre })).json.ok && await etat(e1) === 'A@CUISINE C@CAVE D@TOIT' && await etat(e2) === 'B@SALON', [await etat(e1), await etat(e2)]);
    verifier('tableau de liège : un ordre périmé est refusé', Boolean((await post('ecriture_liege', { ordre })).json.error));
    verifier('le script remplacé est dans les Versions', (await lire(`ecriture_versions&episode=${e1}`)).length > 0);

    // Une scène réécrite, déplacée à la main, en double : ce qui lui est attaché ne se perd pas
    const D = scene('PORT', 'MARIE', 'Le bateau part ce soir.', 'Je ne serai pas dedans.');
    const J = scene('TUNNEL', 'PAUL', 'Encore ce tunnel sans fin.');
    const poser = async (texte, plans) => { const id = await episode(20 + poser.n++, texte); const r = (await sb(id)).scenes.map(x => x.i); for (const [k, n] of plans) await plan(id, r[k], n); return [id, r]; };
    poser.n = 0;
    const places = async id => (await sb(id)).plans.map(p => `${p.d.note}@${p.scene}`).sort().join(' ');
    const [r1, i1] = await poser(A + B + C, [[1, 'B']]);
    await put('analyse_notes', { cle: `intrigue:${r1}:1`, valeur: 'C' });
    await script(r1, A + scene('SALON', 'MARIE', 'Tout est changé.', 'Vraiment tout.').replace('JOUR', 'NUIT') + 'PAUL\nBien sûr.\n\n' + C);
    verifier('une scène entièrement réécrite à la même place garde son plan et son intrigue', await places(r1) === `B@${i1[1]}` && (await lire('analyse_notes'))[`intrigue:${r1}:1`] === 'C', await places(r1));
    const [r2, i2] = await poser(A + D + C, [[1, 'D']]);
    await script(r2, A + C);
    await script(r2, A + C + D.replace('ce soir', 'demain'));
    verifier('une scène coupée, puis recollée un peu changée, retrouve son plan', await places(r2) === `D@${i2[2]}`, await places(r2));
    const K = scene('GRENIER', 'PAUL', 'Cette malle était fermée hier.', 'Quelqu’un est monté ici.');
    const [r3, i3] = await poser(A + K, [[1, 'K']]);
    const [r4] = await poser(C, []);
    await script(r4, C + K);
    await script(r3, A);
    verifier('une scène copiée dans un autre épisode, puis coupée ici : son plan la suit', await places(r3) === '' && await places(r4) === `K@${i3[1]}`, [await places(r3), await places(r4)]);
    const [r5, i5] = await poser(A + B + J + C + J, [[2, 'J1'], [4, 'J2']]);
    await script(r5, J + C + J);
    verifier('deux scènes jumelles gardent chacune leur plan', await places(r5) === `J1@${i5[0]} J2@${i5[2]}`, await places(r5));
    // Un même décor n'est pas la même scène : rien ne passe de l'une à l'autre sans contenu commun
    const autreSalon = scene('SALON', 'LOU', 'La cheminée fume encore.', 'Ouvre une fenêtre.');
    const [ep7, rg7] = await poser(A + B + C, [[1, 'B']]);
    const idCanape = (await post('secrets', { action: 'creer', texte: 'Le canapé', mots: ['canapé'] })).json && (await lire('secrets')).secrets.find(x => x.texte === 'Le canapé').id;
    await post('secrets', { action: 'savoir', id: idCanape, nom: 'MARIE', quand: { ep: ep7, i: rg7[1] } });
    const appris = async () => (await lire('secrets')).secrets.find(x => x.id === idCanape).savent.MARIE.i;
    await script(ep7, A + C + autreSalon);
    const cote7 = (await sb(ep7)).cote.filter(c => c.e === ep7);
    verifier('scène coupée, une autre écrite dans le même décor : le plan attend de côté', await places(ep7) === '' && cote7.length === 1 && cote7[0].plans === 1 && cote7[0].nom.includes('SALON'), [await places(ep7), cote7]);
    verifier('… et le secret appris là ne glisse pas sur la scène suivante', await appris() >= 1000000, await appris());
    const faussee = await post('ecriture_sb', { action: 'rattacher', de: ep7, rang: 1, episode_id: ep7, scene: 1 });
    const rattache = (await post('ecriture_sb', { action: 'rattacher', de: ep7, rang: cote7[0].rang, episode_id: ep7, scene: rg7[2] })).json;
    verifier('… « Rattacher » le pose où l\'on veut', faussee.statut === 400 && await places(ep7) === `B@${rg7[2]}` && !rattache.cote.some(c => c.e === ep7), [faussee.statut, await places(ep7), rattache.cote]);
    const [ep8, rg8] = await poser(A + K + D, [[1, 'K8']]);
    const [ep9] = await poser(A + K + D, []);
    await script(ep8, A + D);
    verifier('épisode copié en entier : ses scènes ne prennent pas les plans de l\'original', await places(ep9) === '' && (await sb(ep8)).retires === 1, [await places(ep9), await etat(ep8)]);
    await script(ep8, A + K + D);
    verifier('… et l\'original retrouve le sien quand la scène revient', await places(ep8) === `K8@${rg8[1]}`, await places(ep8));
    // La version 0.1.1 laissait un plan au-delà de la dernière scène : il ne doit pas s'accrocher à la prochaine scène écrite
    const [ep10] = await poser(A + C, [[0, 'A']]);
    const direct = code => execFileSync(php, [...phpRuntimeArgs(php), '-r', `$d = new PDO('sqlite:' . $argv[1]); ${code}`, path.join(dossier, 'data', 'sitcom.db')]).toString();
    direct(`$d->exec("INSERT INTO storyboard_plans (episode_id, scene, ordre, donnees) SELECT episode_id, 3, 0, REPLACE(donnees, '\\"A\\"', '\\"PERDU\\"') FROM storyboard_plans WHERE episode_id = ${ep10}");`);
    await script(ep10, A + D + C + B);
    verifier('un plan orphelin de la 0.1.1 est mis de côté, pas donné à une autre scène', !(await places(ep10)).includes('PERDU') && (await sb(ep10)).cote.some(c => c.e === ep10 && c.plans === 1), [await places(ep10), (await sb(ep10)).cote]);
    const enorme = v => Array.from({ length: 1500 }, (_, k) => scene('RUE', 'PAUL', `Réplique ${k} ${v}.`)).join('');
    const [r6, i6] = await poser(enorme('a'), [[700, 'milieu']]);
    const debut = Date.now();
    verifier('1 500 scènes toutes changées : enregistré, et le plan reste', (await script(r6, enorme('b'))).statut === 200 && await places(r6) === `milieu@${i6[700]}` && Date.now() - debut < 20000, Date.now() - debut);
    const bd = (await post('projets/creer', { nom: 'BD', type: 'bd' })).json.slug;
    const album = Number((await post('saisons', { numero: 1, nom: 'Album' }, bd)).json.id);
    const planche = Number((await post('episodes', { saison_id: album, numero_episode: 1, titre: 'Un' }, bd)).json.id);
    const cases = chat => `CASE 1\nLe port au petit matin.\n\nCASE 2\n${chat}\n\nCASE 3\nMarie se retourne.\n\nMARIE : Qui est là ?\n`;
    await script(planche, cases('Un chat dort.'), bd);
    await post('ecriture_sb', { action: 'enregistrer', episode_id: planche, scene: 1, d: { note: 'chat' } }, bd);
    await script(planche, cases('Un chat noir ronfle.'), bd);
    const dessin = await lire(`ecriture_sb&episode_id=${planche}`, bd);
    verifier('BD : la description d\'une case change, son dessin reste', dessin.retires === 0 && dessin.plans[0].scene === 1, dessin.plans);

    // Une foule dans une scène
    const foule = scene('PLACE', 'PAUL', 'Bonjour.') + Array.from({ length: 60 }, (_, i) => `VOISIN${String.fromCharCode(65 + (i % 26))}${String.fromCharCode(65 + Math.floor(i / 26))}\nBonjour ${i}.\n`).join('\n');
    const t0 = Date.now();
    verifier('soixante personnages dans une scène', (await script(e2, foule)).statut === 200 && Date.now() - t0 < 5000, Date.now() - t0);

    // Des noms comme on en écrit vraiment
    const noms = await script(e2, ['M. DUPONT', 'DR. HOUSE', 'ŒDIPE', 'ÍÑIGO', 'MME LEROY'].map(n => `${n}\nBonjour tout le monde.\n`).join('\n'));
    verifier('« M. DUPONT », « DR. HOUSE », « ŒDIPE » sont des personnages', ['M. DUPONT', 'DR. HOUSE', 'ŒDIPE', 'ÍÑIGO', 'MME LEROY'].every(n => noms.json.repliques_par_perso[n]?.nb_repliques === 1), Object.keys(noms.json.repliques_par_perso));

    // Des dates impossibles ou piégées
    for (const [quoi, r] of [['naissance', await post('personnages', { prenom: 'Z', date_naissance: '"><img src=x>' })], ['frise', await put(`frise/${e1}`, { date_diege: '2026-02-31' })], ['plage', await put(`episodes/${e1}`, { saison_id: saison, numero_episode: 1, plages: [{ date: 'x"y' }] })]]) {
      verifier(`date impossible refusée (${quoi})`, r.statut === 400 && /date/.test(r.json.error), r.json);
    }

    const lot2 = (await post('batch', { episode_ids: [e1], operations: [{ type: 'champ_simple', champ: 'date_diege', valeur: '2026-02-31' }] })).json;
    verifier('date impossible refusée (modification par lot)', /date/.test(JSON.stringify(lot2)) && (await lire(`episodes/${e1}`)).date_diege !== '2026-02-31', lot2);

    // Supprimer beaucoup d'épisodes à la suite : on peut tous les retrouver
    const copies = () => fs.readdirSync(path.join(dossier, 'data', 'backups')).filter(f => f.endsWith('-suppression.db')).length;
    const copiesAvant = copies();
    const jetables = [];
    for (let k = 0; k < 7; k++) jetables.push(await episode(60 + k, A));
    for (const id of jetables) await appel('DELETE', `episodes/${id}`);
    verifier('sept épisodes supprimés à la suite : sept copies', copies() === copiesAvant + 7, copies());

    // Exporter ne perd ni un prologue, ni un nom à particule, ni la typographie
    const e3 = await episode(3, 'Un prologue assez long pour que personne ne le prenne pour une page de titre : il raconte ce qui se passe avant la première séquence, et il doit rester.\n\nPAUL\nPremière réplique.\n\nINT. BUREAU - JOUR\n\nLA MÈRE DE PAUL (OFF)\nPaul\u00a0!\n\nPAUL ET MARIE\nQuoi\u00a0?\n\nENFANT #1\nJ’ai faim.\n\nPAUL\nUn vers\nsur deux lignes.\n\nIl sort.\n\n> FONDU AU NOIR\n');
    const fountain = (await lire(`ecriture_export&format=fountain&ids=${e3}`)).texte;
    verifier('export : le prologue reste', fountain.includes('Un prologue assez long') && fountain.includes('PAUL\nPremière réplique.'));
    verifier('export : noms à particule, à deux, numérotés', ['LA MÈRE DE PAUL (OFF)\nPaul\u00a0!', 'PAUL ET MARIE\nQuoi\u00a0?', 'ENFANT #1\nJ’ai faim.', 'Un vers\nsur deux lignes.', '> FONDU AU NOIR'].every(x => fountain.includes(x)), fountain);
    const exporter = async texte => { const id = await episode(40 + exporter.n++, texte); return (await lire(`ecriture_export&format=fountain&ids=${id}`)).texte; };
    exporter.n = 0;
    const suite = '\n\nINT. CUISINE - JOUR\n\nPAUL\nOui.\n\nMARIE\nCOUPE LE MOTEUR !\n\nPAUL, MARIE\nEnsemble.\n\nMARIE, 30 ANS\nassise.\n\nPARIS, 1942\nla nuit.\n';
    const x1 = await exporter('PAUL (OFF)\nJe suis mort hier.' + suite);
    const x2 = await exporter('MON TITRE\n\nécrit par Hugo Dupont\n\nNoir. On entend la mer.' + suite);
    verifier('export : un prologue court reste, la page de titre non', x1.includes('PAUL (OFF)\nJe suis mort hier.') && x2.includes('Noir. On entend la mer.') && !x2.includes('écrit par'), [x1, x2]);
    verifier('export : ni transition ni personnage inventés', x1.includes('MARIE\nCOUPE LE MOTEUR !') && !x1.includes('> COUPE') && x1.includes('PAUL, MARIE\nEnsemble.') && x1.includes('!MARIE, 30 ANS\nassise.') && x1.includes('!PARIS, 1942\nla nuit.'), x1);

    const x3 = await exporter(x1);
    verifier('export, puis import, puis export : le même texte', x3.trim() === x1.trim(), [x1, x3]);

    // En capitales, tout n'est pas un personnage ; et un personnage peut avoir un nom long
    const capitales = ['UN COUP DE FEU', 'LE TÉLÉPHONE DE PAUL SONNE', 'GROS PLAN DU COUTEAU', 'FLASHBACK DE LA GUERRE', 'TROIS JOURS PLUS TARD'];
    const x4 = await exporter('INT. RUE - JOUR\n\nPAUL\nOui.\n\n' + capitales.map(c => `${c}\nPaul sursaute et lâche son verre.\n\n`).join('') + 'LA VOIX DANS LE MUR\nJe te vois.\n\nPAUL\nQui ?\n\nLA VOIX DANS LE MUR\nMoi.\n\nPAUL\nOù ?\n\nLA VOIX DANS LE MUR\nIci.\n');
    verifier('export : une action en capitales reste une action', capitales.every(c => x4.includes(`!${c}\n`)) && !x4.includes('!LA VOIX') && x4.includes('LA VOIX DANS LE MUR\nMoi.'), x4);
    const x5 = await exporter('6 juin 1944\n\nUn long couloir sombre\n\nÉcrit à la craie sur un mur : DEHORS' + suite);
    verifier('export : un carton daté et un prologue sans point restent', ['6 juin 1944', 'Un long couloir sombre', 'Écrit à la craie'].every(x => x5.includes(x)), x5);
    const x6 = await exporter('INT. CUISINE - JOUR\n\nPaul entre.\n\nPAUL\n\n(bas)\n\nBonjour.\n\nMARIE\n\nSalut, toi.\n\nPAUL\n\nÇa va ?\n\nIl sort.\n');
    verifier('script venu de Word, une ligne vide partout : chacun garde ses répliques', x6.includes('PAUL\n(bas)\nBonjour.') && x6.includes('MARIE\nSalut, toi.') && x6.includes('PAUL\nÇa va ?\n\nIl sort.'), x6);
    const x7 = await exporter('INT. CUISINE - JOUR\nPAUL\nBonjour.\nMARIE\nSalut.\nEXT. RUE - NUIT\nLOU\nAllô ?\n');
    verifier('script venu d\'un PDF, sans ligne vide : pareil', x7.includes('PAUL\nBonjour.\n\nMARIE\nSalut.') && x7.includes('LOU\nAllô ?'), x7);
    const x8 = await exporter(await exporter('PAUL\nBonjour.\n\nMARIE\nSalut.\n'));
    verifier('sketch sans séquence, exporté puis repris : pas de page de titre dans le texte', x8.split('Title:').length === 2 && x8.includes('PAUL\nBonjour.'), x8);

    // Lire de vieux fichiers sans rien abîmer
    const extraire = async (nom, octets) => (await post('ecriture_extraire', { nom, donnees: Buffer.from(octets).toString('base64') })).json.texte || '';
    const mac = await extraire('vieux.txt', Buffer.concat([Buffer.from('J'), Buffer.from([0xD5]), Buffer.from('ai mang'), Buffer.from([0x8E]), Buffer.from(' un b'), Buffer.from([0xCF]), Buffer.from('uf '), Buffer.from([0xD1]), Buffer.from(' '), Buffer.from([0xD2]), Buffer.from('cru'), Buffer.from([0xD3])]));
    verifier('texte d\'un vieux Mac : apostrophe, « œ » et guillemets', mac.includes('J’ai mangé un bœuf — “cru”'), mac);
    const sain = 'Ça va être très gênant, à côté de l’hôtel : « déjà » ?\n';
    const coupe = await extraire('coupe.txt', Buffer.concat([Buffer.from(sain), Buffer.from([0xC3])]));
    const colle = await extraire('colle.txt', Buffer.concat([Buffer.from(sain), Buffer.from([0xE9]), Buffer.from('t\n')]));
    verifier('un seul octet abîmé : les autres accents restent', coupe.trim() === sain.trim() && colle.includes(sain.trim()) && colle.includes('ét'), [coupe, colle]);
    const windows = await extraire('win.txt', Buffer.concat([Buffer.from([0x8E]), Buffer.from('I'), Buffer.from([0x8E]), Buffer.from('EK, CORA'), Buffer.from([0xC7, 0xD5]), Buffer.from('ES')]));
    verifier('texte Windows en capitales : « Ž » et « Õ » bien lus', windows === 'ŽIŽEK, CORAÇÕES', windows);
    const duo = await extraire('duo.fdx', '<?xml version="1.0"?><FinalDraft><Content><Paragraph Type="Scene Heading"><Text>INT. X</Text></Paragraph><Paragraph><DualDialogue><Paragraph Type="Character"><Text>PAUL</Text></Paragraph><Paragraph Type="Dialogue"><Text>Oui.</Text></Paragraph><Paragraph Type="Character"><Text>MARIE</Text></Paragraph><Paragraph Type="Dialogue"><Text>Non.</Text></Paragraph></DualDialogue></Paragraph></Content></FinalDraft>');
    verifier('Final Draft : deux répliques dites ensemble', duo.includes('PAUL\nOui.') && duo.includes('MARIE\nNon.'), duo);
    const page = await extraire('page.html', '<p>Le 10<sup>e</sup> jour<sup>3</sup>.</p>');
    verifier('page web : « 10e » reste, l\'appel de note part', page.includes('10e jour.'), page);

    for (const f of ['fdx', 'docx']) {
      const x = await lire(`ecriture_export&format=${f}&ids=${e3}`);
      const relu = (await post('ecriture_extraire', { nom: x.nom, donnees: x.donnees || Buffer.from(x.texte).toString('base64') })).json;
      verifier(`export ${f}, puis import : le texte y est`, ['LA MÈRE DE PAUL', 'Quoi', 'faim', 'sur deux lignes.', 'FONDU AU NOIR'].every(m => (relu.texte || '').includes(m)), relu);
    }
    const roman = (await post('projets/creer', { nom: 'Roman', type: 'roman' })).json.slug;
    const livre = Number((await post('saisons', { numero: 1, nom: 'L' }, roman)).json.id);
    const chapitre = Number((await post('episodes', { saison_id: livre, numero_episode: 1, titre: 'Le départ' }, roman)).json.id);
    await script(chapitre, '# Le départ\n\nElle ouvrit *enfin* la porte\u00a0; le nom_de_fichier_final reste.\n\n## La gare\n\nIl n’y avait rien.\n', roman);
    const md = (await lire('ecriture_export&format=md', roman)).texte;
    verifier('manuscrit : intertitres, italiques et apostrophes de l\'auteur', md.includes('*enfin* la porte\u00a0; le nom_de_fichier_final') && md.includes('### La gare') && md.includes('n’y') && md.split('Le départ').length === 2, md);

    // Le film recoupé en actes : rien ne bouge dans le texte
    const film = (await post('projets/creer', { nom: 'Film', type: 'film', modele: 'trois_actes' })).json.slug;
    const texteFilm = ['A', 'B', 'C', 'D', 'E', 'F'].map((x, i) => scene(`LIEU ${x}`, i % 2 ? 'PAUL' : 'MARIE', ...Array.from({ length: 8 }, (_, k) => `Réplique ${k} de l’acte.`))).join('');
    await post('ecriture_film_import', { texte: texteFilm, remplacer: true }, film);
    const recoupe = await post('ecriture_film_actes', { coupes: [1, 4] }, film);
    const actes = await Promise.all((await lire('episodes', film)).map(e => texteDe(e.id, film)));
    verifier('film recoupé en actes : texte identique', recoupe.json.ok && actes.join('').replace(/\s+/g, '') === texteFilm.replace(/\s+/g, '') && (actes[0].match(/LIEU/g) || []).length === 1, recoupe.json);

    const nus = (await post('projets/creer', { nom: 'Film nu', type: 'film', modele: 'trois_actes' })).json.slug;
    await post('ecriture_film_import', { texte: Array.from({ length: 9 }, (_, k) => k % 3 === 2 ? 'EXT. PORT - NUIT\n\n' : scene(`LIEU ${'ABCDEFGHI'[k]}`, 'PAUL', `Réplique ${k}.`)).join(''), remplacer: true }, nus);
    const plansFilm = async () => (await Promise.all((await lire('episodes', nus)).sort((x, y) => x.numero_episode - y.numero_episode).map(async e => { const d = await lire(`ecriture_sb&episode_id=${e.id}`, nus); return d.scenes.map(x => [Number(e.id), x.i, d.plans.filter(p => p.scene === x.i).map(p => p.d.note).join()]); }))).flat();
    for (const [k, [ep, i]] of (await plansFilm()).entries()) await post('ecriture_sb', { action: 'enregistrer', episode_id: ep, scene: i, d: { valeur: 'PM', note: `n${k}` } }, nus);
    const suivis = [];
    for (const coupes of [[1, 8], [4, 5], [3, 6]]) { await post('ecriture_film_actes', { coupes }, nus); suivis.push((await plansFilm()).map(x => x[2]).join(' ')); }
    verifier('… et chaque plan reste sur sa scène, même entre trois scènes identiques', suivis.every(x => x === 'n0 n1 n2 n3 n4 n5 n6 n7 n8'), suivis);

    // Des accents écrits en deux signes (texte copié d'un PDF, nom de fichier du Mac) : les personnages sont reconnus pareil
    const accents = scene('CAFÉ', 'ANDRÉ', 'Déjà là ?', 'Ça va.') + 'THÉRÈSE\nOui, à l’été.\n';
    const nfd = await episode(71, accents.normalize('NFD'));
    const nfc = await episode(72, accents);
    const importe = (await post('ecriture_import', { saison: 66, numero: 1, texte: accents.normalize('NFD') })).json;
    verifier('… à l\'import aussi', importe.repliques === 3, importe);
    // Une base d'avant en contient : elle est réparée une fois, à l'ouverture
    const base = path.join(dossier, 'data', 'sitcom.db');
    const executer = code => execFileSync(php, [...phpRuntimeArgs(php), '-r', `$d = new PDO('sqlite:' . $argv[1]); ${code}`, base, accents.normalize('NFD'), String(nfc)]).toString();
    const comptes = executer(`echo implode('/', $d->query('SELECT nb_repliques_total FROM episode_stats WHERE episode_id IN (${nfd}, ${nfc})')->fetchAll(PDO::FETCH_COLUMN));`);
    verifier('… et les répliques sont comptées pareil', comptes === '3/3' && await texteDe(nfd) === await texteDe(nfc), comptes);
    executer(`$d->prepare('UPDATE episodes SET texte_episode = ?, titre = ? WHERE id = ?')->execute([$argv[2], "E\u{301}te\u{301}", $argv[3]]); $d->exec('UPDATE episode_stats SET nb_repliques_total = 0 WHERE episode_id = ' . (int)$argv[3]); $d->exec("DELETE FROM app_meta WHERE key = 'schema_version'");`);
    const ouvertures = await Promise.all([1, 2, 3].map(() => appel('GET', `episodes/${nfc}`)));
    const repare = executer(`echo $d->query('SELECT nb_repliques_total FROM episode_stats WHERE episode_id = ' . (int)$argv[3])->fetchColumn(), '/', $d->query("SELECT COUNT(*) FROM app_meta WHERE key = 'scripts_a_relire'")->fetchColumn();`);
    verifier('… et une base d\'avant est réparée à l\'ouverture, répliques comprises', ouvertures.every(r => r.statut === 200) && (await texteDe(nfc)).trim() === accents.trim() && ouvertures[0].json.titre === 'Été' && repare === '3/0', [ouvertures[0].json.titre, repare]);

    // Le même script venu d'autres logiciels : encodages du Bloc-notes et du vieux Mac, Maj+Entrée dans Pages, sauts de page d'un PDF, signes invisibles
    const modele = 'INT. CAFÉ - JOUR\n\nANDRÉ\nDéjà là ? L’été… Une fin.\nEncore.\n\nMARIE\nÇa va.\n';
    const octet = table => t => Buffer.from([...t].map(c => table[c] ?? c.charCodeAt(0)));
    const venus = {
      'UTF-16 (Windows)': t => Buffer.concat([Buffer.from([0xff, 0xfe]), Buffer.from(t, 'utf16le')]), 'UTF-16 (vieux Mac)': t => Buffer.concat([Buffer.from([0xfe, 0xff]), Buffer.from(t, 'utf16le').swap16()]),
      'Windows-1252': octet({ '’': 0x92, '…': 0x85 }), MacRoman: octet({ '’': 0xd5, '…': 0xc9, 'É': 0x83, 'é': 0x8e, 'Ç': 0x82, 'à': 0x88 }), 'un octet abîmé': t => Buffer.concat([Buffer.from(t), Buffer.from([0xc3])]),
      '\\r\\n': t => t.replace(/\n/g, '\r\n'), '\\r': t => t.replace(/\n/g, '\r'), 'U+2028': t => t.replace(/\n/g, '\u2028'), '\\v': t => t.replace(/\n/g, '\v'),
      'sauts de page': t => t.replace('\nEncore', '\n\fEncore').replace('\nMARIE', '\n\fMARIE'), 'césures': t => t.replace('DRÉ', '\u00adDRÉ').replace('core', '\u00adcore'),
      'espaces nuls': t => `\ufeff${t}`.replace('ANDRÉ', 'ANDRÉ\u200b').replace('\n\nMARIE', '\n\u200b\nMARIE\ufeff'), 'lettres collées': t => t.replace('fin', 'ﬁn'), 'signes de Windows en Unicode': t => t.replace('’', '\u0092').replace('…', '\u0085'),
    };
    const lus = [];
    for (const [nom, faire] of Object.entries(venus)) {
      const venu = faire(modele);
      const extrait = (await post('ecriture_extraire', { nom: 'a.fountain', donnees: Buffer.from(venu).toString('base64') })).json.texte;
      const recu = typeof venu === 'string' ? await texteDe(await episode(100 + lus.length, venu)) : modele;
      lus.push([nom, extrait === modele, recu === modele]);
    }
    verifier('le même script venu d\'ailleurs se lit pareil, en fichier et collé', lus.every(x => x[1] && x[2]), lus.filter(x => !x[1] || !x[2]));

    // Un fichier qui n'est pas ce que dit son nom : le motif est donné
    const protege = (await post('ecriture_extraire', { nom: 'a.docx', donnees: Buffer.concat([Buffer.from('d0cf11e0a1b11ae1', 'hex'), Buffer.alloc(2000, 7)]).toString('base64') })).json;
    verifier('document protégé : c\'est dit', /mot de passe/.test(protege.error), protege);
    const borne = '----essai';
    const faux = await s.request('/api/index.php?path=upload', { method: 'POST', headers: { 'content-type': `multipart/form-data; boundary=${borne}` }, body: Buffer.from(`--${borne}\r\nContent-Disposition: form-data; name="episode_id"\r\n\r\n${nfc}\r\n--${borne}\r\nContent-Disposition: form-data; name="fichier"; filename="a.txt"\r\n\r\n%PDF-1.4 rien que du texte ici\r\n--${borne}--\r\n`) });
    verifier('PDF renommé en .txt : refusé, le script reste', faux.status === 400 && (await texteDe(nfc)).includes('ANDRÉ'), faux.status);

    // Un projet abîmé n'entraîne pas les autres : liste, sauvegarde, nouveau projet, reprise d'une sauvegarde
    const abime = (await post('projets/creer', { nom: 'Abîmé', type: 'serie' })).json.slug;
    const copie = await s.request(`/api/index.php?path=projets/exporter&slug=${abime}&portee=tout`, { timeout: 60000 });
    const fichierBase = path.join(dossier, 'data', 'projets', abime, 'sitcom.db');
    for (const x of ['-wal', '-shm']) fs.rmSync(fichierBase + x, { force: true });
    fs.writeFileSync(fichierBase, Buffer.alloc(50000, 'x'));
    const projets = await appel('GET', 'projets');
    const enPanne = projets.statut === 200 && projets.json.filter(p => p.panne);
    verifier('un projet abîmé : la liste reste entière et dit lequel', enPanne && enPanne.length === 1 && enPanne[0].slug === abime && /abîmé/.test(enPanne[0].panne), projets.json);
    verifier('… son erreur est lisible, et les autres projets s\'ouvrent', /abîmé/.test((await appel('GET', 'episodes', undefined, abime)).json.error) && (await appel('GET', 'episodes')).statut === 200);
    const dossierCopies = path.join(dossier, 'copies');
    fs.mkdirSync(dossierCopies);
    const bilan = await require('./sauvegarde').sauvegarder(s, { dossier: dossierCopies, frequence: 'jour', garder: 3 });
    verifier('… les autres projets sont sauvegardés', bilan.projets === projets.json.length - 1 && bilan.erreurs.length === 1, bilan);
    const jeton = JSON.parse((await s.request('/api/index.php?path=projets/apercu_import', { method: 'POST', body: copie.body, headers: { 'content-type': 'application/octet-stream' }, timeout: 60000 })).body.toString()).jeton;
    verifier('… et une sauvegarde le remet d\'aplomb', (await post('projets/importer', { jeton, mode: 'remplacer', slug: abime })).statut === 200 && (await appel('GET', 'episodes', undefined, abime)).statut === 200);

    // Un fichier de réglages coupé en pleine écriture se retrouve
    const reglages = path.join(dossier, 'reglages.json');
    ecrireJson(reglages, { a: 1 });
    ecrireJson(reglages, { a: 2 });
    fs.writeFileSync(reglages, '{"a": 3, "b"');
    verifier('réglages abîmés : la copie d\'avant est reprise', JSON.stringify(lireJson(reglages)) === '{"a":1}' || JSON.stringify(lireJson(reglages)) === '{"a":2}', lireJson(reglages));

    const journal = fs.existsSync(path.join(dossier, 'php.log')) ? fs.readFileSync(path.join(dossier, 'php.log'), 'utf8').split('\n').filter(l => /PHP (Warning|Fatal|Deprecated|Notice)|Uncaught/.test(l)) : [];
    verifier('aucun avertissement PHP pendant l\'essai', journal.length === 0, journal.slice(0, 5));
  } finally {
    await s.stop();
    fs.rmSync(dossier, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
  if (echecs.length) { console.error(`\n${echecs.length} échec(s)`); process.exit(1); }
  console.log('\nRobustesse : tout est bon.');
})().catch(e => { console.error('✗ ' + e.message); process.exit(1); });
