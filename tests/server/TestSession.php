<?php

namespace fmihel\router\tests;

use fmihel\router\session;

/**
 * Конкретная реализация session для тестов.
 *
 * Базовый session держит checkLogin/data/tokenToHash/hashToToken абстрактными
 * (они бросают MethodIsNotDefined) — так и задумано при использовании в
 * реальных приложениях (см. examples/04..08). Здесь они реализованы
 * простыми детерминированными правилами, чтобы протестировать логику
 * авторизации, режимов хранения токена и продления сессии.
 */
class TestSession extends session
{
    /** Префикс и кодирование «короткого» хеша токена для GET-авторизации. */
    private const HASH_PREFIX = 'th1:';

    protected static function checkLogin(string $login, string $password): array
    {
        if ($login !== '' && $login === $password && ctype_digit($login)) {
            return ['id' => (int) $login, 'name' => 'user' . $login];
        }

        return [];
    }

    protected static function data(string $name, $default = self::EXCEPTION)
    {
        return $default;
    }

    public static function tokenToHash(string $token): string
    {
        return self::HASH_PREFIX . rtrim(strtr(base64_encode($token), '+/', '-_'), '=');
    }

    public static function hashToToken(string $hash): string
    {
        if (strpos($hash, self::HASH_PREFIX) !== 0) {
            return '';
        }

        $body = substr($hash, strlen(self::HASH_PREFIX));
        $b64  = strtr($body, '-_', '+/');

        return (string) base64_decode($b64, false);
    }
}
