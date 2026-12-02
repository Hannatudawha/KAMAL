<?php
declare(strict_types=1);

namespace App\Core;

/** Request/response helpers for the JSON REST API. */
final class Http
{
    private static ?array $body = null;

    public static function json($data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function error(HttpException $e): void
    {
        $body = ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
        if ($e->details) {
            $body['error']['fields'] = $e->details;
        }
        self::json($body, $e->status);
    }

    /** Decoded JSON body (or form body as fallback). */
    public static function body(): array
    {
        if (self::$body === null) {
            $raw = file_get_contents('php://input') ?: '';
            $type = $_SERVER['CONTENT_TYPE'] ?? '';
            if (str_contains($type, 'application/json')) {
                $decoded = $raw === '' ? [] : json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new HttpException(400, 'Request body must be valid JSON.', 'bad_json');
                }
                self::$body = $decoded;
            } else {
                self::$body = $_POST;
            }
        }
        return self::$body;
    }

    public static function query(string $key, $default = null)
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }
}
