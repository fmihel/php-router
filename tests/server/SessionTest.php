<?php

namespace fmihel\router\tests;

use fmihel\router\exceptions\AccessDenied;
use fmihel\router\exceptions\MethodIsNotDefined;
use fmihel\router\exceptions\NotConfigured;
use fmihel\router\session;

/** Тесты server/session.php (JWT, режимы header/cookie, CSRF, продление). */
class SessionTest extends RouterTestCase
{
    private const KEY    = 'test-secret-key-0123456789';
    private const SERVER = 'local';

    protected function setUp(): void
    {
        parent::setUp();
        session::$key                = self::KEY;
        session::$server             = self::SERVER;
        session::$expire             = 60 * 60;
        session::$tokenMode          = 'header';
        session::$enableGetAuthorize = false;
        session::$refresh            = false;
        session::$refreshThreshold   = 0.25;
        session::$refreshMaxAge      = 94608000;
        $this->callPrivate('reset');
    }

    private function callPrivate(string $method, array $args = [])
    {
        $ref = new \ReflectionMethod(session::class, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs(null, $args);
    }

    private function newToken(array $data = ['id' => 3, 'name' => 'tmp']): string
    {
        return (string) $this->callPrivate('createToken', [$data, time()]);
    }

    public function testNotConfiguredWhenKeyIsDefault(): void
    {
        session::$key = session::DEFAULT_KEY;

        $this->expectException(NotConfigured::class);
        $this->callPrivate('assertConfigured');
    }

    public function testAssertConfiguredAcceptsRealKey(): void
    {
        $this->callPrivate('assertConfigured');
        $this->assertTrue(true);
    }

    public function testAuthorizeByLoginAcceptsValidCredentials(): void
    {
        TestSession::authorizeByLogin('3', '3');

        $this->assertTrue(session::enable());
        $claims = session::claims();
        $this->assertSame(3, $claims['data']['id']);
        $this->assertGreaterThan(0, $claims['expiresIn']);
    }

    public function testAuthorizeByLoginRejectsBadCredentials(): void
    {
        $this->expectException(AccessDenied::class);
        TestSession::authorizeByLogin('3', 'wrong');
    }

    public function testAuthorizeByTokenRoundTrip(): void
    {
        TestSession::authorizeByLogin('3', '3');
        $token = $this->sessionToken();
        $this->assertNotEmpty($token);

        session::$enableGetAuthorize = false;
        $this->callPrivate('reset');

        session::authorizeByToken($token);

        $this->assertTrue(session::enable());
        $this->assertSame($token, $this->sessionToken());
    }

    public function testAuthorizeByTokenGarbageThrowsAccessDenied(): void
    {
        $this->expectException(AccessDenied::class);
        session::authorizeByToken('not-a-jwt');
    }

    public function testTokenIssuerMismatchRejected(): void
    {
        TestSession::authorizeByLogin('3', '3');
        $token = $this->sessionToken();

        session::$server = 'other-server';

        $this->expectException(AccessDenied::class);
        session::authorizeByToken($token);
    }

    public function testTokenModeCookieHidesTokenFromClient(): void
    {
        session::$tokenMode = 'cookie';
        TestSession::authorizeByLogin('3', '3');

        $this->assertTrue(session::isCookieMode());
        $this->assertTrue(session::enable());

        // tokenForClient в cookie-режиме не должен отдавать токен
        $ref = new \ReflectionMethod(session::class, 'tokenForClient');
        $ref->setAccessible(true);
        $this->assertNull($ref->invoke(null));
    }

    public function testAuthorizeFromRequestViaCookie(): void
    {
        session::$tokenMode            = 'cookie';
        $_SERVER['REQUEST_METHOD']     = 'GET';
        $_COOKIE[session::$cookieName] = $this->newToken();

        session::authorizeFromRequest();

        $this->assertTrue(session::enable());
    }

    public function testAuthorizeFromRequestWithoutTokenThrows(): void
    {
        session::$tokenMode        = 'header';
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $this->expectException(AccessDenied::class);
        session::authorizeFromRequest();
    }

    public function testCsrfRequiredForPostInCookieMode(): void
    {
        session::$tokenMode            = 'cookie';
        $_SERVER['REQUEST_METHOD']     = 'POST';
        $_COOKIE[session::$cookieName] = $this->newToken();
        // CSRF cookie/header отсутствуют
        $this->expectException(AccessDenied::class);
        session::authorizeFromRequest();
    }

    public function testCsrfMismatchThrows(): void
    {
        session::$tokenMode            = 'cookie';
        $_SERVER['REQUEST_METHOD']     = 'POST';
        $_COOKIE[session::$cookieName] = $this->newToken();
        $_COOKIE[session::$csrfCookie] = 'aaa';
        $_SERVER['HTTP_X_CSRF_TOKEN']  = 'bbb';

        $this->expectException(AccessDenied::class);
        session::authorizeFromRequest();
    }

    public function testRefreshIssuesNewTokenWhenBelowThreshold(): void
    {
        session::$refresh          = true;
        session::$refreshThreshold = 0.5; // продлевать при остатке <= 50%
        session::$expire           = 1;

        // Токен выпущен "вчера", т.е. остаток близок к истечению.
        $this->setStatic(session::class, 'tokenData', ['id' => 3, 'name' => 'tmp']);
        $this->setStatic(session::class, 'tokenFirstAt', time() - 86400 + 100);

        $payload = [
            'iss'  => self::SERVER,
            'iat'  => time() - 86400 + 100,
            'exp'  => time() + 100,
            'fat'  => time() - 86400 + 100,
            'data' => ['id' => 3, 'name' => 'tmp'],
        ];

        $this->callPrivate('maybeRefresh', [$payload]);

        $this->assertNotNull(session::refreshedToken());
    }

    public function testRefreshSkippedWhenLifetimeRemains(): void
    {
        session::$refresh          = true;
        session::$refreshThreshold = 0.25;
        $this->setStatic(session::class, 'tokenData', ['id' => 3, 'name' => 'tmp']);
        $this->setStatic(session::class, 'tokenFirstAt', time());

        $payload = [
            'iss'  => self::SERVER,
            'iat'  => time(),
            'exp'  => time() + 86400,
            'fat'  => time(),
            'data' => ['id' => 3, 'name' => 'tmp'],
        ];

        $this->callPrivate('maybeRefresh', [$payload]);

        $this->assertNull(session::refreshedToken());
    }

    public function testRefreshBlockedByMaxAge(): void
    {
        session::$refresh          = true;
        session::$refreshThreshold = 0.5;
        session::$refreshMaxAge    = 100; // секунд
        $this->setStatic(session::class, 'tokenData', ['id' => 3, 'name' => 'tmp']);
        // первый вход был давно — потолок достигнут
        $this->setStatic(session::class, 'tokenFirstAt', time() - 10_000);

        $payload = [
            'iss'  => self::SERVER,
            'iat'  => time() - 3600,
            'exp'  => time() + 100,
            'fat'  => time() - 10_000,
            'data' => ['id' => 3, 'name' => 'tmp'],
        ];

        $this->callPrivate('maybeRefresh', [$payload]);

        $this->assertNull(session::refreshedToken());
    }

    public function testTokenFromRequestBearerHeader(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc.def.ghi';

        $this->assertSame('abc.def.ghi', session::tokenFromRequest());
    }

    public function testTokenFromRequestGetHash(): void
    {
        session::$enableGetAuthorize = true;
        session::$getTokenHashVar    = 'tkn';
        // базовый session::hashToToken не реализован -> ожидаем MethodIsNotDefined
        $_GET['tkn'] = 'abcde';

        $this->expectException(MethodIsNotDefined::class);
        session::tokenFromRequest();
    }

    public function testTokenFromRequestGetHashResolvedBySubclass(): void
    {
        session::$enableGetAuthorize = true;
        session::$getTokenHashVar    = 'tkn';

        $token       = $this->newToken();
        $_GET['tkn'] = TestSession::tokenToHash($token);

        $this->assertSame($token, TestSession::tokenFromRequest());
    }

    public function testTokenFromRequestEmpty(): void
    {
        // tokenFromRequest() объявлен как ?string, поэтому отсутствие токена
        // в weak-режиме приводится к пустой строке.
        $this->assertFalse((bool) session::tokenFromRequest());
    }
}
