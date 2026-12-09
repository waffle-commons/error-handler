<?php

declare(strict_types=1);

namespace WaffleTests\Commons\ErrorHandler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;

/**
 * M-console-ops-09: the error path never throws on a message that is not valid UTF-8, and every status the
 * renderer can emit has a meaningful title.
 */
#[CoversClass(JsonErrorRenderer::class)]
final class JsonErrorRendererEncodingTest extends TestCase
{
    private string $body = '';

    public function testInvalidUtf8InTheMessageIsSubstitutedInsteadOfThrowing(): void
    {
        $this->renderer(debug: true)->render(new RuntimeException("bad \xff value"), $this->request());

        $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        static::assertIsArray($decoded);
        static::assertSame("bad \u{FFFD} value", $decoded['detail'] ?? null);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function titles(): iterable
    {
        yield 'conflict' => [409, 'Conflict'];
        yield 'too many requests' => [429, 'Too Many Requests'];
        yield 'service unavailable' => [503, 'Service Unavailable'];
        yield 'an unlisted client status' => [499, 'Client Error'];
        yield 'an unlisted server status' => [599, 'Server Error'];
    }

    #[DataProvider('titles')]
    public function testEveryStatusHasATitle(int $status, string $title): void
    {
        $this->renderer(debug: false)->render(new RuntimeException('x', $status), $this->request());

        $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        static::assertIsArray($decoded);
        static::assertSame($title, $decoded['title'] ?? null);
    }

    private function renderer(bool $debug): JsonErrorRenderer
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream
            ->method('write')
            ->willReturnCallback(function (string $data): int {
                $this->body .= $data;

                return strlen($data);
            });

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getBody')->willReturn($stream);
        $response->method('withHeader')->willReturnSelf();

        $factory = $this->createStub(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willReturn($response);

        return new JsonErrorRenderer($factory, $debug);
    }

    private function request(): ServerRequestInterface
    {
        $uri = $this->createConfiguredStub(UriInterface::class, ['getPath' => '/x']);

        return $this->createConfiguredStub(ServerRequestInterface::class, ['getUri' => $uri]);
    }
}
