type Manifest = Record<string, { file?: unknown }>;

/** A changed entry proves a newer deployment exists, not why a request failed. */
export function hasNewEntry(currentScript: string, manifest: unknown, base: string): boolean {
    try {
        if (!manifest || typeof manifest !== 'object' || Array.isArray(manifest)) return false;
        const file = (manifest as Manifest)['resources/js/app.ts']?.file;
        if (typeof file !== 'string' || !/^assets\/[A-Za-z0-9_.-]+\.js$/.test(file)) return false;
        const root = new URL(base, window.location.href);
        const current = new URL(currentScript, root);
        const latest = new URL(`build/${file}`, root);
        if (root.origin !== window.location.origin || current.origin !== root.origin || latest.origin !== root.origin) return false;
        if (!current.pathname.startsWith(new URL('build/assets/', root).pathname)) return false;
        return current.pathname !== latest.pathname;
    } catch { return false; }
}

export function installBuildRecovery(): void {
    let checking = false;
    let shown = false;
    window.addEventListener('vite:preloadError', (event) => {
        if (checking || shown || !navigator.onLine) return;
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
        const current = document.querySelector<HTMLScriptElement>('script[type="module"][src*="/build/assets/"]')?.src;
        if (!base || !current) return;
        let manifestUrl: URL;
        let assetUrl: URL;
        try {
            manifestUrl = new URL('build/manifest.json', base);
            if (manifestUrl.origin !== window.location.origin) return;
            const payload = (event as Event & { payload?: unknown }).payload;
            const message = payload instanceof Error ? payload.message : '';
            const matches = message.match(/https?:\/\/[^\s"'<>]+|\/(?:[A-Za-z0-9_~.-]+\/)*build\/assets\/[A-Za-z0-9_.-]+/g) ?? [];
            const root = new URL('build/assets/', base);
            const match = matches.map(value => new URL(value, base)).find(url => url.origin === root.origin && url.pathname.startsWith(root.pathname));
            if (!match || !/^[A-Za-z0-9_.-]+$/.test(match.pathname.slice(root.pathname.length))) return;
            assetUrl = match;
        } catch { return; }
        checking = true;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 5000);
        const options: RequestInit = { cache: 'no-store', credentials: 'same-origin', redirect: 'error', signal: controller.signal };
        void fetch(assetUrl, { ...options, method: 'HEAD' })
            .then(response => response.status === 404 || response.status === 410 ? fetch(manifestUrl, options) : null)
            .then(response => response?.ok ? response.json() : null)
            .then(manifest => {
                if (shown || !hasNewEntry(current, manifest, base)) return;
                shown = true;
                const notice = document.createElement('div');
                notice.setAttribute('role', 'alert');
                notice.setAttribute('data-build-recovery-version', '1');
                notice.className = 'build-recovery-notice';
                const message = document.createElement('span');
                message.textContent = '새 버전이 배포되어 화면 일부를 불러오지 못했습니다. 작성 중인 내용을 저장하거나 복사한 뒤 새로고침해 주세요.';
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = '새로고침';
                button.addEventListener('click', () => window.location.reload());
                notice.append(message, button);
                let modal: HTMLDialogElement | null = null;
                try { modal = document.querySelector<HTMLDialogElement>('dialog:modal'); } catch { /* Older browsers. */ }
                if (modal) {
                    modal.append(notice);
                    modal.addEventListener('close', () => document.body.append(notice), { once: true });
                } else document.body.append(notice);
            })
            .catch(() => { /* Offline, timeout and invalid responses do not trigger reload. */ })
            .finally(() => { window.clearTimeout(timeout); checking = false; });
    });
}
