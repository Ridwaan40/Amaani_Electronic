<?php
declare(strict_types=1);

final class ErpSecurity
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');

        $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function assertSameOrigin(): void
    {
        $requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            $origin = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        }

        if ($requestHost === '' || $origin === '') {
            throw new RuntimeException('Request origin could not be verified.');
        }

        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $originPort = parse_url($origin, PHP_URL_PORT);
        $requestHostName = preg_replace('/:\d+$/', '', $requestHost);
        $requestPort = parse_url('//' . $requestHost, PHP_URL_PORT);
        $originScheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        $requestScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $originEffectivePort = $originPort ?? ($originScheme === 'https' ? 443 : 80);
        $requestEffectivePort = $requestPort ?? ($requestScheme === 'https' ? 443 : 80);

        if (
            $originHost === ''
            || $originHost !== $requestHostName
            || $originEffectivePort !== $requestEffectivePort
        ) {
            throw new RuntimeException('Cross-origin request rejected.');
        }

        if ($originScheme !== '' && $originScheme !== $requestScheme) {
            throw new RuntimeException('Cross-origin request rejected.');
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrfToken(mixed $token): void
    {
        if (
            !is_string($token)
            || empty($_SESSION['csrf_token'])
            || !hash_equals((string) $_SESSION['csrf_token'], $token)
        ) {
            throw new RuntimeException('Your form session expired. Reload the page and try again.');
        }
    }

    public static function jsonResponse(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
