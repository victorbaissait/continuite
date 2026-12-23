// assets/js/diff.js
// Comparateur de versions d'épisodes — style diffchecker.com

const Diff = {

  init() {
    this.render();
  },

  render() {
    const tab = document.getElementById('diff-vue');
    tab.innerHTML = `
      <div class="section-header">
        <div class="section-title">⊶ Comparateur de versions</div>
        <div class="section-actions">
          <button class="btn btn-ghost btn-sm" onclick="Diff.clearAll()" title="Tout effacer">✕ Effacer</button>
        </div>
      </div>

      <div class="diff-workspace">
        <!-- Panneaux d'upload / saisie -->
        <div class="diff-inputs">
          <div class="diff-panel diff-panel-left">
            <div class="diff-panel-header">
              <span class="diff-version-badge diff-badge-old">VERSION A</span>
              <span class="diff-panel-label" id="label-a">Version originale</span>
              <div class="diff-panel-actions">
                <label class="btn btn-ghost btn-sm diff-upload-btn" title="Importer un fichier texte">
                  ↑ Fichier
                  <input type="file" accept=".txt,.fountain,.fdx,.md,.rtf,.pdf" onchange="Diff.loadFile(event,'a')" hidden>
                </label>
                <button class="btn btn-ghost btn-sm" onclick="Diff.clearPanel('a')">✕</button>
              </div>
            </div>
            <textarea
              id="diff-input-a"
              class="diff-textarea"
              placeholder="Colle ici la version A de ton script…&#10;&#10;Ou importe un fichier .txt / .fountain / .pdf"
              spellcheck="false"
              oninput="Diff.onInput()"
            ></textarea>
            <div class="diff-panel-footer">
              <span id="stats-a" class="diff-stats">—</span>
            </div>
          </div>

          <div class="diff-divider">
            <button class="btn btn-primary diff-compare-btn" onclick="Diff.compare()" id="compare-btn">
              <span class="diff-compare-icon">⇌</span>
              Comparer
            </button>
            <button class="btn btn-ghost btn-sm diff-swap-btn" onclick="Diff.swap()" title="Inverser A et B">⇅</button>
          </div>

          <div class="diff-panel diff-panel-right">
            <div class="diff-panel-header">
              <span class="diff-version-badge diff-badge-new">VERSION B</span>
              <span class="diff-panel-label" id="label-b">Nouvelle version</span>
              <div class="diff-panel-actions">
                <label class="btn btn-ghost btn-sm diff-upload-btn" title="Importer un fichier texte">
                  ↑ Fichier
                  <input type="file" accept=".txt,.fountain,.fdx,.md,.rtf,.pdf" onchange="Diff.loadFile(event,'b')" hidden>
                </label>
                <button class="btn btn-ghost btn-sm" onclick="Diff.clearPanel('b')">✕</button>
              </div>
            </div>
            <textarea
              id="diff-input-b"
              class="diff-textarea"
              placeholder="Colle ici la version B de ton script…&#10;&#10;Ou importe un fichier .txt / .fountain / .pdf"
              spellcheck="false"
              oninput="Diff.onInput()"
            ></textarea>
            <div class="diff-panel-footer">
              <span id="stats-b" class="diff-stats">—</span>
            </div>
          </div>
        </div>

        <!-- Barre de contrôles résultat -->
        <div class="diff-controls" id="diff-controls" style="display:none">
          <div class="diff-controls-left">
            <span class="diff-summary" id="diff-summary"></span>
          </div>
          <div class="diff-controls-right">
            <label class="diff-toggle-label">
              <input type="checkbox" id="diff-inline-toggle" onchange="Diff.toggleMode()" checked>
              <span class="diff-toggle-track"><span class="diff-toggle-thumb"></span></span>
              Vue côte à côte
            </label>
            <label class="diff-toggle-label">
              <input type="checkbox" id="diff-context-toggle" onchange="Diff.rerender()" checked>
              <span class="diff-toggle-track"><span class="diff-toggle-thumb"></span></span>
              Contexte
            </label>
            <button class="btn btn-ghost btn-sm" onclick="Diff.copyResult()" title="Copier le diff en texte">⎘ Copier</button>
          </div>
        </div>

        <!-- Résultat diff -->
        <div id="diff-result" class="diff-result"></div>
      </div>
    `;

    this._updateStats('a');
    this._updateStats('b');
  },

  // ── Chargement fichier ───────────────────────────────────────────────────
  loadFile(event, side) {
    const file = event.target.files[0];
    if (!file) return;
    const label = document.getElementById(`label-${side}`);
    // Comme à l'import : PDF, Final Draft, RTF, Word… donnent leur texte, et un vieux .txt garde ses accents
    const avant = label.textContent;
    label.textContent = `Lecture de ${file.name}…`;
    Projets._lireTexte(file).then(texte => {
      document.getElementById(`diff-input-${side}`).value = texte;
      label.textContent = file.name;
      this._updateStats(side);
      this.onInput();
    }).catch(e => { label.textContent = avant; toast(e.message || 'Impossible de lire ce fichier.', 'error'); });
    event.target.value = '';
  },

  onInput() {
    this._updateStats('a');
    this._updateStats('b');
    // Si un résultat est déjà affiché, on le remet à zéro
    if (document.getElementById('diff-result').innerHTML) {
      document.getElementById('diff-result').innerHTML = '';
      document.getElementById('diff-controls').style.display = 'none';
    }
  },

  _updateStats(side) {
    const ta = document.getElementById(`diff-input-${side}`);
    const el = document.getElementById(`stats-${side}`);
    if (!ta || !el) return;
    const text = ta.value;
    if (!text.trim()) { el.textContent = '—'; return; }
    const lines = text.split('\n').length;
    const words = text.trim().split(/\s+/).length;
    const chars = text.length;
    el.textContent = `${accorder(lines, 'lignes')} · ${accorder(words, 'mots')} · ${chars} car.`;
  },

  clearPanel(side) {
    document.getElementById(`diff-input-${side}`).value = '';
    document.getElementById(`label-${side}`).textContent = side === 'a' ? 'Version originale' : 'Nouvelle version';
    this._updateStats(side);
    this.onInput();
  },

  clearAll() {
    this.clearPanel('a');
    this.clearPanel('b');
    document.getElementById('diff-result').innerHTML = '';
    document.getElementById('diff-controls').style.display = 'none';
  },

  swap() {
    const ta = document.getElementById('diff-input-a');
    const tb = document.getElementById('diff-input-b');
    const la = document.getElementById('label-a');
    const lb = document.getElementById('label-b');
    [ta.value, tb.value] = [tb.value, ta.value];
    [la.textContent, lb.textContent] = [lb.textContent, la.textContent];
    this._updateStats('a');
    this._updateStats('b');
    this.onInput();
  },

  toggleMode() {
    this.rerender();
  },

  // ── Différences ligne à ligne (api.js : comparerSuites) ──────────────────
  _computeDiff(linesA, linesB) {
    const type = { '=': 'eq', '-': 'del', '+': 'ins' };
    return comparerSuites(linesA, linesB).map(o => ({ type: type[o.s], lineA: o.i === undefined ? null : o.i + 1, lineB: o.j === undefined ? null : o.j + 1, text: o.t }));
  },

  // Diff inline mot-à-mot pour les lignes modifiées adjacentes
  _inlineWordDiff(textA, textB) {
    const wordsA = textA.split(/(\s+)/);
    const wordsB = textB.split(/(\s+)/);
    const ops = this._computeDiff(wordsA, wordsB);
    let htmlA = '', htmlB = '';
    for (const op of ops) {
      const esc = t => t.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
      if (op.type === 'eq') { htmlA += esc(op.text); htmlB += esc(op.text); }
      else if (op.type === 'del') htmlA += `<mark class="diff-word-del">${esc(op.text)}</mark>`;
      else htmlB += `<mark class="diff-word-ins">${esc(op.text)}</mark>`;
    }
    return {htmlA, htmlB};
  },

  _lastResult: null,

  compare() {
    const textA = document.getElementById('diff-input-a').value;
    const textB = document.getElementById('diff-input-b').value;
    if (!textA.trim() && !textB.trim()) {
      if (typeof toast !== 'undefined') toast('Les deux zones sont vides', 'error');
      return;
    }
    const linesA = textA.split('\n');
    const linesB = textB.split('\n');
    const ops = this._computeDiff(linesA, linesB);
    this._lastResult = {ops, linesA, linesB};
    this.rerender();
  },

  rerender() {
    if (!this._lastResult) return;
    const {ops, linesA, linesB} = this._lastResult;
    const sideBySide = document.getElementById('diff-inline-toggle').checked;
    const showContext = document.getElementById('diff-context-toggle').checked;
    const CONTEXT = 3;

    const added = ops.filter(o => o.type === 'ins').length;
    const removed = ops.filter(o => o.type === 'del').length;
    const equal = ops.filter(o => o.type === 'eq').length;

    // Résumé
    document.getElementById('diff-summary').innerHTML =
      `<span class="diff-badge-stat diff-stat-eq">${equal} identiques</span>` +
      `<span class="diff-badge-stat diff-stat-del">−${removed} supprimées</span>` +
      `<span class="diff-badge-stat diff-stat-ins">+${added} ajoutées</span>`;
    document.getElementById('diff-controls').style.display = 'flex';

    if (sideBySide) {
      this._renderSideBySide(ops, linesA, linesB, showContext, CONTEXT);
    } else {
      this._renderUnified(ops, showContext, CONTEXT);
    }
  },

  _renderSideBySide(ops, linesA, linesB, showContext, CONTEXT) {
    // Apparier les suppressions/ajouts consécutifs pour l'inline word diff
    const paired = this._pairOps(ops);

    // Déterminer les indices "intéressants"
    let html = `<table class="diff-table diff-side-by-side">
      <colgroup><col class="diff-col-num"><col class="diff-col-content"><col class="diff-col-num"><col class="diff-col-content"></colgroup>
      <thead><tr>
        <th colspan="2" class="diff-th diff-th-a">VERSION A</th>
        <th colspan="2" class="diff-th diff-th-b">VERSION B</th>
      </tr></thead><tbody>`;

    const relevant = new Set();
    paired.forEach((op, idx) => {
      if (op.type !== 'eq') {
        for (let k = Math.max(0, idx-CONTEXT); k <= Math.min(paired.length-1, idx+CONTEXT); k++) relevant.add(k);
      }
    });

    let skip = false;
    for (let idx = 0; idx < paired.length; idx++) {
      if (showContext && !relevant.has(idx)) {
        if (!skip) {
          html += `<tr class="diff-skip-row"><td colspan="4"><span class="diff-skip-label">· · ·</span></td></tr>`;
          skip = true;
        }
        continue;
      }
      skip = false;
      const op = paired[idx];
      const esc = t => String(t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');

      if (op.type === 'eq') {
        html += `<tr class="diff-row-eq">
          <td class="diff-num">${op.lineA}</td><td class="diff-cell diff-cell-eq">${esc(op.text)}</td>
          <td class="diff-num">${op.lineB}</td><td class="diff-cell diff-cell-eq">${esc(op.text)}</td>
        </tr>`;
      } else if (op.type === 'del') {
        html += `<tr class="diff-row-del">
          <td class="diff-num">${op.lineA}</td><td class="diff-cell diff-cell-del">${esc(op.text)}</td>
          <td class="diff-num diff-num-empty"></td><td class="diff-cell diff-cell-empty"></td>
        </tr>`;
      } else if (op.type === 'ins') {
        html += `<tr class="diff-row-ins">
          <td class="diff-num diff-num-empty"></td><td class="diff-cell diff-cell-empty"></td>
          <td class="diff-num">${op.lineB}</td><td class="diff-cell diff-cell-ins">${esc(op.text)}</td>
        </tr>`;
      } else if (op.type === 'chg') {
        const {htmlA, htmlB} = op.proche ? this._inlineWordDiff(op.textA, op.textB) : { htmlA: esc(op.textA), htmlB: esc(op.textB) };
        html += `<tr class="diff-row-chg">
          <td class="diff-num">${op.lineA}</td><td class="diff-cell diff-cell-del diff-cell-chg">${htmlA}</td>
          <td class="diff-num">${op.lineB}</td><td class="diff-cell diff-cell-ins diff-cell-chg">${htmlB}</td>
        </tr>`;
      }
    }
    html += '</tbody></table>';
    document.getElementById('diff-result').innerHTML = html;
  },

  _renderUnified(ops, showContext, CONTEXT) {
    let html = `<table class="diff-table diff-unified">
      <colgroup><col class="diff-col-num"><col class="diff-col-num"><col class="diff-col-content"></colgroup>
      <thead><tr><th class="diff-th">A</th><th class="diff-th">B</th><th class="diff-th">Contenu</th></tr></thead><tbody>`;

    const relevant = new Set();
    ops.forEach((op, idx) => {
      if (op.type !== 'eq') {
        for (let k = Math.max(0, idx-CONTEXT); k <= Math.min(ops.length-1, idx+CONTEXT); k++) relevant.add(k);
      }
    });

    let skip = false;
    for (let idx = 0; idx < ops.length; idx++) {
      if (showContext && !relevant.has(idx)) {
        if (!skip) {
          html += `<tr class="diff-skip-row"><td colspan="3"><span class="diff-skip-label">· · ·</span></td></tr>`;
          skip = true;
        }
        continue;
      }
      skip = false;
      const op = ops[idx];
      const esc = t => String(t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
      if (op.type === 'eq') {
        html += `<tr class="diff-row-eq"><td class="diff-num">${op.lineA}</td><td class="diff-num">${op.lineB}</td><td class="diff-cell diff-cell-eq">${esc(op.text)}</td></tr>`;
      } else if (op.type === 'del') {
        html += `<tr class="diff-row-del"><td class="diff-num">${op.lineA}</td><td class="diff-num diff-num-empty"></td><td class="diff-cell diff-cell-del">− ${esc(op.text)}</td></tr>`;
      } else if (op.type === 'ins') {
        html += `<tr class="diff-row-ins"><td class="diff-num diff-num-empty"></td><td class="diff-num">${op.lineB}</td><td class="diff-cell diff-cell-ins">+ ${esc(op.text)}</td></tr>`;
      }
    }
    html += '</tbody></table>';
    document.getElementById('diff-result').innerHTML = html;
  },

  // Dans un même passage, la ligne retirée et celle qui la remplace se font face (opération 'chg')
  _pairOps(ops) {
    const result = [];
    for (let i = 0; i < ops.length;) {
      if (ops[i].type === 'eq') { result.push(ops[i++]); continue; }
      const del = [], ins = [];
      for (; i < ops.length && ops[i].type !== 'eq'; i++) (ops[i].type === 'del' ? del : ins).push(ops[i]);
      for (const o of this._apparier(del, ins)) result.push(o);
    }
    return result;
  },

  // Les lignes qui ont le plus de mots en commun vont ensemble, sans changer l'ordre d'aucun des deux textes
  _apparier(del, ins) {
    const n = del.length, m = ins.length;
    const face = (d, i, proche) => ({ type: 'chg', lineA: d.lineA, lineB: i.lineB, textA: d.text, textB: i.text, proche });
    if (!n || !m) return n ? del : ins;
    if (n * m > 40000) {
      const court = Math.min(n, m);
      return [...del.slice(0, court).map((d, k) => face(d, ins[k], false)), ...del.slice(court), ...ins.slice(court)];
    }
    const mots = t => t.toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
    const A = del.map(o => mots(o.text)), B = ins.map(o => mots(o.text));
    const parente = (x, y) => {
      if (!x.length || !y.length) return 0;
      const reste = new Map();
      for (const w of x) reste.set(w, (reste.get(w) || 0) + 1);
      let communs = 0;
      for (const w of y) { const k = reste.get(w); if (k) { communs++; reste.set(w, k - 1); } }
      return 2 * communs / (x.length + y.length);
    };
    // Deux lignes sans rapport se font face quand même, faute de mieux ; une ligne vide, jamais
    const note = A.map(x => B.map(y => (x.length && y.length ? 0.1 + parente(x, y) : 0)));
    const t = Array.from({ length: n + 1 }, () => new Float64Array(m + 1));
    for (let i = n - 1; i >= 0; i--) for (let j = m - 1; j >= 0; j--) t[i][j] = Math.max(t[i + 1][j], t[i][j + 1], note[i][j] ? note[i][j] + t[i + 1][j + 1] : 0);
    const result = [];
    let i = 0, j = 0;
    while (i < n && j < m) {
      if (note[i][j] && t[i][j] === note[i][j] + t[i + 1][j + 1]) { result.push(face(del[i], ins[j], note[i][j] >= 0.4)); i++; j++; }
      else if (t[i][j] === t[i + 1][j]) result.push(del[i++]);
      else result.push(ins[j++]);
    }
    return [...result, ...del.slice(i), ...ins.slice(j)];
  },

  copyResult() {
    if (!this._lastResult) return;
    const {ops} = this._lastResult;
    let out = '';
    for (const op of ops) {
      if (op.type === 'del') out += `- ${op.text}\n`;
      else if (op.type === 'ins') out += `+ ${op.text}\n`;
      else out += `  ${op.text}\n`;
    }
    navigator.clipboard.writeText(out).then(() => {
      if (typeof toast !== 'undefined') toast('Diff copié dans le presse-papier', 'success');
    });
  }
};
