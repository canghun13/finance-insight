import { existsSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { isAbsolute, join } from 'node:path';

// This allowlist is independent of the editable SFTP configuration.
export const host = 'canghun13@ssh-canghun13.alwaysdata.net';
export const destination = '/home/canghun13/finance-insight-dev';

// Reuse the already configured SFTP key if the conventional CLI key is absent.
export function developmentKey(config, override = process.env.FINANCE_INSIGHT_SSH_KEY, fallback = join(homedir(), '.ssh', 'laravel_deploy')) {
    if (override) return override;
    if (existsSync(fallback)) return fallback;
    if (typeof config.privateKeyPath === 'string' && isAbsolute(config.privateKeyPath) && existsSync(config.privateKeyPath)) return config.privateKeyPath;
    return fallback;
}

export function selectDevelopmentConfig(parsed) {
    const entries = Array.isArray(parsed) ? parsed : [parsed];
    if (!entries.length || entries.some(entry => !entry || typeof entry !== 'object' || Array.isArray(entry))) {
        throw new Error('Invalid SFTP configuration');
    }
    const matches = entries.filter(entry =>
        entry.protocol === 'sftp' && entry.host === 'ssh-canghun13.alwaysdata.net' &&
        entry.username === 'canghun13' && (entry.port === undefined || entry.port === 22) &&
        typeof entry.remotePath === 'string' && entry.remotePath.replace(/\/+$/, '') === destination
    );
    if (matches.length !== 1) throw new Error('Cannot uniquely identify the development SFTP configuration');
    const config = matches[0];
    if (!Array.isArray(config.ignore) || config.ignore.some(rule => typeof rule !== 'string')) {
        throw new Error('Invalid SFTP ignore configuration');
    }
    return config;
}

export function readDevelopmentConfig(root) {
    let parsed;
    try { parsed = JSON.parse(readFileSync(join(root, '.vscode', 'sftp.json'), 'utf8')); }
    catch (error) { throw new Error(`Cannot read SFTP configuration: ${error.message}`); }
    return selectDevelopmentConfig(parsed);
}
