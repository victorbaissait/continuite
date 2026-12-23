'use strict';
/**
 * Essai du dossier surveillé, sans l'app :  npm run test:surveillance
 * Un faux import note ce qu'on lui envoie ; les fichiers sont écrits dans un dossier temporaire.
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { Surveillance, nomVersEpisode, ignore } = require('./surveillance');

const echecs = [];
const verifier = (nom, ok, detail = '') => { console.log(`${ok ? 'OK' : 'KO'} ${nom}${detail ? ` — ${detail}` : ''}`); if (!ok) echecs.push(nom); };

(async () => {
  // Les noms de fichier
  const n = nom => { const e = nomVersEpisode(nom); return e ? `${e.saison}:${e.numero}` : null; };
  verifier('« S2E05 Titre.fdx »', n('S2E05 Titre.fdx') === '2:5');
  verifier('« 2x05.fountain »', n('2x05.fountain') === '2:5');
  verifier('« Saison 1 episode 25.montage »', n('Saison 1 episode 25.montage') === '1:25');
  verifier('« saison 3 épisode 2.docx »', n('saison 3 épisode 2.docx') === '3:2');
  verifier('sans numéro : ignoré', n('Notes.docx') === null && n('S0E00.txt') === null);
  verifier('anciennes copies laissées de côté', ignore('saison 1 episode 1 [old].montage') && ignore('S1E02 copie.fdx') && ignore('~$S1E02.docx') && !ignore('S1E02.fdx'));
  verifier('« L\'ancien », « La copie » sont des titres', ['S1E04 L\'ancien testament.fdx', 'S1E05 La copie.fdx', 'S1E06 L’ancienne maison.docx', 'S1E07_La_sauvegarde.txt', 'S1E08 Colditz.txt', 'S1E09 The Old Man.fdx'].every(f => !ignore(f))
    && ['S1E02 Titre - copie 2.fdx', 'backup S1E02.fdx', 'S1E02 (ancienne version).docx', 'S1E02_old.txt', 'S1E02 Titre ancien.fdx', 'Copie de S1E02.docx'].every(f => ignore(f)));

  // Les mots de chaque projet, et les noms que l'app donne à ses propres exports
  const dit = (nom, haut, unite, un = false) => { const e = nomVersEpisode(nom, { haut, unite, un }); return e ? `${e.saison}:${e.numero}:${e.titre}` : null; };
  const cas = [
    ['Chapitre 5 - Le retour.docx', 'livre', 'chapitre', true, '1:5:Le retour'], ['Ch05 Le retour.fountain', 'livre', 'chapitre', true, '1:5:Le retour'], ['chapitre_12.docx', 'livre', 'chapitre', true, '1:12:'],
    ['Chapitre XII.docx', 'livre', 'chapitre', true, '1:12:'], ['Livre 2 chapitre 5.docx', 'livre', 'chapitre', false, '2:5:'], ['Tome 2, chapitre 5 La mer.docx', 'livre', 'chapitre', false, '2:5:La mer'],
    ['L2 Ch05 La mer.fountain', 'livre', 'chapitre', false, '2:5:La mer'], ['Chapitre 5.docx', 'livre', 'chapitre', false, null], ['Partie 3 chapitre 5.docx', 'livre', 'chapitre', true, null], ['Partie 3 chapitre 5.docx', 'partie', 'chapitre', false, '3:5:'],
    ['Acte II scène 3.txt', 'acte', 'scene', false, '2:3:'], ['Acte IV, Scène IX - Le bal.docx', 'acte', 'scene', false, '4:9:Le bal'], ['A2 Sc05 Le bal.fountain', 'acte', 'scene', false, '2:5:Le bal'], ['acte 1 scene 12.txt', 'acte', 'scene', false, '1:12:'],
    ['Album 2 planche 5.docx', 'album', 'planche', false, '2:5:'], ['Pl05 Le port.fountain', 'album', 'planche', true, '1:5:Le port'], ['Tome 1 page 12.txt', 'tome', 'planche', false, '1:12:'],
    ['Acte 2 Le voyage.fountain', 'film', 'acte', true, '1:2:Le voyage'], ['C2 Spot 5 Lessive.fountain', 'campagne', 'spot', false, '2:5:Lessive'], ['Chapitre 2 lieu 5.txt', 'chapitre', 'lieu', false, '2:5:'],
    ['Partie 2 chapitre 5.fdx', 'partie', 'chapitre', false, '2:5:'], ['S2E05 Titre.fdx', 'livre', 'chapitre', true, '2:5:Titre'],
    // Une série ne prend pas une scène pour un épisode, et un mot ordinaire n'est pas un numéro
    ['Acte 1 scène 3.fdx', 'saison', 'episode', false, null], ['Chapitre 5.docx', 'saison', 'episode', false, null], ['Le vieux chapitre.docx', 'livre', 'chapitre', true, null], ['Notes sur les personnages.docx', 'livre', 'chapitre', true, null],
    ['Chapitre v2.docx', 'livre', 'chapitre', true, null], ['Archives 1987.docx', 'livre', 'chapitre', true, null],
  ];
  const rates = cas.filter(([nom, haut, unite, un, attendu]) => dit(nom, haut, unite, un) !== attendu).map(([nom, haut, unite, un, attendu]) => `${nom} : ${dit(nom, haut, unite, un)} au lieu de ${attendu}`);
  verifier(`${cas.length} noms dans les mots de chaque projet`, rates.length === 0, rates.join(' ; '));

  const dossier = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-surv-'));
  const passe = Date.now() / 1000 - 60;
  const ecrire = (nom, texte, age = 0) => { const f = path.join(dossier, nom); fs.mkdirSync(path.dirname(f), { recursive: true }); fs.writeFileSync(f, texte); fs.utimesSync(f, passe + age, passe + age); return f; };
  const appels = [];
  // Le faux projet : l'épisode 1:1 a déjà un script, les autres sont vides
  const scripts = { '1:1': 'ancien' };
  const importer = async a => {
    appels.push(a);
    const cle = `${a.saison}:${a.numero}`;
    const texte = a.octets.toString();
    if (scripts[cle] && !a.remplacer) return { statut: 'existe' };
    if (scripts[cle] === texte) return { statut: 'identique' };
    const statut = scripts[cle] ? 'remplace' : 'importe';
    scripts[cle] = texte;
    return { statut, id: 1 };
  };
  const evenements = [];
  let enregistre = null;
  const s = new Surveillance({ importer, prevenir: e => evenements.push(e), enregistrer: e => { enregistre = JSON.parse(JSON.stringify(e)); }, intervalle: 3600000 });
  try {
    ecrire('S1E01.fountain', 'nouveau 1');
    ecrire('S1E02.fountain', 'deux');
    ecrire('Saison 1/saison 1 episode 3 [old].fountain', 'vieux trois');
    ecrire('Saison 1/S1E03.fdx', 'trois', 10);
    ecrire('S1E03 brouillon.txt', 'trois plus ancien', 5);
    ecrire('notes.txt', 'rien à voir');
    ecrire('photo.png', 'image');

    // Premier passage : les épisodes vides sont remplis, celui qui a un script n'est pas touché
    await s.choisir('', dossier);
    verifier('premier passage : épisodes vides remplis', scripts['1:2'] === 'deux' && scripts['1:3'] === 'trois', JSON.stringify(scripts));
    verifier('premier passage : script existant intact', scripts['1:1'] === 'ancien');
    verifier('le fichier le plus récent gagne, « old » ignoré', appels.filter(a => a.numero === 3).length === 1 && appels.find(a => a.numero === 3).nom === 'S1E03.fdx');
    verifier('les autres fichiers sont ignorés', !appels.some(a => /notes|photo/.test(a.nom)));
    verifier('deux événements', evenements.length === 2, JSON.stringify(evenements.map(e => e.statut)));

    // Rien n'a changé : aucun appel
    const avant = appels.length;
    await s.verifier();
    verifier('rien de changé : aucun import', appels.length === avant);

    // Le fichier d'un épisode qui a un script change : il est repris
    ecrire('S1E01.fountain', 'nouveau 1, réécrit', 30);
    await s.verifier();
    verifier('fichier modifié : script repris', scripts['1:1'] === 'nouveau 1, réécrit' && evenements.at(-1).statut === 'remplace', JSON.stringify([scripts['1:1'], evenements.map(e => e.statut)]));

    // Même date mais contenu identique (fichier « touché ») : rien
    const avant2 = appels.length;
    const f = path.join(dossier, 'S1E02.fountain');
    fs.utimesSync(f, passe + 40, passe + 40);
    await s.verifier();
    verifier('fichier touché sans changement : rien', appels.length === avant2);

    // Un fichier en cours d'écriture (modifié à l'instant) attend le tour suivant
    fs.writeFileSync(path.join(dossier, 'S1E04.txt'), 'quatre');
    await s.verifier();
    verifier('fichier en cours d\'écriture : attend', !scripts['1:4']);
    fs.utimesSync(path.join(dossier, 'S1E04.txt'), passe + 50, passe + 50);
    await s.verifier();
    verifier('puis il est repris', scripts['1:4'] === 'quatre');

    // Une erreur d'import est notée, et l'app ne la redemande pas tant que le fichier ne change pas
    const s2 = new Surveillance({ importer: async () => { throw new Error('illisible'); }, intervalle: 3600000 });
    ecrire('S2E01.fdx', 'abîmé');
    await s2.choisir('autre', dossier);
    verifier('erreur notée dans le journal', s2.journal('autre').some(j => j.statut === 'erreur' && j.erreur === 'illisible'));

    // Un vieux fichier, une copie en cours ou une panne ne remplacent ni ne perdent un script
    const d4 = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-surv4-'));
    try {
      const mettre = (nom, texte, age) => { const c = path.join(d4, nom); fs.writeFileSync(c, texte); if (age !== null) fs.utimesSync(c, passe + age, passe + age); return c; };
      const app = { '1:1': 'app 1', '1:2': 'app 2' };
      let panne = false;
      const s4 = new Surveillance({ intervalle: 3600000, importer: async a => {
        if (panne) throw new Error('occupé');
        const cle = `${a.saison}:${a.numero}`;
        if (app[cle] && !a.remplacer) return { statut: 'existe' };
        app[cle] = a.octets.toString();
        return { statut: 'remplace' };
      } });
      mettre('S1E01 v1.txt', 'vieux', 0);
      const v2 = mettre('S1E01 v2.txt', 'récent', 10);
      const copie = mettre('S1E02.txt', 'copie en cours', null);
      await s4.choisir('', d4);
      fs.utimesSync(copie, passe, passe);
      await s4.verifier();
      verifier('fichier copié pendant le choix : script intact', app['1:2'] === 'app 2', app['1:2']);
      fs.unlinkSync(v2);
      await s4.verifier();
      verifier('le plus récent supprimé : le vieux ne revient pas', app['1:1'] === 'app 1', app['1:1']);
      panne = true;
      mettre('S1E02.txt', 'réécrit', 50);
      await s4.verifier();
      await s4.verifier();
      panne = false;
      await s4.verifier();
      verifier('import raté puis retenté', app['1:2'] === 'réécrit' && s4.journal('').filter(j => j.statut === 'erreur').length === 1, app['1:2']);
      s4.arreter();
    } finally { fs.rmSync(d4, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 }); }

    // Dossier à la racine d'un disque (« E:\\ », ici un dossier qui finit par une barre) : ce qui a été vu n'est pas oublié
    const d5 = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-surv5-'));
    try {
      fs.writeFileSync(path.join(d5, 'S1E01.txt'), 'fichier');
      fs.utimesSync(path.join(d5, 'S1E01.txt'), passe, passe);
      const app = { '1:1': 'app' };
      const s5 = new Surveillance({ intervalle: 3600000, importer: async a => { if (!a.remplacer) return { statut: 'existe' }; app['1:1'] = a.octets.toString(); return { statut: 'remplace' }; } });
      await s5.choisir('', d5 + path.sep);
      await s5.verifier();
      await s5.verifier();
      verifier('racine d\'un disque : le script de l\'app n\'est pas remplacé en boucle', app['1:1'] === 'app', app['1:1']);
      const futur = Date.now() / 1000 + 86400;
      fs.writeFileSync(path.join(d5, 'S1E01.txt'), 'daté de demain');
      fs.utimesSync(path.join(d5, 'S1E01.txt'), futur, futur);
      await s5.verifier();
      verifier('fichier daté du futur : lu quand même', app['1:1'] === 'daté de demain', app['1:1']);
      s5.arreter();
    } finally { fs.rmSync(d5, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 }); }

    // Un roman : « Chapitre 1 » va au bon chapitre ; au passage depuis une version qui ne le comprenait pas, il ne remplace rien tant qu'on ne l'a pas modifié
    const d6 = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-surv6-'));
    try {
      const mettre = (nom, texte, age) => { const c = path.join(d6, nom); fs.writeFileSync(c, texte); fs.utimesSync(c, passe + age, passe + age); };
      const app = { '1:1': 'chapitre de l\'app' };
      const recevoir = async a => { const cle = `${a.saison}:${a.numero}`; if (app[cle] && !a.remplacer) return { statut: 'existe' }; app[cle] = a.octets.toString(); return { statut: 'remplace' }; };
      mettre('Chapitre 1.docx', 'vieux chapitre 1', 0);
      mettre('Chapitre 2 - La mer.docx', 'chapitre 2', 0);
      let mots = null, garde = null;
      const s6 = new Surveillance({ intervalle: 3600000, importer: recevoir, enregistrer: e => { garde = JSON.parse(JSON.stringify(e)); }, etat: { dossiers: { r: d6 }, vus: {}, journal: [] },
        mots: async () => { if (!mots) throw new Error('app occupée'); return mots; } });
      await s6.verifier();
      verifier('mots du projet inconnus : rien n\'est lu', Object.keys(app).length === 1 && Object.keys(s6.etat.vus).length === 0);
      mots = { haut: 'livre', unite: 'chapitre', un: true };
      await s6.verifier();
      verifier('après la mise à jour : le chapitre écrit reste, le chapitre vide est rempli', app['1:1'] === 'chapitre de l\'app' && app['1:2'] === 'chapitre 2', JSON.stringify(app));
      mettre('Chapitre 1.docx', 'chapitre 1 réécrit', 30);
      mettre('Chapitre 3.docx', 'chapitre 3', 30);
      await s6.verifier();
      verifier('puis un chapitre modifié est repris', app['1:1'] === 'chapitre 1 réécrit' && app['1:3'] === 'chapitre 3', JSON.stringify(app));
      // Un fichier que les mots du projet ne lisaient pas au choix du dossier : même règle si les mots changent
      app['1:4'] = 'chapitre 4 de l\'app';
      mettre('Page 4.docx', 'vieille page 4', 0);
      await s6.choisir('r', d6);
      mots = { haut: 'album', unite: 'page', un: true };
      await s6.verifier();
      verifier('mots changés après le choix du dossier : rien n\'est remplacé', app['1:4'] === 'chapitre 4 de l\'app' && garde.lecture.r === 2, JSON.stringify(app));
      s6.arreter();
    } finally { fs.rmSync(d6, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 }); }

    // État enregistré, puis arrêt
    verifier('état enregistré', enregistre && enregistre.dossiers[''] === dossier && Object.keys(enregistre.vus).length >= 4);
    s.retirer('');
    verifier('arrêter oublie le dossier', s.dossier('') === null);
    // Dossier disparu : pas de plantage
    const s3 = new Surveillance({ importer, intervalle: 3600000, etat: { dossiers: { x: path.join(dossier, 'nexiste-pas') } } });
    verifier('dossier disparu : rien ne casse', Array.isArray(await s3.verifier()));
    s.arreter(); s2.arreter(); s3.arreter();
  } finally {
    fs.rmSync(dossier, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
  if (echecs.length) { console.error(`\n${echecs.length} échec(s)`); process.exit(1); }
  console.log('\nDossier surveillé : tout est bon.');
})().catch(e => { console.error('✗ ' + (e.stack || e.message)); process.exit(1); });
