class Session {
    /**
     * @param {Request} request - экземпляр Request
     * @param {Object} [options]
     * @param {'local'|'cookie'} [options.mode='local'] - где хранить токен:
     *        'local'  — Bearer-токен, клиент хранит его (storage);
     *        'cookie' — httpOnly-cookie, клиент токен не видит, для изменяющих
     *                   запросов отправляется CSRF-заголовок (double-submit).
     * @param {'local'|'session'} [options.storage='local'] - тип storage для режима 'local'
     * @param {string} [options.storageVar='jwt'] - ключ хранения токена
     * @param {string} [options.loginScript='login.php'] - скрипт авторизации
     * @param {string} [options.csrfVar='csrf_token'] - имя cookie с CSRF-токеном
     * @param {string} [options.csrfHeader='X-CSRF-Token'] - заголовок для CSRF-токена
     * @param {string} [options.refreshHeader='X-Refresh-Token'] - заголовок ответа,
     *        в котором сервер возвращает обновлённый (sliding) токен
     * @param {string} [options.getTokenHashVar='tkn'] - имя GET-параметра, в котором
     *        передаётся короткий хеш токена (синхронно с session::$getTokenHashVar)
     * @param {RequestCredentials} [options.credentials] - режим credentials для fetch
     *        (по умолчанию 'include' в cookie-режиме, 'same-origin' иначе)
     */
    constructor(request, options = {}) {
        this.request = request;
        this.data = null;
        this.loginScript = options.loginScript ?? './login.php';
        this.mode = options.mode ?? 'local';
        this.storage = options.storage ?? 'local';
        this.storageVar = options.storageVar ?? 'jwt';
        this.csrfVar = options.csrfVar ?? 'csrf_token';
        this.csrfHeader = options.csrfHeader ?? 'X-CSRF-Token';
        this.refreshHeader = options.refreshHeader ?? 'X-Refresh-Token';
        this.getTokenHashVar = options.getTokenHashVar ?? 'tkn';
        this.credentials =
            options.credentials ?? (this.mode === 'cookie' ? 'include' : 'same-origin');

        this._listeners = {
            authorize: [],
            logout: [],
        };
        this._prevEvent = null;
        this._loggingOut = false;

        this.request.addInterceptor((ev, config) => {
            if (config == null) {
                return config;
            }
            const headers = config.headers ?? (config.headers = {});

            if (ev === 'before') {
                // В cookie-режиме токен передаёт браузер, заголовок не нужен
                if (this.mode === 'local' && !config?.skipAuth && this?.data?.token) {
                    headers.Authorization = `Bearer ${this.data.token}`;
                }

                if (config.credentials === undefined) {
                    config.credentials = this.credentials;
                }

                // CSRF double-submit: cookie (не httpOnly) читает JS и шлёт в заголовке
                if (this.mode === 'cookie' && !config?.skipAuth) {
                    const csrf = this._readCookie(this.csrfVar);
                    if (csrf) {
                        headers[this.csrfHeader] = csrf;
                    }
                }
            }

            // Скользящее продление (header-режим): сервер вернул обновлённый токен
            // в заголовке ответа — сохраняем его для последующих запросов.
            if (ev === 'after' && this.mode === 'local' && config?.responseHeaders?.get) {
                const fresh = config.responseHeaders.get(this.refreshHeader);
                if (fresh && fresh !== this.data?.token) {
                    this.data = { ...(this.data || {}), token: fresh };
                    this._saveToken(fresh);
                }
            }

            if ((ev === 'after' || ev === 'error') && config.status == 401) {
                this.logout();
            }

            return config;
        });
    }

    enable() {
        if (!this.data) {
            return false;
        }
        return this.mode === 'cookie' ? true : !!this.data.token;
    }

    async authorizeByLogin(login, password) {
        this.data = null;
        try {
            const res = await this.request.post({
                url: this.loginScript,
                data: { login, password },
                skipAuth: true,
            });
            return this._applyAuth(res);
        } catch (error) {
            console.log(error);
            this._resetToken();
            throw new Error('access denied');
        }
    }

    async authorizeByToken() {
        this.data = null;
        try {
            // В cookie-режиме токен уходит автоматически в cookie, тело пустое
            const token = this.mode === 'local' ? this._loadToken() : null;
            if (this.mode === 'local' && !token) {
                throw new Error('no token');
            }

            const res = await this.request.post({
                url: this.loginScript,
                data: this.mode === 'local' ? { token } : {},
            });
            return this._applyAuth(res);
        } catch (error) {
            this._resetToken();
            throw new Error('access denied');
        }
    }

    /**
     * Авторизация по короткому хешу токена.
     *
     * Хеш берётся либо из аргумента, либо из GET-параметра текущей страницы
     * (по умолчанию 'tkn', см. options.getTokenHashVar). Отправляется
     * GET-запросом на loginScript, где сервер читает его из $_GET
     * (session::$enableGetAuthorize + session::$getTokenHashVar) и восстанавливает
     * токен через hashToToken().
     *
     * GET выбран намеренно: он не требует CSRF-токена, которого при первичном
     * входе ещё нет (CSRF-проверка касается только изменяющих методов).
     *
     * @param {string} [hash] - короткий хеш токена; если не задан, читается из URL
     * @returns {Promise<Object>} данные авторизации (payload)
     */
    async authorizeByHash(hash) {
        this.data = null;
        try {
            const code = hash ?? this._readQueryVar(this.getTokenHashVar);
            if (!code) {
                throw new Error('no hash');
            }

            const res = await this.request.get({
                url: this.loginScript,
                attrs: { [this.getTokenHashVar]: code },
                skipAuth: true,
            });
            const out = this._applyAuth(res);

            // Одноразовый код не должен оставаться в адресной строке/истории
            this._clearQueryVar(this.getTokenHashVar);

            return out;
        } catch (error) {
            this._resetToken();
            throw new Error('access denied');
        }
    }
    /**
     * оркестратор для запуска стратегий авторизации
     * пример:
     * session.authorize([
     *      ()=>sesson.authorizeByToken(),
     *      ()=>sesson.authorizeByHash(),
     *  ])
     *      .then(o=>{console.log(o);})
     *      .catch(e=>{console.error(e);})
     * @param {array } strategies 
     * @returns 
     */
    async authorize(strategies) {
        const errors = [];

        for (const strategy of strategies) {
            try {
                // Выполняем текущий метод и сразу возвращаем результат при успехе
                return await strategy();
            } catch (error) {
                // Сохраняем ошибку, чтобы не потерять контекст, если упадут все методы
                errors.push(error);
            }
        }

        // Если цикл завершился и ни один метод не сработал — бросаем общую ошибку
        throw new AggregateError(errors, 'Все способы авторизации завершились неудачей');
    }
    logout() {
        if (this._loggingOut) {
            return;
        }
        this._loggingOut = true;

        const wasCookieMode = this.mode === 'cookie';
        this._resetToken();
        this._do('logout');

        // В cookie-режиме httpOnly-cookie может удалить только сервер
        if (wasCookieMode) {
            try {
                this.request
                    .post({ url: this.loginScript, data: { action: 'logout' }, skipAuth: true })
                    .catch(() => {});
            } catch (error) {
                /* ignore */
            }
        }

        this._loggingOut = false;
    }

    on(ev, callback) {
        this._listeners[ev].push(callback);
        return () => {
            this._listeners[ev] = this._listeners[ev].filter((f) => f !== callback);
        };
    }

    _applyAuth(res) {
        const { status, data } = res;
        if (status == 401 || !data || !data.success) {
            throw new Error('access denied');
        }

        this.data = data.payload ?? null;

        if (this.mode === 'local' && data.payload?.token) {
            this._saveToken(data.payload.token);
        }

        this._do('authorize');
        return { ...this.data };
    }

    _do(ev, ...params) {
        // семафор, обработчик вызывается один раз, лишь на смену события
        // повторный последовавызов события игнорируется, пока не будет вызван
        // какой либо другой обработчик
        if (this._prevEvent !== ev) {
            this._prevEvent = ev;
            this._listeners[ev].map((f) => {
                try {
                    f(...params);
                } catch (error) {
                    console.log(error);
                }
            });
        }
    }

    _resetToken() {
        this.request.token = null;
        this.data = null;
        if (this.mode === 'local') {
            this._clearToken();
        }
    }

    _store() {
        return this.storage === 'session' ? sessionStorage : localStorage;
    }

    _saveToken(token) {
        this._store().setItem(this.storageVar, token);
    }

    _loadToken() {
        return this._store().getItem(this.storageVar);
    }

    _clearToken() {
        this._store().removeItem(this.storageVar);
    }

    _readCookie(name) {
        if (typeof document === 'undefined' || !document.cookie) {
            return '';
        }
        const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const match = document.cookie.match(new RegExp('(?:^|; )' + escaped + '=([^;]*)'));
        return match ? decodeURIComponent(match[1]) : '';
    }

    /** Читает GET-параметр из адресной строки текущей страницы. */
    _readQueryVar(name) {
        if (typeof window === 'undefined' || !window.location?.search) {
            return '';
        }
        const params = new URLSearchParams(window.location.search);
        return params.get(name) ?? '';
    }

    /** Удаляет GET-параметр из адресной строки без перезагрузки страницы. */
    _clearQueryVar(name) {
        if (typeof window === 'undefined' || !window.history?.replaceState) {
            return;
        }
        const url = new URL(window.location.href);
        if (!url.searchParams.has(name)) {
            return;
        }
        url.searchParams.delete(name);
        window.history.replaceState(null, '', url.pathname + url.search + url.hash);
    }
}

export { Session };
