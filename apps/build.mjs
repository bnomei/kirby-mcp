import { readFileSync, writeFileSync } from 'node:fs';
import html from '@minify-html/node';
import { minify as js } from 'terser';

for (const [name, placeholder] of Object.entries({
  'command-tasks': '__COMMANDS__',
  'page-preview': '__ASSET_ORIGINS__',
  'file-preview': '__ASSET_ORIGINS__',
})) {
  const file = name === 'file-preview';
  const template = name.endsWith('-preview') ? 'preview' : name;
  let source = readFileSync(`apps/${template}.html`, 'utf8');
  if (file)
    source = source
      .replace(/<!-- page only -->[\s\S]*?<!-- end -->/g, '')
      .replaceAll('Page Preview', 'File Preview')
      .replaceAll(/Page ID, UUID or URL(?:, optionally with #anchor)?/g, 'File path or UUID')
      .replace('Page preview', 'File preview');
  const target = `src/Mcp/Resources/${name}.min.html`;
  const shell = html.minify(Buffer.from(source), { minify_css: true }).toString();
  const [, script] = shell.match(/<script>([\s\S]*?)<\/script>/);
  const { code } = await js(`(()=>{${script}})()`, {
    ecma: 2022,
    compress: { passes: 3, global_defs: { FILE_MODE: file } },
  });
  const output = shell.replace(script, () => code);
  if (output.split(placeholder).length !== 2) throw Error(`Expected one ${placeholder} in ${target}`);
  if (process.argv.includes('--check')) {
    if (readFileSync(target, 'utf8') !== output) throw Error(`Stale ${target}. Run npm run build:apps.`);
  } else writeFileSync(target, output);
  console.log(`${name}: ${Buffer.byteLength(source)} → ${Buffer.byteLength(output)} bytes`);
}
