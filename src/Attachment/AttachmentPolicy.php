<?php

declare(strict_types=1);

namespace NeneContact\Attachment;

use Nene2\Validation\ValidationError;
use Nene2\Validation\ValidationException;
use NeneContact\ContactForm\ContactForm;
use NeneContact\ContactForm\FieldType;
use NeneContact\ContactForm\FieldTypeConfig;
use NeneContact\ContactForm\FormField;

/** Apply the same limits at upload and when pending files are attached to a submission. */
final readonly class AttachmentPolicy
{
    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    public const XLS = 'application/vnd.ms-excel';
    public const DOC = 'application/msword';

    private const GROUPS = [
        'fmt_image' => ['image/png', 'image/jpeg', 'image/gif', 'image/webp'],
        'fmt_pdf' => ['application/pdf'],
        'fmt_doc' => ['text/plain', 'text/csv', self::XLSX, self::DOCX, self::XLS, self::DOC],
    ];

    /** @var list<string> */
    private array $types;
    public int $maxBytes;
    public ?int $maxCount;

    public function __construct(public FormField $field)
    {
        // Unconfigured file fields predate the builder and used the global limits.
        $config = $field->config === null || $field->config === []
            ? null : FieldTypeConfig::normalize(FieldType::File->value, $field->config);
        $this->maxBytes = (int) ($config['max_size'] ?? 50) * 1024 * 1024;
        $this->maxCount = $config === null ? null : (int) $config['max_count'];
        $types = [];
        foreach (self::GROUPS as $key => $group) {
            if ($config === null || $config[$key]) {
                array_push($types, ...$group);
            }
        }
        $this->types = $types;
    }

    public static function find(ContactForm $form, ?string $name): ?self
    {
        foreach ($form->fields as $field) {
            if ($field->fieldType === FieldType::File->value && ($name === null || $field->name === $name)) {
                return new self($field);
            }
        }

        return null;
    }

    public function checkSize(?int $bytes): void
    {
        if ($bytes === null || $bytes <= 0 || $bytes > $this->maxBytes) {
            throw new ValidationException([new ValidationError('file', 'File must be non-empty and at most ' . $this->maxBytes . ' bytes.', 'too_large')]);
        }
    }

    public function checkType(string $type): void
    {
        if (!in_array($type, $this->types, true)) {
            throw new ValidationException([new ValidationError('file', 'Unsupported file type: ' . $type . '.', 'unsupported_type')]);
        }
    }
}
