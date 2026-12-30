<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\DomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns every exception into the one error shape the API promises:
 *
 *   { "error": { "code": "validation_failed", "message": "...", "details": { ... } } }
 *
 * "code" is stable and meant for programs, "message" is for humans,
 * "details" only appears for validation errors (field => messages).
 */
final class ApiExceptionRenderer
{
    private const STATUS_CODES = [
        400 => ['bad_request', 'The request could not be understood.'],
        403 => ['forbidden', 'This action is not allowed.'],
        404 => ['not_found', 'The requested resource was not found.'],
        405 => ['method_not_allowed', 'This HTTP method is not supported here.'],
        429 => ['too_many_requests', 'Too many requests. Slow down and retry later.'],
    ];

    public function render(Throwable $exception, bool $debug = false): JsonResponse
    {
        $headers = [];
        $details = null;

        if ($exception instanceof ValidationException) {
            [$status, $code, $message] = [422, 'validation_failed', 'The given data was invalid.'];
            $details = $exception->errors();
        } elseif ($exception instanceof AuthenticationException) {
            [$status, $code, $message] = [401, 'unauthenticated', 'A valid API token is required.'];
        } elseif ($exception instanceof DomainException) {
            [$status, $code, $message] = [$exception->httpStatus(), $exception->errorCode(), $exception->getMessage()];
        } elseif ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            $headers = $exception->getHeaders();
            [$code, $message] = self::STATUS_CODES[$status] ?? [
                $status >= 500 ? 'server_error' : 'http_error',
                $exception->getMessage() !== '' ? $exception->getMessage() : 'The request failed.',
            ];
        } else {
            [$status, $code] = [500, 'server_error'];
            $message = $debug ? $exception->getMessage() : 'Something went wrong on our side.';
        }

        $error = ['code' => $code, 'message' => $message];

        if ($details !== null) {
            $error['details'] = $details;
        }

        return new JsonResponse(['error' => $error], $status, $headers);
    }
}
