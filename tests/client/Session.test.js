import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Session } from '../../client/Session.js';

/**
 * Мини-заглушка Request: хранит перехватчики и умеет «проиграть» их так же,
 * как это делает настоящий Request._callInterceptors — это позволяет проверить
 * логику Session без сети.
 */
class FakeRequest {
    constructor() {
        this.interceptors = [];
        this.token = null;
    }

    addInterceptor(callback) {
        this.interceptors.push(callback);
        return () => {
            this.interceptors = this.interceptors.filter((f) => f !== callback);
        };
    }

    async run(state, config) {
        let out = { ...config };
        for (const fn of this.interceptors) {
            out = await fn(state, out);
        }
        return out;
    }
}

function loginResponse(payload) {
    return { status: 200, data: { success: true, payload } };
}

describe('Session — конфигурация', () => {
    it('значения по умолчанию', () => {
        const s = new Session(new FakeRequest());

        expect(s.mode).toBe('local');
        expect(s.storage).toBe('local');
        expect(s.storageVar).toBe('jwt');
        expect(s.loginScript).toBe('./login.php');
        expect(s.csrfVar).toBe('csrf_token');
        expect(s.csrfHeader).toBe('X-CSRF-Token');
        expect(s.refreshHeader).toBe('X-Refresh-Token');
        expect(s.credentials).toBe('same-origin');
    });

    it('cookie-режим включает credentials=include', () => {
        const s = new Session(new FakeRequest(), { mode: 'cookie' });

        expect(s.credentials).toBe('include');
    });

    it('enable() = false пока нет данных', () => {
        const s = new Session(new FakeRequest());

        expect(s.enable()).toBe(false);
    });
});

describe('Session — authorizeByLogin', () => {
    let request;

    beforeEach(() => {
        request = new FakeRequest();
    });

    it('local: сохраняет токен в storage и сообщает данные', async () => {
        const s = new Session(request, { mode: 'local', storageVar: 'jwt' });
        request.post = vi.fn(async () => loginResponse({ token: 'T1', id: 1, pub: 'PUB' }));

        const onAuthorize = vi.fn();
        s.on('authorize', onAuthorize);

        const data = await s.authorizeByLogin('1', '1');

        expect(data).toEqual({ token: 'T1', id: 1, pub: 'PUB' });
        expect(s.enable()).toBe(true);
        expect(localStorage.getItem('jwt')).toBe('T1');
        expect(onAuthorize).toHaveBeenCalledTimes(1);
        expect(request.post).toHaveBeenCalledWith(expect.objectContaining({ skipAuth: true, url: './login.php' }));
    });

    it('cookie: не сохраняет токен в storage, но enable() = true', async () => {
        const s = new Session(request, { mode: 'cookie' });
        request.post = vi.fn(async () => loginResponse({ id: 7, pub: 'P' }));

        await s.authorizeByLogin('7', '7');

        expect(s.enable()).toBe(true);
        expect(localStorage.getItem('jwt')).toBeNull();
        expect(s.data).toEqual({ id: 7, pub: 'P' });
    });

    it('при ошибке бросает access denied и очищает состояние', async () => {
        const s = new Session(request, { mode: 'local' });
        request.post = vi.fn(async () => {
            throw 'status = 401';
        });
        vi.spyOn(console, 'log').mockImplementation(() => {});

        await expect(s.authorizeByLogin('1', 'bad')).rejects.toThrow('access denied');
        expect(s.enable()).toBe(false);
        expect(localStorage.getItem('jwt')).toBeNull();
    });

    it('_applyAuth при success=false бросает access denied', () => {
        const s = new Session(new FakeRequest(), { mode: 'local' });

        expect(() => s._applyAuth({ status: 200, data: { success: false } })).toThrow('access denied');
    });
});

describe('Session — authorizeByToken', () => {
    it('local: отправляет сохранённый токен и обновляет его', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'local', storageVar: 'jwt' });
        localStorage.setItem('jwt', 'STORED');
        request.post = vi.fn(async () => loginResponse({ token: 'T2', id: 3 }));

        await s.authorizeByToken();

        expect(request.post).toHaveBeenCalledWith(expect.objectContaining({ data: { token: 'STORED' } }));
        expect(localStorage.getItem('jwt')).toBe('T2');
    });

    it('local: без сохранённого токена бросает access denied', async () => {
        const s = new Session(new FakeRequest(), { mode: 'local', storageVar: 'jwt' });

        await expect(s.authorizeByToken()).rejects.toThrow('access denied');
    });
});

describe('Session — logout и события', () => {
    it('logout очищает токен и шлёт событие logout', () => {
        const s = new Session(new FakeRequest(), { mode: 'local', storageVar: 'jwt' });
        s.data = { token: 'T' };
        localStorage.setItem('jwt', 'T');

        const onLogout = vi.fn();
        s.on('logout', onLogout);

        s.logout();

        expect(onLogout).toHaveBeenCalledTimes(1);
        expect(s.data).toBeNull();
        expect(s.enable()).toBe(false);
        expect(localStorage.getItem('jwt')).toBeNull();
    });

    it('cookie: logout дополнительно дергает сервер', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'cookie' });
        const post = vi.fn(async () => loginResponse({}));
        request.post = post;

        s.logout();
        await new Promise((r) => setTimeout(r, 0));

        expect(post).toHaveBeenCalledWith(expect.objectContaining({ data: { action: 'logout' } }));
    });

    it('событие не дублируется, пока не сменилось (семафор _do)', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'local', storageVar: 'jwt' });
        request.post = async () => loginResponse({ token: 'T', id: 1 });

        const onAuthorize = vi.fn();
        s.on('authorize', onAuthorize);

        await s.authorizeByLogin('1', '1');
        await s.authorizeByLogin('1', '1');

        expect(onAuthorize).toHaveBeenCalledTimes(1);
    });

    it('on() возвращает функцию отписки', () => {
        const s = new Session(new FakeRequest());
        const cb = vi.fn();
        const off = s.on('logout', cb);

        off();
        s.logout();

        expect(cb).not.toHaveBeenCalled();
    });
});

describe('Session — перехватчик запросов', () => {
    it('local: добавляет заголовок Authorization', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'local' });
        s.data = { token: 'TKN' };

        const config = await request.run('before', { headers: {} });

        expect(config.headers.Authorization).toBe('Bearer TKN');
        expect(config.credentials).toBe('same-origin');
    });

    it('skipAuth подавляет Authorization и CSRF', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'local' });
        s.data = { token: 'TKN' };

        const config = await request.run('before', { headers: {}, skipAuth: true });

        expect(config.headers.Authorization).toBeUndefined();
    });

    it('cookie: добавляет CSRF-заголовок из cookie и не шлёт Authorization', async () => {
        document.cookie = 'csrf_token=CSRF123';
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'cookie' });
        s.data = { token: 'shouldNotBeSent' };

        const config = await request.run('before', { headers: {} });

        expect(config.headers['X-CSRF-Token']).toBe('CSRF123');
        expect(config.headers.Authorization).toBeUndefined();
        expect(config.credentials).toBe('include');
    });

    it('after: обновляет токен из refresh-заголовка', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'local', storageVar: 'jwt' });
        s.data = { token: 'old' };
        localStorage.setItem('jwt', 'old');

        await request.run('after', {
            status: 200,
            responseHeaders: { get: (name) => (name === 'X-Refresh-Token' ? 'fresh' : null) },
        });

        expect(s.data.token).toBe('fresh');
        expect(localStorage.getItem('jwt')).toBe('fresh');
    });

    it('after: 401 автоматически разлогинивает', async () => {
        const request = new FakeRequest();
        const s = new Session(request, { mode: 'local', storageVar: 'jwt' });
        s.data = { token: 'x' };
        localStorage.setItem('jwt', 'x');

        const onLogout = vi.fn();
        s.on('logout', onLogout);

        await request.run('after', { status: 401 });

        expect(onLogout).toHaveBeenCalledTimes(1);
        expect(s.enable()).toBe(false);
        expect(localStorage.getItem('jwt')).toBeNull();
    });
});
