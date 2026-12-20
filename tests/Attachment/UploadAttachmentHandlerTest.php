<?php

declare(strict_types=1);

namespace NeneContact\Tests\Attachment;

use Nene2\Error\ProblemDetailsResponseFactory;
use Nene2\Http\JsonResponseFactory;
use Nene2\Routing\Router;
use Nene2\Validation\ValidationException;
use NeneContact\Attachment\AttachmentRepositoryInterface;
use NeneContact\Attachment\AttachmentStorageInterface;
use NeneContact\Attachment\NullAttachmentScanner;
use NeneContact\Attachment\UploadAttachmentHandler;
use NeneContact\ContactForm\ContactForm;
use NeneContact\ContactForm\FormField;
use NeneContact\Submission\PublicFormReaderInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\TestCase;

final class UploadAttachmentHandlerTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M8AAAMCAQDJj9hwAAAAAElFTkSuQmCC';

    private function reader(bool $withFileField): PublicFormReaderInterface
    {
        $fields = $withFileField
            ? [new FormField(fieldType: 'file', name: 'cv', label: ['ja' => '履歴書'], required: false, sortOrder: 0)]
            : [new FormField(fieldType: 'text', name: 'name', label: ['ja' => '氏名'], required: true, sortOrder: 0)];

        return new class ($fields) implements PublicFormReaderInterface {
            /** @param list<FormField> $fields */
            public function __construct(private array $fields)
            {
            }

            public function findByPublicFormKey(string $publicFormKey): ContactForm
            {
                return new ContactForm(
                    organizationId: 7,
                    name: 'F',
                    publicFormKey: $publicFormKey,
                    defaultLocale: 'ja',
                    locales: ['ja'],
                    allowedOrigins: [],
                    fields: $this->fields,
                    status: 'active',
                    id: 3,
                );
            }
        };
    }

    private function handler(PublicFormReaderInterface $reader, AttachmentRepositoryInterface $repo, AttachmentStorageInterface $storage): UploadAttachmentHandler
    {
        $psr17 = new Psr17Factory();

        return new UploadAttachmentHandler(
            $reader,
            $repo,
            $storage,
            new NullAttachmentScanner(),
            new JsonResponseFactory($psr17, $psr17),
            new ProblemDetailsResponseFactory($psr17, $psr17),
        );
    }

    private function request(string $bytes, string $filename): ServerRequest
    {
        $psr17 = new Psr17Factory();
        $file = new UploadedFile($psr17->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, $filename, 'application/octet-stream');

        return (new ServerRequest('POST', '/public/forms/k/attachments'))
            ->withAttribute(Router::PARAMETERS_ATTRIBUTE, ['public_form_key' => 'k'])
            ->withUploadedFiles(['file' => $file]);
    }

    public function test_stores_allowed_file_and_returns_id(): void
    {
        $repo = new InMemoryAttachmentRepository();
        $storage = new InMemoryAttachmentStorage();
        $response = $this->handler($this->reader(true), $repo, $storage)
            ->handle($this->request((string) base64_decode(self::PNG, true), 'photo.png'));

        self::assertSame(201, $response->getStatusCode());
        self::assertCount(1, $repo->created);
        self::assertSame('image/png', $repo->created[0]->contentType);
        self::assertSame('cv', $repo->created[0]->fieldName);
        self::assertSame('photo.png', $repo->created[0]->originalFilename);
        self::assertCount(1, $storage->stored);
    }

    public function test_rejects_unsupported_type(): void
    {
        $this->expectException(ValidationException::class);

        $this->handler($this->reader(true), new InMemoryAttachmentRepository(), new InMemoryAttachmentStorage())
            ->handle($this->request('#!/bin/sh' . "\n" . 'rm -rf /', 'evil.sh'));
    }

    /** Smallest byte layout the handler needs to recognise an OOXML container. */
    private function ooxml(string ...$parts): string
    {
        $bytes = '';
        foreach (['[Content_Types].xml', ...$parts] as $part) {
            $bytes .= "PK\x03\x04" . str_repeat("\x00", 22) . pack('v', strlen($part)) . "\x00\x00" . $part . '<x/>';
        }

        return $bytes;
    }

    /** Smallest byte layout the handler needs to recognise an OLE compound file. */
    private function ole(string ...$entries): string
    {
        $bytes = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 504);
        foreach ($entries as $entry) {
            $bytes .= (string) mb_convert_encoding($entry, 'UTF-16LE', 'UTF-8') . str_repeat("\x00", 64);
        }

        return $bytes;
    }

    private function storedType(string $bytes, string $filename): string
    {
        $repo = new InMemoryAttachmentRepository();
        $response = $this->handler($this->reader(true), $repo, new InMemoryAttachmentStorage())
            ->handle($this->request($bytes, $filename));

        self::assertSame(201, $response->getStatusCode());

        return $repo->created[0]->contentType;
    }

    public function test_accepts_excel_and_word_files(): void
    {
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $this->storedType($this->ooxml('xl/workbook.xml'), 'stock.xlsx'),
        );
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $this->storedType($this->ooxml('word/document.xml'), 'spec.docx'),
        );
        self::assertSame('application/vnd.ms-excel', $this->storedType($this->ole('Workbook'), 'stock.xls'));
        self::assertSame('application/msword', $this->storedType($this->ole('WordDocument'), 'spec.doc'));
    }

    public function test_office_type_ignores_the_filename(): void
    {
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $this->storedType($this->ooxml('xl/workbook.xml'), 'renamed.pdf'),
        );
    }

    public function test_rejects_macro_enabled_ooxml(): void
    {
        $this->expectException(ValidationException::class);

        $this->handler($this->reader(true), new InMemoryAttachmentRepository(), new InMemoryAttachmentStorage())
            ->handle($this->request($this->ooxml('xl/workbook.xml', 'xl/vbaProject.bin'), 'stock.xlsx'));
    }

    public function test_rejects_legacy_office_file_with_macros(): void
    {
        $this->expectException(ValidationException::class);

        $this->handler($this->reader(true), new InMemoryAttachmentRepository(), new InMemoryAttachmentStorage())
            ->handle($this->request($this->ole('Workbook', '_VBA_PROJECT_CUR'), 'stock.xls'));
    }

    public function test_rejects_a_plain_zip(): void
    {
        $this->expectException(ValidationException::class);

        $this->handler($this->reader(true), new InMemoryAttachmentRepository(), new InMemoryAttachmentStorage())
            ->handle($this->request("PK\x03\x04" . str_repeat("\x00", 26) . 'notes.txt' . 'hello', 'bundle.zip'));
    }

    public function test_size_cap_is_50_megabytes(): void
    {
        $psr17 = new Psr17Factory();
        $request = static fn (int $declared): ServerRequest => (new ServerRequest('POST', '/public/forms/k/attachments'))
            ->withAttribute(Router::PARAMETERS_ATTRIBUTE, ['public_form_key' => 'k'])
            ->withUploadedFiles(['file' => new UploadedFile(
                $psr17->createStream((string) base64_decode(self::PNG, true)),
                $declared,
                UPLOAD_ERR_OK,
                'photo.png',
                'image/png',
            )]);

        $handler = $this->handler($this->reader(true), new InMemoryAttachmentRepository(), new InMemoryAttachmentStorage());
        self::assertSame(201, $handler->handle($request(50 * 1024 * 1024))->getStatusCode());

        $this->expectException(ValidationException::class);
        $handler->handle($request(50 * 1024 * 1024 + 1));
    }

    public function test_404_when_form_has_no_file_field(): void
    {
        $response = $this->handler($this->reader(false), new InMemoryAttachmentRepository(), new InMemoryAttachmentStorage())
            ->handle($this->request((string) base64_decode(self::PNG, true), 'photo.png'));

        self::assertSame(422, $response->getStatusCode());
    }
}
