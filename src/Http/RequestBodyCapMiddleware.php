<?php

declare(strict_types=1);

namespace NeneContact\Http;

use Nene2\Error\ProblemDetailsResponseFactory;
use Nene2\Middleware\RequestSizeLimitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Per-route request body cap (charter P5). JSON routes stay at 64 KiB; the two multipart
 * upload endpoints get the cap of the file they accept plus room for the multipart framing.
 *
 * The NENE2 pipeline has a single global cap, so that one is set to {@see self::CEILING}
 * (the largest cap here) and this middleware enforces the real per-route limit. It must run
 * **after** PublicCorsMiddleware so the 413 of a public route carries the per-form CORS
 * header — without it a browser reports an oversized upload as a CORS failure.
 */
final readonly class RequestBodyCapMiddleware implements MiddlewareInterface
{
    public const JSON_BYTES = 64 * 1024;

    /** Attachment cap (UploadAttachmentHandler) + multipart framing. */
    public const ATTACHMENT_BYTES = 51 * 1024 * 1024;

    /** Media cap (MediaImageProcessor) + multipart framing. */
    public const MEDIA_BYTES = 6 * 1024 * 1024;

    public const CEILING = self::ATTACHMENT_BYTES;

    private RequestSizeLimitMiddleware $json;

    private RequestSizeLimitMiddleware $attachment;

    private RequestSizeLimitMiddleware $media;

    public function __construct(ProblemDetailsResponseFactory $problemDetails, StreamFactoryInterface $streamFactory)
    {
        $this->json = new RequestSizeLimitMiddleware($problemDetails, self::JSON_BYTES, $streamFactory);
        $this->attachment = new RequestSizeLimitMiddleware($problemDetails, self::ATTACHMENT_BYTES, $streamFactory);
        $this->media = new RequestSizeLimitMiddleware($problemDetails, self::MEDIA_BYTES, $streamFactory);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $this->capFor($request)->process($request, $handler);
    }

    private function capFor(ServerRequestInterface $request): RequestSizeLimitMiddleware
    {
        if ($request->getMethod() !== 'POST') {
            return $this->json;
        }

        $path = $request->getUri()->getPath();

        if (preg_match('#^/public/forms/[^/]+/attachments$#', $path) === 1) {
            return $this->attachment;
        }

        if ($path === '/admin/media') {
            return $this->media;
        }

        return $this->json;
    }
}
