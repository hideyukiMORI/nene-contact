<?php

declare(strict_types=1);

namespace NeneContact\Attachment;

use Nene2\Error\ProblemDetailsResponseFactory;
use Nene2\Http\JsonResponseFactory;
use Nene2\Routing\Router;
use Nene2\Validation\ValidationError;
use Nene2\Validation\ValidationException;
use NeneContact\ContactForm\ContactForm;
use NeneContact\Submission\PublicFormReaderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Public, unauthenticated multipart upload for a form's file field (D12).
 * POST /public/forms/{public_form_key}/attachments  (field name: `file`)
 *
 * Security (ADR 0010 / charter §2): allowed-origin check, size cap, content-type allowlist
 * (sniffed from bytes), virus-scan hook. Throttled by the public rate-limit middleware.
 */
final readonly class UploadAttachmentHandler implements RequestHandlerInterface
{
    public function __construct(
        private PublicFormReaderInterface $forms,
        private AttachmentRepositoryInterface $attachments,
        private AttachmentStorageInterface $storage,
        private AttachmentScannerInterface $scanner,
        private JsonResponseFactory $response,
        private ProblemDetailsResponseFactory $problemDetails,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $parameters = (array) $request->getAttribute(Router::PARAMETERS_ATTRIBUTE, []);
        $key = (string) ($parameters['public_form_key'] ?? '');

        $form = $this->forms->findByPublicFormKey($key);
        if ($form === null || $form->status !== 'active') {
            return $this->problemDetails->create($request, 'contact-form-not-found', 'Contact Form Not Found', 404, 'The requested form was not found.');
        }

        if (!$this->originAllowed($request, $form)) {
            return $this->problemDetails->create($request, 'origin-not-allowed', 'Origin Not Allowed', 403, 'This origin is not allowed to submit this form.');
        }

        $parts = (array) $request->getParsedBody();
        $name = $parts['field_name'] ?? null;
        $policy = $name === null || is_string($name) ? AttachmentPolicy::find($form, $name) : null;
        if ($policy === null) {
            return $this->problemDetails->create($request, 'attachments-not-accepted', 'Attachments Not Accepted', 422, 'This form does not accept file attachments.');
        }

        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException([new ValidationError('file', 'A file upload is required.', 'required')]);
        }

        $size = $file->getSize();
        $policy->checkSize($size);
        $bytes = (string) $file->getStream();
        $contentType = $this->detectContentType($bytes);
        $policy->checkType($contentType);

        $scanStatus = $this->scanner->scan($bytes);
        if ($scanStatus === 'infected') {
            throw new ValidationException([new ValidationError('file', 'The file failed the security scan.', 'infected')]);
        }

        $storageKey = $this->storage->put($form->organizationId, $bytes);

        $id = $this->attachments->create(new Attachment(
            organizationId: $form->organizationId,
            contactFormId: (int) $form->id,
            fieldName: $policy->field->name,
            originalFilename: $this->safeFilename($file->getClientFilename()),
            contentType: $contentType,
            sizeBytes: (int) $size,
            storageKey: $storageKey,
            scanStatus: $scanStatus,
        ));

        return $this->response->create([
            'attachment_id' => $id,
            'field_name' => $policy->field->name,
            'content_type' => $contentType,
            'size_bytes' => (int) $size,
        ], 201);
    }

    /**
     * Content type decided from the bytes alone — never from the client-declared type or the
     * filename. libmagic reports Office files inconsistently across versions (`application/zip`,
     * `application/octet-stream`, `application/CDFV2`, …), so the two Office containers are
     * identified here by their own structure. Macro-enabled files are reported as a type that is
     * not on the allowlist, so they are rejected like any other unsupported file.
     */
    private function detectContentType(string $bytes): string
    {
        // OOXML (.xlsx / .docx): a zip whose part names are stored as plain bytes.
        if (str_starts_with($bytes, "PK\x03\x04") && str_contains($bytes, '[Content_Types].xml')) {
            if (str_contains($bytes, 'vbaProject.bin')) {
                return 'application/vnd.ms-office.macro-enabled';
            }

            if (str_contains($bytes, 'xl/workbook.xml')) {
                return AttachmentPolicy::XLSX;
            }

            if (str_contains($bytes, 'word/document.xml')) {
                return AttachmentPolicy::DOCX;
            }

            return 'application/zip';
        }

        // Legacy Office (.xls / .doc): an OLE compound file whose stream names are UTF-16LE.
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            if ($this->hasOleEntry($bytes, '_VBA_PROJECT') || $this->hasOleEntry($bytes, 'Macros')) {
                return 'application/vnd.ms-office.macro-enabled';
            }

            if ($this->hasOleEntry($bytes, 'Workbook') || $this->hasOleEntry($bytes, 'Book')) {
                return AttachmentPolicy::XLS;
            }

            if ($this->hasOleEntry($bytes, 'WordDocument')) {
                return AttachmentPolicy::DOC;
            }

            return 'application/x-ole-storage';
        }

        return (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    }

    private function hasOleEntry(string $bytes, string $name): bool
    {
        $utf16 = '';
        foreach (str_split($name) as $char) {
            $utf16 .= $char . "\x00";
        }

        return str_contains($bytes, $utf16);
    }

    private function safeFilename(?string $name): string
    {
        $name = $name !== null ? basename($name) : '';
        $name = trim($name);

        return $name === '' ? 'upload' : mb_substr($name, 0, 255);
    }

    private function originAllowed(ServerRequestInterface $request, ContactForm $form): bool
    {
        if ($form->allowedOrigins === []) {
            return true;
        }

        $origin = $request->getHeaderLine('Origin');

        return $origin !== '' && in_array($origin, $form->allowedOrigins, true);
    }
}
