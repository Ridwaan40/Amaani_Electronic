(() => {
    const cacheLifetimeMs = 5 * 60 * 1000;
    const chunkSize = 80;

    const cacheKey = (namespace, params, offset) => {
        const query = new URLSearchParams(params);
        query.sort();
        return `amaani:lazy:${namespace}:${query.toString()}:${offset}`;
    };

    const readCache = (key) => {
        try {
            const cached = JSON.parse(sessionStorage.getItem(key) || 'null');
            if (cached && Date.now() - cached.savedAt < cacheLifetimeMs) {
                return cached.payload;
            }
            sessionStorage.removeItem(key);
        } catch (error) {
            console.warn('Lazy-list cache could not be read.', error);
        }
        return null;
    };

    const writeCache = (key, payload, namespace) => {
        try {
            sessionStorage.setItem(key, JSON.stringify({ savedAt: Date.now(), payload }));
            const prefix = `amaani:lazy:${namespace}:`;
            const keys = [];
            for (let index = 0; index < sessionStorage.length; index += 1) {
                const currentKey = sessionStorage.key(index);
                if (currentKey && currentKey.startsWith(prefix)) {
                    keys.push(currentKey);
                }
            }
            while (keys.length > 8) {
                sessionStorage.removeItem(keys.shift());
            }
        } catch (error) {
            console.warn('Lazy-list response could not be cached.', error);
        }
    };

    window.clearLazyListCache = (namespace) => {
        const prefix = `amaani:lazy:${namespace}:`;
        const keys = [];
        for (let index = 0; index < sessionStorage.length; index += 1) {
            const key = sessionStorage.key(index);
            if (key && key.startsWith(prefix)) {
                keys.push(key);
            }
        }
        keys.forEach((key) => sessionStorage.removeItem(key));
    };

    window.initLazyList = (options) => {
        const target = document.getElementById(options.tbodyId);
        const tbody = target?.tagName === 'TABLE' ? target.tBodies[0] : target;
        const info = document.getElementById(options.infoId);
        const button = document.getElementById(options.buttonId);
        if (!tbody || !info || !button) {
            return null;
        }

        const baseParams = new URLSearchParams(options.params || {});
        const namespace = `${options.cacheNamespace}:${options.userId}`;
        let offset = Number(options.initialCount) || 0;
        let total = Number(options.total) || 0;
        let hasMore = Boolean(options.hasMore);
        let loading = false;
        let requestVersion = 0;

        const updateStatus = () => {
            info.textContent = total > 0
                ? `Loaded ${Math.min(offset, total)} of ${total} records`
                : 'No records found.';
            button.hidden = !hasMore;
            button.disabled = loading;
            button.textContent = loading ? 'Loading…' : 'Load more';
        };

        const fetchNext = async () => {
            if (loading || !hasMore) {
                return;
            }

            loading = true;
            const thisRequest = requestVersion;
            updateStatus();
            const query = new URLSearchParams(baseParams);
            query.set('offset', String(offset));
            query.set('limit', String(chunkSize));
            const key = cacheKey(namespace, query, offset);

            try {
                let payload = readCache(key);
                if (!payload) {
                    const response = await fetch(`${options.endpoint}?${query.toString()}`, {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                        cache: 'no-store',
                    });
                    if (!response.ok) {
                        throw new Error(`Request failed (${response.status}).`);
                    }
                    payload = await response.json();
                    if (!payload || payload.success !== true || !Array.isArray(payload.rows)) {
                        throw new Error(payload?.error || 'The server returned an invalid list response.');
                    }
                    writeCache(key, payload, namespace);
                }
                if (thisRequest !== requestVersion) {
                    return;
                }

                payload.rows.forEach((row) => {
                    const element = options.renderRow(row);
                    if (element) {
                        tbody.append(element);
                    }
                });
                if (typeof options.onRows === 'function') {
                    options.onRows(payload.rows);
                }
                offset += payload.rows.length;
                total = Number(payload.total) || 0;
                hasMore = Boolean(payload.has_more);
            } catch (error) {
                console.error('Could not load more records.', error);
                options.onError?.(error);
            } finally {
                if (thisRequest === requestVersion) {
                    loading = false;
                    updateStatus();
                }
            }
        };

        const reset = (params) => {
            requestVersion += 1;
            Array.from(baseParams.keys()).forEach((key) => baseParams.delete(key));
            new URLSearchParams(params || {}).forEach((value, key) => baseParams.set(key, value));
            tbody.replaceChildren();
            offset = 0;
            total = 0;
            hasMore = true;
            loading = false;
            updateStatus();
            fetchNext();
        };

        button.addEventListener('click', fetchNext);
        if ('IntersectionObserver' in window) {
            const observer = new IntersectionObserver((entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    fetchNext();
                }
            }, { rootMargin: '200px' });
            observer.observe(button);
        }

        updateStatus();
        return { fetchNext, reset };
    };
})();
