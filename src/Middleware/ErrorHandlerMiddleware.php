<?php

declare(strict_types=1);

namespace Waffle\Commons\ErrorHandler\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Waffle\Commons\Contracts\ErrorHandler\ErrorRendererInterface;
use Waffle\Commons\Utils\Http\LoggedRequestTarget;

/**
 * Catches all exceptions thrown by subsequent middlewares and renders them using the configured renderer.
 * This middleware should be the very first one in the stack.
 *
 * The log severity follows the status the client actually receives. A server fault (5xx) is logged at
 * `critical` with the full stack trace. A client error (4xx — validation, unknown route, wrong method,
 * denied access) is an expected event: it is logged at `notice`, without the trace. Logging every client
 * error at `critical` with a trace let any client grow the log at will and made alerting on `critical`
 * meaningless.
 */
final readonly class ErrorHandlerMiddleware implements MiddlewareInterface
{
    /** The first server-fault status: from here up, the entry is `critical` and carries the trace. */
    private const int SERVER_ERROR = 500;

    /** How many links of the `getPrevious()` chain an entry records: a cycle or a deep wrap cannot grow it. */
    private const int MAX_PREVIOUS = 5;

    private LoggerInterface $logger;

    public function __construct(
        private ErrorRendererInterface $renderer,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            // Execute the rest of the application
            return $handler->handle($request);
        } catch (Throwable $e) {
            // Catch ANY error/exception and delegate rendering
            return $this->renderAndLog($e, $request);
        }
    }

    /**
     * Renders first, because the rendered status decides how loud the log entry is. If the renderer
     * itself fails, the original fault is still logged as a server fault before that failure propagates.
     */
    private function renderAndLog(Throwable $e, ServerRequestInterface $request): ResponseInterface
    {
        $rendered = false;

        try {
            $response = $this->renderer->render($e, $request);
            $rendered = true;
        } finally {
            if (!$rendered) {
                $this->logServerFault($e, $request, self::SERVER_ERROR);
            }
        }

        $status = $response->getStatusCode();
        if ($status >= self::SERVER_ERROR) {
            $this->logServerFault($e, $request, $status);
        } else {
            $this->logClientError($e, $request, $status);
        }

        return $response;
    }

    private function logServerFault(Throwable $e, ServerRequestInterface $request, int $status): void
    {
        $this->logger->critical(message: $e->getMessage(), context: [
            'exception' => get_class($e),
            'status' => $status,
            // OBS-02: full stack trace for server-side forensics — logged ONLY,
            // never serialised into the client response (LEAK-03 masks the client).
            'trace' => $e->getTraceAsString(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            // S-A09-04: the causes the outer exception wraps, which its trace and message do not carry.
            'previous' => array_map(static fn(Throwable $cause): array => [
                'class' => get_class($cause),
                'message' => $cause->getMessage(),
                'file' => $cause->getFile(),
                'line' => $cause->getLine(),
            ], $this->previousChain($e)),
            'method' => $request->getMethod(),
            // The path and the query's names only (S-A01-01): `(string) $uri` prints the user-info, and a value may be a token.
            'uri' => LoggedRequestTarget::of($request->getUri()->getPath(), $request->getUri()->getQuery()),
        ]);
    }

    private function logClientError(Throwable $e, ServerRequestInterface $request, int $status): void
    {
        $this->logger->notice(message: $e->getMessage(), context: [
            'exception' => get_class($e),
            'status' => $status,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            // S-A09-04: the classes of the wrapped causes only, so a client error stays a short entry.
            'previous' => array_map(static fn(Throwable $cause): string => get_class($cause), $this->previousChain($e)),
            'method' => $request->getMethod(),
            // The path and the query's names only (S-A01-01): `(string) $uri` prints the user-info, and a value may be a token.
            'uri' => LoggedRequestTarget::of($request->getUri()->getPath(), $request->getUri()->getQuery()),
        ]);
    }

    /**
     * The causes `$e` wraps, outermost first, at most {@see self::MAX_PREVIOUS} of them.
     *
     * @return list<Throwable>
     */
    private function previousChain(Throwable $e): array
    {
        $chain = [];
        $cause = $e->getPrevious();
        while ($cause !== null && count($chain) < self::MAX_PREVIOUS) {
            $chain[] = $cause;
            $cause = $cause->getPrevious();
        }

        return $chain;
    }
}
