<?php

namespace fmihel\router;

require_once __DIR__ . '/exceptions/NotConfigured.php';

use fmihel\router\exceptions\NotConfigured;

class response
{
    public const EXCEPTION            = '-exception-';
    public const HTML_SEND_USE_SCRIPT = 0;
    public const HTML_SEND_USE_SERVER = 1;

    public const HTTP_OK_200                    = 200; // все ок
    public const HTTP_NO_CONTENT_204            = 204; // запрос успешный, но в теле нет контента
    public const HTTP_BAD_REQUEST_400           = 400; // пришли неправильные данные
    public const HTTP_UNAUTHORIZED_401          = 401; // нужна авторизация
    public const HTTP_NOT_FOUND_404             = 404; // не найдено
    public const HTTP_INTERNAL_SERVER_ERROR_500 = 500; // ошибка на сервере

    public const HTTP_CODE_STR = [
        self::HTTP_OK_200                    => '200: ok',
        self::HTTP_NO_CONTENT_204            => '204: запрос успешный, но в теле нет контента',
        self::HTTP_BAD_REQUEST_400           => '400: пришли неправильные данные',
        self::HTTP_UNAUTHORIZED_401          => '401: нужна авторизация',
        self::HTTP_NOT_FOUND_404             => '404: не найдено',
        self::HTTP_INTERNAL_SERVER_ERROR_500 => '500: ошибка на сервере',
    ];
    /**
     * Настройка CORS.
     *  - $corsOrigins === '*'                    — разрешить любой origin;
     *  - $corsOrigins === ['https://app.local']  — белый список origin.
     * При белом списке запрошенный Origin возвращается, только если он разрешён,
     * и добавляется заголовок Vary: Origin.
     *
     * @var string|string[]
     */
    public static $corsOrigins = '*';

    /** Разрешать cookie/credentials в кросс-доменных запросах (нельзя вместе с '*'). */
    public static $corsCredentials = false;

    public static $corsHeaders = 'Authorization, Content-Type, X-CSRF-Token, X-Refresh-Token, Cache-Control, Pragma';
    public static $corsMethods = 'GET, POST, OPTIONS';

    /**
     * Заголовки ответа, доступные клиентскому JS в кросс-доменном сценарии.
     * Нужны, чтобы клиент мог прочитать обновлённый токен (sliding refresh).
     */
    public static $corsExposeHeaders = 'X-Refresh-Token';

    /** Применить CORS-заголовки к текущему ответу. */
    private static function cors(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        $wildcard = self::$corsOrigins === '*';

        // Дикая маска несовместима с credentials: браузер отклонит ответ,
        // а отражение произвольного Origin фактически разрешило бы любому
        // сайту слать запросы с cookie. Требуем явный белый список — fail closed.
        if ($wildcard && self::$corsCredentials) {
            throw new NotConfigured(
                'CORS: $corsCredentials=true требует явный белый список в $corsOrigins (нельзя использовать "*")'
            );
        }

        if ($wildcard) {
            header('Access-Control-Allow-Origin: *');
        } else {
            // Белый список: отражаем Origin только если он разрешён.
            $allowed = is_array(self::$corsOrigins) ? self::$corsOrigins : [self::$corsOrigins];
            header('Vary: Origin');
            if ($origin !== '' && in_array($origin, $allowed, true)) {
                header('Access-Control-Allow-Origin: ' . $origin);
                if (self::$corsCredentials) {
                    header('Access-Control-Allow-Credentials: true');
                }
            }
        }

        header('Access-Control-Allow-Headers: ' . self::$corsHeaders);
        header('Access-Control-Allow-Methods: ' . self::$corsMethods);

        if (self::$corsExposeHeaders !== '') {
            header('Access-Control-Expose-Headers: ' . self::$corsExposeHeaders);
        }
    }

    /** Завершает обработку preflight-запроса (OPTIONS). */
    public static function preflight(): void
    {
        self::cors();
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(self::HTTP_NO_CONTENT_204);
            exit();
        }
    }

    public static function data($data, $code = self::HTTP_OK_200)
    {
        header("Content-Type: application/json; charset=UTF-8");
        self::cors();

        if ($code != 200) {
            http_response_code($code);
        }

        echo json_encode(['data' => $data]);
        exit();
    }

    public static function error($code = self::HTTP_INTERNAL_SERVER_ERROR_500)
    {
        $message = self::HTTP_CODE_STR[$code] ?? "$code: внутренняя ошибка";

        self::data([
            'success' => false,
            'message' => $message,
        ], $code);
    }

    public static function success($payload = '')
    {
        self::data([
            'success' => true,
            'payload' => $payload,
        ], 200);
    }
    // алиас success
    public static function ok($payload = '')
    {
        self::success($payload);
    }

    public static function html(string $file, int $sendType = self::HTML_SEND_USE_SCRIPT)
    {
        if (! file_exists($file)) {
            throw new \Exception("not exist $file");
        }

        header('Content-Type: text/html; charset=utf-8');
        if ($sendType === self::HTML_SEND_USE_SCRIPT) {
            if (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Length: ' . filesize($file));
            readfile($file);
        } else {
            header('X-Sendfile: ' . $file);
        }
        exit;
    }
}
