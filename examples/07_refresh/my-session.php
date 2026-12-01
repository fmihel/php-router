<?php

use fmihel\router\exceptions\AccessDenied;

require_once __DIR__ . '/config.php';

define('USERS', [
    ['id' => 1, 'login' => '1', 'password' => '1', 'name' => "mike", 'right' => 'admin'],
    ['id' => 2, 'login' => '2', 'password' => '2', 'name' => "soma", 'right' => 'user'],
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

    /** данные, отправляемые на клиент вместе с токеном */
    public static function clientTokenInfo(): array
    {
        $claims = self::claims();

        return [
            // в cookie-режиме токен не отдаём (он в httpOnly-cookie)
            'token'     => self::tokenForClient(),
            'name'      => self::$tokenData['name'],
            'right'     => self::data('right'),

            // диагностика для демонстрации продления
            'exp'       => $claims['exp'] ?? null,
            'fat'       => $claims['fat'] ?? null,
            'expiresIn' => $claims['expiresIn'] ?? null,
            'refreshed' => self::refreshedToken() !== null,
        ];
    }
}

session::$key       = config['jwt']['key'];
session::$server    = config['jwt']['server'];
session::$expire    = config['jwt']['expire'];
session::$tokenMode = config['tokenMode'] ?? 'header';

// --- скользящее продление ---
session::$refresh          = config['refresh'] ?? false;
session::$refreshThreshold = config['refreshThreshold'] ?? 0.25;
session::$refreshMaxAge    = config['refreshMaxAge']; // может быть null — «вечная» сессия
