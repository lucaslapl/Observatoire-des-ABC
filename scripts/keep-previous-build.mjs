#!/usr/bin/env node
/**
 * Conserve les assets hachés du build Vite précédent.
 *
 * Pourquoi : `vite build` vide public/build et bootstrap/ssr avant d'écrire
 * les nouveaux fichiers. Tout HTML encore en circulation qui référence un
 * asset du build précédent (onglet ouvert, cache navigateur, fenêtre de
 * déploiement entre build et bascule du code…) reçoit alors un 404 : la page
 * s'affiche sans CSS — le flash « non stylé » vu en production le
 * 2026-12-03 (bandeau InfoBanner stylé, reste de la page brut : seul le CSS
 * d'entrée manquait, les chunks partageant le même hash chargeaient encore).
 *
 * Usage (encapsulé par `npm run build`) :
 *   node scripts/keep-previous-build.mjs --backup    # avant vite build
 *   node scripts/keep-previous-build.mjs --restore   # après vite build
 *   node scripts/keep-previous-build.mjs --build     # chaîne complète
 *                                                     # backup → builds → restore
 *
 * --restore recopie dans les répertoires d'assets tout fichier de la
 * sauvegarde absent du nouveau build (les vieux fichiers sont inoffensifs :
 * les noms sont hashés sur le contenu). --backup écrase la sauvegarde avec
 * l'état pré-build, en élaguant les fichiers de plus de 90 jours.
 *
 * --build (M17) exécute la chaîne complète et garantit le --restore même
 * si un build échoue : dans l'ancienne chaîne `&&` du package.json, un
 * échec de `vite build` après vidage des répertoires laissait les assets
 * précédents perdus (pages sans CSS). Le code de sortie est celui du
 * premier build en échec.
 */
import { cpSync, existsSync, readdirSync, rmSync, statSync, unlinkSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { mkdirSync } from 'node:fs';
import { spawnSync } from 'node:child_process';

const PAIRS = [
    { assets: 'public/build/assets', backup: 'storage/framework/build-backup/client' },
    { assets: 'bootstrap/ssr/assets', backup: 'storage/framework/build-backup/ssr' },
];

const MAX_AGE_MS = 90 * 24 * 60 * 60 * 1000;

function walk(dir) {
    const out = [];
    if (!existsSync(dir)) return out;
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const p = join(dir, entry.name);
        if (entry.isDirectory()) out.push(...walk(p));
        else out.push(p);
    }
    return out;
}

const mode = process.argv[2];

function backupAssets() {
    for (const { assets, backup } of PAIRS) {
        if (!existsSync(assets)) continue;
        rmSync(backup, { recursive: true, force: true });
        cpSync(assets, backup, { recursive: true });
        const cutoff = Date.now() - MAX_AGE_MS;
        for (const file of walk(backup)) {
            if (statSync(file).mtimeMs < cutoff) unlinkSync(file);
        }
    }
}

function restoreAssets() {
    for (const { assets, backup } of PAIRS) {
        for (const file of walk(backup)) {
            const target = join(assets, file.slice(backup.length + 1));
            if (!existsSync(target)) {
                mkdirSync(dirname(target), { recursive: true });
                cpSync(file, target);
            }
        }
    }
}

if (mode === '--backup') {
    backupAssets();
    process.exit(0);
}

if (mode === '--restore') {
    restoreAssets();
    process.exit(0);
}

if (mode === '--build') {
    backupAssets();
    let code = 0;
    for (const args of [['build'], ['build', '--ssr']]) {
        const r = spawnSync(process.execPath, ['node_modules/vite/bin/vite.js', ...args], { stdio: 'inherit' });
        if (r.error) {
            console.error(r.error.message);
            if (code === 0) code = 1;
        } else if (r.status !== 0 && code === 0) {
            code = r.status ?? 1;
        }
    }
    // Restore TOUJOURS exécuté, même après un build en échec (M17).
    restoreAssets();
    process.exit(code);
}

console.error('usage: node scripts/keep-previous-build.mjs --backup|--restore|--build');
process.exit(1);
