// Extract raw old->new hunks between two minified bundles, with stock context.
// usage: node hunks.js stock.js mod.js out.json
const fs = require('fs');
const { execFileSync } = require('child_process');
const [stockPath, modPath, outPath] = process.argv.slice(2);
const A = fs.readFileSync(stockPath, 'utf8');
const B = fs.readFileSync(modPath, 'utf8');
const split = (s) => s.split(/(?<=[;,])/);
const la = split(A), lb = split(B);
fs.writeFileSync('ha.txt', la.map((l) => l.replace(/\n/g, ' ')).join('\n'));
fs.writeFileSync('hb.txt', lb.map((l) => l.replace(/\n/g, ' ')).join('\n'));
let out;
try { out = execFileSync('diff', ['ha.txt', 'hb.txt'], { encoding: 'utf8', maxBuffer: 1e9 }); } catch (e) { out = e.stdout; }
const offA = [0]; for (const l of la) offA.push(offA[offA.length - 1] + l.length);
const offB = [0]; for (const l of lb) offB.push(offB[offB.length - 1] + l.length);
const hunks = [];
for (const line of out.split('\n')) {
  const m = line.match(/^(\d+)(?:,(\d+))?([acd])(\d+)(?:,(\d+))?$/);
  if (!m) continue;
  let [, a1, a2, op, b1, b2] = m;
  a1 = +a1; a2 = a2 ? +a2 : a1; b1 = +b1; b2 = b2 ? +b2 : b1;
  // 'a' means insert after line a1 (no old lines); 'd' deletes (no new lines)
  const aStart = op === 'a' ? offA[a1] : offA[a1 - 1];
  const aEnd = op === 'a' ? offA[a1] : offA[a2];
  const bStart = op === 'd' ? offB[b1] : offB[b1 - 1];
  const bEnd = op === 'd' ? offB[b1] : offB[b2];
  hunks.push({ at: aStart, old: A.slice(aStart, aEnd), neu: B.slice(bStart, bEnd), before: A.slice(Math.max(0, aStart - 200), aStart), after: A.slice(aEnd, aEnd + 200) });
}
fs.writeFileSync(outPath, JSON.stringify(hunks, null, 1));
console.log(hunks.length, 'hunks');
