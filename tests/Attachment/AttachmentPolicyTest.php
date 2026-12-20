<?php

declare(strict_types=1);

namespace NeneContact\Tests\Attachment;

use Nene2\Error\ProblemDetailsResponseFactory;
use Nene2\Http\JsonResponseFactory;
use Nene2\Routing\Router;
use Nene2\Validation\ValidationException;
use NeneContact\Attachment\Attachment;
use NeneContact\Attachment\AttachmentPolicy;
use NeneContact\Attachment\AttachmentRepositoryInterface;
use NeneContact\ContactForm\ContactForm;
use NeneContact\ContactForm\FormField;
use NeneContact\Submission\PublicFormReaderInterface;
use NeneContact\Submission\Submission;
use NeneContact\Submission\SubmitPublicFormHandler;
use NeneContact\Submission\SubmitPublicFormUseCaseInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttachmentPolicyTest extends TestCase
{
    /** @param array<string, mixed> $config */
    private function field(array $config): FormField
    {
        return new FormField('file', 'docs', ['en' => 'Files'], true, 0, config: $config);
    }

    public function test_document_only_field_supports_50_mb_and_rejects_images(): void
    {
        $policy = new AttachmentPolicy($this->field(['fmt_doc' => true, 'fmt_image' => false, 'max_size' => 50]));
        self::assertSame(50 * 1024 * 1024, $policy->maxBytes);
        self::assertSame(1, $policy->maxCount);
        $policy->checkType('text/plain');
        $policy->checkType('text/csv');
        $policy->checkType(AttachmentPolicy::XLSX);
        $this->expectException(ValidationException::class);
        $policy->checkType('image/png');
    }

    /** @return iterable<string, array{int, bool, int, string, bool}> */
    public static function cases(): iterable
    {
        yield 'five at limit' => [5, true, 5242880, 'application/pdf', true];
        yield 'sixth rejected' => [6, true, 1, 'application/pdf', false];
        yield 'single only' => [2, false, 1, 'application/pdf', false];
        yield 'limit reduced after upload' => [1, true, 5242881, 'application/pdf', false];
        yield 'format disabled after upload' => [1, true, 1, 'text/plain', false];
        yield 'required file cannot be replaced by text' => [0, true, 1, 'application/pdf', false];
    }

    #[DataProvider('cases')]
    public function test_checks_pending_files_before_creating_submission(int $count, bool $multiple, int $bytes, string $type, bool $valid): void
    {
        $field = $this->field(['fmt_pdf' => true, 'max_size' => 5, 'multiple' => $multiple, 'max_count' => 5]);
        $form = new ContactForm(7, 'Form', 'key', 'en', ['en'], [], [$field], status: 'active', id: 3);
        $reader = $this->createStub(PublicFormReaderInterface::class);
        $reader->method('findByPublicFormKey')->willReturn($form);
        $repo = $this->createMock(AttachmentRepositoryInterface::class);
        $repo->expects(self::exactly($count))->method('findPendingForLink')->with(self::anything(), 7, 3)
            ->willReturn(new Attachment(7, 3, 'docs', 'sample', $type, $bytes));
        $repo->expects(self::exactly($valid ? $count : 0))->method('linkToSubmission');
        $useCase = $this->createMock(SubmitPublicFormUseCaseInterface::class);
        $useCase->expects(self::exactly($valid ? 1 : 0))->method('execute')->willReturn(new Submission(7, 3, [], id: 10));
        $factory = new Psr17Factory();
        $handler = new SubmitPublicFormHandler($reader, $useCase, $repo, new JsonResponseFactory($factory, $factory), new ProblemDetailsResponseFactory($factory, $factory));
        $payload = ['docs' => 'placeholder', 'attachment_ids' => $count ? [...range(1, $count), 1] : []];
        $request = (new ServerRequest('POST', '/public/forms/key/submissions', [], json_encode($payload, JSON_THROW_ON_ERROR)))
            ->withAttribute(Router::PARAMETERS_ATTRIBUTE, ['public_form_key' => 'key']);
        if (!$valid) {
            $this->expectException(ValidationException::class);
        }
        self::assertSame(201, $handler->handle($request)->getStatusCode());
    }
}
