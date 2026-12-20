<?php

declare(strict_types=1);

namespace NeneContact\Tests\Http;

use Nene2\Error\ProblemDetailsResponseFactory;
use NeneContact\Http\RequestBodyCapMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RequestBodyCapMiddlewareTest extends TestCase
{
    private function statusFor(string $method, string $path, int $contentLength): int
    {
        $psr17 = new Psr17Factory();
        $middleware = new RequestBodyCapMiddleware(new ProblemDetailsResponseFactory($psr17, $psr17), $psr17);

        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };

        $request = (new ServerRequest($method, $path))->withHeader('Content-Length', (string) $contentLength);

        return $middleware->process($request, $handler)->getStatusCode();
    }

    public function test_json_routes_stay_at_64_kib(): void
    {
        self::assertSame(204, $this->statusFor('POST', '/public/forms/k/submissions', 64 * 1024));
        self::assertSame(413, $this->statusFor('POST', '/public/forms/k/submissions', 64 * 1024 + 1));
        self::assertSame(413, $this->statusFor('PUT', '/admin/contact-forms/1', 5 * 1024 * 1024));
    }

    public function test_attachment_upload_has_its_own_cap(): void
    {
        self::assertSame(204, $this->statusFor('POST', '/public/forms/k/attachments', 40 * 1024 * 1024));
        self::assertSame(204, $this->statusFor('POST', '/public/forms/k/attachments', RequestBodyCapMiddleware::ATTACHMENT_BYTES));
        self::assertSame(413, $this->statusFor('POST', '/public/forms/k/attachments', RequestBodyCapMiddleware::ATTACHMENT_BYTES + 1));
    }

    public function test_media_upload_has_its_own_cap(): void
    {
        self::assertSame(204, $this->statusFor('POST', '/admin/media', 5 * 1024 * 1024));
        self::assertSame(413, $this->statusFor('POST', '/admin/media', RequestBodyCapMiddleware::MEDIA_BYTES + 1));
    }

    public function test_upload_cap_does_not_leak_to_neighbouring_routes(): void
    {
        self::assertSame(413, $this->statusFor('POST', '/public/forms/k/attachments/extra', 1024 * 1024));
        self::assertSame(413, $this->statusFor('DELETE', '/admin/media', 1024 * 1024));
        self::assertSame(413, $this->statusFor('POST', '/admin/media/3', 1024 * 1024));
    }

    public function test_global_ceiling_covers_the_largest_cap(): void
    {
        self::assertSame(RequestBodyCapMiddleware::ATTACHMENT_BYTES, RequestBodyCapMiddleware::CEILING);
        self::assertGreaterThan(RequestBodyCapMiddleware::MEDIA_BYTES, RequestBodyCapMiddleware::CEILING);
    }
}
