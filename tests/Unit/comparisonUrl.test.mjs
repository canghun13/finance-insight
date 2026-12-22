import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const options = { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext };
const dependency = ts.transpileModule(await readFile(new URL('../../resources/js/quarterlyTrends.ts', import.meta.url), 'utf8'), { compilerOptions: options }).outputText;
const dependencyUrl = `data:text/javascript;base64,${Buffer.from(dependency).toString('base64')}`;
const source = (await readFile(new URL('../../resources/js/comparisonUrl.ts', import.meta.url), 'utf8')).replace("'./quarterlyTrends'", JSON.stringify(dependencyUrl));
const code = ts.transpileModule(source, { compilerOptions: options }).outputText;
const { readComparisonUrl, saveComparisonUrl } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('comparison conditions round trip with deployment prefix and unrelated parameters', () => {
    const state = { codes: ['00126380', '00164779'], mode: 'quarter', scope: 'OFS', year: '2025', basis: 'cumulative', metric: 'roe' };
    const saved = saveComparisonUrl(new URL('https://example.test/dev/?view=compare&other=yes'), state);
    assert.equal(saved.pathname, '/dev/');
    assert.equal(saved.searchParams.get('other'), 'yes');
    assert.deepEqual(readComparisonUrl(saved, 2026), state);
});
test('invalid and repeated values are bounded and default safely', () => {
    const url = new URL('https://example.test/?compare_codes=00126380,00126380,no,00164779,00000001,00000002&compare_mode=wrong&compare_year=9999&compare_basis=x&compare_metric=x');
    assert.deepEqual(readComparisonUrl(url, 2026), { codes: ['00126380', '00164779', '00000001'], mode: 'annual', scope: 'CFS', year: '2025', basis: 'quarter', metric: 'revenue' });
});
