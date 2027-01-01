<?php

declare(strict_types=1);

namespace WaffleTests\Commons\ErrorHandler;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;

#[CoversClass(JsonErrorRenderer::class)]
#[AllowMockObjectsWithoutExpectations]
class JsonErrorRendererCoverageTest extends TestCase
{
    #[DataProvider('statusCodeProvider')]
    public function testGetTitleForStatus(int $statusCode, string $expectedTitle): void
    {
        // Reflection check or just mock exceptions that map to these?
        // determineStatusCode is private.
        // But render() calls it.
        // And render calls getTitleForStatus(status).
        // BUT determining status is hard-coded for specific exceptions currently.
        // 400: InvalidArgumentException
        // 404: RouteNotFoundExceptionInterface
        // 500: others

        // I can't currently trigger 401, 403, 405 because `determineStatusCode` doesn't support them yet.
        // However, I can use reflection to test private `getTitleForStatus` or mock `determineStatusCode`?
        // No, I can't mock private method of class under test.
        // I can use Reflection to invoke private method `getTitleForStatus`.

        $renderer = new JsonErrorRenderer($this->createMock(ResponseFactoryInterface::class));
        $reflection = new \ReflectionClass($renderer);
        $method = $reflection->getMethod('getTitleForStatus');
        // $method->setAccessible(true); // Deprecated in PHP 8.5, no longer needed.

        $title = $method->invoke($renderer, $statusCode);
        static::assertEquals($expectedTitle, $title);
    }

    public static function statusCodeProvider(): array
    {
        return [
            [400, 'Bad Request'],
            [401, 'Unauthorized'],
            [402, 'Payment Required'],
            [403, 'Forbidden'],
            [404, 'Not Found'],
            [405, 'Method Not Allowed'],
            [406, 'Not Acceptable'],
            [407, 'Proxy Authentication Required'],
            [408, 'Request Timeout'],
            [409, 'Conflict'],
            [410, 'Gone'],
            [411, 'Length Required'],
            [412, 'Precondition Failed'],
            [413, 'Content Too Large'],
            [414, 'URI Too Long'],
            [415, 'Unsupported Media Type'],
            [416, 'Range Not Satisfiable'],
            [417, 'Expectation Failed'],
            [421, 'Misdirected Request'],
            [422, 'Unprocessable Content'],
            [423, 'Locked'],
            [424, 'Failed Dependency'],
            [425, 'Too Early'],
            [426, 'Upgrade Required'],
            [428, 'Precondition Required'],
            [429, 'Too Many Requests'],
            [431, 'Request Header Fields Too Large'],
            [451, 'Unavailable For Legal Reasons'],
            [500, 'Internal Server Error'],
            [501, 'Not Implemented'],
            [502, 'Bad Gateway'],
            [503, 'Service Unavailable'],
            [504, 'Gateway Timeout'],
            [505, 'HTTP Version Not Supported'],
            [506, 'Variant Also Negotiates'],
            [507, 'Insufficient Storage'],
            [508, 'Loop Detected'],
            [510, 'Not Extended'],
            [511, 'Network Authentication Required'],
            [418, 'Client Error'], // Default case: the class title
            [599, 'Server Error'], // Default case: the class title
        ];
    }
}
