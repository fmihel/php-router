import { describe, expect, it } from 'vitest';
import { generateKey } from '../../client/utils/generateKey.js';

/**
 * Тесты client/utils/generateKey.js.
 * Ключ используется для HS256/HMAC-SHA256, поэтому важен размер (32 байта)
 * и стойкость источника случайности (crypto.getRandomValues).
 */
describe('generateKey', () => {
    it('hex: возвращает 64 символа [0-9a-f]', () => {
        const key = generateKey();

        expect(typeof key).toBe('string');
        expect(key).toMatch(/^[0-9a-f]{64}$/);
    });

    it('base64: 44 символа, 32 байта, вариант ORIGINAL', () => {
        const key = generateKey(true);

        expect(key).toMatch(/^[A-Za-z0-9+/]{43}=$/);

        const bytes = Uint8Array.from(atob(key), (c) => c.charCodeAt(0));
        expect(bytes.length).toBe(32);
    });

    it('значение меняется между вызовами (случайность)', () => {
        expect(generateKey()).not.toBe(generateKey());
        expect(generateKey(true)).not.toBe(generateKey(true));
    });
});
