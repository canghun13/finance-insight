import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/backdropClick.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { createBackdropClickGuard } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);
const bounds = { left: 100, top: 100, right: 400, bottom: 500 };
const inside = { x: 120, y: 120 };
const background = { x: 50, y: 50 };

test('interior content and dialog padding do not close the dialog', () => {
    for (const isDialog of [true, false]) {
        const guard = createBackdropClickGuard();
        guard.pointerDown(inside, bounds, isDialog, true);
        assert.equal(guard.click(inside, bounds, isDialog), false);
    }
});

test('dragging from the dialog to the backdrop does not close it', () => {
    for (const isDialog of [true, false]) {
        const guard = createBackdropClickGuard();
        guard.pointerDown(inside, bounds, isDialog, true);
        assert.equal(guard.click(background, bounds, true), false);
    }
});

test('only a primary background click closes the dialog', () => {
    const guard = createBackdropClickGuard();
    guard.pointerDown(background, bounds, true, true);
    assert.equal(guard.click({ x: 53, y: 52 }, bounds, true), true);
    assert.equal(guard.click(background, bounds, true), false);
    guard.pointerDown(background, bounds, true, false);
    assert.equal(guard.click(background, bounds, true), false);
});

test('background drags, cancellation and release inside do not close', () => {
    const guard = createBackdropClickGuard();
    guard.pointerDown(background, bounds, true, true);
    assert.equal(guard.click({ x: 70, y: 50 }, bounds, true), false);
    guard.pointerDown(background, bounds, true, true);
    guard.cancel();
    assert.equal(guard.click(background, bounds, true), false);
    guard.pointerDown(background, bounds, true, true);
    assert.equal(guard.click(inside, bounds, true), false);
});
