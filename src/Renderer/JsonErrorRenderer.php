<?php

declare(strict_types=1);

namespace Waffle\Commons\ErrorHandler\Renderer;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationChallengeExceptionInterface;
use Waffle\Commons\Contracts\ErrorHandler\ErrorRendererInterface;
use Waffle\Commons\Contracts\Exception\Validation\ValidationExceptionInterface;
use Waffle\Commons\Contracts\Routing\Exception\MethodNotAllowedExceptionInterface;
use Waffle\Commons\Contracts\Routing\Exception\RouteNotFoundExceptionInterface;

/**
 * Renders exceptions as JSON following RFC 7807 "Problem Details for HTTP APIs".
 */
final readonly class JsonErrorRenderer implements ErrorRendererInterface
{
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private bool $debug = false,
    ) {}

    #[\Override]
    public function render(Throwable $e, ServerRequestInterface $request): ResponseInterface
    {
        $status = $this->determineStatusCode($e);
        $response = $this->responseFactory->createResponse($status);

        // LEAK-03: mask every exception message by default — only the RFC-7807
        // title is client-safe. Surface the real message ONLY in debug, or for an
        // allow-list of client-safe exception types (validation field errors,
        // route-not-found, method-not-allowed), regardless of status. This stops a
        // 403 SecurityException leaking the controller FQCN/method in production.
        $clientSafe =
            $e instanceof ValidationExceptionInterface
            || $e instanceof RouteNotFoundExceptionInterface
            || $e instanceof MethodNotAllowedExceptionInterface;

        $payload = [
            'type' => 'about:blank', // Should be a URI to documentation in a real app
            'title' => $this->getTitleForStatus($status),
            'status' => $status,
            'detail' => $this->debug || $clientSafe ? $e->getMessage() : $this->getTitleForStatus($status),
            'instance' => $request->getUri()->getPath(),
        ];

        // Validation errors carry an optional field name (RFC-011): surface it for clients.
        if ($e instanceof ValidationExceptionInterface) {
            $field = $e->getField();
            if ($field !== null) {
                $payload['field'] = $field;
            }
        }

        // Security: Only expose trace in debug mode
        if ($this->debug) {
            $payload['trace'] = explode("\n", $e->getTraceAsString());
            $payload['file'] = $e->getFile();
            $payload['line'] = $e->getLine();
        }

        // A message or trace that is not valid UTF-8 must not make the error path itself throw:
        // each invalid byte becomes U+FFFD instead.
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        $response->getBody()->write($json);
        $response->getBody()->rewind();

        $response = $response->withHeader('Content-Type', 'application/problem+json');

        if ($e instanceof MethodNotAllowedExceptionInterface) {
            // Inject the Allow header (RFC 7231 §7.4.1) listing the allowed methods,
            // comma-separated (e.g. "Allow: GET, POST"). Guard against an empty list so
            // a malformed, value-less Allow header is never emitted on the response.
            $allowedMethods = $e->getAllowedMethods();
            if ($allowedMethods !== []) {
                $response = $response->withHeader('Allow', implode(', ', $allowedMethods));
            }
        }

        if ($e instanceof AuthenticationChallengeExceptionInterface) {
            // RFC 9110 §11.6.1: a 401 sends its scheme's challenge (FRZ-03 §10.5); the status stays the exception
            // code. The contract promises a non-empty value without CR or LF; one that breaks it is not sent, so the
            // error path never throws on a header PSR-7 refuses.
            $challenge = $e->challenge();
            if ($challenge !== '' && strpbrk($challenge, "\r\n") === false) {
                $response = $response->withHeader('WWW-Authenticate', $challenge);
            }
        }

        return $response;
    }

    private function determineStatusCode(Throwable $e): int
    {
        // Validation failures take precedence over the code-based heuristic so a thrown
        // ValidationException is always surfaced as 422, regardless of any custom code.
        if ($e instanceof ValidationExceptionInterface) {
            return 422;
        }

        $code = $e->getCode();

        // If the exception code is a valid HTTP error status, use it.
        if (is_int($code) && $code >= 400 && $code < 600) {
            return $code;
        }

        // Map specific exceptions to their corresponding HTTP status codes
        if ($e instanceof RouteNotFoundExceptionInterface) {
            return 404;
        }

        if ($e instanceof MethodNotAllowedExceptionInterface) {
            return 405;
        }

        if ($e instanceof \InvalidArgumentException) {
            return 400;
        }

        // Default to 500 Internal Server Error
        return 500;
    }

    /**
     * The reason phrase of the status, as RFC 9110 and the IANA registry give it; a status without one falls
     * back to its class title.
     */
    private function getTitleForStatus(int $status): string
    {
        return match ($status) {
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
            default => $status >= 500 ? 'Server Error' : 'Client Error',
        };
    }
}
