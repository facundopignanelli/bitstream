#!/usr/bin/env node
/**
 * BitStream vendor sync.
 *
 *   node tools/vendor/sync.mjs             Rebuild assets/vendor/ + includes/vendor-manifest.php from vendor.json
 *   node tools/vendor/sync.mjs --outdated  Report libraries with newer releases on npm (changes nothing)
 *
 * Each library is fetched with `npm pack <package>@<exact version>` (no node_modules, no install scripts),
 * only the files listed in vendor.json are copied into assets/vendor/<id>/, and derived data is regenerated:
 *   - fontawesome-catalogue: assets/vendor/fontawesome/icons.json (free classic icons, for the ReBit icon picker)
 *   - emoji-data:            assets/vendor/emoji-data/emoji.json (trimmed picker data, only emoji that have a
 *                            Twemoji image at the pinned Twemoji version)
 * Requires Node 18+, npm and tar. Network access to registry.npmjs.org and data.jsdelivr.com.
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const VENDOR_DIR = path.join(ROOT, 'assets', 'vendor');
const MANIFEST_PHP = path.join(ROOT, 'includes', 'vendor-manifest.php');
const config = JSON.parse(fs.readFileSync(path.join(ROOT, 'tools', 'vendor', 'vendor.json'), 'utf8'));
const libs = config.libraries;

const run = (cmd, args, opts = {}) => execFileSync(cmd, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], ...opts }).trim();
const major = (v) => parseInt(String(v).split('.')[0], 10);

/** Twemoji image file name for an emoji-datasource "unified" code — mirrors twemoji's own rule
 *  (no leading zeros; U+FE0F dropped unless the sequence contains a ZWJ U+200D). Keep in sync with
 *  twemojiFileName() in assets/js/composer/composer-emoji-picker.js. */
export function twemojiFileName(unified) {
  let cps = unified.toLowerCase().split('-').map((c) => c.replace(/^0+(?=.)/, ''));
  if (!cps.includes('200d')) cps = cps.filter((c) => c !== 'fe0f');
  return cps.join('-');
}

async function outdated() {
  let behind = 0;
  for (const [id, lib] of Object.entries(libs)) {
    const latest = run('npm', ['view', lib.package, 'version']);
    const flag = latest === lib.version ? 'up to date' : (major(latest) > major(lib.version) ? 'MAJOR update' : 'update');
    if (latest !== lib.version) behind++;
    console.log(`${id.padEnd(14)} ${lib.package.padEnd(32)} pinned ${lib.version.padEnd(9)} latest ${latest.padEnd(9)} ${flag}`);
  }
  console.log(behind ? `\n${behind} librar${behind === 1 ? 'y has' : 'ies have'} newer releases. Bump vendor.json, run sync, test, update README credits + CHANGELOG.` : '\nAll vendor libraries are current.');
}

function fetchPackage(lib, tmp) {
  const dest = fs.mkdtempSync(path.join(tmp, 'pkg-'));
  const tgz = run('npm', ['pack', `${lib.package}@${lib.version}`, '--silent', '--pack-destination', dest]).split('\n').pop();
  run('tar', ['xzf', path.join(dest, tgz), '-C', dest]);
  return path.join(dest, 'package');
}

function copyFiles(pkgDir, files, outDir) {
  for (const [src, dst] of Object.entries(files)) {
    const srcDir = path.join(pkgDir, path.dirname(src));
    const base = path.basename(src);
    const matches = base.includes('*')
      ? fs.readdirSync(srcDir).filter((f) => new RegExp('^' + base.replace(/\./g, '\\.').replace(/\*/g, '.*') + '$').test(f))
      : [base];
    if (!matches.length) throw new Error(`No files match ${src}`);
    for (const m of matches) {
      const from = path.join(srcDir, m);
      if (!fs.existsSync(from)) throw new Error(`Missing ${src} in package`);
      const to = dst.endsWith('/') ? path.join(outDir, dst, m) : path.join(outDir, dst);
      fs.mkdirSync(path.dirname(to), { recursive: true });
      fs.copyFileSync(from, to);
    }
  }
}

function buildFontAwesomeCatalogue(pkgDir, outDir) {
  const meta = JSON.parse(fs.readFileSync(path.join(pkgDir, 'metadata', 'icon-families.json'), 'utf8'));
  const prefix = { brands: 'fab', solid: 'fas', regular: 'far' };
  const out = { brands: [], solid: [], regular: [], added: {} };
  for (const [name, icon] of Object.entries(meta)) {
    let listed = false;
    for (const fs_ of icon.familyStylesByLicense?.free ?? []) {
      if (fs_.family === 'classic' && Array.isArray(out[fs_.style])) { out[fs_.style].push(`${prefix[fs_.style]} fa-${name}`); listed = true; }
    }
    // Release that introduced the icon (only recorded from 6.0.0 on), so the icon picker can hide icons a
    // site's older Font Awesome (official plugin) cannot render. "6.0.0-beta1" counts as 6.0.0.
    const first = String(icon.changes?.[0] ?? '').replace(/-.*$/, '');
    if (listed && major(first) >= 6) out.added[`fa-${name}`] = first;
  }
  for (const k of ['brands', 'solid', 'regular']) out[k].sort();
  fs.writeFileSync(path.join(outDir, 'icons.json'), JSON.stringify(out));
  return `${out.solid.length} solid, ${out.regular.length} regular, ${out.brands.length} brands icons`;
}

async function buildEmojiData(pkgDir, outDir) {
  const tw = libs.twemoji;
  const res = await fetch(`https://data.jsdelivr.com/v1/packages/gh/${tw.assets_repo}@v${tw.assets_version}?structure=flat`);
  if (!res.ok) throw new Error(`Could not list Twemoji v${tw.assets_version} assets (HTTP ${res.status})`);
  const images = new Set((await res.json()).files.map((f) => f.name).filter((n) => n.startsWith('/assets/svg/')).map((n) => n.slice(12, -4)));
  if (images.size < 1000) throw new Error(`Twemoji asset list looks wrong (${images.size} files)`);

  const raw = JSON.parse(fs.readFileSync(path.join(pkgDir, 'emoji.json'), 'utf8'));
  const has = (u) => images.has(twemojiFileName(u));
  const dropped = [];
  const out = [];
  for (const e of raw.sort((a, b) => a.sort_order - b.sort_order)) {
    if (!has(e.unified)) { dropped.push(e.unified); continue; }
    const entry = { name: e.name, unified: e.unified, short_name: e.short_name, short_names: e.short_names, category: e.category, sort_order: e.sort_order };
    if (e.skin_variations) {
      const sv = {};
      for (const [tone, v] of Object.entries(e.skin_variations)) if (has(v.unified)) sv[tone] = { unified: v.unified };
      if (Object.keys(sv).length) entry.skin_variations = sv;
    }
    out.push(entry);
  }
  fs.writeFileSync(path.join(outDir, 'emoji.json'), JSON.stringify(out));
  return `${out.length} emoji with Twemoji v${tw.assets_version} images` + (dropped.length ? ` (skipped ${dropped.length} without an image: ${dropped.join(', ')})` : '');
}

function writeManifest() {
  const esc = (s) => String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
  const rows = Object.entries(libs).map(([id, lib]) => {
    const fields = [`'package' => '${esc(lib.package)}'`, `'version' => '${esc(lib.version)}'`];
    if (lib.assets_base) fields.push(`'assets_base' => '${esc(lib.assets_base.replace('{assets_version}', lib.assets_version))}'`);
    return `    '${esc(id)}' => [${fields.join(', ')}],`;
  });
  fs.writeFileSync(MANIFEST_PHP, `<?php
/**
 * Bundled third-party library versions.
 *
 * GENERATED by tools/vendor/sync.mjs from tools/vendor/vendor.json — do not edit by hand.
 */
if (!defined('ABSPATH')) {
    exit;
}

return [
${rows.join('\n')}
];
`);
}

async function sync() {
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'bitstream-vendor-'));
  try {
    for (const [id, lib] of Object.entries(libs)) {
      process.stdout.write(`• ${id} (${lib.package}@${lib.version}) … `);
      const pkgDir = fetchPackage(lib, tmp);
      const outDir = path.join(VENDOR_DIR, id);
      fs.rmSync(outDir, { recursive: true, force: true });
      fs.mkdirSync(outDir, { recursive: true });
      copyFiles(pkgDir, lib.files, outDir);
      const notes = [];
      for (const step of lib.build ?? []) {
        if (step === 'fontawesome-catalogue') notes.push(buildFontAwesomeCatalogue(pkgDir, outDir));
        else if (step === 'emoji-data') notes.push(await buildEmojiData(pkgDir, outDir));
        else throw new Error(`Unknown build step ${step}`);
      }
      console.log('ok' + (notes.length ? ` — ${notes.join('; ')}` : ''));
    }
    // Remove vendor folders no longer listed in vendor.json
    for (const d of fs.readdirSync(VENDOR_DIR)) {
      if (!libs[d]) { fs.rmSync(path.join(VENDOR_DIR, d), { recursive: true, force: true }); console.log(`• removed stale assets/vendor/${d}`); }
    }
    writeManifest();
    console.log('• wrote includes/vendor-manifest.php');
    console.log('\nDone. Next: run the tests, then update README "Credits & Third-Party Services" and CHANGELOG.md if versions changed.');
  } finally {
    fs.rmSync(tmp, { recursive: true, force: true });
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  (process.argv.includes('--outdated') ? outdated() : sync()).catch((err) => { console.error('\n✖ ' + err.message); process.exit(1); });
}
