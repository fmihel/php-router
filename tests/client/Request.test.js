import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Request } from '../../client/Request.js';

/** Формирует фейковый Response для fetch. */
function jsonResponse(json, status = 200, headers = { get: () => null }) {
    return {
        status,
        headers,
        json: async () => json,
    };
}

/** Подменяет global.fetch и возвращает spy. */
function mockFetch(json, status = 200) {
    const fn = vi.fn(async () => jsonResponse(json, status));
    vi.stubGlobal('fetch', fn);
    return fn;
}

describe('Request.prepareUrl', () => {
    const request = new Request({ router: './router.php' });

    it('относительный URL + attrs', () => {
        expect(request.prepareUrl('./router.php', { to: 'x', a: 1 })).toBe('/router.php?to=x&a=1');
    });

    it('пустые attrs не добавляют query', () => {
        expect(request.prepareUrl('/base/router.php', {})).toBe('/base/router.php');
    });

    it('абсолютный URL сохраняет домен', () => {
        expect(request.prepareUrl('http://host/p?y=0', { y: 2, z: 3 })).toBe('http://host/p?y=2&z=3');
    });

    it('значения null/undefined пропускаются', () => {
        expect(request.prepareUrl('./router.php', { skip: null, u: undefined })).toBe('/router.php');
    });
});

describe('Request.get / post', () => {
    let request;

    beforeEach(() => {
        request = new Request({ router: './router.php' });
    });

    it('get: возвращает response.data и шлёт GET с _nc', async () => {
        const fetchMock = mockFetch({ data: { ok: 1 } });

        const out = await request.get({ to: 'mod/fn', attrs: { a: 1 } });

        expect(out.data).toEqual({ ok: 1 });
        const [url, options] = fetchMock.mock.calls[0];
        expect(options.method).toBe('GET');
        expect(url).toContain('/router.php?to=mod%2Ffn&a=1');
        expect(url).toContain('_nc=');
    });

    it('get: noCache=false убирает _nc', async () => {
        const fetchMock = mockFetch({ data: {} });

        await request.get({ to: 'x', noCache: false });

        const [url] = fetchMock.mock.calls[0];
        expect(url).not.toContain('_nc=');
    });

    it('post: возвращает response.data и формирует JSON-тело', async () => {
        const fetchMock = mockFetch({ data: { ok: 2 } });

        const out = await request.post({ to: 'm/f', data: { x: 9 }, vars: { enc: true } });

        expect(out.data).toEqual({ ok: 2 });
        const [, options] = fetchMock.mock.calls[0];
        expect(options.method).toBe('POST');
        expect(JSON.parse(options.body)).toEqual({ to: 'm/f', data: { x: 9 }, enc: true });
    });

    it('get: не-200 бросает строку "status = N"', async () => {
        mockFetch({}, 404);

        await expect(request.get({})).rejects.toBe('status = 404');
    });

    it('post: не-200 бросает объект со status', async () => {
        mockFetch({}, 401);

        await expect(request.post({ data: {} })).rejects.toMatchObject({ status: 401 });
    });

    it('get: ответ без ключа data бросает ошибку', async () => {
        mockFetch({ nope: 1 });

        await expect(request.get({})).rejects.toBe('no data in reqponse');
    });

    it('before-перехватчик может изменить attrs (url)', async () => {
        const fetchMock = mockFetch({ data: {} });
        request.addInterceptor((ev, config) => (ev === 'before' ? { ...config, attrs: { to: 'changed' } } : config));

        await request.get({});

        const [url] = fetchMock.mock.calls[0];
        expect(url).toContain('to=changed');
    });

    it('after-перехватчик может изменить результат', async () => {
        mockFetch({ data: { ok: 1 } });
        request.addInterceptor((ev, config) =>
            ev === 'after' ? { ...config, data: { ...config.data, extra: true } } : config
        );

        const out = await request.get({});

        expect(out.data).toEqual({ ok: 1, extra: true });
    });

    it('error-перехватчик вызывается при ошибке со status', async () => {
        mockFetch({}, 404);
        const onError = vi.fn();
        request.addInterceptor((ev, config) => {
            if (ev === 'error') {
                onError(config.status);
            }
            return config;
        });

        await request.get({}).catch(() => {});

        expect(onError).toHaveBeenCalledWith(404);
    });

    it('addInterceptor возвращает функцию отписки', async () => {
        const fetchMock = mockFetch({ data: {} });
        const spy = vi.fn((ev, config) => config);
        const off = request.addInterceptor(spy);

        await request.get({});
        const callsAfterFirst = spy.mock.calls.length;
        expect(callsAfterFirst).toBeGreaterThan(0);

        off();
        await request.get({});
        expect(spy.mock.calls.length).toBe(callsAfterFirst);
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('send: по умолчанию POST, method=GET -> GET', async () => {
        const fetchMock = mockFetch({ data: {} });

        await request.send({ to: 'x' });
        expect(fetchMock.mock.calls[0][1].method).toBe('POST');

        await request.send({ method: 'GET', to: 'y' });
        expect(fetchMock.mock.calls[1][1].method).toBe('GET');
    });

    it('router по умолчанию и params()', () => {
        const r = new Request({});
        expect(r.router).toBe('./router.php');
        expect(r.params()).toEqual({ router: './router.php' });

        r.params({ router: './api.php' });
        expect(r.params()).toEqual({ router: './api.php' });
    });
});
