import { afterEach, beforeEach, vi } from 'vitest';

/**
 * Общий setup для клиентских тестов.
 *
 * Окружение jsdom даёт localStorage/sessionStorage/document.cookie/btoa/crypto,
 * которые нужны Session.js и utils/generateKey.js.
 */
beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();

    // чистим cookies между тестами
    document.cookie.split(';').forEach((part) => {
        const name = part.split('=')[0].trim();
        if (name) {
            document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`;
        }
    });
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});
