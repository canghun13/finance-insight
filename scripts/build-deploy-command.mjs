/** The same server-side publication sequence is used by real and isolated tests. */
export function buildDeployCommand(project) {
    if (!/^\/[A-Za-z0-9_./-]+$/.test(project) || project.split('/').includes('..')) throw new Error('Unsafe project path');
    const remote = `${project}/public/build`;
    return [
        'set -e',
        `cd ${remote}`,
        `test "$(pwd -P)" = '${remote}'`,
        'tmp=$(mktemp -d .deploy-XXXXXX)',
        'trap \'rm -rf "$tmp"\' EXIT',
        'tar -xf - -C "$tmp"',
        `history=$(node '${project}/scripts/build-history.mjs' prepare '${project}' "$tmp")`,
        'test ! -L assets',
        'mkdir -p assets',
        'test -z "$(find assets -type l -print -quit)"',
        'cp -an "$tmp/assets/." assets/',
        'mv "$tmp/fonts-manifest.json" fonts-manifest.json',
        'mv "$tmp/build-capabilities.json" build-capabilities.json',
        'mv "$tmp/manifest.json" manifest.json',
        `node '${project}/scripts/build-history.mjs' commit '${project}' "$history"`,
    ].join(' && ');
}
