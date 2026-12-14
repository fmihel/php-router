<?php

use fmihel\router\exceptions\AccessDenied;

require_once __DIR__ . '/config.php';

define('USERS', [
    ['id' => 1, 'login' => '1', 'password' => '1', 'name' => "mike", 'right' => 'admin'],
    ['id' => 2, 'login' => '2', 'password' => '2', 'name' => "soma", 'right' => 'user'],
    ['id' => 3, 'login' => '3', 'password' => '3', 'name' => "tmp", 'right' => 'tmp'],
]);

class session extends fmihel\router\session
{
    public static function checkLogin(string $login, string $password): array
    {
        foreach (USERS as $user) {
            if ($user['login'] === $login && $user['password'] === $password) {
                return [
                    'id'   => $user['id'],
                    'name' => $user['name'],
                ];
            }
        }
        throw new AccessDenied();
        // throw new \Exception('access denied');
    }

    protected static function data(string $name, $default = self::EXCEPTION)
    {
        $id   = self::$tokenData['id'];
        $user = false;
        foreach (USERS as $item) {
            if ($item['id'] === $id) {
                $user = $item;
                break;
            }
        }

        if (! $user || ! isset($user[$name])) {
            if ($default === self::EXCEPTION) {
                throw new \Exception('not define ' . $name);
            }

            return $default;
        }

        return $user[$name];

    }

    /** данные отправляемые на клиент вместе с токеном */
    public static function clientTokenInfo(): array
    {
        return [
            // в cookie-режиме токен не отдаём (он в httpOnly-cookie)
            'token' => self::tokenForClient(),
            'name'  => self::$tokenData['name'],
            'right' => self::data('right'),
        ];
    }

    public static function tokenToHash(string $token): string
    {
        /** здесь нужно сохранить связку $token с возвращаемым значением, чтобы потом в
         * hashToToken получить токен по хеш
        */
        return 'abcde';
    }
    public static function hashToToken(string $hash): string
    {
        /** здесь нужно использовать связку хеш - токен, для поиска ранее созданных токенов см. tokenToHash */
        if ($hash === 'abcde') {
            $tokenData = self::checkLogin('3', '3');
            $token     = self::createToken($tokenData, time());
            return $token;
        }
        return '';
    }
}

session::$key       = config['jwt']['key'];
session::$server    = config['jwt']['server'];
session::$expire    = config['jwt']['expire'];
session::$tokenMode = config['tokenMode'] ?? 'header';
