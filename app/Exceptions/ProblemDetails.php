<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * RFC 7807 "application/problem+json" hata gövdesi üreticisi.
 *
 * ÖNEMLİ — KAPSAM: Bu format YALNIZCA gerçek JSON API isteklerine
 * (/api/v1/*) uygulanır. Inertia istekleri (X-Inertia başlığı taşıyanlar) ve
 * klasik web istekleri Laravel'in varsayılan davranışında bırakılır; çünkü
 * Inertia kendi hata protokolünü bekler (validation için 302 + session
 * errors, sürüm uyuşmazlığı için 409, vb.). Bu ayrım bozulursa arayüzdeki
 * hata gösterimi tamamen kırılır.
 */
final class ProblemDetails
{
    /**
     * Sürümlenmiş JSON API'nin yol öneki.
     */
    public const API_PREFIX = 'api/v1/*';

    /**
     * HTTP durum kodu -> problem "type" URI eşlemesi (RFC 9110 / RFC 6585).
     *
     * @var array<int, string>
     */
    private const TYPES = [
        400 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.1',
        401 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.2',
        403 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.4',
        404 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.5',
        405 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.6',
        409 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.10',
        422 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.5.21',
        429 => 'https://datatracker.ietf.org/doc/html/rfc6585#section-4',
        500 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.6.1',
        502 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.6.3',
        503 => 'https://datatracker.ietf.org/doc/html/rfc9110#section-15.6.4',
    ];

    /**
     * @var array<int, string>
     */
    private const TITLES = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        419 => 'Page Expired',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
    ];

    /**
     * İstek RFC 7807 ile yanıtlanmalı mı?
     *
     * İki koşul birden aranır:
     *  1. Yol sürümlenmiş JSON API'ye ait (/api/v1/*),
     *  2. İstek bir Inertia isteği DEĞİL (X-Inertia başlığı yok).
     *
     * (2) tek başına yeterli görünse de bilinçli olarak korunuyor: ileride
     * bir Inertia ziyareti bu önekle yapılırsa hata protokolü bozulmasın.
     */
    public static function appliesTo(Request $request): bool
    {
        if ($request->hasHeader('X-Inertia')) {
            return false;
        }

        return $request->is(self::API_PREFIX);
    }

    /**
     * Fırlatılan istisnayı problem+json yanıtına çevirir.
     */
    public static function fromThrowable(Throwable $e, Request $request): JsonResponse
    {
        if ($e instanceof ValidationException) {
            return self::make(
                422,
                'The given data was invalid.',
                $request,
                ['errors' => $e->errors()],
            );
        }

        if ($e instanceof AuthenticationException) {
            return self::make(401, 'Unauthenticated.', $request);
        }

        if ($e instanceof AuthorizationException) {
            return self::make(403, $e->getMessage() ?: 'This action is unauthorized.', $request);
        }

        if ($e instanceof ModelNotFoundException) {
            return self::make(404, 'The requested resource does not exist.', $request);
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return self::make(
                $status,
                self::safeDetail($status, $e->getMessage()),
                $request,
                [],
                $e->getHeaders(),
            );
        }

        // Beklenmeyen (HttpException olmayan) hatalar: mesaj yalnızca debug
        // modunda gösterilir, aksi halde iç detay dışarı sızmaz.
        return self::make(
            500,
            config('app.debug') === true && $e->getMessage() !== ''
                ? $e->getMessage()
                : 'An unexpected error occurred.',
            $request,
        );
    }

    /**
     * Beklenmeyen sunucu hatalarında istisna mesajının dışarı sızmasını
     * engeller. HttpException'lar geliştirici tarafından bilinçli yazıldığı
     * için mesajları korunur; 5xx tarafında boş mesaj genel metne düşer.
     */
    private static function safeDetail(int $status, string $message): string
    {
        if ($message !== '') {
            return $message;
        }

        return self::TITLES[$status] ?? 'An unexpected error occurred.';
    }

    /**
     * @param  array<string, mixed>  $extensions
     * @param  array<string, string>  $headers
     */
    private static function make(
        int $status,
        string $detail,
        Request $request,
        array $extensions = [],
        array $headers = [],
    ): JsonResponse {
        $body = array_merge([
            'type' => self::TYPES[$status] ?? 'about:blank',
            'title' => self::TITLES[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
            'instance' => '/'.ltrim($request->path(), '/'),
        ], $extensions);

        $response = new JsonResponse($body, $status, $headers);
        $response->headers->set('Content-Type', 'application/problem+json');

        return $response;
    }
}
