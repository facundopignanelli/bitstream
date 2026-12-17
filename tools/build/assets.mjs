#!/usr/bin/env node
/**
 * BitStream asset bundles.
 *
 *   node tools/build/assets.mjs [pluginDir]
 *
 * Writes minified bundles into <pluginDir>/assets/build/ (default: the repository, but
 * tools/build-zip.sh runs it on the staged copy, so bundles only exist in the release zip and a
 * development copy always loads the source files it is edited in):
 *
 *   bitstream.min.css         every STYLE_PARTS file, in cascade order (writers)
 *   bitstream-reader.min.css  the same without WRITER_STYLE_PARTS (everyone else)
 *   bitstream-embeds.min.css  assets/css/bitstream-embeds.css
 *   bitstream-reader.min.js   READER_SCRIPTS        (handle bitstream-js)
 *   bitstream-writer.min.js   WRITER_SCRIPTS        (handle bitstream-writer)
 *   bitstream-admin.min.js    ADMIN_SCRIPTS         (handle bitstream-admin)
 *
 * The lists are read from the constants of BitStream_Plugin in bitstream.php, the same ones it
 * registers the source files from. The build fails if a listed file is missing or a script in
 * assets/js/ is in no list. Requires esbuild (npm install).
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { transform } from 'esbuild';

const REPO = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const ROOT = path.resolve(process.argv[2] || REPO);
const OUT = path.join(ROOT, 'assets', 'build');

const php = fs.readFileSync(path.join(ROOT, 'bitstream.php'), 'utf8');

/** A `const NAME = ['a', 'b'];` list from bitstream.php. */
function phpList(name) {
    const match = php.match(new RegExp(`const ${name} = \\[([^\\]]*)\\];`));
    if (!match) throw new Error(`bitstream.php: const ${name} not found`);
    return [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
}

function read(rel) {
    const file = path.join(ROOT, rel);
    if (!fs.existsSync(file)) throw new Error(`Listed file is missing: ${rel}`);
    return fs.readFileSync(file, 'utf8');
}

async function bundle(outName, files, loader) {
    // Each file keeps its own scope as before: scripts are concatenated as separate statements,
    // stylesheets in order (the cascade is unchanged).
    const source = files.map((rel) => `/* ${rel} */\n${read(rel)}\n`).join(loader === 'js' ? ';\n' : '\n');
    const result = await transform(source, { loader, minify: true, legalComments: 'none', charset: 'utf8' });
    fs.writeFileSync(path.join(OUT, outName), result.code);
    return result.code.length;
}

const styleParts = phpList('STYLE_PARTS');
const writerParts = new Set(phpList('WRITER_STYLE_PARTS'));
const cssFile = (part) => `assets/css/bitstream/${part}.css`;
const reader = phpList('READER_SCRIPTS');
const writer = phpList('WRITER_SCRIPTS');
const admin = phpList('ADMIN_SCRIPTS');

// Every script must be in a list, or it would silently go missing from the release.
const listed = new Set([...reader, ...writer, ...admin]);
const ownScripts = ['assets/js', 'assets/js/composer', 'assets/js/timeline', 'assets/js/settings']
    .flatMap((dir) => fs.readdirSync(path.join(ROOT, dir)).filter((f) => f.endsWith('.js')).map((f) => `${dir}/${f}`));
// Loaded separately: the block editor script (class-block-editor.php).
const unlisted = ownScripts.filter((f) => !listed.has(f) && f !== 'assets/js/bitstream-block.js');
if (unlisted.length) throw new Error(`Scripts in no list in bitstream.php: ${unlisted.join(', ')}`);
const unlistedCss = fs.readdirSync(path.join(ROOT, 'assets/css/bitstream')).filter((f) => !styleParts.includes(f.replace(/\.css$/, '')));
if (unlistedCss.length) throw new Error(`Stylesheets not in STYLE_PARTS: ${unlistedCss.join(', ')}`);

fs.rmSync(OUT, { recursive: true, force: true });
fs.mkdirSync(OUT, { recursive: true });

const sizes = {
    'bitstream.min.css': await bundle('bitstream.min.css', styleParts.map(cssFile), 'css'),
    'bitstream-reader.min.css': await bundle('bitstream-reader.min.css', styleParts.filter((p) => !writerParts.has(p)).map(cssFile), 'css'),
    'bitstream-embeds.min.css': await bundle('bitstream-embeds.min.css', ['assets/css/bitstream-embeds.css'], 'css'),
    'bitstream-reader.min.js': await bundle('bitstream-reader.min.js', reader, 'js'),
    'bitstream-writer.min.js': await bundle('bitstream-writer.min.js', writer, 'js'),
    'bitstream-admin.min.js': await bundle('bitstream-admin.min.js', admin, 'js'),
};
for (const [name, size] of Object.entries(sizes)) {
    console.log(`  ${path.relative(ROOT, path.join(OUT, name))}  ${(size / 1024).toFixed(1)} KB`);
}
