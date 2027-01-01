<?php

declare(strict_types=1);

namespace WaffleTests\Commons\ErrorHandler\Middleware;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Waffle\Commons\Contracts\ErrorHandler\ErrorRendererInterface;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use WaffleTests\Commons\ErrorHandler\Helper\RecordingLogger;

#[CoversClass(ErrorHandlerMiddleware::class)]
#[AllowMockObjectsWithoutExpectations]
final class ErrorHandlerMiddlewareTest extends TestCase
{
    public function testProcessReturnsResponseFromHandlerOnSuccess(): void
    {
        $renderer = $this->createMock(ErrorRendererInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $response = $this->createStub(ResponseInterface::class);

        $handler->expects($this->once())->method('handle')->with($request)->willReturn($response);

        $renderer->expects($this->never())->method('render');

        $middleware = new ErrorHandlerMiddleware($renderer);
        $result = $middleware->process($request, $handler);

        static::assertSame($response, $result);
    }

    public function testProcessCatchesExceptionAndDelegatesToRenderer(): void
    {
        $renderer = $this->createMock(ErrorRendererInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $response = $this->createStub(ResponseInterface::class);
        $exception = new RuntimeException('Test Exception');

        $handler->expects($this->once())->method('handle')->with($request)->willThrowException($exception);

        $renderer->expects($this->once())->method('render')->with($exception, $request)->willReturn($response);

        $middleware = new ErrorHandlerMiddleware($renderer);
        $result = $middleware->process($request, $handler);

        static::assertSame($response, $result);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function serverFaultStatuses(): iterable
    {
        yield 'internal server error' => [500];
        yield 'bad gateway' => [502];
        yield 'service unavailable' => [503];
    }

    #[DataProvider('serverFaultStatuses')]
    public function testServerFaultIsLoggedAsCriticalWithTheStackTrace(int $status): void
    {
        $logger = new RecordingLogger();
        $exception = new RuntimeException('Database unreachable');

        $this->process($exception, $this->renderedWith($status), $logger);

        static::assertCount(1, $logger->records);
        $record = $logger->records[0];
        static::assertSame(LogLevel::CRITICAL, $record['level']);
        static::assertSame('Database unreachable', $record['message']);
        static::assertSame($status, $record['context']['status']);
        static::assertSame(RuntimeException::class, $record['context']['exception']);
        static::assertArrayHasKey('trace', $record['context']);
        static::assertIsString($record['context']['trace']);
        static::assertNotSame('', $record['context']['trace']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function clientErrorStatuses(): iterable
    {
        yield 'bad request' => [400];
        yield 'forbidden' => [403];
        yield 'not found' => [404];
        yield 'unprocessable content' => [422];
        yield 'last client status' => [499];
    }

    #[DataProvider('clientErrorStatuses')]
    public function testClientErrorIsLoggedAsNoticeWithoutTheStackTrace(int $status): void
    {
        $logger = new RecordingLogger();
        $exception = new RuntimeException('No route for /wp-login.php');

        $this->process($exception, $this->renderedWith($status), $logger);

        static::assertCount(1, $logger->records);
        $record = $logger->records[0];
        static::assertSame(LogLevel::NOTICE, $record['level']);
        static::assertSame('No route for /wp-login.php', $record['message']);
        static::assertSame($status, $record['context']['status']);
        static::assertSame(RuntimeException::class, $record['context']['exception']);
        static::assertArrayNotHasKey('trace', $record['context']);
    }

    public function testRendererFailureStillLogsTheOriginalFaultAndPropagates(): void
    {
        $logger = new RecordingLogger();
        $original = new RuntimeException('Original fault');
        $renderingFailure = new RuntimeException('Renderer broke');

        $renderer = $this->createStub(ErrorRendererInterface::class);
        $renderer->method('render')->willThrowException($renderingFailure);

        try {
            $this->process($original, $renderer, $logger);
            static::fail('The rendering failure must propagate.');
        } catch (RuntimeException $caught) {
            static::assertSame($renderingFailure, $caught);
        }

        static::assertCount(1, $logger->records);
        $record = $logger->records[0];
        static::assertSame(LogLevel::CRITICAL, $record['level']);
        static::assertSame('Original fault', $record['message']);
        static::assertSame(500, $record['context']['status']);
        static::assertArrayHasKey('trace', $record['context']);
    }

    private function renderedWith(int $status): ErrorRendererInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);

        $renderer = $this->createStub(ErrorRendererInterface::class);
        $renderer->method('render')->willReturn($response);

        return $renderer;
    }

    private function process(
        RuntimeException $exception,
        ErrorRendererInterface $renderer,
        RecordingLogger $logger,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException($exception);

        $middleware = new ErrorHandlerMiddleware($renderer, $logger);

        return $middleware->process($request ?? $this->createStub(ServerRequestInterface::class), $handler);
    }

    /**
     * A request whose URI prints Basic credentials and a token, as `(string) $uri` would.
     */
    private function requestWithSecrets(): ServerRequestInterface
    {
        $uri = $this->createConfiguredStub(UriInterface::class, [
            'getPath' => '/account',
            'getQuery' => 'token=abc123&page=2',
            '__toString' => 'https://alice:s3cret@app.example/account?token=abc123&page=2',
        ]);

        return $this->createConfiguredStub(ServerRequestInterface::class, ['getUri' => $uri, 'getMethod' => 'GET']);
    }

    /**
     * S-A01-01: a 5xx and a 4xx log line record the path and the query's names only, never the user-info or a
     * query value.
     *
     * @return iterable<string, array{int}>
     */
    public static function loggedStatuses(): iterable
    {
        yield 'a server fault' => [500];
        yield 'a client error' => [404];
    }

    #[DataProvider('loggedStatuses')]
    public function testTheLoggedUriHoldsNoCredentialAndNoQueryValue(int $status): void
    {
        $logger = new RecordingLogger();

        $this->process(new RuntimeException('x'), $this->renderedWith($status), $logger, $this->requestWithSecrets());

        static::assertSame('/account?token=…&page=…', $logger->records[0]['context']['uri'] ?? null);
    }

    /**
     * S-A09-04: a 5xx entry records each cause of the chain (class, message, file, line), bounded.
     */
    public function testServerFaultLogsThePreviousChainBounded(): void
    {
        $logger = new RecordingLogger();
        $cause = new \LogicException('SQLSTATE[08006] connection refused');
        $chain = $cause;
        for ($i = 0; $i < 7; $i++) {
            $chain = new RuntimeException('wrap ' . $i, 0, $chain);
        }
        $exception = new RuntimeException('Database unreachable', 0, $chain);

        $this->process($exception, $this->renderedWith(500), $logger);

        $previous = $logger->records[0]['context']['previous'] ?? null;
        static::assertIsArray($previous);
        static::assertCount(5, $previous);
        static::assertSame(
            [
                'class' => RuntimeException::class,
                'message' => 'wrap 6',
                'file' => $chain->getFile(),
                'line' => $chain->getLine(),
            ],
            $previous[0],
        );
    }

    public function testServerFaultLogsTheRootCause(): void
    {
        $logger = new RecordingLogger();
        $cause = new \LogicException('SQLSTATE[08006] connection refused');

        $this->process(new RuntimeException('Database unreachable', 0, $cause), $this->renderedWith(503), $logger);

        static::assertSame(
            [[
                'class' => \LogicException::class,
                'message' => 'SQLSTATE[08006] connection refused',
                'file' => $cause->getFile(),
                'line' => $cause->getLine(),
            ]],
            $logger->records[0]['context']['previous'] ?? null,
        );
    }

    /**
     * S-A09-04: a 4xx entry records the classes of the chain, without their messages.
     */
    public function testClientErrorLogsThePreviousClasses(): void
    {
        $logger = new RecordingLogger();
        $exception = new RuntimeException('Invalid payload', 0, new \JsonException('Syntax error'));

        $this->process($exception, $this->renderedWith(400), $logger);

        static::assertSame([\JsonException::class], $logger->records[0]['context']['previous'] ?? null);
    }

    public function testAnExceptionWithoutCauseLogsAnEmptyChain(): void
    {
        $logger = new RecordingLogger();

        $this->process(new RuntimeException('x'), $this->renderedWith(500), $logger);
        $this->process(new RuntimeException('x'), $this->renderedWith(404), $logger);

        static::assertSame([], $logger->records[0]['context']['previous'] ?? null);
        static::assertSame([], $logger->records[1]['context']['previous'] ?? null);
    }
}
