'use strict';
/**
 * Lire et écrire les petits fichiers de réglages sans jamais les perdre : l'écriture se fait à côté puis prend la place
 * d'un coup. Un disque plein ou une coupure laisse l'ancien fichier intact ; un fichier abîmé est relu dans sa copie.
 */
const fs = require('node:fs');
const path = require('node:path');

// Sous Windows, un antivirus ou une synchronisation tient parfois un fichier tout juste écrit : quelques essais avant d'abandonner
function renommer(de, vers) {
  for (let essai = 0; ; essai++) {
    try { return fs.renameSync(de, vers); } catch (e) {
      if (!['EBUSY', 'EPERM', 'EACCES'].includes(e.code) || process.platform !== 'win32' || essai >= 6) throw e;
      Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 40 * (essai + 1));
    }
  }
}

/** Le fichier est-il dans ce dossier ? Vrai aussi quand le dossier est la racine d'un disque (« E:\\ » finit déjà par une barre). */
function dansDossier(fichier, dossier, p = path) {
  return fichier.startsWith(dossier.endsWith(p.sep) ? dossier : dossier + p.sep);
}

function ecrireSur(fichier, texte) {
  fs.mkdirSync(path.dirname(fichier), { recursive: true });
  const tmp = `${fichier}.${process.pid}.tmp`;
  try {
    const fd = fs.openSync(tmp, 'w', 0o600);
    try { fs.writeFileSync(fd, texte); fs.fsyncSync(fd); } finally { fs.closeSync(fd); }
    renommer(tmp, fichier);
  } catch (e) {
    try { fs.unlinkSync(tmp); } catch { /* rien */ }
    throw e;
  }
}

const objet = texte => {
  const v = JSON.parse(texte);
  if (!v || typeof v !== 'object' || Array.isArray(v)) throw new Error('réglages illisibles');
  return v;
};

// Un objet, toujours : celui du fichier, sinon celui de sa dernière bonne copie, sinon vide
function lireJson(fichier) {
  for (const f of [fichier, fichier + '.bak']) {
    try { return objet(fs.readFileSync(f, 'utf8')); } catch { /* absent ou abîmé : la copie, puis rien */ }
  }
  return {};
}

function ecrireJson(fichier, valeur) {
  // La copie ne reçoit que des réglages lisibles : un fichier abîmé ne remplace jamais la bonne copie
  let avant = null;
  try { avant = fs.readFileSync(fichier, 'utf8'); } catch { /* première fois */ }
  if (avant !== null) {
    let lisible = true;
    try { objet(avant); } catch { lisible = false; }
    try { ecrireSur(fichier + (lisible ? '.bak' : '.abime'), avant); } catch { /* la copie est un plus */ }
  }
  ecrireSur(fichier, JSON.stringify(valeur, null, 2));
}

module.exports = { renommer, dansDossier, ecrireSur, lireJson, ecrireJson };
