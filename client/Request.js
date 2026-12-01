class Request {
    constructor(o) {
        const params = {
            router: './router.php',
            ...o,
        };
        this.interceptors = [];
        this.router = params.router;
    }

    async get({
        url = this.router,
        to = undefined,
        attrs = {},
        headers = {},
        noCache = true,
        ...params
    }) {
        let status = -1;

        let config = { url, to, attrs, headers, ...params };
        config = await this._callInterceptors('before', config);

        const curl = this.prepareUrl(config.url, {
            to,
            ...config.attrs,
            ...(noCache ? { _nc: Date.now().toString() } : {}),
        });

        const options = {
            method: 'GET',
            ...(noCache ? { cache: 'no-store' } : {}),
            ...(config.credentials ? { credentials: config.credentials } : {}),
            headers: {
                // ...this.token ? { 'Authorization': `Bearer ${this.token}` } : {}
                ...(noCache
                    ? {
                          ['Cache-Control']: 'no-cache, no-store, must-revalidate',
                          Pragma: 'no-cache',
                      }
                    : {}),
                ...config.headers,
            },
        };

        try {
            const res = await fetch(curl, options);
            status = res.status;

            if (status == 200) {
                const json = await res.json();
                if (!('data' in json)) {
                    throw `no data in reqponse`;
                }

                const out = await this._callInterceptors('after', {
                    ...params,
                    status,
                    curl,
                    url,
                    attrs,
                    responseHeaders: res.headers,
                    data: json['data'],
                });
                return out;
            } else {
                throw `status = ${status}`;
            }
        } catch (error) {
            await this._callInterceptors('error', { error, curl, url, attrs, status, ...params });
            throw error;
        }
    }

    async post({
        url = this.router,
        to = undefined,
        attrs = {},
        data = {},
        vars = {},
        headers = {},
        noCache = true,
        ...params
    }) {
        let status = -1;

        let config = { url, to, attrs, data, headers, vars, ...params };
        config = await this._callInterceptors('before', config);

        let body = { to, data: config.data, ...config.vars };

        const options = {
            method: 'POST',
            ...(noCache ? { cache: 'no-store' } : {}),
            ...(config.credentials ? { credentials: config.credentials } : {}),
            headers: {
                // ...this.token ? { 'Authorization': `Bearer ${this.token}` } : {},
                'Content-Type': 'application/json',
                ...(noCache
                    ? {
                          ['Cache-Control']: 'no-cache, no-store, must-revalidate',
                          Pragma: 'no-cache',
                      }
                    : {}),
                ...config.headers,
            },
            body: JSON.stringify(body),
        };

        const curl = this.prepareUrl(config.url, { ...config.attrs });

        try {
            const res = await fetch(curl, options);
            status = res.status;

            if (status == 200) {
                const json = await res.json();
                if (!('data' in json)) {
                    throw `no data in reqponse`;
                }
                let out = await this._callInterceptors('after', {
                    ...params,
                    status,
                    url,
                    to,
                    attrs,
                    sendingData: data,
                    responseHeaders: res.headers,
                    data: json['data'],
                });
                return out;
            } else {
                throw `status = ${status}`;
            }
        } catch (error) {
            let e = {
                error,
                url,
                to,
                attrs,
                sendingData: data,
                status,
                ...params,
            };
            await this._callInterceptors('error', e);
            throw e;
        }
    }

    async send({ method = 'POST', ...o }) {
        let res;
        if (method === 'POST') {
            res = this.post(o);
        } else {
            res = this.get(o);
        }
        return res;
    }

    params(o) {
        if (o) {
            if ('router' in o) {
                this.router = o.router;
            }
        }

        return { router: this.router };
    }

    addInterceptor(callback) {
        this.interceptors.push(callback);
        return () => {
            this.interceptors = this.interceptors.filter((f) => f !== callback);
        };
    }

    async _callInterceptors(state, config) {
        let out = { ...config };
        for (const fn of this.interceptors) {
            out = await fn(state, out);
        }
        return out;
    }

    /**
     * Формирует URL с GET-параметрами, перезаписывая существующие.
     * Работает как с абсолютными, так и с относительными ссылками.
     *
     * @param {string} url - Исходный URL (полный или относительный)
     * @param {Object} [attrs={}] - Объект с параметрами
     * @returns {string} Готовый URL
     */
    prepareUrl(url, attrs = {}) {
        // Проверяем, является ли ссылка относительной (не начинается с http://, https:// или //)
        const isRelative = !/^(?:[a-z]+:)?\/\//i.test(url);

        // Для относительных путей подставляем временную базу, чтобы сработал new URL()
        const base = isRelative ? 'http://placeholder.local' : undefined;
        const parsedUrl = new URL(url, base);

        // Перебираем объект и перезаписываем параметры через .set()
        Object.entries(attrs).forEach(([key, value]) => {
            if (value !== undefined && value !== null) {
                parsedUrl.searchParams.set(key, value);
            }
        });

        // Возвращаем полный URL или отрезаем временный домен для относительного пути
        return isRelative
            ? parsedUrl.pathname + parsedUrl.search + parsedUrl.hash
            : parsedUrl.toString();
    }
}

export { Request };
