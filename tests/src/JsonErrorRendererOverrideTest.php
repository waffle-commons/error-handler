<?php

declare(strict_types=1);

namespace WaffleTests\Commons\ErrorHandler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;

/**
 * M-console-ops-03: `render()` implements `ErrorRendererInterface::render()`, so it carries `#[\Override]`
 * (AGENTS.md section 1): renaming the interface method then fails loudly instead of leaving a dead method.
 */
#[CoversClass(JsonErrorRenderer::class)]
final class JsonErrorRendererOverrideTest extends TestCase
{
    public function testRenderIsMarkedAsAnOverride(): void
    {
        $method = new ReflectionMethod(JsonErrorRenderer::class, 'render');

        static::assertCount(1, $method->getAttributes(\Override::class));
    }
}
