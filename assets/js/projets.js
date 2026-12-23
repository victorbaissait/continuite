// assets/js/projets.js — Changer de projet ; chaque projet garde ses données et ses réglages

const PROJETS_PROPRES = ['Épisodes et scripts', 'Personnages et décors', 'Brouillons et notes', 'Mémoire et plan', 'Onglets et listes', 'Thème et couleurs', 'Typographie', 'Sauvegardes'];
const PROJETS_CLES_NAVIGATEUR = ['lemenu_theme', 'cfg_mots_par_minute'];

const Projets = {
  liste: [],
  corbeille: [],
  menuOuvert: false,
  fichiers: [],
  manuscrit: [],
  nomsImport: [],

  async charger() {
    this.liste = await api.get('projets');
    Roman.appliquer(this.actuel());
    // Le projet retenu a été retiré ailleurs : on revient au projet d'origine plutôt que d'échouer
    if (!this.liste.some(p => p.slug === PROJET)) this.changer('');
    document.addEventListener('mousedown', event => {
      if (this.menuOuvert && !event.target.closest('#projets-menu, #projets-bouton')) this.fermerMenu();
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && this.menuOuvert) this.fermerMenu(true);
    });
  },

  actuel() {
    return this.liste.find(p => p.slug === PROJET);
  },

  // Le projet ouvert ne se lit pas (fichier abîmé, dossier protégé) : la raison, et de quoi continuer
  rendrePanne() {
    const p = this.actuel();
    const autres = this.liste.filter(x => !x.panne);
    document.querySelectorAll('.nav-btn').forEach(b => { b.disabled = true; b.classList.remove('active'); });
    document.getElementById('content').innerHTML = `
      <section class="an-carte" role="alert" style="max-width: 860px; margin: 32px auto">
        <h2 class="an-titre">« ${esc(p.nom)} » ne s'ouvre pas</h2>
        <p>${esc(p.panne)}</p>
        <div class="an-ligne">
          <button type="button" class="btn btn-primary btn-sm" onclick="location.reload()">Réessayer</button>
          ${autres.map(x => `<button type="button" class="btn btn-ghost btn-sm" onclick="Projets.changer('${esc(x.slug)}')">Ouvrir « ${esc(x.nom)} »</button>`).join('')}
        </div>
        <p class="an-note">Pour reprendre une sauvegarde, dépose son fichier .continuite ci-dessous, puis choisis « Remplacer » : la version abîmée part dans la corbeille des projets, elle n'est pas effacée.</p>
        <div id="portable-panel"></div>
      </section>`;
    Portable.mode = 'remplacer';
    return Portable.rendrePanel();
  },

  // Chaque projet se décrit avec ses propres mots, même ouvert depuis un autre
  _resume(p) {
    const [unite, texte] = { roman: ['chapitre', 'texte'], film: ['acte', 'scénario'], bd: ['planche', 'scénario'], theatre: ['scène', 'texte'], pub: ['spot', 'script'], jeu: ['lieu', 'script'] }[p.type] || ['épisode', 'script'];
    const forme = (FORMES_TYPE[p.type] || []).find(f => f[0] === p.forme)?.[1];
    const genre = {
      theatre: `Théâtre${forme ? ` · ${forme.toLowerCase()}` : ''}`,
      pub: `Pub${forme ? ` · ${forme}` : ''}`,
      jeu: forme || 'Jeu vidéo',
      roman: p.livres === 'plusieurs' ? 'Série de romans' : 'Roman',
      film: p.forme === 'court' ? 'Court métrage' : 'Long métrage',
      bd: `${p.livres === 'plusieurs' ? 'Série de BD' : 'BD'} ${BD_FORMATS_NOMS[p.format] || ''}`.trim(),
    }[p.type] || 'Série TV';
    if (p.panne) return `${genre} · ne s'ouvre pas`;
    if (!p.episodes) return `${genre} · 0 ${unite}`;
    return `${genre} · ${p.episodes} ${unite === 'lieu' && p.episodes > 1 ? 'lieux' : unite + (p.episodes > 1 ? 's' : '')} · ${p.scripts} ${texte}${p.scripts > 1 ? 's' : ''}${p.storyboard ? ' · storyboard' : ''}`;
  },

  basculerMenu() {
    if (this.menuOuvert) this.fermerMenu();
    else this.ouvrirMenu();
  },

  ouvrirMenu() {
    const menu = document.getElementById('projets-menu');
    menu.innerHTML = `
      ${this.liste.map(p => `
        <button type="button" role="menuitem" class="projets-entree ${p.slug === PROJET ? 'actif' : ''}" onclick="Projets.changer('${esc(p.slug)}')">
          <span>${p.slug === PROJET ? '✓ ' : ''}${esc(p.nom)}</span><small class="vo-brut">${esc(this._resume(p))}</small>
        </button>`).join('')}
      <div class="projets-separe"></div>
      <button type="button" role="menuitem" class="projets-entree projets-action" onclick="Projets.gerer()">+ Nouveau projet</button>
      <button type="button" role="menuitem" class="projets-entree" onclick="Projets.gerer()">Gérer les projets</button>
    `;
    menu.hidden = false;
    this.menuOuvert = true;
    document.getElementById('projets-bouton').setAttribute('aria-expanded', 'true');
    menu.querySelector('button').focus();
  },

  fermerMenu(rendreFocus = false) {
    document.getElementById('projets-menu').hidden = true;
    this.menuOuvert = false;
    const bouton = document.getElementById('projets-bouton');
    bouton.setAttribute('aria-expanded', 'false');
    if (rendreFocus) bouton.focus();
  },

  async gerer() {
    this.fermerMenu();
    switchTab('settings');
    retenir(cleProjet(TAB_STORAGE_KEY), 'settings');
    await initTab('settings');
    document.getElementById('projets-panel')?.scrollIntoView({ block: 'start' });
    document.getElementById('projet-nom')?.focus();
  },

  // Le texte en attente part d'abord dans le projet ouvert, puis la page repart sur le nouveau
  async changer(slug) {
    if (!await peutPartir()) return;
    try {
      if (slug) localStorage.setItem('lemenu_projet', slug);
      else localStorage.removeItem('lemenu_projet');
    } catch (e) {}
    location.reload();
  },

  async rendrePanel() {
    const panel = document.getElementById('projets-panel');
    if (!panel) return;
    this.corbeille = await api.get('projets/corbeille');
    this.modelesPerso = await api.get('projets/modeles').catch(() => []);
    if (!Array.isArray(this.modelesPerso)) this.modelesPerso = [];
    if (!panel.isConnected) return;
    Saisie.garder(() => this._dessinerPanel(panel));
    // Les choix repris par le redessin (« Roman ») remettent leurs options et leurs modèles
    this.choisirType();
  },

  _dessinerPanel(panel) {
    // Un nouveau projet commencé reste en place quand la liste change au-dessus de lui
    const commence = panel.querySelector('#projet-nom')?.value.trim() ? panel.querySelector('.projets-formulaire') : null;
    panel.innerHTML = `
      <div class="projets-config">
        <div class="projets-colonne">
          <div class="projets-liste">
            ${this.liste.map(p => `
              <div class="projets-ligne">
                <div><strong>${esc(p.nom)}</strong><small class="vo-brut">${esc(this._resume(p))}${p.slug === PROJET ? ' · projet ouvert' : ''}</small></div>
                <div class="projets-actions">
                  ${p.slug === PROJET ? '' : `<button type="button" class="ec-lien" onclick="Projets.changer('${esc(p.slug)}')">Ouvrir</button>`}
                  <button type="button" class="ec-lien" onclick="Projets.renommer('${esc(p.slug)}')">Renommer</button>
                  <button type="button" class="ec-lien" onclick="Projets.dupliquer('${esc(p.slug)}')">Dupliquer</button>
                  <button type="button" class="ec-lien" onclick="Projets.enregistrerModele('${esc(p.slug)}')">Enregistrer comme modèle</button>
                  ${p.type === 'roman' ? `<button type="button" class="ec-lien vo-brut" onclick="Projets.changerLivres('${esc(p.slug)}')">${p.livres === 'plusieurs' ? 'Passer en roman seul' : 'Passer en série de romans'}</button>` : ''}
                  ${p.type === 'roman' && p.scripts ? `<button type="button" class="ec-lien vo-brut" onclick="Projets.adapter('${esc(p.slug)}')">Adapter en scénario</button>` : ''}
                  ${p.type === 'roman' && p.scripts > 1 ? `<button type="button" class="ec-lien vo-brut" onclick="Projets.decouper('${esc(p.slug)}')">Découper en épisodes</button>` : ''}
                  ${p.type === 'bd' ? `<button type="button" class="ec-lien vo-brut" onclick="Projets.changerLivres('${esc(p.slug)}')">${p.livres === 'plusieurs' ? 'Passer en album seul' : 'Passer en série d\'albums'}</button>` : ''}
                  <button type="button" class="ec-lien vo-brut" onclick="Projets.basculerStoryboard('${esc(p.slug)}')">${p.storyboard ? 'Retirer le storyboard' : 'Ajouter le storyboard'}</button>
                  ${p.slug && p.slug !== PROJET ? `<button type="button" class="ec-lien" onclick="Projets.retirer('${esc(p.slug)}')">Retirer</button>` : ''}
                </div>
              </div>`).join('')}
          </div>
          <p class="an-label">Propre à chaque projet</p>
          <ul class="projets-propres">${PROJETS_PROPRES.map(r => `<li>✓ ${esc(r)}</li>`).join('')}</ul>
        </div>
        <div class="projets-colonne projets-formulaire">
          <p class="an-label">Nouveau projet</p>
          <label class="an-label" for="projet-nom">Nom</label>
          <input id="projet-nom" type="text" maxlength="80" placeholder="Nom du projet">
          <p class="an-label" id="projet-type-label">Ce que tu écris</p>
          <div class="projets-types vo-brut" role="radiogroup" aria-labelledby="projet-type-label">
            <label class="projets-type"><input type="radio" name="projet-type" value="serie" checked onchange="Projets.choisirType()"><strong>Série TV</strong><small>Saisons, épisodes, scripts</small></label>
            <label class="projets-type"><input type="radio" name="projet-type" value="roman" onchange="Projets.choisirType()"><strong>Roman</strong><small>Livres, chapitres, manuscrit</small></label>
            <label class="projets-type"><input type="radio" name="projet-type" value="film" onchange="Projets.choisirType()"><strong>Scénario</strong><small>Un film, des séquences, un script</small></label>
            <label class="projets-type"><input type="radio" name="projet-type" value="bd" onchange="Projets.choisirType()"><strong>BD</strong><small>Albums, planches, cases, bulles</small></label>
            <label class="projets-type"><input type="radio" name="projet-type" value="theatre" onchange="Projets.choisirType()"><strong>Théâtre</strong><small>Actes, scènes, répliques, didascalies</small></label>
            <label class="projets-type"><input type="radio" name="projet-type" value="pub" onchange="Projets.choisirType()"><strong>Pub</strong><small>Campagnes, spots, image et son</small></label>
            <label class="projets-type"><input type="radio" name="projet-type" value="jeu" onchange="Projets.choisirType()"><strong>Jeu vidéo</strong><small>Chapitres, lieux, dialogues, énigmes</small></label>
          </div>
          <div id="projet-livres" class="projets-types vo-brut" role="radiogroup" aria-label="Nombre de livres" hidden>
            <label class="projets-type"><input type="radio" name="projet-livres" value="un" checked><strong>Un roman</strong><small>Des chapitres, sans livres</small></label>
            <label class="projets-type"><input type="radio" name="projet-livres" value="plusieurs"><strong>Une série de romans</strong><small>Des livres, puis des chapitres</small></label>
          </div>
          <div id="projet-forme" class="projets-types vo-brut" role="radiogroup" aria-label="Forme" hidden></div>
          <p class="an-label" id="projet-modele-label">Pour commencer</p>
          <div id="projet-modele" class="projets-types vo-brut" role="radiogroup" aria-labelledby="projet-modele-label"></div>
          <div id="projet-bd" class="projets-colonne vo-brut" hidden>
            <div class="projets-types" role="radiogroup" aria-label="Nombre d'albums">
              <label class="projets-type"><input type="radio" name="projet-albums" value="un" checked><strong>Un album</strong><small>Des planches, sans albums</small></label>
              <label class="projets-type"><input type="radio" name="projet-albums" value="plusieurs"><strong>Une série d'albums</strong><small>Des albums, puis des planches</small></label>
            </div>
            <label class="an-label" for="projet-format">Format des pages</label>
            <select id="projet-format">${Object.entries(BD_FORMATS_NOMS).map(([k, l]) => `<option value="${k}">${l.charAt(0).toUpperCase() + l.slice(1)}${k === 'fb' ? ' · 46 planches' : ''}</option>`).join('')}</select>
          </div>
          <label class="projets-type projets-interrupteur vo-brut"><input id="projet-storyboard" type="checkbox"><strong>Storyboard</strong><small id="projet-storyboard-aide">Chaque scène se découpe en plans dessinés. Tu peux l'ajouter plus tard.</small></label>
          <label class="an-label" for="projet-depart">Réglages de départ</label>
          <select id="projet-depart">
            ${this.liste.map(p => `<option value="${esc(p.slug)}" ${p.slug === PROJET ? 'selected' : ''}>Copier ceux de ${esc(p.nom)}</option>`).join('')}
            <option value="__defaut">Réglages par défaut</option>
          </select>
          <p class="an-note">Seuls les réglages sont copiés. Le nouveau projet démarre sans scripts ; un modèle ne prépare que la structure et des repères.</p>
          <button type="button" class="btn btn-primary btn-sm" onclick="Projets.creer()">Créer le projet</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="DEMO.proposer()">Projet de démonstration</button>
        </div>
      </div>
      ${this.corbeille.length ? `
        <div class="projets-bloc">
          <p class="an-label">Projets retirés</p>
          <div class="projets-liste">${this.corbeille.map(p => `
            <div class="projets-ligne">
              <div><strong>${esc(p.nom)}</strong><small>Retiré le ${new Date(p.date).toLocaleDateString('fr-FR', { dateStyle: 'medium' })}</small></div>
              <div class="projets-actions"><button type="button" class="ec-lien" onclick="Projets.restaurer('${esc(p.dossier)}')">Restaurer</button></div>
            </div>`).join('')}</div>
        </div>` : ''}
      <div class="projets-bloc">
        ${Roman.film ? `
        <p class="an-label">Importer le scénario dans ${esc(this.actuel()?.nom || '')}</p>
        <p class="an-note vo-brut">Formats : Final Draft (.fdx), Fountain, Highland, Fade In, Celtx, Montage, PDF de scénario, Word, LibreOffice, RTF et texte. WriterDuet et Movie Magic : exporte d'abord en Final Draft ou en Fountain. Un autre format : l'app regarde ce que contient le fichier et en tire le texte, à vérifier dans l'aperçu.</p>
        <p class="an-note vo-brut">Chaque INT. ou EXT. ouvre une séquence. Le film est coupé en actes aux proportions habituelles ; tu pourras déplacer les coupures dans Écriture → Structure.</p>
        <div class="an-ligne">
          <input id="import-fichiers" type="file" aria-label="Choisir le scénario" onchange="Projets.choisirScenario(this.files)">
          <label class="an-label" for="import-actes">Actes</label>
          <select id="import-actes" onchange="Projets.apercuScenario()">${[1, 2, 3, 4, 5].map(n => `<option value="${n}" ${n === 3 ? 'selected' : ''}>${n}</option>`).join('')}</select>
        </div>` : Roman.genre ? `
        <p class="an-label">Importer ${{ theatre: 'la pièce', pub: 'les spots', jeu: 'le script du jeu' }[Roman.type]} dans ${esc(this.actuel()?.nom || '')}</p>
        <p class="an-note vo-brut">${{
          theatre: 'Formats : Word, LibreOffice, PDF, RTF, HTML, Markdown, texte, Fountain. « ACTE II » ouvre un acte, « SCÈNE 3 » (ou TABLEAU 3) une scène. Une réplique : « JULIETTE. — Texte », « JULIETTE : Texte », ou le NOM sur sa ligne puis le texte. Une didascalie entre parenthèses ; « (Rose entre.) » et « (Il sort.) » font entrer et sortir les personnages.',
          pub: 'Formats : Word, LibreOffice, PDF, RTF, texte. « CAMPAGNE » ouvre une campagne, « SPOT 2 — Titre » un spot. Dans un spot, « IMAGE : » ouvre un plan, puis « VO : », « SON : », « MENTION : » ou « NOM : ». « (3 s) » fixe une durée, « [garder] » marque un plan à garder dans la version courte.',
          jeu: 'Formats : Twine (.twee), Yarn (.yarn), Ink (.ink), Word, texte. « CHAPITRE 2 » ouvre un chapitre, « LIEU : Le port » (ou un titre) un lieu. Dans un lieu : « OBJET : corde », « SORTIE : La falaise [si corde] », « ÉNIGME : Réparer : rame + corde -> barque », « NOM : réplique », « >> choix », « DONNE : clé ».',
        }[Roman.type]} Ce qui a déjà un texte n'est jamais écrasé.</p>
        <div class="an-ligne">
          <input id="import-fichiers" type="file" multiple aria-label="Choisir les fichiers" onchange="Projets.choisirManuscrit(this.files)">
          <label class="an-label" for="import-saison">Première saison</label><input id="import-saison" class="an-nombre" type="number" min="1" value="1" onchange="Projets.numeroterManuscrit()">
        </div>` : Roman.actif || Roman.bd ? `
        <p class="an-label">Importer ${Roman.bd ? 'le scénario' : 'le manuscrit'} dans ${esc(this.actuel()?.nom || '')}</p>
        <p class="an-note vo-brut">Formats : Word, LibreOffice, ePub, RTF, PDF, HTML, Markdown, texte, Fountain, et Scrivener compressé en .zip. Pages et Google Docs : exporte d'abord en Word. Un autre format : l'app regarde ce que contient le fichier et en tire le texte, à vérifier dans l'aperçu.</p>
        <p class="an-note vo-brut">${Roman.bd
          ? `Une ligne « PLANCHE 3 » (ou PAGE 3) ouvre une planche${Roman.plusieurs ? ', « Album 2 » ou « Tome 2 » ouvre un album' : ''}. Dans la planche, « CASE 2 » (ou PANEL 2, VIGNETTE 2) ouvre une case : la description suit, puis une ligne « MARIE : » par bulle. RÉCITATIF : et SFX : sont lus comme tels. Une planche qui a déjà un texte n'est jamais écrasée.`
          : `Un titre « Chapitre 3 » ou un titre de niveau 1 ou 2 ouvre un chapitre${Roman.plusieurs ? ', « Livre 2 » ou « Tome 2 » ouvre un livre' : ''}. Une ligne *** coupe une scène. Un fichier sans titre devient un chapitre. Un chapitre qui a déjà un texte n'est jamais écrasé.`}</p>
        <div class="an-ligne">
          <input id="import-fichiers" type="file" multiple aria-label="Choisir le manuscrit" onchange="Projets.choisirManuscrit(this.files)">
          ${Roman.plusieurs ? `<label class="an-label" for="import-saison">Première saison</label><input id="import-saison" class="an-nombre" type="number" min="1" value="1" onchange="Projets.numeroterManuscrit()">` : ''}
        </div>` : `
        <p class="an-label">Importer des scripts dans ${esc(this.actuel()?.nom || '')}</p>
        <p class="an-note">Formats : .txt, .fountain, .md, .pdf, Final Draft, Montage, Celtx, Word, LibreOffice, RTF et HTML ; un autre format, l'app y cherche le texte. Un nom comme <span class="vo-brut">S2E05</span>, 2x05 ou « Saison 2 épisode 5 » place le script tout seul. Un épisode qui a déjà un script n'est jamais écrasé.</p>
        <div class="an-ligne">
          <input id="import-fichiers" type="file" multiple aria-label="Choisir les scripts" onchange="Projets.choisirFichiers(this.files)">
          <label class="btn btn-secondary btn-sm ct-fichier">Choisir un dossier<input type="file" webkitdirectory multiple aria-label="Choisir le dossier de la série" onchange="Projets.choisirDossier(this.files); this.value = ''"></label>
          <label class="an-label" for="import-saison">Saison, quand le nom ne dit rien</label>
          <input id="import-saison" class="an-nombre" type="number" min="1" value="1" onchange="Projets.renumeroter()">
        </div>`}
        <div id="import-apercu"></div>
        <div id="import-noms"></div>
        <div id="import-roles"></div>
      </div>
    `;
    if (commence) this._reprendreFormulaire(panel, commence);
    else this._typeParDefaut();
    if (Roman.actif || Roman.bd || Roman.genre) this._rendreManuscrit();
    else if (Roman.film) this.apercuScenario();
    else this._rendreApercu();
    this._rendreNoms();
  },

  // Le formulaire commencé, avec les projets et les modèles d'aujourd'hui
  _reprendreFormulaire(panel, commence) {
    const neuf = panel.querySelector('.projets-formulaire');
    const depart = commence.querySelector('#projet-depart'), choix = depart.value;
    depart.innerHTML = neuf.querySelector('#projet-depart').innerHTML;
    if ([...depart.options].some(o => o.value === choix)) depart.value = choix;
    const modele = commence.querySelector('input[name="projet-modele"]:checked')?.value;
    neuf.replaceWith(commence);
    delete commence.querySelector('#projet-modele').dataset.type;
    this.choisirType();
    const garde = [...commence.querySelectorAll('input[name="projet-modele"]')].find(r => r.value === modele);
    if (garde) garde.checked = true;
  },

  async restaurer(dossier) {
    const res = await api.essai.post('projets/restaurer', { dossier });
    if (res.error) { toast(res.error, 'error'); return; }
    toast('Projet restauré', 'success');
    await this._rafraichir();
  },

  // ─── Import de scripts ───────────────────────────────────────────────────

  _lireNomFichier(nom) {
    const base = nom.normalize('NFC').replace(/\.[^.]+$/, '');
    const motifs = [/S(\d{1,2})\s*[-_ ]?\s*[EX]\s*(\d{1,3})/i, /(?<!\d)(\d{1,2})x(\d{1,3})(?!\d)/i, /(?:saison|partie|volume)\s*(\d{1,2}).*?(?:[ée]p(?:isode)?|chapitre)\s*(\d{1,3})/i];
    for (const motif of motifs) {
      const m = base.match(motif);
      if (m) return { saison: Number(m[1]), numero: Number(m[2]), titre: base.replace(m[0], '').replace(/^[\s_.-]+|[\s_.-]+$/g, '').replace(/_/g, ' ') };
    }
    return { saison: 0, numero: 0, titre: base.replace(/_/g, ' ') };
  },

  // Le texte en UTF-8 et le PDF se lisent ici ; Word, ePub, RTF, les autres formats et les autres encodages (Windows, vieux Mac, « Unicode » du Bloc-notes) passent par le serveur
  async _lireTexte(fichier, garderTitres = false) {
    let octets;
    try { octets = await fichier.arrayBuffer(); }
    catch (e) { throw new Error('Ce fichier ne peut pas être lu. Si c\'est un dossier, passe par l\'import d\'un dossier.'); }
    if (/\.pdf$/i.test(fichier.name)) return this._lirePdf(octets);
    // Un fichier sans extension ou d'un format inconnu passe aussi par le serveur, qui regarde son contenu
    const brut = ROMAN_FORMATS_TEXTE.test(fichier.name);
    if (brut) {
      try { return textePropre(new TextDecoder('utf-8', { fatal: true }).decode(octets)); } catch (e) { /* pas de l'UTF-8 */ }
    }
    let binaire = '';
    const vue = new Uint8Array(octets);
    for (let i = 0; i < vue.length; i += 0x8000) binaire += String.fromCharCode(...vue.subarray(i, i + 0x8000));
    const res = await api.essai.post('ecriture_extraire', { nom: fichier.name, donnees: btoa(binaire) });
    if (res.error) throw new Error(res.error);
    // Les rôles d'un fichier Montage, et leurs notes, sont gardés pour les proposer aux fiches personnages
    if (Array.isArray(res.roles)) for (const r of res.roles) {
      const cle = String(r.nom).toLowerCase();
      const avant = this.rolesTrouves.get(cle);
      if (!avant || String(r.notes).length > String(avant.notes).length) this.rolesTrouves.set(cle, { nom: r.nom, notes: r.notes || '' });
    }
    return garderTitres || brut ? res.texte : res.texte.replace(/^#{1,6}\s+/gm, '');
  },

  async _lirePdf(octets) {
    const pdfjsLib = window['pdfjs-dist/build/pdf'];
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdfjs/pdf.worker.min.js';
    let pdf;
    try { pdf = await pdfjsLib.getDocument({ data: new Uint8Array(octets) }).promise; }
    catch (e) { throw new Error(e?.name === 'PasswordException' ? 'Ce PDF est protégé par un mot de passe : enlève-le, puis réessaie.' : 'Ce PDF est abîmé ou illisible.'); }
    const pages = [];
    for (let p = 1; p <= pdf.numPages; p++) {
      const page = await pdf.getPage(p);
      const vue = page.getViewport({ scale: 1 });
      const poses = (await page.getTextContent()).items.filter(i => i.str).map(i => ({ i, m: pdfjsLib.Util.transform(vue.transform, i.transform) }));
      // Un texte de travers est un filigrane
      pages.push({ haut: vue.height, mots: poses.filter(({ m }) => Math.abs(m[1]) < 0.01).map(({ i, m }) => ({ t: i.str, x: m[4], y: vue.height - m[5], l: i.width, h: Math.hypot(m[2], m[3]) || 12 })) });
    }
    const texte = textePropre(this._pdfEnTexte(pages)).trim();
    if (!texte) throw new Error('Aucun texte dans ce PDF : ce sont sans doute des pages scannées.');
    return texte;
  },

  // Un PDF pose ses mots un à un sur la page, sans dire où finit un paragraphe : leur place le dit. Un écart plus grand que l'interligne est une ligne vide,
  // une ligne pleine (le mot suivant n'y tenait pas) continue dessous
  _pdfEnTexte(pages) {
    // La plus petite des valeurs qui reviennent
    const courante = valeurs => {
      const n = new Map();
      valeurs.forEach(v => n.set(v, (n.get(v) || 0) + 1));
      return Math.min(...[...n].filter(([, k]) => k >= valeurs.length / 10).map(([v]) => v));
    };
    const ecart = (a, b) => Math.round(a.y - b.y);
    const lues = this._pdfLignes(pages);
    const interligne = courante(lues.flatMap(l => l.slice(1).map((x, i) => ecart(l[i], x))));
    const corps = this._pdfSansBords(lues, interligne);
    // Un livre décale une page sur deux, du côté de la reliure
    const [paire, impaire] = [0, 1].map(k => courante(corps.filter((_, p) => p % 2 === k).flat().map(l => Math.round(l.x))));
    const reliure = impaire - paire;
    if (Math.abs(reliure) > 2 && Math.abs(reliure) < 45) corps.forEach((l, p) => p % 2 && l.forEach(x => { x.x -= reliure; x.fin -= reliure; }));
    // Une réplique coupée par la page : « (SUITE) » en bas, puis « PAUL (SUITE) » en haut de la suivante
    const coupure = /\((?:MORE|SUITE|PLUS|À SUIVRE|CONT(?:INUED|['’]D|\.)?)\)$/i;
    corps.forEach((l, p) => {
      const [bas, haut] = [l[l.length - 1], corps[p + 1]?.[0]];
      if (l.length < 2 || !haut || bas.t.search(coupure) !== 0) return;
      l.pop();
      if (nomSeul(haut.t) && coupure.test(haut.t) && corps[p + 1].length > 1) { corps[p + 1].shift(); l[l.length - 1].coupee = true; }
    });

    corps.forEach(l => l.forEach((x, i) => { x.haut = !i; x.ecart = i ? ecart(l[i - 1], x) : 0; }));
    const lignes = corps.flat();
    const colonnes = new Map();
    const colonne = l => Math.round(l.x / 4);
    lignes.forEach(l => {
      if (!colonnes.has(colonne(l))) colonnes.set(colonne(l), { fins: [], ecarts: [] });
      colonnes.get(colonne(l)).fins.push(l.fin);
    });
    // Le bord droit de la colonne, sans la rare ligne qui le dépasse
    colonnes.forEach((c, k) => {
      const fins = [-1, 0, 1].flatMap(d => colonnes.get(k + d)?.fins || []).sort((a, b) => b - a);
      c.bord = fins.length > 3 ? fins[Math.floor(fins.length / 50)] : Infinity;
    });
    const pleine = (a, b) => a.fin + (b.t.split(' ')[0].length + 1) * 1.3 * (a.fin - a.x) / a.t.length > colonnes.get(colonne(a)).bord;
    const alignees = (a, b) => Math.abs(a.x - b.x) < 3;
    // Une sitcom met ses répliques à double interligne, et pas ses actions : chaque colonne a le sien
    lignes.forEach((x, i) => { if (!x.haut && alignees(lignes[i - 1], x) && pleine(lignes[i - 1], x)) colonnes.get(colonne(x)).ecarts.push(x.ecart); });
    colonnes.forEach(c => { c.pas = c.ecarts.length > Math.max(2, c.fins.length / 5) ? courante(c.ecarts) : interligne; });
    const large = Math.max(interligne, ...[...colonnes.values()].map(c => c.pas));
    const pas = l => colonnes.get(colonne(l)).pas;
    // En haut d'une page, l'écart ne dit rien
    lignes.forEach((x, i) => { x.pres = x.haut || x.ecart <= 1.3 * Math.max(pas(lignes[i - 1]), pas(x)); });
    // Les paragraphes d'un roman commencent en retrait, après une ligne qui n'est pas pleine ; dans une pièce au retrait suspendu, ce sont les lignes suivantes
    const retrait = (a, b) => b.x - a.x > b.h * 0.8 && b.x - a.x < b.h * 3.5 && !b.t.startsWith('(');
    const alinea = lignes.reduce((n, x, i) => n + (!x.haut && x.pres && retrait(lignes[i - 1], x) ? (pleine(lignes[i - 1], x) ? -1 : 1) : 0), 0) > 0;
    const enRetrait = l => alinea && [...colonnes].some(([c, { fins }]) => fins.length > 3 && retrait({ x: c * 4 }, l));
    lignes.forEach((x, i) => {
      const avant = lignes[i - 1];
      x.titre = EN_TETE.test(x.t) || (i > 0 && (Math.abs(x.h - avant.h) > 1 || (/[.!?…»”]$/.test(avant.t) && (this._pdfTitre(x.t) || !!nomSeul(x.t)))));
    });
    // Des vers, une chanson : la plupart des lignes ne sont pas pleines, ou chacune commence par une capitale, ou elles sont centrées. L'auteur a voulu ses retours à la ligne
    const puce = /^(?:[—–•▪*-]\s|\d{1,3}[.)]\s|\()/;
    const rare = l => colonnes.get(colonne(l)).fins.length < lignes.length / 10;
    const centrees = (a, b) => Math.abs(a.x + a.fin - b.x - b.fin) < 6 && rare(a) && rare(b) && !nomSeul(a.t) && !/^\(.*\)$/.test(a.t);
    const suites = tient => lignes.reduce((r, x, i) => { if (i && x.pres && !x.titre && !puce.test(x.t) && !this._pdfTitre(lignes[i - 1].t) && tient(lignes[i - 1], x)) r[r.length - 1].push(x); else r.push([x]); return r; }, []);
    suites(alignees).filter(s => {
      const pleines = s.filter((x, i) => s[i + 1] && pleine(x, s[i + 1])).length;
      const capitales = s.slice(1).every(x => /^\P{L}*\p{Lu}/u.test(x.t));
      return s.length > 2 && !enRetrait(s[0]) && (pleines < (s.length - 1) / (capitales ? 1 : 2) || (capitales && s.length > 3));
    }).concat(suites(centrees).filter(s => s.filter((x, i) => i && !alignees(s[i - 1], x)).length > 1)).flat().forEach(x => { x.vers = true; });

    const connus = new Set(lignes.map(l => l.t).join(' ').toLowerCase().match(/[\p{L}\d'’]+(?:-[\p{L}\d'’]+)*/gu));
    // « entre-/pôt » se recolle ; « dit-/elle », « Jean-/Luc », « peut-/être », « c'est-à-/dire » gardent leur trait d'union
    const recoller = (a, b) => {
      const [debut, suite] = [a.match(/[\p{L}\d'’-]+-$/u)?.[0].toLowerCase(), b.match(/^[\p{L}\d'’]+/u)?.[0]];
      if (!debut || !suite) return `${a} ${b}`;
      const compose = connus.has(debut + suite.toLowerCase()) || (!connus.has(debut.slice(0, -1) + suite.toLowerCase())
        && (/^(?:\p{Lu}|\d|(?:je|tu|ils?|elles?|on|nous|vous|ce|t|y|en|là|ci|mêmes?|moi|toi|lui)$)/u.test(suite)
          || /(?:^|-)(?:peut|après|avant|là|grand|petit|demi|quelques|rendez|week|arc|dix|vingt|trente|quarante|cinquante|soixante|quatre)-$|-(?:à|au|de|du|en|et|la|le|les|sous|sur)-$/.test(debut)));
      return (compose ? a : a.slice(0, -1)) + b;
    };
    const texte = [];
    let debut = true;
    lignes.forEach((x, i) => {
      const [avant, dernier] = [lignes[i - 1], texte[texte.length - 1]];
      if (!avant) { texte.push(x.t); return; }
      const cote = Math.abs(x.x - avant.x);
      // « PAUL », « (bas) » : la réplique vient dessous, même sur la page d'après
      const annonce = !this._pdfTitre(dernier) && (nomSeul(dernier) || (/^\(.*\)$/.test(dernier) && texte[texte.length - 2]));
      const proche = x.pres || (annonce && x.t.startsWith('(') && x.ecart <= 1.3 * large);
      const vers = avant.vers && x.vers && !x.titre;
      // Même colonne ; ou, après la première ligne d'un paragraphe, son retrait. « (en regardant » continue jusqu'à la parenthèse fermée
      if (proche && (avant.coupee || /^\([^)]*$/.test(dernier) || (!annonce && !x.titre && !vers && !(x.haut && EN_TETE.test(dernier)) && pleine(avant, x)
        && (cote < 3 ? !enRetrait(x) : debut && cote < x.h * 3.5) && !puce.test(x.t)))) {
        texte[texte.length - 1] = recoller(dernier, x.t);
        debut = false;
        return;
      }
      // Une autre colonne est un autre paragraphe, sauf la réplique sous son nom et des lignes centrées
      const colle = proche && (!x.haut || vers || (annonce && !nomSeul(x.t))) && (cote < 3 ? !enRetrait(x) : annonce || vers || x.t.startsWith('('));
      if (!colle) texte.push('');
      texte.push(x.t);
      debut = true;
    });
    return texte.join('\n');
  },

  // « Chapitre 3 », « SCÈNE 2 », « CASE 4 » ; « Page 3 » n'est un titre que dans une BD
  _pdfTitre: t => !!Roman._titre(t) || (Object.values(OUVRE_UNITE).some(o => o.test(t)) && (Roman.bd || !/^p/i.test(t) || /^pl/i.test(t))),

  _pdfLignes(pages) {
    const tailles = new Map();
    pages.forEach(({ mots }) => mots.forEach(m => tailles.set(m.h, (tailles.get(m.h) || 0) + m.t.length)));
    const taille = [...tailles].sort((a, b) => b[1] - a[1])[0]?.[0];
    return pages.map(({ haut, mots }) => {
      // Une lettrine est posée sur la deuxième ou la troisième ligne, et commence la première
      const lettrines = [];
      const poses = mots.map(m => {
        if (m.h < taille * 1.8 || !/^\P{L}*\p{L}['’]?\s*$/u.test(m.t)) return m;
        const cotes = mots.filter(n => n.t.trim() && n.x > m.x && n.x < m.x + m.l + taille * 2 && n.y > m.y - 2 && n.y < m.y + m.h);
        const y = Math.max(...cotes.map(n => n.y));
        if (!(y > m.y + taille / 2)) return m;
        lettrines.push({ x: m.x, cote: Math.min(...cotes.map(n => n.x)), bas: m.y - taille * 2, haut: y });
        return { ...m, y, h: taille, colle: !/[ÀÔ]/.test(m.t) };
      });
      const lignes = [];
      for (const m of poses.sort((a, b) => b.y - a.y || a.x - b.x)) {
        const l = lignes[lignes.length - 1];
        if (!l || l.y - m.y >= m.h * 0.4) lignes.push({ y: m.y, mots: [m] });
        // Un faux gras écrit le mot deux fois, à peine décalé
        else if (!l.mots.some(n => n.t === m.t && Math.abs(n.x - m.x) < m.h * 0.1)) l.mots.push(m);
      }
      return lignes.map(({ y, mots }) => {
        const pleins = mots.sort((a, b) => a.x - b.x).filter(m => m.t.trim());
        if (!pleins.length) return null;
        // « 12  INT. SALON  12 » : le numéro de scène de la marge de droite, et l'étoile d'une ligne révisée
        const [premier, dernier] = [pleins[0], pleins[pleins.length - 1]];
        if (pleins.length > 1 && (/^\s*\*+\s*$/.test(dernier.t) || (pleins.length > 2 && dernier.t.trim() === premier.t.trim() && /^\P{L}*\d\P{L}*$/u.test(premier.t)))) pleins.pop();
        const fin = pleins[pleins.length - 1];
        let t = '', ou = Infinity;
        for (const m of mots.slice(0, mots.indexOf(fin) + 1)) { t += (m.x - ou > m.h * 0.15 ? ' ' : '') + m.t; ou = m.colle ? Infinity : m.x + m.l; }
        const x = lettrines.find(c => y > c.bas && y <= c.haut && Math.abs(premier.x - c.cote) < 3)?.x ?? premier.x;
        return { y, x, fin: fin.x + fin.l, h: pleins.reduce((a, b) => (b.t.length > a.t.length ? b : a)).h, marge: y > haut * 0.925 || y < haut * 0.075, bas: y < haut / 2, t: t.replace(/\s+/g, ' ').trim() };
      }).filter(Boolean);
    });
  },

  // Autour du texte, ce qui revient au même endroit d'une page à l'autre n'en est pas : titre courant, date, numéro (« 12 » seul ouvrirait un chapitre).
  // « PLANCHE 3 » ou « INT. SALON » en haut de leur page en sont
  _pdfSansBords(pages, interligne) {
    const seul = x => /^\P{L}*\d\P{L}*$/u.test(x.t);
    const titre = x => !seul(x) && !(x.bas && /^p(?:age|\.)/i.test(x.t)) && this._pdfTitre(x.t);
    const bords = l => [...new Set([...l.slice(0, 3), ...l.slice(-3)])];
    // « Page 12 », puis « Page 13 » : le numéro suit la page, c'est la même ligne ; « La fuite 3 » nomme le chapitre
    const forme = x => (seul(x) || titre(x) ? x.t : x.t.replace(/\d+/g, '0'));
    const suivi = (x, p) => (titre(x) ? [] : Array.from(x.t.matchAll(/\d+/g), m => `${x.t.slice(0, m.index)}<${m[0] - p}>${x.t.slice(m.index + m[0].length)}`));
    const vues = new Map();
    const cle = (x, f) => `${Math.round(x.y)} ${f}`;
    pages.forEach((l, p) => bords(l).forEach(x => [forme(x), ...suivi(x, p)].forEach(f => { if (!vues.has(cle(x, f))) vues.set(cle(x, f), []); vues.get(cle(x, f)).push(p); })));
    // « (CONTINUED) » en bas, « CONTINUED: » en haut : la scène continue
    const relais = x => /^(?:\d+[A-Z]?\s+)?(?:\(CONTINUED\)|CONTINUED:)(?:\s*\(\d+\))?(?:\s+\d+[A-Z]?)?$/i.test(x.t);
    const numero = (x, p) => relais(x) || suivi(x, p).some(f => vues.get(cle(x, f)).length > 1);
    // « LE GARDE » au bas de deux pages : on le lit bien plus souvent ailleurs, c'est quelqu'un qui parle
    const partout = new Map();
    pages.flat().forEach(x => partout.set(forme(x), (partout.get(forme(x)) || 0) + 1));
    const revient = (x, p) => {
      const ici = vues.get(cle(x, forme(x)));
      return numero(x, p) || (ici.length * 2 > partout.get(forme(x)) && ici.some(q => q !== p && (!titre(x) || Math.abs(q - p) < 3)));
    };
    // En partant du bord, jusqu'à la hauteur où commence le texte : là, les lignes ne reviennent plus
    const bordures = new Set();
    for (const bas of [false, true]) {
      const hauteurs = new Map();
      pages.forEach((l, p) => bords(l).filter(x => x.bas === bas).forEach(x => {
        const [n, tous] = hauteurs.get(Math.round(x.y)) || [0, 0];
        hauteurs.set(Math.round(x.y), [n + revient(x, p), tous + 1]);
      }));
      let autres = 0;
      for (const [y, [n, tous]] of [...hauteurs].sort(([a], [b]) => (bas ? a - b : b - a))) {
        autres += tous - n;
        if (autres > Math.max(1, pages.length / 10)) break;
        if (n > 1 && n >= tous * 0.75) bordures.add(y);
      }
    }
    const deBord = (x, p) => !EN_TETE.test(x.t) && ((x.marge && seul(x)) || relais(x) || (bordures.has(Math.round(x.y)) && revient(x, p)));
    return pages.map((l, p) => {
      const otees = new Set();
      for (const lignes of [l, [...l].reverse()]) {
        let k = 0;
        while (k < 3 && lignes[k] && deBord(lignes[k], p)) k++;
        // « PAUL » en haut de deux pages : sa réplique est juste dessous
        while (k && lignes[k] && !numero(lignes[k - 1], p) && Math.abs(lignes[k - 1].y - lignes[k].y) <= interligne * 1.3) k--;
        lignes.slice(0, k).forEach(x => otees.add(x));
      }
      return l.filter(x => !otees.has(x));
    });
  },

  async choisirFichiers(fichiers) {
    const tries = [...fichiers].sort((a, b) => a.name.localeCompare(b.name, 'fr', { numeric: true }));
    this.rolesTrouves = new Map();
    this.fichiers = tries.map(f => ({ fichier: f, nom: f.name, ...this._lireNomFichier(f.name), auto: false, etat: '' }));
    this.renumeroter();
  },

  // Tout un dossier : les sous-dossiers « Saison 2 » donnent la saison, les anciennes copies sont écartées,
  // et si deux fichiers donnent le même épisode, le plus récent gagne
  async choisirDossier(fichiers) {
    const formats = /\.(txt|fountain|md|markdown|pdf|fdx|montage|celtx|highland|fadein|docx|odt|rtf|html?)$/i;
    // « L'ancien » ou « La copie » sont des titres (même règle dans electron/surveillance.js)
    const ancien = /(?<!(?:^|[^\p{L}])(?:l|d|le|la|les|un|une|des|du|de|cet|cette|mon|ton|son|ma|ta|sa|notre|votre|leur|the|an?|my|your|his|her|our|their)['’\s_]+)(?<!\p{L})(?:old|ancien(?:ne)?|copie|copy|backup|sauvegarde)(?!\p{L})/iu;
    let ecartes = 0;
    const parEpisode = new Map();
    const sansNumero = [];
    for (const f of fichiers) {
      const chemin = (f.webkitRelativePath || f.name).normalize('NFC');
      if (chemin.split('/').some(p => p.startsWith('.')) || f.name.startsWith('~$') || !formats.test(f.name)) continue;
      if (ancien.test(f.name.normalize('NFC'))) { ecartes++; continue; }
      const lu = this._lireNomFichier(f.name);
      if (!lu.saison) {
        const dossier = chemin.split('/').slice(0, -1).reverse().map(d => d.match(/(?:saison|season|livre|tome|s)\s*(\d{1,2})\b/i)).find(Boolean);
        const ep = f.name.normalize('NFC').match(/(?:[ée]p(?:isode)?|chapitre|ch)\.?\s*(\d{1,3})/i);
        if (dossier && ep) Object.assign(lu, { saison: Number(dossier[1]), numero: Number(ep[1]), titre: lu.titre.replace(ep[0], '').replace(/^[\s_.:-]+|[\s_.:-]+$/g, '') });
      }
      if (!lu.saison) { sansNumero.push(f); continue; }
      const cle = `${lu.saison}:${lu.numero}`;
      const avant = parEpisode.get(cle);
      if (avant) ecartes++;
      if (!avant || avant.fichier.lastModified < f.lastModified) parEpisode.set(cle, { fichier: f, nom: chemin, ...lu, auto: false, etat: '' });
    }
    this.rolesTrouves = new Map();
    this.fichiers = [...parEpisode.values(), ...sansNumero.map(f => ({ fichier: f, nom: f.webkitRelativePath || f.name, ...this._lireNomFichier(f.name), auto: false, etat: '' }))]
      .sort((a, b) => (a.saison - b.saison) || (a.numero - b.numero) || a.nom.localeCompare(b.nom, 'fr', { numeric: true }));
    this.renumeroter();
    if (!this.fichiers.length) toast('Aucun script reconnu dans ce dossier.', 'info');
    else toast(`${parEpisode.size} épisode(s) reconnu(s)${sansNumero.length ? `, ${sansNumero.length} fichier(s) sans numéro` : ''}${ecartes ? ` · ${ecartes} ancienne(s) copie(s) écartée(s)` : ''}.`, 'success');
  },

  // Les fichiers sans numéro se suivent dans la saison choisie
  renumeroter() {
    const saison = Number(document.getElementById('import-saison')?.value) || 1;
    const pris = new Set(this.fichiers.filter(f => f.saison && f.numero && !f.auto).map(f => `${f.saison}:${f.numero}`));
    let suivant = 1;
    this.fichiers.forEach(f => {
      if (f.saison && f.numero && !f.auto) return;
      while (pris.has(`${saison}:${suivant}`)) suivant++;
      Object.assign(f, { saison, numero: suivant, auto: true });
      pris.add(`${saison}:${suivant}`);
    });
    this._rendreApercu();
  },

  // ─── Import d'un manuscrit ───────────────────────────────────────────────

  async choisirManuscrit(fichiers) {
    const tries = [...fichiers].sort((a, b) => a.name.localeCompare(b.name, 'fr', { numeric: true }));
    const slot = document.getElementById('import-apercu');
    this.manuscrit = [];
    for (const [i, f] of tries.entries()) {
      if (slot) slot.innerHTML = `<p class="an-note">Lecture de ${esc(f.name)} (${i + 1} / ${tries.length})…</p>`;
      try {
        const parties = Roman.decouper(await this._lireTexte(f, true));
        const nomFichier = f.name.replace(/\.[^.]+$/, '').replace(/_/g, ' ');
        // Un fichier sans titres de chapitre est un chapitre à lui seul
        if (parties.length === 1 && parties[0].chapitres.length === 1 && parties[0].chapitres[0].avant) parties[0].chapitres[0] = { ...parties[0].chapitres[0], titre: nomFichier, avant: false };
        parties.forEach((p, j) => p.chapitres.forEach(c => this.manuscrit.push({
          fichier: f.name, livreTitre: p.titre, livreNumero: p.numero || null, partie: `${i}:${j}`, nouveauLivre: Boolean(p.titre) || (tries.length > 1 && parties.length === 1 && p.chapitres.length > 1),
          titre: c.titre, texte: c.texte, mots: Roman.compterMots(c.texte), garder: !c.avant || Roman.compterMots(c.texte) >= 150, avant: c.avant, etat: '',
          cases: Roman.bd ? (c.texte.match(/^\s*(case|vignette|panel|panneau)\s*\d+/gim) || []).length : 0,
        })));
      } catch (e) {
        this.manuscrit.push({ fichier: f.name, erreur: e.message, garder: false });
      }
    }
    this.numeroterManuscrit();
  },

  // Les chapitres se suivent ; chaque nouveau livre repart au chapitre 1
  numeroterManuscrit() {
    const premier = Number(document.getElementById('import-saison')?.value) || 1;
    let livre = premier - 1;
    let numero = 0;
    let partie = null;
    this.manuscrit.filter(c => !c.erreur).forEach(c => {
      if (c.partie !== partie) {
        // Un nouveau livre ne s'ouvre que si le précédent a reçu au moins un chapitre
        // Le numéro écrit dans le fichier (« ACTE III ») passe avant la suite automatique
        if (livre < premier || (Roman.plusieurs && c.nouveauLivre && numero > 0)) { livre = c.livreNumero || livre + 1; numero = 0; }
        partie = c.partie;
      }
      c.livre = Roman.plusieurs ? livre : 1;
      c.numero = c.garder ? ++numero : 0;
    });
    this._rendreManuscrit();
  },

  setChapitre(i, cle, valeur) {
    const c = this.manuscrit[i];
    if (cle === 'garder') { c.garder = valeur; this.numeroterManuscrit(); return; }
    c[cle] = cle === 'titre' ? valeur : Math.max(1, Number(valeur) || 1);
  },

  _rendreManuscrit() {
    const slot = document.getElementById('import-apercu');
    if (!slot) return;
    if (!this.manuscrit.length) { slot.innerHTML = ''; return; }
    const gardes = this.manuscrit.filter(c => c.garder);
    const livres = new Set(gardes.map(c => c.livre)).size;
    // « Saison » et « épisode » deviennent ici, comme partout, les mots du projet (roman.js)
    slot.innerHTML = `
      <p class="an-note">${gardes.length} épisode(s)${Roman.plusieurs ? ` dans ${livres} saison(s)` : ''} · ${gardes.reduce((a, c) => a + c.mots, 0).toLocaleString('fr-FR')} mots${Roman.bd ? ` · ${accorder(gardes.reduce((a, c) => a + (c.cases || 0), 0), 'cases')}` : ''}. Vérifie le découpage avant d'importer.</p>
      <div class="an-table"><table>
        <thead><tr><th>Garder</th>${Roman.plusieurs ? '<th>Saison</th>' : ''}<th>Épisode</th><th>Titre</th><th>Mots</th><th>Début</th><th></th></tr></thead>
        <tbody>${this.manuscrit.map((c, i) => c.erreur ? `<tr><td></td><td colspan="${Roman.plusieurs ? 6 : 5}" class="ec-orange">${esc(c.fichier)} : ${esc(c.erreur)}</td></tr>` : `<tr>
          <td><input type="checkbox" aria-label="Importer ${esc(c.titre || 'ce passage')}" ${c.garder ? 'checked' : ''} onchange="Projets.setChapitre(${i}, 'garder', this.checked)"></td>
          ${Roman.plusieurs ? `<td><input class="an-nombre" type="number" min="1" aria-label="Saison" value="${c.livre}" onchange="Projets.setChapitre(${i}, 'livre', this.value)"></td>` : ''}
          <td>${c.garder ? `<input class="an-nombre" type="number" min="1" aria-label="Numéro de l'épisode" value="${c.numero}" onchange="Projets.setChapitre(${i}, 'numero', this.value)">` : '<span class="an-note">—</span>'}</td>
          <td><input type="text" aria-label="Titre de l'épisode" value="${esc(c.titre)}" placeholder="${c.avant ? 'Avant le premier épisode' : 'Sans titre'}" onchange="Projets.setChapitre(${i}, 'titre', this.value)"></td>
          <td>${c.mots.toLocaleString('fr-FR')}</td>
          <td class="an-note vo-brut">${esc(c.texte.replace(/\s+/g, ' ').slice(0, 70))}…</td>
          <td class="an-note" id="import-etat-${i}">${esc(c.etat)}</td>
        </tr>`).join('')}</tbody>
      </table></div>
      <button type="button" class="btn btn-primary btn-sm" id="import-go" onclick="Projets.importerManuscrit()" ${gardes.length ? '' : 'disabled'}>Importer ${gardes.length} épisode(s)</button>
    `;
  },

  async importerManuscrit() {
    document.getElementById('import-go').disabled = true;
    let importes = 0;
    for (const [i, c] of this.manuscrit.entries()) {
      if (!c.garder || c.erreur) continue;
      const etat = document.getElementById(`import-etat-${i}`);
      etat.textContent = 'Import…';
      try {
        const res = await api.essai.post('ecriture_import', { saison: c.livre, numero: c.numero, titre: c.titre, texte: c.texte });
        if (res.error) throw new Error(res.error);
        c.etat = { importe: `Importé, ${accorder(res.repliques, 'répliques')}`, existe: 'Déjà un texte : ignoré', vide: 'Vide : ignoré' }[res.statut];
        if (res.statut === 'importe') importes++;
      } catch (e) {
        c.etat = `Erreur : ${e.message}`;
      }
      etat.textContent = c.etat;
    }
    window.DataStore?.invalidateForMutation('upload');
    toast(`${importes} épisode(s) importé(s)`, 'success');
    this.liste = await api.get('projets');
    await this._chargerNoms();
  },

  setFichier(i, cle, valeur) {
    this.fichiers[i][cle] = cle === 'titre' ? valeur : Math.max(1, Number(valeur) || 1);
    this.fichiers[i].auto = false;
  },

  _rendreApercu() {
    const slot = document.getElementById('import-apercu');
    if (!slot) return;
    if (!this.fichiers.length) { slot.innerHTML = ''; return; }
    slot.innerHTML = `
      <div class="an-table"><table>
        <thead><tr><th>Fichier</th><th>Saison</th><th>Épisode</th><th>Titre</th><th></th></tr></thead>
        <tbody>${this.fichiers.map((f, i) => `<tr>
          <td>${esc(f.nom)}</td>
          <td><input class="an-nombre" type="number" min="1" aria-label="Saison de ${esc(f.nom)}" value="${f.saison}" onchange="Projets.setFichier(${i}, 'saison', this.value)"></td>
          <td><input class="an-nombre" type="number" min="1" aria-label="Épisode de ${esc(f.nom)}" value="${f.numero}" onchange="Projets.setFichier(${i}, 'numero', this.value)"></td>
          <td><input type="text" aria-label="Titre de ${esc(f.nom)}" value="${esc(f.titre)}" onchange="Projets.setFichier(${i}, 'titre', this.value)"></td>
          <td class="an-note" id="import-etat-${i}">${esc(f.etat)}</td>
        </tr>`).join('')}</tbody>
      </table></div>
      <button type="button" class="btn btn-primary btn-sm" id="import-go" onclick="Projets.importer()">Importer ${this.fichiers.length} script(s)</button>
    `;
  },

  async importer() {
    document.getElementById('import-go').disabled = true;
    let importes = 0;
    for (let i = 0; i < this.fichiers.length; i++) {
      const f = this.fichiers[i];
      const etat = document.getElementById(`import-etat-${i}`);
      etat.textContent = 'Lecture…';
      try {
        const res = await api.essai.post('ecriture_import', { saison: f.saison, numero: f.numero, titre: f.titre, texte: await this._lireTexte(f.fichier) });
        if (res.error) throw new Error(res.error);
        f.etat = { importe: `Importé, ${accorder(res.repliques, 'répliques')}`, existe: 'Déjà un script : ignoré', vide: 'Fichier vide : ignoré' }[res.statut];
        if (res.statut === 'importe') importes++;
      } catch (e) {
        f.etat = `Erreur : ${e.message}`;
      }
      etat.textContent = f.etat;
    }
    window.DataStore?.invalidateForMutation('upload');
    toast(`${importes} script(s) importé(s)`, 'success');
    this.liste = await api.get('projets');
    await this._chargerNoms();
    await this.proposerRoles('import-roles');
  },

  // ─── Les rôles des fichiers Montage : leurs notes vont dans les fiches personnages ───

  rolesTrouves: new Map(),

  async proposerRoles(slotId) {
    const slot = document.getElementById(slotId);
    const roles = [...this.rolesTrouves.values()];
    if (!slot || !roles.length) { if (slot) slot.innerHTML = ''; return; }
    const res = await api.essai.post('roles_fiches', { roles });
    if (res.error) { toast(res.error, 'error'); return; }
    this.rolesApercu = res.roles.map(r => ({ ...r, garder: !r.deja && (Boolean(r.notes) || !r.personnage_id), creer: false }));
    this._rolesSlot = slotId;
    this._rendreRoles();
  },

  _rendreRoles() {
    const slot = document.getElementById(this._rolesSlot);
    if (!slot || !this.rolesApercu) return;
    const l = this.rolesApercu;
    const utiles = l.filter(r => !r.deja && (r.notes || !r.personnage_id));
    if (!utiles.length) { slot.innerHTML = '<p class="an-note">Les notes des rôles de ces fichiers Montage sont déjà dans les fiches.</p>'; return; }
    slot.innerHTML = `<section class="an-carte">
      <h3 class="an-label">Les rôles trouvés dans les fichiers Montage</h3>
      <p class="an-note">Montage gardait des notes sur chaque rôle. Coche celles à ajouter : elles vont à la fin des caractéristiques de la fiche, sous « Notes de Montage ». Rien n'est effacé. Un rôle sans fiche n'en crée une que si tu le demandes.</p>
      <ul class="ec-liste">${l.map((r, i) => (r.deja || (!r.notes && r.personnage_id)) ? '' : `<li><span><label class="interface-case"><input type="checkbox" ${r.garder ? 'checked' : ''} onchange="Projets.rolesApercu[${i}].garder = this.checked"> <strong>${esc(r.nom)}</strong></label>
        → ${r.personnage_id ? `fiche de ${esc(r.personnage)}` : `<label class="interface-case"><input type="checkbox" ${r.creer ? 'checked' : ''} onchange="Projets.rolesApercu[${i}].creer = this.checked"> créer une fiche</label>`}</span>
        ${r.notes ? `<span class="an-note">${esc(r.notes.length > 160 ? `${r.notes.slice(0, 160)}…` : r.notes)}</span>` : '<span class="an-note">sans note</span>'}</li>`).join('')}</ul>
      <button type="button" class="btn btn-primary btn-sm" onclick="Projets.appliquerRoles()">Ajouter aux fiches</button>
    </section>`;
  },

  async appliquerRoles() {
    const res = await api.essai.post('roles_fiches', { roles: this.rolesApercu, appliquer: true });
    if (res.error) { toast(res.error, 'error'); return; }
    window.DataStore?.invalidateForMutation('personnages');
    toast(`${res.completees} fiche(s) complétée(s), ${res.creees} créée(s).`, 'success');
    this.rolesTrouves = new Map();
    this.rolesApercu = null;
    const slot = document.getElementById(this._rolesSlot);
    if (slot) slot.innerHTML = '';
  },

  // ─── Personnages trouvés dans les scripts ────────────────────────────────

  async _chargerNoms() {
    const noms = await api.get('noms');
    this.nomsImport = noms.non_reconnus.filter(n => !['INCONNU', 'NARRATEUR'].includes(n.nom)).slice(0, 40).map((n, i) => ({ nom: n.nom, repliques: n.nb_repliques, episodes: n.nb_episodes, garder: n.nb_repliques >= 3, principal: i < 4 }));
    this._rendreNoms();
  },

  _rendreNoms() {
    const slot = document.getElementById('import-noms');
    if (!slot) return;
    if (!this.nomsImport.length) { slot.innerHTML = ''; return; }
    slot.innerHTML = `
      <p class="an-label">Personnages trouvés dans les scripts</p>
      ${Roman.actif ? '<p class="an-note">Le genre aide à savoir qui parle après « dit-il » ou « demanda-t-elle ».</p>' : ''}
      <div class="an-table"><table>
        <thead><tr><th>Créer</th><th>Nom</th><th>Répliques</th><th>Épisodes</th><th>Principal</th><th>Genre</th></tr></thead>
        <tbody>${this.nomsImport.map((n, i) => `<tr>
          <td><input type="checkbox" aria-label="Créer ${esc(n.nom)}" ${n.garder ? 'checked' : ''} onchange="Projets.nomsImport[${i}].garder = this.checked"></td>
          <td>${esc(n.nom)}</td><td>${n.repliques}</td><td>${n.episodes}</td>
          <td><input type="checkbox" aria-label="${esc(n.nom)} est principal" ${n.principal ? 'checked' : ''} onchange="Projets.nomsImport[${i}].principal = this.checked"></td>
          <td><select aria-label="Genre de ${esc(n.nom)}" onchange="Projets.nomsImport[${i}].sexe = this.value"><option value="">—</option><option value="F" ${n.sexe === 'F' ? 'selected' : ''}>Femme</option><option value="M" ${n.sexe === 'M' ? 'selected' : ''}>Homme</option></select></td>
        </tr>`).join('')}</tbody>
      </table></div>
      <div class="an-ligne">
        <button type="button" class="btn btn-primary btn-sm" id="import-persos" onclick="Projets.creerPersonnages()">Créer les personnages cochés</button>
        <span class="an-note" id="import-persos-etat"></span>
      </div>
    `;
  },

  // « PAUL MARTIN » donne Paul Martin ; « LE LIVREUR » reste un seul nom
  _decouperNom(brut) {
    const propre = s => s.toLowerCase().replace(/(^|[\s'-])(\p{L})/gu, (m, a, b) => a + b.toUpperCase());
    const mots = brut.trim().split(/\s+/);
    if (mots.length < 2 || /^(LE|LA|LES|L'.*|UN|UNE|DES|MONSIEUR|MADAME|M\.|MME)$/.test(mots[0])) {
      const nom = propre(brut.trim());
      return { prenom: nom.charAt(0).toUpperCase() + nom.slice(1), nom: '' };
    }
    return { prenom: propre(mots[0]), nom: propre(mots.slice(1).join(' ')) };
  },

  async creerPersonnages() {
    const choisis = this.nomsImport.filter(n => n.garder);
    if (!choisis.length) return;
    document.getElementById('import-persos').disabled = true;
    const etat = document.getElementById('import-persos-etat');
    const couleurs = ['#67cbac', '#4d9fff', '#ffb454', '#f08fb0', '#c9b8ff', '#9be38f', '#ff9f9f', '#7fe0d4'];
    for (const [i, n] of choisis.entries()) {
      await api.post('personnages', { ...this._decouperNom(n.nom), sexe: n.sexe || null, est_principal: n.principal ? 2 : 0, couleur_identite: couleurs[i % couleurs.length] });
    }
    const avecScript = (await api.get('episodes&include_text=1')).filter(e => String(e.texte_episode || '').trim());
    for (const [i, e] of avecScript.entries()) {
      etat.textContent = `Relecture des scripts : ${i + 1} / ${avecScript.length}`;
      await api.post('reanalyse', { episode_id: e.id });
    }
    window.DataStore?.invalidateForMutation('reanalyse');
    window.DataStore?.invalidateForMutation('personnages');
    toast(`${choisis.length} personnage(s) créé(s)`, 'success');
    this.fichiers = [];
    await this._chargerNoms();
    await this.rendrePanel();
  },

  _copierNavigateur(depuis, vers) {
    const cle = (nom, slug) => (slug ? `${nom}@${slug}` : nom);
    try {
      PROJETS_CLES_NAVIGATEUR.forEach(nom => {
        const valeur = localStorage.getItem(cle(nom, depuis));
        if (valeur !== null) localStorage.setItem(cle(nom, vers), valeur);
      });
    } catch (e) {}
  },

  async _rafraichir() {
    this.liste = await api.get('projets');
    this.modelesPerso = await api.get('projets/modeles').catch(() => []);
    if (!Array.isArray(this.modelesPerso)) this.modelesPerso = [];
    await this.rendrePanel();
  },

  async creer() {
    const nom = document.getElementById('projet-nom').value.trim();
    if (!nom) { toast('Donne un nom au projet', 'error'); return; }
    const depart = document.getElementById('projet-depart').value;
    const source = depart === '__defaut' ? null : depart;
    const type = document.querySelector('input[name="projet-type"]:checked')?.value || 'serie';
    const livres = document.querySelector(`input[name="${type === 'bd' ? 'projet-albums' : 'projet-livres'}"]:checked`)?.value || 'un';
    const forme = document.querySelector('input[name="projet-forme"]:checked')?.value || '';
    const format = document.getElementById('projet-format')?.value || 'fb';
    const storyboard = document.getElementById('projet-storyboard')?.checked || false;
    const modele = document.querySelector('input[name="projet-modele"]:checked')?.value || '';
    const res = await api.essai.post('projets/creer', { nom, source, type, livres, forme, format, storyboard, modele });
    if (res.error) { toast(res.error, 'error'); return; }
    if (source !== null) this._copierNavigateur(source, res.slug);
    document.getElementById('projet-nom').value = '';
    if (confirm(`« ${nom} » est créé. L'ouvrir maintenant ?`)) { this.changer(res.slug); return; }
    await this._rafraichir();
  },

  // Le formulaire part du type du projet ouvert, avec ses options
  _typeParDefaut() {
    const p = this.actuel();
    if (!p) return;
    const cocher = (nom, valeur) => { const el = document.querySelector(`input[name="${nom}"][value="${valeur}"]`); if (el) el.checked = true; };
    cocher('projet-type', p.type);
    if (p.type === 'roman') cocher('projet-livres', p.livres);
    if (p.type === 'bd') { cocher('projet-albums', p.livres); const f = document.getElementById('projet-format'); if (f) f.value = p.format; }
    this.choisirType();
    if (FORMES_TYPE[p.type]) cocher('projet-forme', p.forme);
    const sb = document.getElementById('projet-storyboard');
    if (sb) sb.checked = Boolean(p.storyboard);
    this.choisirType();
  },

  choisirType() {
    const type = document.querySelector('input[name="projet-type"]:checked')?.value || 'serie';
    document.getElementById('projet-livres').hidden = type !== 'roman';
    // Les formes du type choisi : durée d'un film, découpage d'une pièce, support d'une pub, genre d'un jeu
    const formes = FORMES_TYPE[type];
    const bloc = document.getElementById('projet-forme');
    bloc.hidden = !formes;
    if (formes && bloc.dataset.type !== type) {
      bloc.dataset.type = type;
      bloc.innerHTML = formes.map(([v, l, d], i) => `<label class="projets-type"><input type="radio" name="projet-forme" value="${v}" ${i ? '' : 'checked'}><strong>${l}</strong><small>${d}</small></label>`).join('');
    }
    document.getElementById('projet-bd').hidden = type !== 'bd';
    // Un modèle prépare la structure (saisons, épisodes, actes, chapitres) avec des repères ; il n'écrit rien de l'histoire
    const modeles = document.getElementById('projet-modele');
    if (modeles && modeles.dataset.type !== type) {
      modeles.dataset.type = type;
      const perso = (this.modelesPerso || []).filter(m => m.type === type).map(m => [`perso:${m.id}`, m.nom, `Ton modèle · ${m.episodes} ${m.episodes > 1 ? 'parties' : 'partie'}, sans les textes`, m.id]);
      modeles.innerHTML = [['', 'Projet vide', 'Tu crées tout toi-même'], ...(MODELES_TYPE[type] || []), ...perso]
        .map(([v, l, d, id], i) => `<label class="projets-type"><input type="radio" name="projet-modele" value="${esc(v)}" ${i ? '' : 'checked'}><strong>${esc(l)}</strong><small>${esc(d)}${id ? ` · <button type="button" class="ec-lien" onclick="event.preventDefault(); Projets.retirerModele('${esc(id)}')">retirer</button>` : ''}</small></label>`).join('');
    }
    document.getElementById('projet-storyboard-aide').textContent = {
      serie: 'Chaque scène se découpe en plans dessinés, avec valeur, mouvement et durée.',
      roman: 'Dessine les scènes clés comme au cinéma : utile pour un pitch ou une adaptation.',
      film: 'Chaque séquence se découpe en plans dessinés, avec valeur, mouvement, objectif et durée.',
      bd: 'Chaque planche se découpe en cases sur un gabarit, avec le cadrage et le crayonné de chaque case.',
      theatre: 'Dessine la mise en scène : la place des comédiens et les tableaux clés de chaque scène.',
      pub: 'Chaque plan du spot a son dessin, sa valeur et sa durée : le storyboard qu\'on montre au client.',
      jeu: 'Dessine chaque lieu et les moments clés des dialogues, comme des écrans du jeu.',
    }[type] + ' Tu peux l\'ajouter plus tard.';
  },

  // L'API d'un autre projet que celui ouvert
  _api(slug, chemin, corps) {
    const url = `api/index.php?${slug ? `projet=${encodeURIComponent(slug)}&` : ''}path=${chemin}`;
    return fetch(url, corps ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(corps) } : {}).then(r => r.json());
  },

  // Un nouveau projet Scénario, avec les personnages du roman, et le roman réécrit en séquences
  async adapter(slug) {
    const p = this.liste.find(x => x.slug === slug);
    if (!confirm(`Créer un projet Scénario à partir de « ${p.nom} » ? Le roman ne change pas : chaque scène devient une séquence, la narration des didascalies à resserrer, les dialogues des répliques.`)) return;
    const source = await this._api(slug, 'ecriture_adapter');
    if (source.error) { toast(source.error, 'error'); return; }
    const res = await api.essai.post('projets/creer', { nom: `${p.nom} (scénario)`, source: slug, type: 'film', forme: 'long', storyboard: p.storyboard });
    if (res.error) { toast(res.error, 'error'); return; }
    this._copierNavigateur(slug, res.slug);
    // Les fiches d'abord : l'import reconnaît alors les personnages
    const persos = await this._api(slug, 'personnages');
    for (const x of persos || []) {
      await this._api(res.slug, 'personnages', { prenom: x.prenom, nom: x.nom, nom_affichage: x.nom_affichage, sexe: x.sexe, est_principal: x.est_principal, couleur_identite: x.couleur_identite, description: x.description });
    }
    const film = await this._api(res.slug, 'ecriture_film_import', { texte: source.texte, actes: 3 });
    if (film.error) { toast(film.error, 'error'); return; }
    toast(`${source.chapitres} chapitre(s) → ${film.sequences} séquence(s), ${accorder(this._pages(film.pages), 'pages')}`, 'success');
    if (confirm(`« ${p.nom} (scénario) » est créé : ${accorder(film.sequences, 'séquences')}, environ ${accorder(Math.round(film.pages), 'pages')}. L'ouvrir maintenant ?`)) { this.changer(res.slug); return; }
    await this._rafraichir();
  },

  async basculerStoryboard(slug) {
    const p = this.liste.find(x => x.slug === slug);
    if (p.storyboard && !confirm(`Retirer le storyboard de « ${p.nom} » ? Les plans déjà faits sont gardés et reviennent si tu le remets.`)) return;
    const res = await api.essai.post('projets/storyboard', { slug, storyboard: !p.storyboard });
    if (res.error) { toast(res.error, 'error'); return; }
    if (slug === PROJET) { if (await peutPartir()) location.reload(); return; }
    await this._rafraichir();
  },

  // ─── Import d'un scénario de film ────────────────────────────────────────

  async choisirScenario(fichiers) {
    const f = fichiers[0];
    const slot = document.getElementById('import-apercu');
    if (!f || !slot) return;
    slot.innerHTML = `<p class="an-note">Lecture de ${esc(f.name)}…</p>`;
    try {
      this.scenario = { nom: f.name, texte: await this._lireTexte(f) };
      await this.apercuScenario();
    } catch (e) {
      slot.innerHTML = `<p class="an-note ec-orange">${esc(f.name)} : ${esc(e.message)}</p>`;
    }
  },

  async apercuScenario() {
    const slot = document.getElementById('import-apercu');
    if (!slot || !this.scenario) return;
    const actes = Number(document.getElementById('import-actes').value) || 3;
    const res = await api.essai.post('ecriture_film_import', { texte: this.scenario.texte, actes, apercu: true });
    if (res.error) { slot.innerHTML = `<p class="an-note ec-orange">${esc(res.error)}</p>`; return; }
    const minutes = Math.round(res.pages);
    slot.innerHTML = `
      <p class="an-note">${esc(this.scenario.nom)} : ${res.sequences} séquence(s) · ${this._pages(res.pages)} p. · environ ${Math.floor(minutes / 60) ? `${Math.floor(minutes / 60)} h ` : ''}${String(minutes % 60).padStart(Math.floor(minutes / 60) ? 2 : 1, '0')} min.${res.sequences ? '' : ' Aucune ligne INT. ou EXT. : le scénario sera un seul bloc.'}</p>
      <div class="an-table"><table>
        <thead><tr><th>Acte</th><th>Séquences</th><th>Pages</th><th>Part du film</th><th></th></tr></thead>
        <tbody>${res.actes.map((a, i) => `<tr><td>Acte ${i + 1}</td><td>${a.sequences}</td><td>${this._pages(a.pages)}</td><td>${Math.round(100 * a.pages / (res.pages || 1))} %</td><td class="an-note" id="import-etat-${i}"></td></tr>`).join('')}</tbody>
      </table></div>
      <button type="button" class="btn btn-primary btn-sm" id="import-go" onclick="Projets.importerScenario()">Importer le scénario en ${res.actes.length} acte(s)</button>
    `;
  },

  _pages(p) {
    const e = Math.floor(p), h = Math.round((p - e) * 8);
    return `${e || (h ? '' : '0')}${h ? `${e ? ' ' : ''}${h}/8` : ''}`;
  },

  async importerScenario() {
    const bouton = document.getElementById('import-go');
    bouton.disabled = true;
    const res = await api.essai.post('ecriture_film_import', { texte: this.scenario.texte, actes: Number(document.getElementById('import-actes').value) || 3 });
    // Refusé ou coupé : on peut réessayer
    if (res.error) { bouton.disabled = false; toast(res.error, 'error'); return; }
    res.actes.forEach((r, i) => {
      const etat = document.getElementById(`import-etat-${i}`);
      if (etat) etat.textContent = { importe: `Importé, ${accorder(r.repliques, 'répliques')}`, existe: 'Déjà un texte : ignoré', vide: 'Vide : ignoré' }[r.statut] || '';
    });
    window.DataStore?.invalidateForMutation('upload');
    toast(`${res.actes.filter(r => r.statut === 'importe').length} acte(s) importé(s)`, 'success');
    this.liste = await api.get('projets');
    await this._chargerNoms();
  },

  async changerLivres(slug) {
    const p = this.liste.find(x => x.slug === slug);
    const livres = p.livres === 'plusieurs' ? 'un' : 'plusieurs';
    const res = await api.essai.post('projets/livres', { slug, livres });
    if (res.error) { toast(res.error, 'error'); return; }
    if (slug === PROJET) { if (await peutPartir()) location.reload(); return; }
    await this._rafraichir();
  },

  async renommer(slug) {
    const p = this.liste.find(x => x.slug === slug);
    const nom = prompt('Nouveau nom du projet', p.nom)?.trim();
    if (!nom || nom === p.nom) return;
    const res = await api.essai.post('projets/renommer', { slug, nom });
    if (res.error) { toast(res.error, 'error'); return; }
    if (slug === PROJET) { if (await peutPartir()) location.reload(); return; }
    await this._rafraichir();
  },

  // Un modèle personnel : la structure (saisons, épisodes, titres, repères) et les réglages, sans aucun texte
  async enregistrerModele(slug) {
    const p = this.liste.find(x => x.slug === slug);
    const nom = prompt('Nom du modèle', `Modèle ${p.nom}`)?.trim();
    if (!nom) return;
    const res = await api.essai.post('projets/modele', { slug, nom });
    if (res.error) { toast(res.error, 'error'); return; }
    toast(`Modèle « ${res.nom} » enregistré : ${res.episodes} partie(s), sans les textes. Il est proposé en créant un projet.`, 'success');
    await this._rafraichir();
  },

  async retirerModele(id) {
    if (!confirm('Retirer ce modèle ? Les projets créés avec lui ne changent pas.')) return;
    const res = await api.essai.post('projets/retirer_modele', { id });
    if (res.error) { toast(res.error, 'error'); return; }
    await this._rafraichir();
  },

  // Un roman découpé en épisodes de longueur voisine, coupés de préférence sur une fin de chapitre qui donne envie
  // de continuer. L'app ne réécrit rien : elle propose seulement où couper.
  async decouper(slug, nombre) {
    const p = this.liste.find(x => x.slug === slug);
    const d = this._decoupe?.slug === slug ? this._decoupe.d : await this._api(slug, 'roman_sens');
    this._decoupe = { slug, d };
    const ch = d?.chapitres || [];
    if (ch.length < 2) { toast('Il faut au moins deux chapitres.', 'info'); return; }
    const total = ch.reduce((t, c) => t + c.mots, 0);
    const n = Math.max(2, Math.min(ch.length, Number(nombre) || Math.min(ch.length, Math.max(2, Math.round(total / 9000)))));
    const accroche = c => /[?…]\s*[»"]?$|\.\.\.\s*[»"]?$/.test(c.fin) ? 2 : /!\s*[»"]?$/.test(c.fin) ? 1 : 0;
    const episodes = [];
    let debut = 0;
    for (let k = 1; k <= n; k++) {
      if (k === n) { episodes.push(ch.slice(debut)); break; }
      const reste = ch.slice(debut).reduce((t, c) => t + c.mots, 0);
      const cible = reste / (n - k + 1);
      let cumul = 0, meilleur = null;
      for (let i = debut; i < ch.length - (n - k); i++) {
        cumul += ch[i].mots;
        const ecart = Math.abs(cumul - cible) / cible;
        if (ecart > 0.35 && cumul > cible) break;
        const score = ecart - accroche(ch[i]) * 0.12;
        if (ecart <= 0.35 && (!meilleur || score < meilleur.score)) meilleur = { i, score };
      }
      const fin = meilleur ? meilleur.i : Math.min(ch.length - (n - k) - 1, debut);
      episodes.push(ch.slice(debut, fin + 1));
      debut = fin + 1;
    }
    const minutes = mots => Math.round(mots / 150);
    // Le roman reste un roman : ici, « épisode » veut bien dire épisode, et « S1E03 » en est le troisième chapitre
    const code = c => String(c).replace(/^S(\d+)E(\d+)$/, (m, s, e) => `${p?.livres === 'plusieurs' ? `L${Number(s)} · ` : ''}Ch${e}`);
    modal.open(`<div class="vo-brut"><div class="modal-title">Découper « ${esc(p?.nom || '')} » en épisodes</div>
      <p class="an-note">Des épisodes de longueur voisine, coupés de préférence sur une fin de chapitre qui pose une question ou reste en suspens (★). Rien n'est réécrit ni créé : c'est une proposition, pour préparer une adaptation.</p>
      <div class="an-ligne"><label class="an-label" for="dec-n">Nombre d'épisodes</label><input id="dec-n" class="an-nombre" type="number" min="2" max="${ch.length}" value="${n}" onchange="Projets.decouper('${esc(slug)}', this.value)">
        <span class="an-note">${accorder(total.toLocaleString('fr-FR'), 'mots')} · environ ${minutes(total / n)} min de lecture à voix haute par épisode</span></div>
      <ol class="decoupe-liste">${episodes.map(l => { const mots = l.reduce((t, c) => t + c.mots, 0); const der = l[l.length - 1]; return `<li><strong>${esc(code(l[0].code))}${l.length > 1 ? ` → ${esc(code(der.code))}` : ''}</strong> <span class="an-note">${l.length} chapitre(s) · ${accorder(mots.toLocaleString('fr-FR'), 'mots')}</span><br><span class="an-note vo-brut">${accroche(der) ? '★ ' : ''}finit sur « ${esc(der.fin.slice(-110))} »</span></li>`; }).join('')}</ol></div>`);
  },

  async dupliquer(slug) {
    const p = this.liste.find(x => x.slug === slug);
    if (!confirm(`Créer une copie complète de « ${p.nom} », avec tout son contenu ?`)) return;
    const res = await api.essai.post('projets/dupliquer', { slug });
    if (res.error) { toast(res.error, 'error'); return; }
    this._copierNavigateur(slug, res.slug);
    toast('Copie créée', 'success');
    await this._rafraichir();
  },

  async retirer(slug) {
    const p = this.liste.find(x => x.slug === slug);
    if (!confirm(`Retirer « ${p.nom} » ? Il disparaît de la liste, mais son dossier reste dans data/corbeille.`)) return;
    const res = await api.essai.post('projets/retirer', { slug });
    if (res.error) { toast(res.error, 'error'); return; }
    toast('Projet retiré', 'success');
    await this._rafraichir();
  },
};
