<?php

declare(strict_types=1);

namespace WaffleTests\Commons\ErrorHandler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;
use Waffle\Commons\Contracts\Auth\Exception\AuthenticationChallengeExceptionInterface;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;

/**
 * A 401 carries its scheme's challenge in `WWW-Authenticate` (RFC 9110 §11.6.1, FRZ-03 §10.5); a failure without one,
 * such as an anonymous voter denial (403), sends none.
 */
#[CoversClass(JsonErrorRenderer::class)]
final class JsonErrorRendererChallengeTest extends TestCase
{
    /** @var array<string, string> */
    private array $headers = [];

    private int $status = 0;

    public function testAChallengedFailureSendsItsChallenge(): void
    {
        $this->render(self::challenged('Bearer realm="api", error="invalid_token"'));

        static::assertSame('Bearer realm="api", error="invalid_token"', $this->headers['WWW-Authenticate'] ?? null);
        static::assertSame(401, $this->status);
    }

    public function testAFailureWithoutAChallengeSendsNone(): void
    {
        $this->render(new RuntimeException('Access refused.', 403));

        static::assertArrayNotHasKey('WWW-Authenticate', $this->headers);
        static::assertSame(403, $this->status);
    }

    public function testAChallengeAHeaderCannotCarryIsNotSent(): void
    {
        // The contract promises no CR or LF; the renderer still never lets one reach a header.
        $this->render(self::challenged("Basic realm=\"api\"\r\nSet-Cookie: x=1"));

        static::assertArrayNotHasKey('WWW-Authenticate', $this->headers);
        static::assertSame(401, $this->status);
    }

    private static function challenged(string $challenge): AuthenticationChallengeExceptionInterface
    {
        return new class($challenge) extends RuntimeException implements AuthenticationChallengeExceptionInterface {
            public function __construct(
                private readonly string $value,
            ) {
                parent::__construct('Invalid token.', 401);
            }

            #[\Override]
            public function challenge(): string
            {
                return $this->value;
            }
        };
    }

    private function render(Throwable $e): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getBody')->willReturn($this->createStub(StreamInterface::class));
        $response
            ->method('withHeader')
            ->willReturnCallback(function (string $name, string $value) use ($response): ResponseInterface {
                $this->headers[$name] = $value;

                return $response;
            });

        $factory = $this->createStub(ResponseFactoryInterface::class);
        $factory
            ->method('createResponse')
            ->willReturnCallback(function (int $status) use ($response): ResponseInterface {
                $this->status = $status;

                return $response;
            });

        $uri = $this->createConfiguredStub(UriInterface::class, ['getPath' => '/x']);
        new JsonErrorRenderer($factory)->render($e, $this->createConfiguredStub(ServerRequestInterface::class, [
            'getUri' => $uri,
        ]));
    }
}
