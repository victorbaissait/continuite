'use strict';
/**
 * Essai de la sauvegarde automatique, sans Electron :  npm run test:sauvegarde
 * Deux projets dans un dossier vide et temporaire : chaque projet devient un fichier .continuite, les anciennes
 * copies au-delà de « garder » partent, et le fichier sauvegardé se réimporte.
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { PhpServer, findPhp, devBundledPhp } = require('./php-server');
const sauvegarde = require('./sauvegarde');

(async () => {
  const php = findPhp([devBundledPhp()]);
  if (!php) throw new Error('PHP introuvable : npm run fetch:php');
  const racine = fs.mkdtempSync(path.join(os.tmpdir(), 'continuite-sauvegarde-'));
  const s = new PhpServer({ phpPath: php, appRoot: path.resolve(__dirname, '..'), dataDir: path.join(racine, 'data'), logFile: path.join(racine, 'php.log'), pool: 1 });
  await s.start();
  const echecs = [];
  const verifier = (nom, ok, detail = '') => { console.log(`${ok ? 'OK' : 'KO'} ${nom}${detail ? ` — ${detail}` : ''}`); if (!ok) echecs.push(nom); };
  const json = (chemin, corps) => s.request('/api/index.php?' + chemin, { method: 'POST', body: JSON.stringify(corps), headers: { 'content-type': 'application/json' }, timeout: 30000 });
  try {
    // Deux projets, dont un avec un nom qui gênerait un système de fichiers
    await json('path=saisons', { numero: 1, nom: 'Une' });
    const p2 = JSON.parse((await json('path=projets/creer', { nom: 'Roman : « essai » / v2', type: 'roman' })).body.toString());
    verifier('deux projets créés', Boolean(p2.slug));

    const dossier = path.join(racine, 'sauvegardes');
    const sansDossier = await sauvegarde.sauvegarder(s, { dossier: '', frequence: 'jour' });
    verifier('sans dossier choisi : refus clair', !sansDossier.ok && /dossier/i.test(sansDossier.erreurs[0]));
    const absent = await sauvegarde.sauvegarder(s, { dossier: path.join(racine, 'nulle-part'), frequence: 'jour' });
    verifier('dossier introuvable : refus clair', !absent.ok && /introuvable/.test(absent.erreurs[0]));

    fs.mkdirSync(dossier);
    const t0 = new Date('2026-01-01T10:00:00');
    const reglages = { dossier, frequence: 'jour', garder: 2 };
    const encore = async (date, plus = {}) => { const b = await sauvegarde.sauvegarder(s, { ...reglages, ...plus }, date); reglages.copies = b.copies; return b; };
    const b1 = await encore(t0);
    verifier('première sauvegarde', b1.ok && b1.projets === 2 && b1.octets > 0, JSON.stringify({ projets: b1.projets, octets: b1.octets, erreurs: b1.erreurs }));
    const sousDossiers = fs.readdirSync(dossier);
    verifier('un dossier par projet, au nom sûr', sousDossiers.length === 2 && sousDossiers.every(d => !/[\\/:*?"<>|]/.test(d)), sousDossiers.join(' · '));
    for (let i = 1; i <= 3; i++) await encore(new Date(t0.getTime() + i * 60000));
    const copies = sousDossiers.map(d => fs.readdirSync(path.join(dossier, d)).filter(f => f.endsWith('.continuite')).length);
    verifier('les anciennes copies partent (2 gardées)', copies.every(n => n === 2), copies.join(', '));
    const gardees = fs.readdirSync(path.join(dossier, sousDossiers[0])).sort();
    verifier('ce sont les plus récentes qui restent', gardees.every(f => /10h0[23]m/.test(f)), gardees.join(' · '));
    verifier('aucun fichier partiel laissé', !fs.readdirSync(dossier, { recursive: true }).some(f => String(f).endsWith('.partiel')));

    // Ce que l'app n'a pas fait elle-même ne part jamais : une copie renommée, celle d'un autre ordinateur
    const a0 = path.join(dossier, sousDossiers[0]);
    const renommee = path.join(a0, 'avant la grande coupe.continuite');
    fs.renameSync(path.join(a0, gardees[0]), renommee);
    const autre = path.join(a0, 'Autre ordinateur 2025-01-01 10h00m00.continuite');
    fs.copyFileSync(renommee, autre);
    for (let i = 4; i <= 7; i++) await encore(new Date(t0.getTime() + i * 60000));
    verifier('une copie renommée ou venue d\'ailleurs reste', fs.existsSync(renommee) && fs.existsSync(autre) && fs.readdirSync(a0).length === 4, fs.readdirSync(a0).join(' · '));

    // Une réponse coupée en route n'est pas une sauvegarde
    for (const [nom, repondre] of [['coupée', r => { r.writeHead(200, { 'content-length': 5000 }); r.write('PK' + 'x'.repeat(100)); setTimeout(() => r.destroy(), 30); }], ['vide', r => r.end()], ['qui n\'en est pas une', r => r.end('Fatal error: Allowed memory size')]]) {
      const faux = require('node:http').createServer((q, r) => repondre(r));
      await new Promise(r => faux.listen(0, '127.0.0.1', r));
      const cible = path.join(racine, 'recue.continuite');
      let refus = '';
      try { await sauvegarde.telecharger({ port: faux.address().port, secret: 'x', headers: () => ({}) }, '', cible); } catch (e) { refus = e.message; }
      verifier(`une copie ${nom} est refusée, sans rien laisser`, Boolean(refus) && !fs.existsSync(cible), refus);
      faux.closeAllConnections?.();
      faux.close();
    }

    // Un seul projet raté : lui seul est repris
    const reprise = await sauvegarde.sauvegarder(s, reglages, new Date(t0.getTime() + 9 * 60000), undefined, [p2.slug]);
    verifier('reprendre seulement le projet raté', reprise.ok && reprise.projets === 1, JSON.stringify({ projets: reprise.projets, erreurs: reprise.erreurs }));

    // Un projet abîmé ne prive pas les autres de leur sauvegarde de chaque jour
    const abime = JSON.parse((await json('path=projets/creer', { nom: 'Abîmé', type: 'roman' })).body.toString());
    fs.writeFileSync(path.join(racine, 'data', 'projets', abime.slug, 'sitcom.db'), 'rien de lisible');
    const dossierJ = path.join(racine, 'jours');
    fs.mkdirSync(dossierJ);
    let rj = { dossier: dossierJ, frequence: 'jour', garder: 9 };
    let essais = 0;
    let reprises = 0;
    for (let h = 0; h < 72; h += 6) {
      const quand = new Date(t0.getTime() + h * 3600000);
      if (!sauvegarde.aFaire(rj, 'jour', quand.getTime())) continue;
      const rates = sauvegarde.aReprendre(rj, quand.getTime());
      essais++;
      if (rates) reprises++;
      rj = sauvegarde.apres(rj, await sauvegarde.sauvegarder(s, rj, quand, undefined, rates), rates);
    }
    const parJour = fs.readdirSync(dossierJ).filter(d => d !== 'Abîmé'.normalize('NFC')).map(d => fs.readdirSync(path.join(dossierJ, d)).length);
    verifier('un projet abîmé : les autres sont sauvegardés chaque jour, lui est retenté', essais === 12 && reprises === 9 && parJour.length === 2 && parJour.every(n => n === 3), JSON.stringify({ essais, reprises, parJour }));
    fs.rmSync(path.join(racine, 'data', 'projets', abime.slug), { recursive: true });
    const guerie = new Date(t0.getTime() + 60 * 3600000);
    const finie = sauvegarde.apres(rj, await sauvegarde.sauvegarder(s, rj, guerie, undefined, [abime.slug]), [abime.slug]);
    verifier('la reprise réussie ne retarde pas la prochaine sauvegarde des autres', finie.derniere === t0.getTime() + 48 * 3600000 && sauvegarde.aReprendre(finie, guerie.getTime()) === null, String(finie.derniere - t0.getTime()));

    // Noms que Windows refuse, dossier à la racine d'un disque
    verifier('noms réservés de Windows, point final', sauvegarde.nomSur('Nul') === 'Projet Nul' && sauvegarde.nomSur('aux.') === 'Projet aux' && sauvegarde.nomSur('Et alors...') === 'Et alors' && sauvegarde.nomSur('Nulle part') === 'Nulle part' && sauvegarde.nomSur('...') === 'Projet');
    const { dansDossier } = require('./fichiers');
    verifier('dossier à la racine d\'un disque', dansDossier('E:\\Projet\\a.continuite', 'E:\\', path.win32) && dansDossier('E:\\b\\a', 'E:\\b', path.win32) && !dansDossier('E:\\bis\\a', 'E:\\b', path.win32) && dansDossier('/a', '/', path.posix));

    // Sauvegardes chiffrées : rien en clair dans le dossier, le bon mot de passe rouvre, le mauvais non
    const dossierC = path.join(racine, 'chiffrees');
    fs.mkdirSync(dossierC);
    const sansMdp = await sauvegarde.sauvegarder(s, { dossier: dossierC, frequence: 'jour', garder: 2, chiffre: true }, new Date('2026-01-02T10:00:00'));
    verifier('chiffrée sans mot de passe : refusée', !sansMdp.ok && /mot de passe/.test(sansMdp.erreurs.join(' ')));
    const bc = await sauvegarde.sauvegarder(s, { dossier: dossierC, frequence: 'jour', garder: 2, chiffre: true }, new Date('2026-01-02T11:00:00'), 'un mot de passe solide');
    const fichiersC = fs.readdirSync(dossierC, { recursive: true }).map(String).filter(f => f.endsWith('.continuite')).map(f => path.join(dossierC, f));
    verifier('sauvegarde chiffrée', bc.ok && fichiersC.length === 2 && fichiersC.every(f => sauvegarde.estChiffre(f)), JSON.stringify(bc.erreurs));
    verifier('aucun fichier en clair dans le dossier', fichiersC.every(f => !fs.readFileSync(f).subarray(0, 2).equals(Buffer.from('PK'))) && !fs.readdirSync(dossierC, { recursive: true }).some(f => /partiel/.test(String(f))));
    const clair = path.join(racine, 'clair.continuite');
    await sauvegarde.dechiffrerFichier(fichiersC[0], clair, 'un mot de passe solide');
    verifier('le bon mot de passe rouvre un vrai projet', fs.readFileSync(clair).subarray(0, 2).equals(Buffer.from('PK')));
    let refuse = false;
    try { await sauvegarde.dechiffrerFichier(fichiersC[0], path.join(racine, 'faux'), 'pas le bon'); } catch { refuse = !fs.existsSync(path.join(racine, 'faux')); }
    verifier('le mauvais mot de passe est refusé, sans rien laisser', refuse);
    verifier('la liste signale les copies chiffrées', sauvegarde.lister({ dossier: dossierC }).every(x => x.chiffre));

    // Le fichier sauvegardé se rouvre : l'import l'accepte
    const unFichier = path.join(dossier, sousDossiers[0], fs.readdirSync(path.join(dossier, sousDossiers[0]))[0]);
    const apercu = await s.request('/api/index.php?path=projets/apercu_import', { method: 'POST', body: fs.readFileSync(unFichier), headers: { 'content-type': 'application/octet-stream' }, timeout: 60000 });
    const a = JSON.parse(apercu.body.toString());
    verifier('la sauvegarde se réimporte', apercu.status === 200 && Boolean(a.jeton), a.error || a.nom);

    verifier('« une fois par jour » : à faire après 24 h', sauvegarde.aFaire({ dossier, frequence: 'jour', derniere: 0 }, 'jour') && !sauvegarde.aFaire({ dossier, frequence: 'jour', derniere: Date.now() }, 'jour'));
    verifier('« à la fermeture » : seulement en quittant', sauvegarde.aFaire({ dossier, frequence: 'fermeture' }, 'fermeture') && !sauvegarde.aFaire({ dossier, frequence: 'fermeture' }, 'jour'));
    verifier('« jamais » : rien', !sauvegarde.aFaire({ dossier, frequence: 'non' }, 'jour') && !sauvegarde.aFaire({ dossier, frequence: 'non' }, 'fermeture'));
    verifier('réglages abîmés : valeurs sûres', JSON.stringify(sauvegarde.nettoyerReglages({ frequence: 'toujours', garder: -5, dossier: 3 })) === JSON.stringify({ dossier: '', frequence: 'non', garder: 1, derniere: 0, complete: 0, resultat: null, chiffre: false, copies: null }));
  } finally {
    await s.stop();
    fs.rmSync(racine, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
  if (echecs.length) { console.error(`\n${echecs.length} échec(s)`); process.exit(1); }
  console.log('\nSauvegarde automatique : tout est bon.');
})().catch(e => { console.error('✗ ' + e.message); process.exit(1); });
