import { afterEach, beforeEach, vi } from 'vitest';

/**
 * Общий setup для клиентских тестов.
 *
 * Основная часть тестов идёт в окружении jsdom (localStorage/sessionStorage/
 * document.cookie нужны Session.js и utils/generateKey.js). Отдельные файлы
 * могут объявлять node-окружение (см. Crypto.test.js), поэтому доступ к
 * DOM-глобалам здесь защищён проверками.
 */
beforeEach(() => {
    if (typeof localStorage !== 'undefined') {
        localStorage.clear();
    }
    if (typeof sessionStorage !== 'undefined') {
        sessionStorage.clear();
    }

    // чистим cookies между тестами
    if (typeof document !== 'undefined' && document.cookie) {
        document.cookie.split(';').forEach((part) => {
            const name = part.split('=')[0].trim();
            if (name) {
                document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`;
            }
        });
    }
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});
