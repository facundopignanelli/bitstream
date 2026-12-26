import * as fs from 'fs';
import * as path from 'path';

/**
 * The UX audit's report: findings (error = must fix, warn = look at it), measurements, and screenshots,
 * written as report.json, report.md and a screenshot gallery (index.html) to BITSTREAM_UX_REPORT_DIR, or
 * ux-report/ in BITSTREAM_E2E_OUTPUT_DIR (default test-results/). Keep it out of the web-served plugin
 * folder on a public dev site: screenshots show the logged-in administrator's screens.
 */
export type Level = 'error' | 'warn';
export type Finding = { level: Level; area: string; where: string; message: string };
export type Measurement = { area: string; name: string; value: number; unit: string; budget?: number };

const root = path.join(__dirname, '../..');
export const reportDir = process.env.BITSTREAM_UX_REPORT_DIR
  || path.join(process.env.BITSTREAM_E2E_OUTPUT_DIR || path.join(root, 'test-results'), 'ux-report');
const shotsDir = path.join(reportDir, 'screens');

const findings: Finding[] = [];
const measurements: Measurement[] = [];
const shots: { file: string; caption: string; group: string }[] = [];

export function reset() {
  fs.rmSync(reportDir, { recursive: true, force: true });
  fs.mkdirSync(shotsDir, { recursive: true });
}

export function finding(level: Level, area: string, where: string, message: string) {
  findings.push({ level, area, where, message });
}

/** Records a measurement; over its budget it becomes an error (or a warning with `soft`). */
export function measure(area: string, name: string, value: number, unit: string, budget?: number, soft = false) {
  measurements.push({ area, name, value: Math.round(value * 1000) / 1000, unit, budget });
  if (budget !== undefined && value > budget) {
    finding(soft ? 'warn' : 'error', area, name, `${Math.round(value * 1000) / 1000}${unit} is over the budget of ${budget}${unit}`);
  }
}

export function shotPath(group: string, name: string, caption: string) {
  const file = `${group}--${name}`.replace(/[^a-z0-9-]+/gi, '_').toLowerCase() + '.png';
  shots.push({ file, caption, group });
  return path.join(shotsDir, file);
}

export function errors() {
  return findings.filter((f) => f.level === 'error');
}

export function write() {
  fs.mkdirSync(reportDir, { recursive: true });
  const unique = (list: Finding[]) => {
    const seen = new Set<string>();
    return list.filter((f) => { const k = JSON.stringify(f); if (seen.has(k)) return false; seen.add(k); return true; });
  };
  const all = unique(findings);
  fs.writeFileSync(path.join(reportDir, 'report.json'), JSON.stringify({ when: new Date().toISOString(), findings: all, measurements }, null, 1));

  const esc = (s: string) => s.replace(/\|/g, '\\|').replace(/\n/g, ' ');
  let md = `# BitStream UX audit\n\n${new Date().toISOString()} — ${process.env.BITSTREAM_E2E_URL}\n\n`;
  md += `**${all.filter((f) => f.level === 'error').length} errors, ${all.filter((f) => f.level === 'warn').length} warnings.** `;
  md += `Screenshots: index.html.\n\n`;
  for (const level of ['error', 'warn'] as const) {
    const list = all.filter((f) => f.level === level);
    if (!list.length) continue;
    md += `## ${level === 'error' ? 'Errors' : 'Warnings'}\n\n| Area | Where | Finding |\n|---|---|---|\n`;
    for (const f of list) md += `| ${esc(f.area)} | ${esc(f.where)} | ${esc(f.message)} |\n`;
    md += '\n';
  }
  md += `## Measurements\n\n| Area | Measurement | Value | Budget |\n|---|---|---|---|\n`;
  for (const m of measurements) {
    const over = m.budget !== undefined && m.value > m.budget;
    md += `| ${esc(m.area)} | ${esc(m.name)} | ${over ? '**' : ''}${m.value}${m.unit}${over ? '**' : ''} | ${m.budget ?? ''}${m.budget !== undefined ? m.unit : ''} |\n`;
  }
  fs.writeFileSync(path.join(reportDir, 'report.md'), md);

  const groups = [...new Set(shots.map((s) => s.group))];
  const html = `<!DOCTYPE html><meta charset="utf-8"><title>BitStream UX audit</title>
<style>body{font:13px system-ui;margin:1rem;background:#eee}h2{margin:1.5rem 0 .5rem}
.g{display:flex;flex-wrap:wrap;gap:10px}figure{margin:0;background:#fff;padding:6px;border-radius:6px}
img{display:block;max-height:420px;max-width:520px;border:1px solid #ccc}figcaption{max-width:300px;padding-top:4px}</style>
<h1>BitStream UX audit</h1><p>${new Date().toISOString()} — see report.md for findings and measurements.</p>
${groups.map((g) => `<h2>${g}</h2><div class="g">${shots.filter((s) => s.group === g)
    .map((s) => `<figure><a href="screens/${s.file}"><img loading="lazy" src="screens/${s.file}"></a><figcaption>${s.caption}</figcaption></figure>`).join('')}</div>`).join('')}`;
  fs.writeFileSync(path.join(reportDir, 'index.html'), html);
}
