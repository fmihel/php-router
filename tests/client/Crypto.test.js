// @vitest-environment node
// libsodium проверяет, что буферы принадлежат «своему» realm Uint8Array.
// В jsdom from_string() создаёт Uint8Array из другого realm, и
// crypto_box_seal падает с "unsupported input type for message",
// поэтому этой группе тестов нужен нативный node-реalm.
import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { join } from 'node:path';
import sodiumNS from 'libsodium-wrappers';
import { describe, expect, it, vi } from 'vitest';
import { Crypto } from '../../client/Crypto.js';

const sodium = sodiumNS.default ?? sodiumNS;

const STATIC_KEY = 'static-key-wefhg-23434';
const SESSION_KEY = 'session-token-xyz';
const BRIDGE = join(process.cwd(), 'tests', 'client', 'php-bridge.php');
const hasPhp = existsSync(join(process.cwd(), 'vendor', 'autoload.php'));

/** Вызывает PHP-мост (server/crypto.php) для проверки совместимости. */
function phpBridge(payload) {
    const out = execFileSync('php', [BRIDGE], {
        input: JSON.stringify(payload),
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

describe('Crypto.encrypt', () => {
    it('возвращает base64-строку фиксированного для sealed-box размера', async () => {
        const crypto = new Crypto({ addInterceptor() {} }, { enable: () => false, data: {} });

        const pub = await (async () => {
            await sodium.ready;
            const kp = sodium.crypto_box_keypair();
            return sodium.to_base64(kp.publicKey, sodium.base64_variants.ORIGINAL);
        })();

        const enc = await crypto.encrypt({ a: 1 }, pub);

        expect(typeof enc).toBe('string');
        expect(enc).toMatch(/^[A-Za-z0-9+/]+=*$/);

        const bytes = sodium.from_base64(enc, sodium.base64_variants.ORIGINAL);
        // sealed box: 48 (header) + сообщение
        expect(bytes.length).toBeGreaterThan(48);
    });
});

describe('Crypto — перехватчик Request', () => {
    let captured;
    let fakeRequest;

    beforeEach(() => {
        fakeRequest = { addInterceptor: (fn) => (captured = fn) };
    });

    it('шифрует config.data в before и ставит флаг enc', async () => {
        await sodium.ready;
        const kp = sodium.crypto_box_keypair();
        const pub = sodium.to_base64(kp.publicKey, sodium.base64_variants.ORIGINAL);

        new Crypto(fakeRequest, { enable: () => true, data: { pub } });

        const config = await captured('before', { data: { a: 1 }, vars: {} });

        expect(typeof config.data).toBe('string');
        expect(config.vars.enc).toBe(true);

        // расшифровываем и сверяем с исходным объектом
        const decrypted = sodium.crypto_box_seal_open(
            sodium.from_base64(config.data, sodium.base64_variants.ORIGINAL),
            kp.publicKey,
            kp.privateKey
        );
        expect(JSON.parse(sodium.to_string(decrypted))).toEqual({ a: 1 });
    });

    it('не шифрует, если session выключена', async () => {
        new Crypto(fakeRequest, { enable: () => false, data: { pub: 'x' } });

        const config = await captured('before', { data: { a: 1 } });

        expect(config.data).toEqual({ a: 1 });
    });

    it('skipCrypto оставляет данные как есть', async () => {
        await sodium.ready;
        new Crypto(fakeRequest, { enable: () => true, data: { pub: 'x' } });

        const config = await captured('before', { data: { a: 1 }, skipCrypto: true });

        expect(config.data).toEqual({ a: 1 });
    });

    it('бросает ошибку, если публичный ключ пуст', async () => {
        new Crypto(fakeRequest, { enable: () => true, data: {} });

        await expect(captured('before', { data: { a: 1 }, vars: {} })).rejects.toThrow('pub key is empty');
    });

    it('before без data ничего не шифрует', async () => {
        await sodium.ready;
        new Crypto(fakeRequest, { enable: () => true, data: { pub: 'x' } });

        const config = await captured('before', { vars: {} });

        expect('data' in config).toBe(false);
    });
});

describe('Crypto <-> server/crypto.php (кросс-языковая совместимость)', () => {
    const maybe = hasPhp ? it : it.skip;

    maybe('публичный ключ PHP совпадает и расшифровывает данные клиента', async () => {
        const crypto = new Crypto({ addInterceptor() {} }, { enable: () => false, data: {} });

        // 1. получаем публичный ключ от PHP (det. пара из static+session)
        const { pub } = phpBridge({ static: STATIC_KEY, session: SESSION_KEY });

        // 2. шифруем данные на клиенте (JS, crypto_box_seal)
        const payload = { text: 'привет', n: 42, nested: { ok: true } };
        const enc = await crypto.encrypt(payload, pub);

        // 3. расшифровываем на сервере (PHP, crypto_box_seal_open)
        const res = phpBridge({ static: STATIC_KEY, session: SESSION_KEY, enc });

        expect(res.pub).toBe(pub);
        expect(res.plain).toBe(JSON.stringify(payload));
    });
});
