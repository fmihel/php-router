<?php

namespace fmihel\router;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use fmihel\console;
use fmihel\router\exceptions\AccessDenied;
use fmihel\router\exceptions\MethodIsNotDefined;
use fmihel\router\exceptions\NotConfigured;
use fmihel\router\utils\time;

class session
{
    public const EXCEPTION   = '-exception-';
    public const DEFAULT_KEY = 'replace';

    /** issuer: токен действителен только для этого сервера/приложения */
    public static $server = 'local';

    /** секретный ключ; значение по умолчанию недопустимо (см. assertConfigured) */
    public static $key = self::DEFAULT_KEY;

    /** время жизни токена в СЕКУНДАХ (переводится в стандартный claim exp) */
    public static $expire = time::SECONDS_IN_YEAR * 1; // 366 * 86400 (эквивалент прежних 366 дней)

    /**
     * Способ хранения токена на клиенте:
     *  - 'header' — Bearer-токен, клиент хранит его сам (localStorage/sessionStorage);
     *  - 'cookie' — httpOnly-cookie, клиент токен не видит, защита от XSS;
     *              для изменяющих методов включается CSRF double-submit.
     */
    public static $tokenMode = 'header';

    // использовать автооризацию по хешу токена из GET запроса
    public static $enableGetAuthorize = false;
    // имя GET переменой содержащей хеш токена
    public static $getTokenHashVar = 'tkn';

    /** имя httpOnly-cookie с токеном */
    public static $cookieName = 'jwt';
    /** имя cookie с CSRF-токеном (НЕ httpOnly, чтобы JS мог его прочитать) */
    public static $csrfCookie = 'csrf_token';
    /** заголовок, в котором клиент присылает CSRF-токен */
    public static $csrfHeader = 'X-CSRF-Token';
    /** методы, для которых требуется CSRF-проверка (кроме безопасных GET/HEAD/OPTIONS) */
    public static $csrfMethods = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public static $cookiePath     = '/';
    public static $cookieDomain   = '';
    public static $cookieSameSite = 'Lax'; // для cross-site = "None"  !! выставить cookieSecure = true !!!
    /** null — определять автоматически по HTTPS */
    public static $cookieSecure = null; // true - если $cookieSameSite = "None

    /**
     * Скользящее продление токена (sliding expiration).
     *  - false (по умолчанию) — токен живёт ровно $expire от момента выпуска;
     *  - true — при каждом запросе проверяется остаток жизни, и если он меньше
     *    порога $refreshThreshold, выпускается новый токен с продлённым exp.
     */
    public static $refresh = false;

    /**
     * Порог продления:
     *  - (0..1)    — доля от исходного времени жизни токена (рекомендуется);
     *  - целое > 1 — фиксированное число СЕКУНД.
     * Пример: 0.25 — продлевать, когда осталось ≤ 25% от времени жизни.
     */
    public static $refreshThreshold = 0.25;

    /**
     * Абсолютный потолок жизни сессии от момента ПЕРВОГО входа (секунды).
     * По достижении потолка продление прекращается, даже если $refresh = true.
     *  - null — без потолка (сессия может продлеваться бесконечно);
     *  - по умолчанию ~3 года.
     */
    public static $refreshMaxAge = time::SECONDS_IN_YEAR * 3; // 3 года

    /** заголовок, в котором обновлённый токен уходит клиенту (header-режим) */
    public static $tokenHeader = 'X-Refresh-Token';

    protected static $token     = false;
    protected static $tokenData = [];

    /** момент первого входа (claim 'fat'), для расчёта $refreshMaxAge */
    protected static $tokenFirstAt = 0;

    /** токен, выпущенный при продлении в текущем запросе (или false) */
    protected static $refreshedToken = false;

    private static $_loading_token = false;

    public static function enable(): bool
    {
        return ! ! self::$token;
    }

    public static function isCookieMode(): bool
    {
        return self::$tokenMode === 'cookie';
    }

    public static function authorizeByLogin(string $login, string $password)
    {
        self::reset();

        try {
            if (empty($tokenData = static::checkLogin($login, $password))) {
                throw new AccessDenied();
            }

            // Первый вход: фиксируем момент старта сессии (claim 'fat')
            self::$tokenFirstAt   = time();
            self::$refreshedToken = false;

            self::$token     = self::createToken($tokenData, self::$tokenFirstAt);
            self::$tokenData = $tokenData;

            // Первичный вход — ротируем CSRF-cookie (issue(), rotate=true).
            // При обычном приёме токена и при продлении этого не делаем.
            self::issue(self::$token, true);

        } catch (\Exception $e) {
            self::reset();
            throw $e;
        }
    }

    /**
     * Авторизация по предъявленному токену (Bearer-заголовок / httpOnly-cookie).
     *
     * Это НЕ первичный вход: токен уже кем-то выпущен, поэтому CSRF-cookie
     * не ротируется (issue($token, false)) — иначе параллельные запросы клиента
     * сломали бы double-submit (клиент шлёт старый заголовок, пока cookie уже
     * перезаписана).
     */
    public static function authorizeByToken(string $token)
    {
        self::assertConfigured();
        self::reset();

        try {
            $payload = self::acceptToken($token);

            self::issue($token, false);

            // Скользящее продление: если остаток жизни ниже порога — перевыпуск
            self::maybeRefresh($payload);

        } catch (\Exception $e) {
            self::reset();
            throw new AccessDenied();
        }
    }

    /**
     * Авторизация по короткому хешу токена (первичный вход).
     *
     * Хеш преобразуется в полноценный токен через static::hashToToken()
     * (имя GET-параметра — см. ::$getTokenHashVar, транспорт — hashFromRequest()).
     * Как и authorizeByLogin(), это первичный вход: в cookie-режиме токен- и
     * CSRF-cookie выпускаются заново (issue($token, true)).
     *
     * @param string $hash короткий хеш токена
     * @throws AccessDenied если хеш не распознан или восстановленный токен невалиден
     */
    public static function authorizeByHash(string $hash)
    {
        self::assertConfigured();
        self::reset();

        try {
            $token = static::hashToToken($hash);
            if (empty($token)) {
                throw new AccessDenied();
            }

            $payload = self::acceptToken($token);

            // Первичный вход по хешу — ротируем CSRF-cookie, как при логине
            self::issue($token, true);

            // Скользящее продление: если остаток жизни ниже порога — перевыпуск
            self::maybeRefresh($payload);

        } catch (\Exception $e) {
            self::reset();
            throw new AccessDenied();
        }
    }

    /**
     * Ядро валидации предъявленного JWT: проверяет подпись/срок (firebase/jwt),
     * issuer и обязательные claim'ы, затем заполняет состояние сессии.
     * Общий хелпер для authorizeByToken() и authorizeByHash().
     *
     * @return array раскодированный payload токена
     * @throws \Exception при любой ошибке валидации (вызывающая стратегия
     *                    превращает её в AccessDenied)
     */
    private static function acceptToken(string $token): array
    {
        $decoded = JWT::decode($token, new Key(self::$key, 'HS256')); // проверяет exp/iat/nbf
        $unpack  = json_decode(json_encode($decoded), true);          // превращаем в hash

        if (! is_array($unpack)) {
            throw new \UnexpectedValueException('bad token payload');
        }

        // Токен должен быть выпущен этим сервером
        if (($unpack['iss'] ?? null) !== self::$server) {
            throw new \UnexpectedValueException('issuer mismatch');
        }

        // Наличие exp обязательно (по нему firebase/jwt проверяет срок жизни)
        if (! isset($unpack['exp'])) {
            throw new \UnexpectedValueException('exp is missing');
        }

        if (! isset($unpack['data']) || ! is_array($unpack['data'])) {
            throw new \UnexpectedValueException('data is missing');
        }

        self::$token          = $token;
        self::$tokenData      = $unpack['data'];
        self::$tokenFirstAt   = (int) ($unpack['fat'] ?? $unpack['iat'] ?? time());
        self::$refreshedToken = false;

        return $unpack;
    }

    /**
     * Авторизация по данным текущего запроса (оркестратор стратегий).
     *
     * Порядок:
     *  1. предъявленный токен — Bearer-заголовок (header-режим) или httpOnly-cookie
     *     (cookie-режим), см. tokenFromRequest() → authorizeByToken();
     *  2. короткий хеш из GET-параметра, см. hashFromRequest() → authorizeByHash()
     *     (только если включён ::$enableGetAuthorize).
     *
     * Для изменяющих методов в cookie-режиме предварительно проверяется CSRF.
     */
    public static function authorizeFromRequest(): void
    {
        self::assertCsrf();

        if ($token = self::tokenFromRequest()) {
            self::authorizeByToken($token);
            return;
        }


        if (($hash = self::hashFromRequest()) !== '') {
            self::authorizeByHash($hash);
            return;
        }

        throw new AccessDenied();
    }

    /** Сброс авторизации + удаление cookie (для серверного logout). */
    public static function logout(): void
    {
        self::reset();
        if (self::isCookieMode()) {
            self::clearCookies();
        }
    }

    /** Токен, который нужно вернуть клиенту (в cookie-режиме не отдаётся). */
    protected static function tokenForClient(): ?string
    {
        return self::isCookieMode() ? null : (self::$token ?: null);
    }

    /** Проверка CSRF (double-submit cookie) для cookie-режима. */
    private static function assertCsrf(): void
    {
        if (! self::isCookieMode()) {
            return;
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (! in_array($method, self::$csrfMethods, true)) {
            return;
        }

        $cookie = $_COOKIE[self::$csrfCookie] ?? '';
        $header = self::readHeader(self::$csrfHeader);

        if ($cookie === '' || $header === '' || ! hash_equals($cookie, $header)) {
            throw new AccessDenied('Invalid CSRF token');
        }
    }

    protected static function createToken(array $data, ?int $firstAt = null, array $define = []): string
    {
        self::assertConfigured();

        $define = array_merge(
            [
                'expire'  => self::$expire,
                'refresh' => true,
            ],
            $define
        );

        $server  = self::$server;
        $expire  = (int) $define['expire'];
        $refresh = $define['refresh'];

        $now     = time();
        $firstAt = $firstAt ?? $now;
        $payload = [
            'iss'  => $server,                // issuer
            'iat'  => $now,                   // issued at ( когда выдан)
            'exp'  => $now + $expire, // expiration ( дата окончания срока годности)
            'fat'  => $firstAt,               // first authorized at (потолок сессии)
            'rfsh' => $refresh,               //  токен подлежит автопродлению?
            'data' => $data,
        ];

        return JWT::encode($payload, self::$key, 'HS256');
    }

    /**
     * Скользящее продление токена. Если $refresh выключен или остаток жизни
     * больше порога — ничего не делает. Иначе перевыпускает токен с новым exp,
     * сохраняя исходный 'fat' (потолок $refreshMaxAge не сбрасывается).
     *
     * @param array $payload раскодированный payload текущего токена
     */
    private static function maybeRefresh(array $payload): void
    {
        if (! self::$refresh) {
            return;
        }

        // Одноразовый токен: продление запрещено самим токеном.
        // Отсутствие claim'а трактуем как true — совместимость со старыми токенами.
        $tokenRefresh = array_key_exists('rfsh', $payload) ? (bool) $payload['rfsh'] : true;
        if (! $tokenRefresh) {
            return;
        }


        $now = time();
        $exp = (int) ($payload['exp'] ?? 0);
        $iat = (int) ($payload['iat'] ?? $now);

        if ($exp <= 0 || $exp <= $now) {
            return; // просрочен — JWT отклонит его раньше
        }

        $lifetime = max(1, $exp - $iat); // исходное «окно» жизни
        $left     = $exp - $now;         // сколько осталось

        // Порог: доля от lifetime (0..1) либо фиксированные секунды (>1)
        $threshold = self::$refreshThreshold <= 1
            ? (int) floor($lifetime * self::$refreshThreshold)
            : (int) self::$refreshThreshold;

        if ($left > $threshold) {
            return; // до истечения ещё далеко
        }

        // Абсолютный потолок жизни сессии от первого входа
        if (self::$refreshMaxAge !== null
            && ($now - self::$tokenFirstAt) >= (int) self::$refreshMaxAge) {
            return;
        }

        $token = self::createToken(self::$tokenData, self::$tokenFirstAt);

        self::$token          = $token;
        self::$refreshedToken = $token;

        // cookie-режим: переустановка httpOnly-cookie — клиенту знать не нужно
        self::issue($token);

        // header-режим: сообщаем новый токен отдельным заголовком
        if (! self::isCookieMode()) {
            self::sendRefreshHeader($token);
        }
    }

    private static function sendRefreshHeader(string $token): void
    {
        if (! headers_sent()) {
            header(self::$tokenHeader . ': ' . $token);
        }
    }

    /** Токен, выпущенный при продлении в текущем запросе (или null). */
    public static function refreshedToken(): ?string
    {
        return self::$refreshedToken ?: null;
    }

    /**
     * Сохраняет выпущенный/принятый токен согласно выбранному режиму.
     *
     * @param bool $rotateCsrf ротировать CSRF-cookie. true — только для первичных
     *                         стратегий входа (authorizeByLogin/authorizeByHash);
     *                         при обычном приёме токена (authorizeByToken) ротация
     *                         не делается, иначе параллельные запросы ломают
     *                         double-submit (клиент шлёт старый заголовок, пока
     *                         cookie уже перезаписана).
     */
    private static function issue(string $token, bool $rotateCsrf = false): void
    {
        if (self::isCookieMode()) {
            self::setTokenCookie($token);
            if ($rotateCsrf) {
                self::rotateCsrfCookie();
            }
        }
    }

    private static function reset(): void
    {
        self::$token          = false;
        self::$tokenData      = [];
        self::$tokenFirstAt   = 0;
        self::$refreshedToken = false;
        self::$_loading_token = false;
    }

    private static function assertConfigured(): void
    {
        if (self::$key === '' || self::$key === null || self::$key === self::DEFAULT_KEY) {
            throw new NotConfigured('session::$key is not configured');
        }
    }

    /**
     * Транспорт: извлекает предъявленный токен из текущего запроса.
     *  1. Bearer-заголовок (header-режим);
     *  2. httpOnly-cookie (cookie-режим).
     *
     * Авторизация по короткому хешу из GET здесь НЕ выполняется — см.
     * hashFromRequest() (транспорт хеша) и authorizeByHash() (стратегия).
     *
     * @return string|false токен или false, если токен не предъявлен
     */
    public static function tokenFromRequest(): ?string
    {
        if (self::$_loading_token) {
            return self::$token;
        }
        self::$_loading_token = true;

        // 1. Bearer-заголовок
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($auth === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $auth    = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        }

        if ($auth !== '' && preg_match('/Bearer\s+(\S+)/', $auth, $m)) {
            self::$token = $m[1];
            return self::$token;
        }

        // 2. httpOnly-cookie (только в cookie-режиме)
        if (self::isCookieMode() && ! empty($_COOKIE[self::$cookieName])) {
            self::$token = $_COOKIE[self::$cookieName];
            return self::$token;
        }

        return false;
    }

    /**
     * Транспорт: извлекает короткий хеш токена из GET-параметра текущего запроса.
     * Возвращает '' если авторизация по GET отключена (::$enableGetAuthorize)
     * или параметр отсутствует. Имя параметра задаётся ::$getTokenHashVar.
     */
    public static function hashFromRequest(): string
    {
        if (! self::$enableGetAuthorize || empty(self::$getTokenHashVar)) {
            return '';
        }

        return (string) ($_GET[self::$getTokenHashVar] ?? '');
    }

    private static function readHeader(string $name): string
    {
        $normalized = str_replace('-', '_', strtoupper($name));
        $serverKey  = 'HTTP_' . $normalized;
        if (! empty($_SERVER[$serverKey])) {
            return $_SERVER[$serverKey];
        }

        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $key => $value) {
                if (str_replace('-', '_', strtoupper($key)) === $normalized) {
                    return $value;
                }
            }
        }

        return '';
    }

    private static function setTokenCookie(string $token): void
    {
        self::setCookie(self::$cookieName, $token, time() + (int) self::$expire, true);
    }

    private static function rotateCsrfCookie(): void
    {
        // self::setCookie(self::$csrfCookie, bin2hex(random_bytes(32)), 0, false);
        self::setCookie(
            self::$csrfCookie,
            bin2hex(random_bytes(32)),
            time() + (int) self::$expire, // было 0 → session-cookie
            false
        );
    }

    private static function clearCookies(): void
    {
        self::setCookie(self::$cookieName, '', time() - 3600, true);
        self::setCookie(self::$csrfCookie, '', time() - 3600, false);
    }

    private static function setCookie(string $name, string $value, int $expires, bool $httpOnly): void
    {
        if (headers_sent()) {
            return;
        }

        $secure = self::$cookieSecure;
        if ($secure === null) {
            $secure = ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        }

        $options = [
            'expires'  => $expires,
            'path'     => self::$cookiePath,
            'httponly' => $httpOnly,
            'samesite' => self::$cookieSameSite,
            'secure'   => $secure,
        ];

        if (self::$cookieDomain !== '') {
            $options['domain'] = self::$cookieDomain;
        }

        setcookie($name, $value, $options);
    }

    /**
     * Данные текущего токена для диагностики: данные (data) и временные claim'ы.
     * Удобно для отладки sliding-продления.
     *
     * @return array{data: array, iat: int, exp: int, fat: int, expiresIn: int}
     */
    public static function claims(): array
    {
        if (! self::$token) {
            return [];
        }

        $decoded = JWT::decode(self::$token, new Key(self::$key, 'HS256'));
        $payload = json_decode(json_encode($decoded), true);

        $exp = (int) ($payload['exp'] ?? 0);
        $iat = (int) ($payload['iat'] ?? 0);

        return [
            'data'      => self::$tokenData,
            'iat'       => $iat,
            'exp'       => $exp,
            'fat'       => (int) ($payload['fat'] ?? $iat),
            'rfsh'      => array_key_exists('rfsh', $payload) ? (bool) $payload['rfsh'] : true,
            'expiresIn' => max(0, $exp - time()),
        ];
    }

    /** проверка авторизации по логин/паролю, должен вернуть структуру, которая упакуется в token
     * обычно [id,name]
     */
    protected static function checkLogin(string $login, string $password): array
    {
        throw new MethodIsNotDefined(__METHOD__);
    }

    protected static function data(string $name, $default = self::EXCEPTION)
    {
        throw new MethodIsNotDefined(__METHOD__);
    }

    /** метод должен преобразовать $token в его более короткий аналог
     * для использования в авторизации при помощи GET параметра
     * см. authorizeByHash(), hashFromRequest(), ::enableGetAuthorize, ::getTokenHashVar
    */
    public static function tokenToHash(string $token): string
    {
        throw new MethodIsNotDefined(__METHOD__);
    }

    /** метод должен преобразовать более короткий аналог токена в $token
     * для использования в авторизации при помощи GET параметра
     * см. authorizeByHash(), hashFromRequest(), ::enableGetAuthorize, ::getTokenHashVar
    */
    public static function hashToToken(string $hash): string
    {
        throw new MethodIsNotDefined(__METHOD__);
    }
}
