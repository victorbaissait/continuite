'use strict';
/**
 * Le dossier surveillé : on écrit dans Final Draft, Word, Fountain ou Montage, l'app reprend le script toute seule.
 * Un fichier « Saison 2 épisode 5 », « S2E05 » ou « 2x05 » va dans cet épisode ; l'ancien texte part dans les Versions.
 * Dans les autres projets, le nom parle comme le projet : « Livre 2 chapitre 5 », « Acte II scène 3 », « Chapitre 12 » quand il n'y a qu'un livre.
 * Au choix du dossier, seuls les épisodes encore sans script sont remplis : rien n'est écrasé sans qu'on ait modifié le fichier.
 */
const crypto = require('node:crypto');
const { dansDossier } = require('./fichiers');
const fs = require('node:fs');
const path = require('node:path');

const EXTENSIONS = new Set(['.fountain', '.txt', '.md', '.fdx', '.montage', '.celtx', '.highland', '.fadein', '.docx', '.odt', '.rtf', '.html', '.htm']);
const TAILLE_MAX = 40 * 1024 * 1024;
const FICHIERS_MAX = 3000;
const PROFONDEUR_MAX = 3;
// Un fichier modifié il y a moins de 3 s est peut-être encore en train d'être écrit : on attend le tour suivant
const CALME_MS = 3000;
const ESSAIS_MAX = 4;

// Comment un nom de fichier dit chaque niveau : le mot, et l'abréviation des exports de l'app (« A2 Sc05 », « Ch12 »)
const LIVRES = 'livre|tome|volume|vol|album';
const NIVEAUX = {
  saison: 'saison|s', livre: `${LIVRES}|l`, tome: `${LIVRES}|t`, volume: `${LIVRES}|v`, album: `${LIVRES}|a`, partie: 'partie|p', film: 'film|f', acte: 'acte|a', campagne: 'campagne|c',
  chapitre: 'chapitre|chap|ch|c', episode: '[ée]pisode|[ée]p|e', planche: 'planche|page|pl|p', page: 'page|planche|pl|p', scene: 'sc[èe]ne|sc', tableau: 'tableau|t', spot: 'spot', lieu: 'lieu',
};
const SERIE = { haut: 'saison', unite: 'episode', un: false };
// « 5 », « 05 », « n° 5 » ou, après un espace, « V »
const niveau = mot => `(?<!\\p{L})(?:${NIVEAUX[mot] || mot})[\\s._-]*(?:n°\\s*)?(\\d{1,3}|(?<=[\\s._-])[ivx]{1,7}(?!\\p{L}))(?!\\d)`;
const enNombre = t => (/^\d/.test(t) ? Number(t) : [...t.toLowerCase()].reduce((total, c, i, tous) => {
  const v = { i: 1, v: 5, x: 10 }, ici = v[c], suivant = v[tous[i + 1]] || 0;
  return total + (ici < suivant ? -ici : ici);
}, 0));

// Le même découpage que l'import (assets/js/projets.js _lireNomFichier), puis les mots du projet : { haut, unite, un } (un : il n'a qu'un livre ou qu'un album)
function nomVersEpisode(nom, mots = SERIE) {
  const base = nom.replace(/\.[^.]+$/, '');
  const motifs = [/S(\d{1,2})\s*[-_ ]?\s*[EX]\s*(\d{1,3})/i, /(?<!\d)(\d{1,2})x(\d{1,3})(?!\d)/i, /saison\s*(\d{1,2}).*?[ée]p(?:isode)?\s*(\d{1,3})/i];
  for (const motif of motifs) {
    const m = base.normalize('NFC').match(motif);
    if (m && Number(m[1]) > 0 && Number(m[2]) > 0) {
      return { saison: Number(m[1]), numero: Number(m[2]), titre: titreSans(base, m[0]) };
    }
  }
  const lu = base.normalize('NFC');
  const deux = lu.match(new RegExp(`${niveau(mots.haut)}.*?${niveau(mots.unite)}`, 'iu'));
  if (deux) return enNombre(deux[1]) > 0 && enNombre(deux[2]) > 0 ? { saison: enNombre(deux[1]), numero: enNombre(deux[2]), titre: titreSans(base, deux[0]) } : null;
  // « Partie 3 chapitre 5 » dans un roman d'un seul livre : on ne sait pas de quel chapitre 5 il s'agit
  const seul = mots.un && lu.match(new RegExp(niveau(mots.unite), 'iu'));
  if (!seul || !(enNombre(seul[1]) > 0) || new RegExp(`(?<!\\p{L})(?:saison|${LIVRES}|partie|film|acte)[\\s._-]*(?:\\d|[ivx]+(?!\\p{L}))`, 'iu').test(lu.replace(seul[0], ' '))) return null;
  return { saison: 1, numero: enNombre(seul[1]), titre: titreSans(base, seul[0]) };
}
const titreSans = (base, repere) => base.normalize('NFC').replace(repere, '').replace(/^[\s_.:-]+|[\s_.:-]+$/g, '').replace(/_/g, ' ').slice(0, 200);

// Les fichiers à laisser de côté : cachés, temporaires de Word, anciennes copies. « L'ancien » ou « La copie » sont des titres (même règle dans projets.js)
const ANCIENNE_COPIE = /(?<!(?:^|[^\p{L}])(?:l|d|le|la|les|un|une|des|du|de|cet|cette|mon|ton|son|ma|ta|sa|notre|votre|leur|the|an?|my|your|his|her|our|their)['’\s_]+)(?<!\p{L})(?:old|ancien(?:ne)?|copie|copy|backup|sauvegarde)(?!\p{L})/iu;
function ignore(nom) {
  return nom.startsWith('.') || nom.startsWith('~$') || ANCIENNE_COPIE.test(nom.normalize('NFC'));
}

function scanner(dossier, lire = nomVersEpisode) {
  const fichiers = [];
  const parcourir = (d, profondeur) => {
    let entrees;
    try { entrees = fs.readdirSync(d, { withFileTypes: true }); } catch { return; }
    for (const e of entrees) {
      if (fichiers.length >= FICHIERS_MAX) return;
      if (e.name.startsWith('.')) continue;
      const chemin = path.join(d, e.name);
      if (e.isDirectory()) { if (profondeur < PROFONDEUR_MAX) parcourir(chemin, profondeur + 1); continue; }
      if (!e.isFile() || !EXTENSIONS.has(path.extname(e.name).toLowerCase()) || ignore(e.name)) continue;
      const ep = lire(e.name);
      if (!ep) continue;
      try {
        const st = fs.statSync(chemin);
        if (st.size > 0 && st.size <= TAILLE_MAX) fichiers.push({ chemin, nom: e.name, taille: st.size, mtime: st.mtimeMs, ...ep });
      } catch { /* fichier disparu entre-temps */ }
    }
  };
  parcourir(dossier, 0);
  return fichiers;
}

// Pour chaque épisode, le fichier modifié le plus récemment
function parEpisode(fichiers) {
  const choix = new Map();
  for (const f of fichiers) {
    const cle = `${f.saison}:${f.numero}`;
    if (!choix.has(cle) || choix.get(cle).mtime < f.mtime) choix.set(cle, f);
  }
  return [...choix.values()];
}

const empreinte = octets => crypto.createHash('sha256').update(octets).digest('hex');

/**
 * Surveille un dossier par projet.
 * importer({ projet, nom, octets, saison, numero, titre, remplacer }) → { statut, id }
 * prevenir(evenement) : un script vient d'être repris (pour les fenêtres)
 * mots(projet) → { haut, unite, un } : les mots des deux niveaux du projet
 * etat : { dossiers: { projet: chemin }, vus: { « projet\0chemin »: { taille, mtime, sha } }, journal: [] } ; enregistrer(etat) le garde
 */
// Deux projets peuvent surveiller le même dossier : chacun note ce qu'il a déjà vu
const cleVu = (projet, chemin) => `${projet}\0${chemin}`;

// Les noms compris par cette version : 2 depuis « Chapitre 12 » et « Acte II scène 3 ». Avant, seulement ceux-ci :
const LECTURE = 2;
const ANCIENNE_LECTURE = /S\d{1,2}\s*[-_ ]?\s*[EX]\s*\d{1,3}|(?<!\d)\d{1,2}x\d{1,3}(?!\d)|saison\s*\d{1,2}.*?[ée]p(?:isode)?\s*\d{1,3}/i;

// Un état abîmé, ou celui d'une version d'avant (sans le projet dans la clé), redevient utilisable
function nettoyerEtat(brut) {
  const o = v => (v && typeof v === 'object' && !Array.isArray(v) ? v : {});
  const e = o(brut);
  const dossiers = Object.fromEntries(Object.entries(o(e.dossiers)).filter(([, d]) => typeof d === 'string' && d));
  const vus = {};
  for (const [c, vu] of Object.entries(o(e.vus))) {
    if (!vu || typeof vu !== 'object') continue;
    if (c.includes('\0')) vus[c] = vu;
    else for (const [projet, d] of Object.entries(dossiers)) if (dansDossier(c, d)) vus[cleVu(projet, c)] = vu;
  }
  return { dossiers, vus, lecture: { ...o(e.lecture) }, journal: (Array.isArray(e.journal) ? e.journal : []).filter(j => j && typeof j === 'object') };
}

class Surveillance {
  constructor({ importer, mots = async () => SERIE, prevenir = () => {}, etat = {}, enregistrer = () => {}, actif = () => true, intervalle = 20000 }) {
    this.importer = importer;
    this.mots = mots;
    this.prevenir = prevenir;
    this.enregistrer = enregistrer;
    this.actif = actif;
    this.intervalle = intervalle;
    this.etat = nettoyerEtat(etat);
    this.observateurs = new Map();
    this.minuteur = null;
    this.enCours = null;
    this.relance = null;
  }

  demarrer() {
    for (const projet of Object.keys(this.etat.dossiers)) this._observer(projet);
    clearInterval(this.minuteur);
    this.minuteur = setInterval(() => this.verifier().catch(() => {}), this.intervalle);
    this.minuteur.unref?.();
    return this.verifier();
  }

  arreter() {
    clearInterval(this.minuteur);
    clearTimeout(this.relance);
    for (const o of this.observateurs.values()) o.close();
    this.observateurs.clear();
  }

  _observer(projet) {
    this.observateurs.get(projet)?.close();
    this.observateurs.delete(projet);
    const dossier = this.etat.dossiers[projet];
    if (!dossier) return;
    try {
      const o = fs.watch(dossier, { recursive: true }, () => {
        clearTimeout(this.relance);
        this.relance = setTimeout(() => this.verifier().catch(() => {}), CALME_MS + 500);
      });
      o.on('error', () => {});
      this.observateurs.set(projet, o);
    } catch { /* le passage régulier suffit */ }
  }

  dossier(projet) {
    return this.etat.dossiers[projet] || null;
  }

  journal(projet) {
    return this.etat.journal.filter(j => j.projet === projet).slice(0, 20);
  }

  async choisir(projet, dossier) {
    await this.enCours;
    this.etat.dossiers[projet] = dossier;
    // Les fichiers déjà là : on oublie ce qu'on en savait, pour que le premier passage remplisse les épisodes vides
    this._oublier(projet);
    // Chacun est marqué « déjà là » : même lu plus tard (copie en cours, app occupée, mots du projet changés), il ne remplacera pas un script existant
    for (const f of scanner(dossier, () => ({}))) this.etat.vus[cleVu(projet, f.chemin)] = { taille: 0, mtime: 0, sha: '', dejaLa: true };
    this.etat.lecture[projet] = LECTURE;
    this.enregistrer(this.etat);
    this._observer(projet);
    return this.verifier({ suite: true });
  }

  retirer(projet) {
    delete this.etat.dossiers[projet];
    delete this.etat.lecture[projet];
    this._oublier(projet);
    this.observateurs.get(projet)?.close();
    this.observateurs.delete(projet);
    this.enregistrer(this.etat);
  }

  _oublier(projet) {
    for (const c of Object.keys(this.etat.vus)) if (c.startsWith(cleVu(projet, ''))) delete this.etat.vus[c];
  }

  // Un passage sur tous les dossiers ; un seul à la fois
  verifier(options = {}) {
    if (this.enCours) return this.enCours.then(() => (options.suite ? this.verifier() : null));
    this.enCours = this._verifier().finally(() => { this.enCours = null; });
    return this.enCours;
  }

  async _verifier() {
    if (!this.actif()) return [];
    const faits = [];
    for (const [projet, dossier] of Object.entries(this.etat.dossiers)) {
      if (!fs.existsSync(dossier)) continue;
      let mots;
      try { mots = await this.mots(projet); } catch { continue; }
      const fichiers = scanner(dossier, nom => nomVersEpisode(nom, mots));
      // Une version d'avant ne comprenait pas « Chapitre 12 » : ces fichiers-là étaient déjà dans le dossier, ils ne remplacent rien tant qu'on ne les modifie pas
      if (this.etat.lecture[projet] !== LECTURE) {
        for (const f of fichiers) if (!this.etat.vus[cleVu(projet, f.chemin)] && !ANCIENNE_LECTURE.test(f.nom.normalize('NFC'))) this.etat.vus[cleVu(projet, f.chemin)] = { taille: 0, mtime: 0, sha: '', dejaLa: true };
        this.etat.lecture[projet] = LECTURE;
      }
      const choisis = new Set(parEpisode(fichiers));
      // Les autres fichiers d'un même épisode (« v1 » à côté de « v2 ») sont notés : si le plus récent disparaît,
      // le vieux ne revient pas remplacer le script. Il ne sera repris que s'il est modifié.
      for (const f of fichiers) if (!choisis.has(f)) this.etat.vus[cleVu(projet, f.chemin)] = { taille: f.taille, mtime: f.mtime, sha: '' };
      for (const f of choisis) {
        if (!this.actif()) break;
        const cle = cleVu(projet, f.chemin);
        const vu = this.etat.vus[cle];
        const memeFichier = vu && vu.taille === f.taille && vu.mtime === f.mtime;
        // Un import raté (app occupée, projet ouvert ailleurs) est retenté quelques fois, puis laissé jusqu'à la prochaine modification
        const aRetenter = memeFichier && vu.echecs > 0 && vu.echecs < ESSAIS_MAX;
        if (memeFichier && !aRetenter) continue;
        // Un fichier daté du futur (horloge d'un autre ordinateur) est lu quand même
        if (Math.abs(Date.now() - f.mtime) < CALME_MS) continue;
        let octets;
        try { octets = fs.readFileSync(f.chemin); } catch { continue; }
        const sha = empreinte(octets);
        if (vu && vu.sha === sha && !aRetenter) { this.etat.vus[cle] = { ...vu, taille: f.taille, mtime: f.mtime }; continue; }
        // Un fichier déjà là au choix du dossier ne touche pas un épisode qui a un script
        const remplacer = !(vu && vu.dejaLa && (!vu.sha || vu.sha === sha));
        let r;
        try {
          r = await this.importer({ projet, nom: f.nom, octets, saison: f.saison, numero: f.numero, titre: f.titre, remplacer });
        } catch (e) {
          r = { statut: 'erreur', erreur: String(e && e.message || e).slice(0, 300) };
        }
        const echecs = r.statut === 'erreur' ? (aRetenter ? vu.echecs : 0) + 1 : 0;
        this.etat.vus[cle] = { taille: f.taille, mtime: f.mtime, sha, ...(echecs ? { echecs, dejaLa: !remplacer } : {}) };
        if (r.statut === 'importe' || r.statut === 'remplace' || echecs === 1) {
          const ev = { projet, nom: f.nom, saison: f.saison, numero: f.numero, statut: r.statut, id: r.id || null, erreur: r.erreur || '', date: new Date().toISOString() };
          this.etat.journal.unshift(ev);
          faits.push(ev);
          this.prevenir(ev);
        }
      }
    }
    this.etat.journal = this.etat.journal.slice(0, 100);
    // Oublier les fichiers qui ont disparu
    const garder = Object.keys(this.etat.vus).filter(c => Object.entries(this.etat.dossiers).some(([p, d]) => c.startsWith(cleVu(p, '')) && dansDossier(c.slice(p.length + 1), d)));
    if (garder.length > 20000) garder.length = 20000;
    this.etat.vus = Object.fromEntries(garder.map(c => [c, this.etat.vus[c]]));
    this.enregistrer(this.etat);
    return faits;
  }
}

module.exports = { Surveillance, nomVersEpisode, ignore, scanner, parEpisode, EXTENSIONS };
