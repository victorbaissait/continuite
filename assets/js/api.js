// assets/js/api.js — Couche API centralisée

// Le nom de l'app (pas celui d'un projet) : aussi dans package.json et api/projets.php
const NOM_APP = 'Continuité';

// App de bureau : Electron ne sait pas afficher prompt(), la fenêtre de saisie de l'app le remplace
if (window.bureau?.promptSync) window.prompt = (message, defaut) => window.bureau.promptSync(String(message ?? ''), defaut == null ? '' : String(defaut));

// Le projet est figé au chargement de la page : un autre onglet qui change de projet ne touche pas celui-ci
const PROJET = (() => { try { return localStorage.getItem('lemenu_projet') || ''; } catch (e) { return ''; } })();
// Adresse relative : la même page marche sous MAMP (/lemenu/) et dans l'app de bureau (à la racine)
const API_BASE = `api/index.php?${PROJET ? `projet=${encodeURIComponent(PROJET)}&` : ''}path=`;

// Ce que le navigateur retient est propre à chaque projet ; le projet d'origine garde ses clés
const cleProjet = cle => (PROJET ? `${cle}@${PROJET}` : cle);

// Une préférence d'affichage (onglet ouvert, vue choisie…). Le stockage du navigateur peut être plein ou fermé :
// l'app continue alors sans la retenir, au lieu de s'arrêter en plein clic
function retenir(cle, valeur) {
  try { localStorage.setItem(cle, valeur); return true; } catch (e) { return false; }
}

// Un nom seul sur sa ligne, en capitales : « PAUL », « ŒDIPE », « M. DUPONT (OFF) ». Le même motif est dans api/db.php
const NOM_CAPITALES = /^((?:(?:LE |LA |L')?(?:MMES|MME|MM|MLLE|MRS|MR|MS|M|DR|PR|ME|STE|ST)\.\s*)?\p{Lu}[\p{Lu}\s'\-\d]{0,35})(\s*\(.*\))?$/u;
// Une apostrophe courbe vaut une droite, une espace insécable une espace : un même script mêle souvent les deux
const typoSimple = t => String(t ?? '').replace(/’/g, "'").replace(/[\u00a0\u202f]/g, ' ');
// Le nom qui parle, seul sur sa ligne (« PAUL (OFF) » donne « PAUL »), ou null. En Fountain, « PAUL ^ » parle en même temps que le
// précédent, et « @McDonald » est un nom malgré ses minuscules. Même règle que nomEnTeteDeReplique dans api/routes.php
function nomSeul(ligne) {
  const l = typoSimple(ligne).trim().replace(/\s*\^$/, '');
  return (l.match(/^@(\p{Lu}[^()]{0,35}?)(\s*\(.*\))?$/u) || l.match(NOM_CAPITALES))?.[1].trim() ?? null;
}
// « DÉCOR : un salon », « SLOGAN : … », « FIN », « LE ROI EST MORT » : ni l'un ni l'autre n'est un nom. Les mêmes motifs sont dans api/genres.php
const LIBELLES = /^(?:(?:titre|sous-titre|texte|super|carton|incrustation|slogan|signature|baseline|accroche|(?:tr[èe]s )?gros plan|plan|vue|(?:contre-?)?plong[ée]e|(?:contre-?)?champ|cadrage|cadre|d[ée]cors?|description|actions?|ambiance|fin|fondu|coupe|g[ée]n[ée]rique|lieux?|moment|notes?|insert|d[ée]tails?|zoom|travelling|panoramique|ext|int|jour|nuit|dessins?|couleurs?|lumi[èe]res?|noir|silence|rideau|entracte|musique|sons?|bruits?|bruitages?|jingle|chanson|costumes?|accessoires?|personnages|distribution|[ée]poque|dur[ée]e|r[ée]f[ée]rences?|transition|sc[èe]ne|s[ée]quence|case|pleine page|double page|logo|packshot|produit|format|cible|indices?|qu[êe]tes?|missions?|objectifs?|r[ée]compenses?|interactions?|conditions?|cin[ée]matique|examiner|regarder|observer|parler|prendre|ramasser|ouvrir|fermer|pousser|tirer|fouiller|lire)(?:\s+(?:\d|de(?!\p{L})|du(?!\p{L})|des(?!\p{L})|d'|à(?!\p{L})|au(?!\p{L})|aux(?!\p{L})|sur(?!\p{L})|sous(?!\p{L})|en(?!\p{L})|dans(?!\p{L})|large|moyen|rapproch|serr[ée]|am[ée]ricain|g[ée]n[ée]ral|principal|secondaire|final|muette?).*)?|(?:page|planche|strip|bande|partie|chapitre|[ée]pisode|saison|acte|tableau|salle|niveau|[ée]tape|choix|option|[ée]nigme|phase|semaine|version)\s*\d.*)$/iu;
const PAS_UN_NOM = /^(?:FONDU|COUPE|G[ÉE]N[ÉE]RIQUE|FIN|DE|DU|DES|AUX?|EN|À|DANS|PAR|SUR|SOUS|AVEC|PUIS|VERS|APR[ÈE]S|AVANT|PENDANT|OK|HTTPS?|WWW)(?!\p{L})|(?<!\p{L})(?:EST|SONT|[ÉE]TAIT|ENTRE|ENTRENT|SORT|SORTENT|VIENT|VIENNENT|VA|VONT|FAIT|FONT|ARRIVE|ARRIVENT|OUVRE|FERME|TOMBE|TOMBENT|REGARDE|REGARDENT|ALLUME|ÉTEINT|BAISSE)(?!\p{L})/u;
// « PAUL : Bonjour. », « GARDE 1 (off) : Bonjour. » : [le nom, sa réplique], ou null. Même règle que repliqueEnLigne dans api/routes.php
function repliqueEnLigne(ligne) {
  const m = typoSimple(ligne).trim().match(/^((?:(?:LE |LA |L')?(?:MMES|MME|MM|MLLE|MRS|MR|MS|M|DR|PR|ME|STE|ST)\.\s*)?\p{Lu}[\p{Lu}\s'\-]{0,25}?(?:(?<=\p{L})\s?\d{1,2})?)\s*(?:\([^()]{1,60}\)\s*)?(?!(?<=\d):\d):\s*(.+)$/u);
  return m && m[1].split(/\s+/).length <= 6 && !LIBELLES.test(m[1]) && !PAS_UN_NOM.test(m[1]) ? [m[1], m[2].trim()] : null;
}
// « FONDU AU NOIR. », « > COUPE À : » : une transition n'est dite par personne
const estTransition = ligne => /^(?:>\s*)?(?:FONDU|COUPE|G[ÉE]N[ÉE]RIQUE|FIN)(?!\p{L})/u.test(ligne) && ligne === ligne.toUpperCase();
// Sous une réplique, « COUPE LE MOTEUR » et « FIN DE LA DISCUSSION ! » se disent. Même règle que transitionSousReplique dans api/routes.php
const transitionSousReplique = ligne => estTransition(ligne) && !/[!?]\s*[»"]?$|^COUPE (?:(?:LE|LA|LES|LUI|MOI|TOUT|TON|TA|TES|[ÇC]A|VITE|DONC)(?!\p{L})|L['’])/u.test(ligne);
// Un en-tête de scène, même numéroté ou en « INT/EXT. ». Le même motif est dans api/db.php
const EN_TETE = /^(?:(?:(?:S[ÉE]Q(?:UENCE)?|SC[ÈE]NE)\.?\s*)?\d{1,4}[A-Z]?\s*[.):\-–—]*\s*)?(?:(?:INT|EXT)\.?\s*[/\-]\s*(?:INT|EXT)(?!\p{L})\.?|I\s*\/\s*E(?!\p{L})\.?|(?:INT|EXT)(?:\.|(?=[\s:–—\-]|$)))/iu;

// Hors des séries et des films, la lecture range chaque scène sous un en-tête fabriqué (« INT. PLAN 2 », « INT. SCÈNE ») : on n'en montre que le lieu
const lieuScene = slug => (['serie', 'film'].includes(Roman.type) ? String(slug ?? '') : String(slug ?? '').replace(/^INT\.\s*(?:SCÈNE$)?/, '').trim());
// Et son nom complet, où rien d'autre ne la désigne : « Scène 2 · CUISINE » dans un roman, « PLAN 2 » dans un spot
function nomScene(slug, rang) {
  const lieu = lieuScene(slug);
  if (Roman.actif) return `Scène ${rang}${lieu ? ` · ${lieu}` : ''}`;
  return lieu || (Roman.theatre ? Roman.traduire('Tout l\'épisode') : Roman.bd ? `Case ${rang}` : 'Ouverture');
}

// Les réglages que le logiciel Beat range à la fin d'un script : ils ne sont pas du texte. Le même motif est dans api/routes.php
const BLOC_BEAT = '\\/\\*[^*{]{0,200}?BEAT:[\\s\\S]*?END_BEAT\\s*\\*\\/';
// Ce que l'auteur met de côté : un passage entre /* et */ ; dans une série ou un film, aussi une note entre [[ et ]], qui ne saute pas
// de ligne vide. Chaque ligne mise de côté devient un signe : il reste autant de lignes. Mêmes règles que marquerCote() et sansCote() en PHP
function marquerCote(texte, notes = true) {
  const t = String(texte ?? '');
  if (!t.includes('/*') && !t.includes('[[')) return t;
  const note = notes && ['serie', 'film'].includes(Roman.type) ? '|\\[\\[(?:(?!\\]\\]|\\n[ \\t\\r]*\\n)[\\s\\S])*\\]\\]' : '';
  return t.replace(/\0/g, '').replace(new RegExp(`${BLOC_BEAT}|\\/\\*[\\s\\S]*?\\*\\/${note}`, 'g'), m => m.replace(/[^\n]+/g, '').replace(/^/gm, '\0'));
}
const lignesHorsCote = texte => marquerCote(texte).replace(/\0/g, '').split('\n');
// Une ligne qui n'était que de côté disparaît ; ailleurs, l'espace en trop s'en va aussi
const effacerMarques = t => t.replace(/^[ \t]*\0[ \t\r\0]*(?:\n|$)/gm, '').replace(/^\0+[ \t]*/gm, '').replace(/[ \t]+\0+(?=[ \t\r.,)]|$)/gm, '').replace(/\0/g, '');
const sansCote = (texte, notes = true) => effacerMarques(marquerCote(texte, notes));
const sansBeat = texte => String(texte ?? '').replace(new RegExp(BLOC_BEAT, 'g'), '');

// Échappe une valeur avant de l'insérer dans du HTML (texte ou attribut).
function esc(value) {
  return String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[c]);
}

// Une image gardée dans le projet : seulement les vraies données d'une image, jusqu'au dernier signe
function imageSure(src) {
  return typeof src === 'string' && /^data:image\/(jpeg|png|webp);base64,[A-Za-z0-9+/]+=*$/.test(src) ? src : '';
}

// Le projet retenu n'existe plus (dossier supprimé, données venues d'un autre ordinateur) :
// on l'oublie et on rouvre le projet principal, au lieu d'afficher une page vide
async function projetDisparu(r) {
  if (!PROJET || r.status !== 404) return false;
  const corps = await r.clone().json().catch(() => null);
  if (corps?.error !== 'Projet introuvable') return false;
  try { localStorage.removeItem('lemenu_projet'); } catch (e) {}
  location.reload();
  return true;
}

// Une demande refusée par le serveur, ou restée sans réponse : le message est fait pour être lu tel quel
class ErreurApi extends Error {
  constructor(message, statut = 0) {
    super(message);
    this.name = 'ErreurApi';
    this.statut = statut;
  }
}

// Les écritures parties et pas encore revenues ; à la fermeture de la page, elles continuent sans elle
const ecrituresEnCours = new Set();
let pageQuittee = false;

function envoyerApi(methode, path, options = {}) {
  if (methode === 'GET') return demanderApi(methode, path, options);
  const petit = typeof options.body === 'string' && options.body.length < 20000;
  const envoi = demanderApi(methode, path, pageQuittee && petit ? { ...options, keepalive: true } : options);
  const suivi = envoi.catch(() => {}).finally(() => ecrituresEnCours.delete(suivi));
  ecrituresEnCours.add(suivi);
  return envoi;
}

async function demanderApi(methode, path, options) {
  let r;
  try {
    r = await fetch(API_BASE + path, { method: methode, ...options });
  } catch (e) {
    throw new ErreurApi(methode === 'GET' ? "L'app ne répond pas." : "L'app ne répond pas : rien n'a été enregistré.");
  }
  if (!r.ok && await projetDisparu(r)) return new Promise(() => {});
  const json = await r.json().catch(() => undefined);
  if (!r.ok) throw new ErreurApi(json?.error || (r.status === 413 ? 'Ce fichier est trop lourd.' : `Le serveur a refusé (erreur ${r.status}).`), r.status);
  if (json === undefined) throw new ErreurApi('Réponse illisible du serveur.', r.status);
  // Dans un roman ou une BD, l'app change ses mots à l'écran : elle note ici ceux qui sont de l'auteur
  if (methode === 'GET' && typeof Roman !== 'undefined' && Roman.mots) {
    if (path === 'analyse_notes') Roman.retenirNotes(json);
    else if (!/^(ecriture_continuite|parcours|dramaturgie)/.test(path)) Roman.retenir(json);
  }
  if (methode !== 'GET') {
    if (json && json.error) throw new ErreurApi(json.error, r.status);
    window.DataStore?.invalidateForMutation(path);
  }
  return json;
}

// Un double clic sur « Créer » ne crée qu'une fois : la même création, redemandée aussitôt, est ignorée
const CREATIONS = /^(episodes|saisons|personnages|lieux|themes|bible_notes|promesses|lecteurs|personnage_moments|personnage_signatures|etats|lecteurs\/\d+\/(episodes|critiques|episodes\/\d+\/critiques)|projets\/(creer|dupliquer|modele))$/;
const derniereCreation = { cle: '', jusqua: 0 };

const enJson = data => ({ headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) });

// Toute écriture refusée lève une erreur : sans ça, l'écran annonçait « enregistré » alors que rien ne l'était.
// Une erreur que personne n'attrape s'affiche toute seule (voir plus bas).
const api = {
  get: path => envoyerApi('GET', path),
  async post(path, data) {
    const corps = enJson(data);
    if (!CREATIONS.test(path)) return envoyerApi('POST', path, corps);
    const cle = `${path} ${corps.body}`;
    if (derniereCreation.cle === cle && Date.now() < derniereCreation.jusqua) return new Promise(() => {});
    Object.assign(derniereCreation, { cle, jusqua: Infinity });
    try {
      return await envoyerApi('POST', path, corps);
    } finally {
      if (derniereCreation.cle === cle) derniereCreation.jusqua = Date.now() + 400;
    }
  },
  put: (path, data) => envoyerApi('PUT', path, enJson(data)),
  delete: path => envoyerApi('DELETE', path),
  upload: formData => envoyerApi('POST', 'upload', { body: formData }),
};

// Pour ceux qui traitent eux-mêmes le refus : la réponse est toujours un objet, avec « error » si ça n'a pas marché
api.essai = Object.fromEntries(['post', 'put', 'delete', 'upload'].map(m => [m, (...a) => api[m](...a).catch(e => ({ error: e.message, statut: e.statut || 0 }))]));

// Ce qui se tape au fil de l'eau (un plan, une fiche de lieu, une histoire) part un instant après la dernière frappe.
// Un minuteur par chose : passer à la suivante n'annule pas l'enregistrement de la précédente.
// « envoyer » rend false quand il faut réessayer : ça repart toutes les 5 secondes, jusqu'à ce que ça passe.
const Attentes = {
  _minuteurs: new Map(),
  _files: new Map(),

  plusTard(cle, envoyer, delai = 600) {
    this.oublier(cle);
    if (delai > 0) { this._minuteurs.set(cle, { envoyer, id: setTimeout(() => this._partir(cle, envoyer), delai) }); return null; }
    return this._partir(cle, envoyer);
  },

  // Les envois d'une même chose partent l'un après l'autre : le dernier état est celui qui reste
  _partir(cle, envoyer) {
    this.oublier(cle);
    const envoi = (this._files.get(cle) || Promise.resolve()).then(envoyer).catch(() => false).then(ok => {
      if (ok === false && !this._minuteurs.has(cle)) this.plusTard(cle, envoyer, 5000);
    }).finally(() => { if (this._files.get(cle) === envoi) this._files.delete(cle); });
    this._files.set(cle, envoi);
    return envoi;
  },

  oublier(cle) {
    clearTimeout(this._minuteurs.get(cle)?.id);
    this._minuteurs.delete(cle);
  },

  attend: cle => Attentes._minuteurs.has(cle) || Attentes._files.has(cle),
  reste: () => Attentes._minuteurs.size > 0,

  async vider() {
    [...this._minuteurs].forEach(([cle, x]) => this._partir(cle, x.envoyer));
    await Promise.all([...this._files.values()]);
  },
};

// Une réponse d'erreur du serveur est affichée ; seule une panne (pas un refus) mérite un nouvel essai
function aReessayer(r) {
  if (!r?.error) return false;
  toast(r.statut && r.statut < 500 ? r.error : `${r.error} Nouvel essai dans 5 secondes.`, 'error');
  return !r.statut || r.statut >= 500;
}

// Avant de fermer, de recharger ou de verrouiller : tout ce qui attend part. Rend ce qui n'a pas pu être gardé :
// 'serveur' (enregistrement refusé), 'formulaire' (une fiche commencée), 'monde' (des retouches sur une carte), ou ''
async function viderTout() {
  // Un champ encore actif n'a pas dit son dernier mot
  const champ = document.activeElement;
  if (champ && champ !== document.body && !champ.closest?.('#modal-content')) champ.blur();
  for (let tour = 0; tour < 3; tour++) {
    await Promise.all([Attentes.vider(), typeof Ecriture === 'undefined' ? null : Ecriture.viderNotes()]);
    if (!ecrituresEnCours.size) break;
    await Promise.all([...ecrituresEnCours]);
  }
  if (Attentes.reste() || (typeof Ecriture !== 'undefined' && Ecriture.enAttente())) return 'serveur';
  if (modal.entame()) return 'formulaire';
  return typeof Monde !== 'undefined' && Monde.aGarder() ? 'monde' : '';
}

// Avant de recharger la page ou de changer de projet : tout part, et s'il reste quelque chose, c'est l'utilisateur qui décide
async function peutPartir() {
  const reste = await viderTout();
  return !reste || confirm(`${{
    serveur: 'Le dernier enregistrement n\'est pas passé.',
    formulaire: 'Une fiche est commencée et pas enregistrée.',
    monde: 'Les dernières retouches d\'un monde dessiné ne sont pas enregistrées.',
  }[reste]} Continuer quand même, sans les garder ?`);
}

// Fermer ou recharger la page juste après avoir tapé : la dernière phrase part quand même
window.addEventListener('pagehide', () => {
  pageQuittee = true;
  Attentes.vider();
  if (typeof Ecriture !== 'undefined') Ecriture.partir();
});
window.addEventListener('pageshow', () => { pageQuittee = false; });
window.addEventListener('beforeunload', event => {
  // Dans l'app de bureau, c'est elle qui attend l'enregistrement avant de fermer
  const attend = Attentes.reste() || (typeof Ecriture !== 'undefined' && Ecriture.enAttente());
  if (window.bureau || !(attend || modal.entame() || (typeof Monde !== 'undefined' && Monde.aGarder()))) return;
  if (attend) viderTout();
  event.preventDefault();
});

window.addEventListener('unhandledrejection', event => {
  if (!(event.reason instanceof ErreurApi)) return;
  event.preventDefault();
  toast(event.reason.message, 'error');
});

// ===================== CACHE DONNÉES STABLES =====================

const DataStore = {
  _cache: new Map(),
  _mutationMap: {
    saisons: ['saisons', 'episodes', 'stats'],
    episodes: ['episodes', 'saisons', 'personnages', 'lieux', 'themes', 'stats', 'frise'],
    personnages: ['personnages', 'episodes', 'stats'],
    personnage_moments: ['personnages', 'personnage_moments'],
    personnage_signatures: ['personnages', 'personnage_signatures'],
    themes: ['themes', 'episodes', 'stats'],
    lieux: ['lieux', 'episodes', 'stats'],
    frise: ['frise', 'episodes'],
    bible_notes: ['bible_notes'],
    promesses: ['promesses', 'themes', 'episodes'],
    batch: ['episodes', 'saisons', 'personnages', 'lieux', 'themes', 'stats', 'frise'],
    upload: ['episodes', 'saisons', 'personnages', 'lieux', 'stats'],
    reanalyse: ['episodes', 'personnages', 'lieux', 'stats'],
    decors_auto: ['episodes', 'lieux', 'stats'],
    analyse: ['stats'],
    journal: ['journal'],
    lecteurs: ['lecteurs', 'episodes'],
    noms: ['stats', 'personnages', 'episodes'],
  },

  async get(path, options = {}) {
    const force = Boolean(options.force);
    if (!force && this._cache.has(path)) return this._cache.get(path);

    const request = api.get(path);
    this._cache.set(path, request);

    // Une réponse lente ne reprend pas la place d'une demande plus récente, ni celle d'une liste périmée entre-temps
    try {
      const data = await request;
      if (this._cache.get(path) === request) this._cache.set(path, data);
      return data;
    } catch (e) {
      if (this._cache.get(path) === request) this._cache.delete(path);
      throw e;
    }
  },

  invalidate(path) {
    this._cache.delete(path);
  },

  invalidateMany(paths) {
    paths.forEach(path => this.invalidate(path));
  },

  invalidateByResource(resource) {
    for (const key of this._cache.keys()) {
      if (
        key === resource ||
        key.startsWith(resource + '/') ||
        key.startsWith(resource + '&') ||
        key.startsWith(resource + '?')
      ) {
        this._cache.delete(key);
      }
    }
  },

  resourceFromPath(path) {
    return String(path || '').replace(/^\/+/, '').split(/[/?&]/)[0].split('/')[0];
  },

  invalidateForMutation(path) {
    const resource = this.resourceFromPath(path);
    const impacted = new Set([resource, ...(this._mutationMap[resource] || [])].filter(Boolean));

    impacted.forEach(res => this.invalidateByResource(res));

    if (resource) {
      window.dispatchEvent(new CustomEvent('lemenu:data-mutated', {
        detail: { resource, path, invalidated: [...impacted] }
      }));
      Fenetres.dire({ change: path });
    }
  },

  async refresh(path) {
    this.invalidate(path);
    return this.get(path, { force: true });
  },

  clear() {
    this._cache.clear();
  },
};

window.DataStore = DataStore;

// ===================== PLUSIEURS FENÊTRES =====================

// Le même projet ouvert deux fois : ce que l'une enregistre, l'autre l'apprend tout de suite
const Fenetres = {
  _canal: null,
  _recu: false,

  ouvrir() {
    if (this._canal || typeof BroadcastChannel === 'undefined') return;
    this._canal = new BroadcastChannel(cleProjet('continuite'));
    this._canal.onmessage = e => {
      const m = e.data || {};
      if (typeof m.note === 'string') { if (typeof Ecriture !== 'undefined') Ecriture.noteAilleurs(m.note, String(m.valeur ?? '')); return; }
      if (typeof m.change !== 'string') return;
      // Ce qui vient d'ailleurs ne repart pas
      this._recu = true;
      try { DataStore.invalidateForMutation(m.change); } finally { this._recu = false; }
    };
  },

  dire(message) {
    if (this._recu) return;
    try { this._canal?.postMessage(message); } catch (e) { /* l'autre fenêtre relira au retour */ }
  },
};
Fenetres.ouvrir();

// Une même note changée des deux côtés : on repart de la version commune et on garde ce que chacun a ajouté ou changé.
// Quand les deux ont changé la même chose, c'est ce qu'on vient de taper ici qui reste.
function reunirNotes(base, mienne, autre, texte = false) {
  if (mienne === autre || autre === base) return mienne;
  if (mienne === base) return autre;
  if (texte) {
    const connues = new Set([...base.split('\n'), ...mienne.split('\n')].map(l => l.trim()));
    const enPlus = autre.split('\n').filter(l => l.trim() && !connues.has(l.trim()));
    return enPlus.length ? `${mienne.replace(/\s+$/, '')}${mienne.trim() ? '\n' : ''}${enPlus.join('\n')}` : mienne;
  }
  const lire = t => { try { const v = JSON.parse(t); return v && typeof v === 'object' ? v : null; } catch (e) { return null; } };
  const [b, m, o] = [lire(base), lire(mienne), lire(autre)];
  const modele = m || o;
  if (!modele || (m && o && Array.isArray(m) !== Array.isArray(o)) || (mienne && !m) || (autre && !o)) return mienne;
  const vide = () => (Array.isArray(modele) ? [] : {});
  const r = reunirValeurs(b && Array.isArray(b) === Array.isArray(modele) ? b : vide(), m || vide(), o || vide());
  return Object.keys(r).length ? JSON.stringify(r) : '';
}

function reunirValeurs(b, m, o) {
  const id = v => JSON.stringify(v);
  const egal = (x, y) => id(x) === id(y);
  if (egal(m, o) || egal(o, b)) return m;
  if (egal(m, b)) return o;
  const objet = v => v !== null && typeof v === 'object' && !Array.isArray(v);
  if (objet(m) && objet(o)) {
    const r = {};
    for (const k of new Set([...Object.keys(m), ...Object.keys(o)])) {
      const v = reunirValeurs(objet(b) ? b[k] : undefined, m[k], o[k]);
      if (v !== undefined) r[k] = v;
    }
    return r;
  }
  if (Array.isArray(m) && Array.isArray(o)) {
    const base = Array.isArray(b) ? b : [];
    const [cb, cm, co] = [base, m, o].map(l => new Set(l.map(id)));
    const pris = new Set();
    const r = [];
    m.forEach((x, i) => {
      const j = cb.has(id(x)) ? base.findIndex(y => egal(y, x)) : i;
      const remplace = j < o.length && !cb.has(id(o[j])) && !cm.has(id(o[j])) && !pris.has(j);
      // L'autre l'a changé (sa nouvelle version est au même rang) ou retiré
      if (cb.has(id(x)) && !co.has(id(x))) { if (remplace) { pris.add(j); r.push(o[j]); } return; }
      // Le même élément retouché des deux côtés, chacun sur un champ différent
      if (!cb.has(id(x)) && remplace && i < base.length && objet(x) && objet(o[i]) && objet(base[i]) && !cm.has(id(base[i])) && !co.has(id(base[i]))) { pris.add(i); r.push(reunirValeurs(base[i], x, o[i])); return; }
      r.push(x);
    });
    o.forEach((x, j) => { if (!pris.has(j) && !cb.has(id(x)) && !cm.has(id(x))) r.push(x); });
    return r;
  }
  return m === undefined ? o : m;
}

// ===================== SAISIE =====================

// Beaucoup de vues se redessinent quand un champ change. Fait tout de suite, le bouton ou le champ suivant disparaît
// sous la souris ou sous la touche Tab : le clic est perdu et ce qu'on tape ensuite part dans le vide.
const Saisie = {
  _appui: false,
  _change: null,
  // Le champ où l'on est en train de taper : ce qu'il contient n'est encore parti nulle part
  _tape: null,
  _attente: new Map(),

  // Redessine une vue une fois le clic ou la touche terminés, sans perdre le curseur ni ce qui est commencé
  apres(vue, methode = 'rendre') {
    if (!this._attente.has(vue)) this._attente.set(vue, new Set());
    this._attente.get(vue).add(methode);
    if (!this._appui) this._bientot();
  },

  _bientot() {
    clearTimeout(this._minuteur);
    this._minuteur = setTimeout(() => {
      if (this._appui) return;
      const attente = [...this._attente];
      this._attente.clear();
      for (const [vue, methodes] of attente) for (const m of methodes) this.garder(() => vue[m](), this._change);
      this._change = null;
    }, 0);
  },

  _relacher() {
    this._appui = false;
    if (this._attente.size) this._bientot();
  },

  // Un formulaire d'ajout qui vient de servir : ses champs ne reviennent pas après le redessin
  vider(...ids) {
    for (const c of ids.map(id => document.getElementById(id)).filter(Boolean)) {
      if (c.type === 'checkbox') c.checked = c.defaultChecked;
      else if (c.tagName === 'SELECT') c.selectedIndex = Math.max(0, [...c.options].findIndex(o => o.defaultSelected));
      else c.value = c.defaultValue;
    }
  },

  _entame(c) {
    if (c.type === 'checkbox' || c.type === 'radio') return c.checked !== c.defaultChecked;
    if (c.tagName === 'SELECT') return [...c.options].some(o => o.selected !== o.defaultSelected) && (c.selectedIndex > 0 || [...c.options].some(o => o.defaultSelected));
    return c.value !== c.defaultValue;
  },

  _depart(c) {
    if (c.type === 'checkbox' || c.type === 'radio') return String(c.defaultChecked);
    return c.tagName === 'SELECT' ? [...c.options].filter(o => o.defaultSelected).map(o => o.value).join() : c.defaultValue;
  },

  // La même fiche a pu changer dans une autre fenêtre : ce qui n'a pas été touché ici garde ce qu'elle a écrit
  async garderAilleurs(route, id, data, champs) {
    const intacts = Object.keys(champs).filter(cle => {
      const c = document.getElementById(champs[cle]);
      return c && !this._entame(c);
    });
    const fiches = intacts.length ? await api.get(route) : [];
    const fiche = fiches.find(f => Number(f.id) === Number(id)) || {};
    for (const cle of intacts) if (cle in fiche) data[cle] = fiche[cle];
    return data;
  },

  // Chaque champ et chaque bouton sous un nom qui le retrouve après le redessin. L'exemple grisé d'un champ n'en fait
  // pas partie (il change avec ce qu'on tape), et une étiquette compte une fois dite dans les mots du projet
  _reperes() {
    const vus = new Map(), reperes = new Map();
    const dit = t => (t && typeof Roman !== 'undefined' ? Roman.traduire(t) : t);
    for (const c of document.querySelectorAll('input, select, textarea, button, a[href], [tabindex], summary')) {
      let nom = c.id ? `#${c.id}` : [c.tagName, c.type, c.name, dit(c.getAttribute('aria-label')), c.getAttribute('onchange'), c.getAttribute('oninput'), c.getAttribute('onclick'), c.dataset.v].join('|');
      const n = (vus.get(nom) || 0) + 1;
      vus.set(nom, n);
      if (n > 1) nom += `~${n}`;
      reperes.set(nom, c);
    }
    return reperes;
  },

  // Le navigateur ne dit rien en quittant un champ rempli par un script : ce qu'on y avait tapé resterait à l'écran sans être enregistré
  _suivre(champ) {
    this._tape = champ;
    champ.addEventListener('blur', () => {
      if (this._tape === champ) champ.dispatchEvent(new Event('change', { bubbles: true }));
    }, { once: true });
  },

  // sauf : le champ qu'on vient de quitter, dont la valeur est déjà partie (elle a pu être corrigée en chemin)
  garder(dessiner, sauf = null) {
    const actif = document.activeElement !== document.body ? document.activeElement : null;
    const commences = [];
    let nomActif = '';
    // Le champ où l'on tape garde ce qu'il contient, même vidé : son texte de départ peut être plus ancien que ce qui est enregistré
    const tape = actif && actif === this._tape && actif !== sauf && !actif.hasAttribute('oninput') ? actif : null;
    for (const [nom, c] of this._reperes()) {
      if (c === actif) nomActif = nom;
      if (c !== sauf && /^(INPUT|SELECT|TEXTAREA)$/.test(c.tagName) && !['file', 'hidden', 'button', 'submit'].includes(c.type) && (c === tape || this._entame(c))) commences.push([nom, c, this._depart(c)]);
    }
    let sel = null;
    try { if (actif && actif.selectionStart !== null) sel = [actif.selectionStart, actif.selectionEnd]; } catch (e) { /* pas un champ de texte */ }
    const r = dessiner();
    if (commences.every(([, c]) => c.isConnected) && (!actif || (actif.isConnected && document.activeElement === actif))) return r;
    const apres = this._reperes();
    for (const [nom, c, depart] of commences) {
      const n = apres.get(nom);
      if (c.isConnected || !n || n === c || n.type !== c.type || (c !== tape && (this._depart(n) !== depart || this._entame(n)))) continue;
      if (c.type === 'checkbox' || c.type === 'radio') n.checked = c.checked;
      else n.value = c.value;
    }
    const n = !actif || actif.isConnected ? actif : apres.get(nomActif);
    if (n && (!document.activeElement || document.activeElement === document.body)) {
      n.focus({ preventScroll: true });
      try { if (sel) n.setSelectionRange(...sel); } catch (e) { /* pas un champ de texte */ }
      if (tape && n !== tape && n.value === tape.value) this._suivre(n);
    }
    return r;
  },
};

window.addEventListener('pointerdown', () => { Saisie._appui = true; }, true);
for (const e of ['pointerup', 'pointercancel', 'dragend', 'keydown']) window.addEventListener(e, () => Saisie._relacher(), true);
// La fenêtre quittée, bouton encore enfoncé. Un champ quitté passe aussi par ici, mais en plein clic : le bouton visé doit rester là
window.addEventListener('blur', e => { if (e.target === window) Saisie._relacher(); }, true);
// Le menu d'une liste déroulante avale le relâchement de la souris
window.addEventListener('pointermove', e => { if (Saisie._appui && !e.buttons) Saisie._relacher(); }, true);
window.addEventListener('input', e => {
  if (Saisie._change === e.target) Saisie._change = null;
  Saisie._tape = e.target;
}, true);
window.addEventListener('change', e => {
  // Sans « onchange », ce qui est dans le champ n'est parti nulle part : le redessin le garde
  if (e.target.hasAttribute?.('onchange')) Saisie._change = e.target;
  if (Saisie._tape === e.target) Saisie._tape = null;
  if (e.target.tagName === 'SELECT') Saisie._relacher();
}, true);

// Un double clic sur « Retirer » retirait aussi la ligne suivante, venue prendre la place : le second clic ne compte que sur le même bouton
window.addEventListener('click', e => {
  const bouton = e.target.closest?.('button, a');
  const avant = Saisie._clique;
  Saisie._clique = bouton;
  if (e.detail < 2 || !bouton || bouton === avant) return;
  if (!/^\s*(✕|×|🗑|✓?\s*fait\b|retirer|supprimer|enlever|effacer)/i.test(bouton.textContent) && !/^(retirer|supprimer|enlever|effacer)/i.test(bouton.getAttribute('aria-label') || bouton.title)) return;
  e.stopImmediatePropagation();
  e.preventDefault();
}, true);

// Une touche morte (« ^ » puis « e ») : le champ ne prévient la page qu'une fois la lettre finie.
// Sinon une vue qui se redessine à chaque frappe coupait l'accent en deux (« for^êt »)
window.addEventListener('input', e => { if (e.isComposing && e.target.tagName === 'INPUT') { e.stopImmediatePropagation(); Saisie._accent = e.target; } }, true);
window.addEventListener('compositionend', e => {
  if (Saisie._accent !== e.target) return;
  Saisie._accent = null;
  setTimeout(() => { if (e.target.isConnected) e.target.dispatchEvent(new Event('input', { bubbles: true })); }, 0);
}, true);

// Une date tapée au clavier change à chaque chiffre et passe par l'an « 0002 » avant 2001 : elle compte quand on quitte le champ
window.addEventListener('change', e => {
  const c = e.target;
  if (c.type !== 'date' || !e.isTrusted || Saisie._clavier !== c || document.activeElement !== c) return;
  e.stopImmediatePropagation();
  if (Saisie._dateEnCours === c) return;
  Saisie._dateEnCours = c;
  c.addEventListener('blur', () => {
    Saisie._dateEnCours = null;
    Saisie._clavier = null;
    c.dispatchEvent(new Event('change', { bubbles: true }));
  }, { once: true });
}, true);
window.addEventListener('keydown', e => { if (e.target.type === 'date') Saisie._clavier = e.target; }, true);
window.addEventListener('pointerdown', e => { if (e.target.type === 'date') Saisie._clavier = null; }, true);

// ===================== JOURNAL =====================

const Journal = {
  CATEGORIES: {
    episodes:    'Épisodes',
    personnages: 'Personnages',
    themes:      'Thèmes',
    saisons:     'Saisons',
    lieux:       'Lieux',
  },

  CHAMPS: {
    titre:        'Titre',
    titre_fr:     'Titre FR',
    jet:          'Jet',
    avancement:   'Avancement',
    nb_pages:     'Pages',
    resume:       'Résumé',
    intrigue_a:   'Intrigue A',
    intrigue_b:   'Intrigue B',
    intrigue_c:   'Intrigue C',
    date_diege:   'Date diégétique',
    commentaires: 'Commentaires',
    prenom:       'Prénom',
    nom:          'Nom',
    est_principal:'Rôle',
    sexe:         'Sexe',
    age:          'Âge',
    profession:   'Profession',
    caracteristiques: 'Caractéristiques',
    couleur_identite: 'Couleur',
    description:  'Description',
    couleur:      'Couleur',
    numero:       'Numéro',
    numero_episode: 'Numéro',
    code:         'Code',
    source:       'Source',
    etat_episode: 'État',
    date_debut_ecriture: 'Début d\'écriture',
    date_debut_qual: 'Précision du début',
    date_fin_ecriture: 'Fin d\'écriture',
    date_fin_qual: 'Précision de la fin',
    moment_journee: 'Moment de la journée',
    est_flashback: 'Flashback',
    date_flashback_origine: 'Date du flashback',
    arc_nom:      'Arc',
    arc_partie:   'Partie de l\'arc',
    arc_total:    'Parties de l\'arc',
    plages_temporelles: 'Moments de l\'histoire',
    liens:        'Épisodes liés',
    mentions:     'Épisodes mentionnés',
    premiere_apparition_episode_id: 'Première apparition',
  },

  // « Principal » est un rôle pour un personnage, un oui ou un non pour un décor
  champ(cle, categorie = '') {
    return categorie === 'lieux' && cle === 'est_principal' ? 'Décor principal' : this.CHAMPS[cle] || cle;
  },

  // Une valeur comme on la dit : « Récurrent » et non 1, « Après-midi » et non apres-midi, une date en clair
  valeur(champ, v) {
    const t = String(v ?? '');
    if (/^(\[object Object\],?)+$/.test(t)) return 'modifié';
    if (/^\d{4}-\d{2}-\d{2}$/.test(t)) return fmtDate(t);
    if (champ === 'Décor principal') return { 0: 'non', 1: 'oui' }[t] || t;
    const dits = {
      est_principal: { 0: 'Autre', 1: 'Récurrent', 2: 'Principal' }, est_flashback: { 0: 'non', 1: 'oui' },
      date_debut_qual: { apres: 'après' }, date_fin_qual: { apres: 'après' },
      sexe: { F: 'Femme', M: 'Homme', NB: 'Non-binaire', autre: 'Autre' },
    }[this.CHAMPS[champ] ? champ : Object.keys(this.CHAMPS).find(k => this.CHAMPS[k] === champ)];
    if (dits) return dits[t] || t;
    if (champ === 'moment_journee' || champ === this.CHAMPS.moment_journee) return Frise.MOMENTS[t]?.label || t;
    return etatDit(t);
  },

  IGNORES: new Set(['id','saison_id','updated_at','created_at','lieux_autres',
    'faux_site_web','code','nom_affichage','date_naissance','has_texte',
    'personnages','extras','lieux','themes']),

  async log(entry) {
    try {
      await api.post('journal', entry);
      this._refreshIfVisible();
    } catch (e) {
      console.warn('Journal: impossible de logguer', e);
    }
  },

  _refreshIfVisible() {
    const tab = document.getElementById('tab-journal');
    if (tab && tab.classList.contains('active') && typeof JournalTab !== 'undefined') {
      JournalTab.init();
    }
  },

  async logCreate(categorie, label) {
    const catLabel = this.CATEGORIES[categorie] || categorie;
    await this.log({
      action:       'create',
      categorie,
      entite_label: label,
      description:  `Ajout de « ${label} » dans ${catLabel}`,
    });
  },

  async logDelete(categorie, label) {
    const catLabel = this.CATEGORIES[categorie] || categorie;
    await this.log({
      action:       'delete',
      categorie,
      entite_label: label,
      description:  `Suppression de « ${label} » dans ${catLabel}`,
    });
  },

  async logUpdate(categorie, label, avant, apres) {
    const catLabel = this.CATEGORIES[categorie] || categorie;
    const entries = [];

    for (const key of Object.keys(apres)) {
      if (this.IGNORES.has(key)) continue;
      const vApres = apres[key] ?? null;
      // Une liste ou un groupe de champs (plages, liens…) n'a pas de valeur lisible en une ligne
      if (typeof vApres === 'object' && vApres !== null) continue;
      // avant peut être un objet enrichi (stats, relations…) : on prend juste la clé scalaire
      const vAvant = (avant && key in avant) ? (avant[key] ?? null) : null;
      // Normaliser : null/undefined/"" sont tous considérés comme vide
      const normAvant = (vAvant === null || vAvant === undefined || vAvant === '') ? '' : String(vAvant).trim();
      const normApres = (vApres === null || vApres === undefined || vApres === '') ? '' : String(vApres).trim();
      if (normAvant === normApres) continue;
      entries.push({ key, vAvant, vApres });
    }

    if (!entries.length) return;

    for (const { key, vAvant, vApres } of entries) {
      const champLabel = this.champ(key, categorie);
      const avantStr   = (vAvant !== null && vAvant !== '') ? String(vAvant) : '(vide)';
      const apresStr   = (vApres !== null && vApres !== '') ? String(vApres) : '(vide)';
      await this.log({
        action:       'update',
        categorie,
        entite_label: label,
        champ:        champLabel,
        valeur_avant: avantStr,
        valeur_apres: apresStr,
        description:  `${champLabel} de « ${label} » (${catLabel}) : « ${avantStr} » → « ${apresStr} »`,
      });
    }
  }
};

// ===================== WRAPPERS LOGGÉS =====================

const apiLogged = {

  // ÉPISODES
  async createEpisode(body) {
    const res = await api.post('episodes', body);
    const label = body.titre || `E${String(body.numero_episode).padStart(2,'0')}`;
    await Journal.logCreate('episodes', label);
    return res;
  },

  async updateEpisode(id, body, avant) {
    const res = await api.put(`episodes/${id}`, body);
    const label = body.titre || avant?.titre || `${avant?.saison_numero ? `S${avant.saison_numero}` : ''}E${String(body.numero_episode ?? avant?.numero_episode ?? '').padStart(2, '0')}`;
    await Journal.logUpdate('episodes', label, avant, body);
    return res;
  },

  async deleteEpisode(id, label) {
    const res = await api.delete(`episodes/${id}`);
    await Journal.logDelete('episodes', label || `Épisode #${id}`);
    return res;
  },

  // PERSONNAGES
  async createPersonnage(body) {
    const res = await api.post('personnages', body);
    const label = [body.prenom, body.nom].filter(Boolean).join(' ');
    await Journal.logCreate('personnages', label);
    return res;
  },

  async updatePersonnage(id, body, avant) {
    const res = await api.put(`personnages/${id}`, body);
    const label = [body.prenom, body.nom].filter(Boolean).join(' ');
    await Journal.logUpdate('personnages', label, avant, body);
    return res;
  },

  async deletePersonnage(id, label) {
    const res = await api.delete(`personnages/${id}`);
    await Journal.logDelete('personnages', label || `Personnage #${id}`);
    return res;
  },

  // THÈMES
  async createTheme(body) {
    const res = await api.post('themes', body);
    await Journal.logCreate('themes', body.nom);
    return res;
  },

  async updateTheme(id, body, labelAvant) {
    let avant = null;
    try { avant = await api.get(`themes/${id}`); } catch (e) {}
    const res = await api.put(`themes/${id}`, body);
    await Journal.logUpdate('themes', body.nom || labelAvant || `Thème #${id}`, avant, body);
    return res;
  },

  async deleteTheme(id, label) {
    const res = await api.delete(`themes/${id}`);
    await Journal.logDelete('themes', label || `Thème #${id}`);
    return res;
  },

  // SAISONS
  async createSaison(body) {
    const res = await api.post('saisons', body);
    const label = body.nom || `Saison ${body.numero}`;
    await Journal.logCreate('saisons', label);
    return res;
  },

  async updateSaison(id, body, nom = '') {
    let avant = null;
    try { avant = await api.get(`saisons/${id}`); } catch (e) {}
    const res = await api.put(`saisons/${id}`, body);
    const label = body.nom || nom || `Saison ${body.numero ?? avant?.numero}`;
    await Journal.logUpdate('saisons', label, avant, body);
    return res;
  },

  async deleteSaison(id, label) {
    const res = await api.delete(`saisons/${id}`);
    await Journal.logDelete('saisons', label || `Saison #${id}`);
    return res;
  },

  // LIEUX
  async createLieu(body) {
    const res = await api.post('lieux', body);
    await Journal.logCreate('lieux', body.nom);
    return res;
  },

  async updateLieu(id, body) {
    let avant = null;
    try { avant = await api.get(`lieux/${id}`); } catch (e) {}
    const res = await api.put(`lieux/${id}`, body);
    await Journal.logUpdate('lieux', body.nom || avant?.nom || `Lieu #${id}`, avant, body);
    return res;
  },

  async deleteLieu(id, label) {
    const res = await api.delete(`lieux/${id}`);
    await Journal.logDelete('lieux', label || `Lieu #${id}`);
    return res;
  },
};

// ===================== TOAST =====================

function toast(msg, type = 'success') {
  const meme = [...document.querySelectorAll('#toast-container .toast')].find(t => t.dataset.msg === String(msg));
  if (meme) meme.remove();
  const el = document.createElement('div');
  el.className = `toast ${type}`;
  el.dataset.msg = String(msg);
  if (type === 'error') el.setAttribute('role', 'alert');
  const icon = type === 'success' ? '✓' : type === 'error' ? '✕' : 'ℹ';
  el.innerHTML = `<span>${icon}</span><span>${esc(msg)}</span>`;
  document.getElementById('toast-container').appendChild(el);
  setTimeout(() => el.remove(), type === 'error' ? 7000 : 3000);
}

// ===================== MODAL =====================

const modal = {
  _keyHandler: null,

  ouverte() {
    return !document.getElementById('modal-overlay').classList.contains('hidden');
  },

  open(html) {
    if (!this.ouverte()) this._retour = document.activeElement;
    document.getElementById('modal-content').innerHTML = html;
    document.getElementById('modal-overlay').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    // Au clavier, on est dans la fenêtre ouverte, pas dans la page qui est derrière
    document.getElementById('app').inert = true;
    document.getElementById('modal').focus({ preventScroll: true });
  },

  close() {
    document.getElementById('modal-overlay').classList.add('hidden');
    document.body.style.overflow = '';
    document.getElementById('modal-content').innerHTML = '';
    this.clearNav();
    document.getElementById('app').inert = false;
    if (this._retour?.isConnected) this._retour.focus({ preventScroll: true });
    this._retour = null;
  },

  setNav(prevFn, nextFn) {
    this.clearNav();
    this._keyHandler = (e) => {
      const tag = document.activeElement?.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
      if (e.key === 'ArrowLeft'  && prevFn) { e.preventDefault(); prevFn(); }
      if (e.key === 'ArrowRight' && nextFn) { e.preventDefault(); nextFn(); }
    };
    document.addEventListener('keydown', this._keyHandler);
  },

  // Un formulaire commencé ne disparaît pas sur un Échap ou un clic de travers
  // Un champ qui s'applique tout seul (recherche, réglage) n'a rien à perdre ; ceux d'un formulaire, si
  entame() {
    if (document.querySelector('#modal-content [data-entame]')) return true;
    return [...document.querySelectorAll('#modal-content input, #modal-content textarea, #modal-content select')]
      .filter(c => !['color', 'file', 'search', 'hidden', 'range'].includes(c.type))
      .filter(c => c.tagName === 'TEXTAREA' || (c.closest('.form-group') && c.tagName !== 'SELECT') || !['onchange', 'oninput', 'onblur'].some(a => c.hasAttribute(a)))
      .some(c => Saisie._entame(c));
  },

  // Vrai si la fenêtre est bien fermée
  demanderFermeture() {
    if (this.entame() && !confirm(document.querySelector('#modal-content canvas[data-entame]') ? 'Fermer sans garder ce dessin ?' : 'Fermer sans enregistrer ce que tu as tapé ?')) return false;
    this.close();
    return true;
  },

  clearNav() {
    if (this._keyHandler) {
      document.removeEventListener('keydown', this._keyHandler);
      this._keyHandler = null;
    }
  }
};

document.addEventListener('keydown', e => {
  if (e.defaultPrevented || e.isComposing) return;
  // Une ligne, une carte ou une case qui se clique s'ouvre aussi avec Entrée ou Espace
  if ((e.key === 'Enter' || e.key === ' ') && e.target.matches?.('[data-clavier]')) {
    e.preventDefault();
    e.target.click();
  } else if (e.key === 'Escape' && modal.ouverte()) {
    e.preventDefault();
    modal.demanderFermeture();
  }
});

// ===================== HELPERS =====================

// Pour chercher : ni accent ni majuscule, l'apostrophe droite, et « sœur » comme « soeur » (le serveur fait pareil : normaliserComparaisonTexte)
function sansAccent(t) {
  return typoSimple(t).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/œ/g, 'oe').replace(/æ/g, 'ae');
}

// Le motif d'un mot tapé, qui trouve les deux apostrophes et les deux espaces. Sauf si c'est justement ce signe qu'on corrige
function motifCherche(cherche, par = '') {
  const motif = cherche.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  if (!/[\p{L}\p{N}]/u.test(cherche) || typoSimple(cherche) === typoSimple(par)) return motif;
  return motif.replace(/['’]/g, "['’]").replace(/[ \u00a0\u202f]/g, '[ \\u00a0\\u202f]');
}

// « 3 scènes », mais « 1 scène » et « 0 scène » : le nom, et l'adjectif qui le suit
function accorder(n, mots) {
  const v = Number(String(n).replace(/[\s\u00a0\u202f]/g, '').replace(',', '.'));
  return `${n} ${Math.abs(v) < 2 ? mots.replace(/s(?= |$)/g, '') : mots}`;
}

// Le jour affiché par l'horloge de l'ordinateur (toISOString donne celui du temps universel : la veille, juste après minuit)
const jourLocal = (d = new Date()) => `${String(d.getFullYear()).padStart(4, '0')}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

// Un graphique à barres : net sur un écran Retina, l'axe gradué en nombres entiers jamais répétés
function preparerGraphe(canvas, largeur, hauteur) {
  const net = Math.min(window.devicePixelRatio || 1, 32000 / largeur);
  canvas.width = Math.round(largeur * net);
  canvas.height = Math.round(hauteur * net);
  canvas.style.width = `${largeur}px`;
  canvas.style.height = `${hauteur}px`;
  const ctx = canvas.getContext('2d');
  ctx.setTransform(net, 0, 0, net, 0, 0);
  ctx.clearRect(0, 0, largeur, hauteur);
  return ctx;
}
const graduations = max => [...new Set([0, 1, 2, 3, 4].map(i => Math.round(i / 4 * max)))];

// Différence entre deux suites (lignes ou mots) : [{ s: '=' retrouvé | '-' retiré | '+' ajouté, t, i, j }]
// Deux romans entiers rempliraient la mémoire avec un seul tableau : au-delà d'une taille, la comparaison est coupée
// aux éléments qui n'existent qu'une fois de chaque côté, puis reprise entre eux
function comparerSuites(a, b, max = 4000000) {
  const ops = [];
  const egal = (i, j) => ops.push({ s: '=', t: a[i], i, j });
  const retire = i => ops.push({ s: '-', t: a[i], i });
  const ajoute = j => ops.push({ s: '+', t: b[j], j });
  // Éléments uniques communs, dans le même ordre des deux côtés (plus longue suite croissante)
  const reperes = (a0, a1, b0, b1) => {
    const vus = new Map();
    for (let i = a0; i < a1; i++) { const v = vus.get(a[i]); if (v) v.na++; else vus.set(a[i], { na: 1, nb: 0, i, j: -1 }); }
    for (let j = b0; j < b1; j++) { const v = vus.get(b[j]); if (v) { v.nb++; v.j = j; } }
    const paires = [...vus.values()].filter(v => v.na === 1 && v.nb === 1).sort((x, y) => x.i - y.i);
    const fins = [];
    for (const p of paires) {
      let g = 0, d = fins.length;
      while (g < d) { const m = (g + d) >> 1; if (fins[m].j < p.j) g = m + 1; else d = m; }
      p.avant = g ? fins[g - 1] : null;
      fins[g] = p;
    }
    const suite = [];
    for (let p = fins[fins.length - 1]; p; p = p.avant) suite.push(p);
    return suite.reverse();
  };
  const bloc = (a0, a1, b0, b1) => {
    while (a0 < a1 && b0 < b1 && a[a0] === b[b0]) egal(a0++, b0++);
    let fin = 0;
    while (a1 > a0 && b1 > b0 && a[a1 - 1] === b[b1 - 1]) { a1--; b1--; fin++; }
    const n = a1 - a0, m = b1 - b0;
    if (n && m && n * m > max) {
      const points = reperes(a0, a1, b0, b1);
      if (points.length) {
        let i = a0, j = b0;
        for (const p of points) { bloc(i, p.i, j, p.j); egal(p.i, p.j); i = p.i + 1; j = p.j + 1; }
        bloc(i, a1, j, b1);
      } else {
        for (let i = a0; i < a1; i++) retire(i);
        for (let j = b0; j < b1; j++) ajoute(j);
      }
    } else {
      const t = n && m ? Array.from({ length: n + 1 }, () => new Uint32Array(m + 1)) : null;
      if (t) for (let i = n - 1; i >= 0; i--) for (let j = m - 1; j >= 0; j--) t[i][j] = a[a0 + i] === b[b0 + j] ? t[i + 1][j + 1] + 1 : Math.max(t[i + 1][j], t[i][j + 1]);
      let i = 0, j = 0;
      while (i < n || j < m) {
        if (i < n && j < m && a[a0 + i] === b[b0 + j]) egal(a0 + i++, b0 + j++);
        else if (j < m && (i === n || t[i][j + 1] >= t[i + 1][j])) ajoute(b0 + j++);
        else retire(a0 + i++);
      }
    }
    for (let k = 0; k < fin; k++) egal(a1 + k, b1 + k);
  };
  bloc(0, a.length, 0, b.length);
  // Entre deux éléments communs, ce qui part d'abord, ce qui arrive ensuite
  const suite = [];
  for (let k = 0; k < ops.length;) {
    if (ops[k].s === '=') { suite.push(ops[k++]); continue; }
    const arrive = [];
    for (; k < ops.length && ops[k].s !== '='; k++) (ops[k].s === '-' ? suite : arrive).push(ops[k]);
    for (const o of arrive) suite.push(o);
  }
  return suite;
}

// Un tableur : chaque case entre guillemets, et rien qu'Excel prendrait pour une formule (« =… », « - Bonjour »)
function enCSV(lignes) {
  const cellule = v => {
    const t = String(v ?? '');
    return `"${(/^[=+\-@\t\r]/.test(t) && !/^[-+]?\d+([.,]\d+)?$/.test(t) ? `'${t}` : t).replace(/"/g, '""')}"`;
  };
  return new Blob(['\ufeff' + lignes.map(l => l.map(cellule).join(';')).join('\r\n')], { type: 'text/csv;charset=utf-8' });
}

// « 2001-03-01 » est un jour du calendrier, pas minuit à Greenwich : à Montréal, il ne devient pas la veille.
// « 2026-12-23 00:32:39 » vient de la base, en temps universel
function dateLocale(d) {
  const t = String(d ?? '');
  if (/^\d{4}-\d{2}-\d{2}$/.test(t)) return new Date(`${t}T12:00:00`);
  return new Date(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(t) ? `${t.replace(' ', 'T')}Z` : t);
}

// Le nom affiché dans les graphiques : le prénom, avec le nom de famille si deux personnages ont le même (comme nomsCourts, api/routes.php)
function nomsCourts(personnages) {
  const cle = p => String(p.prenom || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
  const combien = new Map();
  for (const p of personnages) combien.set(cle(p), (combien.get(cle(p)) || 0) + 1);
  return new Map(personnages.map(p => {
    const prenom = String(p.prenom || '').trim();
    const entier = [prenom, String(p.nom || '').trim()].filter(Boolean).join(' ') || p.nom_affichage || '';
    return [Number(p.id), prenom === '' || combien.get(cle(p)) > 1 ? entier : prenom];
  }));
}

// L'âge à une date, compté sur le calendrier : 1 an le jour du premier anniversaire
function ageLe(naissance, date) {
  const [a, b] = [naissance, date].map(d => String(d || '').match(/^(\d{4})-(\d{2}-\d{2})$/));
  return a && b && b[0] >= a[0] ? b[1] - a[1] - (b[2] < a[2] ? 1 : 0) : null;
}

// Deux chiffres d'année suffisent pour notre époque ; ailleurs, 1789 et 1889 ne doivent pas s'écrire pareil
function fmtDate(d, anneeEntiere = false) {
  const dt = d ? dateLocale(d) : NaN;
  if (isNaN(dt)) return '—';
  const deux = n => String(n).padStart(2, '0'), an = dt.getFullYear();
  return `${deux(dt.getDate())}/${deux(dt.getMonth() + 1)}/${!anneeEntiere && an >= 1930 && an < 2030 ? deux(an % 100) : String(an).padStart(4, '0')}`;
}

const colors = ["#ff6a00","#ff6f00","#ff7400","#ff7900","#ff7e00","#ff8300","#ff8800","#ff8d00","#ff9200","#ff9700","#ff9c00","#ffa100","#ffa600","#ffab00","#ffb000","#ffb500","#ffba00","#ffbf00","#ffc400","#ffc900","#ffce00","#ffd300","#ffd800","#ffdd00","#ffe200","#ffe700","#ffec00","#fff100","#f6f600","#ecfb00","#e3ff00","#d9ff00","#d0ff00","#c6ff00","#bdff00","#b3ff00","#aaff00","#a0ff00","#97ff00","#8dff00","#84ff00","#7aff00","#71ff14","#67ff29","#5eff3d","#54ff52","#4bff66","#41ff7b","#38ff8f","#2effa4","#25ffb8"];

window.progressColor = function(pct) {
  const index = Math.max(0, Math.min(colors.length - 1, Math.floor((pct / 100) * (colors.length - 1))));
  return colors[index];
};

window.renderProgress = function() {
  document.querySelectorAll('.progress-bar-fill').forEach(el => {
    const pct = parseInt(el.getAttribute('data-pct'), 10);
    if (!isNaN(pct)) {
      const col = window.progressColor(pct);
      el.style.width = pct + '%';
      el.style.backgroundColor = col;
      el.style.setProperty('background-color', col, 'important');
    }
  });
};

document.addEventListener('DOMContentLoaded', () => {
  window.renderProgress();
});

// Un texte venu d'ailleurs, tel que l'app le garde : les accents en un seul signe, une seule façon d'aller à la ligne (Windows, vieux Mac, Maj+Entrée dans
// Pages, saut de page d'un PDF converti), sans signe invisible (césure, espace nul) ni lettres collées (« ﬁ »). Même règle que texteLisible dans api/db.php
const textePropre = t => t.replace(/[\0\u00ad\u200b\u2060\u2063\ufeff]/g, '').replace(/\r\n?|[\v\u2028\u2029]/g, '\n').replace(/\n\f/g, '\n').replace(/\f\n?/g, '\n')
  .replace(/[\ufb00-\ufb06]/g, l => l.normalize('NFKC')).normalize('NFC');

// Du texte à la place de la sélection d'un champ, en un geste que Cmd+Z annule. insertText va ligne par ligne : 9 000 lignes figeaient la page 37 secondes
function insererTexte(champ, texte) {
  const { value: avant, selectionStart: d, selectionEnd: f } = champ;
  champ.focus({ preventScroll: true });
  if (texte.includes('\n')) {
    // Un champ n'en garde que le texte. Au début et à la fin d'un <pre>, un saut de ligne ne compte pas : il est doublé
    document.execCommand('insertHTML', false, `<pre>${texte.startsWith('\n') ? '\n' : ''}${esc(texte)}${texte.endsWith('\n') ? '\n' : ''}</pre>`);
    if (champ.value === avant.slice(0, d) + texte + avant.slice(f)) return;
    if (champ.value !== avant) document.execCommand('undo');
  }
  if (texte || d !== f) document.execCommand(texte ? 'insertText' : 'delete', false, texte);
}

// Coller un texte venu de Pages, d'un PDF ou du Finder
document.addEventListener('paste', e => {
  const champ = e.target, texte = e.clipboardData?.getData('text/plain') || '', propre = textePropre(texte);
  if (e.defaultPrevented || !champ.matches?.('textarea, input') || propre === texte.replace(/\r\n?/g, '\n')) return;
  e.preventDefault();
  insererTexte(champ, champ.matches('input') ? propre.replace(/\n+/g, ' ') : propre);
});
