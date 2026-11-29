<?php

declare(strict_types=1);

namespace Noas\Http;

use Noas\Validation\ValidationException;
use Throwable;

final readonly class ProblemDetails
{
    public static function fromException(Throwable $error): Response
    {
        $status = $error->getCode();
        $status = $status >= 400 && $status < 600 ? $status : 500;
        $problem = [
            'type' => 'about:blank',
            'title' => match ($status) {
                400 => 'Bad Request',
                401 => 'Unauthorized',
                402 => 'Payment Required',
                403 => 'Forbidden',
                404 => 'Not Found',
                405 => 'Method Not Allowed',
                406 => 'Not Acceptable',
                407 => 'Proxy Authentication Required',
                408 => 'Request Timeout',
                409 => 'Conflict',
                410 => 'Gone',
                411 => 'Length Required',
                412 => 'Precondition Failed',
                413 => 'Content Too Large',
                414 => 'URI Too Long',
                415 => 'Unsupported Media Type',
                416 => 'Range Not Satisfiable',
                417 => 'Expectation Failed',
                421 => 'Misdirected Request',
                422 => 'Unprocessable Content',
                423 => 'Locked',
                424 => 'Failed Dependency',
                425 => 'Too Early',
                426 => 'Upgrade Required',
                428 => 'Precondition Required',
                429 => 'Too Many Requests',
                431 => 'Request Header Fields Too Large',
                451 => 'Unavailable For Legal Reasons',
                500 => 'Internal Server Error',
                501 => 'Not Implemented',
                502 => 'Bad Gateway',
                503 => 'Service Unavailable',
                504 => 'Gateway Timeout',
                505 => 'HTTP Version Not Supported',
                506 => 'Variant Also Negotiates',
                507 => 'Insufficient Storage',
                508 => 'Loop Detected',
                510 => 'Not Extended',
                511 => 'Network Authentication Required',
                default => $status < 500 ? 'Client Error' : 'Server Error',
            },
            'status' => $status,
            'detail' => $status < 500 ? $error->getMessage() : 'An unexpected server error occurred.',
        ];
        if ($status >= 500) {
            error_log((string) $error);
        }
        if ($error instanceof ValidationException) {
            $problem['errors'] = $error->errors;
        }
        return Response::json($problem, $status, ['Content-Type' => 'application/problem+json']);
    }
}
