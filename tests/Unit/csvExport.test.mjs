import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';
const source = await readFile(new URL('../../resources/js/csvExport.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { makeCsv, csvCell, csvNumber, csvId } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);
test('CSV preserves Unicode, precision, quotes, line breaks and blank versus zero', () => {
    const csv = makeCsv([['기업', '금액'], ['한글,"기업"\n두줄', csvNumber('9007199254740993')], ['', csvNumber('0')], [null, csvNumber('-12')]]);
    assert.ok(csv.startsWith('\uFEFF')); assert.match(csv, /한글,""기업""\n두줄/);
    assert.match(csv, /'9007199254740993/); assert.match(csv, /"","0"/); assert.match(csv, /"","-12"/);
});
test('normal values remain unchanged and identifiers retain leading zeros', () => {
    assert.equal(csvCell('삼성전자'), '"삼성전자"'); assert.equal(csvCell(csvNumber('-123.45')), '"-123.45"');
    assert.equal(csvCell(csvNumber('1,234')), '"1234"'); assert.equal(csvCell(csvId('005930')), '"\'005930"');
    assert.equal(csvCell(csvNumber('123456789012345')), '"123456789012345"');
    assert.equal(csvCell(csvNumber('1234567890123456')), '"\'1234567890123456"');
});
test('formula-looking cells are always protected even after whitespace', () => {
    for (const value of ['=1+1', '+1', '-1', '@test', '\t=1', '  =1', '\r=1']) assert.ok(csvCell(value).startsWith('"\''));
});
